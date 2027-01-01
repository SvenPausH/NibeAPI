<?php
/**
 * Datenbank-Verbindung für MariaDB/MySQL und SQLite
 * db.php
 *
 * DB_TYPE in der config.php (Docker: .env) legt die Datenbank fest:
 *   'mysql'   MariaDB / MySQL (Standard, wie bisher)
 *   'sqlite'  eine einzelne Datei, es wird kein Datenbank-Server benötigt
 *
 * Auf der Seite Datensicherung lässt sich die Datenbank per Klick wechseln. Diese Auswahl steht in der
 * Datei database.json im Datenordner und gilt, bis jemand DB_TYPE in der config.php bzw. .env ändert.
 *
 * Die Abfragen im übrigen Code laufen mit beiden Datenbanken. Wo sich die SQL-Sprache
 * unterscheidet, gibt es hier kleine Hilfsfunktionen.
 */

function nibeDbIsSqlite(): bool {
    return nibeDbType() === 'sqlite';
}

/** In config.php bzw. .env eingetragene Datenbank */
function nibeDbConfiguredType(): string {
    return defined('DB_TYPE') && strtolower(trim((string)DB_TYPE)) === 'sqlite' ? 'sqlite' : 'mysql';
}

/** Benutzte Datenbank: 'mysql' oder 'sqlite'. $use schaltet für diesen Aufruf um (beim Wechseln der Datenbank). */
function nibeDbType(?string $use = null): string {
    static $type = null;
    if ($use !== null) {
        $type = $use;
    }
    if ($type === null) {
        $type = nibeDbConfiguredType();
        $choice = json_decode((string)@file_get_contents(nibeDbChoiceFile()), true);
        if (is_array($choice) && ($choice['config'] ?? '') === $type && in_array($choice['type'] ?? '', ['mysql', 'sqlite'], true)) {
            $type = $choice['type'];
        }
    }
    return $type;
}

/** Liegt direkt in data/ und nicht im geschützten Unterordner, damit auch Cronjobs anderer Benutzer sie lesen können */
function nibeDbChoiceFile(): string {
    $fixed = nibeDataDirFixed();
    return ($fixed !== '' ? $fixed : __DIR__ . '/data') . '/database.json';
}

/** Merkt sich die per Klick gewählte Datenbank */
function nibeDbSaveChoice(string $type): void {
    $file = nibeDbChoiceFile();
    $json = json_encode(['type' => $type, 'config' => nibeDbConfiguredType()]);
    $tmp = $file . '.tmp';
    if (@file_put_contents($tmp, $json) !== strlen($json) || !@chmod($tmp, 0644) || !@rename($tmp, $file)) {
        @unlink($tmp);
        throw new Exception('Der Webserver darf nicht in den Ordner ' . dirname($file) . ' schreiben.');
    }
    nibeFixOwner($file);
}

/** Sind in der config.php bzw. .env Zugangsdaten für MariaDB/MySQL eingetragen? */
function nibeDbHasMysqlConfig(): bool {
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER', 'DB_PASSWORD'] as $k) {
        if (!defined($k) || (string)constant($k) === '') {
            return false;
        }
    }
    return true;
}

/** Name für die Anzeige */
function nibeDbLabel(): string {
    return nibeDbIsSqlite() ? 'SQLite' : 'MariaDB/MySQL';
}

// ============================================================================
// Datenverzeichnis (SQLite-Datei, Sicherungen)
// ============================================================================

/**
 * Verzeichnis für Daten, die nie über den Webserver abrufbar sein dürfen.
 *
 * NIBE_DATA_DIR in der config.php legt es fest (am besten außerhalb des Web-Verzeichnisses).
 * Ohne Angabe wird data/<zufälliger Name>/ neben dieser Datei benutzt. Die .htaccess sperrt es
 * bei Apache. Der zufällige Name schützt auch dort, wo .htaccess nicht gilt (z. B. nginx).
 *
 * @throws Exception wenn es das Verzeichnis nicht gibt und es nicht angelegt werden kann
 */
