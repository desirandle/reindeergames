<?php
require_once 'db_connect.php';
header('Content-Type: application/json');

// bounces guest if they try ranked matchmaking
if (!isset($_SESSION['user_id'], $_SESSION['username'])) {
    http_response_code(401);
    echo json_encode(['error' => 'Please Log in to play ranked multiplayer. Guest mode is local only.']);
    exit;
}

$uid = (int)$_SESSION['user_id'];
$raw = file_get_contents('php://input');
$data = json_decode($raw, true);
if (!is_array($data)) {
    $data = $_POST;
}

$action = $data['action'] ?? $_GET['action'] ?? '';
$allowedModes = ['reindeer', 'polar_express', 'gingerbread'];
$allowedSizes = [3, 4, 6, 8, 10];

// join matchmaking queue to pair with opponent
if ($action === 'queue') {
    $mode = $data['mode'] ?? 'reindeer';
    $size = (int)($data['grid_size'] ?? 4);

    if (!in_array($mode, $allowedModes, true) || !in_array($size, $allowedSizes, true)) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid game mode or grid size.']);
        exit;
    }

    // check if player is already in an active match
    $active = $conn->prepare("SELECT id FROM matches WHERE status = 'active' AND (player1_id = ? OR player2_id = ?) LIMIT 1");
    $active->bind_param('ii', $uid, $uid);
    $active->execute();
    $activeMatch = $active->get_result()->fetch_assoc();

    if ($activeMatch) {
        $_SESSION['current_match_id'] = (int)$activeMatch['id'];
        echo json_encode(['status' => 'matched', 'match_id' => (int)$activeMatch['id']]);
        exit;
    }

    // look for another waiting player with same mode and grid size
    $findOpp = $conn->prepare('SELECT id, user_id FROM match_queue WHERE mode = ? AND grid_size = ? AND user_id != ? ORDER BY id ASC LIMIT 1');
    $findOpp->bind_param('sii', $mode, $size, $uid);
    $findOpp->execute();
    $opp = $findOpp->get_result()->fetch_assoc();

    if ($opp) {
        // grab board for this grid size
        $boardQ = $conn->prepare('SELECT id FROM starter_boards WHERE grid_size = ? LIMIT 1');
        $boardQ->bind_param('i', $size);
        $boardQ->execute();
        $board = $boardQ->get_result()->fetch_assoc();

        // remove opponent from queue
        $delQ = $conn->prepare('DELETE FROM match_queue WHERE id = ?');
        $delQ->bind_param('i', $opp['id']);
        $delQ->execute();

        $p1 = (int)$opp['user_id'];
        $p2 = $uid;
        $boardId = (int)$board['id'];

        // create match in MySQL
        $makeMatch = $conn->prepare("INSERT INTO matches (mode, grid_size, board_id, player1_id, player2_id, status) VALUES (?, ?, ?, ?, ?, 'active')");
        $makeMatch->bind_param('siiii', $mode, $size, $boardId, $p1, $p2);
        $makeMatch->execute();

        $matchId = (int)$conn->insert_id;
        $_SESSION['current_match_id'] = $matchId;

        echo json_encode(['status' => 'matched', 'match_id' => $matchId]);
        exit;
    }

    // otherwise update current user in queue
    $joinQ = $conn->prepare('INSERT INTO match_queue (user_id, mode, grid_size) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE mode = VALUES(mode), grid_size = VALUES(grid_size)');
    $joinQ->bind_param('isi', $uid, $mode, $size);
    $joinQ->execute();

    echo json_encode(['status' => 'queued', 'mode' => $mode, 'grid_size' => $size]);
    exit;
}

// update live move count + tile completion % during active match
if ($action === 'progress') {
    $matchId = (int)($data['match_id'] ?? 0);
    $moves = max(0, (int)($data['moves'] ?? 0));
    $progress = max(0, min(100, (int)($data['progress'] ?? 0)));

    $q = $conn->prepare('SELECT player1_id, player2_id, status FROM matches WHERE id = ? LIMIT 1');
    $q->bind_param('i', $matchId);
    $q->execute();
    $m = $q->get_result()->fetch_assoc();

    if (!$m) {
        http_response_code(404);
        echo json_encode(['error' => 'Match not found.']);
        exit;
    }

    // stop updates if match is already over
    if ($m['status'] !== 'active') {
        echo json_encode(['status' => $m['status']]);
        exit;
    }

    if ((int)$m['player1_id'] === $uid) {
        $upd = $conn->prepare("UPDATE matches SET p1_moves = ?, p1_progress = ? WHERE id = ? AND status = 'active'");
    } elseif ((int)$m['player2_id'] === $uid) {
        $upd = $conn->prepare("UPDATE matches SET p2_moves = ?, p2_progress = ? WHERE id = ? AND status = 'active'");
    } else {
        http_response_code(403);
        echo json_encode(['error' => 'You are not in this match.']);
        exit;
    }

    $upd->bind_param('iii', $moves, $progress, $matchId);
    $upd->execute();

    echo json_encode(['ok' => true]);
    exit;
}

// poll match state so both screens stay synced with Codd 
if ($action === 'state') {
    $matchId = (int)($_GET['match_id'] ?? $data['match_id'] ?? 0);

    $sql = 'SELECT m.*, sb.board_json, u1.username AS p1_name, u2.username AS p2_name
            FROM matches m
            JOIN starter_boards sb ON m.board_id = sb.id
            JOIN users u1 ON m.player1_id = u1.id
            JOIN users u2 ON m.player2_id = u2.id
            WHERE m.id = ? LIMIT 1';
    $stmt = $conn->prepare($sql);
    $stmt->bind_param('i', $matchId);
    $stmt->execute();
    $match = $stmt->get_result()->fetch_assoc();

    if (!$match) {
        http_response_code(404);
        echo json_encode(['error' => 'Match not found.']);
        exit;
    }

    $match['board'] = json_decode($match['board_json'], true);
    unset($match['board_json']);

    echo json_encode(['match' => $match]);
    exit;
}

http_response_code(400);
echo json_encode(['error' => 'Invalid match action.']);
?>