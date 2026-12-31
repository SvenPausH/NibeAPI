<?php
/**
 * Datensicherung
 * backup.php
 *
 * Sichern, wiederherstellen, Zeitplan, Verschlüsselung und Kopie auf einen Server.
 * Alle Aktionen laufen als POST mit JSON-Antwort, nur der Download ist ein normaler Aufruf.
 */

mb_internal_encoding('UTF-8');

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/selections.php';
require_once __DIR__ . '/backup-lib.php';

nibeAuthStartSession();
if (empty($_SESSION['nibe_csrf'])) {
    $_SESSION['nibe_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['nibe_csrf'];
session_write_close(); // lange Sicherungen sollen andere Seiten nicht blockieren

$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

function backupReply(array $data): void {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

/** Name aus der Anfrage. Das strenge Muster verhindert auch jeden Pfad außerhalb des Ordners. */
function backupName(string $name): string {
    if (!nibeBackupParseName($name)) {
        throw new Exception('Ungültiger Name.');
    }
    return $name;
}

/** Sicherung aus dem Ordner oder, falls dort nicht vorhanden, vom Server. Rückgabe: [Pfad, ist temporär] */
function backupFetch(string $name): array {
    $local = nibeBackupDir() . '/' . $name;
    if (is_file($local)) {
        return [$local, false];
    }
    $cfg = nibeBackupConfig();
    if ($cfg['server']['host'] === '') {
        throw new Exception('Die Sicherung gibt es nicht mehr.');
    }
    $tmp = nibeBackupTemp();
    try {
        (new NibeBackupRemote($cfg))->get($name, $tmp);
    } catch (Throwable $ex) {
        @unlink($tmp);
        throw $ex;
    }
    return [$tmp, true];
}

function backupKeep($in): array {
    $keep = [];
    foreach (['daily' => 1, 'weekly' => 0, 'monthly' => 0] as $k => $min) {
        $v = filter_var($in[$k] ?? null, FILTER_VALIDATE_INT);
        if ($v === false || $v < $min || $v > 1000) {
            throw new Exception('Aufbewahrung: mindestens 1 tägliche Sicherung, höchstens 1000.');
        }
        $keep[$k] = $v;
    }
    return $keep;
}

/** Gültige Kennung einer hochgeladenen oder geöffneten Datei */
function backupTempFile(string $id): string {
    if (!preg_match('/^[0-9a-f]{32}$/D', $id)) {
        throw new Exception('Ungültige Anfrage.');
    }
    return nibeBackupTemp($id);
}

// ============================================================================
// Download
// ============================================================================

if (isset($_GET['download']) && USE_DB) {
    try {
        $name = backupName((string)$_GET['download']);
        @set_time_limit(0);
        [$path, $temp] = backupFetch($name);
    } catch (Throwable $ex) {
        http_response_code(404);
        header('Content-Type: text/plain; charset=utf-8');
        exit($ex->getMessage());
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $name . '"');
    header('Content-Length: ' . filesize($path));
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    readfile($path);
    if ($temp) {
        @unlink($path);
    }
    exit;
}

// ============================================================================
// Aktionen
// ============================================================================

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        if (!USE_DB) {
            throw new Exception('Die Datensicherung benötigt die Datenbank (USE_DB = true).');
        }
        if (!hash_equals($csrf, (string)($_POST['csrf'] ?? ''))) {
            throw new Exception('Sitzung abgelaufen – bitte die Seite neu laden.');
        }
        switch ($_POST['action'] ?? '') {
            case 'create':
                nibeBackupRun('manual');
                $c = nibeBackupConfig();
                $err = $c['server']['enabled'] ? $c['state']['upload_error'] : '';
                backupReply(['ok' => true, 'message' => $err === '' ? 'Sicherung erstellt und geprüft.'
                    : 'Hier gesichert, aber nicht auf den Server kopiert: ' . $err]);

            case 'delete':
                $name = backupName((string)$_POST['name']);
                nibeBackupExclusive(function () use ($name) {
                    if (($_POST['where'] ?? '') === 'server') {
                        (new NibeBackupRemote(nibeBackupConfig()))->delete($name);
                    } elseif (!@unlink(nibeBackupDir() . '/' . $name)) {
                        throw new Exception('Die Sicherung konnte nicht gelöscht werden.');
                    }
                });
                backupReply(['ok' => true]);

            case 'upload': // Datei kommt in kleinen Teilen, damit upload_max_filesize keine Rolle spielt
                $id = (string)($_POST['id'] ?? '');
                $offset = (int)($_POST['offset'] ?? 0);
                if ($offset === 0) {
                    $id = bin2hex(random_bytes(16));
                    nibeBackupCleanup();
                }
                $file = backupTempFile($id);
                $part = $_FILES['part'] ?? null;
                if (!$part || $part['error'] !== UPLOAD_ERR_OK) {
                    throw new Exception('Das Hochladen ist fehlgeschlagen (Fehler ' . ($part['error'] ?? '?') . ').');
                }
                if (($offset > 0 && !is_file($file)) || ($offset > 0 && filesize($file) !== $offset)) {
                    throw new Exception('Das Hochladen wurde unterbrochen. Bitte noch einmal versuchen.');
                }
                $old = umask(0077);
                $data = file_get_contents($part['tmp_name']);
                $written = @file_put_contents($file, $data, $offset > 0 ? FILE_APPEND : 0);
                umask($old);
                if ($written !== strlen($data)) {
                    @unlink($file);
                    throw new Exception('Die Datei konnte nicht gespeichert werden. Ist der Datenträger voll?');
                }
                backupReply(['ok' => true, 'id' => $id]);

            case 'open': // Sicherung prüfen und Vorschau zeigen
                $pass = (string)($_POST['passphrase'] ?? '');
                $pass = $pass !== '' ? $pass : nibeBackupConfig()['passphrase'];
                [$token, $info] = nibeBackupExclusive(function () use ($pass) {
                    if (($_POST['upload'] ?? '') !== '') {
                        $path = backupTempFile((string)$_POST['upload']);
                        if (!is_file($path)) {
                            throw new Exception('Die hochgeladene Datei ist nicht mehr da. Bitte noch einmal auswählen.');
                        }
                        $res = nibeBackupOpen($path, $pass);
                        @unlink($path);
                        return $res;
                    }
                    [$path, $temp] = backupFetch(backupName((string)$_POST['name']));
                    try {
                        return nibeBackupOpen($path, $pass);
                    } finally {
                        if ($temp) {
                            @unlink($path);
                        }
                    }
                });
                backupReply(['ok' => true, 'token' => $token, 'backup' => $info + ['date' => date('d.m.Y H:i', $info['created'])],
                    'current' => nibeBackupCurrentCounts()]);

            case 'cancel':
                @unlink(backupTempFile((string)$_POST['token']));
                backupReply(['ok' => true]);

            case 'restore':
                $file = backupTempFile((string)$_POST['token']);
                $r = nibeBackupExclusive(function () use ($file) {
                    if (!is_file($file)) {
                        throw new Exception('Die geöffnete Sicherung ist abgelaufen. Bitte noch einmal öffnen.');
                    }
                    try {
                        return nibeBackupRestore($file, ($_POST['control_off'] ?? '') === '1');
                    } finally {
                        @unlink($file);
                    }
                });
                backupReply(['ok' => true, 'message' => number_format($r['rows'], 0, ',', '.') . ' Datensätze wiederhergestellt.'
                    . ($r['skipped'] ? ' ' . $r['skipped'] . ' doppelte wurden übersprungen.' : '')
                    . ' Der vorherige Stand liegt als Sicherheitskopie in der Liste.']);

            case 'settings':
                $time = (string)($_POST['time'] ?? '');
                $weekday = (int)($_POST['weekday'] ?? 0);
                $pass = (string)($_POST['passphrase'] ?? '');
                $encrypt = isset($_POST['encrypt']);
                if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $time) || $weekday < 0 || $weekday > 7) {
                    throw new Exception('Bitte eine gültige Uhrzeit angeben.');
                }
                if ($pass !== '' && mb_strlen($pass) < 12) {
                    throw new Exception('Die Passphrase muss mindestens 12 Zeichen haben.');
                }
                if ($encrypt && $pass === '' && nibeBackupConfig()['passphrase'] === '') {
                    throw new Exception('Für die Verschlüsselung bitte eine Passphrase angeben.');
                }
                if ($encrypt && !function_exists('openssl_pbkdf2')) {
                    throw new Exception('Für die Verschlüsselung fehlt die PHP-Erweiterung openssl.');
                }
                $keep = backupKeep($_POST['keep'] ?? []);
                nibeBackupUpdate(function (array &$c) use ($time, $weekday, $pass, $encrypt, $keep) {
                    $c['schedule'] = ['enabled' => isset($_POST['enabled']), 'weekday' => $weekday, 'time' => $time];
                    $c['keep'] = $keep;
                    $c['encrypt'] = $encrypt;
                    $c['notify'] = isset($_POST['notify']);
                    if ($pass !== '') {
                        $c['passphrase'] = $pass;
                    }
                });
                backupReply(['ok' => true, 'message' => 'Gespeichert.']);

            case 'server':
                $in = [
                    'enabled' => isset($_POST['enabled']),
                    'host' => trim((string)($_POST['host'] ?? '')),
                    'port' => (int)($_POST['port'] ?? 22),
                    'user' => trim((string)($_POST['user'] ?? '')),
                    'path' => trim((string)($_POST['path'] ?? '')),
                    'auth' => ($_POST['auth'] ?? '') === 'password' ? 'password' : 'key',
                    'keep' => backupKeep($_POST['keep'] ?? []),
                ];
                if ($in['enabled'] && ($in['host'] === '' || $in['user'] === '')) {
                    throw new Exception('Bitte Server und Benutzer angeben.');
                }
                if (!preg_match('/^[A-Za-z0-9._:-]*$/DD', $in['host'])) {
                    throw new Exception('Bitte nur den Namen oder die IP-Adresse des Servers angeben.');
                }
                if ($in['port'] < 1 || $in['port'] > 65535) {
                    throw new Exception('Bitte einen gültigen Port angeben.');
                }
                if (preg_match('/[\x00-\x1f]|(^|\/)\.\.(\/|$)/', $in['path'] . $in['user'])) {
                    throw new Exception('Bitte ein gültiges Verzeichnis angeben.');
                }
                $pw = (string)($_POST['password'] ?? '');
                nibeBackupUpdate(function (array &$c) use ($in, $pw) {
                    $old = $c['server'];
                    // Ein anderer Server muss neu bestätigt werden und bekommt nie das gespeicherte Passwort
                    $same = $old['host'] === $in['host'] && $old['port'] === $in['port'] && $old['user'] === $in['user'];
                    $in['hostkey'] = $old['host'] === $in['host'] && $old['port'] === $in['port'] ? $old['hostkey'] : '';
                    $in['password'] = $in['auth'] === 'key' ? '' : ($pw !== '' ? $pw : ($same ? $old['password'] : ''));
                    $c['server'] = $in;
                    if (!$in['enabled']) {
                        $c['state']['pending'] = [];
                        $c['state']['upload_error'] = '';
                    }
                });
                backupReply(['ok' => true, 'message' => 'Gespeichert.']);

            case 'server_test':
                $res = nibeBackupExclusive(function () {
                    $cfg = nibeBackupConfig();
                    $fp = (new NibeBackupRemote($cfg))->fingerprint();
                    if ($cfg['server']['hostkey'] !== $fp) {
                        if (!hash_equals($fp, (string)($_POST['accept'] ?? ''))) {
                            return ['ok' => true, 'fingerprint' => $fp, 'changed' => $cfg['server']['hostkey'] !== ''];
                        }
                        $cfg = nibeBackupUpdate(function (array &$c) use ($fp) {
                            $c['server']['hostkey'] = $fp;
                        });
                    }
                    $n = (new NibeBackupRemote($cfg))->test();
                    if ($cfg['server']['enabled'] && $cfg['state']['pending']) {
                        nibeBackupUploadPending();
                    } else {
                        nibeBackupUpdate(function (array &$c) {
                            $c['state']['upload_error'] = '';
                        });
                    }
                    return ['ok' => true, 'message' => 'Verbindung in Ordnung. Sicherungen auf dem Server: ' . $n];
                });
                backupReply($res);

            case 'server_files':
                $files = array_map(fn($f) => $f + ['date' => date('d.m.Y H:i', $f['created'])],
                    (new NibeBackupRemote(nibeBackupConfig()))->list());
                backupReply(['ok' => true, 'files' => $files]);
        }
        throw new Exception('Unbekannte Aktion.');
    } catch (Throwable $ex) {
        backupReply(['ok' => false, 'message' => $ex->getMessage(), 'passphrase' => $ex instanceof NibePassphraseException]);
    }
}