function nibeDataDirFixed(): string {
    return rtrim(defined('NIBE_DATA_DIR') ? (string)NIBE_DATA_DIR : (getenv('NIBEAPI_DOCKER') === '1' ? '/data' : ''), '/');
}

function nibeDataDir(): string {
    static $dir = null;
    if ($dir !== null) {
        return $dir;
    }
    $d = nibeDataDirFixed();
    if ($d !== '') {
        if (!is_dir($d) && !@mkdir($d, 0700, true) && !is_dir($d)) {
            throw new Exception('Das Datenverzeichnis ' . $d . ' fehlt und kann nicht angelegt werden.');
        }
        return $dir = $d;
    }

    $base = __DIR__ . '/data';
    $find = function () use ($base) {
        $found = glob($base . '/nibe-*', GLOB_ONLYDIR) ?: [];
        sort($found);
        return $found[0] ?? null;
    };
    if ($d = $find()) {
        return $dir = $d;
    }
    // Ein Cronjob legt nichts an: Er läuft oft als anderer Benutzer, danach käme der Webserver nicht heran.
    if (PHP_SAPI === 'cli') {
        throw new Exception('Das Datenverzeichnis fehlt noch. Es wird beim ersten Öffnen der Weboberfläche angelegt.');
    }
    if (!is_dir($base) && !@mkdir($base, 0755) && !is_dir($base)) {
        throw new Exception('Der Webserver darf den Ordner ' . $base . ' nicht anlegen.');
    }
    $lock = @fopen($base . '/.lock', 'c');
    if (!$lock) {
        throw new Exception('Der Webserver darf nicht in den Ordner ' . $base . ' schreiben.');
    }
    flock($lock, LOCK_EX);
    clearstatcache();
    try {
        if (!($d = $find())) {
            @file_put_contents($base . '/.htaccess', "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n  Deny from all\n</IfModule>\n");
            @file_put_contents($base . '/index.html', '');
            $d = $base . '/nibe-' . bin2hex(random_bytes(16));
            if (!@mkdir($d, 0700)) {
                throw new Exception('Der Webserver darf nicht in den Ordner ' . $base . ' schreiben.');
            }
        }
    } finally {
        fclose($lock);
    }
    return $dir = $d;
}

/** Läuft das Skript als root (Cronjob), gehören neue Dateien trotzdem dem Besitzer des Verzeichnisses */
function nibeFixOwner(string $path): void {
    if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
        $owner = @fileowner(dirname($path));
        $group = @filegroup(dirname($path));
        if ($owner !== false && $group !== false) {
            @chown($path, $owner);
            @chgrp($path, $group);
        }
    }
}

/** Benutzer, unter dem PHP gerade läuft (für Hinweise zu Dateirechten) */
function nibeProcessUser(): string {
    if (function_exists('posix_geteuid')) {
        $u = posix_getpwuid(posix_geteuid());
        return $u['name'] ?? (string)posix_geteuid();
    }
    return get_current_user();
}

// ============================================================================
// Verbindung
// ============================================================================

/**
 * Neue Datenbank-Verbindung.
 * $raw = true: einfache Verbindung ohne Zwischenspeichern der Ergebnisse, nur für die Datensicherung
 */
function nibeDbConnect(bool $raw = false, array $options = []): PDO {
    $options += [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ];
    if (nibeDbIsSqlite()) {
        return nibeSqliteConnect($raw, $options);
    }
    $options += [PDO::ATTR_EMULATE_PREPARES => false];
    $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=' . (defined('DB_CHARSET') ? DB_CHARSET : 'utf8mb4');
    $pdo = new PDO($dsn, DB_USER, DB_PASSWORD, $options);
    // Darf dieser Benutzer (Cronjob) die Auswahl im Datenordner nicht lesen, steht der Wechsel auch in der alten
    // Datenbank. Sonst würde die Steuerung mit den veralteten Regeln weiterlaufen.
    $dir = dirname(nibeDbChoiceFile());
    if (is_dir($dir) && !is_executable($dir) && nibeDbMovedTo($pdo) === 'sqlite') {
        throw new Exception('NibeAPI benutzt jetzt SQLite, aber der Benutzer „' . nibeProcessUser() . '“ darf den Ordner '
            . $dir . ' nicht lesen. Der Cronjob muss als derselbe Benutzer laufen wie der Webserver.');
    }
    return $pdo;
}

