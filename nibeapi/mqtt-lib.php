<?php
/**
 * MQTT-Ausgabe für Home Assistant und EEDC
 * mqtt-lib.php
 *
 * Wird von notification-monitor.php (Senden), mqtt.php (Auswahl der Datenpunkte) und
 * einstellungen.php (Verbindung testen) verwendet.
 *
 * NibeAPI SENDET nur. Es abonniert nichts, über MQTT lässt sich also nichts an der Anlage ändern.
 * Verwendet werden die Werte, die der Monitor ohnehin abgefragt hat.
 *
 * Gesendet wird:
 *   homeassistant/sensor/nibeapi_<Seriennummer>_<API-ID>/config   Anmeldung in Home Assistant (Discovery)
 *   <Präfix>/<Seriennummer>/<API-ID>                              Wert als Zahl
 *   eedc/<Anlage>/energy|live/inv/<Gerät>/<Feld>                  nur wenn MQTT_EEDC_TOPIC eingetragen ist
 */

const NIBE_MQTT_CONNECT_TIMEOUT = 3;    // Sekunden für Verbindung und Anmeldung
const NIBE_MQTT_TOTAL_TIMEOUT   = 10;   // Sekunden für einen ganzen Durchlauf
const NIBE_MQTT_RESEND          = 290;  // unveränderte Werte alle 5 Minuten (etwas Luft für den Cronjob)
const NIBE_MQTT_DISCOVERY       = 590;  // Discovery alle 10 Minuten wiederholen
const NIBE_MQTT_EXPIRE          = 900;  // danach gilt ein Sensor in Home Assistant als nicht verfügbar

/** Datenpunkte, die ohne eigene Auswahl gesendet werden: API-ID => erwartete Einheit */
const NIBE_MQTT_DEFAULTS = [
    4     => '°C',   // Außentemperatur (BT1)
    8     => '°C',   // Vorlauf (BT2)
    10    => '°C',   // Rücklauf (BT3)
    11    => '°C',   // Brauchwasser oben (BT7)
    12    => '°C',   // Brauchwasserbereitung (BT6)
    781   => 'GM',   // Gradminuten
    839   => 'kW',   // Erzeugte Leistung Wärme
    3096  => 'Hz',   // Aktuelle Verdichterfrequenz
    25165 => 'kW',   // Tatsächlicher Energieverbrauch (elektrische Leistung)
    27382 => 'kWh',  // Wärme Heizung, einschl. interner Zusatzheizung
    27383 => 'kWh',  // Wärme Brauchwasser, einschl. interner Zusatzheizung
    28392 => 'kWh',  // Gesamtproduktion
    28393 => 'kWh',  // Gesamtverbrauch
];

/** Felder einer Wärmepumpe in EEDC: API-ID => [Bereich, Feld, Einheit in EEDC] */
const NIBE_MQTT_EEDC = [
    28393 => ['energy', 'stromverbrauch_kwh', 'kWh'],
    28392 => ['energy', 'waerme_kwh', 'kWh'],
    25165 => ['live', 'leistung_w', 'W'],
    8     => ['live', 'vorlauf_temperatur_c', '°C'],
    10    => ['live', 'ruecklauf_temperatur_c', '°C'],
    11    => ['live', 'warmwasser_temperatur_c', '°C'],
];

// ============================================================================
// MQTT 3.1.1 – nur Verbinden und Senden
// ============================================================================

class NibeMqttClient {
    /** @var resource|null */
    private $sock = null;
    private string $buffer = '';
    private float $deadline;
    private int $nextId = 1;
    private array $pending = [];   // Paketnummer => Topic
    private array $acked = [];     // Topic => true

