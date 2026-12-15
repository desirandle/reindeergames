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
if (!isset($_SESSION['username'], $_SESSION['user_id'])) {
    header('Location: login.php');
    exit;
}

// Use one token to verify forms from this session.
$_SESSION['csrf_token'] ??= bin2hex(random_bytes(32));

require_once __DIR__ . '/db_connect.php';

require_once __DIR__ . '/rankings.php';
// Select the ranking category from the page filters.
$filters = ['reindeer'=>'Overall Wins','polar_express'=>'Fastest time','gingerbread'=>'Fewest moves'];
$boardSizes = [3,4,6,8,10];
$sort = is_string($_GET['sort'] ?? null) ? $_GET['sort'] : 'reindeer';
if (!isset($filters[$sort])) $sort = 'reindeer';
$size = filter_var($_GET['size'] ?? $_SESSION['grid_size'] ?? 4, FILTER_VALIDATE_INT);
if (!in_array($size,$boardSizes,true)) $size = 4;
// Board size is the difficulty. Older custom-difficulty records stay separate.
$difficulty = 'normal';
$assisted = ($_GET['assisted'] ?? '0') === '1' ? 1 : 0;
$classic = $sort === 'reindeer';
// Read the top players from MySQL using verified match records.
$scores = []; $leaders = []; $wins = []; $demoData = false; $theme = 'dark'; $progress = null; $loadError = !$conn;
if ($conn) {
    try {
        $groups = rankGroups($conn);
        $leaders = champions($groups);
        $demoData = (bool)firstRow($conn, "SELECT id FROM users WHERE password_hash='DEMO_ONLY_NO_LOGIN' LIMIT 1");
        $scores = array_slice($groups[categoryKey($size,$sort,$difficulty,$assisted)] ?? [],0,20);
        foreach ($groups[categoryKey($size,'reindeer',$difficulty,$assisted)] as $u) $wins[$u['user_id']] = $u['wins'];
        $progress = progressInfo($conn,(int)$_SESSION['user_id'],$leaders);
        $theme = $progress['theme'];
        foreach ($scores as &$score) $score['title'] = playerTitle($wins[$score['user_id']] ?? 0,$leaders[$score['user_id']] ?? null);
        unset($score);
    } catch (Throwable $e) { $loadError = true; error_log('Reindeer Games: rankings unavailable.'); }
}
// Return JSON if requested by JS fetch(), otherwise render the HTML table.
if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json; charset=utf-8');
    if ($loadError) http_response_code(503);
    echo json_encode(['leaderboard'=>$loadError ? [] : $scores,'size'=>$classic ? null : $size,'mode'=>$sort,'difficulty'=>$difficulty,'assisted'=>$classic ? null : (bool)$assisted,'error'=>$loadError ? 'Rankings unavailable.' : null]);
    exit;
}
// Preserve the other filters when a ranking link is clicked.
function rankLink($changes) {
    global $sort,$size,$assisted;
    return '?' . htmlspecialchars(http_build_query(array_merge(['sort'=>$sort,'size'=>$size,'assisted'=>$assisted],$changes)),ENT_QUOTES,'UTF-8');
}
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
<body class="page-leaderboard theme-<?= $theme ?>">
  <a class="skip-link" href="#main">Skip to content</a>
  <header class="site-header">
    <div class="header-inner">
      <a class="brand" href="game.php">
        <span class="brand-mark" aria-hidden="true">❄</span>
        <span>REINDEER<span class="brand-sub">GAMES</span></span>
      </a>
      <nav aria-label="Main navigation">
        <a href="game.php">Play</a>
        <a href="leaderboard.php" aria-current="page">Rankings</a>
        <button type="button" class="nav-account theme-switch" id="theme-switch" disabled>Theme: <?= ['dark'=>'Dark','light'=>'Light','red'=>'Red Gift','gold'=>'Champion’s Gold'][$theme] ?></button>
        <form action="logout.php" method="post" class="nav-form">
          <input type="hidden" name="csrf_token" value="<?= htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES, 'UTF-8') ?>">
          <button class="nav-account" type="submit">Log out</button>
        </form>
      </nav>
    </div>
  </header>
  <main id="main" class="page-shell">
<section class="page-intro rankings-intro">
  <div><span class="eyebrow">THE NORTH POLE HALL OF FAME</span><h1>Reindeer Games Leaderboard</h1><p class="muted">Compare overall wins or your best time and move records.</p></div>
</section>
<section class="rank-banner">
  <div><span class="eyebrow">THE COMPETITION</span><h2>Every victory counts.</h2><p>Every ranked win counts. Beat the clock or find the shortest solution.</p></div>
  <span class="rank-medal" aria-hidden="true">★</span>
