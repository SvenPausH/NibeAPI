<?php
/**
 * Startdatei – wird von allen Seiten und Cronjobs als erstes geladen
 * bootstrap.php
 *
 * 1. config.php       Datenbank-Zugang (ohne Datenbank: alle Einstellungen wie bisher)
 *    db.php           Verbindung zu MariaDB/MySQL oder SQLite
 * 2. settings.php     lädt alle übrigen Einstellungen aus der Datenbank bzw. übernimmt
 *                     beim ersten Start die Werte aus der bisherigen config.php
 * 3. auth.php         prüft die Anmeldung, falls sie eingeschaltet ist
 */

if (!is_file(__DIR__ . '/config.php')) {
    $msg = 'Die Datei config.php fehlt. Bitte _config.php nach config.php kopieren und den '
         . 'Datenbank-Zugang (bzw. ohne Datenbank alle Einstellungen) eintragen.';
    if (PHP_SAPI === 'cli') {
        fwrite(STDERR, $msg . "\n");
        exit(1);
    }
    http_response_code(500);
    header('Content-Type: text/plain; charset=utf-8');
    exit($msg);
}

require_once __DIR__ . '/version.php';
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/db.php';
require_once __DIR__ . '/settings.php';
nibeSettingsInit();

require_once __DIR__ . '/auth.php';
if (!defined('NIBE_NO_AUTH')) {
    nibeAuthRequire();
}

// Datenverzeichnis für Sicherungen anlegen. Klappt das nicht, erklärt es die Seite Datensicherung.
if (USE_DB && PHP_SAPI !== 'cli') {
    try {
        nibeDataDir();
    } catch (Throwable $e) {
    }
}
