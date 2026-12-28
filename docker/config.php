<?php
/**
 * config.php – Docker-Variante (v3.6.0)
 *
 * Liest nur den Datenbank-Zugang aus Umgebungsvariablen (.env).
 *
 * MIT DATENBANK (USE_DB=true): Alle übrigen Einstellungen stehen in der Datenbank und
 *   werden auf der Seite "Einstellungen" gepflegt. Beim allerersten Start werden vorhandene
 *   Werte aus der .env (z. B. API_BASE_URL, API_USERNAME, API_PASSWORD) einmalig übernommen,
 *   danach werden sie in der .env nicht mehr gelesen.
 *
 * OHNE DATENBANK (USE_DB=false): Alle Einstellungen werden aus Umgebungsvariablen mit
 *   gleichem Namen gelesen (siehe _config.php bzw. DOCKER.md). Listen durch Komma trennen,
 *   true/false als true/false.
 *
 * Eigene config.php statt Umgebungsvariablen:  volumes: - ./config.php:/var/www/html/config.php:ro
 */

define('NIBE_CONFIG_FROM_ENV', true);

$__env = function (string $key, $default) {
    $v = getenv($key);
    if ($v === false || trim($v) === '') {
        return $default;
    }
    $v = trim($v);
    return is_bool($default) ? in_array(strtolower($v), ['1', 'true', 'yes', 'on', 'ja'], true) : $v;
};

define('USE_DB', $__env('USE_DB', true));

// DB_TYPE=sqlite: Datenbank als Datei in /data, es wird kein Datenbank-Container benötigt
define('DB_TYPE', strtolower($__env('DB_TYPE', 'mysql')));
define('NIBE_DATA_DIR', '/data');

$__host = $__env('DB_HOST', 'db');
$__port = $__env('DB_PORT', '');
define('DB_HOST', $__port !== '' ? $__host . ';port=' . $__port : $__host);
define('DB_NAME', $__env('DB_NAME', 'nibeapi'));
define('DB_USER', $__env('DB_USER', 'nibeapi'));
define('DB_PASSWORD', (string)getenv('DB_PASSWORD'));
define('DB_CHARSET', $__env('DB_CHARSET', 'utf8mb4'));

// Notfall-Schalter für die Anmeldung: LOGIN_ENABLED=false in der .env schaltet sie ab
// (z. B. bei vergessenem Passwort). Ist die Variable gesetzt, hat sie Vorrang vor der Einstellungsseite.
if (($__login = getenv('LOGIN_ENABLED')) !== false && trim($__login) !== '') {
    define('LOGIN_ENABLED', $__env('LOGIN_ENABLED', false));
}

unset($__env, $__host, $__port, $__login);