    public function __construct(string $host, int $port, string $user, string $pass, bool $tls, bool $verify) {
        $this->deadline = microtime(true) + NIBE_MQTT_CONNECT_TIMEOUT;
        $where = $host . ':' . $port;
        $context = stream_context_create(['ssl' => [
            'verify_peer' => $verify, 'verify_peer_name' => $verify, 'allow_self_signed' => !$verify, 'peer_name' => $host,
        ]]);
        $warnings = [];
        set_error_handler(function ($no, $text) use (&$warnings) {
            $warnings[] = $text;
            return true;
        });
        try {
            $addr = strpos($host, ':') !== false ? '[' . $host . ']' : $host; // IPv6
            $sock = stream_socket_client(($tls ? 'ssl://' : 'tcp://') . $addr . ':' . $port, $errno, $errstr,
                NIBE_MQTT_CONNECT_TIMEOUT, STREAM_CLIENT_CONNECT, $context);
        } finally {
            restore_error_handler();
        }
        if (!$sock) {
            if ($tls && stripos(implode(' ', $warnings), 'certificate verify failed') !== false) {
                throw new Exception("Das Zertifikat von $where ist nicht vertrauenswürdig. Bei selbst ausgestellten "
                    . 'Zertifikaten (z. B. Victron Cerbo GX) „Zertifikat prüfen“ ausschalten.');
            }
            if ($tls && stripos(implode(' ', $warnings), 'SSL') !== false) {
                throw new Exception("Keine verschlüsselte Verbindung zu $where. Stimmt der Port? Mit TLS ist es meist 8883.");
            }
            throw new Exception("Der Broker $where ist nicht erreichbar" . ($errstr ? " ($errstr)" : '') . '.');
        }
        $this->sock = $sock;
        stream_set_blocking($sock, false);

        $flags = 0x02; // Clean Session
        $payload = self::str('nibeapi-' . bin2hex(random_bytes(6)));
        if ($user !== '' || $pass !== '') {
            $flags |= 0x80;
            $payload .= self::str($user);
            if ($pass !== '') {
                $flags |= 0x40;
                $payload .= self::str($pass);
            }
        }
        $this->write(self::packet(0x10, self::str('MQTT') . "\x04" . chr($flags) . pack('n', 60) . $payload));
        $answer = $this->read("Der Broker $where antwortet nicht. Ist es ein MQTT-Broker" . ($tls ? '' : ' ohne TLS') . '?');
        if ($answer[0] !== 0x20 || strlen($answer[1]) < 2) {
            throw new Exception("Unerwartete Antwort von $where – ist das ein MQTT-Broker?");
        }
        $code = ord($answer[1][1]);
        if ($code !== 0) {
            $text = [1 => 'MQTT-Version wird nicht unterstützt', 2 => 'Client-ID abgelehnt', 3 => 'Broker nicht bereit',
                     4 => 'Benutzername oder Passwort falsch', 5 => 'nicht berechtigt, bitte Benutzername und Passwort prüfen'];
            throw new Exception('Der Broker lehnt die Anmeldung ab: ' . ($text[$code] ?? 'Fehler ' . $code) . '.');
        }
        $this->deadline = microtime(true) + NIBE_MQTT_TOTAL_TIMEOUT;
    }

    /** Sendet mit Empfangsbestätigung (QoS 1). Leerer Inhalt mit retain löscht einen gespeicherten Wert. */
    public function publish(string $topic, string $payload, bool $retain = true): void {
        if (!nibeMqttTopicAllowed($topic)) {
            throw new Exception('Auf dieses Topic sendet NibeAPI nicht: ' . $topic);
        }
        $id = $this->nextId++;
        $this->write(self::packet(0x32 | ($retain ? 1 : 0), self::str($topic) . pack('n', $id) . $payload));
        $this->pending[$id] = $topic;
        unset($this->acked[$topic]);
        if (count($this->pending) >= 20) {
            $this->flush();
        }
    }

    /** Wartet auf alle ausstehenden Bestätigungen */
    public function flush(): void {
        while ($this->pending) {
            [$type, $body] = $this->read('Der Broker bestätigt den Empfang nicht.');
            if (($type & 0xF0) === 0x40 && strlen($body) >= 2) {
                $id = unpack('n', $body)[1];
                if (isset($this->pending[$id])) {
                    $this->acked[$this->pending[$id]] = true;
                    unset($this->pending[$id]);
                }
            }
        }
    }

    public function isAcked(string $topic): bool {
        return isset($this->acked[$topic]);
    }

    public function close(): void {
        if ($this->sock) {
            try {
                $this->write("\xE0\x00");
            } catch (Throwable $e) {
            }
            @fclose($this->sock);
            $this->sock = null;
        }
    }