// ============================================================================
// Seite
// ============================================================================

header('Content-Type: text/html; charset=utf-8');
$isDocker = nibeIsDocker();
$dbError = nibeSettingsState()['error'] ?? null;
$setupError = null;
$cfg = null;
$files = [];
$publicKey = '';
$sftp = NibeBackupRemote::available() && function_exists('openssl_pkey_new');
if (USE_DB) {
    try {
        nibeBackupDir();
        $cfg = nibeBackupConfig();
        if ($sftp && $cfg['ssh_key'] === '') {
            $cfg = nibeBackupUpdate(function (array &$c) {
                if ($c['ssh_key'] === '') {
                    $c['ssh_key'] = NibeBackupRemote::newKey();
                }
            });
        }
        $publicKey = $sftp ? NibeBackupRemote::publicKeyLine($cfg['ssh_key']) : '';
        $files = nibeBackupList();
    } catch (Throwable $ex) {
        $setupError = $ex->getMessage();
        $cfg = null;
    }
}
$cronError = USE_DB && !$dbError ? nibeBackupCronStatus() : '';
$when = fn(int $t) => $t > 0 ? date('d.m.Y H:i', $t) : 'noch keine';
$size = fn(int $b) => $b < 1048576 ? number_format(max(1, $b / 1024), 0, ',', '.') . ' KB' : number_format($b / 1048576, 1, ',', '.') . ' MB';
$kinds = ['auto' => 'automatisch', 'manual' => 'manuell', 'safety' => 'vor Wiederherstellung'];
$days = ['jeden Tag', 'montags', 'dienstags', 'mittwochs', 'donnerstags', 'freitags', 'samstags', 'sonntags'];

