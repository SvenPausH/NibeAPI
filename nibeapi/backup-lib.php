<?php
/**
 * Datensicherung
 * backup-lib.php
 *
 * Wird von backup.php (Weboberfläche), backup-cli.php (Kommandozeile) und
 * notification-monitor.php (automatische Sicherung) verwendet.
 *
 * Eine Sicherung ist eine Datei nibeapi-<Zeit UTC>-<Art>.jsonl.gz: gepackter Text, eine JSON-Zeile je
 * Datensatz. Sie enthält nur Daten und kein SQL und passt deshalb zu beiden Datenbanken. Eine Sicherung
 * aus MariaDB/MySQL lässt sich in SQLite einspielen und umgekehrt.
 *
 * Mit Passphrase wird die Datei zusätzlich verschlüsselt (.enc). Sie lässt sich auch ohne NibeAPI öffnen:
 *   openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -in DATEI.enc | gunzip
 */

require_once __DIR__ . '/backup-remote.php';

const NIBE_BACKUP_FORMAT = 1;
const NIBE_BACKUP_NAME = '/^nibeapi-(\d{8}T\d{6})Z-(auto|manual|safety)\.jsonl\.gz(\.enc)?$/D';
const NIBE_BACKUP_KEEP_SAFETY = 3;
const NIBE_BACKUP_ITER = 200000;
const NIBE_BACKUP_MAX_LINE = 16777216;

// Reihenfolge: zuerst die Tabellen, auf die andere verweisen.
// nibe_system_config fehlt absichtlich, dort stehen nur Sperren und Lebenszeichen der Cronjobs.
const NIBE_BACKUP_TABLES = [
    'nibe_settings', 'nibe_device', 'nibe_datenpunkte', 'nibe_datenpunkte_log', 'nibe_menuepunkte',
    'nibe_notifications', 'nibe_auswahl', 'nibe_auswahl_punkte', 'nibe_regeln', 'nibe_regel_bedingungen',
    'nibe_regel_aktionen', 'nibe_regel_log', 'nibe_mqtt_punkte',
];

class NibePassphraseException extends Exception {
}

// ============================================================================
// Verzeichnis und Einstellungen
// ============================================================================

function nibeBackupDir(): string {
    $dir = defined('NIBE_BACKUP_DIR') && (string)NIBE_BACKUP_DIR !== ''
        ? rtrim((string)NIBE_BACKUP_DIR, '/') : nibeDataDir() . '/backups';
    if (!is_dir($dir)) {
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new Exception('Der Ordner ' . $dir . ' kann nicht angelegt werden.');
        }
        nibeFixOwner($dir);
    }
    if (!is_writable($dir)) {
        throw new Exception('Der Benutzer „' . nibeProcessUser() . '“ darf nicht in den Ordner ' . $dir . ' schreiben.');
    }
    return $dir;
}

/**
 * Einstellungen und Zustand der Sicherung. Sie stehen in einer Datei und nicht in der Datenbank: Passphrase
 * und Server-Zugang gehören nicht in die Sicherung, und eine Wiederherstellung darf sie nicht ändern.
 */
function nibeBackupConfig(): array {
    $keep = ['daily' => 7, 'weekly' => 4, 'monthly' => 6];
    $default = [
        'schedule'   => ['enabled' => true, 'weekday' => 0, 'time' => '03:00'], // weekday: 0 = täglich, 1 = Mo ... 7 = So
        'keep'       => $keep,
        'encrypt'    => false,
        'passphrase' => '',
        'notify'     => true,
        'server'     => ['enabled' => false, 'host' => '', 'port' => 22, 'user' => '', 'path' => 'nibeapi',
                         'auth' => 'key', 'password' => '', 'hostkey' => '', 'keep' => $keep],
        'ssh_key'    => '',
        'state'      => ['last_auto' => 0, 'last_ok' => 0, 'last_try' => 0, 'error' => '',
                         'upload_ok' => 0, 'upload_try' => 0, 'upload_error' => '', 'pending' => [], 'notified' => 0],
    ];
    $file = nibeDataDir() . '/backup.json';
    if (!is_file($file)) {
        return $default;
    }
    $data = json_decode((string)@file_get_contents($file), true);
    if (!is_array($data)) {
        throw new Exception('Die Einstellungen der Sicherung (' . $file . ') sind nicht lesbar.');
    }
    $cfg = array_replace_recursive($default, $data);
    $cfg['state']['pending'] = $data['state']['pending'] ?? []; // Listen nicht mischen
    return $cfg;
}