/** Vermerk in der MariaDB/MySQL-Datenbank, dass zu einer anderen Datenbank gewechselt wurde */
function nibeDbMovedTo(PDO $pdo, ?string $set = null): string {
    try {
        if ($set !== null) {
            $pdo->prepare("DELETE FROM nibe_system_config WHERE config_key = 'db_moved_to'")->execute();
            if ($set !== '') {
                $pdo->prepare("INSERT INTO nibe_system_config (config_key, value) VALUES ('db_moved_to', ?)")->execute([$set]);
            }
            return $set;
        }
        $rows = $pdo->query("SELECT value FROM nibe_system_config WHERE config_key = 'db_moved_to'")->fetchAll(PDO::FETCH_COLUMN);
        return (string)($rows[0] ?? '');
    } catch (PDOException $e) {
        return '';
    }
}

function nibeSqliteFile(): string {
    if (defined('DB_SQLITE_FILE') && (string)DB_SQLITE_FILE !== '') {
        return (string)DB_SQLITE_FILE;
    }
    return nibeDataDir() . '/nibeapi.sqlite';
}

function nibeSqliteConnect(bool $raw, array $options): PDO {
    if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
        throw new Exception('Für SQLite fehlt die PHP-Erweiterung pdo_sqlite (Debian/Ubuntu: apt install php-sqlite3).');
    }
    // SQLite braucht Schreibrechte für die Datei UND den Ordner (Zusatzdateien -wal und -shm)
    $file = nibeSqliteFile();
    $dir = dirname($file);
    $new = !is_file($file);
    if (!is_dir($dir) || !is_writable($dir) || (!$new && !is_writable($file))) {
        throw new Exception('Der Benutzer „' . nibeProcessUser() . '“ darf nicht in die SQLite-Datenbank ' . $file
            . ' schreiben. Webserver und Cronjobs müssen als derselbe Benutzer laufen (meist www-data).');
    }

    $options[PDO::ATTR_TIMEOUT] = 15; // Sekunden warten, falls gerade ein anderer Prozess schreibt
    $pdo = $raw ? new PDO('sqlite:' . $file, null, null, $options)
                : new NibeSqlitePdo('sqlite:' . $file, null, null, $options);
    if ($new) {
        @chmod($file, 0600);
        nibeFixOwner($file);
    }
    $pdo->exec('PRAGMA journal_mode = WAL');    // Lesen und Schreiben blockieren sich nicht
    $pdo->exec('PRAGMA synchronous = NORMAL');
    $pdo->exec('PRAGMA foreign_keys = ON');

    // Zeitfunktionen wie in MySQL, in der Zeitzone von NibeAPI (SQLite selbst rechnet in UTC)
    @$pdo->sqliteCreateFunction('NOW', fn() => date('Y-m-d H:i:s'), 0);
    @$pdo->sqliteCreateFunction('NIBE_AGE', fn($t) => $t === null || strtotime((string)$t) === false
        ? null : time() - strtotime((string)$t), 1);

    nibeSqliteSchema($pdo);
    return $pdo;
}

/**
 * Verhält sich wie die MySQL-Verbindung: Ergebnisse werden sofort vollständig gelesen.
 * Halb gelesene Abfragen würden sonst andere Prozesse (Cronjobs) beim Schreiben behindern.
 */
