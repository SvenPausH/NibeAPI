<?php
/**
 * Minimale Nibe-REST-API-Attrappe zum Testen ohne Wärmepumpe.
 *   php -S 127.0.0.1:8443 tests/mock-nibe-api.php
 * Der Zustand liegt in tests/mock-state.json; Schreibzugriffe (PATCH) landen
 * in tests/mock-writes.log.
 */
$stateFile = __DIR__ . '/mock-state.json';
$logFile = __DIR__ . '/mock-writes.log';

function mockDefaults() {
    // [apiId => [title, raw, divisor, decimal, unit, writable, min, max]]
    return [
        0 => [   // "S2125"
            4    => ['Außentemperatur', -50, 10, 1, '°C', false, 0, 0],
            781  => ['Gradminuten', -3000, 10, 0, 'GM', true, -30000, 30000],
            5001 => ['Betriebsmodus', 0, 1, 0, '', true, -1, 5],
            5002 => ['Heizkurve', 7, 1, 0, '', true, 1, 15],
            // für MQTT und InfluxDB (raw = null: kein Wert in der Antwort)
            5     => ['Vorlauf (EP23-BT2)', -32768, 10, 1, '°C', false, 0, 0],
            8     => ["Vor\u{00AD}lauf (BT2)", 316, 10, 1, '°C', false, 0, 0],
            25158 => ['Energieprotokoll – Energieverbrauch für Heizung in der letzten Stunde', 39, 100, 2, 'kWh', false, 0, 0],
            25165 => ['Energieprotokoll – Tatsächlicher Energieverbrauch', 36, 100, 2, 'kW', false, 0, 0],
            27382 => ['Heizung, einschl. interner ZH', 108014, 10, 1, 'kWh', false, 0, 0],
            28392 => ['Gesamtproduktion', 140828, 10, 0, 'kWh', false, 0, 0],
            28393 => ['Gesamtverbrauch', 36904, 10, 0, 'kWh', false, 0, 0],
        ],
        1 => [   // "S135"
            6001 => ['Betriebsmodus', 0, 1, 0, '', true, -1, 5],
            6002 => ['Vorlauftemperatur', 350, 10, 1, '°C', false, 0, 0],
        ],
    ];
}

$state = is_file($stateFile) ? json_decode(file_get_contents($stateFile), true) : null;
if (!$state) {
    $state = mockDefaults();
    file_put_contents($stateFile, json_encode($state));
}

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');

// Testhilfe: POST /mock/set?device=0&id=781&raw=-500  (raw=null: Wert fehlt in der Antwort)
if ($path === '/mock/set') {
    $state[(int)$_GET['device']][(int)$_GET['id']][1] = $_GET['raw'] === 'null' ? null : (int)$_GET['raw'];
    file_put_contents($stateFile, json_encode($state));
    echo '{"ok":true}';
    return;
}
if ($path === '/mock/reset') {
    @unlink($stateFile);
    @unlink($logFile);
    echo '{"ok":true}';
    return;
}
// Testhilfe: Ausfall eines Geräts simulieren
if ($path === '/mock/fail') {
    file_put_contents(__DIR__ . '/mock-fail', (string)(int)$_GET['device']);
    echo '{"ok":true}';
    return;
}
if ($path === '/mock/ok') {
    @unlink(__DIR__ . '/mock-fail');
    echo '{"ok":true}';
    return;
}

if ($path === '/api/v1/devices') {
    echo json_encode(['devices' => [
        ['deviceIndex' => 0, 'aidMode' => 'off', 'smartMode' => 'normal',
         'product' => ['serialNumber' => 'S2125-0001', 'name' => 'S2125', 'manufacturer' => 'NIBE', 'firmwareId' => 'fw1']],
        ['deviceIndex' => 1, 'aidMode' => 'off', 'smartMode' => 'normal',
         'product' => ['serialNumber' => 'S135-0001', 'name' => 'S135', 'manufacturer' => 'NIBE', 'firmwareId' => 'fw1']],
    ]]);
    return;
}

if (preg_match('#^/api/v1/devices/(\d+)/points$#', $path, $m)) {
    $dev = (int)$m[1];
    if ($_SERVER['REQUEST_METHOD'] === 'GET') { // Anzahl der Abfragen zählen
        file_put_contents(__DIR__ . '/mock-reads.log', "$dev\n", FILE_APPEND);
    }
    if (is_file(__DIR__ . '/mock-fail') && (int)file_get_contents(__DIR__ . '/mock-fail') === $dev) {
        http_response_code(503);
        echo '{"error":"device offline"}';
        return;
    }
    if (!isset($state[$dev])) {
        http_response_code(404);
        return;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'PATCH') {
        $body = json_decode(file_get_contents('php://input'), true);
        foreach ($body as $item) {
            $id = (int)$item['variableId'];
            if (!isset($state[$dev][$id]) || !$state[$dev][$id][5]) {
                http_response_code(400);
                echo '{"error":"not writable"}';
                return;
            }
            $state[$dev][$id][1] = (int)$item['integerValue'];
            file_put_contents($logFile, date('H:i:s') . " dev=$dev id=$id raw={$item['integerValue']}\n", FILE_APPEND);
        }
        file_put_contents($stateFile, json_encode($state));
        echo '{}';
        return;
    }
    $out = [];
    foreach ($state[$dev] as $id => [$title, $raw, $div, $dec, $unit, $writable, $min, $max]) {
        $out[(string)$id] = [
            'title' => $title,
            'description' => '',
            'value' => ['type' => 'datavalue', 'isOk' => true, 'variableId' => $id, 'integerValue' => $raw, 'stringValue' => ''],
            'metadata' => [
                'variableId' => $id, 'modbusRegisterID' => $id, 'divisor' => $div, 'decimal' => $dec,
                'unit' => $unit, 'isWritable' => $writable, 'minValue' => $min, 'maxValue' => $max,
                'modbusRegisterType' => $writable ? 'MODBUS_HOLDING_REGISTER' : 'MODBUS_INPUT_REGISTER',
                'variableType' => 'integer', 'variableSize' => 's16',
            ],
        ];
        if ($raw === null) {
            unset($out[(string)$id]['value']['integerValue']);
        }
    }
    echo json_encode($out);
    return;
}

http_response_code(404);
echo '{"error":"unknown route"}';