/** Einstellungen ändern: $change bekommt sie als Referenz */
function nibeBackupUpdate(callable $change): array {
    $file = nibeDataDir() . '/backup.json';
    $lock = @fopen($file . '.lock', 'c');
    if (!$lock) {
        throw new Exception('Der Benutzer „' . nibeProcessUser() . '“ darf nicht in den Ordner ' . dirname($file) . ' schreiben.');
    }
    nibeFixOwner($file . '.lock');
    flock($lock, LOCK_EX);
    try {
        $cfg = nibeBackupConfig();
        $change($cfg);
        $tmp = $file . '.tmp';
        $json = json_encode($cfg, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $old = umask(0077);
        $ok = @file_put_contents($tmp, $json) === strlen($json);
        umask($old);
        if (!$ok || !@rename($tmp, $file)) {
            throw new Exception('Die Einstellungen der Sicherung konnten nicht gespeichert werden.');
        }
        nibeFixOwner($file);
        return $cfg;
    } finally {
        fclose($lock);
    }
}

function nibeBackupPassphrase(array $cfg): string {
    return $cfg['encrypt'] ? (string)$cfg['passphrase'] : '';
}

/** Immer nur eine Sicherung, Übertragung oder Wiederherstellung gleichzeitig */
function nibeBackupExclusive(callable $work) {
    $file = nibeBackupDir() . '/.lock';
    $fh = @fopen($file, 'c');
    if (!$fh) {
        throw new Exception('Der Benutzer „' . nibeProcessUser() . '“ darf nicht in den Ordner ' . dirname($file) . ' schreiben.');
    }
    nibeFixOwner($file);
    if (!flock($fh, LOCK_EX | LOCK_NB)) {
        throw new Exception('Es läuft gerade eine andere Sicherung oder Wiederherstellung. Bitte gleich noch einmal versuchen.');
    }
    @set_time_limit(0);
    ignore_user_abort(true);
    try {
        nibeBackupCleanup();
        return $work();
    } finally {
        fclose($fh);
    }
}

/** Reste abgebrochener Läufe und nicht bestätigter Wiederherstellungen löschen */
function nibeBackupCleanup(): void {
    foreach (glob(nibeBackupDir() . '/.tmp-*') ?: [] as $f) {
        if (@filemtime($f) < time() - 3600) {
            @unlink($f);
        }
    }
}

function nibeBackupTemp(?string $id = null): string {
    return nibeBackupDir() . '/.tmp-' . ($id ?? bin2hex(random_bytes(16)));
}

// ============================================================================
// Liste und Aufbewahrung
// ============================================================================

/** Liest Datum und Art aus dem Dateinamen. Andere Dateien werden nie angezeigt, gelesen oder gelöscht. */
function nibeBackupParseName(string $name): ?array {
    if (!preg_match(NIBE_BACKUP_NAME, $name, $m)) {
        return null;
    }
    $t = DateTime::createFromFormat('!Ymd\THis', $m[1], new DateTimeZone('UTC'));
    return $t ? ['name' => $name, 'created' => $t->getTimestamp(), 'kind' => $m[2], 'encrypted' => !empty($m[3]), 'size' => null] : null;
}

function nibeBackupList(): array {
    $dir = nibeBackupDir();
    $files = [];
    foreach (scandir($dir) ?: [] as $name) {
        if (($f = nibeBackupParseName($name)) && is_file($dir . '/' . $name)) {
            $f['size'] = filesize($dir . '/' . $name);
            $files[] = $f;
        }
    }
    return nibeBackupSort($files);
}

function nibeBackupSort(array $files): array {
    usort($files, fn($a, $b) => strcmp($b['name'], $a['name']));
    return $files;
}

/**
 * Sicherungen, die keine Regel mehr behält. Es zählt jeweils die neueste eines Tages, einer Woche und eines
 * Monats. Manuelle Sicherungen werden nie automatisch gelöscht.
 */
function nibeBackupExpired(array $files, array $keep): array {
    $rules = [[max(1, (int)$keep['daily']), 'Y-m-d'], [(int)$keep['weekly'], 'o-W'], [(int)$keep['monthly'], 'Y-m']];
    $seen = [[], [], []];
    $safety = 0;
    $out = [];
    foreach (nibeBackupSort($files) as $f) {
        if ($f['kind'] === 'safety') {
            if (++$safety > NIBE_BACKUP_KEEP_SAFETY) {
                $out[] = $f['name'];
            }
        } elseif ($f['kind'] === 'auto') {
            $kept = false;
            foreach ($rules as $i => [$n, $format]) {
                $slot = date($format, $f['created']);
                if (!isset($seen[$i][$slot]) && count($seen[$i]) < $n) {
                    $seen[$i][$slot] = true;
                    $kept = true;
                }
            }
            if (!$kept) {
                $out[] = $f['name'];
            }
        }
    }
    return $out;
}

// ============================================================================
// Sichern
// ============================================================================

/** Erstellt eine Sicherung. Sie bekommt ihren Namen erst, nachdem sie vollständig zurückgelesen wurde. */
function nibeBackupCreate(string $kind, string $passphrase): array {
    $dir = nibeBackupDir();
    $plain = nibeBackupTemp();
    $packed = $plain . '-enc';
    $check = $plain . '-check';
    $old = umask(0077);
    try {
        nibeBackupDump($plain, $kind);
        $result = $plain;
        if ($passphrase !== '') {
            nibeBackupEncrypt($plain, $packed, $passphrase);
            nibeBackupDecrypt($packed, $check, $passphrase);
            if (hash_file('sha256', $plain) !== hash_file('sha256', $check)) {
                throw new Exception('Die Prüfung der verschlüsselten Sicherung ist fehlgeschlagen.');
            }
            $result = $packed;
        }
        nibeBackupInspect($plain);

        $t = time();
        do {
            $name = 'nibeapi-' . gmdate('Ymd\THis\Z', $t++) . '-' . $kind . '.jsonl.gz' . ($passphrase !== '' ? '.enc' : '');
        } while (file_exists($dir . '/' . $name));
        if (!@rename($result, $dir . '/' . $name)) {
            throw new Exception('Die Sicherung konnte nicht gespeichert werden.');
        }
        nibeFixOwner($dir . '/' . $name);
        clearstatcache();
        return ['size' => filesize($dir . '/' . $name)] + nibeBackupParseName($name);
    } finally {
        umask($old);
        foreach ([$plain, $packed, $check] as $f) {
            if (is_file($f)) {
                @unlink($f);
            }
        }
    }
}

/** Schreibt alle Tabellen in eine Datei. Alle Daten haben denselben Stand, auch wenn nebenher ein Cronjob schreibt. */
function nibeBackupDump(string $file, string $kind): void {
    ensureExtensionTables();
    $pdo = nibeDbConnect(true);
    if (nibeDbIsSqlite()) {
        $pdo->exec('BEGIN');
    } else {
        $pdo->exec('SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    }
    $existing = nibeDbTables($pdo);
    $columns = [];
    foreach (NIBE_BACKUP_TABLES as $t) {
        if (in_array($t, $existing, true)) {
            $columns[$t] = array_keys(nibeDbColumns($pdo, $t));
        }
    }
    if (!nibeDbIsSqlite()) {
        $pdo->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        @$pdo->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false); // große Tabellen nicht in den Speicher laden
    }

    $gz = @gzopen($file, 'wb6');
    if (!$gz) {
        throw new Exception('Die Sicherung kann nicht geschrieben werden.');
    }
    $write = function (array $line) use ($gz) {
        $json = json_encode($line, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
            | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR) . "\n";
        if (gzwrite($gz, $json) !== strlen($json)) {
            throw new Exception('Die Sicherung konnte nicht vollständig geschrieben werden. Ist der Datenträger voll?');
        }
    };
    try {
        $write(['app' => 'NibeAPI', 'format' => NIBE_BACKUP_FORMAT, 'version' => NIBEAPI_VERSION, 'created' => time(),
                'kind' => $kind, 'database' => nibeDbLabel()]);
        $counts = [];
        foreach ($columns as $table => $cols) {
            $write(['table' => $table, 'columns' => $cols]);
            $counts[$table] = 0;
            $stmt = $pdo->query('SELECT `' . implode('`, `', $cols) . '` FROM `' . $table . '`');
            while ($row = $stmt->fetch(PDO::FETCH_NUM)) {
                $write($row);
                $counts[$table]++;
            }
            $stmt->closeCursor();
        }
        $write(['end' => true, 'rows' => $counts]);
    } finally {
        $closed = gzclose($gz);
    }
    if (!$closed) {
        throw new Exception('Die Sicherung konnte nicht vollständig geschrieben werden. Ist der Datenträger voll?');
    }
    $pdo->exec('COMMIT');
}

// ============================================================================
// Lesen und prüfen
// ============================================================================

/**
 * Liest eine unverschlüsselte Sicherung Zeile für Zeile und prüft den Aufbau.
 * Liefert ['head', array], ['table', Name, Spalten], ['row', Werte] und am Schluss ['end', Anzahl je Tabelle].
 */
function nibeBackupRead(string $file): Generator {
    $bad = fn($why) => new Exception('Die Datei ist keine vollständige NibeAPI-Sicherung (' . $why . ').');
    $magic = (string)@file_get_contents($file, false, null, 0, 2);
    if ($magic !== "\x1f\x8b") {
        throw $bad('unbekanntes Format');
    }
    $gz = @gzopen($file, 'rb');
    if (!$gz) {
        throw $bad('nicht lesbar');
    }
    try {
        $next = function () use ($gz, $bad) {
            $line = @gzgets($gz, NIBE_BACKUP_MAX_LINE);
            if ($line === false || substr($line, -1) !== "\n") {
                throw $bad('sie bricht vorzeitig ab');
            }
            $data = json_decode($line, true);
            if (!is_array($data)) {
                throw $bad('beschädigte Daten');
            }
            return $data;
        };
        $head = $next();
        if (($head['app'] ?? '') !== 'NibeAPI' || !is_int($head['format'] ?? null) || !is_int($head['created'] ?? null)) {
            throw $bad('Kopfzeile fehlt');
        }
        if ($head['format'] > NIBE_BACKUP_FORMAT) {
            throw new Exception('Die Sicherung stammt von einer neueren NibeAPI-Version (' . ($head['version'] ?? '?')
                . '). Bitte zuerst NibeAPI aktualisieren.');
        }
        yield ['head', $head];

        $counts = [];
        $table = null;
        $width = 0;
        while (true) {
            $d = $next();
            if (isset($d['end'])) {
                if (($d['rows'] ?? null) !== $counts) {
                    throw $bad('die Anzahl der Datensätze stimmt nicht');
                }
                break;
            }
            if (isset($d['table'])) {
                $table = $d['table'];
                $cols = $d['columns'] ?? null;
                if (!in_array($table, NIBE_BACKUP_TABLES, true) || isset($counts[$table]) || !is_array($cols) || !$cols) {
                    throw $bad('unbekannte Tabelle');
                }
                foreach ($cols as $c) {
                    if (!is_string($c) || !preg_match('/^\w{1,64}$/D', $c)) {
                        throw $bad('ungültige Spalte');
                    }
                }
                $counts[$table] = 0;
                $width = count($cols);
                yield ['table', $table, $cols];
                continue;
            }
            if ($table === null || count($d) !== $width || !nibeBackupIsList($d)) {
                throw $bad('beschädigter Datensatz');
            }
            foreach ($d as $v) {
                if (is_array($v)) {
                    throw $bad('beschädigter Datensatz');
                }
            }
            $counts[$table]++;
            yield ['row', $d];
        }
        // Bis zum Ende lesen, damit auch die Prüfsumme der gepackten Datei geprüft wird
        if (@gzread($gz, 1) !== '' || !gzeof($gz)) {
            throw $bad('unerwartete Daten am Ende');
        }
        if (!nibeBackupCrcOk($file)) {
            throw $bad('die Prüfsumme stimmt nicht');
        }
        yield ['end', $counts];
    } finally {
        gzclose($gz);
    }
}

function nibeBackupIsList(array $a): bool { // array_is_list() gibt es erst ab PHP 8.1
    return $a === [] || array_keys($a) === range(0, count($a) - 1);
}

/** gzgets() meldet eine falsche Prüfsumme nicht, deshalb hier selbst nachrechnen */
function nibeBackupCrcOk(string $file): bool {
    $size = filesize($file);
    $tail = unpack('Vcrc/Vlen', (string)file_get_contents($file, false, null, $size - 8, 8));
    $ctx = hash_init('crc32b');
    $len = 0;
    $gz = gzopen($file, 'rb');
    while (!gzeof($gz)) {
        $chunk = gzread($gz, 1 << 20);
        if ($chunk === false || $chunk === '') {
            break;
        }
        hash_update($ctx, $chunk);
        $len += strlen($chunk);
    }
    gzclose($gz);
    return hexdec(hash_final($ctx)) === $tail['crc'] && ($len & 0xFFFFFFFF) === $tail['len'];
}

/** Prüft eine Sicherung vollständig und fasst den Inhalt für die Vorschau zusammen */
function nibeBackupInspect(string $file): array {
    $info = ['devices' => [], 'rules_active' => 0, 'control' => null, 'login' => null, 'login_user' => ''];
    $cols = [];
    $table = '';
    foreach (nibeBackupRead($file) as $item) {
        if ($item[0] === 'head') {
            $info += array_intersect_key($item[1], array_flip(['version', 'created', 'kind', 'database']));
        } elseif ($item[0] === 'table') {
            [, $table, $cols] = $item;
        } elseif ($item[0] === 'end') {
            $info['counts'] = $item[1];
        } elseif ($table === 'nibe_settings' || $table === 'nibe_device' || $table === 'nibe_regeln') {
            $r = array_combine($cols, $item[1]);
            if ($table === 'nibe_device') {
                $info['devices'][] = (string)($r['name'] ?? '');
            } elseif ($table === 'nibe_regeln') {
                $info['rules_active'] += (int)($r['aktiv'] ?? 0) === 1 ? 1 : 0;
            } else {
                $v = json_decode((string)($r['value'] ?? ''), true);
                switch ($r['name'] ?? '') {
                    case 'CONTROL_ENABLED': $info['control'] = $v === true; break;
                    case 'LOGIN_ENABLED':   $info['login'] = $v === true; break;
                    case 'LOGIN_USERNAME':  $info['login_user'] = (string)$v; break;
                }
            }
        }
    }
    return $info;
}

/** Anzahl der Datensätze in der aktuellen Datenbank */
function nibeBackupCurrentCounts(): array {
    ensureExtensionTables();
    $pdo = getDbConnection();
    $existing = nibeDbTables($pdo);
    $counts = [];
    foreach (NIBE_BACKUP_TABLES as $t) {
        if (in_array($t, $existing, true)) {
            $counts[$t] = (int)$pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
        }
    }
    return $counts;
}

/**
 * Öffnet eine Sicherung: entschlüsselt sie bei Bedarf in eine temporäre Datei und prüft sie.
 * Rückgabe: [Kennung der temporären Datei, Zusammenfassung]
 */
function nibeBackupOpen(string $source, string $passphrase): array {
    $id = bin2hex(random_bytes(16));
    $tmp = nibeBackupTemp($id);
    $old = umask(0077);
    try {
        if ((string)@file_get_contents($source, false, null, 0, 8) === 'Salted__') {
            nibeBackupDecrypt($source, $tmp, $passphrase);
        } elseif (!@copy($source, $tmp)) {
            throw new Exception('Die Sicherung kann nicht gelesen werden.');
        }
        return [$id, nibeBackupInspect($tmp)];
    } catch (Throwable $e) {
        @unlink($tmp);
        throw $e;
    } finally {
        umask($old);
    }
}

// ============================================================================
// Verschlüsselung (gleiches Format wie "openssl enc -aes-256-cbc -pbkdf2")
// ============================================================================

function nibeBackupKey(string $passphrase, string $salt): array {
    if (!function_exists('openssl_pbkdf2')) {
        throw new Exception('Für verschlüsselte Sicherungen fehlt die PHP-Erweiterung openssl.');
    }
    $k = openssl_pbkdf2($passphrase, $salt, 48, NIBE_BACKUP_ITER, 'sha256');
    return [substr($k, 0, 32), substr($k, 32)];
}

function nibeBackupEncrypt(string $src, string $dst, string $passphrase): void {
    $salt = random_bytes(8);
    [$key, $iv] = nibeBackupKey($passphrase, $salt);
    $in = fopen($src, 'rb');
    $out = fopen($dst, 'wb');
    try {
        $put = function (string $data) use ($out) {
            if (fwrite($out, $data) !== strlen($data)) {
                throw new Exception('Die Sicherung konnte nicht vollständig geschrieben werden. Ist der Datenträger voll?');
            }
        };
        $put('Salted__' . $salt);
        $buf = '';
        do {
            $buf .= (string)stream_get_contents($in, 1 << 20);
            $last = feof($in);
            $n = $last ? strlen($buf) : strlen($buf) - strlen($buf) % 16;
            if ($n > 0 || $last) {
                $enc = openssl_encrypt(substr($buf, 0, $n), 'aes-256-cbc', $key,
                    $last ? OPENSSL_RAW_DATA : OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
                $put($enc);
                $iv = substr($enc, -16);
                $buf = substr($buf, $n);
            }
        } while (!$last);
    } finally {
        fclose($in);
        fclose($out);
    }
}

function nibeBackupDecrypt(string $src, string $dst, string $passphrase): void {
    if ($passphrase === '') {
        throw new NibePassphraseException('Die Sicherung ist verschlüsselt. Bitte die Passphrase angeben.');
    }
    $in = fopen($src, 'rb');
    $out = fopen($dst, 'wb');
    try {
        $head = (string)fread($in, 16);
        [$key, $iv] = nibeBackupKey($passphrase, substr($head, 8));
        $left = filesize($src) - 16;
        if ($left < 16 || $left % 16 !== 0) {
            throw new Exception('Die verschlüsselte Sicherung ist unvollständig.');
        }
        $first = true;
        while ($left > 0) {
            $data = (string)stream_get_contents($in, min($left, 1 << 20));
            if ($data === '' || strlen($data) % 16 !== 0) {
                throw new Exception('Die verschlüsselte Sicherung kann nicht gelesen werden.');
            }
            $left -= strlen($data);
            $dec = openssl_decrypt($data, 'aes-256-cbc', $key,
                $left === 0 ? OPENSSL_RAW_DATA : OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING, $iv);
            if ($first && ($dec === false || substr($dec, 0, 2) !== "\x1f\x8b")) {
                throw new NibePassphraseException('Die Passphrase passt nicht zu dieser Sicherung.');
            }
            if ($dec === false) {
                throw new Exception('Die verschlüsselte Sicherung ist beschädigt.');
            }
            $first = false;
            $iv = substr($data, -16);
            if (fwrite($out, $dec) !== strlen($dec)) {
                throw new Exception('Die Sicherung konnte nicht entschlüsselt werden. Ist der Datenträger voll?');
            }
        }
    } finally {
        fclose($in);
        fclose($out);
    }
}

// ============================================================================
// Wiederherstellen
// ============================================================================

/**
 * Ersetzt die Daten durch eine mit nibeBackupOpen() geprüfte Sicherung. Vorher wird der jetzige Stand gesichert.
 * Alles läuft in einer Transaktion: Schlägt etwas fehl, bleibt der bisherige Stand erhalten.
 *
 * Rückgabe: ['safety' => Dateiname, 'rows' => Anzahl, 'skipped' => doppelte Zeilen]
 */
function nibeBackupRestore(string $file, bool $controlOff = false): array {
    $cfg = nibeBackupConfig();
    try {
        $safety = nibeBackupCreate('safety', nibeBackupPassphrase($cfg));
    } catch (Throwable $e) {
        throw new Exception('Der jetzige Stand konnte nicht gesichert werden, es wurde nichts geändert: ' . $e->getMessage());
    }
    try {
        return ['safety' => $safety['name']] + nibeBackupApply($file, $controlOff);
    } catch (Throwable $e) {
        debugLog('Wiederherstellung fehlgeschlagen', ['error' => $e->getMessage()], 'ERROR');
        throw new Exception('Die Wiederherstellung ist fehlgeschlagen, der bisherige Stand ist unverändert: ' . $e->getMessage());
    }
}

function nibeBackupApply(string $file, bool $controlOff): array {
    ensureExtensionTables();
    $pdo = nibeDbConnect(true);
    $sqlite = nibeDbIsSqlite();
    nibeSettingsCreateTable($pdo);
    // Ältere Datenbanken können Verweise auf nicht mehr vorhandene Geräte enthalten. Auch diese Zeilen übernehmen.
    $pdo->exec($sqlite ? 'PRAGMA foreign_keys = OFF' : 'SET SESSION foreign_key_checks = 0');
    $columns = [];
    foreach (nibeDbTables($pdo) as $t) {
        if (in_array($t, NIBE_BACKUP_TABLES, true)) {
            $columns[$t] = nibeDbColumns($pdo, $t);
        }
    }

    $total = 0;
    $skipped = 0;
    $pdo->exec($sqlite ? 'BEGIN IMMEDIATE' : 'START TRANSACTION');
    try {
        $insert = null;     // fügt Zeilen in die aktuelle Tabelle ein
        $batch = [];
        $batchSize = $sqlite ? 1 : 200;
        $use = [];          // Position in der Sicherung => Spalte
        $table = '';
        $nameIdx = null;

        $flush = function () use (&$insert, &$batch, &$skipped, &$total) {
            if ($batch) {
                [$done, $dup] = $insert($batch);
                $total += $done;
                $skipped += $dup;
                $batch = [];
            }
        };

        foreach (nibeBackupRead($file) as $item) {
            if ($item[0] === 'table') {
                $flush();
                [, $table, $cols] = $item;
                $use = [];
                $nameIdx = null;
                if (!isset($columns[$table])) {
                    throw new Exception("Die Tabelle $table fehlt in der Datenbank.");
                }
                foreach ($cols as $i => $c) {
                    if (isset($columns[$table][$c])) { // Spalten, die es hier nicht gibt, werden nicht benutzt
                        $use[$i] = $columns[$table][$c];
                    }
                }
                $names = array_values(array_intersect($cols, array_keys($columns[$table])));
                if (!$names) {
                    throw new Exception("Die Tabelle $table passt nicht zur Sicherung.");
                }
                // Angaben zur Übernahme der config.php (Name beginnt mit "_") gehören zu dieser Installation
                if ($table === 'nibe_settings') {
                    $nameIdx = array_search('name', $cols, true);
                }
                $pdo->exec("DELETE FROM `$table`" . ($table === 'nibe_settings' ? " WHERE SUBSTR(`name`, 1, 1) <> '_'" : ''));
                $insert = nibeBackupInserter($pdo, $table, $names);
            } elseif ($item[0] === 'row') {
                $row = $item[1];
                if ($nameIdx !== null && $nameIdx !== false && substr((string)$row[$nameIdx], 0, 1) === '_') {
                    continue;
                }
                $values = [];
                foreach ($use as $i => $col) {
                    $v = $row[$i];
                    if ($v === null && $col['notnull']) {
                        $v = $col['number'] ? 0 : '';
                    }
                    $values[] = is_bool($v) ? (int)$v : $v;
                }
                $batch[] = $values;
                if (count($batch) >= $batchSize) {
                    $flush();
                }
            }
        }
        $flush();

        if ($controlOff) {
            $stmt = $pdo->prepare('INSERT INTO `nibe_settings` (`name`, `value`) VALUES (?, ?) ' . nibeDbOnDuplicateValue('name'));
            $stmt->execute(['CONTROL_ENABLED', 'false']);
        }
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        try {
            $pdo->exec('ROLLBACK');
        } catch (Throwable $ignored) {
        }
        throw $e;
    }
    debugLog('Sicherung wiederhergestellt', ['zeilen' => $total, 'doppelt' => $skipped], 'DB');
    return ['rows' => $total, 'skipped' => $skipped];
}

/** Liefert eine Funktion, die mehrere Zeilen einfügt und [eingefügt, doppelt] zurückgibt */
function nibeBackupInserter(PDO $pdo, string $table, array $cols): callable {
    $prepared = [];
    $run = function (array $rows) use ($pdo, $table, $cols, &$prepared) {
        $n = count($rows);
        if (!isset($prepared[$n])) {
            $one = '(' . implode(',', array_fill(0, count($cols), '?')) . ')';
            $prepared[$n] = $pdo->prepare("INSERT INTO `$table` (`" . implode('`, `', $cols) . '`) VALUES '
                . implode(',', array_fill(0, $n, $one)));
        }
        $prepared[$n]->execute(array_merge(...$rows));
    };
    // Ältere Datenbanken ohne eindeutige Schlüssel können doppelte Zeilen enthalten
    $isDuplicate = fn(PDOException $e) => in_array($e->errorInfo[1] ?? 0, [1062, 19], true)
        && preg_match('/duplicate|unique/i', $e->getMessage());
    return function (array $rows) use ($run, $isDuplicate) {
        try {
            $run($rows);
            return [count($rows), 0];
        } catch (PDOException $e) {
            if (!$isDuplicate($e)) {
                throw $e;
            }
        }
        $done = 0;
        foreach ($rows as $row) {
            try {
                $run([$row]);
                $done++;
            } catch (PDOException $e) {
                if (!$isDuplicate($e)) {
                    throw $e;
                }
            }
        }
        return [$done, count($rows) - $done];
    };
}

// ============================================================================
// Datenbank wechseln
// ============================================================================

/** Was spricht gegen einen Wechsel? Leerer Text = es kann losgehen */
function nibeBackupSwitchProblem(string $to): string {
    if ($to === 'mysql') {
        if (!nibeDbHasMysqlConfig()) {
            return 'In der ' . (nibeIsDocker() ? '.env' : 'config.php') . ' sind keine Zugangsdaten für MariaDB/MySQL eingetragen.';
        }
        return in_array('mysql', PDO::getAvailableDrivers(), true) ? '' : 'Es fehlt die PHP-Erweiterung pdo_mysql.';
    }
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        return 'Es fehlt die PHP-Erweiterung pdo_sqlite. Debian/Ubuntu: sudo apt install php-sqlite3, danach den Webserver neu starten.';
    }
    if (!is_writable(dirname(nibeDbChoiceFile()))) {
        return 'Der Webserver darf nicht in den Ordner ' . dirname(nibeDbChoiceFile()) . ' schreiben.';
    }
    // Cronjobs, die unter einem anderen Benutzer laufen, kämen nicht an die SQLite-Datei
    if (function_exists('posix_geteuid')) {
        $owner = posix_getpwuid((int)fileowner(nibeDataDir()))['name'] ?? '';
        $scripts = ['monitor' => 'notification-monitor.php', 'control' => 'control-cron.php'];
        $wrong = [];
        foreach (nibeCronUsers(getDbConnection()) as $script => [$user, $time]) {
            if ($time > time() - 7200 && $user !== 'root' && $user !== $owner) {
                $wrong[] = $scripts[$script] . ' (Benutzer „' . $user . '“)';
            }
        }
        if ($wrong) {
            return 'Diese Cronjobs laufen nicht als Benutzer des Webservers und dürften nicht in die SQLite-Datei schreiben: '
                . implode(', ', $wrong) . '. Bitte mit „sudo crontab -u ' . $owner . ' -e“ dort eintragen und die alten Einträge '
                . 'entfernen. Bis zu zwei Stunden nach dem letzten alten Lauf bleibt dieser Hinweis stehen, der erste neue Lauf löscht ihn sofort.';
        }
    }
    return '';
}

/**
 * Wechselt die Datenbank: sichern, in die andere Datenbank einspielen, erst danach umstellen.
 * Geht etwas schief, läuft NibeAPI unverändert mit der bisherigen Datenbank weiter.
 */
function nibeBackupSwitch(string $to): array {
    return nibeBackupExclusive(function () use ($to) {
        $from = nibeDbType();
        if ($to === $from) {
            throw new Exception(nibeDbLabel() . ' wird bereits benutzt.');
        }
        if (($problem = nibeBackupSwitchProblem($to)) !== '') {
            throw new Exception($problem);
        }
        $pass = nibeBackupPassphrase(nibeBackupConfig());
        $tmp = null;
        try {
            $backup = nibeBackupCreate('manual', $pass);
            [$id] = nibeBackupOpen(nibeBackupDir() . '/' . $backup['name'], $pass);
            $tmp = nibeBackupTemp($id);
            [, $meta] = nibeSettingsReadRows(getDbConnection());

            nibeDbType($to);
            $target = getDbConnection();
            if (!in_array('nibe_datenpunkte', nibeDbTables($target), true)) {
                throw new Exception('In der Datenbank ' . DB_NAME . ' fehlen die Tabellen. Bitte zuerst db_nibeapi.sql importieren.');
            }
            ensureExtensionTables();
            if (nibeBackupHasData()) { // Stand von einem früheren Wechsel, wird gleich ersetzt
                nibeBackupCreate('safety', $pass);
            }
            $r = nibeBackupApply($tmp, false);
            nibeSettingsSave($meta);
            if ($to === 'mysql') {
                nibeDbMovedTo($target, '');
            }
            nibeDbSaveChoice($to);
        } catch (Throwable $e) {
            nibeDbType($from);
            debugLog('Datenbankwechsel fehlgeschlagen', ['ziel' => $to, 'error' => $e->getMessage()], 'ERROR');
            throw new Exception('Der Wechsel ist fehlgeschlagen, es wird weiter ' . nibeDbLabel() . ' benutzt: ' . $e->getMessage());
        } finally {
            if ($tmp !== null) {
                @unlink($tmp);
            }
        }
        if ($to === 'sqlite') {
            nibeDbType('mysql');
            try {
                nibeDbMovedTo(nibeDbConnect(), 'sqlite');
            } catch (Throwable $e) { // nur ein Hinweis für Cronjobs
            }
            nibeDbType('sqlite');
        }
        debugLog('Datenbank gewechselt', ['von' => $from, 'nach' => $to, 'zeilen' => $r['rows']], 'DB');
        return $r;
    });
}

// ============================================================================
// Ablauf: sichern, übertragen, aufräumen
// ============================================================================

/** Sichert, kopiert auf den Server und wendet die Löschregeln an. Gelöscht wird nur nach einer guten Sicherung. */
function nibeBackupRun(string $kind): array {
    return nibeBackupExclusive(function () use ($kind) {
        $cfg = nibeBackupConfig();
        try {
            $file = nibeBackupCreate($kind, nibeBackupPassphrase($cfg));
        } catch (Throwable $e) {
            nibeBackupUpdate(function (array &$c) use ($e) {
                $c['state']['error'] = $e->getMessage();
            });
            debugLog('Datensicherung fehlgeschlagen', ['error' => $e->getMessage()], 'ERROR');
            throw $e;
        }
        nibeBackupUpdate(function (array &$c) use ($file, $kind) {
            $c['state']['error'] = '';
            $c['state']['last_ok'] = time();
            if ($kind === 'auto') {
                $c['state']['last_auto'] = time();
            }
            if ($c['server']['enabled']) {
                $c['state']['pending'][] = $file['name'];
            }
        });
        if ($cfg['server']['enabled']) {
            nibeBackupUploadPending(); // vor dem Aufräumen, damit nichts verloren geht
        }
        foreach (nibeBackupExpired(nibeBackupList(), $cfg['keep']) as $name) {
            @unlink(nibeBackupDir() . '/' . $name);
        }
        debugLog('Datensicherung erstellt', ['datei' => $file['name'], 'bytes' => $file['size']], 'DB');
        return $file;
    });
}

/** Kopiert ausstehende Sicherungen auf den Server. Fehler werden gespeichert, nicht geworfen. */
function nibeBackupUploadPending(): void {
    $error = '';
    try {
        $cfg = nibeBackupConfig();
        $remote = new NibeBackupRemote($cfg);
        foreach ($cfg['state']['pending'] as $name) {
            $path = nibeBackupDir() . '/' . $name;
            if (is_file($path)) {
                $remote->put($path, $name);
            }
            nibeBackupUpdate(function (array &$c) use ($name) {
                $c['state']['pending'] = array_values(array_diff($c['state']['pending'], [$name]));
            });
        }
        foreach (nibeBackupExpired($remote->list(), $cfg['server']['keep']) as $name) {
            $remote->delete($name);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
        debugLog('Datensicherung: Übertragung zum Server fehlgeschlagen', ['error' => $error], 'ERROR');
    }
    nibeBackupUpdate(function (array &$c) use ($error) {
        $c['state']['upload_try'] = time();
        $c['state']['upload_error'] = $error;
        if ($error === '') {
            $c['state']['upload_ok'] = time();
        }
    });
}

// ============================================================================
// Automatik
// ============================================================================

/** Letzter ($next = false) oder nächster geplanter Zeitpunkt */
function nibeBackupScheduled(array $schedule, int $now, bool $next = false): int {
    [$h, $m] = array_map('intval', explode(':', $schedule['time']));
    for ($d = 0; $d <= 8; $d++) {
        $t = (new DateTime('@' . $now))->setTimezone(new DateTimeZone(date_default_timezone_get()))
            ->modify(($next ? '+' : '-') . $d . ' days')->setTime($h, $m);
        $ts = $t->getTimestamp();
        if (($next ? $ts > $now : $ts <= $now)
            && ((int)$schedule['weekday'] === 0 || (int)$t->format('N') === (int)$schedule['weekday'])) {
            return $ts;
        }
    }
    return 0;
}

/**
 * Wird bei jedem Durchlauf von notification-monitor.php aufgerufen und sichert, wenn es Zeit ist.
 * Ein verpasster Termin wird nachgeholt, nach einem Fehler wird es stündlich erneut versucht.
 *
 * $notify(string $text): bool versendet eine Nachricht über E-Mail/Telegram
 */
function nibeBackupTick(callable $notify): void {
    try {
        $dir = nibeDataDir();
    } catch (Throwable $e) {
        return; // noch nicht eingerichtet, die Seite Datensicherung zeigt, was zu tun ist
    }
    try {
        if (!is_writable($dir)) {
            throw new Exception('Der Cronjob läuft als Benutzer „' . nibeProcessUser() . '“ und darf nicht in den Ordner '
                . $dir . ' schreiben. Er muss als derselbe Benutzer laufen wie der Webserver (oder als root).');
        }
        nibeBackupCronStatus('');
        $cfg = nibeBackupConfig();
        $now = time();
        $st = $cfg['state'];
        if ($cfg['schedule']['enabled'] && $st['last_auto'] < nibeBackupScheduled($cfg['schedule'], $now)
            && $now - $st['last_try'] >= 3600 && nibeBackupHasData()) {
            nibeBackupUpdate(function (array &$c) use ($now) {
                $c['state']['last_try'] = $now;
            });
            try {
                nibeBackupRun('auto');
            } catch (Throwable $e) {
                nibeBackupUpdate(function (array &$c) use ($e) {
                    $c['state']['error'] = $e->getMessage();
                });
            }
        } elseif ($cfg['server']['enabled'] && $st['pending'] && $now - $st['upload_try'] >= 3600) {
            nibeBackupExclusive('nibeBackupUploadPending');
        }

        // Bei Problemen benachrichtigen: sofort und danach einmal am Tag
        $cfg = nibeBackupConfig();
        $st = $cfg['state'];
        $problem = $st['error'] !== '' ? 'Die Datensicherung ist fehlgeschlagen: ' . $st['error']
            : ($cfg['server']['enabled'] && $st['upload_error'] !== ''
                ? 'Die Datensicherung wurde nicht auf den Sicherungsserver kopiert: ' . $st['upload_error'] : '');
        if ($problem === '' && $st['notified'] > 0) {
            nibeBackupUpdate(function (array &$c) {
                $c['state']['notified'] = 0;
            });
        } elseif ($problem !== '' && $cfg['notify'] && $now - $st['notified'] >= 86400 && $notify($problem)) {
            nibeBackupUpdate(function (array &$c) use ($now) {
                $c['state']['notified'] = $now;
            });
        }
    } catch (Throwable $e) {
        nibeBackupCronStatus($e->getMessage());
        debugLog('Automatische Datensicherung', ['error' => $e->getMessage()], 'ERROR');
    }
}

/** Eine leere Datenbank (neue Installation) wird nicht automatisch gesichert, sie würde gute Sicherungen verdrängen */
function nibeBackupHasData(): bool {
    return (bool)getDbConnection()->query('SELECT 1 FROM nibe_datenpunkte LIMIT 1')->fetchColumn();
}

/** Hinweis des Cronjobs für die Weboberfläche, liegt in der Datenbank (das Datenverzeichnis ist ja gerade nicht beschreibbar) */
function nibeBackupCronStatus(?string $error = null): string {
    try {
        $pdo = getDbConnection();
        $old = (string)$pdo->query("SELECT value FROM nibe_system_config WHERE config_key = 'backup_cron_error'")->fetchColumn();
        if ($error !== null && $error !== $old) {
            $pdo->prepare("INSERT INTO nibe_system_config (config_key, value) VALUES ('backup_cron_error', ?) "
                . nibeDbOnDuplicateValue('config_key'))->execute([$error]);
        }
        return $old;
    } catch (Throwable $e) {
        return '';
    }
}

/** Gibt es ein Problem, auf das die Weboberfläche hinweisen soll? */
function nibeBackupFailed(): bool {
    try {
        $c = nibeBackupConfig();
        return $c['state']['error'] !== '' || ($c['server']['enabled'] && $c['state']['upload_error'] !== '');
    } catch (Throwable $e) {
        return false;
    }
}
