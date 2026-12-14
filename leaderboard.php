<?php
// Start this game's session.
session_name('REINDEERSESSID');
session_start([
    'use_strict_mode' => 1,
    'cookie_httponly' => true,
    'cookie_secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
    'cookie_samesite' => 'Lax'
]);

// Protect both the rankings page and its JSON response.
header('Cache-Control: no-store, private');
if (!isset($_SESSION['username'])) {
    header('Location: login.php');
    exit;
}

// Use one token to verify forms from this session.
$_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

require_once __DIR__ . '/db_connect.php';

$sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'wins';
$orders = [
    'wins' => 'b.wins DESC, b.speed_wins DESC, b.moves_wins DESC, u.username ASC, u.id ASC',
    'speed' => 'b.speed_wins DESC, b.wins DESC, u.username ASC, u.id ASC',
    'moves' => 'b.moves_wins DESC, b.wins DESC, u.username ASC, u.id ASC'
];
if (!isset($orders[$sort])) $sort = 'wins';
$order = $orders[$sort];
$boardSizes = [3 => '3 × 3', 4 => '4 × 4', 6 => '6 × 6', 8 => '8 × 8', 10 => '10 × 10'];
$defaultSize = (string)($_SESSION['grid_size'] ?? 4);
if (!isset($boardSizes[$defaultSize])) $defaultSize = '4';
$size = is_string($_GET['size'] ?? null) ? $_GET['size'] : $defaultSize;
if (!isset($boardSizes[$size])) $size = $defaultSize;
$sizeLabel = $boardSizes[$size];
$scores = [];
$loadError = $conn === null;

// Only compare records earned on the selected board size.
if (!$loadError) {
    try {
        $sql = "SELECT u.username, b.wins, b.speed_wins, b.moves_wins, b.games_played, u.champion_theme
                FROM user_board_stats b JOIN users u ON u.id = b.user_id
                WHERE b.grid_size = ? AND b.games_played > 0 ORDER BY $order LIMIT 20";
        $boardSize = (int)$size;
        $stmt = $conn->prepare($sql);
        $stmt->bind_param('i', $boardSize);
        $stmt->execute();
        $result = $stmt->get_result();
        while ($row = $result->fetch_assoc()) {
            $scores[] = $row;
        }
        $result->free();
        if (isset($stmt)) $stmt->close();
    } catch (mysqli_sql_exception $e) {
        error_log('Reindeer Games: leaderboard query failed.');
        $loadError = true;
    }
}

// Keep the existing JSON response available for the game client.
if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    if ($loadError) {
        http_response_code(503);
        echo json_encode(['leaderboard' => [], 'size' => $size, 'sort' => $sort, 'error' => 'Rankings are temporarily unavailable.']);
    } else {
        echo json_encode(['leaderboard' => $scores, 'size' => $size, 'sort' => $sort]);
    }
    exit;
}
if ($loadError) http_response_code(503);
$filters = ['wins' => 'Total wins', 'speed' => 'Speed wins', 'moves' => 'Fewest moves wins'];
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#102e32">
  <title>Rankings | Reindeer Games</title>
  <link rel="stylesheet" href="style.css?v=<?= filemtime(__DIR__ . '/style.css') ?>">
</head>
<body class="page-leaderboard">
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="<?= isset($_SESSION['username']) ? 'game.php' : 'login.php' ?>">
        <span class="brand-mark" aria-hidden="true">❄</span>
        <span>REINDEER<span class="brand-sub">GAMES</span></span>
      </a>
      <nav aria-label="Main navigation">
        <a href="game.php">Play</a>
        <a href="leaderboard.php" aria-current="page">Rankings</a>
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
<section class="page-intro rankings-intro">
  <div><span class="eyebrow">THE NORTH POLE HALL OF FAME</span><h1>Reindeer Games Leaderboard</h1><p class="muted">Compare players on the same board size across competition modes.</p></div>
  <a class="button primary" href="game.php">Back to play <span aria-hidden="true">→</span></a>