    private static function str(string $s): string {
        return pack('n', strlen($s)) . $s;
    }

    private static function packet(int $type, string $body): string {
        $len = strlen($body);
        $head = chr($type);
        do {
            $byte = $len % 128;
            $len = intdiv($len, 128);
            $head .= chr($len > 0 ? $byte | 0x80 : $byte);
        } while ($len > 0);
        return $head . $body;
    }

    private function wait(bool $write, string $error): void {
        $left = $this->deadline - microtime(true);
        $r = $write ? [] : [$this->sock];
        $w = $write ? [$this->sock] : [];
        $e = [];
        if ($left <= 0 || !@stream_select($r, $w, $e, (int)$left, (int)(($left - (int)$left) * 1e6))) {
            throw new Exception($error);
        }
    }

    private function write(string $data): void {
        while ($data !== '') {
            $n = @fwrite($this->sock, $data);
            if ($n === false || ($n === 0 && feof($this->sock))) {
                throw new Exception('Der Broker hat die Verbindung beendet.');
            }
            $data = (string)substr($data, $n);
            if ($data !== '') {
                $this->wait(true, 'Zeitüberschreitung beim Senden an den Broker.');
            }
        }
    }

    /** Nächstes Paket: [Typ, Inhalt] */
    private function read(string $error): array {
        while (true) {
            $len = 0;
            for ($i = 1; $i <= 4 && isset($this->buffer[$i]); $i++) {
                $byte = ord($this->buffer[$i]);
                $len |= ($byte & 0x7F) << (7 * ($i - 1));
                if (!($byte & 0x80)) {
                    if (strlen($this->buffer) < $i + 1 + $len) {
                        break;
                    }
                    $packet = [ord($this->buffer[0]), (string)substr($this->buffer, $i + 1, $len)];
                    $this->buffer = (string)substr($this->buffer, $i + 1 + $len);
                    return $packet;
                }
            }
            if (strlen($this->buffer) > 65536) {
                throw new Exception('Unerwartete Antwort – ist das ein MQTT-Broker?');
            }
            $data = @fread($this->sock, 8192);
            if ($data !== false && $data !== '') {
                $this->buffer .= $data;
            } elseif (feof($this->sock)) {
                throw new Exception('Der Broker hat die Verbindung beendet.');
            } else {
                $this->wait(false, $error);
            }
        }
    }
}

/** N/, R/ und W/ gehören Victron. Ein Wert unter W/ würde dort Einstellungen ändern. */
function nibeMqttTopicAllowed(string $topic): bool {
    return $topic !== '' && strlen($topic) < 1000 && !preg_match('/[#+\x00-\x1f]/', $topic)
        && !in_array(strtoupper(explode('/', $topic)[0]), ['N', 'R', 'W', '', '$SYS'], true);
}

function nibeMqttConnect(): NibeMqttClient {
    if (MQTT_HOST === '') {
        throw new Exception('Es ist kein MQTT-Broker eingetragen.');
    }
    return new NibeMqttClient(MQTT_HOST, MQTT_PORT, MQTT_USERNAME, MQTT_PASSWORD, MQTT_TLS, MQTT_TLS_VERIFY);
}

/** Verbindung testen. Rückgabe: ['ok' => bool, 'message' => string] */
function nibeMqttTest(string $host, int $port, string $user, string $pass, bool $tls, bool $verify): array {
    try {
        $c = new NibeMqttClient($host, $port, $user, $pass, $tls, $verify);
        $c->close();
        return ['ok' => true, 'message' => "Verbindung zu $host:$port erfolgreich."];
    } catch (Throwable $e) {
        return ['ok' => false, 'message' => $e->getMessage()];
    }
}

// ============================================================================
// Werte und Beschreibung für Home Assistant
// ============================================================================

function nibeMqttTitle(array $p): string {
    return trim(preg_replace('/\s+/u', ' ', str_replace("\u{00AD}", '', (string)$p['title']))); // weiche Trennzeichen entfernen
}

