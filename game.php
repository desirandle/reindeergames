<?php
// start this game's session
session_name('REINDEERSESSID');
session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => true,
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'cookie_samesite' => 'Lax'
]);

// require sign-in before accessing the game page
header('Cache-Control: no-store, private');
if (!isset($_SESSION['username'])) {
    header('Location: login.php');
    exit;
}

// generate a session csrf token for form submissions
$_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

$modes = [
    'reindeer' => ['Santa’s Reindeer Team', 'reindeer.png', 'Classic puzzle', 'Solve a festive sleigh or snowy village puzzle.'],
    'polar_express' => ['Polar Express Relay', 'aurora.png', 'Speed mode', 'Solve the puzzle as quickly as possible.'],
    'gingerbread' => ['Gingerbread House', 'gingerbread.png', 'Fewest moves', 'Solve the puzzle in the fewest moves.']
];
$allowedSizes = [3, 4, 6, 8, 10];
$username = $_SESSION['username'];
$selectedMode = $_SESSION['game_mode'] ?? 'reindeer';
$selectedSize = (int)($_SESSION['grid_size'] ?? 4);
if (!isset($modes[$selectedMode])) $selectedMode = 'reindeer';
if (!in_array($selectedSize, $allowedSizes, true)) $selectedSize = 4;
$error = '';
$saved = false;

// save selected mode and board size into the session
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $modeInput = (is_string($_POST['mode'] ?? null) ? $_POST['mode'] : '');
    $sizeInput = (is_string($_POST['grid_size'] ?? null) ? $_POST['grid_size'] : '');
    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals($_SESSION['csrf_token'], $token)) {
        $error = 'Your session expired. Please try again.';
    } elseif (!isset($modes[$modeInput]) || !in_array($sizeInput, array_map('strval', $allowedSizes), true)) {
        $error = 'Choose a valid mode and grid size.';
    } else {
        $selectedMode = $modeInput;
        $selectedSize = (int)$sizeInput;
        $_SESSION['game_mode'] = $selectedMode;
        $_SESSION['grid_size'] = $selectedSize;
        if ($selectedMode === 'reindeer') {
            $_SESSION['classic_picture'] = ['reindeer.png', 'village.png'][random_int(0, 1)];
        }
        $saved = true;
    }
}
$theme = $modes[$selectedMode];
if ($selectedMode === 'reindeer') {
    $classicPicture = $_SESSION['classic_picture'] ?? '';
    if (!in_array($classicPicture, ['reindeer.png', 'village.png'], true)) {
        $classicPicture = 'reindeer.png';
    }
    $theme[1] = $classicPicture;
}
$imagePath = 'assets/images/' . $theme[1];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102e32">
  <title>Play | Reindeer Games</title>
  <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body class="page-game">
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="<?= isset($_SESSION['username']) ? 'game.php' : 'login.php' ?>">
        <span class="brand-mark" aria-hidden="true">❄</span>
        <span>REINDEER<span class="brand-sub">GAMES</span></span>
      </a>
      <nav aria-label="Main navigation">
        <a href="game.php" aria-current="page">Play</a>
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
<section class="page-intro">
  <div>
    <span class="eyebrow">THE WINTER WORKSHOP</span>
    <h1>Ready, <?= htmlspecialchars((string)$username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>?</h1>
    <p class="muted">Choose your winter challenge and set up your puzzle.</p>
  </div>
  <a class="button secondary" href="leaderboard.php">View rankings <span aria-hidden="true">↗</span></a>
</section>
<div class="game-layout">
  <section class="panel setup-panel" aria-labelledby="setup-heading">
    <div class="section-heading"><span class="step">01</span><div><h2 id="setup-heading">Choose your challenge</h2><p class="muted">Select a game mode and board size.</p></div></div>
    <?php if ($error !== ''): ?><p class="notice error" role="alert"><?= htmlspecialchars((string)$error, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p><?php endif; ?>
    <?php if ($saved): ?><p class="notice success" role="status">Puzzle settings saved.</p><?php endif; ?>
    <form action="game.php" method="post" class="setup-form">
      <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
      <fieldset class="mode-fieldset">
        <legend>Game mode</legend>
        <div class="mode-options">
          <?php foreach ($modes as $key => $mode): ?>
          <label class="mode-option">
            <input type="radio" name="mode" value="<?= htmlspecialchars((string)$key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"<?= $key === $selectedMode ? ' checked' : '' ?>>
            <img src="assets/images/<?= htmlspecialchars((string)$mode[1], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>?v=local3" alt="" width="88" height="88">
            <span class="mode-copy"><strong><?= htmlspecialchars((string)$mode[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong><small><?= htmlspecialchars((string)$mode[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> · <?= htmlspecialchars((string)$mode[3], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></small></span>
            <span class="choice-dot" aria-hidden="true"></span>
          </label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <fieldset class="size-fieldset">
        <legend>Board size</legend>
        <div class="size-options">
          <?php foreach ($allowedSizes as $size): ?>
          <label class="size-option"><input type="radio" name="grid_size" value="<?= $size ?>"<?= $size === $selectedSize ? ' checked' : '' ?>><span><?= $size ?> × <?= $size ?></span></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <button class="button primary" type="submit">Save puzzle settings <span aria-hidden="true">→</span></button>
    </form>
  </section>
  <section class="panel preview-panel" aria-labelledby="preview-heading">
    <div class="section-heading"><span class="step">02</span><div><h2 id="preview-heading">Puzzle board</h2><p class="muted">Preview your image or start a round</p></div></div>
    <div class="board-meta"><span class="mode-tag"><?= htmlspecialchars((string)$theme[2], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></span><span><?= $selectedSize ?> × <?= $selectedSize ?> grid</span></div>
    <div class="board-preview" style="--grid: <?= $selectedSize ?>">
      <div id="puzzle-board" class="puzzle-board-grid" aria-live="polite">
        <div class="preview-picture">
          <img src="<?= htmlspecialchars((string)$imagePath, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>?v=local3" alt="Picture for <?= htmlspecialchars((string)$theme[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">
          <div class="preview-grid" aria-hidden="true"></div>
        </div>
      </div>
    </div>
    <div class="board-caption">
      <div><strong><?= htmlspecialchars((string)$theme[0], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></strong><p id="match-status" class="muted">Click Start Round to play.</p></div>
      <button id="start-match-btn" class="button primary" type="button">Start Round</button>
    </div>
    <div class="game-stats" aria-label="Match statistics">
      <div><span id="timer-label">Time</span><strong id="timer-count">—</strong></div>
      <div><span>Moves</span><strong id="moves-count">0</strong></div>
      <div><span>Solved</span><strong id="progress-count">0%</strong></div>
    </div>
  </section>
</div>
  </main>
  <footer class="site-footer"><span>❄ Reindeer Games</span><label class="motion-toggle"><input type="checkbox" id="pause-motion"> Pause animations</label><span>Winter Workshop · Project 03</span></footer>
  <script>
    window.REINDEER_CONFIG = {
      mode: <?= json_encode($selectedMode, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>,
      gridSize: <?= (int)$selectedSize ?>,
      imageUrl: <?= json_encode($imagePath, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>
    };
  </script>
  <script src="game.js" defer></script>
</body>
</html>