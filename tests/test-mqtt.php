<?php
/**
 * Test der MQTT-Ausgabe gegen die Mock-API und einen echten Broker (Mosquitto).
 *   php -S 127.0.0.1:8443 tests/mock-nibe-api.php &
 *   mosquitto -p 18830 &
 *   php tests/test-mqtt.php
 * ACHTUNG: ändert Einstellungen und die Tabelle nibe_mqtt_punkte der konfigurierten Datenbank!
 */
const NIBE_NO_AUTH = true;
require_once __DIR__ . '/../nibeapi/bootstrap.php';
require_once __DIR__ . '/../nibeapi/functions.php';
require_once __DIR__ . '/../nibeapi/database.php';
require_once __DIR__ . '/../nibeapi/selections.php';
require_once __DIR__ . '/../nibeapi/influxdb.php';
require_once __DIR__ . '/../nibeapi/mqtt-lib.php';

$pass = 0; $fail = 0;
function ok($cond, $label) {
    global $pass, $fail;
    if ($cond) { $pass++; echo "  \033[32m✔\033[0m $label\n"; }
    else { $fail++; echo "  \033[31m✘ $label\033[0m\n"; }
}
function section($t) { echo "\n\033[1m$t\033[0m\n"; }
function mock($path) { return file_get_contents('http://127.0.0.1:8443' . $path); }
function setRaw($id, $raw) { mock("/mock/set?device=0&id=$id&raw=$raw"); }
/** Ein Durchlauf des Cronjobs in einem eigenen Prozess */
function monitor(string $args = ''): string {
    exec(PHP_BINARY . ' ' . escapeshellarg(__DIR__ . '/../nibeapi/notification-monitor.php') . ' ' . $args . ' 2>&1', $out);
    return implode("\n", $out);
}
/** Alles, was der Broker gespeichert hat: Topic => Inhalt */
function retained(): array {
    exec("mosquitto_sub -p 18830 -t '#' -W 1 -F '%r|%t|%p' 2>/dev/null", $lines);
    $out = [];
    foreach ($lines as $l) {
        [$r, $t, $p] = explode('|', $l, 3) + [2 => ''];
        if ($r === '1') { $out[$t] = $p; }
    }
    return $out;
}
/** Zeitpunkte so verschieben, als wären $s Sekunden vergangen */
function age(int $s): void {
    getDbConnection()->exec("UPDATE nibe_mqtt_punkte SET last_sent = last_sent - $s WHERE last_sent > 0");
    $st = nibeMqttState();
    $st['discovery'] -= $s;
    nibeMqttSaveState($st);
}
function clearBroker(): void {
    foreach (array_keys(retained()) as $t) { exec('mosquitto_pub -p 18830 -r -n -t ' . escapeshellarg($t)); }
}
const D = 'homeassistant/sensor/nibeapi_S2125-0001_';
const V = '/S2125-0001/';

mock('/mock/reset'); mock('/mock/ok');
ensureExtensionTables();
$pdo = getDbConnection();
$pdo->exec('DELETE FROM nibe_mqtt_punkte');
$pdo->exec("DELETE FROM nibe_system_config WHERE config_key IN ('mqtt_state', 'update_lock')");
clearBroker();
$base = ['API_BASE_URL' => 'http://127.0.0.1:8443', 'NOTIFICATIONS_CHECK_BY' => 'CRON', 'INFLUX_ENABLED' => false, 'MQTT_ENABLED' => true,
         'MQTT_HOST' => '127.0.0.1', 'MQTT_PORT' => 18830, 'MQTT_USERNAME' => '', 'MQTT_PASSWORD' => '', 'MQTT_TLS' => false,
         'MQTT_TLS_VERIFY' => true, 'MQTT_PREFIX' => 'nibeapi', 'MQTT_EEDC_TOPIC' => '', 'DEBUG_LOGGING' => false];
nibeSettingsSave($base);

section('Erster Durchlauf');
@unlink(__DIR__ . '/mock-reads.log');
$out = monitor('--dry-run --debug');
ok(!retained() && strpos($out, 'nibeapi' . V . '28393 = 3690.4 kWh') !== false, '--dry-run zeigt die Werte, sendet aber nichts');
@unlink(__DIR__ . '/mock-reads.log');
monitor();
$r = retained();
ok(count(file(__DIR__ . '/mock-reads.log')) === 2, 'je Gerät nur eine Abfrage an die Wärmepumpe');
ok(($r['nibeapi' . V . '28393'] ?? '') === '3690.4', 'Gesamtverbrauch in voller Auflösung');
ok(($r['nibeapi' . V . '4'] ?? '') === '-5.0', 'negative Temperatur');
$c = json_decode($r[D . '28393/config'] ?? '', true);
ok($c && $c['device_class'] === 'energy' && $c['state_class'] === 'total_increasing' && $c['unit_of_measurement'] === 'kWh', 'Zähler: energy, total_increasing, kWh');
ok($c['unique_id'] === 'nibeapi_S2125-0001_28393' && $c['expire_after'] === 900 && $c['device']['name'] === 'Nibe', 'unique_id, expire_after und Gerät');
ok(!preg_grep('/command|payload_on/', array_keys($c)), 'keine Command-Topics');
$t = json_decode($r[D . '8/config'], true);
ok($t['device_class'] === 'temperature' && $t['state_class'] === 'measurement' && $t['name'] === 'Vorlauf (BT2)', 'Temperatur, ohne weiche Trennzeichen im Namen');
ok(!isset($r['nibeapi' . V . '25158']) && !isset($r['nibeapi' . V . '5001']), 'nur die Standard-Auswahl');
ok(!preg_grep('~^(?!homeassistant/|nibeapi/)~', array_keys($r)), 'nichts außerhalb der eigenen Topics');

