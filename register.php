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
$username = $email = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Trim extra whitespace from the username and email.
    $username = trim((is_string($_POST['username'] ?? null) ? $_POST['username'] : ''));
    $email = trim((is_string($_POST['email'] ?? null) ? $_POST['email'] : ''));
    $password = (is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
    $confirm_password = (is_string($_POST['confirm_password'] ?? null) ? $_POST['confirm_password'] : '');

    // Register form validation, including the session token.
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $error = 'Your session expired. Please try again.';
    } elseif ($username === '' || $email === '' || $password === '' || $confirm_password === '') {
        $error = 'All fields are required.';
    } elseif (!preg_match('/^[A-Za-z0-9_ -]{3,32}$/D', $username)) {
        $error = 'Use 3–32 letters, numbers, spaces, underscores or hyphens for your username.';
    } elseif ($password !== $confirm_password) {
        $error = 'Passwords don\'t match.';
    } elseif (strlen($password) < 8 || strlen($password) > 72 || strpos($password, "\0") !== false) {
        $error = 'Password must be 8–72 bytes and cannot contain null characters.';
    } elseif (strlen($email) > 254 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email format.';
    } elseif ($conn === null) {
        $error = 'Database unavailable. Check MySQL and the settings in db_connect.php.';
    } else {
        $inTransaction = false;
        try {
            // Check if the username or email already exists.
            $check = $conn->prepare('SELECT id FROM users WHERE username = ? OR email = ? LIMIT 1');
            $check->bind_param('ss', $username, $email);
            $check->execute();
            $exists = $check->get_result()->num_rows > 0;
            $check->close();

            if ($exists) {
                $error = 'An account with that username or email already exists.';
            } else {
                // Hash the password before saving it to the database.
                $hashedPassword = password_hash($password, PASSWORD_DEFAULT);
                $conn->begin_transaction();
                $inTransaction = true;
                $stmt = $conn->prepare('INSERT INTO users (username, email, password_hash) VALUES (?, ?, ?)');
                $stmt->bind_param('sss', $username, $email, $hashedPassword);
                $stmt->execute();
                $newUserId = $conn->insert_id;
                $stmt->close();

                // Unlock Chapter 1 when the account is created. Save both together.
                $story = $conn->prepare('INSERT INTO user_story (user_id, chapter) VALUES (?, 1)');
                $story->bind_param('i', $newUserId);
                $story->execute();
                $story->close();
                $conn->commit();
                $inTransaction = false;
                // Redirect to login.php on success.
                header('Location: login.php?success=1');
                exit;
            }
        } catch (mysqli_sql_exception $e) {
            if ($inTransaction) {
                try { $conn->rollback(); } catch (mysqli_sql_exception $ignored) { }
            }
            error_log('Reindeer Games: registration query failed.');
            $error = $e->getCode() === 1062 ? 'An account with that username or email already exists.' : 'We could not create your account. Please try again.';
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
  <title>Create account | Reindeer Games</title>
  <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body class="page-register">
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
          <a class="nav-account" href="login.php">Sign in</a>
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
    <span class="eyebrow">JOIN THE CLUB</span>
    <h1>Create an account.</h1>
    <p class="muted">Register to save your progress and join the competition.</p>
    <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= htmlspecialchars((string)$error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
    <form class="auth-form" method="post" action="register.php">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
      <label for="username">Username</label>
      <input id="username" name="username" type="text" minlength="3" maxlength="32" autocomplete="username" value="<?= htmlspecialchars((string)$username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" placeholder="Your player name" required>
      <label for="email">Email</label>
      <input id="email" name="email" type="email" maxlength="254" autocomplete="email" value="<?= htmlspecialchars((string)$email, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>" placeholder="you@example.com" required>
      <label for="password">Password</label>
      <input id="password" name="password" type="password" minlength="8" autocomplete="new-password" placeholder="Create a password" aria-describedby="password-help" required>
      <small id="password-help">At least 8 characters; maximum 72 bytes.</small>
      <label for="confirm_password">Confirm password</label>
      <input id="confirm_password" name="confirm_password" type="password" minlength="8" autocomplete="new-password" placeholder="Repeat your password" required>
      <button class="button primary" type="submit">Create account <span aria-hidden="true">→</span></button>
    </form>
    <p class="auth-switch">Already a member? <a href="login.php">Sign in</a></p>
  </div>
</section>
  </main>
  <footer class="site-footer"><span>❄ Reindeer Games</span><span>Winter Workshop · Project 03</span></footer>
</body>
</html>
