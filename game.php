<?php
// Start this game's session.
session_name('REINDEERSESSID');
session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => true,
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'cookie_samesite' => 'Lax'
]);

// Send players back to login if they aren't logged in yet.
header('Cache-Control: no-store, private');
if (!isset($_SESSION['username'], $_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Use one token to verify forms from this session.
$_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

require_once __DIR__ . '/db_connect.php';
require_once __DIR__ . '/puzzle.php';
require_once __DIR__ . '/rankings.php';
// Puzzle modes and their matching PNG images.
$modes = [
    'reindeer' => ['Santa’s Reindeer Team', 'reindeer.png', 'Classic puzzle', 'Restore Santa’s sleigh or the snowy village.'],
    'polar_express' => ['Polar Express Relay', 'aurora.png', 'Speed mode', 'Race the clock to finish first.'],
    'gingerbread' => ['Gingerbread House', 'gingerbread.png', 'Fewest moves', 'Find the shortest route to the finished picture.']
];
$allowedSizes = [3, 4, 6, 8, 10];
$username = $_SESSION['username'];
// Save the mode, grid size and hint choices for the next page load.
$selectedMode = $_GET['mode'] ?? $_SESSION['game_mode'] ?? 'reindeer';
$selectedSize = filter_var($_GET['size'] ?? $_SESSION['grid_size'] ?? 4, FILTER_VALIDATE_INT);
$selectedAssist = ($_GET['assisted'] ?? $_SESSION['game_assisted'] ?? '1') === '1';
if (!is_string($selectedMode) || !isset($modes[$selectedMode])) $selectedMode = 'reindeer';
if (!in_array($selectedSize, $allowedSizes, true)) $selectedSize = 4;
$_SESSION['game_mode'] = $selectedMode;
$_SESSION['grid_size'] = $selectedSize;
$_SESSION['game_assisted'] = $selectedAssist ? '1' : '0';
// Read the saved collection and theme for this account.
$progress = null;
if ($conn) {
    try { $progress = progressInfo($conn, (int)$_SESSION['user_id']); }
    catch (Throwable $e) { error_log('Reindeer Games: progress unavailable.'); }
}
$theme = $progress['theme'] ?? 'dark';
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
<body class="page-game theme-<?= $theme ?>">
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="game.php">
        <span class="brand-mark" aria-hidden="true">❄</span>
        <span>REINDEER<span class="brand-sub">GAMES</span></span>
      </a>
      <nav aria-label="Main navigation">
        <a href="game.php" aria-current="page">Play</a>
        <a href="leaderboard.php">Rankings</a>
        <a href="#storybook">Storybook</a>
        <button type="button" class="nav-account theme-switch" id="theme-switch">Theme: <?= ['dark'=>'Dark','light'=>'Light','red'=>'Red Gift','gold'=>'Champion’s Gold'][$theme] ?></button>
        <form action="logout.php" method="post" class="nav-form">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
          <button class="nav-account" type="submit">Log out</button>
        </form>
      </nav>
    </div>
  </header>
  <main id="main" class="page-shell">
<section class="page-intro">
  <div>
    <span class="eyebrow">THE WINTER WORKSHOP</span>
    <h1>Ready, <?= htmlspecialchars((string)$username, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>?</h1>
    <p class="muted">Choose a puzzle, race a player or continue your story.</p>
  </div>
</section>
<div class="game-layout">
  <div class="game-sidebar">
  <section class="panel setup-panel" aria-labelledby="setup-heading">
    <div class="section-heading"><span class="step">01</span><div><h2 id="setup-heading">Choose your challenge</h2><p class="muted">Pick a mode, size and hint preference.</p></div></div>
    <form id="setup-form" class="setup-form">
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
      <fieldset class="option-fields">
        <label>Assistance<select id="assisted" name="assisted"><option value="0"<?= !$selectedAssist ? ' selected' : '' ?>>No hints</option><option value="1"<?= $selectedAssist ? ' selected' : '' ?>>Allow magic hints</option></select></label>
      </fieldset>
      <div class="play-buttons"><button class="button primary" type="submit" name="kind" value="practice">Practice</button><button class="button secondary" type="submit" name="kind" value="ranked">Find opponent</button></div>
      <p class="muted small-copy">Regular rounds have 10–20 minutes, depending on board size. Practice and story earn rewards, not ranked wins.</p>
    </form>
  </section>
  <section class="panel collection-panel" aria-labelledby="progress-heading">
    <div class="section-heading"><span class="step">03</span><div><h2 id="progress-heading">Player collection</h2><p class="muted">Your ranked record and rewards.</p></div></div>
    <div class="collection-stats">
      <div class="collection-title"><span>Player title</span><strong id="player-title"><?= htmlspecialchars($progress['title'] ?? '—', ENT_QUOTES, 'UTF-8') ?></strong></div>
      <div><span>Total wins</span><strong id="player-wins"><?= (int)($progress['wins'] ?? 0) ?></strong></div>
      <div><span>Total matches</span><strong id="player-played"><?= (int)($progress['played'] ?? 0) ?></strong></div>
      <div><span>Magic points</span><strong id="magic-balance"><?= (int)($progress['magic'] ?? 0) ?> / 5</strong></div>
    </div>
    <p class="small-copy muted">Earn magic by solving puzzles. Spend 1 point per hint (3 per round).</p>
    <h3 class="collection-label">Badges</h3>
    <div id="badges" class="badge-list" aria-label="Earned rewards"><?php if (empty($progress['badges'])): ?>No rewards yet.<?php else: ?><?php foreach ($progress['badges'] as $badge): ?><span>✦ <?= htmlspecialchars($badge, ENT_QUOTES, 'UTF-8') ?></span><?php endforeach; ?><?php endif; ?></div>

    <details class="badge-guide"><summary>Badge guide</summary><div class="badge-guide-list">
      <?php
      // One list for the badge guide; earned status comes from saved rewards.
      $badgeGuide = [
          'First Delivery' => 'Complete your first saved puzzle.',
          'First Victory' => 'Win your first ranked match.',
          'Express Ticket' => 'Win a ranked Speed match.',
          'Smart Cookie' => 'Win a ranked Fewest Moves match.',
          'Frost Master' => 'Complete a saved 10 × 10 puzzle.',
          'Winter Wanderer' => 'Complete a puzzle in all three modes.',
          'Sleigh Veteran' => 'Win 25 ranked matches.',
          'The TRUE Perfect Delivery' => 'Finish the final story puzzle in exactly 12 moves without hints.',
          'Santa’s Savior' => 'Complete all five story chapters.',
      ];
      foreach ($badgeGuide as $badgeName => $description):
          $earned = in_array($badgeName, $progress['badges'] ?? [], true);
      ?>
        <div data-badge="<?= htmlspecialchars($badgeName, ENT_QUOTES, 'UTF-8') ?>" class="badge-guide-item<?= $earned ? ' earned' : '' ?>">
          <div><strong><?= htmlspecialchars($badgeName, ENT_QUOTES, 'UTF-8') ?></strong><small><?= htmlspecialchars($description, ENT_QUOTES, 'UTF-8') ?></small></div>
          <span class="badge-status"><?= $earned ? 'Earned' : 'Locked' ?></span>
        </div>
      <?php endforeach; ?>
    </div></details>
  </section>
  </div>
  <section class="panel preview-panel" aria-labelledby="preview-heading">
    <div class="section-heading"><span class="step">02</span><div><h2 id="preview-heading" tabindex="-1">Puzzle</h2><p class="muted" id="round-label">Start a game to shuffle your board.</p></div></div>
    <div class="board-meta"><span class="mode-tag" id="mode-tag">Ready</span><span id="size-label"><?= $selectedSize ?> × <?= $selectedSize ?> grid</span></div>
    <div class="game-stats"><div><span id="time-label">Time</span><strong id="timer">0:00</strong></div><div><span>Moves</span><strong id="moves">0</strong></div><div id="opponent-stat" hidden><span>Opponent</span><strong id="opponent">—</strong></div></div>
    <p class="integration-note" id="opponent-progress" hidden></p>
    <div class="round-controls">
      <button class="button secondary hint-button" id="hint" hidden disabled>Magic hint</button>
      <button class="button secondary" id="reset" hidden disabled>Reset</button>
      <button class="button secondary" id="leave" hidden disabled>Leave</button>
      <button class="button secondary" id="sound" aria-pressed="false">Sound off</button>
      <button class="button secondary" id="reconnect" hidden>Reconnect</button>
    </div>
    <div class="live-board" id="board" aria-label="Sliding puzzle board" style="--grid: <?= $selectedSize ?>"><img class="idle-picture" src="assets/images/<?= $modes[$selectedMode][1] ?>" alt="Selected puzzle picture"></div>
    <div class="board-caption"><div><strong id="board-title">Choose a challenge</strong><p class="muted" id="hint-text">Click a tile in the blank’s row or column. A chain slide counts as one move.</p></div><span class="preview-icon" aria-hidden="true">❄</span></div>
    <p class="notice" id="game-message" role="status" aria-live="polite">Ready to play.</p>
  </section>
</div>
<section class="panel story-panel" id="storybook" aria-labelledby="story-heading">
  <div class="story-heading">
    <div class="section-heading"><span class="step">04</span><div><h2 id="story-heading">The Night Before Christmas</h2><p class="muted">Complete all five chapters to unlock Red Gift.</p></div></div>
    <span class="story-count" id="story-count"><?= max(0, min(5, (int)($progress['chapter'] ?? 1) - 1)) ?> / 5 complete</span>
  </div>
  <div class="story-list">
    <?php foreach (chapters() as $number => $chapter): ?>
      <?php $unlocked = $progress && $progress['chapter'] >= $number; $complete = $unlocked && $progress['chapter'] > $number; ?>
      <article class="story-card">
        <span class="story-number"><?= str_pad((string)$number, 2, '0', STR_PAD_LEFT) ?></span>
        <img class="story-picture" src="assets/images/<?= [1=>'village.png',2=>'village.png',3=>'aurora.png',4=>'aurora.png',5=>'gingerbread.png'][$number] ?>" alt="">
        <div class="story-copy"><span class="eyebrow"><?= $chapter[2] ?> × <?= $chapter[2] ?> · <?= ['reindeer'=>'Classic', 'polar_express'=>'Speed', 'gingerbread'=>'Fewest moves'][$chapter[1]] ?></span><h3><?= htmlspecialchars($chapter[0], ENT_QUOTES, 'UTF-8') ?></h3><p class="muted"><?= htmlspecialchars($chapter[7], ENT_QUOTES, 'UTF-8') ?></p><strong><?= htmlspecialchars(storyGoal($number), ENT_QUOTES, 'UTF-8') ?></strong></div>
        <div class="story-action"><span class="story-state" id="chapter-state-<?= $number ?>"><?= $complete ? 'Completed' : ($unlocked ? 'Available' : 'Locked') ?></span><button type="button" class="button secondary story-start" data-chapter="<?= $number ?>"<?= $unlocked ? '' : ' hidden disabled' ?>><?= $complete ? 'Replay' : 'Play chapter' ?></button></div>
      </article>
    <?php endforeach; ?>
  </div>
</section>
<script id="game-data" type="application/json"><?= json_encode(['token'=>$_SESSION['csrf_token'], 'progress'=>$progress, 'roundLimits'=>array_combine($allowedSizes, array_map('durationMs', $allowedSizes))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
<script src="game.js?v=<?= filemtime(__DIR__ . '/game.js') ?>" defer></script>
  </main>
  <footer class="site-footer"><span>❄ Reindeer Games</span><span>Winter Workshop · Project 03</span></footer>
</body>
</html>
