<?php
/**
 * Anmeldung (optional)
 * auth.php v3.6.0
 *
 * Wird über bootstrap.php geladen. Ist LOGIN_ENABLED = true, sind alle Seiten
 * nur nach Anmeldung erreichbar. Cronjobs (Kommandozeile) sind nicht betroffen.
 *
 * Notfall – Passwort vergessen:
 *   - ohne Docker: in config.php  define('LOGIN_ENABLED', false);  eintragen
 *   - Docker:      in der .env    LOGIN_ENABLED=false  eintragen und  docker compose up -d
 *   Danach ist die Anmeldung abgeschaltet und auf der Einstellungsseite gesperrt,
 *   bis die Zeile wieder entfernt wird.
 */

const NIBE_LOGIN_MAX_FAILS = 5;        // Fehlversuche pro IP ...
const NIBE_LOGIN_LOCK_SECONDS = 900;   // ... dann 15 Minuten Sperre

function nibeAuthEnabled(): bool {
    return defined('LOGIN_ENABLED') && LOGIN_ENABLED === true
        && LOGIN_USERNAME !== '' && LOGIN_PASSWORD !== '';
}

/** Verzeichnis für Sitzungen und Sperrliste (eigenes, damit System-Aufräumjobs die Sitzungen nicht vorzeitig löschen) */
function nibeAuthDir(): string {
    $dir = rtrim(sys_get_temp_dir(), '/') . '/nibeapi-sessions';
    if (!is_dir($dir)) {
        @mkdir($dir, 0700, true);
    }
    return $dir;
}

/**
 * Startet die Sitzung von NibeAPI. Mit $readOnly wird sie nur gelesen und sofort wieder
 * freigegeben – so blockieren sich parallele AJAX-Aufrufe nicht gegenseitig.
 */
function nibeAuthStartSession(bool $readOnly = false): void {
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }
    $lifetime = max(1, (int)LOGIN_SESSION_DAYS) * 86400;
    $dir = nibeAuthDir();
    if (is_dir($dir) && is_writable($dir)) {
        session_save_path($dir);
    }
    ini_set('session.gc_maxlifetime', (string)$lifetime);
    ini_set('session.use_strict_mode', '1');
    session_name('NIBEAPI');
    session_set_cookie_params([
        'lifetime' => $lifetime,
        'path'     => '/',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start($readOnly ? ['read_and_close' => true] : []);
}

/** Kennung des aktuellen Passworts – ändert sich das Passwort, sind alle Sitzungen ungültig */
function nibeAuthFingerprint(): string {
    return substr(hash('sha256', LOGIN_USERNAME . "\0" . LOGIN_PASSWORD), 0, 20);
}

function nibeAuthIsLoggedIn(): bool {
    if (!nibeAuthEnabled()) {
        return true;
    }
    nibeAuthStartSession(true);
    $s = $_SESSION['nibe_auth'] ?? null;
    if (!is_array($s) || ($s['fp'] ?? '') !== nibeAuthFingerprint()) {
        return false;
    }
    if (time() - (int)($s['at'] ?? 0) > max(1, (int)LOGIN_SESSION_DAYS) * 86400) {
        return false;
    }
    return true;
}

/** Benutzer als angemeldet markieren (nach Login oder nach dem Aktivieren auf der Einstellungsseite) */
function nibeAuthMarkLoggedIn(): void {
    nibeAuthStartSession();
    session_regenerate_id(true);
    $_SESSION['nibe_auth'] = ['user' => LOGIN_USERNAME, 'fp' => nibeAuthFingerprint(), 'at' => time()];
}

/** Aktualisiert die Sitzung, nachdem Benutzername/Passwort auf der Einstellungsseite geändert wurden */
function nibeAuthRefreshAfterChange(string $user, string $passwordHash): void {
    if (session_status() !== PHP_SESSION_ACTIVE) {
        nibeAuthStartSession();
    }
    $_SESSION['nibe_auth'] = [
        'user' => $user,
        'fp'   => substr(hash('sha256', $user . "\0" . $passwordHash), 0, 20),
        'at'   => time(),
    ];
}

function nibeAuthLogout(): void {
    nibeAuthStartSession();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', ['expires' => time() - 3600, 'path' => $p['path'],
            'secure' => $p['secure'], 'httponly' => true, 'samesite' => 'Lax']);
    }
    session_destroy();
}

/**
 * Prüft Benutzer/Passwort. LOGIN_PASSWORD ist normalerweise ein Hash (password_hash);
 * ohne Datenbank darf in der config.php auch ein Klartext-Passwort stehen.
 */
