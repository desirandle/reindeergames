<?php
require_once 'db_connect.php';
header('Content-Type: application/json');

if (!isset($_SESSION['user_id'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Log in required.']);
    exit;
}

$uid = (int)$_SESSION['user_id'];
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$matchId = (int)($data['match_id'] ?? 0);
$moves = $data['moves'] ?? null;
$elapsed = max(0, (int)($data['elapsed_sec'] ?? 0));

if ($matchId <= 0 || !is_array($moves)) {
    http_response_code(400);
    echo json_encode(['error' => 'match_id and moves array are required.']);
    exit;
}

// replays every move from the database starting board to confirm the win
function checkWinByReplay($board, $size, $moves) {
    $total = $size * $size;
    if (count($board) !== $total) {
        return [false, 'Invalid board size'];
    }

    $emptyIdx = array_search(0, $board, true);
    if ($emptyIdx === false) {
        return [false, 'Empty tile missing'];
    }

    foreach ($moves as $step => $tilePos) {
        if (!is_numeric($tilePos)) {
            return [false, 'Invalid move at step ' . $step];
        }
        $tilePos = (int)$tilePos;
        if ($tilePos < 0 || $tilePos >= $total) {
            return [false, 'Move out of bounds at step ' . $step];
        }

        $emptyRow = intdiv($emptyIdx, $size);
        $emptyCol = $emptyIdx % $size;
        $tileRow = intdiv($tilePos, $size);
        $tileCol = $tilePos % $size;

        // tile must be directly next to the empty space
        $dist = abs($emptyRow - $tileRow) + abs($emptyCol - $tileCol);
        if ($dist !== 1) {
            return [false, 'Illegal non-adjacent move at step ' . $step];
        }

        // swap tile with empty space
        $board[$emptyIdx] = $board[$tilePos];
        $board[$tilePos] = 0;
        $emptyIdx = $tilePos;
    }

    // verify tiles
    for ($i = 0; $i < $total - 1; $i++) {
        if ((int)$board[$i] !== $i + 1) {
            return [false, 'Board is not solved after replaying moves'];
        }
    }

    if ((int)$board[$total - 1] !== 0) {
        return [false, 'Empty tile is not in final slot'];
    }

    return [true, 'Valid win'];
}

function logSubmission($conn, $matchId, $uid, $moveCount, $elapsed, $accepted, $note) {
    $accInt = $accepted ? 1 : 0;
    $log = $conn->prepare('INSERT INTO match_submissions (match_id, user_id, moves_count, elapsed_sec, accepted, note) VALUES (?, ?, ?, ?, ?, ?)');
    $log->bind_param('iiiiis', $matchId, $uid, $moveCount, $elapsed, $accInt, $note);
    $log->execute();
}

// lock match row so double clicks or duplicate submissions cant overwrite
$conn->begin_transaction();

$sql = 'SELECT m.*, sb.board_json
        FROM matches m
        JOIN starter_boards sb ON m.board_id = sb.id
        WHERE m.id = ? FOR UPDATE';
$stmt = $conn->prepare($sql);
$stmt->bind_param('i', $matchId);
$stmt->execute();
$match = $stmt->get_result()->fetch_assoc();

if (!$match) {
    $conn->rollback();
    http_response_code(404);
    echo json_encode(['error' => 'Match not found.']);
    exit;
}

if ((int)$match['player1_id'] !== $uid && (int)$match['player2_id'] !== $uid) {
    $conn->rollback();
    http_response_code(403);
    echo json_encode(['error' => 'You are not in this match.']);
    exit;
}

$moveCount = count($moves);

// reject duplicate or late submissions once match is completed
if ($match['status'] !== 'active') {
    $msg = 'Rejected: match already ' . $match['status'];
    logSubmission($conn, $matchId, $uid, $moveCount, $elapsed, false, $msg);
    $conn->commit();

    http_response_code(409);
    echo json_encode([
        'accepted' => false,
        'status' => $match['status'],
        'winner_id' => (int)$match['winner_id'],
        'reason' => $msg
    ]);
    exit;
}

$startBoard = json_decode($match['board_json'], true);
$size = (int)$match['grid_size'];
list($isValid, $reason) = checkWinByReplay($startBoard, $size, $moves);

if (!$isValid) {
    logSubmission($conn, $matchId, $uid, $moveCount, $elapsed, false, $reason);
    $conn->commit();

    http_response_code(422);
    echo json_encode(['accepted' => false, 'reason' => $reason]);
    exit;
}

// first valid win locks the match as completed
$finish = $conn->prepare("UPDATE matches SET status = 'completed', winner_id = ?, winning_moves = ?, winning_time = ? WHERE id = ? AND status = 'active'");
$finish->bind_param('iiii', $uid, $moveCount, $elapsed, $matchId);
$finish->execute();

// update winner stats & unlock Champion Theme at 3 wins
$isSpeed = ($match['mode'] === 'polar_express') ? 1 : 0;
$isMoves = ($match['mode'] === 'gingerbread') ? 1 : 0;

$stats = $conn->prepare('UPDATE users SET wins = wins + 1, speed_wins = speed_wins + ?, moves_wins = moves_wins + ?, games_played = games_played + 1, champion_theme = IF(wins + 1 >= 3, 1, champion_theme) WHERE id = ?');
$stats->bind_param('iii', $isSpeed, $isMoves, $uid);
$stats->execute();

// awards + reward badges
$badge = $conn->prepare('INSERT IGNORE INTO user_badges (user_id, badge_name) VALUES (?, ?)');
$firstWin = 'first_win';
$badge->bind_param('is', $uid, $firstWin);
$badge->execute();

if ($isSpeed === 1) {
    $speedBadge = 'speed_winner';
    $badge->bind_param('is', $uid, $speedBadge);
    $badge->execute();
}
if ($isMoves === 1) {
    $movesBadge = 'fewest_moves_winner';
    $badge->bind_param('is', $uid, $movesBadge);
    $badge->execute();
}

// unlock next Christmas Story chapter
$wQuery = $conn->prepare('SELECT wins FROM users WHERE id = ?');
$wQuery->bind_param('i', $uid);
$wQuery->execute();
$totalWins = (int)$wQuery->get_result()->fetch_assoc()['wins'];
$chapter = min(4, 1 + $totalWins);

$story = $conn->prepare('INSERT IGNORE INTO user_story (user_id, chapter) VALUES (?, ?)');
$story->bind_param('ii', $uid, $chapter);
$story->execute();

logSubmission($conn, $matchId, $uid, $moveCount, $elapsed, true, 'Valid win');
$_SESSION['score_saved'] = true;
$conn->commit();

echo json_encode([
    'accepted' => true,
    'status' => 'completed',
    'winner_id' => $uid,
    'winning_moves' => $moveCount,
    'winning_time' => $elapsed,
    'unlocked_chapter' => $chapter
]);
?>