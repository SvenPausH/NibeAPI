<?php
/**
 * Einstellungen
 * settings.php
 *
 * - Beschreibt alle Einstellungen (Typ, Standardwert, Beschriftung)
 * - Lädt die Einstellungen aus der Datenbank (Tabelle nibe_settings), wenn USE_DB = true
 * - Übernimmt beim ersten Start automatisch die Werte aus einer bisherigen config.php
 *   (oder aus Umgebungsvariablen/.env bei Docker) in die Datenbank und benennt die alte
 *   config.php um. Danach wird nur noch die Datenbank gelesen.
 * - Ohne Datenbank (USE_DB = false) gelten wie bisher die Werte aus der config.php.
 *
 * Wird über bootstrap.php geladen, nie direkt.
 */

// In der config.php bleiben nur diese Werte – ohne sie kann die Datenbank nicht erreicht werden
const NIBE_BOOTSTRAP_KEYS = ['USE_DB', 'DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD', 'DB_CHARSET',
    'DB_TYPE', 'DB_SQLITE_FILE', 'NIBE_DATA_DIR', 'NIBE_BACKUP_DIR'];

// Topic einer Wärmepumpe in EEDC, z. B. eedc/1_Haus/energy/inv/3_Nibe/stromverbrauch_kwh
const NIBE_EEDC_TOPIC = '~^(eedc/\d+(?:_[^/#+]*)?)/(?:energy|live)/(inv/\d+(?:_[^/#+]*)?)(?:/\w*)?$~Du';

/**
 * Alle Einstellungen, gruppiert für die Einstellungsseite
 */