/** Nachkommastellen, die der Teiler hergibt: 10 => 1, 100 => 2 */
function nibeMqttDigits(array $p): int {
    $d = (int)($p['divisor'] ?? 1);
    return $d > 1 ? (int)ceil(log10($d) - 1e-9) : 0;
}

/** Stromzähler „in der letzten Stunde“ fangen jede Stunde neu an und sind keine Zählerstände */
function nibeMqttIsHourly(array $p): bool {
    $id = (int)$p['modbusregisterid'];
    return ($p['modbusregistertype'] === 'MODBUS_INPUT_REGISTER' && $id >= 2283 && $id <= 2303)
        || preg_match('/letzten Stunde|(past|last|current) hour/iu', nibeMqttTitle($p)) === 1;
}

function nibeMqttIsCounter(array $p): bool {
    return in_array($p['unit'], ['kWh', 'Wh', 'MWh'], true) && empty($p['isWritable']) && !nibeMqttIsHourly($p);
}

/**
 * Wert als Text für MQTT – oder null, wenn nichts gesendet werden darf:
 * Wert fehlt in der Antwort, von der Anlage als ungültig markiert, Fühler nicht angeschlossen, Zähler auf 0.
 */
function nibeMqttValue(array $p): ?string {
    $raw = $p['rawvalue'];
    if (!empty($p['isMissing']) || ($p['isOk'] ?? true) === false || !is_numeric($raw)) {
        return null;
    }
    if (in_array((int)$raw, [-32768, -2147483648], true)) { // so meldet Nibe einen fehlenden Fühler
        return null;
    }
    // Ein Zähler auf 0 ist entweder unbenutzt oder ein Lesefehler. Gesendet würde er später als
    // riesiger Verbrauch in der Statistik auftauchen.
    if ($raw <= 0 && nibeMqttIsCounter($p)) {
        return null;
    }
    return number_format($raw / max(1, (int)$p['divisor']), nibeMqttDigits($p), '.', '');
}

/** unit_of_measurement, device_class, state_class und Nachkommastellen */
function nibeMqttDescribe(array $p): array {
    static $classes = [
        '°C' => 'temperature', 'kWh' => 'energy', 'Wh' => 'energy', 'MWh' => 'energy', 'kW' => 'power', 'W' => 'power',
        'A' => 'current', 'V' => 'voltage', 'Hz' => 'frequency', 'bar' => 'pressure',
        'h' => 'duration', 'min' => 'duration', 's' => 'duration', 'L/min' => 'volume_flow_rate',
    ];
    $unit = $p['unit'] === 'l/min' ? 'L/min' : (string)$p['unit'];
    $out = [];
    if ($unit !== '') {
        $out['unit_of_measurement'] = $unit;
    }
    if (isset($classes[$unit])) {
        $out['device_class'] = $classes[$unit];
    }
    if (($out['device_class'] ?? '') !== 'energy') {
        $out['state_class'] = 'measurement';
    } elseif (nibeMqttIsCounter($p)) {
        $out['state_class'] = 'total_increasing';
    } // sonst keine: Home Assistant erlaubt bei „energy“ kein „measurement“
    $out['suggested_display_precision'] = nibeMqttIsCounter($p) ? nibeMqttDigits($p) : min(nibeMqttDigits($p), (int)$p['decimal']);
    return $out;
}

/** Fester Teil der Kennung. Er hängt nicht an Bezeichnung oder Sprache, sonst entstünden doppelte Sensoren. */
function nibeMqttDeviceKey(array $device): string {
    $key = preg_replace('/[^A-Za-z0-9_-]/', '', (string)($device['serialNumber'] ?? ''));
    return $key !== '' ? $key : 'geraet' . (int)$device['deviceId'];
}

function nibeMqttConfigTopic(string $deviceKey, int $apiId): string {
    return "homeassistant/sensor/nibeapi_{$deviceKey}_{$apiId}/config";
}