function backupKeepFields(array $keep): void {
    foreach (['daily' => ['Tage', 1], 'weekly' => ['Wochen', 0], 'monthly' => ['Monate', 0]] as $k => [$label, $min]) {
        echo '<label class="bk-keep"><input type="number" name="keep[' . $k . ']" min="' . $min . '" max="1000" value="'
            . (int)$keep[$k] . '" required> ' . $label . '</label>';
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nibe Datensicherung <?php echo $e(NIBEAPI_VERSION); ?></title>
    <link rel="stylesheet" href="assets/styles.css?v=<?php echo @filemtime(__DIR__ . '/assets/styles.css'); ?>">
    <link rel="stylesheet" href="assets/einstellungen.css?v=<?php echo @filemtime(__DIR__ . '/assets/einstellungen.css'); ?>">
    <link rel="stylesheet" href="assets/backup.css?v=<?php echo @filemtime(__DIR__ . '/assets/backup.css'); ?>">
</head>
<body>
<div class="container set-container">
    <div class="header-actions set-header">
        <h1>💾 Datensicherung</h1>
        <div class="set-header-buttons">
            <?php echo nibeAuthLogoutButton(); ?>
            <button type="button" class="btn-reset" onclick="window.location.href='einstellungen.php'">← Zurück zu den Einstellungen</button>
        </div>
    </div>

    <div id="bkMsg" class="set-msg" role="status" hidden></div>

    <?php if (!USE_DB): ?>
        <div class="set-msg set-info">ℹ️ Ohne Datenbank (<code>USE_DB = false</code>) gibt es nichts zu sichern. Alle Einstellungen
            stehen in der <?php echo $isDocker ? '<code>.env</code>' : '<code>config.php</code>'; ?>.</div>
    <?php elseif ($dbError && !$setupError): ?>
        <div class="set-msg set-err">⚠ Die Datenbank ist nicht erreichbar.<br><small><?php echo $e($dbError); ?></small></div>
    <?php endif; ?>

    <?php if ($setupError): ?>
        <div class="set-msg set-err">⚠ <?php echo nibeDbIsSqlite() ? 'Die SQLite-Datenbank' : 'Die Datensicherung'; ?> ist noch nicht eingerichtet: <?php echo $e($setupError); ?>
            <?php if (!$isDocker && !defined('NIBE_DATA_DIR')): ?>
                <br>Bitte einmal auf dem Server ausführen und diese Seite neu laden:
                <pre>sudo mkdir -p <?php echo $e(__DIR__); ?>/data
sudo chown <?php echo $e(nibeProcessUser()); ?> <?php echo $e(__DIR__); ?>/data</pre>
            <?php endif; ?>
        </div>
    <?php endif; ?>

    <?php if ($cfg && !$dbError): $st = $cfg['state']; $sv = $cfg['server']; ?>

    <?php if ($st['error'] !== ''): ?>
        <div class="set-msg set-err">⚠ Die letzte Sicherung ist fehlgeschlagen: <?php echo $e($st['error']); ?></div>
    <?php endif; ?>
    <?php if ($sv['enabled'] && $st['upload_error'] !== ''): ?>
        <div class="set-msg set-err">⚠ Die Kopie auf den Server ist fehlgeschlagen: <?php echo $e($st['upload_error']); ?></div>
    <?php endif; ?>
    <?php if ($cronError !== ''): ?>
        <div class="set-msg set-err">⚠ Die automatische Sicherung läuft nicht: <?php echo $e($cronError); ?></div>
    <?php endif; ?>
    <?php if (!nibeAuthEnabled()): ?>
        <div class="set-msg set-warn">🔓 Die Anmeldung ist ausgeschaltet. Jeder in deinem Netz kann hier Sicherungen herunterladen und
            einspielen. Sie enthalten auch die gespeicherten Zugangsdaten (Wärmepumpe, E-Mail, Telegram, InfluxDB, MQTT).
            <a href="einstellungen.php#g_login">Anmeldung einschalten</a></div>
    <?php endif; ?>

    <fieldset class="set-group">
        <legend>Sicherungen</legend>
        <dl class="bk-status">
            <dt>Letzte Sicherung</dt><dd><?php echo $e($when((int)$st['last_ok'])); ?></dd>
            <dt>Nächste Sicherung</dt><dd><?php echo $cfg['schedule']['enabled']
                ? $e($when(nibeBackupScheduled($cfg['schedule'], time(), true))) : 'Automatik ist ausgeschaltet'; ?></dd>
            <dt>Sicherungsserver</dt><dd><?php echo !$sv['enabled'] ? 'nicht eingerichtet'
                : 'letzte Übertragung: ' . $e($when((int)$st['upload_ok'])); ?></dd>
            <dt>Ordner</dt><dd><code><?php echo $e(nibeBackupDir()); ?></code></dd>
        </dl>
        <div class="bk-buttons">
            <button type="button" class="set-btn-save" id="bkCreate">💾 Jetzt sichern</button>
            <label class="bk-file">📂 Sicherungsdatei einspielen<input type="file" id="bkFile" accept=".gz,.enc"></label>
            <?php if ($sv['host'] !== ''): ?><button type="button" class="set-btn-test" id="bkServerFiles">Sicherungen auf dem Server anzeigen</button><?php endif; ?>
        </div>

        <div class="bk-table"><table>
            <thead><tr><th>Datum</th><th>Art</th><th>Größe</th><th></th></tr></thead>
            <tbody id="bkList">
            <?php foreach ($files as $f): ?>
                <tr data-name="<?php echo $e($f['name']); ?>" data-date="<?php echo $e($when($f['created'])); ?>">
                    <td><?php echo $e($when($f['created'])); ?></td>
                    <td><?php echo $kinds[$f['kind']]; ?><?php echo $f['encrypted'] ? ' 🔒' : ''; ?></td>
                    <td><?php echo $size($f['size']); ?></td>
                    <td class="bk-actions">
                        <button type="button" class="set-btn-test" data-do="open">Wiederherstellen</button>
                        <a class="bk-link" href="backup.php?download=<?php echo $e(rawurlencode($f['name'])); ?>">Herunterladen</a>
                        <button type="button" class="btn-reset" data-do="delete">Löschen</button>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$files): ?><tr><td colspan="4" class="bk-empty">Noch keine Sicherungen</td></tr><?php endif; ?>
            </tbody>
        </table></div>
    </fieldset>

    <form class="bk-form" data-action="settings">
    <fieldset class="set-group">
        <legend>Automatik und Verschlüsselung</legend>
        <div class="set-row">
            <div class="set-label">Automatisch sichern</div>
            <div class="set-input">
                <label class="set-switch"><input type="checkbox" name="enabled"<?php echo $cfg['schedule']['enabled'] ? ' checked' : ''; ?>><span>eingeschaltet</span></label>
                <div class="bk-inline">
                    <select name="weekday" aria-label="Tag"><?php foreach ($days as $i => $d): ?>
                        <option value="<?php echo $i; ?>"<?php echo $i === (int)$cfg['schedule']['weekday'] ? ' selected' : ''; ?>><?php echo $d; ?></option><?php endforeach; ?>
                    </select>
                    <input type="time" name="time" aria-label="Uhrzeit" value="<?php echo $e($cfg['schedule']['time']); ?>" required>
                </div>
                <div class="set-help"><?php echo $isDocker ? 'Läuft im Hintergrund im Container.' : 'Läuft über den vorhandenen Cronjob notification-monitor.php.'; ?>
                    Ein verpasster Termin wird nachgeholt.</div>
            </div>
        </div>
        <div class="set-row">
            <div class="set-label">Aufbewahren</div>
            <div class="set-input">
                <?php backupKeepFields($cfg['keep']); ?>
                <div class="set-help">Je eine Sicherung der letzten Tage, Wochen und Monate. Ältere automatische Sicherungen werden nach
                    der nächsten erfolgreichen gelöscht. Manuelle bleiben, bis du sie löschst.</div>
            </div>
        </div>
        <div class="set-row">
            <div class="set-label">Verschlüsseln</div>
            <div class="set-input">
                <label class="set-switch"><input type="checkbox" name="encrypt"<?php echo $cfg['encrypt'] ? ' checked' : ''; ?>><span>neue Sicherungen verschlüsseln</span></label>
                <input type="password" name="passphrase" autocomplete="new-password" aria-label="Passphrase" placeholder="<?php echo $cfg['passphrase'] !== ''
                    ? 'Passphrase gespeichert (leer lassen = unverändert)' : 'Passphrase, mindestens 12 Zeichen'; ?>">
                <div class="set-help">Bewahre die Passphrase auch außerhalb dieses Geräts auf. Ohne sie ist eine verschlüsselte Sicherung verloren.</div>
            </div>
        </div>
        <div class="set-row">
            <div class="set-label">Bei Fehlern melden</div>
            <div class="set-input">
                <label class="set-switch"><input type="checkbox" name="notify"<?php echo $cfg['notify'] ? ' checked' : ''; ?>><span>über E-Mail und Telegram</span></label>
                <div class="set-help">Nutzt die Wege, die in den <a href="einstellungen.php#g_email">Einstellungen</a> eingeschaltet sind.</div>
            </div>
        </div>
        <div class="bk-buttons"><button type="submit" class="set-btn-save">Speichern</button></div>
    </fieldset>
    </form>

    <form class="bk-form" data-action="server" id="bkServer">
    <fieldset class="set-group">
        <legend>Sicherungsserver</legend>
        <?php if (!$sftp): ?>
            <div class="set-hint">Auf diesem System kann PHP kein SFTP (cURL ohne SFTP oder openssl fehlt). Die Sicherungen lassen sich weiter
                herunterladen, oder du kopierst den Ordner selbst.</div>
        <?php else: ?>
        <div class="set-row">
            <div class="set-label">Kopie auf einen Server</div>
            <div class="set-input">
                <label class="set-switch"><input type="checkbox" name="enabled"<?php echo $sv['enabled'] ? ' checked' : ''; ?>><span>neue Sicherungen kopieren (SFTP über SSH)</span></label>
                <div class="set-help">Zum Beispiel auf ein NAS. Erst eine Kopie auf einem anderen Gerät hilft, wenn der Datenträger ausfällt.</div>
            </div>
        </div>
        <div class="set-row">
            <label class="set-label" for="svHost">Server und Port</label>
            <div class="set-input bk-inline">
                <input type="text" id="svHost" name="host" value="<?php echo $e($sv['host']); ?>" placeholder="nas.local oder 192.168.1.10">
                <input type="number" name="port" aria-label="Port" min="1" max="65535" value="<?php echo (int)$sv['port']; ?>">
            </div>
        </div>
        <div class="set-row">
            <label class="set-label" for="svUser">Benutzer</label>
            <div class="set-input"><input type="text" id="svUser" name="user" autocomplete="off" value="<?php echo $e($sv['user']); ?>"></div>
        </div>
        <div class="set-row">
            <label class="set-label" for="svPath">Verzeichnis</label>
            <div class="set-input"><input type="text" id="svPath" name="path" value="<?php echo $e($sv['path']); ?>">
                <div class="set-help">Ausgehend vom Home-Verzeichnis des Benutzers. Mit / am Anfang gilt der ganze Pfad.</div></div>
        </div>
        <div class="set-row">
            <label class="set-label" for="svAuth">Anmeldung mit</label>
            <div class="set-input">
                <select id="svAuth" name="auth">
                    <option value="key">SSH-Schlüssel (empfohlen)</option>
                    <option value="password"<?php echo $sv['auth'] === 'password' ? ' selected' : ''; ?>>Passwort</option>
                </select>
                <div data-auth="key">
                    <textarea readonly rows="3" class="bk-key" aria-label="Öffentlicher Schlüssel"><?php echo $e($publicKey); ?></textarea>
                    <div class="set-help">Diese Zeile auf dem Server in <code>~/.ssh/authorized_keys</code> des Benutzers eintragen.</div>
                </div>
                <div data-auth="password">
                    <input type="password" name="password" autocomplete="new-password" aria-label="Passwort" placeholder="<?php echo $sv['password'] !== ''
                        ? '•••••••• (gespeichert, leer lassen = unverändert)' : 'Passwort'; ?>">
                </div>
            </div>
        </div>
        <div class="set-row">
            <div class="set-label">Auf dem Server aufbewahren</div>
            <div class="set-input"><?php backupKeepFields($sv['keep']); ?></div>
        </div>
        <div class="bk-buttons">
            <button type="submit" class="set-btn-save">Speichern und testen</button>
        </div>
        <?php endif; ?>
    </fieldset>
    </form>

    <fieldset class="set-group" id="wechsel">
        <legend>Datenbank wechseln</legend>
        <p class="bk-text">Zurzeit wird <b><?php echo $e(nibeDbLabel()); ?></b> benutzt. Eine Sicherung passt zu beiden Datenbanken, so kommst du ohne
            Datenverlust von der einen zur anderen.</p>
        <details>
            <summary><?php echo nibeDbIsSqlite() ? 'Von SQLite zu MariaDB/MySQL' : 'Von MariaDB/MySQL zu SQLite'; ?></summary>
            <ol class="bk-steps">
                <li>Oben auf „Jetzt sichern“ klicken<?php echo $isDocker ? ' und die Sicherung herunterladen' : ''; ?>.</li>
                <?php if (nibeDbIsSqlite()): ?>
                    <li><?php echo $isDocker
                        ? 'Auf die <code>compose.yaml</code> mit MariaDB umstellen und <code>DB_PASSWORD</code> in der <code>.env</code> setzen (siehe DOCKER.md).'
                        : 'Eine leere Datenbank anlegen, <code>db_nibeapi.sql</code> importieren und in der <code>config.php</code> die Zeile mit <code>DB_TYPE</code> entfernen. <code>DB_HOST</code>, <code>DB_NAME</code>, <code>DB_USER</code> und <code>DB_PASSWORD</code> müssen dort stehen.'; ?></li>
                <?php else: ?>
                    <li><?php echo $isDocker
                        ? 'Auf die <code>compose.sqlite.yaml</code> umstellen (siehe DOCKER.md).'
                        : 'In der <code>config.php</code> diese Zeile ergänzen, der Rest kann stehen bleiben:<pre>define(\'DB_TYPE\', \'sqlite\');</pre>'; ?></li>
                <?php endif; ?>
                <li>Diese Seite neu laden. Die neue Datenbank ist noch leer, auch die Anmeldung ist noch aus.</li>
                <li><?php echo $isDocker ? 'Die heruntergeladene Datei über „Sicherungsdatei einspielen“ auswählen' : 'In der Liste bei der Sicherung aus Schritt 1 auf „Wiederherstellen“ klicken'; ?>.</li>
            </ol>
            <p class="bk-text">Die alte Datenbank wird dabei nicht verändert. Zum Zurückwechseln genügt es, Schritt 2 rückgängig zu machen.</p>
        </details>
    </fieldset>
    <?php endif; ?>
</div>

<dialog id="bkDialog">
    <h2 id="bkTitle">Sicherung wiederherstellen</h2>
    <div id="bkBody"></div>
    <form method="dialog" class="bk-buttons">
        <button type="button" class="set-btn-save" id="bkOk">Wiederherstellen</button>
        <button type="button" class="btn-reset" id="bkCancel">Abbrechen</button>
    </form>
</dialog>

<script>window.NIBE_CSRF = <?php echo json_encode($csrf); ?>;</script>
<script src="assets/backup.js?v=<?php echo @filemtime(__DIR__ . '/assets/backup.js'); ?>"></script>
</body>
</html>