section('Wiederholen');
$n = fn() => preg_match('/(\d+) Werte gesendet/', monitor('--debug'), $m) ? (int)$m[1] : -1;
ok($n() === 0, 'unverändert: nichts gesendet');
setRaw(4, -60);
ok($n() === 1 && retained()['nibeapi' . V . '4'] === '-6.0', 'geänderter Wert sofort gesendet');
age(300);
$all = count(preg_grep('~^nibeapi/~', array_keys($r)));
ok($n() === $all, "nach 5 Minuten alle $all Werte");
clearBroker(); age(300);
$n(); $x = retained();
ok(isset($x['nibeapi' . V . '4']) && isset($x[D . '4/config']), 'Broker hat alles vergessen: nach 10 Minuten wieder angemeldet');

section('Fehlende Werte');
clearBroker(); age(700);
foreach ([[28393, 'null'], [28392, 0], [4, -32768]] as [$id, $raw]) { setRaw($id, $raw); }
monitor(); $x = retained();
ok(!isset($x['nibeapi' . V . '28393']), 'Wert fehlt in der Antwort: nichts gesendet, keine 0');
ok(!isset($x['nibeapi' . V . '28392']), 'Zähler auf 0: nichts gesendet');
ok(!isset($x['nibeapi' . V . '4']), 'Fühler nicht angeschlossen: nichts gesendet');
ok(isset($x['nibeapi' . V . '8']), 'übrige Werte kommen weiter');
clearBroker(); age(700); mock('/mock/fail?device=0'); monitor();
ok(!retained(), 'Wärmepumpe antwortet nicht: nichts gesendet');
mock('/mock/ok'); mock('/mock/reset');

section('Auswahl, Präfix und Sprache');
$points = processApiData(json_decode(mock('/api/v1/devices/0/points'), true), 0);
nibeMqttSaveSelection(0, [4, 25158, 5001], $points);
age(700); monitor(); $x = retained();
ok(isset($x['nibeapi' . V . '4'], $x['nibeapi' . V . '25158'], $x['nibeapi' . V . '5001']), 'eigene Auswahl wird gesendet');
$h = json_decode($x[D . '25158/config'], true);
ok($h['device_class'] === 'energy' && !isset($h['state_class']), 'Wert der letzten Stunde ist kein Zählerstand');
ok(!isset($x[D . '8/config']) && !isset($x['nibeapi' . V . '8']), 'abgewählte Punkte sind aus Home Assistant entfernt');
nibeSettingsSave(['MQTT_PREFIX' => 'haus/nibe']); monitor(); $x = retained();
ok(isset($x['haus/nibe' . V . '4']) && !isset($x['nibeapi' . V . '4']), 'neues Präfix, altes Topic gelöscht');
ok(json_decode($x[D . '4/config'], true)['unique_id'] === 'nibeapi_S2125-0001_4', 'unique_id bleibt gleich');
nibeMqttSaveSelection(0, [], $points); monitor();
ok(!retained() && nibeMqttSelectedIds(0, $points) === [], 'leere Auswahl bleibt leer');

section('EEDC');
nibeSettingsSave(['MQTT_EEDC_TOPIC' => 'eedc/1_Haus/energy/inv/3_Nibe WP/warmwasser_kwh']); monitor(); $x = retained();
ok(($x['eedc/1_Haus/energy/inv/3_Nibe WP/stromverbrauch_kwh'] ?? '') === '3690.4', 'Stromverbrauch');
ok(($x['eedc/1_Haus/energy/inv/3_Nibe WP/waerme_kwh'] ?? '') === '14082.8', 'Wärme gesamt');
ok(($x['eedc/1_Haus/live/inv/3_Nibe WP/leistung_w'] ?? '') === '360', 'Leistung in Watt');
exec("mosquitto_pub -p 18830 -r -m 0 -t 'eedc/1_Haus/energy/inv/3_Nibe WP/waerme_kwh'"); monitor();
ok(retained()['eedc/1_Haus/energy/inv/3_Nibe WP/waerme_kwh'] === '14082.8', 'Startwert 0 von EEDC wird beim nächsten Durchlauf überschrieben');
setRaw(28393, 0); monitor();
ok(retained()['eedc/1_Haus/energy/inv/3_Nibe WP/stromverbrauch_kwh'] === '3690.4', 'keine 0 an EEDC');
nibeSettingsSave(['MQTT_EEDC_TOPIC' => '']); monitor();
ok(!retained(), 'EEDC-Topic entfernt: Werte beim Broker gelöscht');
mock('/mock/reset');