function nibeMqttDiscovery(array $p, string $deviceKey, string $stateTopic, string $model): string {
    return json_encode([
        'name'         => nibeMqttTitle($p),
        'unique_id'    => 'nibeapi_' . $deviceKey . '_' . (int)$p['variableid'],
        'state_topic'  => $stateTopic,
        'expire_after' => NIBE_MQTT_EXPIRE,
    ] + nibeMqttDescribe($p) + [
        'device' => ['identifiers' => ['nibeapi'], 'name' => 'Nibe', 'manufacturer' => 'NIBE', 'model' => $model],
        'origin' => ['name' => 'NibeAPI', 'sw_version' => NIBEAPI_VERSION, 'support_url' => 'https://github.com/SvenPausH/NibeAPI'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
}

/** Werte für EEDC: Topic => [Wert, Datenpunkt]. Leer, wenn kein EEDC-Topic eingetragen ist. */
function nibeMqttEedcValues(array $pointsByDevice): array {
    if (!preg_match(NIBE_EEDC_TOPIC, (string)MQTT_EEDC_TOPIC, $m)) {
        return [];
    }
    $out = [];
    foreach ($pointsByDevice as $points) {
        foreach ($points as $p) {
            [$area, $field, $unit] = NIBE_MQTT_EEDC[(int)$p['variableid']] ?? [null, null, null];
            $topic = "{$m[1]}/$area/{$m[2]}/$field";
            if ($area === null || isset($out[$topic])) {
                continue;
            }
            $value = nibeMqttValue($p);
            if ($value !== null && $p['unit'] === 'kW' && $unit === 'W') {
                $value = (string)round((float)$value * 1000);
            } elseif ($p['unit'] !== $unit) {
                continue; // anderes Modell mit anderer Belegung: lieber nichts als etwas Falsches
            }
            if ($value !== null) {
                $out[$topic] = [$value, $p];
            }
        }
    }
    return $out;
}

// ============================================================================
// Auswahl der Datenpunkte
// ============================================================================

/** Alle Zeilen eines Geräts: API-ID => Zeile */
function nibeMqttRows(int $deviceId): array {
    ensureExtensionTables();
    $stmt = getDbConnection()->prepare('SELECT api_id, aktiv, topic, last_value, last_sent FROM nibe_mqtt_punkte WHERE deviceId = ?');
    $stmt->execute([$deviceId]);
    $rows = [];
    foreach ($stmt->fetchAll() as $r) {
        $rows[(int)$r['api_id']] = $r;
    }
    return $rows;
}

/** Standard-Auswahl, soweit die Anlage diese Datenpunkte hat */
function nibeMqttDefaultIds(array $points): array {
    $ids = [];
    foreach ($points as $p) {
        if ((NIBE_MQTT_DEFAULTS[(int)$p['variableid']] ?? null) === $p['unit']) {
            $ids[] = (int)$p['variableid'];
        }
    }
    return $ids;
}

/** Gewählte API-IDs. Solange nichts gespeichert wurde, gilt die Standard-Auswahl. */
function nibeMqttSelectedIds(int $deviceId, array $points): array {
    $rows = nibeMqttRows($deviceId);
    return $rows ? array_keys(array_filter($rows, fn($r) => (int)$r['aktiv'] === 1)) : nibeMqttDefaultIds($points);
}

/**
 * Auswahl speichern. Abgewählte Datenpunkte bleiben mit aktiv = 0 stehen: Der Monitor entfernt sie beim
 * nächsten Durchlauf aus Home Assistant, und auch eine leere Auswahl gilt damit als gespeichert.
 */
function nibeMqttSaveSelection(int $deviceId, array $apiIds, array $points): void {
    $rows = nibeMqttRows($deviceId);
    $wanted = array_fill_keys(array_map('intval', $apiIds), 1);
    $all = $wanted + array_fill_keys(array_keys($rows), 0) + ($rows ? [] : array_fill_keys(nibeMqttDefaultIds($points), 0));
    $pdo = getDbConnection();
    $pdo->beginTransaction();
    try {
        $ins = $pdo->prepare(nibeDbInsertIgnore() . ' INTO nibe_mqtt_punkte (deviceId, api_id, aktiv) VALUES (?, ?, ?)');
        $upd = $pdo->prepare('UPDATE nibe_mqtt_punkte SET aktiv = ? WHERE deviceId = ? AND api_id = ?');
        foreach ($all as $id => $active) {
            $ins->execute([$deviceId, $id, $active]);
            $upd->execute([$active, $deviceId, $id]);
        }
        $pdo->commit();
    } catch (Throwable $e) {
        $pdo->rollBack();
        throw $e;
    }
}

// ============================================================================
// Zustand (letzte Sendung, letzter Fehler)
// ============================================================================

function nibeMqttState(): array {
    $stmt = getDbConnection()->prepare("SELECT value FROM nibe_system_config WHERE config_key = 'mqtt_state'");
    $stmt->execute();
    $s = json_decode((string)$stmt->fetchColumn(), true);
    return (is_array($s) ? $s : []) + ['ok' => 0, 'count' => 0, 'error' => '', 'error_at' => 0, 'discovery' => 0, 'broker' => '', 'eedc' => []];
}

function nibeMqttSaveState(array $state): void {
    $json = json_encode($state, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $pdo = getDbConnection();
    $pdo->prepare(nibeDbInsertIgnore() . " INTO nibe_system_config (config_key, value, updated_at) VALUES ('mqtt_state', '', NOW())")->execute();
    $pdo->prepare("UPDATE nibe_system_config SET value = ?, updated_at = NOW() WHERE config_key = 'mqtt_state'")->execute([$json]);
}

// ============================================================================
// Senden
// ============================================================================

/**
 * Sendet die gewählten Datenpunkte. Wirft nie eine Ausnahme: InfluxDB, Alarme und Steuerung laufen
 * weiter, auch wenn der Broker aus ist.
 *
 * @param array $pointsByDevice deviceId => Datenpunkte aus processApiData(). Geräte, deren Abfrage
 *                              fehlgeschlagen ist, fehlen hier. Für sie wird nichts gesendet.
 * @return array ['sent' => int, 'skipped' => int, 'error' => string]
 */
function nibeMqttRun(array $pointsByDevice, array $devices, bool $dryRun = false, ?callable $log = null): array {
    $log = $log ?? function ($m) {
    };
    $result = ['sent' => 0, 'skipped' => 0, 'error' => ''];
    $client = null;
    $state = null;
    $done = [];   // nach der Bestätigung in der Datenbank zu vermerken: [Topic, SQL-Werte]
    $removed = [];
    $eedcSent = [];
    try {
        $state = nibeMqttState();
        $now = time();
        // Anderer Broker: dort ist noch nichts bekannt, also alles senden
        $broker = MQTT_HOST . ':' . MQTT_PORT;
        $fresh = $state['broker'] !== $broker;
        $discoveryDue = $fresh || $now - (int)$state['discovery'] >= NIBE_MQTT_DISCOVERY || (int)$state['discovery'] > $now;

        $config = [];  // Topic => Inhalt
        $values = [];
        $clear = [];
        foreach ($devices as $device) {
            $deviceId = (int)$device['deviceId'];
            $key = nibeMqttDeviceKey($device);
            $points = $pointsByDevice[$deviceId] ?? [];
            if ($points && !nibeMqttRows($deviceId) && !$dryRun && ($ids = nibeMqttDefaultIds($points))) {
                nibeMqttSaveSelection($deviceId, $ids, $points); // Standard-Auswahl festhalten
            }
            $rows = nibeMqttRows($deviceId);
            $selected = array_fill_keys(nibeMqttSelectedIds($deviceId, $points), true);

            foreach ($rows as $id => $r) {
                if (!isset($selected[$id]) && (string)$r['topic'] !== '') {
                    $clear[] = nibeMqttConfigTopic($key, $id);
                    $clear[] = $r['topic'];
                    $removed[] = [$r['topic'], $deviceId, $id];
                }
            }
            foreach ($points as $p) {
                $id = (int)$p['variableid'];
                if (!isset($selected[$id])) {
                    continue;
                }
                $value = nibeMqttValue($p);
                if ($value === null) {
                    $result['skipped']++;
                    $log("kein gültiger Wert, wird nicht gesendet: $id " . nibeMqttTitle($p));
                    continue;
                }
                $topic = MQTT_PREFIX . "/$key/$id";
                $r = $rows[$id] ?? ['topic' => '', 'last_value' => null, 'last_sent' => 0];
                $new = (string)$r['topic'] !== $topic;
                if ($discoveryDue || $new) {
                    $config[nibeMqttConfigTopic($key, $id)] = nibeMqttDiscovery($p, $key, $topic, (string)$device['name']);
                }
                if ($new && (string)$r['topic'] !== '') {
                    $clear[] = $r['topic']; // Präfix geändert: alten Wert beim Broker löschen
                }
                $age = $now - (int)$r['last_sent'];
                if ($fresh || $new || (string)$r['last_value'] !== $value || $age >= NIBE_MQTT_RESEND || $age < 0) {
                    $values[$topic] = $value;
                    $done[] = [$topic, $value, $deviceId, $id];
                    $log("$topic = $value " . $p['unit'] . '  (' . nibeMqttTitle($p) . ')');
                }
            }
        }

        // EEDC: bei jedem Durchlauf, weil EEDC die Topics beim Speichern seiner Einstellungen auf 0 setzt
        $eedc = nibeMqttEedcValues($pointsByDevice);
        foreach ($eedc as $topic => [$value, $p]) {
            $log("$topic = $value  (" . nibeMqttTitle($p) . ')');
        }
        preg_match(NIBE_EEDC_TOPIC, (string)MQTT_EEDC_TOPIC, $base);
        foreach ((array)$state['eedc'] as $topic) { // EEDC-Topic geändert oder entfernt
            if (!$base || !preg_match('~^' . preg_quote($base[1], '~') . '/\w+/' . preg_quote($base[2], '~') . '/~', $topic)) {
                $clear[] = $topic;
            } else {
                $eedcSent[] = $topic;
            }
        }

        if ($dryRun) {
            $result['sent'] = count($values) + count($eedc);
            return $result;
        }
        if (!$config && !$values && !$clear && !$eedc) {
            return $result;
        }

        $client = nibeMqttConnect();
        foreach ($clear as $topic) {
            $client->publish($topic, '');
        }
        foreach ($config as $topic => $json) { // zuerst anmelden, dann die Werte
            $client->publish($topic, $json);
        }
        foreach ($values as $topic => $value) {
            $client->publish($topic, $value);
        }
        foreach ($eedc as $topic => [$value]) {
            $client->publish($topic, $value);
            $eedcSent[] = $topic;
        }
        $client->flush();
        if ($discoveryDue && $config) {
            $state['discovery'] = $now;
        }
        $state = ['ok' => $now, 'error' => '', 'error_at' => 0, 'broker' => $broker,
                  'count' => count($values) + count($eedc), 'eedc' => array_values(array_unique($eedcSent))] + $state;
    } catch (Throwable $e) {
        $result['error'] = $e->getMessage();
        if ($state !== null) {
            $state['error'] = $e->getMessage();
            $state['error_at'] = time();
        }
        debugLog('MQTT: Senden fehlgeschlagen', ['error' => $e->getMessage()], 'ERROR');
    } finally {
        if ($client) {
            $client->close();
        }
    }

    if ($dryRun || $state === null) {
        return $result;
    }
    try {
        if ($client) {
            $pdo = getDbConnection();
            $pdo->beginTransaction();
            $upd = $pdo->prepare('UPDATE nibe_mqtt_punkte SET topic = ?, last_value = ?, last_sent = ? WHERE deviceId = ? AND api_id = ?');
            foreach ($done as [$topic, $value, $deviceId, $id]) {
                // Nach einem Abbruch nur vermerken, was sicher angekommen ist
                if ($result['error'] === '' || $client->isAcked($topic)) {
                    $upd->execute([$topic, $value, time(), $deviceId, $id]);
                    $result['sent']++;
                }
            }
            if ($result['error'] === '') {
                foreach ($removed as [, $deviceId, $id]) {
                    $upd->execute([null, null, 0, $deviceId, $id]);
                }
                $result['sent'] += count($eedc);
            }
            $pdo->commit();
        }
        nibeMqttSaveState($state);
    } catch (Throwable $e) {
        $result['error'] = $result['error'] ?: $e->getMessage();
        debugLog('MQTT: Zustand konnte nicht gespeichert werden', ['error' => $e->getMessage()], 'ERROR');
    }
    return $result;
}