class NibeSqlitePdo extends PDO {
    private bool $inTx = false;

    public function __construct(string $dsn, ?string $user = null, ?string $pass = null, ?array $options = null) {
        parent::__construct($dsn, $user, $pass, $options);
        $this->setAttribute(PDO::ATTR_STATEMENT_CLASS, [NibeSqliteStatement::class]);
    }

    #[\ReturnTypeWillChange]
    public function query($query, $fetchMode = null, ...$fetchModeArgs) {
        $stmt = $this->prepare($query);
        $stmt->execute();
        return $stmt;
    }

    // IMMEDIATE: die Schreibsperre gleich am Anfang holen, dann wartet SQLite statt abzubrechen
    #[\ReturnTypeWillChange]
    public function beginTransaction() {
        if ($this->inTx) {
            throw new PDOException('There is already an active transaction');
        }
        $this->exec('BEGIN IMMEDIATE');
        return $this->inTx = true;
    }

    #[\ReturnTypeWillChange]
    public function commit() {
        $this->exec('COMMIT');
        $this->inTx = false;
        return true;
    }

    #[\ReturnTypeWillChange]
    public function rollBack() {
        $this->inTx = false;
        $this->exec('ROLLBACK');
        return true;
    }

    #[\ReturnTypeWillChange]
    public function inTransaction() {
        return $this->inTx;
    }
}

class NibeSqliteStatement extends PDOStatement {
    private array $names = [];
    private array $rows = [];
    private int $pos = 0;

    protected function __construct() {
    }

    #[\ReturnTypeWillChange]
    public function execute($params = null) {
        $ok = parent::execute($params);
        $this->rows = [];
        $this->pos = 0;
        if (($n = $this->columnCount()) > 0) {
            if (!$this->names) {
                for ($i = 0; $i < $n; $i++) {
                    $this->names[] = $this->getColumnMeta($i)['name'];
                }
            }
            $this->rows = parent::fetchAll(PDO::FETCH_NUM);
            $this->closeCursor();
        }
        return $ok;
    }

    private function shape(array $row, int $mode) {
        switch ($mode) {
            case PDO::FETCH_NUM:
                return $row;
            case PDO::FETCH_COLUMN:
                return $row[0];
            case 0:
            case PDO::FETCH_ASSOC:
                return array_combine($this->names, $row);
            case PDO::FETCH_BOTH:
                return array_combine($this->names, $row) + $row;
        }
        throw new PDOException('Fetch-Modus ' . $mode . ' wird mit SQLite nicht unterstützt');
    }

    #[\ReturnTypeWillChange]
    public function fetch($mode = 0, $cursorOrientation = PDO::FETCH_ORI_NEXT, $cursorOffset = 0) {
        return isset($this->rows[$this->pos]) ? $this->shape($this->rows[$this->pos++], $mode) : false;
    }

    #[\ReturnTypeWillChange]
    public function fetchColumn($column = 0) {
        return isset($this->rows[$this->pos]) ? $this->rows[$this->pos++][$column] : false;
    }

    #[\ReturnTypeWillChange]
    public function fetchAll($mode = 0, ...$args) {
        $rows = array_slice($this->rows, $this->pos);
        $this->pos = count($this->rows);
        if ($mode === PDO::FETCH_KEY_PAIR) {
            return array_column($rows, 1, 0);
        }
        if ($mode === PDO::FETCH_COLUMN) {
            return array_column($rows, $args[0] ?? 0);
        }
        return array_map(fn($r) => $this->shape($r, $mode), $rows);
    }

    public function getIterator(): Iterator {
        return new ArrayIterator($this->fetchAll());
    }
}

// ============================================================================
// Unterschiede zwischen den Datenbanken
// ============================================================================

