<?php
/**
 * API Konfigurationsdatei – Vorlage
 * Dateiname: config.php  (diese Datei nach config.php kopieren)
 *
 * MIT DATENBANK (USE_DB = true, empfohlen):
 *   Es genügt, unten den Abschnitt DATENBANK KONFIGURATION auszufüllen (MariaDB/MySQL oder SQLite).
 *   Beim ersten Aufruf werden alle übrigen Werte dieser Datei in die Datenbank
 *   übernommen, die Datei wird in config-alt-<Datum>.php umbenannt und durch eine
 *   kleine config.php nur mit dem Datenbank-Zugang ersetzt. Danach werden alle
 *   Einstellungen auf der Seite "Einstellungen" (einstellungen.php) gepflegt.
 *
 * OHNE DATENBANK (USE_DB = false):
 *   Alle Einstellungen werden wie bisher aus dieser Datei gelesen.
 *
 * WICHTIG: Diese Datei sollte aus Sicherheitsgründen NICHT in öffentlich
 * zugänglichen Verzeichnissen liegen. Alternativ mit .htaccess schützen.
 */

// ============================================================================
// API KONFIGURATION
// ============================================================================

// API Basis-URL (nur IP/Hostname, keine Pfade!)
define('API_BASE_URL', 'https://192.168.1.44:8443');
define('API_VERSION', 'v1'); // API Version

// Automatisch generierte Endpoints
define('API_DEVICES_ENDPOINT', API_BASE_URL . '/api/' . API_VERSION . '/devices');

// Backwards Compatibility: Wird dynamisch beim ersten Device gesetzt
if (!defined('API_URL')) {
    define('API_URL', API_DEVICES_ENDPOINT . '/0/points'); // Fallback für alten Code
}

// ============================================================================
// NOTIFICATIONS KONFIGURATION
// ============================================================================

// Notifications Update-Intervall (in Sekunden, 0 = deaktiviert)
define('NOTIFICATIONS_CHECK_INTERVAL', 300); // Alle 5 Minuten

// ============================================================================
// NOTIFICATION MONITOR KONFIGURATION
// ============================================================================

// E-Mail Benachrichtigungen
define('NOTIFY_EMAIL_ENABLED', true);
define('NOTIFY_EMAIL_METHOD', 'smtp'); // 'smtp' oder 'mail' (PHP mail())

// SMTP Einstellungen
define('NOTIFY_SMTP_HOST', 'smtp.example.com'); // z.B. smtp.gmail.com, smtp.ionos.de
define('NOTIFY_SMTP_PORT', 587); // 587 (TLS), 465 (SSL), 25 (unsicher)
define('NOTIFY_SMTP_SECURITY', 'tls'); // 'tls', 'ssl' oder '' (keine)
define('NOTIFY_SMTP_AUTH', true); // true wenn Authentifizierung erforderlich
define('NOTIFY_SMTP_USERNAME', 'your-email@example.com');
define('NOTIFY_SMTP_PASSWORD', 'your-password');

// E-Mail Absender/Empfänger
define('NOTIFY_EMAIL_FROM', 'nibe@example.com');
define('NOTIFY_EMAIL_FROM_NAME', 'Nibe Notification Monitor');
define('NOTIFY_EMAIL_TO', 'admin@example.com'); // Mehrere: 'mail1@ex.com,mail2@ex.com'
define('NOTIFY_EMAIL_SUBJECT', '[Nibe] Neue Notification');

// Telegram Benachrichtigungen
define('NOTIFY_TELEGRAM_ENABLED', false);
define('NOTIFY_TELEGRAM_BOT_TOKEN', 'YOUR_BOT_TOKEN'); // Von @BotFather
define('NOTIFY_TELEGRAM_CHAT_ID', 'YOUR_CHAT_ID'); // Deine Chat-ID

// Monitor Einstellungen
define('NOTIFY_MIN_SEVERITY', 1); // 0=Info, 1=Warnung, 2=Alarm, 3=Kritisch
define('NOTIFY_COOLDOWN_MINUTES', 5); // Gleiche Notification nicht öfter als alle X Minuten

define('NOTIFICATIONS_CHECK_BY', 'CRON'); // 'CRON' oder 'WEB'

// ============================================================================
// STEUERUNG (steuerung.php / control-cron.php)
// ============================================================================

// Steuerung aktivieren/deaktivieren (false = der Cronjob sendet nichts mehr)
define('CONTROL_ENABLED', false);

// Wenn die Steuerung einen Wert gesendet hat, der Wert aber nicht übernommen wurde
// (oder die Anlage ihn sofort zurücksetzt), wird derselbe Wert frühestens nach
// X Minuten erneut gesendet. 0 = immer sofort erneut versuchen.
define('CONTROL_RESEND_MINUTES', 10);

