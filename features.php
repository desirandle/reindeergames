<?php
require_once 'db_connect.php';
header('Content-Type: application/json');

// bounce them back if they aren't logged in yet
if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Please log in first.']);
    exit;
}

$uid = (int)$_SESSION['user_id'];
// grab json body if sent from fetch(), otherwise go back to normal post
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

// figure out which feature action is being requested
$action = $data['action'] ?? $_GET['action'] ?? '';

if ($action === 'use_powerup') {
    // default to hint if no powerup type was passed
    $type = $data['type'] ?? 'hint';

    // lock the row so two clicks don't mess up the powerup count
    $conn->begin_transaction();
    $q = $conn->prepare('SELECT powerups FROM users WHERE id = ? FOR UPDATE');
    $q->bind_param('i', $uid);
    $q->execute();
    $row = $q->get_result()->fetch_assoc();
    $powerups = (int)($row['powerups'] ?? 0);

    // stop here if they're out of powerups
    if ($powerups <= 0) {
        $conn->rollback();
        http_response_code(400);
        echo json_encode(['error' => 'No Holiday Magic power-ups left.']);
        exit;
    }

    // subtract one powerup and save it to the database
    $newCount = $powerups - 1;
    $upd = $conn->prepare('UPDATE users SET powerups = ? WHERE id = ?');
    $upd->bind_param('ii', $newCount, $uid);
    $upd->execute();
    $conn->commit();

    echo json_encode(['used' => $type, 'powerups' => $newCount]);
    exit;
}

if ($action === 'profile') {
    // pull user stats and champion theme status
    $uStmt = $conn->prepare('SELECT id, username, wins, speed_wins, moves_wins, games_played, powerups, champion_theme FROM users WHERE id = ?');
    $uStmt->bind_param('i', $uid);
    $uStmt->execute();
    $user = $uStmt->get_result()->fetch_assoc();

    // get all badges this user has unlocked
    $bStmt = $conn->prepare('SELECT badge_name FROM user_badges WHERE user_id = ?');
    $bStmt->bind_param('i', $uid);
    $bStmt->execute();
    $badges = [];
    $bRes = $bStmt->get_result();
    while ($b = $bRes->fetch_assoc()) {
        $badges[] = $b['badge_name'];
    }

    // grab unlocked story chapters in order
    $sStmt = $conn->prepare('SELECT chapter FROM user_story WHERE user_id = ? ORDER BY chapter ASC');
    $sStmt->bind_param('i', $uid);
    $sStmt->execute();
    $unlocked = [];
    $sRes = $sStmt->get_result();
    while ($s = $sRes->fetch_assoc()) {
        $unlocked[] = (int)$s['chapter'];
    }

    // story text for each chapter
    $chaptersText = [
        1 => ['title' => 'Chapter 1: Barn Roll Call', 'body' => 'Rudolph and the reindeer team line up in the snow to check the sleigh harnesses before Christmas Eve.'],
        2 => ['title' => 'Chapter 2: Polar Express Lights', 'body' => 'Northern lights glow above the trees as the Polar Express tests the midnight route.'],
        3 => ['title' => 'Chapter 3: Gingerbread Blueprints', 'body' => 'Inside the village bakery, every candy cane roof and frosting wall is measured to perfection.'],
        4 => ['title' => 'Chapter 4: Christmas Eve Liftoff', 'body' => 'With the gift bags loaded and the team in formation, the sleigh takes flight and dissapears into the winter sky.']
    ];

    // build the final story list and hide locked chapters
    $story = [];
    foreach ($chaptersText as $num => $info) {
        $open = in_array($num, $unlocked, true);
        $story[] = [
            'chapter' => $num,
            'unlocked' => $open,
            'title' => $info['title'],
            'body' => $open ? $info['body'] : 'Locked — win more matches to unlock this chapter.'
        ];
    }

    echo json_encode(['user' => $user, 'badges' => $badges, 'story' => $story]);
    exit;
}

// fallback if an unknown was sent
http_response_code(400);
echo json_encode(['error' => 'Invalid action.']);
?>