/** Vorhandene Tabellen */
function nibeDbTables(PDO $pdo): array {
    return $pdo->query(nibeDbIsSqlite()
        ? "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'"
        : 'SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
}

/** Spalten einer Tabelle: Name => ['notnull' => bool, 'number' => bool] */
function nibeDbColumns(PDO $pdo, string $table): array {
    $cols = [];
    if (nibeDbIsSqlite()) {
        foreach ($pdo->query("PRAGMA table_info(`$table`)")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['name']] = ['notnull' => (bool)$c['notnull'], 'number' => (bool)preg_match('/int|numeric/i', $c['type'])];
        }
    } else {
        foreach ($pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[$c['Field']] = ['notnull' => $c['Null'] === 'NO', 'number' => (bool)preg_match('/int|decimal|float|double/i', $c['Type'])];
        }
    }
    return $cols;
}

/** INSERT, der bereits vorhandene Einträge überspringt */
function nibeDbInsertIgnore(): string {
    return nibeDbIsSqlite() ? 'INSERT OR IGNORE' : 'INSERT IGNORE';
}

/** Ende eines INSERT: Ist der Schlüssel schon vorhanden, die Spalte `value` ersetzen */
function nibeDbOnDuplicateValue(string $keyColumn): string {
    return nibeDbIsSqlite()
        ? "ON CONFLICT(`$keyColumn`) DO UPDATE SET `value` = excluded.`value`"
        : 'ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)';
}

/** SQL-Ausdruck: Sekunden, die seit dem Zeitpunkt vergangen sind */
function nibeDbSecondsSince(string $expr): string {
    return nibeDbIsSqlite() ? "NIBE_AGE($expr)" : "TIMESTAMPDIFF(SECOND, $expr, NOW())";
}

/** Führt $work aus, während kein anderer Prozess dieselbe Sperre hält */
function nibeDbWithLock(PDO $pdo, string $name, callable $work) {
    if (nibeDbIsSqlite()) {
        $fh = @fopen(nibeSqliteFile() . '.lock', 'c');
        if ($fh) {
            nibeFixOwner(nibeSqliteFile() . '.lock');
            flock($fh, LOCK_EX);
        }
        try {
            return $work();
        } finally {
            if ($fh) {
                fclose($fh);
            }
        }
    }
    $pdo->query('SELECT GET_LOCK(' . $pdo->quote($name) . ', 10)')->fetchAll();
    try {
        return $work();
    } finally {
        $pdo->query('SELECT RELEASE_LOCK(' . $pdo->quote($name) . ')')->fetchAll();
    }
}

// ============================================================================
// Tabellen für SQLite (für MariaDB/MySQL: db_nibeapi.sql und db_update_*.sql)
// ============================================================================

const NIBE_SQLITE_SCHEMA = 2;

/** Tabelle der Version 3.8.0: Datenpunkte für MQTT (auch in db_update_3.8.0.sql) */
function nibeDbMqttTable(): string {
    return nibeDbIsSqlite()
        ? "CREATE TABLE IF NOT EXISTS nibe_mqtt_punkte (
            deviceId INTEGER NOT NULL,
            api_id INTEGER NOT NULL,
            aktiv INTEGER NOT NULL DEFAULT 1,
            topic TEXT,
            last_value TEXT,
            last_sent INTEGER NOT NULL DEFAULT 0,
            PRIMARY KEY (deviceId, api_id)
        )"
        : "CREATE TABLE IF NOT EXISTS `nibe_mqtt_punkte` (
            `deviceId` int(10) NOT NULL,
            `api_id` int(10) NOT NULL,
            `aktiv` tinyint(1) NOT NULL DEFAULT 1,
            `topic` varchar(255) DEFAULT NULL,
            `last_value` varchar(40) DEFAULT NULL,
            `last_sent` int(10) unsigned NOT NULL DEFAULT 0,
            PRIMARY KEY (`deviceId`, `api_id`)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci";
}