function nibeSettingsSchema(): array {
    static $schema = null;
    if ($schema !== null) {
        return $schema;
    }

    $intervals = nibeSettingsUpdateIntervals();

    $schema = [
        'api' => ['title' => 'Nibe REST API', 'icon' => '🔌', 'fields' => [
            'API_BASE_URL' => ['type' => 'url', 'default' => 'https://192.168.1.44:8443',
                'label' => 'Adresse der Wärmepumpe',
                'help'  => 'Nur Protokoll, IP/Hostname und Port – ohne Pfad. Beispiel: https://192.168.1.44:8443'],
            'API_USERNAME' => ['type' => 'string', 'default' => '',
                'label' => 'Benutzername', 'help' => 'Wird an der Wärmepumpe unter Menü 7.5.15 festgelegt.'],
            'API_PASSWORD' => ['type' => 'password', 'default' => '',
                'label' => 'Passwort', 'help' => 'Wird an der Wärmepumpe unter Menü 7.5.15 festgelegt.'],
            'API_KEY' => ['type' => 'password', 'default' => '',
                'label' => 'API-Token (Bearer)', 'help' => 'Nur nötig, wenn statt Benutzer/Passwort ein Token verwendet wird.'],
            'API_VERSION' => ['type' => 'string', 'default' => 'v1', 'required' => true,
                'label' => 'API-Version', 'help' => 'Normalerweise v1.'],
            'API_TIMEOUT' => ['type' => 'int', 'default' => 30, 'min' => 1, 'max' => 300,
                'label' => 'Timeout (Sekunden)', 'help' => 'Maximale Wartezeit auf eine Antwort der Wärmepumpe.'],
        ]],

        'login' => ['title' => 'Anmeldung', 'icon' => '🔐', 'fields' => [
            'LOGIN_ENABLED' => ['type' => 'bool', 'default' => false,
                'label' => 'Anmeldung erforderlich',
                'help'  => 'Alle Seiten sind dann nur nach Anmeldung erreichbar. Passwort vergessen? Ohne Docker in der config.php '
                         . "define('LOGIN_ENABLED', false); eintragen, bei Docker in der .env LOGIN_ENABLED=false – "
                         . 'dann ist die Anmeldung abgeschaltet, bis die Zeile wieder entfernt wird.'],
            'LOGIN_USERNAME' => ['type' => 'string', 'default' => '', 'label' => 'Benutzername'],
            'LOGIN_PASSWORD' => ['type' => 'passwordhash', 'default' => '',
                'label' => 'Passwort', 'help' => 'Mindestens 8 Zeichen. Wird nur verschlüsselt (als Hash) gespeichert.'],
            'LOGIN_SESSION_DAYS' => ['type' => 'int', 'default' => 30, 'min' => 1, 'max' => 365,
                'label' => 'Angemeldet bleiben (Tage)', 'help' => 'Danach ist eine neue Anmeldung nötig.'],
        ]],

        'display' => ['title' => 'Anzeige & Datenbank-Log', 'icon' => '🖥️', 'fields' => [
            'API_UPDATE_INTERVAL' => ['type' => 'select', 'default' => 10000, 'cast' => 'int', 'options' => $intervals,
                'label' => 'Standard-Aktualisierung', 'help' => 'Wie oft die Übersicht beim Öffnen neu geladen wird.'],
            'API_MAX_HISTORY' => ['type' => 'int', 'default' => 5, 'min' => 1, 'max' => 100,
                'label' => 'History-Einträge pro Datenpunkt', 'help' => 'Anzahl der angezeigten Änderungen in der Übersicht.'],
            'HIDE_VALUES' => ['type' => 'list', 'default' => ['-3.276', '-320000'],
                'label' => 'Werte ausblenden',
                'help'  => 'Datenpunkte mit diesen Werten werden ausgeblendet (z. B. nicht angeschlossene Sensoren). Durch Komma getrennt.'],
            'NO_DB_UPDATE_APIID' => ['type' => 'intlist', 'default' => [781, 1704],
                'label' => 'Nicht protokollieren (API-IDs)',
                'help'  => 'Diese Datenpunkte ändert die Wärmepumpe ständig selbst (z. B. 781 Gradminuten, 1704 Begrenzung GM). Durch Komma getrennt.'],
            'TIMEZONE' => ['type' => 'timezone', 'default' => 'Europe/Berlin',
                'label' => 'Zeitzone', 'help' => 'Beispiel: Europe/Berlin'],
            'LANGUAGE' => ['type' => 'select', 'default' => 'de', 'options' => nibeSettingsLanguages(),
                'label' => 'Sprache der Wärmepumpe',
                'help'  => 'In dieser Sprache liefert die Wärmepumpe die Bezeichnungen der Datenpunkte und die Alarmtexte. '
                         . 'Ohne passende Sprache antwortet sie auf Englisch. Gespeicherte Bezeichnungen werden beim nächsten '
                         . 'Durchlauf des Cronjobs (bzw. beim Öffnen der Übersicht im Web-Modus) übernommen.'],
        ]],

        'notify' => ['title' => 'Alarme & Benachrichtigungen', 'icon' => '🔔', 'fields' => [
            'NOTIFICATIONS_CHECK_BY' => ['type' => 'select', 'default' => 'CRON',
                'options' => ['CRON' => 'Cronjob / Hintergrund-Aufgabe', 'WEB' => 'Webseite (nur solange sie geöffnet ist)'],
                'label' => 'Alarme prüfen durch', 'help' => 'Bei Docker immer „Cronjob“ – die Hintergrund-Aufgabe läuft dort automatisch.'],
            'NOTIFICATIONS_CHECK_INTERVAL' => ['type' => 'int', 'default' => 300, 'min' => 0, 'max' => 86400,
                'label' => 'Prüf-Intervall (Sekunden)',
                'help'  => 'Bei „Webseite“: wie oft die geöffnete Seite prüft. Bei „Cronjob“ gibt der Cronjob den Takt vor '
                         . '(empfohlen jede Minute, bei Docker automatisch) – dann erscheint die Warnung „Cronjob läuft nicht“, '
                         . 'wenn die letzte Aktualisierung länger als doppelt so lange zurückliegt. Auch die Alarm-Seite lädt in diesem Takt neu.'],
            'NOTIFY_MIN_SEVERITY' => ['type' => 'select', 'default' => 1, 'cast' => 'int',
                'options' => [0 => 'Info', 1 => 'Warnung', 2 => 'Alarm', 3 => 'Kritisch'],
                'label' => 'Benachrichtigen ab', 'help' => 'Meldungen mit geringerer Wichtigkeit werden nicht verschickt.'],
            'NOTIFY_COOLDOWN_MINUTES' => ['type' => 'int', 'default' => 5, 'min' => 0, 'max' => 10080,
                'label' => 'Wiederholsperre (Minuten)', 'help' => 'Dieselbe Meldung frühestens nach dieser Zeit erneut senden.'],
        ]],

        'email' => ['title' => 'E-Mail', 'icon' => '✉️', 'fields' => [
            'NOTIFY_EMAIL_ENABLED' => ['type' => 'bool', 'default' => false, 'label' => 'E-Mail-Benachrichtigung aktiv'],
            'NOTIFY_EMAIL_METHOD' => ['type' => 'select', 'default' => 'smtp',
                'options' => ['smtp' => 'SMTP-Server', 'mail' => 'PHP mail()'],
                'label' => 'Versandart', 'help' => 'Bei Docker immer SMTP verwenden.'],
            'NOTIFY_SMTP_HOST' => ['type' => 'string', 'default' => 'smtp.example.com',
                'label' => 'SMTP-Server', 'help' => 'z. B. smtp.gmail.com, smtp.ionos.de'],
            'NOTIFY_SMTP_PORT' => ['type' => 'int', 'default' => 587, 'min' => 1, 'max' => 65535,
                'label' => 'SMTP-Port', 'help' => '587 (TLS), 465 (SSL), 25 (unverschlüsselt)'],
            'NOTIFY_SMTP_SECURITY' => ['type' => 'select', 'default' => 'tls',
                'options' => ['tls' => 'TLS (STARTTLS)', 'ssl' => 'SSL', '' => 'keine'],
                'label' => 'Verschlüsselung'],
            'NOTIFY_SMTP_AUTH' => ['type' => 'bool', 'default' => true, 'label' => 'Anmeldung am SMTP-Server erforderlich'],
            'NOTIFY_SMTP_USERNAME' => ['type' => 'string', 'default' => '', 'label' => 'SMTP-Benutzer'],
            'NOTIFY_SMTP_PASSWORD' => ['type' => 'password', 'default' => '', 'label' => 'SMTP-Passwort'],
            'NOTIFY_EMAIL_FROM' => ['type' => 'emaillist', 'default' => 'nibe@example.com', 'single' => true,
                'label' => 'Absender-Adresse'],
            'NOTIFY_EMAIL_FROM_NAME' => ['type' => 'string', 'default' => 'Nibe Notification Monitor', 'label' => 'Absender-Name'],
            'NOTIFY_EMAIL_TO' => ['type' => 'emaillist', 'default' => 'admin@example.com',
                'label' => 'Empfänger', 'help' => 'Mehrere Adressen durch Komma trennen.'],
            'NOTIFY_EMAIL_SUBJECT' => ['type' => 'string', 'default' => '[Nibe] Neue Notification', 'label' => 'Betreff'],
        ]],

        'telegram' => ['title' => 'Telegram', 'icon' => '💬', 'fields' => [
            'NOTIFY_TELEGRAM_ENABLED' => ['type' => 'bool', 'default' => false, 'label' => 'Telegram-Benachrichtigung aktiv'],
            'NOTIFY_TELEGRAM_BOT_TOKEN' => ['type' => 'password', 'default' => '',
                'label' => 'Bot-Token', 'help' => 'Bekommst du von @BotFather.'],
            'NOTIFY_TELEGRAM_CHAT_ID' => ['type' => 'string', 'default' => '', 'label' => 'Chat-ID'],
        ]],

        'control' => ['title' => 'Steuerung', 'icon' => '⚙️', 'fields' => [
            'CONTROL_ENABLED' => ['type' => 'bool', 'default' => false,
                'label' => 'Steuerung aktiv',
                'help'  => 'Erst einschalten, wenn die Regeln unter „Steuerung“ fertig sind. Ausgeschaltet werden keine Werte an die Anlage gesendet.'],
            'CONTROL_RESEND_MINUTES' => ['type' => 'int', 'default' => 10, 'min' => 0, 'max' => 1440,
                'label' => 'Erneut senden nach (Minuten)',
                'help'  => 'Wurde ein Wert nicht übernommen, wird er frühestens nach dieser Zeit erneut gesendet. 0 = sofort.'],
            'CONTROL_LOG_RETENTION_DAYS' => ['type' => 'int', 'default' => 90, 'min' => 0, 'max' => 3650,
                'label' => 'Protokoll aufbewahren (Tage)', 'help' => '0 = nie löschen.'],
        ]],

        'influx' => ['title' => 'InfluxDB', 'icon' => '📈', 'fields' => [
            'INFLUX_ENABLED' => ['type' => 'bool', 'default' => false, 'label' => 'InfluxDB aktiv'],
            'INFLUX_VERSION' => ['type' => 'select', 'default' => 1, 'cast' => 'int',
                'options' => [1 => 'InfluxDB 1.x', 2 => 'InfluxDB 2.x'], 'label' => 'Version'],
            'INFLUX_URL' => ['type' => 'url', 'default' => 'http://192.168.1.100:8086', 'allowPath' => true, 'label' => 'URL'],
            'INFLUX_BUCKET' => ['type' => 'string', 'default' => 'nibe',
                'label' => 'Bucket / Datenbank', 'help' => 'Bei 1.x der Name der Datenbank.'],
            'INFLUX_TOKEN' => ['type' => 'password', 'default' => '', 'label' => 'Token (nur 2.x)'],
            'INFLUX_ORG' => ['type' => 'string', 'default' => '', 'label' => 'Organisation (nur 2.x)'],
            'INFLUX_USERNAME' => ['type' => 'string', 'default' => '', 'label' => 'Benutzer (nur 1.x)'],
            'INFLUX_PASSWORD' => ['type' => 'password', 'default' => '', 'label' => 'Passwort (nur 1.x)'],
            'INFLUX_HOLDING' => ['type' => 'rangelist', 'default' => 'all',
                'label' => 'Holding Register (schreibbar)',
                'help'  => '„all“ oder Modbus-IDs und Bereiche, z. B. 47011, 47012, 100-200'],
            'INFLUX_INPUT' => ['type' => 'rangelist', 'default' => 'all',
                'label' => 'Input Register (nur lesbar)', 'help' => 'wie oben'],
            'INFLUX_HIDE_VALUES' => ['type' => 'list', 'default' => ['-3.276', '-320000'],
                'label' => 'Werte nicht schreiben', 'help' => 'Berechnete Werte (nach Divisor), durch Komma getrennt.'],
            'INFLUX_BATCH_SIZE' => ['type' => 'int', 'default' => 100, 'min' => 1, 'max' => 10000, 'label' => 'Batch-Größe'],
            'INFLUX_TIMEOUT' => ['type' => 'int', 'default' => 10, 'min' => 1, 'max' => 300, 'label' => 'Timeout (Sekunden)'],
        ]],

        'mqtt' => ['title' => 'MQTT / Home Assistant', 'icon' => '📡', 'fields' => [
            'MQTT_ENABLED' => ['type' => 'bool', 'default' => false, 'label' => 'MQTT aktiv',
                'help' => 'Sendet Werte an einen MQTT-Broker. Home Assistant legt die Sensoren von selbst an. '
                        . 'NibeAPI sendet nur, über MQTT lässt sich nichts an der Wärmepumpe ändern.'],
            'MQTT_HOST' => ['type' => 'host', 'default' => '', 'label' => 'Broker',
                'help' => 'IP-Adresse oder Name, z. B. 192.168.1.50'],
            'MQTT_PORT' => ['type' => 'int', 'default' => 1883, 'min' => 1, 'max' => 65535,
                'label' => 'Port', 'help' => '1883 ohne, 8883 mit Verschlüsselung (TLS)'],
            'MQTT_USERNAME' => ['type' => 'string', 'default' => '', 'label' => 'Benutzer', 'help' => 'Leer lassen, wenn der Broker keine Anmeldung verlangt.'],
            'MQTT_PASSWORD' => ['type' => 'password', 'default' => '', 'label' => 'Passwort'],
            'MQTT_TLS' => ['type' => 'bool', 'default' => false, 'label' => 'Verschlüsselt (TLS)'],
            'MQTT_TLS_VERIFY' => ['type' => 'bool', 'default' => true, 'label' => 'Zertifikat prüfen',
                'help' => 'Nur mit TLS. Bei selbst ausgestellten Zertifikaten ausschalten, z. B. beim Victron Cerbo GX.'],
            'MQTT_PREFIX' => ['type' => 'mqttprefix', 'default' => 'nibeapi', 'label' => 'Präfix der Topics',
                'help' => 'Die Werte stehen unter Präfix/Seriennummer/API-ID.'],
            'MQTT_EEDC_TOPIC' => ['type' => 'eedctopic', 'default' => '', 'label' => 'EEDC-Topic (optional)',
                'help' => 'Sendet Stromverbrauch, Wärme, Leistung und Temperaturen zusätzlich direkt an EEDC. Dazu in EEDC unter '
                        . 'Einstellungen → Datenquellen → „MQTT-Topics“ ein beliebiges Topic der Wärmepumpe kopieren und hier einfügen, '
                        . 'z. B. eedc/1_Haus/energy/inv/3_Nibe/stromverbrauch_kwh. Leer lassen, wenn EEDC die Werte aus Home Assistant liest.'],
        ]],

        'debug' => ['title' => 'Fehlersuche', 'icon' => '🐞', 'fields' => [
            'DEBUG_MODE' => ['type' => 'bool', 'default' => false,
                'label' => 'PHP-Fehler anzeigen', 'help' => 'Nur zur Fehlersuche einschalten.'],
            'DEBUG_LOGGING' => ['type' => 'bool', 'default' => false, 'label' => 'Debug-Log schreiben'],
            'DEBUG_LOG_PATH' => ['type' => 'path', 'default' => nibeSettingsDefaultLogPath(),
                'label' => 'Log-Verzeichnis', 'help' => 'Absoluter Pfad, muss für den Webserver beschreibbar sein.'],
            'DEBUG_LOG_FILE' => ['type' => 'filename', 'default' => 'nibe.log', 'label' => 'Log-Datei'],
            'DEBUG_LOG_MAX_SIZE' => ['type' => 'int', 'default' => 10 * 1024 * 1024, 'min' => 1024, 'max' => 1024 * 1024 * 1024,
                'label' => 'Max. Log-Größe (Bytes)', 'help' => '10485760 = 10 MB'],
            'INFLUX_DEBUG_FILE' => ['type' => 'bool', 'default' => false,
                'label' => 'InfluxDB-Debug-Datei', 'help' => 'Schreibt alle an InfluxDB gesendeten Daten zusätzlich in influx_debug.txt.'],
            'INFLUX_DEBUG_MAX_SIZE' => ['type' => 'int', 'default' => 10 * 1024 * 1024, 'min' => 1024, 'max' => 1024 * 1024 * 1024,
                'label' => 'Max. Größe InfluxDB-Debug (Bytes)'],
        ]],
    ];
    return $schema;
}