function nibeAuthCheckCredentials(string $user, string $pass): bool {
    $stored = (string)LOGIN_PASSWORD;
    $userOk = hash_equals((string)LOGIN_USERNAME, $user);
    if (nibeAuthIsHash($stored)) {
        $passOk = password_verify($pass, $stored);
    } else {
        $passOk = hash_equals($stored, $pass);
    }
    return $userOk && $passOk;
}

function nibeAuthIsHash(string $s): bool {
    return (bool)preg_match('/^\$(2y|2a|2b|argon2i|argon2id)\$/', $s);
}

// ----------------------------------------------------------------------------
// Schutz gegen Durchprobieren von Passwörtern
// ----------------------------------------------------------------------------

function nibeAuthClientIp(): string {
    return $_SERVER['REMOTE_ADDR'] ?? 'unbekannt';
}

/** Liest/ändert die Sperrliste. $change(array &$list) darf die Liste anpassen. */
function nibeAuthFails(?callable $change = null): array {
    $file = nibeAuthDir() . '/login-fails.json';
    $fh = @fopen($file, 'c+');
    if (!$fh) {
        return [];
    }
    flock($fh, LOCK_EX);
    $list = json_decode(stream_get_contents($fh) ?: '[]', true) ?: [];
    $now = time();
    foreach ($list as $ip => $e) {
        if ($now - ($e['first'] ?? 0) > NIBE_LOGIN_LOCK_SECONDS) {
            unset($list[$ip]);
        }
    }
    if ($change) {
        $change($list);
    }
    ftruncate($fh, 0);
    rewind($fh);
    fwrite($fh, json_encode($list));
    flock($fh, LOCK_UN);
    fclose($fh);
    return $list;
}

/** Sekunden bis zum Ende der Sperre (0 = nicht gesperrt) */
function nibeAuthLockedFor(): int {
    $e = nibeAuthFails()[nibeAuthClientIp()] ?? null;
    if (!$e || ($e['count'] ?? 0) < NIBE_LOGIN_MAX_FAILS) {
        return 0;
    }
    return max(0, ($e['first'] + NIBE_LOGIN_LOCK_SECONDS) - time());
}

function nibeAuthRegisterFail(): void {
    $ip = nibeAuthClientIp();
    nibeAuthFails(function (array &$list) use ($ip) {
        $e = $list[$ip] ?? ['count' => 0, 'first' => time()];
        $e['count']++;
        $list[$ip] = $e;
    });
}

function nibeAuthClearFails(): void {
    $ip = nibeAuthClientIp();
    nibeAuthFails(function (array &$list) use ($ip) {
        unset($list[$ip]);
    });
}

// ----------------------------------------------------------------------------
// Seitenschutz
// ----------------------------------------------------------------------------

/**
 * Bricht ab, wenn die Anmeldung aktiv ist und niemand angemeldet ist:
 * normale Seiten werden zur Anmeldung weitergeleitet, AJAX-Aufrufe bekommen 401.
 */
function nibeAuthRequire(): void {
    if (PHP_SAPI === 'cli' || nibeAuthIsLoggedIn()) {
        return;
    }
    $isAjax = isset($_GET['ajax']) || isset($_POST['ajax'])
        || (($_POST['action'] ?? '') === 'test_api')
        || strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest'
        || stripos($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json') !== false;

    if ($isAjax) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['success' => false, 'ok' => false,
            'error' => 'Nicht angemeldet – bitte die Seite neu laden.',
            'message' => 'Nicht angemeldet – bitte die Seite neu laden.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $next = $_SERVER['REQUEST_URI'] ?? '';
    header('Location: login.php' . ($next !== '' ? '?next=' . rawurlencode($next) : ''));
    exit;
}

/** Nur Ziele innerhalb der Anwendung erlauben (keine fremden Adressen nach dem Login) */
function nibeAuthSafeNext(?string $next): string {
    $next = (string)$next;
    if ($next === '' || $next[0] !== '/' || strpos($next, '//') === 0 || strpos($next, '\\') !== false
        || preg_match('#login\.php#', $next)) {
        return 'index.php';
    }
    return $next;
}

/** Abmelden-Knopf für die Seitenköpfe (leer, wenn die Anmeldung aus ist) */
function nibeAuthLogoutButton(string $class = 'btn-logout'): string {
    if (!nibeAuthEnabled()) {
        return '';
    }
    $user = htmlspecialchars((string)LOGIN_USERNAME, ENT_QUOTES, 'UTF-8');
    return '<button type="button" class="' . $class . '" title="Angemeldet als ' . $user . '" '
         . 'onclick="window.location.href=\'login.php?logout=1\'">🚪 Abmelden</button>';
}