</section>
<?php if ($demoData): ?><p class="notice demo-notice">Local test data: Demo_ players are sample records, not real competitors.</p><?php endif; ?>
<section class="panel leaderboard-panel" aria-labelledby="rank-heading">
  <div class="leaderboard-header">
    <div><h2 id="rank-heading">Top 20 players</h2><p class="muted"><?= $filters[$sort] ?> · <?= $classic ? 'All ranked modes' : $size . ' × ' . $size . ' · ' . ($assisted ? 'Hints allowed' : 'Unassisted') ?></p></div>
    <div class="rank-controls">
      <div class="rank-filter-group"><span class="rank-filter-label">Competition</span><nav class="rank-filters" aria-label="Competition">
        <?php foreach ($filters as $key=>$label): ?><a href="<?= rankLink(['sort'=>$key]) ?>"<?= $sort === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a><?php endforeach; ?>
      </nav></div>
      <?php if (!$classic): ?>
      <div class="rank-filter-group"><span class="rank-filter-label">Board size</span><nav class="rank-filters" aria-label="Board size">
        <?php foreach ($boardSizes as $n): ?><a href="<?= rankLink(['size'=>$n]) ?>"<?= $size === $n ? ' aria-current="page"' : '' ?>><?= $n ?> × <?= $n ?></a><?php endforeach; ?>
      </nav></div>
      <div class="rank-filter-group"><span class="rank-filter-label">Assistance</span><nav class="rank-filters" aria-label="Assistance">
        <?php foreach ([0=>'Unassisted',1=>'Hints allowed'] as $a=>$label): ?><a href="<?= rankLink(['assisted'=>$a]) ?>"<?= $assisted === $a ? ' aria-current="page"' : '' ?>><?= $label ?></a><?php endforeach; ?>
      </nav></div>
      <?php endif; ?>
    </div>
  </div>
  <?php if ($loadError): ?>
    <div class="empty-state" role="status"><h3>Rankings unavailable.</h3><p>Check MySQL and run the updated setup SQL. No offline scores are saved.</p><a class="button secondary" href="<?= rankLink([]) ?>">Try again</a></div>
  <?php elseif (!$scores): ?>
    <div class="empty-state"><span aria-hidden="true">☆</span><h3>No ranked results yet.</h3><p>Complete a ranked match in this category to appear here.</p><a class="button primary" href="game.php">Play a puzzle</a></div>
  <?php else: ?>
    <div class="table-wrap" role="region" aria-label="Player rankings" tabindex="0"><table class="score-table">
      <thead><tr><th>Rank</th><th>Player</th>
        <?php if ($classic): ?>
          <th class="rank-value">Total wins</th><th>Losses</th><th>Total matches</th><th>Win rate</th>
        <?php elseif ($sort === 'polar_express'): ?>
          <th class="rank-value">Best time</th><th>Moves in best run</th><th>Wins</th><th>Matches</th><th>Avg time</th>
        <?php else: ?>
          <th class="rank-value">Best moves</th><th>Time in best run</th><th>Wins</th><th>Matches</th><th>Avg moves</th>
        <?php endif; ?>
        <?php if (!$classic && $assisted): ?><th>Hints used</th><?php endif; ?>
        <th>Title</th></tr></thead><tbody>
      <?php foreach ($scores as $rank=>$score): ?>
        <tr><td><span class="rank-number rank-<?= $rank+1 ?>"><?= $rank+1 ?></span></td>
          <td class="player-name"><?= htmlspecialchars($score['username'],ENT_QUOTES,'UTF-8') ?></td>
          <?php if ($classic): ?>
            <td class="rank-value"><?= $score['wins'] ?></td><td><?= $score['losses'] ?></td><td><?= $score['played'] ?></td><td><?= number_format(100*$score['wins']/max(1,$score['played']),1) ?>%</td>
          <?php elseif ($sort === 'polar_express'): ?>
            <td class="rank-value"><?= number_format($score['best']['time']/1000,3) ?>s</td><td><?= $score['best']['moves'] ?></td><td><?= $score['wins'] ?></td><td><?= $score['played'] ?></td><td><?= number_format($score['avg_time']/1000,2) ?>s</td>
          <?php else: ?>
            <td class="rank-value"><?= $score['best']['moves'] ?></td><td><?= number_format($score['best']['time']/1000,3) ?>s</td><td><?= $score['wins'] ?></td><td><?= $score['played'] ?></td><td><?= number_format($score['avg_moves'],1) ?></td>
          <?php endif; ?>
          <?php if (!$classic && $assisted): ?><td><?= $score['best']['hints'] ?> / 3</td><?php endif; ?>
          <td><span class="player-title<?= isset($leaders[$score['user_id']]) ? ' champion' : '' ?>"><?= htmlspecialchars($score['title'],ENT_QUOTES,'UTF-8') ?></span></td></tr>
      <?php endforeach; ?>
      </tbody></table></div>
  <?php endif; ?>
  <p class="ranking-note muted"><?= $classic ? 'Overall Wins counts every ranked victory across all modes, sizes and hint settings. Ties favor fewer recorded losses.' : ($sort === 'polar_express' ? 'Fastest time wins; fewer moves break a tie.' : 'Fewest moves wins; faster time breaks a tie.') ?><?php if (!$classic && $assisted): ?> If still tied, fewer hints used ranks higher. Hints shown are from the best run.<?php endif; ?> Remaining ties use account ID.</p>
</section>
  <p class="small-copy muted" id="theme-status" role="status" aria-live="polite" hidden></p>
  <script id="theme-data" type="application/json"><?= json_encode(['token'=>$_SESSION['csrf_token'], 'progress'=>$progress], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?></script>
  <script src="game.js?v=<?= filemtime(__DIR__ . '/game.js') ?>" defer></script>
  </main>
  <footer class="site-footer"><span>❄ Reindeer Games</span><span>Winter Workshop · Project 03</span></footer>
</body>
</html>