/** Alle Einstellungen als flache Liste KEY => Definition */
function nibeSettingsFields(): array {
    static $fields = null;
    if ($fields === null) {
        $fields = [];
        foreach (nibeSettingsSchema() as $group) {
            $fields += $group['fields'];
        }
    }
    return $fields;
}

/** Sprachen für die Antworten der Wärmepumpe: Code => [Anzeigename, Accept-Language] */
function nibeSettingsLanguageList(): array {
    return [
        'de' => ['Deutsch', 'de-DE'],
        'en' => ['English', 'en-GB'],
        'sv' => ['Svenska', 'sv-SE'],
        'nb' => ['Norsk', 'nb-NO'],
        'da' => ['Dansk', 'da-DK'],
        'fi' => ['Suomi', 'fi-FI'],
        'nl' => ['Nederlands', 'nl-NL'],
        'fr' => ['Français', 'fr-FR'],
        'it' => ['Italiano', 'it-IT'],
        'es' => ['Español', 'es-ES'],
        'pl' => ['Polski', 'pl-PL'],
        'cs' => ['Čeština', 'cs-CZ'],
        'sk' => ['Slovenčina', 'sk-SK'],
        'sl' => ['Slovenščina', 'sl-SI'],
        'hu' => ['Magyar', 'hu-HU'],
        'et' => ['Eesti', 'et-EE'],
        'lv' => ['Latviešu', 'lv-LV'],
        'lt' => ['Lietuvių', 'lt-LT'],
        'ru' => ['Русский', 'ru-RU'],
    ];
}

