<?php
// Start this game's session.
session_name('REINDEERSESSID');
session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => true,
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'cookie_samesite' => 'Lax'
]);

// Only accept a logout form from the active session.
$token = $_POST['csrf_token'] ?? '';
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !isset($_SESSION['csrf_token'])
    || !is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
    header('Location: game.php');
    exit;
}

// Destroy the active session and remove its cookie.
$_SESSION = [];
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();
    setcookie(session_name(), '', [
        'expires' => time() - 3600,
        'path' => $params['path'],
        'domain' => $params['domain'],
        'secure' => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => 'Lax'
    ]);
}
session_destroy();
// Send the player back to the starting page.
header('Location: login.php');
exit;
