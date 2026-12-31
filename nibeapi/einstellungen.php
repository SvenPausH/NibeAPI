<?php
/**
 * Einstellungen
 * einstellungen.php
 *
 * Zeigt alle Einstellungen an und speichert sie in der Datenbank (USE_DB = true).
 * Ohne Datenbank werden die Werte aus config.php nur angezeigt.
 */

header('Content-Type: text/html; charset=utf-8');
mb_internal_encoding('UTF-8');

require_once __DIR__ . '/bootstrap.php';

nibeAuthStartSession();
if (empty($_SESSION['nibe_csrf'])) {
    $_SESSION['nibe_csrf'] = bin2hex(random_bytes(16));
}
$csrf = $_SESSION['nibe_csrf'];

$version = NIBEAPI_VERSION;
$state     = nibeSettingsState();
$schema    = nibeSettingsSchema();
$fields    = nibeSettingsFields();
$locked    = $state['locked'] ?? [];
$canEdit   = USE_DB && empty($state['error']);
$isDocker  = nibeIsDocker();
$e         = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');

$current = [];
foreach ($fields as $key => $f) {
    $current[$key] = constant($key);
}

$csrfOk = fn() => isset($_POST['csrf']) && hash_equals($csrf, (string)$_POST['csrf']);

// ----------------------------------------------------------------------------
// Verbindung zur Wärmepumpe testen (AJAX)
// ----------------------------------------------------------------------------
if (($_POST['action'] ?? '') === 'test_api') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$csrfOk()) {
        echo json_encode(['ok' => false, 'message' => 'Sitzung abgelaufen – bitte Seite neu laden.']);
        exit;
    }
    $url   = trim($_POST['url'] ?? '') ?: API_BASE_URL;
    $user  = trim($_POST['user'] ?? '');
    $pass  = (string)($_POST['pass'] ?? '') !== '' ? (string)$_POST['pass'] : API_PASSWORD;
    $token = (string)($_POST['token'] ?? '') !== '' ? (string)$_POST['token'] : API_KEY;
    $err = null;
    nibeSettingsParse($fields['API_BASE_URL'], $url, $err);
    if ($err) {
        echo json_encode(['ok' => false, 'message' => $err], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode(nibeSettingsTestApi($url, $user, $pass, $token, API_VERSION), JSON_UNESCAPED_UNICODE);
    exit;
}

// Verbindung zum MQTT-Broker testen (AJAX)
if (($_POST['action'] ?? '') === 'test_mqtt') {
    header('Content-Type: application/json; charset=utf-8');
    if (!$csrfOk()) {
        echo json_encode(['ok' => false, 'message' => 'Sitzung abgelaufen – bitte Seite neu laden.']);
        exit;
    }
    require_once __DIR__ . '/mqtt-lib.php';
    $err = null;
    $host = nibeSettingsParse($fields['MQTT_HOST'], (string)($_POST['host'] ?? ''), $err);
    $err = $err ?? ($host === '' ? 'Bitte zuerst den Broker eintragen.' : null);
    $portErr = null;
    $port = nibeSettingsParse($fields['MQTT_PORT'], (string)($_POST['port'] ?? ''), $portErr);
    if ($err ?? $portErr) {
        echo json_encode(['ok' => false, 'message' => $err ?? 'Port: ' . $portErr], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // Das gespeicherte Passwort geht nur an den Broker, für den es gespeichert wurde
    $pass = (string)($_POST['pass'] ?? '');
    if ($pass === '' && $host === MQTT_HOST) {
        $pass = MQTT_PASSWORD;
    }
    echo json_encode(nibeMqttTest($host, $port, trim((string)($_POST['user'] ?? '')), $pass,
        ($_POST['tls'] ?? '') === '1', ($_POST['verify'] ?? '') === '1'), JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

// ----------------------------------------------------------------------------
// Speichern
// ----------------------------------------------------------------------------
$errors = [];
$formText = [];
foreach ($fields as $key => $f) {
    $formText[$key] = nibeSettingsToText($f, $current[$key]);
}
$saveError = null;

if (($_POST['action'] ?? '') === 'save') {
    if (!$canEdit) {
        $saveError = 'Speichern ist nur mit erreichbarer Datenbank möglich.';
    } elseif (!$csrfOk()) {
        $saveError = 'Sitzung abgelaufen – bitte Seite neu laden und erneut speichern.';
    } else {
        $posted = $_POST['s'] ?? [];
        $clear  = $_POST['clear'] ?? [];
        $new = [];
        foreach ($fields as $key => $f) {
            if (in_array($key, $locked, true)) {
                continue;
            }
            if ($f['type'] === 'bool') {
                if (!isset($posted[$key])) {
                    continue; // Feld war nicht im Formular
                }
                $raw = $posted[$key] === '1' ? '1' : '0';
            } elseif ($f['type'] === 'passwordhash') {
                $p1 = (string)($posted[$key] ?? '');
                $p2 = (string)($_POST['s2'][$key] ?? '');
                if (!empty($clear[$key])) {
                    $new[$key] = '';
                } elseif ($p1 !== '' || $p2 !== '') {
                    if ($p1 !== $p2) {
                        $errors[$key] = 'Die beiden Passwörter stimmen nicht überein.';
                    } elseif (strlen($p1) < 8) {
                        $errors[$key] = 'Bitte mindestens 8 Zeichen verwenden.';
                    } else {
                        $new[$key] = password_hash($p1, PASSWORD_DEFAULT);
                    }
                }
                continue;
            } elseif ($f['type'] === 'password') {
                if (!empty($clear[$key])) {
                    $raw = '';
                } elseif (!isset($posted[$key]) || $posted[$key] === '') {
                    continue; // leer gelassen = unverändert
                } else {
                    $raw = (string)$posted[$key];
                }
            } else {
                if (!isset($posted[$key])) {
                    continue;
                }
                $raw = (string)$posted[$key];
            }
            $err = null;
            $value = nibeSettingsParse($f, $raw, $err);
            if ($err !== null) {
                $errors[$key] = $err;
            } else {
                $new[$key] = $value;
            }
            if ($f['type'] !== 'password') {
                $formText[$key] = $raw;
            }
        }

        // Anmeldung nur mit Benutzer und Passwort einschalten (sonst sperrt man sich aus)
        $final = fn($k) => array_key_exists($k, $new) ? $new[$k] : $current[$k];
        if ($final('LOGIN_ENABLED') === true && !in_array('LOGIN_ENABLED', $locked, true)) {
            if (trim((string)$final('LOGIN_USERNAME')) === '') {
                $errors['LOGIN_USERNAME'] ??= 'Zum Einschalten der Anmeldung wird ein Benutzername benötigt.';
            }
            if ((string)$final('LOGIN_PASSWORD') === '') {
                $errors['LOGIN_PASSWORD'] ??= 'Zum Einschalten der Anmeldung wird ein Passwort benötigt.';
            }
        }

        if ($final('MQTT_ENABLED') === true && $final('MQTT_HOST') === '' && !in_array('MQTT_ENABLED', $locked, true)) {
            $errors['MQTT_HOST'] ??= 'Zum Einschalten von MQTT wird die Adresse des Brokers benötigt.';
        }

        if (!$errors) {
            $changed = [];
            foreach ($new as $key => $value) {
                if (json_encode($value) !== json_encode($current[$key])) {
                    $changed[$key] = $value;
                }
            }
            try {
                if ($changed) {
                    nibeSettingsSave($changed);
                }
                // Wer gerade speichert, bleibt angemeldet – auch nach dem Einschalten oder einer Passwortänderung
                $loginOn = defined('LOGIN_ENABLED') && in_array('LOGIN_ENABLED', $locked, true) ? LOGIN_ENABLED : $final('LOGIN_ENABLED');
                if ($loginOn === true && (string)$final('LOGIN_USERNAME') !== '' && (string)$final('LOGIN_PASSWORD') !== '') {
                    nibeAuthRefreshAfterChange((string)$final('LOGIN_USERNAME'), (string)$final('LOGIN_PASSWORD'));
                }
                header('Location: einstellungen.php?saved=' . count($changed));
                exit;
            } catch (Throwable $ex) {
                $saveError = 'Speichern fehlgeschlagen: ' . $ex->getMessage();
            }
        } else {
            $saveError = 'Bitte die markierten Felder korrigieren – es wurde nichts gespeichert.';
        }
    }
}

$saved = isset($_GET['saved']) ? (int)$_GET['saved'] : null;
$meta = $state['meta'] ?? [];
$showImport = !empty($meta['_imported_at'])
    && ($meta['_imported_from'] ?? '') !== 'default'
    && strtotime($meta['_imported_at']) > time() - 30 * 86400;

/** Ein Eingabefeld ausgeben */
function renderSettingField(string $key, array $f, string $text, $value, bool $disabled, ?string $error, callable $e): void {
    $name = 's[' . $key . ']';
    $id = 'f_' . $key;
    $dis = $disabled ? ' disabled' : '';
    switch ($f['type']) {
        case 'bool':
            // verstecktes Feld: nicht angehakt = 0 (ein angehakter Schalter überschreibt den Wert mit 1)
            if (!$disabled) {
                echo '<input type="hidden" name="' . $name . '" value="0">';
            }
            echo '<label class="set-switch"><input type="checkbox" id="' . $id . '" name="' . $name . '" value="1"'
                . ($text === '1' ? ' checked' : '') . $dis . '><span>' . ($text === '1' ? 'an' : 'aus') . '</span></label>';
            break;
        case 'select':
            echo '<select id="' . $id . '" name="' . $name . '"' . $dis . '>';
            foreach ($f['options'] as $optVal => $optLabel) {
                $sel = ((string)$optVal === $text) ? ' selected' : '';
                echo '<option value="' . $e($optVal) . '"' . $sel . '>' . $e($optLabel) . '</option>';
            }
            echo '</select>';
            break;
        case 'password':
            $isSet = (string)$value !== '';
            echo '<input type="password" id="' . $id . '" name="' . $name . '" autocomplete="new-password" placeholder="'
                . ($isSet ? '•••••••• (gespeichert – leer lassen = unverändert)' : 'nicht gesetzt') . '"' . $dis . '>';
            if ($isSet && !$disabled) {
                echo '<label class="set-clear"><input type="checkbox" name="clear[' . $key . ']" value="1"> löschen</label>';
            }
            break;
        case 'passwordhash':
            $isSet = (string)$value !== '';
            echo '<input type="password" id="' . $id . '" name="' . $name . '" autocomplete="new-password" placeholder="'
                . ($isSet ? 'neues Passwort (leer lassen = unverändert)' : 'neues Passwort') . '"' . $dis . '>';
            echo '<input type="password" class="set-pw2" name="s2[' . $key . ']" autocomplete="new-password" placeholder="Passwort wiederholen"' . $dis . '>';
            if ($isSet && !$disabled) {
                echo '<label class="set-clear"><input type="checkbox" name="clear[' . $key . ']" value="1"> löschen</label>';
            }
            break;
        case 'int':
            echo '<input type="number" id="' . $id . '" name="' . $name . '" value="' . $e($text) . '"'
                . (isset($f['min']) ? ' min="' . $f['min'] . '"' : '') . (isset($f['max']) ? ' max="' . $f['max'] . '"' : '')
                . $dis . '>';
            break;
        default:
            $type = $f['type'] === 'url' ? 'url' : 'text';
            $list = $f['type'] === 'timezone' ? ' list="tzlist"' : '';
            echo '<input type="' . $type . '" id="' . $id . '" name="' . $name . '" value="' . $e($text) . '"' . $list . $dis . '>';
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Nibe Einstellungen <?php echo $e($version); ?></title>
    <link rel="stylesheet" href="assets/styles.css?v=<?php echo @filemtime(__DIR__ . '/assets/styles.css'); ?>">
    <link rel="stylesheet" href="assets/einstellungen.css?v=<?php echo @filemtime(__DIR__ . '/assets/einstellungen.css'); ?>">
</head>
<body>
<div class="container set-container">
    <div class="header-actions set-header">
        <h1>🔧 Einstellungen <?php echo $e($version); ?></h1>
        <div class="set-header-buttons">
            <?php echo nibeAuthLogoutButton(); ?>
            <?php if (USE_DB): ?>
                <button type="button" class="set-btn-test" onclick="window.location.href='backup.php'">💾 Datensicherung</button>
            <?php endif; ?>
            <button type="button" class="btn-reset" onclick="window.location.href='index.php'">← Zurück zur Übersicht</button>
        </div>
    </div>

    <?php if ($saved !== null): ?>
        <div class="set-msg set-ok">✔ <?php echo $saved === 0 ? 'Keine Änderungen.' : $saved . ' Einstellung(en) gespeichert. Sie gelten ab sofort – die Hintergrund-Aufgaben übernehmen sie beim nächsten Durchlauf.'; ?></div>
    <?php endif; ?>

    <?php if ($saveError): ?>
        <div class="set-msg set-err">⚠ <?php echo $e($saveError); ?></div>
    <?php endif; ?>

    <?php if (!USE_DB): ?>
        <div class="set-msg set-info">
            ℹ️ Die Datenbank ist ausgeschaltet (<code>USE_DB = false</code>). Die Einstellungen werden deshalb wie bisher aus der
            <?php echo $isDocker ? '<code>.env</code>' : '<code>config.php</code>'; ?> gelesen und hier nur angezeigt.
            Mit Datenbank können sie auf dieser Seite geändert werden.
        </div>
    <?php elseif (!empty($state['error'])): ?>
        <div class="set-msg set-err">
            ⚠ Die Datenbank ist nicht erreichbar, deshalb gelten gerade die Werte aus der
            <?php echo $isDocker ? '.env' : 'config.php'; ?> bzw. die Standardwerte. Speichern ist nicht möglich.<br>
            <small><?php echo $e($state['error']); ?></small>
        </div>
    <?php endif; ?>

    <?php if ($canEdit && $showImport): ?>
        <div class="set-msg set-info">
            ℹ️ Am <?php echo $e(date('d.m.Y \u\m H:i', strtotime($meta['_imported_at']))); ?> wurden
            <?php echo (int)($meta['_imported_keys'] ?? 0); ?> Einstellungen aus der
            <?php echo ($meta['_imported_from'] ?? '') === 'env' ? '<code>.env</code> (Umgebungsvariablen)' : '<code>config.php</code>'; ?>
            in die Datenbank übernommen. Ab jetzt gelten nur noch die Werte auf dieser Seite.
            <?php if (!empty($meta['_backup_file'])): ?>
                <br>Die alte Datei wurde umbenannt in <code><?php echo $e($meta['_backup_file']); ?></code> und wird nicht mehr gelesen.
                Die neue <code>config.php</code> enthält nur noch den Datenbank-Zugang. Die alte Datei kann gelöscht werden, sobald alles passt.
            <?php elseif (!empty($meta['_retire_error']) && !$locked): ?>
                <br>✓ Die <code>config.php</code> enthält nur noch den Datenbank-Zugang, es ist nichts mehr zu tun.
            <?php endif; ?>
        </div>
        <?php if (!empty($meta['_retire_error']) && $locked): // nur solange noch andere Werte in der config.php stehen ?>
        <div class="set-msg set-warn">
            ⚠ Die alte <code>config.php</code> konnte nicht automatisch umbenannt werden: <?php echo $e($meta['_retire_error']); ?><br>
            Bitte von Hand umbenennen (z. B. in <code>config-alt.php</code>) und eine neue <code>config.php</code> nur mit dem Datenbank-Zugang anlegen:
            <pre>&lt;?php
define('USE_DB', true);
<?php foreach (NIBE_BOOTSTRAP_KEYS as $k) {
    if ($k !== 'USE_DB' && defined($k)) {
        echo $e("define('" . $k . "', " . ($k === 'DB_PASSWORD' ? "'dein-datenbank-passwort'" : var_export(constant($k), true)) . ");\n");
    }
} ?></pre>
        </div>
        <?php endif; ?>
    <?php endif; ?>

    <?php if ($canEdit && $locked): ?>
        <div class="set-msg set-warn">
            🔒 <?php echo count($locked); ?> Einstellung(en) stehen noch in der <code><?php echo $isDocker ? '.env' : 'config.php'; ?></code> und haben dort Vorrang –
            sie sind unten gesperrt (<?php echo $e(implode(', ', $locked)); ?>).
            Entferne die Zeilen aus der <code><?php echo $isDocker ? '.env' : 'config.php'; ?></code>, um sie hier ändern zu können.
        </div>
    <?php endif; ?>

    <?php if ($canEdit && !empty($state['ignoredEnv'])): ?>
        <div class="set-msg set-info">
            ℹ️ Diese Einträge in der <code>.env</code> werden nicht mehr gelesen und können dort gelöscht werden:
            <code><?php echo $e(implode(', ', $state['ignoredEnv'])); ?></code>
        </div>
    <?php endif; ?>

    <form method="post" action="einstellungen.php" id="settingsForm" autocomplete="off">
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="csrf" value="<?php echo $e($csrf); ?>">

        <nav class="set-toc">
            <?php foreach ($schema as $gid => $group): ?>
                <a href="#g_<?php echo $gid; ?>"><?php echo $group['icon'] . ' ' . $e($group['title']); ?></a>
            <?php endforeach; ?>
        </nav>

        <?php foreach ($schema as $gid => $group): ?>
        <fieldset class="set-group" id="g_<?php echo $gid; ?>">
            <legend><?php echo $group['icon'] . ' ' . $e($group['title']); ?></legend>

            <?php foreach ($group['fields'] as $key => $f):
                $isLocked = in_array($key, $locked, true);
                $disabled = !$canEdit || $isLocked;
                $err = $errors[$key] ?? null;
            ?>
            <div class="set-row<?php echo $err ? ' has-error' : ''; ?>">
                <label for="f_<?php echo $key; ?>" class="set-label">
                    <?php echo $e($f['label']); ?>
                    <span class="set-key"><?php echo $key; ?></span>
                </label>
                <div class="set-input">
                    <?php renderSettingField($key, $f, $formText[$key], $current[$key], $disabled, $err, $e); ?>
                    <?php if ($isLocked): ?><div class="set-badge">🔒 <?php echo $isDocker ? 'aus .env' : 'aus config.php'; ?></div><?php endif; ?>
                    <?php if ($err): ?><div class="set-error"><?php echo $e($err); ?></div><?php endif; ?>
                    <?php if (!empty($f['help'])): ?><div class="set-help"><?php echo $e($f['help']); ?></div><?php endif; ?>
                </div>
            </div>
            <?php endforeach; ?>

            <?php if ($gid === 'api'): ?>
            <div class="set-row">
                <div class="set-label"></div>
                <div class="set-input">
                    <button type="button" class="set-btn-test" id="btnTestApi">🔍 Verbindung testen</button>
                    <span id="testResult" class="set-test-result"></span>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($gid === 'mqtt'): ?>
            <div class="set-row">
                <div class="set-label"></div>
                <div class="set-input">
                    <button type="button" class="set-btn-test" id="btnTestMqtt">🔍 Verbindung testen</button>
                    <?php if (USE_DB): ?>
                    <button type="button" class="set-btn-test" onclick="window.location.href='mqtt.php'">📋 Datenpunkte auswählen</button>
                    <?php endif; ?>
                    <span id="testMqttResult" class="set-test-result"></span>
                </div>
            </div>
            <?php endif; ?>

            <?php if ($gid === 'email' || $gid === 'telegram'): ?>
            <div class="set-hint">
                Test nach dem Speichern auf der Kommandozeile:
                <code><?php echo $isDocker ? 'docker exec -u www-data nibeapi php notification-monitor.php --test-' . ($gid === 'email' ? 'email' : 'telegram')
                                           : 'php ' . $e(__DIR__) . '/notification-monitor.php --test-' . ($gid === 'email' ? 'email' : 'telegram'); ?></code>
            </div>
            <?php endif; ?>
        </fieldset>
        <?php endforeach; ?>

        <div class="set-db-info">
            🗄️ Datenbank-Zugang (nur in der <?php echo $isDocker ? '<code>.env</code>' : '<code>config.php</code>'; ?> änderbar):
            <code>USE_DB = <?php echo USE_DB ? 'true' : 'false'; ?></code>
            <?php if (USE_DB): ?>
                · <?php echo $e(nibeDbLabel()); ?>
                <?php if (nibeDbIsSqlite()): ?>
                    <?php try { echo '· <code>' . $e(nibeSqliteFile()) . '</code>'; } catch (Throwable $ex) { } ?>
                <?php else: ?>
                    · <code><?php echo $e(DB_USER); ?>@<?php echo $e(DB_HOST); ?>/<?php echo $e(DB_NAME); ?></code>
                <?php endif; ?>
                · <a href="backup.php">Sichern, wiederherstellen oder Datenbank wechseln</a>
            <?php endif; ?>
        </div>

        <?php if ($canEdit): ?>
        <div class="set-actions">
            <button type="submit" class="set-btn-save">💾 Speichern</button>
            <button type="button" class="btn-reset" onclick="window.location.href='einstellungen.php'">Verwerfen</button>
        </div>
        <?php endif; ?>
    </form>

    <datalist id="tzlist">
        <?php foreach (timezone_identifiers_list() as $tz): ?><option value="<?php echo $e($tz); ?>"><?php endforeach; ?>
    </datalist>
</div>

<script>
(function () {
    // Schalter-Beschriftung an/aus
    document.querySelectorAll('.set-switch input').forEach(function (cb) {
        cb.addEventListener('change', function () {
            cb.nextElementSibling.textContent = cb.checked ? 'an' : 'aus';
        });
    });

    // Warnen, wenn ungespeicherte Änderungen verlassen werden
    var form = document.getElementById('settingsForm');
    var dirty = false;
    form.addEventListener('input', function () { dirty = true; });
    form.addEventListener('submit', function () { dirty = false; });
    window.addEventListener('beforeunload', function (ev) {
        if (dirty) { ev.preventDefault(); ev.returnValue = ''; }
    });

    // Verbindung testen
    function connectionTest(btnId, outId, action, fields) {
        var btn = document.getElementById(btnId);
        var out = document.getElementById(outId);
        if (!btn) { return; }
        btn.addEventListener('click', function () {
            var fd = new FormData();
            fd.append('action', action);
            fd.append('csrf', form.querySelector('[name=csrf]').value);
            Object.keys(fields).forEach(function (name) {
                var el = document.getElementById('f_' + fields[name]);
                fd.append(name, !el ? '' : el.type === 'checkbox' ? (el.checked ? '1' : '0') : el.value);
            });
            btn.disabled = true;
            out.className = 'set-test-result';
            out.textContent = 'Verbinde …';
            fetch('einstellungen.php', { method: 'POST', body: fd })
                .then(function (r) { return r.json(); })
                .then(function (res) {
                    out.className = 'set-test-result ' + (res.ok ? 'ok' : 'err');
                    out.textContent = (res.ok ? '✔ ' : '✘ ') + res.message;
                })
                .catch(function (err) {
                    out.className = 'set-test-result err';
                    out.textContent = '✘ ' + err;
                })
                .finally(function () { btn.disabled = false; });
        });
    }
    connectionTest('btnTestApi', 'testResult', 'test_api',
        { url: 'API_BASE_URL', user: 'API_USERNAME', pass: 'API_PASSWORD', token: 'API_KEY' });
    connectionTest('btnTestMqtt', 'testMqttResult', 'test_mqtt',
        { host: 'MQTT_HOST', port: 'MQTT_PORT', user: 'MQTT_USERNAME', pass: 'MQTT_PASSWORD', tls: 'MQTT_TLS', verify: 'MQTT_TLS_VERIFY' });
})();
</script>
</body>
</html>