function nibeSettingsLanguages(): array {
    return array_map(fn($l) => $l[0], nibeSettingsLanguageList());
}

/**
 * Accept-Language-Header für alle Anfragen an die Nibe REST API.
 * Danach richtet sich die Sprache der Bezeichnungen und Alarmtexte in der Antwort.
 */
function nibeApiLanguageHeader(): string {
    $list = nibeSettingsLanguageList();
    $code = defined('LANGUAGE') && isset($list[LANGUAGE]) ? LANGUAGE : 'de';
    return 'Accept-Language: ' . $list[$code][1] . ',' . $code . ';q=0.9' . ($code !== 'en' ? ',en;q=0.5' : '');
}

function nibeSettingsUpdateIntervals(): array {
    return [5000 => '5 Sekunden', 10000 => '10 Sekunden', 15000 => '15 Sekunden',
            30000 => '30 Sekunden', 60000 => '60 Sekunden'];
}

function nibeSettingsDefaultLogPath(): string {
    return is_dir('/var/log/nibeapi') ? '/var/log/nibeapi/' : __DIR__ . '/logs/';
}

// ============================================================================
// Umwandeln von Werten
// ============================================================================

/** Text (aus .env oder Formular) in den richtigen Typ umwandeln. Fehler landen in $error. */
function nibeSettingsParse(array $f, $raw, ?string &$error = null) {
    $error = null;
    $s = is_string($raw) ? trim($raw) : $raw;

    switch ($f['type']) {
        case 'bool':
            if (is_bool($s)) {
                return $s;
            }
            return in_array(strtolower((string)$s), ['1', 'true', 'yes', 'on', 'ja'], true);

        case 'int':
            if (!preg_match('/^-?\d+$/', (string)$s)) {
                $error = 'Bitte eine ganze Zahl eingeben.';
                return $f['default'];
            }
            $v = (int)$s;
            if ((isset($f['min']) && $v < $f['min']) || (isset($f['max']) && $v > $f['max'])) {
                $error = "Erlaubt ist {$f['min']} bis {$f['max']}.";
            }
            return $v;

        case 'select':
            $key = (string)$s;
            $allowed = array_map('strval', array_keys($f['options']));
            if (!in_array($key, $allowed, true)) {
                $error = 'Ungültige Auswahl.';
                return $f['default'];
            }
            return ($f['cast'] ?? '') === 'int' ? (int)$key : $key;

        case 'url':
            $v = rtrim((string)$s, '/');
            $parts = parse_url($v);
            if ($v === '' || !$parts || !in_array($parts['scheme'] ?? '', ['http', 'https'], true) || empty($parts['host'])) {
                $error = 'Bitte eine Adresse wie https://192.168.1.44:8443 eingeben.';
            } elseif (empty($f['allowPath']) && (isset($parts['path']) || isset($parts['query']))) {
                $error = 'Bitte ohne Pfad angeben, nur z. B. https://192.168.1.44:8443';
            }
            return $v;

        case 'list':
            return array_values(array_filter(array_map('trim', explode(',', (string)$s)), 'strlen'));

        case 'intlist':
            $items = array_values(array_filter(array_map('trim', explode(',', (string)$s)), 'strlen'));
            foreach ($items as $i) {
                if (!preg_match('/^\d+$/', $i)) {
                    $error = "„{$i}“ ist keine Zahl.";
                }
            }
            return array_map('intval', $items);

        case 'rangelist':
            if ($s === '' || strtolower((string)$s) === 'all') {
                return 'all';
            }
            $out = [];
            foreach (array_filter(array_map('trim', explode(',', (string)$s)), 'strlen') as $i) {
                if (preg_match('/^\d+$/', $i)) {
                    $out[] = (int)$i;
                } elseif (preg_match('/^\d+\s*-\s*\d+$/', $i)) {
                    $out[] = preg_replace('/\s+/', '', $i);
                } else {
                    $error = "„{$i}“ ist weder eine Zahl noch ein Bereich wie 100-200.";
                }
            }
            return $out;

        case 'emaillist':
            $items = array_values(array_filter(array_map('trim', explode(',', (string)$s)), 'strlen'));
            foreach ($items as $i) {
                if (!filter_var($i, FILTER_VALIDATE_EMAIL)) {
                    $error = "„{$i}“ ist keine gültige E-Mail-Adresse.";
                }
            }
            if (!empty($f['single']) && count($items) > 1) {
                $error = 'Bitte nur eine Adresse angeben.';
            }
            return implode(',', $items);

        case 'timezone':
            if (!in_array((string)$s, timezone_identifiers_list(), true)) {
                $error = 'Unbekannte Zeitzone.';
                return $f['default'];
            }
            return (string)$s;

        case 'path':
            $v = (string)$s;
            if ($v === '' || $v[0] !== '/' || strpos($v, '..') !== false) {
                $error = 'Bitte einen absoluten Pfad ohne „..“ angeben.';
            }
            return rtrim($v, '/') . '/';

        case 'host':
            if (!preg_match('/^[A-Za-z0-9._:-]*$/D', (string)$s)) {
                $error = 'Bitte nur die IP-Adresse oder den Namen eingeben, ohne mqtt:// und ohne Port.';
            }
            return (string)$s;

        case 'mqttprefix':
            $v = trim((string)$s, '/');
            if (!preg_match('~^[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)*$~D', $v) || strlen($v) > 100) {
                $error = 'Erlaubt sind Buchstaben, Ziffern, Minus, Unterstrich und / als Trenner.';
            } elseif (in_array(strtolower(explode('/', $v)[0]), ['n', 'r', 'w', 'homeassistant', 'eedc'], true)) {
                $error = 'Dieses Präfix ist vergeben (N, R und W gehören Victron, dazu homeassistant und eedc).';
            }
            return $v;

        case 'eedctopic':
            $v = (string)$s;
            if ($v !== '' && (strlen($v) > 200 || !preg_match(NIBE_EEDC_TOPIC, $v))) {
                $error = 'Bitte ein Topic der Wärmepumpe aus EEDC einfügen, z. B. eedc/1_Haus/energy/inv/3_Nibe/stromverbrauch_kwh';
            }
            return $v;

        case 'filename':
            if (!preg_match('/^[A-Za-z0-9._-]+$/', (string)$s)) {
                $error = 'Nur Buchstaben, Ziffern, Punkt, Minus und Unterstrich.';
            }
            return (string)$s;

        case 'passwordhash':
            $v = (string)$s;
            if ($v === '' || preg_match('/^\$(2y|2a|2b|argon2i|argon2id)\$/', $v)) {
                return $v;
            }
            if (strlen($v) < 8) {
                $error = 'Bitte mindestens 8 Zeichen verwenden.';
            }
            return password_hash($v, PASSWORD_DEFAULT);

        default: // string, password
            if (!empty($f['required']) && (string)$s === '') {
                $error = 'Darf nicht leer sein.';
            }
            return (string)$s;
    }
}