// Protokoll der Steuerung (nibe_regel_log) nach X Tagen löschen. 0 = nie löschen.
define('CONTROL_LOG_RETENTION_DAYS', 90);

// ============================================================================
// AUTHENTIFIZIERUNG
// ============================================================================

// Anmeldung an der NibeAPI-Weboberfläche (optional)
// Mit Datenbank wird das auf der Seite Einstellungen gepflegt. Ohne Datenbank hier eintragen.
// Notfall bei vergessenem Passwort: define('LOGIN_ENABLED', false); in der config.php
define('LOGIN_ENABLED', false);
define('LOGIN_USERNAME', '');
define('LOGIN_PASSWORD', ''); // Klartext oder Hash aus: php -r "echo password_hash('geheim', PASSWORD_DEFAULT);"
define('LOGIN_SESSION_DAYS', 30);

// API Authentifizierung - Bearer Token (falls benötigt)
define('API_KEY', '');

// API Authentifizierung - Basic Auth (falls benötigt)
define('API_USERNAME', 'username');
define('API_PASSWORD', 'password');

// ============================================================================
// FILTER & AUSSCHLÜSSE
// ============================================================================

// Alle VALUE Werte die hier stehen werden in der Ausgabe ausgeblendet
// Grund: z.B. Sensoren die nicht aktiv sind mit Min/Max-Werten wie -3.276,8°C
define('HIDE_VALUES', [
    '-3.276',
    '-320000',
]);

// Datenpunkte bei automatischem Refresh von Datenbank-Log ausschließen
// Grund: WP ändert diese Datenpunkte ständig
define('NO_DB_UPDATE_APIID', [
    781,  // Gradminuten
    1704, // Begrenzung GM
    // Weitere API IDs hier hinzufügen...
]);

// ============================================================================
// DATENBANK KONFIGURATION
// ============================================================================

// Datenbank aktivieren/deaktivieren
define('USE_DB', true); // true = Datenbank nutzen, false = deaktiviert

// Art der Datenbank:
//   'mysql'   MariaDB / MySQL, Zugangsdaten unten eintragen
//   'sqlite'  eine einzelne Datei, kein Datenbank-Server nötig, die Zugangsdaten unten sind dann egal
// (später jederzeit auf der Seite Datensicherung per Klick wechselbar)
define('DB_TYPE', 'mysql');

// Verzeichnis für die SQLite-Datei und die Datensicherungen. Ohne Angabe wird nibeapi/data/ benutzt.
// Am sichersten ist ein Ordner außerhalb des Web-Verzeichnisses, in den der Webserver schreiben darf.
// define('NIBE_DATA_DIR', '/var/lib/nibeapi');

// Datenbank Zugangsdaten (nur für MariaDB / MySQL)
define('DB_HOST', 'localhost');
define('DB_NAME', 'nibeapi');
define('DB_USER', 'root');
define('DB_PASSWORD', '');
define('DB_CHARSET', 'utf8mb4');

// Maximal angezeigte History Datensätze pro Datenpunkt
define('API_MAX_HISTORY', 5); // Zeigt 5 Einträge

// ============================================================================
// UPDATE INTERVALL KONFIGURATION
// ============================================================================

// Standard Update-Intervall in Millisekunden (wird beim Start verwendet)
define('API_UPDATE_INTERVAL', 10000); // 10 Sekunden Default

// Verfügbare Update-Intervalle für das Dropdown-Menü
// Format: [Wert in Millisekunden => Anzeigetext]
define('API_UPDATE_INTERVALS', [
    5000  => '5 Sekunden',
    10000 => '10 Sekunden',
    15000 => '15 Sekunden',
    30000 => '30 Sekunden',
    60000 => '60 Sekunden'
]);

// ============================================================================
// INFLUXDB KONFIGURATION
// ============================================================================

// InfluxDB aktivieren/deaktivieren
define('INFLUX_ENABLED', false); // true = aktiviert, false = deaktiviert

// InfluxDB Version und Verbindungsdaten
define('INFLUX_VERSION', 1); // 1 = InfluxDB 1.x, 2 = InfluxDB 2.x

define('INFLUX_URL', 'http://192.168.1.100:8086'); // InfluxDB URL

// === InfluxDB 2.x Konfiguration ===
define('INFLUX_TOKEN', 'your-influxdb-token'); // API Token
define('INFLUX_ORG', 'your-organization'); // Organisation

define('INFLUX_BUCKET', 'nibe'); // Bucket Name (v2.x) / Database Name (v1.x)

