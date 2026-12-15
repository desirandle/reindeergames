<?php
// Start this game's session.
session_name('REINDEERSESSID');
session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => true,
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'cookie_samesite' => 'Lax'
]);
// Use one token to verify forms from this session.
$_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

require_once __DIR__ . '/db_connect.php';

// Error stays empty if no validation errors happen.
$error = '';
$username = '';
// Send an already logged-in player to game.php.
if (isset($_SESSION['username']) && $_SERVER['REQUEST_METHOD'] === 'GET') {
    header('Location: game.php');
    exit;
}

// A new login attempt must check the entered credentials again.
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $username = trim((is_string($_POST['username'] ?? null) ? $_POST['username'] : ''));
    $password = (is_string($_POST['password'] ?? null) ? $_POST['password'] : '');

    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $error = 'Your session expired. Please try again.';
    } elseif ($username === '' || $password === '') {
        $error = 'Username and password are both required.';
    } elseif (strlen($username) > 254 || strlen($password) > 72 || strpos($password, "\0") !== false) {
        $error = 'Invalid username or password.';
    } elseif ($conn === null) {
        $error = 'Database unavailable. Check MySQL and the settings in db_connect.php.';
    } else {
        try {
            // Look up the user with a prepared statement.
            $stmt = $conn->prepare('SELECT id, username, password_hash FROM users WHERE username = ? OR email = ? LIMIT 1');
            $stmt->bind_param('ss', $username, $username);
            $stmt->execute();
            $user = $stmt->get_result()->fetch_assoc();
            $stmt->close();

            // Verify the saved hash and start a fresh authenticated session.
            if ($user && password_verify($password, $user['password_hash'])) {
                session_regenerate_id(true);
                // Clear old match tracking by replacing the session data.
                $_SESSION = ['user_id' => (int)$user['id'], 'username' => $user['username']];
                header('Location: game.php');
                exit;
            }
            $error = 'Invalid username or password.';
        } catch (mysqli_sql_exception $e) {
            error_log('Reindeer Games: sign-in query failed.');
            $error = 'Sign in is temporarily unavailable. Please try again later.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102e32">
  <title>Sign in | Reindeer Games</title>
  <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body class="page-login">
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="<?= isset($_SESSION['username']) ? 'game.php' : 'login.php' ?>">
        <span class="brand-mark" aria-hidden="true">❄</span>
        <span>REINDEER<span class="brand-sub">GAMES</span></span>
      </a>
      <nav aria-label="Main navigation">
        <a href="game.php">Play</a>
        <a href="leaderboard.php">Rankings</a>
        <?php if (isset($_SESSION['username'])): ?>
          <form action="logout.php" method="post" class="nav-form">
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
            <button class="nav-account" type="submit">Log out</button>
          </form>
        <?php else: ?>
          <a class="nav-account" href="login.php" aria-current="page">Sign in</a>
        <?php endif; ?>
      </nav>
    </div>
  </header>
  <main id="main" class="page-shell">
<section class="auth-shell">
  <div class="auth-art">
    <div class="art-copy">
      <span class="eyebrow">REINDEER GAMES</span>
      <h2>A little winter.<br>A lot of competition.</h2>
      <p>Slide, solve and race your way through the holiday season.</p>
    </div>
    <div class="reindeer-play" aria-hidden="true">
      <div class="deer-lane deer-left"><span class="deer-run"></span></div>
      <div class="deer-lane deer-right"><span class="deer-run"></span></div>
      <span class="snow-impact"></span>
    </div>
    <div class="art-caption"><span class="small-snow" aria-hidden="true">✦</span> WINTER WORKSHOP <span>SNOWY FOREST</span></div>
  </div>
  <div class="auth-panel">
    <span class="eyebrow">PLAYER ACCESS</span>
    <h1>Welcome.</h1>
    <p class="muted">Sign in to set up your winter puzzle.</p>
    <?php if (($_GET['success'] ?? '') === '1'): ?>
      <p class="notice success" role="status">Account created. You can now sign in.</p>
    <?php endif; ?>
    <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= htmlspecialchars((string)$error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
    <form class="auth-form" method="post" action="login.php">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
      <label for="username">Username or email</label>
      <input id="username" name="username" type="text" autocomplete="username" maxlength="254" value="<?= htmlspecialchars((string)$username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" placeholder="Enter username or email" required>
      <label for="password">Password</label>
      <input id="password" name="password" type="password" autocomplete="current-password" placeholder="Enter password" required>
      <button class="button primary" type="submit">Sign in <span aria-hidden="true">→</span></button>
    </form>
    <p class="auth-switch">New to the club? <a href="register.php">Create an account</a></p>
  </div>
</section>
  </main>
  <footer class="site-footer"><span>❄ Reindeer Games</span><span>Winter Workshop · Project 03</span></footer>
</body>
</html>