/** Wert für ein Formularfeld als Text */
function nibeSettingsToText(array $f, $value): string {
    if ($f['type'] === 'bool') {
        return $value ? '1' : '0';
    }
    if (is_array($value)) {
        return implode(', ', $value);
    }
    return (string)$value;
}

// ============================================================================
// Datenbank
// ============================================================================

function nibeSettingsPdo(): PDO {
    static $pdo = null;
    if ($pdo === null) {
        $pdo = nibeDbConnect(false, [PDO::ATTR_TIMEOUT => 5]);
    }
    return $pdo;
}

function nibeSettingsCreateTable(PDO $pdo): void {
    if (nibeDbIsSqlite()) {
        return; // legt nibeSqliteSchema() beim Verbinden an
    }
    $pdo->exec("CREATE TABLE IF NOT EXISTS `nibe_settings` (
        `name` VARCHAR(64) NOT NULL,
        `value` TEXT NULL,
        `updated_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (`name`)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
}

/**
 * Liest alle Zeilen aus nibe_settings. Legt die Tabelle an, falls sie fehlt.
 * Rückgabe: [einstellungen, meta]  (Meta-Einträge beginnen mit "_")
 */
function nibeSettingsReadRows(PDO $pdo): array {
    try {
        $rows = $pdo->query("SELECT `name`, `value` FROM `nibe_settings`")->fetchAll(PDO::FETCH_KEY_PAIR);
    } catch (PDOException $e) {
        if ($e->getCode() !== '42S02') { // 42S02 = Tabelle existiert nicht
            throw $e;
        }
        nibeSettingsCreateTable($pdo);
        $rows = [];
    }
    $fields = nibeSettingsFields();
    $values = [];
    $meta = [];
    foreach ($rows as $name => $json) {
        $v = json_decode((string)$json, true);
        if ($name[0] === '_') {
            $meta[$name] = $v;
        } elseif (isset($fields[$name])) {
            $values[$name] = $v;
        }
    }
    return [$values, $meta];
}

/** Speichert Einstellungen (KEY => Wert) in der Datenbank */
function nibeSettingsSave(array $values): void {
    $pdo = nibeSettingsPdo();
    nibeSettingsCreateTable($pdo);
    $stmt = $pdo->prepare("INSERT INTO `nibe_settings` (`name`, `value`) VALUES (?, ?) "
        . nibeDbOnDuplicateValue('name'));
    foreach ($values as $name => $value) {
        $stmt->execute([$name, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    }
}

// ============================================================================
// Übernahme aus config.php / Umgebungsvariablen
// ============================================================================

/**
 * Bisherige Werte einsammeln: Konstante aus config.php > Umgebungsvariable (.env) > Standardwert
 * Rückgabe: [werte, herkunft]
 */
function nibeSettingsLegacyValues(): array {
    $values = [];
    $source = [];
    foreach (nibeSettingsFields() as $key => $f) {
        if (defined($key)) {
            $values[$key] = constant($key);
            $source[$key] = 'config.php';
        } elseif (($env = getenv($key)) !== false) {
            // Anmelde-Passwort unverändert lassen (wird erst beim Speichern in der Datenbank gehasht)
            $values[$key] = $f['type'] === 'passwordhash' ? trim($env) : nibeSettingsParse($f, $env);
            $source[$key] = 'env';
        } else {
            $values[$key] = $f['default'];
            $source[$key] = 'default';
        }
        // Docker: Zeitzone aus TZ übernehmen, falls TIMEZONE nicht gesetzt ist
        if ($key === 'TIMEZONE' && $source[$key] === 'default' && ($tz = getenv('TZ')) !== false
            && in_array($tz, timezone_identifiers_list(), true)) {
            $values[$key] = $tz;
            $source[$key] = 'env';
        }
        // DEBUG_LOG_PATH immer mit abschließendem /
        if ($key === 'DEBUG_LOG_PATH' && is_string($values[$key])) {
            $values[$key] = rtrim($values[$key], '/') . '/';
        }
    }
    return [$values, $source];
}

/**
 * Erster Start mit Datenbank: bisherige Werte in die Datenbank schreiben
 * und die alte config.php durch eine kleine Datei nur mit dem Datenbank-Zugang ersetzen.
 */
function nibeSettingsImport(PDO $pdo): ?array {
    return nibeDbWithLock($pdo, 'nibe_settings_import', function () use ($pdo) {
        // Hat ein paralleler Aufruf die Übernahme schon erledigt?
        [$existing] = nibeSettingsReadRows($pdo);
        if ($existing) {
            return null;
        }

        [$values, $source] = nibeSettingsLegacyValues();
        // Ein Klartext-Passwort für die Anmeldung nur als Hash in die Datenbank schreiben
        foreach (nibeSettingsFields() as $key => $f) {
            if ($f['type'] === 'passwordhash' && is_string($values[$key]) && $values[$key] !== '') {
                $values[$key] = nibeSettingsParse($f, $values[$key]);
            }
        }
        $from = in_array('config.php', $source, true) ? 'config.php'
              : (in_array('env', $source, true) ? 'env' : 'default');

        // Update von 3.5: Dort war die Steuerung ohne Eintrag in der config.php eingeschaltet.
        // Gibt es schon aktive Regeln, soll sie nach dem Update weiterlaufen.
        if ($from === 'config.php' && $source['CONTROL_ENABLED'] === 'default' && nibeSettingsHasActiveRules($pdo)) {
            $values['CONTROL_ENABLED'] = true;
        }
        nibeSettingsSave($values);

        $meta = [
            '_imported_at'   => date('Y-m-d H:i:s'),
            '_imported_from' => $from,
            '_imported_keys' => count(array_filter($source, fn($s) => $s !== 'default')),
        ];

        if ($from === 'config.php' && !defined('NIBE_CONFIG_FROM_ENV')) {
            $error = null;
            $backup = nibeSettingsRetireConfigFile($error);
            $meta['_backup_file'] = $backup;
            $meta['_retire_error'] = $error;
        }
        nibeSettingsSave($meta);
        return $meta;
    });
}

/** Gibt es bereits aktive Regeln? (Tabelle fehlt bei neuen Installationen) */
function nibeSettingsHasActiveRules(PDO $pdo): bool {
    try {
        return (bool)$pdo->query("SELECT 1 FROM `nibe_regeln` WHERE `aktiv` = 1 LIMIT 1")->fetchColumn();
    } catch (PDOException $e) {
        return false;
    }
}

/** Inhalt der neuen, kleinen config.php */
function nibeSettingsMinimalConfig(?string $backupName = null): string {
    $e = fn($v) => var_export($v, true);
    $lines = '';
    foreach (NIBE_BOOTSTRAP_KEYS as $key) {
        if ($key !== 'USE_DB' && defined($key)) {
            $lines .= "define('" . $key . "', " . $e(constant($key)) . ");\n";
        }
    }
    $backupLine = $backupName ? " * Die bisherige Datei wurde umbenannt in: {$backupName}\n" : '';
    return "<?php\n"
        . "/**\n"
        . " * NibeAPI – config.php\n"
        . " * Automatisch erstellt am " . date('d.m.Y H:i') . " beim Übernehmen der Einstellungen in die Datenbank.\n"
        . $backupLine
        . " *\n"
        . " * Hier steht nur noch der Zugang zur Datenbank.\n"
        . " * Alle anderen Einstellungen werden auf der Seite „Einstellungen“ (einstellungen.php)\n"
        . " * gepflegt und in der Datenbank gespeichert. Werden hier trotzdem weitere Werte\n"
        . " * eingetragen, haben sie Vorrang und sind auf der Einstellungsseite gesperrt.\n"
        . " */\n\n"
        . "define('USE_DB', true);\n"
        . $lines;
}

/**
 * Alte config.php umbenennen und durch die kleine Version ersetzen.
 * Der neue Name endet bewusst auf .php, damit der Webserver die Passwörter darin nie als Text ausliefert.
 */
function nibeSettingsRetireConfigFile(?string &$error = null): ?string {
    $dir = __DIR__;
    $file = $dir . '/config.php';
    if (!is_file($file)) {
        $error = 'config.php wurde nicht gefunden.';
        return null;
    }
    if (!is_writable($dir)) {
        $error = 'Der Ordner ' . $dir . ' ist für den Webserver nicht beschreibbar.';
        return null;
    }

    $backupName = 'config-alt-' . date('Y-m-d-His') . '.php';
    $tmp = $dir . '/.config.php.neu-' . getmypid();
    if (@file_put_contents($tmp, nibeSettingsMinimalConfig($backupName)) === false) {
        $error = 'Die neue config.php konnte nicht geschrieben werden.';
        return null;
    }
    $perms = @fileperms($file);
    if (!@rename($file, $dir . '/' . $backupName)) {
        @unlink($tmp);
        $error = 'config.php konnte nicht umbenannt werden.';
        return null;
    }
    if (!@rename($tmp, $file)) {
        @rename($dir . '/' . $backupName, $file);
        @unlink($tmp);
        $error = 'Die neue config.php konnte nicht angelegt werden.';
        return null;
    }
    if ($perms) {
        @chmod($file, $perms & 0777);
    }
    if (function_exists('opcache_invalidate')) {
        @opcache_invalidate($file, true);
    }
    return $backupName;
}

// ============================================================================
// Start: alle Einstellungen als Konstanten bereitstellen
// ============================================================================

/**
 * Wird von bootstrap.php direkt nach config.php aufgerufen.
 * Danach sind alle Konstanten (API_BASE_URL, NOTIFY_..., usw.) wie früher verfügbar.
 */
function nibeSettingsInit(): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;

    if (!defined('USE_DB')) {
        define('USE_DB', false);
    }

    $fields = nibeSettingsFields();
    $state = [
        'mode'       => USE_DB ? 'db' : 'file',
        'error'      => null,
        'imported'   => null,
        'meta'       => [],
        'locked'     => [],   // Werte, die (noch) in config.php stehen und deshalb Vorrang haben
        'ignoredEnv' => [],   // Umgebungsvariablen, die nicht mehr gelesen werden
        'source'     => [],
    ];

    foreach ($fields as $key => $f) {
        if (defined($key)) {
            $state['locked'][] = $key;
        }
    }

    $values = null;
    if (USE_DB) {
        try {
            $pdo = nibeSettingsPdo();
            [$values, $meta] = nibeSettingsReadRows($pdo);
            if (!$values) {
                $state['imported'] = nibeSettingsImport($pdo);
                [$values, $meta] = nibeSettingsReadRows($pdo);
                if (!empty($state['imported']['_backup_file'])) {
                    // Die alte Datei ist weg – ab dem nächsten Aufruf gilt die Datenbank
                    $state['locked'] = [];
                }
            }
            $state['meta'] = $meta;
            foreach ($fields as $key => $f) {
                $state['source'][$key] = array_key_exists($key, $values) ? 'db' : 'default';
                if (!in_array($key, $state['locked'], true) && getenv($key) !== false) {
                    $state['ignoredEnv'][] = $key;
                }
            }
        } catch (Throwable $e) {
            $state['error'] = $e->getMessage();
            $values = null;
        }
    }

    if ($values === null) {
        // Ohne Datenbank (oder Datenbank nicht erreichbar): config.php / .env / Standardwerte
        [$values, $state['source']] = nibeSettingsLegacyValues();
        $state['locked'] = [];
    }

    foreach ($fields as $key => $f) {
        if (!defined($key)) {
            define($key, array_key_exists($key, $values) ? $values[$key] : $f['default']);
        } elseif (USE_DB && $state['error'] === null) {
            $state['source'][$key] = 'config.php';
        }
    }

    // Abgeleitete und nicht mehr einstellbare Werte (für älteren Code weiterhin vorhanden)
    $derived = [
        'API_DEVICES_ENDPOINT'  => rtrim(API_BASE_URL, '/') . '/api/' . API_VERSION . '/devices',
        'DEBUG_LOG_FULLPATH'    => rtrim(DEBUG_LOG_PATH, '/') . '/' . DEBUG_LOG_FILE,
        'INFLUX_DEBUG_PATH'     => rtrim(DEBUG_LOG_PATH, '/') . '/influx_debug.txt',
        'API_UPDATE_INTERVALS'  => nibeSettingsUpdateIntervals(),
        'API_SSL_VERIFY'        => false,
        'CACHE_ENABLED'         => false,
        'CACHE_DURATION'        => 300,
    ];
    foreach ($derived as $key => $value) {
        if (!defined($key)) {
            define($key, $value);
        }
    }
    if (!defined('API_URL')) {
        define('API_URL', API_DEVICES_ENDPOINT . '/0/points');
    }

    $GLOBALS['NIBE_SETTINGS_STATE'] = $state;

    // Wie bisher am Ende der config.php
    if (DEBUG_MODE) {
        error_reporting(E_ALL);
        ini_set('display_errors', '1');
    } else {
        error_reporting(0);
        ini_set('display_errors', '0');
    }
    @date_default_timezone_set(TIMEZONE);
    if (DEBUG_LOGGING && !file_exists(DEBUG_LOG_PATH)) {
        @mkdir(DEBUG_LOG_PATH, 0755, true);
    }
}

/** Läuft NibeAPI im Docker-Container? (für passende Hilfetexte) */
function nibeIsDocker(): bool {
    return getenv('NIBEAPI_DOCKER') === '1' || defined('NIBE_CONFIG_FROM_ENV');
}

/** Zustand für die Einstellungsseite */
function nibeSettingsState(): array {
    return $GLOBALS['NIBE_SETTINGS_STATE'] ?? [];
}

/**
 * Verbindung zur Nibe REST API testen
 * Rückgabe: ['ok' => bool, 'message' => string]
 */
function nibeSettingsTestApi(string $baseUrl, string $user, string $pass, string $token, string $version = 'v1'): array {
    $url = rtrim($baseUrl, '/') . '/api/' . $version . '/devices';
    $ch = curl_init($url);
    $headers = ['Accept: application/json', nibeApiLanguageHeader()];
    if ($user !== '' && $pass !== '') {
        $headers[] = 'Authorization: Basic ' . base64_encode($user . ':' . $pass);
    } elseif ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 5,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => false,
        CURLOPT_HTTPHEADER => $headers,
    ]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'message' => 'Keine Verbindung: ' . $err];
    }
    if ($code === 401 || $code === 403) {
        return ['ok' => false, 'message' => "Anmeldung abgelehnt (HTTP {$code}) – Benutzername/Passwort prüfen."];
    }
    if ($code !== 200) {
        return ['ok' => false, 'message' => "Die Wärmepumpe antwortet mit HTTP {$code}."];
    }
    $data = json_decode($body, true);
    $devices = $data['devices'] ?? (is_array($data) ? $data : []);
    $names = [];
    foreach ((array)$devices as $d) {
        if (isset($d['product']['name'])) {
            $names[] = $d['product']['name'];
        }
    }
    return ['ok' => true, 'message' => 'Verbindung erfolgreich' . ($names ? ': ' . implode(', ', $names) : '.')];
}
