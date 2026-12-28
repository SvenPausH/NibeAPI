<?php
/**
 * Datensicherung auf der Kommandozeile
 * backup-cli.php
 *
 *   php backup-cli.php --list                      Sicherungen anzeigen
 *   php backup-cli.php --create                    jetzt sichern
 *   php backup-cli.php --restore=DATEI             Sicherung einspielen (Name aus --list oder Pfad zu einer Datei)
 *       --passphrase-file=DATEI                    Passphrase, falls sie nicht unter Datensicherung gespeichert ist
 *       --control-off                              Steuerung danach ausschalten (z. B. auf einem Testserver)
 *
 * Als Benutzer des Webservers ausführen, z. B.  sudo -u www-data php backup-cli.php --list
 * Docker:  docker exec -u www-data nibeapi php backup-cli.php --list
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("Dieses Skript darf nur per Kommandozeile ausgeführt werden.\n");
}

require_once __DIR__ . '/bootstrap.php';
require_once __DIR__ . '/functions.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/selections.php';
require_once __DIR__ . '/backup-lib.php';

$o = getopt('', ['list', 'create', 'restore:', 'passphrase-file:', 'control-off']);

try {
    if (!USE_DB) {
        throw new Exception('Die Datensicherung benötigt die Datenbank (USE_DB = true).');
    }
    if (isset($o['create'])) {
        $f = nibeBackupRun('manual');
        echo 'Gesichert: ' . nibeBackupDir() . '/' . $f['name'] . "\n";
        $err = nibeBackupConfig()['state']['upload_error'];
        if ($err !== '') {
            throw new Exception('Nicht auf den Sicherungsserver kopiert: ' . $err);
        }
    } elseif (isset($o['restore'])) {
        $pass = nibeBackupConfig()['passphrase'];
        if (isset($o['passphrase-file'])) {
            $pass = rtrim((string)file_get_contents($o['passphrase-file']), "\r\n");
        }
        $src = nibeBackupParseName($o['restore']) ? nibeBackupDir() . '/' . $o['restore'] : $o['restore'];
        if (!is_file($src)) {
            throw new Exception('Die Datei gibt es nicht: ' . $src);
        }
        $r = nibeBackupExclusive(function () use ($src, $pass, $o) {
            [$id, $info] = nibeBackupOpen($src, $pass);
            try {
                return nibeBackupRestore(nibeBackupTemp($id), isset($o['control-off'])) + $info;
            } finally {
                @unlink(nibeBackupTemp($id));
            }
        });
        echo 'Stand vom ' . date('d.m.Y H:i', $r['created']) . ' wiederhergestellt (' . $r['rows'] . " Datensätze).\n"
            . ($r['skipped'] ? $r['skipped'] . " doppelte Datensätze übersprungen.\n" : '')
            . 'Der vorherige Stand liegt in ' . $r['safety'] . "\n";
    } elseif (isset($o['list'])) {
        $files = nibeBackupList();
        foreach ($files as $f) {
            printf("%s  %8d KB  %s\n", date('Y-m-d H:i', $f['created']), (int)ceil($f['size'] / 1024), $f['name']);
        }
        echo $files ? '' : 'Noch keine Sicherungen in ' . nibeBackupDir() . "\n";
    } else {
        echo "Aufruf: php backup-cli.php --list | --create | --restore=DATEI [--passphrase-file=DATEI] [--control-off]\n";
        exit(2);
    }
} catch (Throwable $e) {
    fwrite(STDERR, 'FEHLER: ' . $e->getMessage() . "\n");
    exit(1);
}
