<?php
/**
 * API Konfigurationsdatei – Docker-Variante
 * Dateiname: config.php (wird im Docker-Image anstelle von _config.php verwendet)
 *
 * Jede Einstellung kann über eine Umgebungsvariable mit GLEICHEM NAMEN gesetzt werden,
 * z.B. in der Datei .env neben der compose.yaml:
 *
 *   API_BASE_URL=https://192.168.1.44:8443
 *   API_USERNAME=meinuser
 *   NO_DB_UPDATE_APIID=781,1704
 *
 * true/false: true, 1, yes, on  |  Listen: durch Komma getrennt
 * Ist eine Variable nicht gesetzt, gilt der Standardwert aus dieser Datei.
 *
 * Wer lieber eine eigene config.php nutzt, kann sie in den Container einbinden:
 *   volumes: - ./config.php:/var/www/html/config.php:ro
 */

if (!function_exists('nibe_env')) {
    function nibe_env(string $key, $default) {
        $v = getenv($key);
        if ($v === false) {
            return $default;
        }
        $v = trim($v);
        if (is_bool($default)) {
            return $v === '' ? $default : in_array(strtolower($v), ['1', 'true', 'yes', 'on', 'ja'], true);
        }
        if (is_int($default)) {
            return $v === '' ? $default : (int)$v;
        }
        if (is_array($default)) {
            if ($v === '') {
                return [];
            }
            $items = array_values(array_filter(array_map('trim', explode(',', $v)), 'strlen'));
            // reine Zahlen als int, Bereiche wie "100-200" und Texte bleiben Strings
            return array_map(fn($i) => preg_match('/^\d+$/', $i) ? (int)$i : $i, $items);
        }
        return $v; // String (darf auch bewusst leer sein)
    }
}

// ============================================================================
// API KONFIGURATION
// ============================================================================

define('API_BASE_URL', rtrim(nibe_env('API_BASE_URL', 'https://192.168.1.44:8443'), '/'));
define('API_VERSION', nibe_env('API_VERSION', 'v1'));
define('API_DEVICES_ENDPOINT', API_BASE_URL . '/api/' . API_VERSION . '/devices');
if (!defined('API_URL')) {
    define('API_URL', API_DEVICES_ENDPOINT . '/0/points');
}

// ============================================================================
// NOTIFICATIONS / NOTIFICATION MONITOR
// ============================================================================

define('NOTIFICATIONS_CHECK_INTERVAL', nibe_env('NOTIFICATIONS_CHECK_INTERVAL', 300));
// Im Container laufen die Hintergrund-Aufgaben automatisch -> Standard 'CRON'
define('NOTIFICATIONS_CHECK_BY', nibe_env('NOTIFICATIONS_CHECK_BY', 'CRON'));

define('NOTIFY_EMAIL_ENABLED', nibe_env('NOTIFY_EMAIL_ENABLED', false));
define('NOTIFY_EMAIL_METHOD', nibe_env('NOTIFY_EMAIL_METHOD', 'smtp')); // im Container immer 'smtp' nutzen

define('NOTIFY_SMTP_HOST', nibe_env('NOTIFY_SMTP_HOST', 'smtp.example.com'));
define('NOTIFY_SMTP_PORT', nibe_env('NOTIFY_SMTP_PORT', 587));
define('NOTIFY_SMTP_SECURITY', nibe_env('NOTIFY_SMTP_SECURITY', 'tls'));
define('NOTIFY_SMTP_AUTH', nibe_env('NOTIFY_SMTP_AUTH', true));
define('NOTIFY_SMTP_USERNAME', nibe_env('NOTIFY_SMTP_USERNAME', ''));
define('NOTIFY_SMTP_PASSWORD', nibe_env('NOTIFY_SMTP_PASSWORD', ''));

define('NOTIFY_EMAIL_FROM', nibe_env('NOTIFY_EMAIL_FROM', 'nibe@example.com'));
define('NOTIFY_EMAIL_FROM_NAME', nibe_env('NOTIFY_EMAIL_FROM_NAME', 'Nibe Notification Monitor'));
define('NOTIFY_EMAIL_TO', nibe_env('NOTIFY_EMAIL_TO', 'admin@example.com'));
define('NOTIFY_EMAIL_SUBJECT', nibe_env('NOTIFY_EMAIL_SUBJECT', '[Nibe] Neue Notification'));

define('NOTIFY_TELEGRAM_ENABLED', nibe_env('NOTIFY_TELEGRAM_ENABLED', false));
define('NOTIFY_TELEGRAM_BOT_TOKEN', nibe_env('NOTIFY_TELEGRAM_BOT_TOKEN', ''));
define('NOTIFY_TELEGRAM_CHAT_ID', nibe_env('NOTIFY_TELEGRAM_CHAT_ID', ''));

define('NOTIFY_MIN_SEVERITY', nibe_env('NOTIFY_MIN_SEVERITY', 1));
define('NOTIFY_COOLDOWN_MINUTES', nibe_env('NOTIFY_COOLDOWN_MINUTES', 5));

// ============================================================================
// STEUERUNG
// ============================================================================

define('CONTROL_ENABLED', nibe_env('CONTROL_ENABLED', true));
define('CONTROL_RESEND_MINUTES', nibe_env('CONTROL_RESEND_MINUTES', 10));
define('CONTROL_LOG_RETENTION_DAYS', nibe_env('CONTROL_LOG_RETENTION_DAYS', 90));

// ============================================================================
// AUTHENTIFIZIERUNG
// ============================================================================

define('API_KEY', nibe_env('API_KEY', ''));
define('API_USERNAME', nibe_env('API_USERNAME', 'username'));
define('API_PASSWORD', nibe_env('API_PASSWORD', 'password'));

