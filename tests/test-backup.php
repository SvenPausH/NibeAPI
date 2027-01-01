<?php
/**
 * Test der Datensicherung, läuft mit MariaDB/MySQL und SQLite (je nach config.php).
 *   php tests/test-backup.php                    alles mit der eingestellten Datenbank
 *   php tests/test-backup.php --export=DATEI     zusätzlich die Test-Sicherung ablegen ...
 *   php tests/test-backup.php --import=DATEI     ... und mit der anderen Datenbank einspielen und vergleichen
 * ACHTUNG: überschreibt den Inhalt der konfigurierten Datenbank!
 */
const NIBE_NO_AUTH = true;
require_once __DIR__ . '/../nibeapi/bootstrap.php';
require_once __DIR__ . '/../nibeapi/functions.php';
require_once __DIR__ . '/../nibeapi/database.php';
require_once __DIR__ . '/../nibeapi/selections.php';
require_once __DIR__ . '/../nibeapi/control-engine.php';
require_once __DIR__ . '/../nibeapi/backup-lib.php';

$opt = getopt('', ['export:', 'import:']);
$pass = 0; $fail = 0;
function ok($cond, $label) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  \033[32m✔\033[0m $label\n"; }
    else { $fail++; echo "  \033[31m✘ $label\033[0m\n"; }
}
function section($t) { echo "\n\033[1m$t\033[0m\n"; }
function throws(callable $f, string $needle, string $label) {
    try { $f(); ok(false, $label . ' (keine Ausnahme)'); }
    catch (Throwable $e) { ok(stripos($e->getMessage(), $needle) !== false, $label . '  [' . $e->getMessage() . ']'); }
}
/** Inhalt aller Tabellen, unabhängig von Reihenfolge und Zahlendarstellung (1.500 = 1.5) */
function content(): array {
    $out = [];
    foreach (NIBE_BACKUP_TABLES as $t) {
        $rows = getDbConnection()->query("SELECT * FROM `$t`")->fetchAll();
        foreach ($rows as &$r) {
            ksort($r);
            $r = json_encode(array_map(fn($v) => is_numeric($v) ? (string)(float)$v : $v, $r), JSON_UNESCAPED_UNICODE);
        }
        unset($r);
        if ($t === 'nibe_settings') {
            $rows = array_filter($rows, fn($r) => strpos($r, '"name":"_') === false);
        }
        sort($rows);
        $out[$t] = $rows;
    }
    return $out;
}
function restoreFile(string $path, string $pw = '', bool $off = false): array {
    [$id] = nibeBackupOpen($path, $pw);
    try { return nibeBackupRestore(nibeBackupTemp($id), $off); } finally { @unlink(nibeBackupTemp($id)); }
}
$pdo = getDbConnection();
echo 'Datenbank: ' . nibeDbLabel() . "\n";

if (isset($opt['import'])) {
    section('Sicherung aus der anderen Datenbank');
    restoreFile($opt['import']);
    $expected = json_decode(file_get_contents($opt['import'] . '.json'), true);
    $now = content();
    foreach ($expected as $t => $rows) {
        ok($rows === $now[$t], $t . ': ' . count($rows) . ' Datensätze gleich');
    }
    $id = controlSaveRule(null, ['name' => 'Neu', 'wochentage' => [1], 'zeit_von' => '08:00', 'zeit_bis' => '09:00',
        'dann' => [['deviceId' => 0, 'api_id' => 4, 'wert' => 1]]]);
    ok($id > 7, "neue Einträge bekommen eine freie Nummer (#$id)");
    echo "\n$pass bestanden, $fail fehlgeschlagen\n";
    exit($fail ? 1 : 0);
}

section('Testdaten');
ensureExtensionTables();
foreach (array_reverse(NIBE_BACKUP_TABLES) as $t) {
    if ($t !== 'nibe_settings') { $pdo->exec("DELETE FROM `$t`"); }
}
saveDevice(['deviceIndex' => 0, 'product' => ['serialNumber' => 'S0', 'name' => 'S2125', 'manufacturer' => 'NIBE', 'firmwareId' => 'n']]);
saveDevice(['deviceIndex' => 1, 'product' => ['serialNumber' => 'S1', 'name' => 'S135', 'manufacturer' => 'NIBE', 'firmwareId' => 'n']]);
$points = [];
foreach ([4 => 'Außentemperatur „BT1“', 781 => "Gradminuten; DROP TABLE '`\"\\", 6001 => "Zeile\nzwei\t😀"] as $id => $title) {
    $points[] = ['variableid' => $id, 'modbusregisterid' => $id + 1, 'title' => $title, 'modbusregistertype' => 'MODBUS_HOLDING_REGISTER',
                 'isWritable' => true, 'rawvalue' => -$id];
}
saveAllDatapoints($points, 0);
logValueChanges($points, 0);
saveMenupunkt(4, '1.30.1');
saveNotification(0, ['alarmId' => 5, 'description' => 'Fühler', 'header' => 'Alarm', 'severity' => 2, 'time' => '2026-11-02 13:38:06', 'equipName' => 'x']);
saveSelection(null, 'Heizung Übersicht', 0, [4, 781]);
$pdo->exec("INSERT INTO nibe_regeln (id, name) VALUES (7, 'Platzhalter')");
$rule = controlSaveRule(7, ['name' => 'S135 nachts', 'aktiv' => 1, 'wochentage' => [1, 5], 'zeit_von' => '22:00', 'zeit_bis' => '06:00',
    'bedingungen' => [['api_id' => 781, 'operator' => '<', 'vergleichswert' => '-200,5', 'hysterese' => 50]],
    'dann' => [['deviceId' => 1, 'api_id' => 6001, 'wert' => 1.25]], 'sonst' => [['deviceId' => 1, 'api_id' => 6001, 'wert' => 0]]]);
controlLog(controlLoadRules()[0], 'dann', 1, 6001, 0, 1.25, 'gesendet', 'Test', new DateTime('2026-11-25 23:30'));
nibeSettingsSave(['CONTROL_ENABLED' => true, 'NOTIFY_SMTP_PASSWORD' => 'geheim"\'ß', 'HIDE_VALUES' => ['-3.276', '-320000']]);
$pdo->beginTransaction(); // größere Historie
$ins = $pdo->prepare('INSERT INTO nibe_datenpunkte_log (deviceId, nibe_datenpunkte_id, wert, cwna, zeitstempel) VALUES (?, ?, ?, ?, ?)');
$dp = $pdo->query('SELECT id FROM nibe_datenpunkte WHERE api_id = 4')->fetchColumn();
for ($i = 0; $i < 1000; $i++) { $ins->execute([1, $dp, $i, ['', 'X', 'R', 'I'][$i % 4], date('Y-m-d H:i:s', 1790000000 + $i * 60)]); }
$pdo->commit();
$before = content();
ok(count($before['nibe_datenpunkte_log']) === 1003, 'Testdaten angelegt');

section('Import von Nibe-Logdateien');
$log = "Zeit\tTag\tId\tWert\n2026-01-01 10:00:00\tTest\t4711\t5\r\n2026-01-01 10:01:00\tTest\t4711\t-6\nkaputt\n";
$r = importLogData($log, 'x.txt', 1);
ok($r['importedRecords'] === 2 && count($r['failedRecords']) === 1 && $r['newMasterRecords'] === 1, 'gute Zeilen übernommen, kaputte gemeldet');
$rows = $pdo->query("SELECT l.deviceId, l.wert FROM nibe_datenpunkte_log l JOIN nibe_datenpunkte p ON p.id = l.nibe_datenpunkte_id
    WHERE p.api_id = 4711 AND l.cwna = 'I' ORDER BY l.wert")->fetchAll();
ok(array_map(fn($x) => [(int)$x['deviceId'], (int)$x['wert']], $rows) === [[1, -6], [1, 5]], 'Werte gehören zum gewählten Gerät');
throws(fn() => importLogData($log, 'x.txt', 99), 'noch nicht gespeichert', 'unbekanntes Gerät abgelehnt');
$pdo->exec('DELETE FROM nibe_datenpunkte WHERE api_id = 4711');

section('Sichern und wiederherstellen');
$f = nibeBackupCreate('manual', '');
$path = nibeBackupDir() . '/' . $f['name'];
$info = nibeBackupInspect($path);
ok($f['size'] > 0 && $info['counts']['nibe_datenpunkte_log'] === 1003, 'Sicherung erstellt und vollständig');
ok($info['devices'] === ['S2125', 'S135'] && $info['rules_active'] === 1 && $info['control'] === true, 'Vorschau zeigt Geräte, Regeln und Steuerung');
ok(content() === $before, 'Sichern ändert nichts');
if (isset($opt['export'])) {
    copy($path, $opt['export']);
    file_put_contents($opt['export'] . '.json', json_encode($before));
}
nibeSettingsSave(['_eigene_angabe' => 1, 'LANGUAGE' => 'en']);
controlDeleteRule($rule);
$pdo->exec('DELETE FROM nibe_device');
ok(content() !== $before, 'Daten verändert');
$r = restoreFile($path);
ok(content() === $before, 'Wiederherstellung ergibt genau den alten Stand');
ok($r['skipped'] === 0 && is_file(nibeBackupDir() . '/' . $r['safety']), 'vorher wurde eine Sicherheitskopie angelegt');
ok($pdo->query("SELECT COUNT(*) FROM nibe_settings WHERE name = '_eigene_angabe'")->fetchColumn() == 1, 'Angaben zu dieser Installation bleiben erhalten');
restoreFile($path, '', true);
ok($pdo->query("SELECT value FROM nibe_settings WHERE name = 'CONTROL_ENABLED'")->fetchColumn() === 'false', 'Steuerung wird auf Wunsch ausgeschaltet');
restoreFile($path);

if (nibeDbHasMysqlConfig()) { // braucht beide Datenbanken
    section('Datenbank wechseln');
    $from = nibeDbType();
    $to = $from === 'mysql' ? 'sqlite' : 'mysql';
    $meta = nibeSettingsReadRows(getDbConnection())[1];
    nibeBackupSwitch($to);
    ok(nibeDbType() === $to && content() === $before, 'alle Daten sind in ' . nibeDbLabel());
    ok(nibeSettingsReadRows(getDbConnection())[1] == $meta, 'auch die Angaben zu dieser Installation');
    $check = fn() => shell_exec('php -r ' . escapeshellarg('const NIBE_NO_AUTH = true; require "' . __DIR__ . '/../nibeapi/bootstrap.php"; echo nibeDbType(), LANGUAGE;'));
    ok($check() === $to . LANGUAGE, 'der nächste Aufruf benutzt ' . nibeDbLabel());
    throws(fn() => nibeBackupSwitch($to), 'bereits benutzt', 'doppelter Wechsel abgelehnt');
    getDbConnection()->exec("DELETE FROM nibe_regel_log");
    $changed = content();
    nibeBackupSwitch($from);
    ok(nibeDbType() === $from && content() === $changed, 'zurückgewechselt, mit den neueren Daten');
    restoreFile($path);
    $pdo = getDbConnection();
    unlink(nibeDbChoiceFile());
}

section('Verschlüsselung');
$pw = 'ein langer Satz mit ß';
$enc = nibeBackupCreate('manual', $pw);
$encPath = nibeBackupDir() . '/' . $enc['name'];
throws(fn() => nibeBackupOpen($encPath, ''), 'Passphrase angeben', 'ohne Passphrase abgelehnt');
throws(fn() => nibeBackupOpen($encPath, 'falsche Passphrase'), 'passt nicht', 'falsche Passphrase abgelehnt');
restoreFile($encPath, $pw);
ok(content() === $before, 'verschlüsselte Sicherung wiederhergestellt');
$out = shell_exec('openssl enc -d -aes-256-cbc -pbkdf2 -iter 200000 -pass ' . escapeshellarg('pass:' . $pw) . ' -in ' . escapeshellarg($encPath) . ' | gunzip | head -c 16');
ok($out === '{"app":"NibeAPI"', 'mit openssl und gunzip lesbar');
foreach ([0, 1, 15, 16, 17, 1048575, 1048576, 1048577, 2097152] as $n) { // Blockgrenzen
    $a = nibeBackupTemp(); $data = "\x1f\x8b" . random_bytes($n + 1);
    file_put_contents($a, $data); nibeBackupEncrypt($a, "$a-1", $pw); nibeBackupDecrypt("$a-1", "$a-2", $pw);
    if (file_get_contents("$a-2") !== $data) { ok(false, "Verschlüsselung mit $n Bytes"); }
    array_map('unlink', [$a, "$a-1", "$a-2"]);
}

section('Beschädigte und fremde Dateien');
$bytes = file_get_contents($path);
$bad = function (string $data, string $label, string $needle = 'keine vollständige') {
    $t = nibeBackupTemp();
    file_put_contents($t, $data);
    throws(fn() => nibeBackupOpen($t, ''), $needle, $label);
    unlink($t);
};
$bad(substr($bytes, 0, (int)(strlen($bytes) / 2)), 'abgeschnittene Datei');
$bad(substr($bytes, 0, -8) . strrev(substr($bytes, -8)), 'falsche Prüfsumme');
$bad('CREATE TABLE x;', 'SQL-Datei');
$bad(gzencode("CREATE TABLE x;\n"), 'gepackte SQL-Datei');
$lines = explode("\n", gzdecode($bytes));
$bad(gzencode(implode("\n", array_diff_key($lines, [5 => 1]))), 'fehlende Zeile');
$bad(gzencode(str_replace('"nibe_device"', '"mysql.user"', gzdecode($bytes))), 'unbekannte Tabelle');
$bad(gzencode(str_replace('"aidMode"', '"a`) --"', gzdecode($bytes))), 'manipulierter Spaltenname');
$bad(gzencode(str_replace('"format":1', '"format":9', gzdecode($bytes))), 'neueres Format', 'neueren NibeAPI');
ok(content() === $before, 'Datenbank unverändert');

$t = nibeBackupTemp(); // gültiger Aufbau, aber ein Wert, den die Datenbank ablehnt (Status der letzten Tabelle)
file_put_contents($t, gzencode(str_replace('"gesendet"', '"' . str_repeat('x', 300) . '"', gzdecode($bytes))));
throws(fn() => restoreFile($t), 'bisherige Stand ist unverändert', 'Fehler mitten im Einspielen');
unlink($t);
ok(content() === $before, 'nach dem Fehler ist alles beim Alten');

section('Dateinamen und Aufbewahrung');
foreach (['../nibeapi-20261228T120000Z-auto.jsonl.gz', "nibeapi-20261228T120000Z-auto.jsonl.gz\n", 'config.php', 'nibeapi-20261228T120000Z-auto.jsonl.gz/x'] as $n) {
    ok(nibeBackupParseName($n) === null, 'abgelehnt: ' . json_encode($n));
}
$all = [];
for ($i = 0; $i < 400; $i++) { $all[] = nibeBackupParseName('nibeapi-' . gmdate('Ymd\THis\Z', 1798426800 - $i * 86400) . '-auto.jsonl.gz'); }
$left = 400 - count(nibeBackupExpired($all, ['daily' => 7, 'weekly' => 4, 'monthly' => 6]));
ok($left >= 13 && $left <= 17, "400 tägliche Sicherungen: $left bleiben");
ok(nibeBackupExpired([['kind' => 'manual', 'created' => 0, 'name' => 'a']], ['daily' => 1, 'weekly' => 0, 'monthly' => 0]) === [], 'manuelle bleiben immer');

section('Zeitplan');
date_default_timezone_set('Europe/Berlin');
$at = fn($s) => (new DateTime($s))->getTimestamp();
$daily = ['weekday' => 0, 'time' => '03:00'];
ok(nibeBackupScheduled($daily, $at('2026-12-28 02:59')) === $at('2026-12-27 03:00'), 'vor 3 Uhr zählt der Vortag');
ok(nibeBackupScheduled($daily, $at('2026-12-28 03:00')) === $at('2026-12-28 03:00'), 'um 3 Uhr ist die Sicherung fällig');
ok(nibeBackupScheduled(['weekday' => 7, 'time' => '03:00'], $at('2026-12-28 12:00'), true) === $at('2027-01-03 03:00'), 'nächster Sonntag');
ok(nibeBackupScheduled($daily, $at('2026-10-25 12:00')) === $at('2026-10-25 03:00'), 'Zeitumstellung');

nibeBackupUpdate(function (array &$c) { $c['schedule']['enabled'] = true; $c['state']['last_auto'] = 0; $c['state']['last_try'] = 0; $c['state']['error'] = ''; });
$auto = fn() => count(array_filter(nibeBackupList(), fn($f) => $f['kind'] === 'auto'));
foreach (nibeBackupList() as $f) { if ($f['kind'] === 'auto') { unlink(nibeBackupDir() . '/' . $f['name']); } } // von früheren Testläufen
$n = $auto();
$msgs = [];
$notify = function ($t) use (&$msgs) { $msgs[] = $t; return true; };
nibeBackupTick($notify); nibeBackupTick($notify);
ok($auto() === $n + 1 && !$msgs, 'Automatik sichert einmal und nicht bei jedem Durchlauf');
nibeBackupUpdate(function (array &$c) { $c['state']['error'] = 'Testfehler'; $c['state']['notified'] = 0; });
nibeBackupTick($notify); nibeBackupTick($notify);
ok(count($msgs) === 1, 'Fehler wird einmal gemeldet');
nibeBackupUpdate(function (array &$c) { $c['state']['error'] = ''; });
ok(!glob(nibeBackupDir() . '/.tmp-*'), 'keine temporären Dateien übrig');

echo "\n" . ($fail ? "\033[31m" : "\033[32m") . "$pass bestanden, $fail fehlgeschlagen\033[0m\n";
exit($fail ? 1 : 0);
