<?php
/**
 * Integrationstest der Steuerung gegen die Mock-API und eine echte MariaDB.
 *   php -S 127.0.0.1:8443 tests/mock-nibe-api.php &
 *   php tests/test-control.php
 * ACHTUNG: leert die Tabellen nibe_regeln*, nibe_auswahl* der konfigurierten Datenbank!
 */
const NIBE_NO_AUTH = true;
require_once __DIR__ . '/../nibeapi/bootstrap.php';
require_once __DIR__ . '/../nibeapi/functions.php';
require_once __DIR__ . '/../nibeapi/database.php';
require_once __DIR__ . '/../nibeapi/selections.php';
require_once __DIR__ . '/../nibeapi/control-engine.php';

$mock = 'http://127.0.0.1:8443';
$pass = 0; $fail = 0;
function ok($cond, $label) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  \033[32m✔\033[0m $label\n"; }
    else { $fail++; echo "  \033[31m✘ $label\033[0m\n"; }
}
function section($t) { echo "\n\033[1m$t\033[0m\n"; }
function mock($path) { global $mock; return file_get_contents($mock . $path); }
function setRaw($dev, $id, $raw) { mock("/mock/set?device=$dev&id=$id&raw=$raw"); controlClearPointCache(); }
function rawOf($dev, $id) { controlClearPointCache(); return controlGetPoint($dev, $id)['raw']; }
function writes() { $f = __DIR__ . '/mock-writes.log'; return is_file($f) ? count(file($f)) : 0; }
function run($when, $dry = false) {
    controlClearPointCache();
    $msgs = [];
    $r = controlRun(['now' => new DateTime($when), 'dryRun' => $dry, 'log' => function ($m, $t = '') use (&$msgs) { $msgs[] = "$t $m"; }]);
    $r['msgs'] = $msgs;
    return $r;
}
function ruleState($id) {
    $s = getDbConnection()->prepare("SELECT letzter_zweig, letzter_wechsel FROM nibe_regeln WHERE id=?");
    $s->execute([$id]);
    return $s->fetch();
}

// ---------------------------------------------------------------- Vorbereitung
mock('/mock/reset'); mock('/mock/ok');
ensureExtensionTables();
$pdo = getDbConnection();
foreach (['nibe_regel_log', 'nibe_regel_aktionen', 'nibe_regel_bedingungen', 'nibe_regeln', 'nibe_auswahl_punkte', 'nibe_auswahl'] as $t) {
    $pdo->exec("DELETE FROM $t");
}
foreach (discoverDevices() as $d) { saveDevice($d); }
foreach ([0, 1] as $dev) {
    $raw = json_decode(fetchApiData(API_BASE_URL . "/api/v1/devices/$dev/points", API_KEY, API_USERNAME, API_PASSWORD), true);
    saveAllDatapoints(processApiData($raw, $dev), $dev);
}

// ---------------------------------------------------------------- Zeitfenster
section('Zeitfenster und Wochentage');
$mk = fn($von, $bis, $days) => ['wochentage' => $days, 'zeit_von' => $von, 'zeit_bis' => $bis];
$at = fn($s) => new DateTime($s);   // 2026-11-23 ist ein Montag
$r = $mk('08:00', '16:00', '1,2,3');
ok(controlInWindow($r, $at('2026-11-23 08:00')), 'Mo 08:00 liegt im Fenster (Start inklusive)');
ok(!controlInWindow($r, $at('2026-11-23 16:00')), 'Mo 16:00 liegt nicht mehr im Fenster (Ende exklusive)');
ok(!controlInWindow($r, $at('2026-11-26 10:00')), 'Do 10:00: Wochentag nicht gewählt');
$r = $mk('22:00', '06:00', '5');   // nur Freitag
ok(controlInWindow($r, $at('2026-11-27 23:00')), 'Fr 23:00 liegt im Nachtfenster');
ok(controlInWindow($r, $at('2026-11-28 02:00')), 'Sa 02:00 gehört noch zum Freitag-Fenster');
ok(!controlInWindow($r, $at('2026-11-27 02:00')), 'Fr 02:00 gehört zum Donnerstag - nicht gewählt');
ok(!controlInWindow($r, $at('2026-11-28 23:00')), 'Sa 23:00 nicht gewählt');
$r = $mk('22:00', '06:00', '7');   // nur Sonntag -> Montag früh gehört dazu
ok(controlInWindow($r, $at('2026-11-23 03:00')), 'Mo 03:00 gehört zum Sonntag-Fenster (Wochenumbruch)');
$r = $mk('00:00', '00:00', '1,2,3,4,5,6,7');
ok(controlInWindow($r, $at('2026-11-26 13:37')), 'von = bis bedeutet ganztägig');

// ---------------------------------------------------------------- Validierung
section('Eingabe-Validierung');
$base = ['name' => 'T', 'wochentage' => [1], 'zeit_von' => '08:00', 'zeit_bis' => '09:00',
         'dann' => [['deviceId' => 1, 'api_id' => 6001, 'wert' => 1]]];
$expectFail = function ($mod, $label) use ($base) {
    try { controlValidateRule(array_replace($base, $mod)); ok(false, $label); }
    catch (Exception $e) { ok(true, $label . '  [' . $e->getMessage() . ']'); }
};
$expectFail(['name' => ' '], 'leerer Name wird abgelehnt');
$expectFail(['wochentage' => []], 'kein Wochentag wird abgelehnt');
$expectFail(['zeit_von' => '25:00'], 'ungültige Uhrzeit wird abgelehnt');
$expectFail(['dann' => []], 'ohne DANN-Aktion wird abgelehnt');
$expectFail(['bedingungen' => [['api_id' => 4, 'operator' => '<', 'vergleichswert' => 'abc']]], 'Vergleichswert muss Zahl sein');
$expectFail(['bedingungen' => [['api_id' => 4, 'operator' => 'LIKE', 'vergleichswert' => 1]]], 'ungültiger Operator wird abgelehnt');
$expectFail(['ausserhalb' => 'sonst'], 'ausserhalb=sonst ohne SONST-Aktion wird abgelehnt');
$expectFail(['dann' => [['api_id' => 6001, 'wert' => 1], ['api_id' => 6001, 'wert' => 2]]], 'doppeltes Ziel im selben Zweig wird abgelehnt');
$v = controlValidateRule(array_replace($base, ['bedingungen' => [['api_id' => 4, 'operator' => '<', 'vergleichswert' => '-2,5']]]));
ok($v['bedingungen'][0]['vergleichswert'] === -2.5, 'Dezimalkomma wird akzeptiert (-2,5)');
$v = controlValidateRule(array_replace($base, ['bedingungen' => [['api_id' => 4, 'operator' => '<', 'vergleichswert' => '1', 'hysterese' => '']]]));
ok($v['bedingungen'][0]['hysterese'] === 0.0, 'leere Hysterese (Formularfeld) bedeutet 0');

// ---------------------------------------------------------------- Szenario
section('Szenario: S135 hilft nachts, S2125 läuft allein sobald es reicht');
// Regel A: Nachts 22-06, alle Tage. WENN GM(S2125) < -200 (Hysterese 50) UND Außen < 0 DANN S135 an SONST S135 aus
$idA = controlSaveRule(null, [
    'name' => 'S135 Nachtunterstützung', 'aktiv' => 1, 'prioritaet' => 100,
    'wochentage' => [1,2,3,4,5,6,7], 'zeit_von' => '22:00', 'zeit_bis' => '06:00',
    'ausserhalb' => 'sonst', 'min_haltezeit' => 30,
    'bedingungen' => [
        ['deviceId' => 0, 'api_id' => 781, 'operator' => '<', 'vergleichswert' => -200, 'hysterese' => 50],
        ['verknuepfung' => 'UND', 'deviceId' => 0, 'api_id' => 4, 'operator' => '<', 'vergleichswert' => 0],
    ],
    'dann'  => [['deviceId' => 1, 'api_id' => 6001, 'wert' => 1]],
    'sonst' => [['deviceId' => 1, 'api_id' => 6001, 'wert' => 0]],
]);
ok($idA > 0, "Regel A angelegt (#$idA)");
// Anfangszustand: GM -300, Außen -5 °C, S135 aus
$w0 = writes();
$r = run('2026-11-25 23:30');   // Mittwoch Nacht
ok($r['sent'] === 1 && rawOf(1, 6001) === 1, 'Nachts, GM -300 & -5°C: S135 wird eingeschaltet');
ok(writes() === $w0 + 1, 'genau ein PATCH an die Anlage');
ok(ruleState($idA)['letzter_zweig'] === 'dann', 'Zustand "dann" gemerkt');
$q = $pdo->query("SELECT cwna FROM nibe_datenpunkte_log WHERE deviceId=1 ORDER BY id DESC LIMIT 1")->fetchColumn();
ok($q === 'R', "Werte-Log markiert die Änderung als Regel (cwna='R')");

$r = run('2026-11-25 23:31');
ok($r['sent'] === 0 && writes() === $w0 + 1, 'Minute später: Wert stimmt schon -> es wird NICHT erneut gesendet');

setRaw(0, 781, -1800);   // GM -180: ohne Hysterese wäre "falsch", mit Hysterese (< -150) bleibt es wahr
$r = run('2026-11-25 23:45');
ok(rawOf(1, 6001) === 1 && $r['sent'] === 0, 'GM -180: Hysterese hält S135 an (kein Flattern)');

setRaw(0, 781, -1000);   // GM -100: Bedingung falsch -> SONST, aber Mindest-Haltezeit 30 min seit 23:30
$r = run('2026-11-25 23:50');
ok(rawOf(1, 6001) === 1 && $r['sent'] === 0, 'GM -100 um 23:50: Mindest-Haltezeit (bis 00:00) verhindert das Abschalten');
$r = run('2026-11-26 00:10');   // Donnerstag früh, Fenster von Mittwoch
ok(rawOf(1, 6001) === 0 && $r['sent'] === 1, 'GM -100 um 00:10: Haltezeit vorbei, S135 wird abgeschaltet');
ok(ruleState($idA)['letzter_zweig'] === 'sonst', 'Zustand "sonst" gemerkt');

// Zwischen -150 und -200 (nicht holding): GM -170 -> bleibt SONST (Hysterese gilt nur im DANN-Zweig)
setRaw(0, 781, -1700);
$r = run('2026-11-26 01:00');
ok(rawOf(1, 6001) === 0, 'GM -170 im SONST-Zustand: kein Einschalten (Schwelle -200 gilt)');

// Wieder schlechter -> an, danach tagsüber (außerhalb) -> SONST wegen ausserhalb=sonst
setRaw(0, 781, -2600);
$r = run('2026-11-26 02:00');
ok(rawOf(1, 6001) === 1, 'GM -260 um 02:00: S135 wieder an');
$r = run('2026-11-26 07:00');
ok(rawOf(1, 6001) === 0, 'Außerhalb des Zeitfensters (07:00): SONST-Aktion schaltet S135 ab');

// Wärmer: Außentemperatur +3 °C -> UND-Bedingung falsch trotz tiefer GM
setRaw(0, 4, 30);
$r = run('2026-11-26 23:00');
ok(rawOf(1, 6001) === 0, 'UND: Außen +3°C verhindert das Einschalten trotz GM -260');
setRaw(0, 4, -50);

// ---------------------------------------------------------------- Ausfall
section('Sicherheit bei Ausfall');
$st = ruleState($idA);
$w = writes();
setRaw(0, 781, -2600);
mock('/mock/fail?device=0');
controlClearPointCache();
$r = run('2026-11-27 23:00');
ok(writes() === $w && $r['sent'] === 0, 'Device 0 offline: Bedingung unbekannt -> es wird nichts gesendet');
ok(ruleState($idA)['letzter_zweig'] === $st['letzter_zweig'], 'Gemerkter Zustand bleibt bei Ausfall unverändert');
mock('/mock/ok');
$r = run('2026-11-27 23:01');
ok(rawOf(1, 6001) === 1, 'Device wieder online: Regel greift wieder');

// ---------------------------------------------------------------- Drosselung
section('Drosselung gegen Dauer-Senden');
setRaw(1, 6001, 0);   // Anlage setzt den Wert zurück
$w = writes();
$r = run('2026-11-27 23:05');
ok($r['throttled'] === 1 && writes() === $w, 'Wert 5 Min nach dem Senden zurückgesetzt: nicht sofort erneut senden');
$r = run('2026-11-27 23:15');
ok($r['sent'] === 1 && rawOf(1, 6001) === 1, 'Nach 10 Minuten: erneuter Versuch');

// ---------------------------------------------------------------- Priorität
section('Priorität bei Konflikt');
$idB = controlSaveRule(null, [
    'name' => 'S135 Sperre (wichtiger)', 'aktiv' => 1, 'prioritaet' => 10,
    'wochentage' => [1,2,3,4,5,6,7], 'zeit_von' => '00:00', 'zeit_bis' => '00:00',
    'dann' => [['deviceId' => 1, 'api_id' => 6001, 'wert' => 0]],
]);
$r = run('2026-11-27 23:30');
ok(rawOf(1, 6001) === 0, 'Regel mit höherer Priorität (10) gewinnt gegen Regel A (100)');
ok($r['overridden'] === 1, 'Regel A wird als übersteuert gemeldet');
controlSetRuleActive($idB, false);

// ---------------------------------------------------------------- Dry-Run, Bereich, Mehrfach
section('Dry-Run, Wertebereich, ODER');
setRaw(1, 6001, 0); setRaw(0, 781, -2600);
$w = writes();
$r = run('2026-11-28 23:00', true);
ok(writes() === $w && rawOf(1, 6001) === 0, 'Dry-Run sendet nichts');

$idC = controlSaveRule(null, [
    'name' => 'Heizkurve zu hoch', 'aktiv' => 1, 'prioritaet' => 50,
    'wochentage' => [1,2,3,4,5,6,7], 'zeit_von' => '00:00', 'zeit_bis' => '00:00',
    'dann' => [['deviceId' => 0, 'api_id' => 5002, 'wert' => 99]],   // erlaubt: 1..15
]);
$r = run('2026-11-28 12:00');
ok(rawOf(0, 5002) === 7 && $r['errors'] >= 1, 'Zielwert außerhalb 1..15 wird abgelehnt, nichts gesendet');
$logged = $pdo->query("SELECT COUNT(*) FROM nibe_regel_log WHERE regel_id=$idC AND status='fehler'")->fetchColumn();
$r = run('2026-11-28 12:01');
$logged2 = $pdo->query("SELECT COUNT(*) FROM nibe_regel_log WHERE regel_id=$idC AND status='fehler'")->fetchColumn();
ok($logged == 1 && $logged2 == 1, 'derselbe Fehler wird nicht jede Minute neu protokolliert');
controlSetRuleActive($idC, false);

$idD = controlSaveRule(null, [
    'name' => 'ODER-Test', 'aktiv' => 1, 'prioritaet' => 60,
    'wochentage' => [1,2,3,4,5,6,7], 'zeit_von' => '00:00', 'zeit_bis' => '00:00',
    'bedingungen' => [
        ['deviceId' => 0, 'api_id' => 4, 'operator' => '>', 'vergleichswert' => 20],            // falsch (-5)
        ['verknuepfung' => 'ODER', 'deviceId' => 0, 'api_id' => 781, 'operator' => '<=', 'vergleichswert' => -100],  // wahr
        ['verknuepfung' => 'UND', 'deviceId' => 0, 'api_id' => 4, 'operator' => '<', 'vergleichswert' => -10],         // falsch
    ],
    'dann' => [['deviceId' => 0, 'api_id' => 5001, 'wert' => 3]],
    'sonst' => [['deviceId' => 0, 'api_id' => 5001, 'wert' => 0]],
]);
// A ODER (B UND C) = falsch ODER (wahr UND falsch) = falsch -> SONST (5001 bleibt 0)
setRaw(0, 5001, 2);
$r = run('2026-11-28 12:02');
ok(rawOf(0, 5001) === 0, 'UND bindet stärker als ODER: A ODER (B UND C) = falsch -> SONST');
setRaw(0, 4, -150);   // jetzt C wahr -> B UND C wahr
$r = run('2026-11-28 12:03');
ok(rawOf(0, 5001) === 3, 'Mit Außen -15°C: (B UND C) wahr -> DANN');
setRaw(0, 4, -50);

// ---------------------------------------------------------------- Regel-Verwaltung
section('Regeln bearbeiten, kopieren, löschen');
$copy = controlDuplicateRule($idA);
$rules = controlLoadRules(false, $copy);
ok(count($rules) === 1 && $rules[0]['aktiv'] === 0 && count($rules[0]['bedingungen']) === 2 && count($rules[0]['sonst']) === 1, 'Kopie ist inaktiv und vollständig');
controlSaveRule($copy, ['name' => 'Kopie geändert', 'wochentage' => [6, 7], 'zeit_von' => '10:00', 'zeit_bis' => '12:00',
    'dann' => [['deviceId' => 1, 'api_id' => 6001, 'wert' => 2]]]);
$rules = controlLoadRules(false, $copy);
ok($rules[0]['name'] === 'Kopie geändert' && $rules[0]['wochentage'] === '6,7' && !$rules[0]['bedingungen'] && !$rules[0]['sonst'], 'Bearbeiten ersetzt Bedingungen und Aktionen');
ok(controlDeleteRule($copy) && !controlLoadRules(false, $copy), 'Löschen entfernt die Regel');
$left = $pdo->query("SELECT COUNT(*) FROM nibe_regel_aktionen WHERE regel_id=$copy")->fetchColumn();
ok($left == 0, 'Aktionen werden per CASCADE mitgelöscht');

// ---------------------------------------------------------------- Lock
section('Lock');
controlReleaseLock();
ok(controlAcquireLock() === true, 'Lock lässt sich setzen');
ok(controlAcquireLock() === false, 'zweiter Lauf wird abgewiesen');
$pdo->exec("UPDATE nibe_system_config SET value='" . (time() - 500) . "' WHERE config_key='control_lock'");
ok(controlAcquireLock() === true, 'abgelaufener Lock (abgestürzter Lauf) wird übernommen');
controlReleaseLock();

// ---------------------------------------------------------------- Auswahlen
section('Gespeicherte Auswahlen');
$s1 = saveSelection(null, 'Heizung Übersicht', 0, [4, 781, 5001, 4]);
$sel = getSelection($s1);
ok($sel['name'] === 'Heizung Übersicht' && $sel['apiIds'] === [4, 781, 5001], 'speichern (Duplikate werden entfernt)');
$s2 = saveSelection(null, 'Nacht', 0, [781]);
ok(count(getSelections(0)) === 2 && count(getSelections(1)) === 0, 'Auswahlen gehören zum Device');
try { saveSelection(null, 'Nacht', 0, [1]); ok(false, 'doppelter Name'); } catch (Exception $e) { ok(true, 'doppelter Name wird abgelehnt'); }
saveSelection(null, 'Nacht', 1, [6001]);
ok(count(getSelections(1)) === 1, 'gleicher Name auf anderem Device ist erlaubt');
saveSelection($s1, 'Heizung Übersicht neu', 0, [4, 5002]);
$sel = getSelection($s1);
ok($sel['name'] === 'Heizung Übersicht neu' && $sel['apiIds'] === [4, 5002], 'bearbeiten: Name und Punkte werden ersetzt');
saveSelection($s1, 'Nur umbenannt', 0, null);
ok(getSelection($s1)['apiIds'] === [4, 5002], 'nur umbenennen lässt die Punkte unverändert');
try { saveSelection($s1, 'Nacht', 0, null); ok(false, 'Umbenennen auf vorhandenen Namen'); } catch (Exception $e) { ok(true, 'Umbenennen auf vorhandenen Namen wird abgelehnt'); }
ok(deleteSelection($s1) && getSelection($s1) === null, 'löschen');
ok($pdo->query("SELECT COUNT(*) FROM nibe_auswahl_punkte WHERE auswahl_id=$s1")->fetchColumn() == 0, 'Punkte werden per CASCADE mitgelöscht');

echo "\n" . ($fail ? "\033[31m" : "\033[32m") . "$pass bestanden, $fail fehlgeschlagen\033[0m\n";
exit($fail ? 1 : 0);