// === InfluxDB 1.x Konfiguration (nur wenn INFLUX_VERSION = 1) ===
define('INFLUX_USERNAME', ''); // Username (leer lassen wenn keine Auth)
define('INFLUX_PASSWORD', ''); // Password (leer lassen wenn keine Auth)
// Hinweis: Bei v1.x wird INFLUX_BUCKET als Database-Name verwendet

// InfluxDB Datenpunkt-Filter
// Welche Datenpunkte sollen in InfluxDB geschrieben werden?

// HOLDING REGISTER (beschreibbare Werte)
// Optionen:
// - 'all' = Alle Holding Register
// - [123, 456, 789] = Nur diese Modbus IDs
// - ['100-200', 300, '400-500'] = Bereiche und einzelne IDs gemischt
define('INFLUX_HOLDING', 'all'); 

// INPUT REGISTER (nur lesbare Werte)
// Optionen wie oben
define('INFLUX_INPUT', 'all');

// Beispiele:
// define('INFLUX_HOLDING', [47011, 47012, 47013]); // Nur diese IDs
// define('INFLUX_INPUT', ['100-200', '300-400']); // Bereiche
// define('INFLUX_HOLDING', ['100-200', 250, 300, '400-500']); // Gemischt

// InfluxDB Werte-Filter (Value-basiert)
// Datenpunkte mit diesen Werten werden NICHT in InfluxDB geschrieben
// Beispiel: Sensoren die nicht aktiv sind zeigen oft ungültige Werte wie -3276.8
define('INFLUX_HIDE_VALUES', [
    '-3.276',
    '-320000'
]);
// Hinweis: Es wird der BERECHNETE Wert geprüft (nach Divisor), nicht der Raw-Value


// InfluxDB Optionen
define('INFLUX_BATCH_SIZE', 100); // Wie viele Datenpunkte gleichzeitig senden
define('INFLUX_TIMEOUT', 10); // Timeout für InfluxDB Requests in Sekunden

// ============================================================================
// API EINSTELLUNGEN
// ============================================================================

// Timeout für API-Anfragen in Sekunden
define('API_TIMEOUT', 30);

// SSL-Zertifikat-Überprüfung (false für selbstsignierte Zertifikate)
define('API_SSL_VERIFY', false);

// ============================================================================
// DEBUG & LOGGING
// ============================================================================

// Debug-Modus (true = Fehlermeldungen anzeigen, false = produktiv)
define('DEBUG_MODE', false);

// Debug-Logging aktivieren (true = aktiviert, false = deaktiviert)
define('DEBUG_LOGGING', false);

// Debug-Log Datei Pfad und Name
define('DEBUG_LOG_PATH', '/var/www/html/test/nibeapi2/logs/'); // Pfad mit abschließendem /
define('DEBUG_LOG_FILE', 'nibe.log'); // Dateiname
define('DEBUG_LOG_FULLPATH', DEBUG_LOG_PATH . DEBUG_LOG_FILE); // Vollständiger Pfad

// Maximale Debug-Log Dateigröße in Bytes (10 MB)
define('DEBUG_LOG_MAX_SIZE', 10 * 1024 * 1024);

// InfluxDB Debug - Schreibt alle Line Protocol Daten in Textdatei
define('INFLUX_DEBUG_FILE', true); // true = aktiviert, false = deaktiviert
define('INFLUX_DEBUG_PATH', DEBUG_LOG_PATH . 'influx_debug.txt');
define('INFLUX_DEBUG_MAX_SIZE', 10 * 1024 * 1024); // Max. 10 MB


// ============================================================================
// CACHE EINSTELLUNGEN
// ============================================================================

// Cache-Einstellungen (optional für zukünftige Erweiterungen)
define('CACHE_ENABLED', false);
define('CACHE_DURATION', 300); // in Sekunden (5 Minuten)

// ============================================================================
// SPRACHEINSTELLUNGEN
// ============================================================================

define('LANGUAGE', 'de'); // Sprache der Antworten der Wärmepumpe: de, en, sv, nb, da, fi, nl, fr, it, es, pl, cs, ...
define('TIMEZONE', 'Europe/Berlin');

// ============================================================================
// SYSTEM KONFIGURATION
// ============================================================================

// Fehlerbehandlung
if (DEBUG_MODE) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

// Zeitzone setzen
date_default_timezone_set(TIMEZONE);

// Log-Verzeichnis erstellen, falls nicht vorhanden
if (DEBUG_LOGGING && !file_exists(DEBUG_LOG_PATH)) {
    @mkdir(DEBUG_LOG_PATH, 0755, true);
}
?>