/** Legt beim ersten Zugriff alle Tabellen an */
function nibeSqliteSchema(PDO $pdo): void {
    $version = fn() => (int)$pdo->query('PRAGMA user_version')->fetchAll(PDO::FETCH_COLUMN)[0];
    if ($version() >= NIBE_SQLITE_SCHEMA) {
        return;
    }
    $pdo->exec('BEGIN IMMEDIATE');
    try {
        if ($version() < 1) {
            foreach (nibeSqliteTables() as $sql) {
                $pdo->exec($sql);
            }
        }
        if ($version() < 2) { // 3.8.0
            $pdo->exec(nibeDbMqttTable());
        }
        $pdo->exec('PRAGMA user_version = ' . NIBE_SQLITE_SCHEMA);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        $pdo->exec('ROLLBACK');
        throw $e;
    }
}

function nibeSqliteTables(): array {
    $now = "TEXT NOT NULL DEFAULT (datetime('now', 'localtime'))";
    return [
        "CREATE TABLE nibe_settings (
            name TEXT NOT NULL PRIMARY KEY,
            value TEXT,
            updated_at $now
        )",
        "CREATE TABLE nibe_system_config (
            config_key TEXT NOT NULL PRIMARY KEY,
            value TEXT,
            updated_at $now
        )",
        "CREATE TABLE nibe_device (
            deviceId INTEGER NOT NULL PRIMARY KEY,
            aidMode TEXT NOT NULL,
            smartMode TEXT NOT NULL,
            serialNumber TEXT NOT NULL UNIQUE,
            name TEXT NOT NULL,
            manufacturer TEXT NOT NULL,
            firmwareId TEXT NOT NULL,
            last_updated $now
        )",
        "CREATE TABLE nibe_datenpunkte (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            api_id INTEGER NOT NULL UNIQUE,
            modbus_id INTEGER NOT NULL,
            title TEXT NOT NULL,
            modbus_register_type TEXT NOT NULL
        )",
        "CREATE TABLE nibe_datenpunkte_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            nibe_datenpunkte_id INTEGER NOT NULL REFERENCES nibe_datenpunkte (id) ON DELETE CASCADE ON UPDATE CASCADE,
            wert INTEGER NOT NULL,
            zeitstempel $now,
            cwna TEXT DEFAULT '',
            deviceId INTEGER REFERENCES nibe_device (deviceId) ON DELETE CASCADE ON UPDATE CASCADE
        )",
        "CREATE INDEX idx_log_punkt ON nibe_datenpunkte_log (nibe_datenpunkte_id, deviceId, zeitstempel)",
        "CREATE INDEX idx_log_device ON nibe_datenpunkte_log (deviceId)",
        "CREATE INDEX idx_log_zeit ON nibe_datenpunkte_log (zeitstempel)",
        "CREATE TABLE nibe_menuepunkte (
            api_id INTEGER NOT NULL PRIMARY KEY REFERENCES nibe_datenpunkte (api_id) ON DELETE CASCADE ON UPDATE CASCADE,
            menuepunkt TEXT NOT NULL
        )",
        "CREATE TABLE nibe_notifications (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            deviceId INTEGER NOT NULL REFERENCES nibe_device (deviceId) ON DELETE CASCADE,
            alarmId INTEGER NOT NULL,
            description TEXT NOT NULL,
            header TEXT NOT NULL,
            severity INTEGER NOT NULL,
            time TEXT NOT NULL,
            equipName TEXT NOT NULL,
            resetNotifications TEXT,
            created_at $now,
            UNIQUE (deviceId, alarmId, time)
        )",
        "CREATE INDEX idx_notif_zeit ON nibe_notifications (deviceId, time)",
        "CREATE TABLE nibe_auswahl (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            deviceId INTEGER NOT NULL DEFAULT 0,
            name TEXT NOT NULL COLLATE NOCASE,
            created_at $now,
            updated_at $now,
            UNIQUE (deviceId, name)
        )",
        "CREATE TABLE nibe_auswahl_punkte (
            auswahl_id INTEGER NOT NULL REFERENCES nibe_auswahl (id) ON DELETE CASCADE,
            api_id INTEGER NOT NULL,
            PRIMARY KEY (auswahl_id, api_id)
        )",
        "CREATE TABLE nibe_regeln (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            beschreibung TEXT,
            aktiv INTEGER NOT NULL DEFAULT 1,
            prioritaet INTEGER NOT NULL DEFAULT 100,
            wochentage TEXT NOT NULL DEFAULT '1,2,3,4,5,6,7',
            zeit_von TEXT NOT NULL DEFAULT '00:00:00',
            zeit_bis TEXT NOT NULL DEFAULT '00:00:00',
            ausserhalb TEXT NOT NULL DEFAULT 'nichts' CHECK (ausserhalb IN ('nichts', 'sonst')),
            min_haltezeit INTEGER NOT NULL DEFAULT 0,
            letzter_zweig TEXT CHECK (letzter_zweig IN ('dann', 'sonst')),
            letzter_wechsel TEXT,
            letzte_auswertung TEXT,
            created_at $now,
            updated_at $now
        )",
        "CREATE TABLE nibe_regel_bedingungen (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            regel_id INTEGER NOT NULL REFERENCES nibe_regeln (id) ON DELETE CASCADE,
            position INTEGER NOT NULL DEFAULT 0,
            verknuepfung TEXT NOT NULL DEFAULT 'UND' CHECK (verknuepfung IN ('UND', 'ODER')),
            deviceId INTEGER NOT NULL DEFAULT 0,
            api_id INTEGER NOT NULL,
            operator TEXT NOT NULL DEFAULT '<' CHECK (operator IN ('<', '<=', '=', '>=', '>', '!=')),
            vergleichswert NUMERIC NOT NULL DEFAULT 0,
            hysterese NUMERIC NOT NULL DEFAULT 0
        )",
        "CREATE INDEX idx_bedingung_regel ON nibe_regel_bedingungen (regel_id)",
        "CREATE TABLE nibe_regel_aktionen (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            regel_id INTEGER NOT NULL REFERENCES nibe_regeln (id) ON DELETE CASCADE,
            zweig TEXT NOT NULL DEFAULT 'dann' CHECK (zweig IN ('dann', 'sonst')),
            position INTEGER NOT NULL DEFAULT 0,
            deviceId INTEGER NOT NULL DEFAULT 0,
            api_id INTEGER NOT NULL,
            wert NUMERIC NOT NULL DEFAULT 0
        )",
        "CREATE INDEX idx_aktion_regel ON nibe_regel_aktionen (regel_id)",
        "CREATE TABLE nibe_regel_log (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            regel_id INTEGER,
            regel_name TEXT NOT NULL DEFAULT '',
            zeitstempel TEXT NOT NULL,
            zweig TEXT,
            deviceId INTEGER,
            api_id INTEGER,
            alter_wert NUMERIC,
            neuer_wert NUMERIC,
            status TEXT NOT NULL DEFAULT 'info' CHECK (status IN ('gesendet', 'fehler', 'info')),
            meldung TEXT NOT NULL DEFAULT ''
        )",
        "CREATE INDEX idx_rlog_zeit ON nibe_regel_log (zeitstempel)",
        "CREATE INDEX idx_rlog_regel ON nibe_regel_log (regel_id, zeitstempel)",
        "CREATE INDEX idx_rlog_ziel ON nibe_regel_log (deviceId, api_id, zeitstempel)",
        "CREATE VIEW nibe_daten_view AS
            SELECT p.api_id, p.modbus_id, p.title, l.wert, l.zeitstempel, l.cwna, l.deviceId
            FROM nibe_datenpunkte p JOIN nibe_datenpunkte_log l ON l.nibe_datenpunkte_id = p.id
            ORDER BY p.modbus_id, l.zeitstempel",
        "INSERT INTO nibe_system_config (config_key, value) VALUES ('control_lock', '0'), ('control_last_run', '0')",
    ];
}