// ============================================================================
// FILTER & AUSSCHLÜSSE
// ============================================================================

define('HIDE_VALUES', array_map('strval', nibe_env('HIDE_VALUES', ['-3.276', '-320000'])));
define('NO_DB_UPDATE_APIID', nibe_env('NO_DB_UPDATE_APIID', [781, 1704]));

// ============================================================================
// DATENBANK
// ============================================================================

define('USE_DB', nibe_env('USE_DB', true));
$__dbHost = nibe_env('DB_HOST', 'db');
$__dbPort = nibe_env('DB_PORT', '');
define('DB_HOST', $__dbPort !== '' ? $__dbHost . ';port=' . $__dbPort : $__dbHost);
unset($__dbHost, $__dbPort);
define('DB_NAME', nibe_env('DB_NAME', 'nibeapi'));
define('DB_USER', nibe_env('DB_USER', 'nibeapi'));
define('DB_PASSWORD', nibe_env('DB_PASSWORD', ''));
define('DB_CHARSET', nibe_env('DB_CHARSET', 'utf8mb4'));

define('API_MAX_HISTORY', nibe_env('API_MAX_HISTORY', 5));

// ============================================================================
// UPDATE INTERVALL
// ============================================================================

define('API_UPDATE_INTERVAL', nibe_env('API_UPDATE_INTERVAL', 10000));
define('API_UPDATE_INTERVALS', [
    5000  => '5 Sekunden',
    10000 => '10 Sekunden',
    15000 => '15 Sekunden',
    30000 => '30 Sekunden',
    60000 => '60 Sekunden'
]);

// ============================================================================
// INFLUXDB
// ============================================================================

define('INFLUX_ENABLED', nibe_env('INFLUX_ENABLED', false));
define('INFLUX_VERSION', nibe_env('INFLUX_VERSION', 1));
define('INFLUX_URL', nibe_env('INFLUX_URL', 'http://192.168.1.100:8086'));
define('INFLUX_TOKEN', nibe_env('INFLUX_TOKEN', ''));
define('INFLUX_ORG', nibe_env('INFLUX_ORG', ''));
define('INFLUX_BUCKET', nibe_env('INFLUX_BUCKET', 'nibe'));
define('INFLUX_USERNAME', nibe_env('INFLUX_USERNAME', ''));
define('INFLUX_PASSWORD', nibe_env('INFLUX_PASSWORD', ''));

// 'all' oder Liste wie 47011,47012,100-200
$__h = nibe_env('INFLUX_HOLDING', 'all');
define('INFLUX_HOLDING', strtolower($__h) === 'all' ? 'all' : nibe_env('INFLUX_HOLDING', []));
$__i = nibe_env('INFLUX_INPUT', 'all');
define('INFLUX_INPUT', strtolower($__i) === 'all' ? 'all' : nibe_env('INFLUX_INPUT', []));
unset($__h, $__i);

define('INFLUX_HIDE_VALUES', array_map('strval', nibe_env('INFLUX_HIDE_VALUES', ['-3.276', '-320000'])));
define('INFLUX_BATCH_SIZE', nibe_env('INFLUX_BATCH_SIZE', 100));
define('INFLUX_TIMEOUT', nibe_env('INFLUX_TIMEOUT', 10));

// ============================================================================
// API EINSTELLUNGEN
// ============================================================================

define('API_TIMEOUT', nibe_env('API_TIMEOUT', 30));
define('API_SSL_VERIFY', nibe_env('API_SSL_VERIFY', false));

// ============================================================================
// DEBUG & LOGGING
// ============================================================================

define('DEBUG_MODE', nibe_env('DEBUG_MODE', false));
define('DEBUG_LOGGING', nibe_env('DEBUG_LOGGING', false));
define('DEBUG_LOG_PATH', rtrim(nibe_env('DEBUG_LOG_PATH', '/var/log/nibeapi'), '/') . '/');
define('DEBUG_LOG_FILE', nibe_env('DEBUG_LOG_FILE', 'nibe.log'));
define('DEBUG_LOG_FULLPATH', DEBUG_LOG_PATH . DEBUG_LOG_FILE);
define('DEBUG_LOG_MAX_SIZE', nibe_env('DEBUG_LOG_MAX_SIZE', 10 * 1024 * 1024));

define('INFLUX_DEBUG_FILE', nibe_env('INFLUX_DEBUG_FILE', false));
define('INFLUX_DEBUG_PATH', DEBUG_LOG_PATH . 'influx_debug.txt');
define('INFLUX_DEBUG_MAX_SIZE', nibe_env('INFLUX_DEBUG_MAX_SIZE', 10 * 1024 * 1024));

// ============================================================================
// CACHE
// ============================================================================

define('CACHE_ENABLED', nibe_env('CACHE_ENABLED', false));
define('CACHE_DURATION', nibe_env('CACHE_DURATION', 300));

// ============================================================================
// SPRACHE / ZEITZONE
// ============================================================================

define('LANGUAGE', nibe_env('LANGUAGE', 'de'));
define('TIMEZONE', nibe_env('TIMEZONE', nibe_env('TZ', 'Europe/Berlin')));

// ============================================================================
// SYSTEM
// ============================================================================

if (DEBUG_MODE) {
    error_reporting(E_ALL);
    ini_set('display_errors', 1);
} else {
    error_reporting(0);
    ini_set('display_errors', 0);
}

date_default_timezone_set(TIMEZONE);

if (DEBUG_LOGGING && !file_exists(DEBUG_LOG_PATH)) {
    @mkdir(DEBUG_LOG_PATH, 0755, true);
}
