<?php
/**
 * Anmeldung
 * login.php v3.6.0
 */

define('NIBE_NO_AUTH', true); // diese Seite selbst ist ohne Anmeldung erreichbar
header('Content-Type: text/html; charset=utf-8');
require_once __DIR__ . '/bootstrap.php';

$e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
$next = nibeAuthSafeNext($_GET['next'] ?? $_POST['next'] ?? '');

if (isset($_GET['logout'])) {
    nibeAuthLogout();
    header('Location: login.php?bye=1');
    exit;
}

// Anmeldung ausgeschaltet oder schon angemeldet -> weiter
if (!nibeAuthEnabled() || nibeAuthIsLoggedIn()) {
    header('Location: ' . $next);
    exit;
}

nibeAuthStartSession();
if (empty($_SESSION['nibe_login_csrf'])) {
    $_SESSION['nibe_login_csrf'] = bin2hex(random_bytes(16));
}

$error = null;
$user = '';
$lockedFor = nibeAuthLockedFor();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $user = trim((string)($_POST['user'] ?? ''));
    $pass = (string)($_POST['pass'] ?? '');

    if (!hash_equals($_SESSION['nibe_login_csrf'], (string)($_POST['csrf'] ?? ''))) {
        $error = 'Sitzung abgelaufen – bitte erneut versuchen.';
    } elseif ($lockedFor > 0) {
        $error = 'Zu viele Fehlversuche. Bitte in ' . ceil($lockedFor / 60) . ' Minute(n) erneut versuchen.';
    } elseif (nibeAuthCheckCredentials($user, $pass)) {
        nibeAuthClearFails();
        nibeAuthMarkLoggedIn();
        unset($_SESSION['nibe_login_csrf']);
        header('Location: ' . $next);
        exit;
    } else {
        nibeAuthRegisterFail();
        sleep(1); // bremst automatisches Durchprobieren
        $lockedFor = nibeAuthLockedFor();
        $error = $lockedFor > 0
            ? 'Zu viele Fehlversuche. Die Anmeldung ist für ' . ceil($lockedFor / 60) . ' Minuten gesperrt.'
            : 'Benutzername oder Passwort falsch.';
    }
}
?>
<!DOCTYPE html>
<html lang="de">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex">
    <title>NibeAPI – Anmeldung</title>
    <link rel="stylesheet" href="assets/styles.css?v=<?php echo @filemtime(__DIR__ . '/assets/styles.css'); ?>">
    <style>
        body { display: flex; align-items: center; justify-content: center; min-height: 100vh; }
        .login-box { background: #fff; border-radius: 8px; box-shadow: 0 2px 10px rgba(0,0,0,0.1); padding: 32px; width: 100%; max-width: 360px; }
        .login-box h1 { font-size: 24px; margin-bottom: 20px; }
        .login-box label { display: block; font-size: 14px; color: #555; margin: 14px 0 4px; }
        .login-box input { width: 100%; padding: 10px; border: 1px solid #ccc; border-radius: 4px; font-size: 15px; }
        .login-box input:focus { outline: none; border-color: #2196F3; box-shadow: 0 0 0 2px rgba(33,150,243,0.15); }
        .login-box button { width: 100%; margin-top: 22px; background: #4CAF50; color: #fff; font-weight: 600; padding: 11px; }
        .login-box button:hover { background: #43A047; }
        .login-msg { padding: 10px 12px; border-radius: 4px; font-size: 14px; margin-bottom: 6px; }
        .login-err { background: #ffebee; color: #b71c1c; }
        .login-ok { background: #e8f5e9; color: #1b5e20; }
    </style>
</head>
<body>
<form class="login-box" method="post" action="login.php">
    <h1>🔐 NibeAPI</h1>
    <?php if ($error): ?>
        <div class="login-msg login-err"><?php echo $e($error); ?></div>
    <?php elseif (isset($_GET['bye'])): ?>
        <div class="login-msg login-ok">Du wurdest abgemeldet.</div>
    <?php endif; ?>

    <input type="hidden" name="csrf" value="<?php echo $e($_SESSION['nibe_login_csrf']); ?>">
    <input type="hidden" name="next" value="<?php echo $e($next); ?>">

    <label for="user">Benutzername</label>
    <input type="text" id="user" name="user" value="<?php echo $e($user); ?>" autocomplete="username" autofocus required>

    <label for="pass">Passwort</label>
    <input type="password" id="pass" name="pass" autocomplete="current-password" required>

    <button type="submit">Anmelden</button>
</form>
</body>
</html>