section('Prüfung der Eingaben');
$f = nibeSettingsFields();
foreach (['MQTT_PREFIX' => ['N', 'w/x', 'R', 'homeassistant', 'a/#', 'a b', ''], 'MQTT_HOST' => ['mqtt://x', 'a b', "x\ny"],
          'MQTT_EEDC_TOPIC' => ['eedc/1/energy/stromverbrauch_kwh', 'W/abc/inv/1', 'eedc/1_a/energy/inv/2_#/x']] as $key => $bad) {
    foreach ($bad as $v) { nibeSettingsParse($f[$key], $v, $err); ok($err !== null, "$key abgelehnt: " . json_encode($v)); }
}
nibeSettingsParse($f['MQTT_EEDC_TOPIC'], 'eedc/12/live/inv/3/leistung_w', $err); ok($err === null, 'EEDC-Topic ohne Namen');
foreach (['W/x/y', 'R/x', 'N/x', 'w/x', 'a/+/b', ''] as $t) { ok(!nibeMqttTopicAllowed($t), 'Senden gesperrt: ' . json_encode($t)); }

section('Broker nicht erreichbar');
nibeMqttSaveSelection(0, [4], $points);
$silent = stream_socket_server('tcp://127.0.0.1:18831'); // nimmt an, antwortet aber nie
foreach ([['127.0.0.1', 18839, false, 1], ['127.0.0.1', 18831, false, 4], ['127.0.0.1', 18831, true, 4]] as [$host, $port, $tls, $max]) {
    nibeSettingsSave(['MQTT_HOST' => $host, 'MQTT_PORT' => $port, 'MQTT_TLS' => $tls, 'MQTT_PASSWORD' => 'streng-geheim']);
    $t0 = microtime(true); $out = monitor('--debug'); $dt = microtime(true) - $t0;
    ok($dt < $max + 1 && strpos($out, 'Monitor erfolgreich beendet') !== false, sprintf('Port %d%s: Durchlauf läuft zu Ende (%.1f s)', $port, $tls ? ' TLS' : '', $dt));
    ok(nibeMqttState()['error'] !== '' && strpos($out . nibeMqttState()['error'], 'streng-geheim') === false, 'Fehler vermerkt: ' . nibeMqttState()['error']);
}
nibeSettingsSave($base);
ok(preg_match('/1 Werte gesendet/', monitor('--debug')) && nibeMqttState()['error'] === '', 'Broker wieder da: Werte kommen, Fehler ist weg');

section('InfluxDB');
$p = ['modbusregisterid' => 1, 'modbusregistertype' => 'MODBUS_INPUT_REGISTER', 'title' => 'x', 'rawvalue' => -32768, 'divisor' => 10, 'decimal' => 1, 'unit' => '°C'];
ok(shouldHideValue($p, ['-3.276', '-320000']), 'nicht angeschlossener Fühler wird mit dem Standardfilter ausgelassen');
ok(!shouldHideValue(['rawvalue' => -33] + $p, ['-3.276', '-320000']), 'normaler Wert nicht');
ok(strpos(buildInfluxLineProtocol(['rawvalue' => 36904, 'decimal' => 0, 'unit' => 'kWh'] + $p, 0), 'value=3690.4 ') !== false, 'Zähler in voller Auflösung');
$influx = stream_socket_server('tcp://127.0.0.1:18832');
nibeSettingsSave(['INFLUX_ENABLED' => true, 'INFLUX_VERSION' => 1, 'INFLUX_URL' => 'http://127.0.0.1:18832', 'INFLUX_HOLDING' => 'all', 'INFLUX_INPUT' => 'all', 'MQTT_ENABLED' => false]);
setRaw(28393, 'null');
$proc = proc_open([PHP_BINARY, __DIR__ . '/../nibeapi/notification-monitor.php'], [], $pipes);
$body = '';
while ($conn = @stream_socket_accept($influx, 3)) {
    stream_set_timeout($conn, 1);
    do { $s = fread($conn, 65536); $body .= $s; } while ($s !== '' && $s !== false && !preg_match('/value=\S+ \d{19}$/', $body));
    fwrite($conn, "HTTP/1.1 204 No Content\r\nConnection: close\r\n\r\n"); fclose($conn);
}
proc_close($proc);
ok(strpos($body, 'Gesamtproduktion') !== false && strpos($body, 'Gesamtverbrauch') === false, 'fehlender Wert wird nicht als 0 geschrieben');
ok(strpos($body, '-3276.8') === false, '-3276,8 °C kommt nicht mehr an');
nibeSettingsSave(['INFLUX_ENABLED' => false]);
mock('/mock/reset');

echo "\n" . ($fail ? "\033[31m" : "\033[32m") . "$pass bestanden, $fail fehlgeschlagen\033[0m\n";
exit($fail ? 1 : 0);