</section>
<section class="rank-banner">
  <div><span class="eyebrow">THE COMPETITION</span><h2>Every victory counts.</h2><p>Compete in speed and fewest-moves challenges to build your record.</p></div>
  <span class="rank-medal" aria-hidden="true">★</span>
</section>
<section class="panel leaderboard-panel" aria-labelledby="rank-heading">
  <div class="leaderboard-header">
    <div><h2 id="rank-heading">Top 20 players</h2><p class="muted">Win totals · <?= htmlspecialchars((string)$sizeLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></p></div>
    <div class="rank-controls">
      <div class="rank-filter-group">
        <span class="rank-filter-label">Board size</span>
        <nav class="rank-filters" aria-label="Filter by board size">
          <?php foreach ($boardSizes as $key => $label): ?>
            <a href="?sort=<?= htmlspecialchars((string)$sort, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>&amp;size=<?= htmlspecialchars((string)$key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"<?= $size === (string)$key ? ' aria-current="page"' : '' ?>><?= htmlspecialchars((string)$label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a>
          <?php endforeach; ?>
        </nav>
      </div>
      <div class="rank-filter-group">
        <span class="rank-filter-label">Competition</span>
        <nav class="rank-filters" aria-label="Sort rankings">
          <?php foreach ($filters as $key => $label): ?>
            <a href="?sort=<?= htmlspecialchars((string)$key, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>&amp;size=<?= htmlspecialchars((string)$size, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>"<?= $sort === $key ? ' aria-current="page"' : '' ?>><?= htmlspecialchars((string)$label, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></a>
          <?php endforeach; ?>
        </nav>
      </div>
    </div>
  </div>
  <?php if ($loadError): ?>
    <div class="empty-state" role="status"><span aria-hidden="true">❄</span><h3>Rankings are unavailable.</h3><p>We couldn't connect to the leaderboard right now. Please try again later.</p><a class="button secondary" href="?sort=<?= htmlspecialchars((string)$sort, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>&amp;size=<?= htmlspecialchars((string)$size, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?>">Try again</a></div>
  <?php elseif (empty($scores)): ?>
    <div class="empty-state"><span aria-hidden="true">☆</span><h3>No match records for this size yet.</h3><p>Results will appear here after matches on this board size are saved.</p><a class="button primary" href="game.php">Play a puzzle</a></div>
  <?php else: ?>
    <div class="table-wrap" role="region" aria-label="Player rankings" tabindex="0">
      <table class="score-table">
        <caption class="sr-only">Top 20 players · <?= htmlspecialchars((string)$sizeLabel, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?> · <?= htmlspecialchars((string)$filters[$sort], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></caption>
        <thead><tr><th scope="col">Rank</th><th scope="col">Player</th><th scope="col">Total wins</th><th scope="col">Speed wins</th><th scope="col">Fewest moves wins</th><th scope="col">Played</th><th scope="col">Title</th></tr></thead>
        <tbody>
          <?php foreach ($scores as $rank => $score): ?>
            <tr>
              <td><span class="rank-number rank-<?= $rank + 1 ?>"><?= $rank + 1 ?></span></td>
              <td class="player-name"><?= htmlspecialchars((string)$score['username'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></td>
              <td><?= (int)$score['wins'] ?></td><td><?= (int)$score['speed_wins'] ?></td><td><?= (int)$score['moves_wins'] ?></td><td><?= (int)$score['games_played'] ?></td>
              <td><span class="player-title<?= (int)$score['champion_theme'] === 1 ? ' champion' : '' ?>"><?= (int)$score['champion_theme'] === 1 ? 'North Pole Champion' : 'Sleigh Rookie' ?></span></td>
            </tr>
          <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</section>
  </main>
  <footer class="site-footer"><span>❄ Reindeer Games</span><label class="motion-toggle"><input type="checkbox" id="pause-motion"> Pause animations</label><span>Winter Workshop · Project 03</span></footer>
</body>
</html>
