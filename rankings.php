<?php
// ========== 1. DATABASE QUERIES ==========
// Prepared queries keep the game and rankings on the same records.
function query($conn, $sql, $types = '', ...$values) {
    $stmt = $conn->prepare($sql);
    if ($types !== '') $stmt->bind_param($types, ...$values);
    $stmt->execute();
    $rows = [];
    if ($stmt->field_count > 0) {
        $result = $stmt->get_result();
        $rows = $result->fetch_all(MYSQLI_ASSOC);
    }
    $stmt->close();
    return $rows;
}
function firstRow($conn, $sql, $types = '', ...$values) {
    return query($conn, $sql, $types, ...$values)[0] ?? null;
}
// ========== 2. TRANSACTIONS ==========
// Lock, save and release related writes as one update.
function unlockGameUpdates($conn) {
    try {
        query($conn, "SELECT RELEASE_LOCK(CONCAT(DATABASE(), ':reindeer'))");
    } catch (Throwable $error) {
        error_log('Reindeer Games: could not release update lock.');
    }
}
function beginGameUpdate($conn) {
    $row = firstRow($conn, "SELECT GET_LOCK(CONCAT(DATABASE(), ':reindeer'), 5) AS acquired");
    if ((int)$row['acquired'] !== 1) return false;
    try {
        $conn->begin_transaction();
    } catch (Throwable $error) {
        unlockGameUpdates($conn);
        throw $error;
    }
    return true;
}
function finishGameUpdate($conn) {
    $conn->commit();
    unlockGameUpdates($conn);
}
function cancelGameUpdate($conn) {
    try {
        $conn->rollback();
    } catch (Throwable $error) {
        error_log('Reindeer Games: could not roll back update.');
    }
    unlockGameUpdates($conn);
}

// ========== 3. LEADERBOARD RULES ==========
function categoryKey($size, $mode, $difficulty, $assisted) {
    // Overall Wins combines every ranked mode, size and hint setting.
    if ($mode === 'reindeer') return "all:reindeer:normal:all";
    return "$size:$mode:$difficulty:$assisted";
}
function rankGroups($conn) {
    $rows = query($conn, "SELECT p.user_id, u.username, p.moves, p.hints, p.elapsed_ms, p.finished_ms, p.outcome,
        m.id AS match_id, m.mode, m.grid_size, m.difficulty, m.assisted
        FROM puzzle_players p JOIN puzzle_matches m ON m.id=p.match_id JOIN users u ON u.id=p.user_id
        WHERE m.kind='ranked' AND m.status='finished' AND p.outcome IN ('win','loss','draw','abandoned')");
    return rankRows($rows, query($conn, 'SELECT id, username, wins, games_played FROM users'));
}

// Use the same tie-breaks for personal bests and player rankings.
function compareRuns($a, $b, $mode, $assisted) {
    $keys = $mode === 'gingerbread' ? ['moves', 'time'] : ['time', 'moves'];
    if ($assisted) $keys[] = 'hints';
    foreach ($keys as $key) {
        if ($a[$key] !== $b[$key]) return $a[$key] <=> $b[$key];
    }
    return 0;
}

// Include every saved account in Overall Wins.
function overallRankings($rows, $accounts = []) {
    $players = [];
    foreach ($rows as $row) {
        $id = (int)$row['user_id'];
        if (!isset($players[$id])) $players[$id] = ['user_id'=>$id, 'username'=>$row['username'], 'wins'=>0, 'losses'=>0, 'played'=>0, 'completed'=>0, 'best'=>null];
        $players[$id]['played']++;
        if ($row['outcome'] === 'win') $players[$id]['wins']++;
        if (in_array($row['outcome'], ['loss','abandoned'], true)) $players[$id]['losses']++;
        if ((int)$row['finished_ms'] > 0) $players[$id]['completed']++;
    }
    // Use the same overall counters as the player collection, including older wins.
    foreach ($accounts as $account) {
        $id = (int)$account['id'];
        if (!isset($players[$id])) $players[$id] = ['user_id'=>$id, 'username'=>$account['username'], 'losses'=>0, 'completed'=>0, 'best'=>null];
        $players[$id]['wins'] = (int)$account['wins'];
        $players[$id]['played'] = (int)$account['games_played'];
    }
    $players = array_values($players);
    usort($players, function ($a, $b) {
        return [-$a['wins'], $a['losses'], $a['user_id']] <=> [-$b['wins'], $b['losses'], $b['user_id']];
    });
    return $players;
}

// Speed and Fewest Moves still compare only equivalent completed runs.
function rankRows($rows, $accounts = []) {
    $groups = ['all:reindeer:normal:all' => overallRankings($rows, $accounts)];
    foreach ($rows as $r) {
        if ($r['mode'] === 'reindeer' || $r['difficulty'] !== 'normal') continue;
        $key = categoryKey($r['grid_size'], $r['mode'], $r['difficulty'], $r['assisted']);
        $id = (int)$r['user_id'];
        if (!isset($groups[$key][$id])) $groups[$key][$id] = ['user_id'=>$id, 'username'=>$r['username'], 'wins'=>0, 'losses'=>0, 'played'=>0, 'completed'=>0, 'total_time'=>0, 'total_moves'=>0, 'best'=>null];
        $p = &$groups[$key][$id];
        $p['played']++;
        if ($r['outcome'] === 'win') $p['wins']++;
        if (in_array($r['outcome'], ['loss','abandoned'], true)) $p['losses']++;
        if ((int)$r['finished_ms'] > 0) {
            $p['completed']++;
            $p['total_time'] += (int)$r['elapsed_ms'];
            $p['total_moves'] += (int)$r['moves'];
            $candidate = ['time'=>(int)$r['elapsed_ms'], 'moves'=>(int)$r['moves'],
                'hints'=>(int)$r['hints'], 'match'=>(int)$r['match_id']];
            $best = $p['best'];
            $comparison = $best ? compareRuns($candidate, $best, $r['mode'], (bool)$r['assisted']) : -1;
            if ($comparison < 0 || ($comparison === 0 && $candidate['match'] < $best['match'])) $p['best'] = $candidate;
        }
        unset($p);
    }
    foreach ($groups as $key => &$players) {
        [, $mode, , $assisted] = explode(':', $key);
        if ($mode === 'reindeer') continue;
        foreach ($players as &$p) {
            $p['avg_time'] = $p['best'] ? $p['total_time'] / $p['completed'] : null;
            $p['avg_moves'] = $p['best'] ? $p['total_moves'] / $p['completed'] : null;
            unset($p['total_time'],$p['total_moves']);
        }
        unset($p);
        $players = array_values(array_filter($players, fn($p) => $p['best'] !== null));
        usort($players, function ($a, $b) use ($mode, $assisted) {
            $comparison = compareRuns($a['best'], $b['best'], $mode, $assisted === '1');
            return $comparison ?: ($a['user_id'] <=> $b['user_id']);
        });
    }
    unset($players);
    return $groups;
}
// ========== 4. TITLES AND THEMES ==========
// A title changes with the leaderboard. A story reward stays unlocked.
function champions($groups) {
    $leaders = [];
    foreach ($groups as $key => $rows) {
        [$size, $mode, $difficulty] = explode(':', $key);
        if (empty($rows) || $difficulty !== 'normal') continue;
        if ($mode === 'reindeer' && $rows[0]['wins'] < 1) continue;
        $id = $rows[0]['user_id'];
        $leaders[$id]['sizes'] ??= [];
        if ($size !== 'all') $leaders[$id]['sizes'][$size] = true;
        $leaders[$id]['modes'][$mode] = true;
    }
    return $leaders;
}
function playerTitle($wins, $leader = null) {
    if ($leader) {
        $sizes = count($leader['sizes']);
        if ($sizes === 5) return 'Frost Sovereign';
        if ($sizes >= 3) return 'Santa’s Right Hand';
        if ($wins < 10) return 'Elf Prodigy';
        if (isset($leader['modes']['polar_express'])) return 'Polar Express Ace';
        if (isset($leader['modes']['gingerbread'])) return 'Gingerbread Genius';
        return 'Rudolph’s Rival';
    }
    if ($wins >= 50) return 'Winter Legend';
    if ($wins >= 25) return 'Aurora Elite';
    if ($wins >= 10) return 'Frostbound Veteran';
    if ($wins >= 3) return 'North Pole Champion';
    return 'Sleigh Rookie';
}
// Keep the old database column so existing installations need no migration.
function themeCodes() {
    return ['dark' => 0, 'red' => 1, 'light' => 2, 'gold' => 3];
}
function availableThemes($storyComplete, $isChampion) {
    $themes = ['light', 'dark'];
    if ($storyComplete) $themes[] = 'red';
    if ($isChampion) $themes[] = 'gold';
    return $themes;
}
function selectedTheme($savedCode, $themes) {
    $theme = array_search((int)$savedCode, themeCodes(), true);
    return in_array($theme, $themes, true) ? $theme : 'dark';
}
function nextTheme($current, $themes) {
    $index = array_search($current, $themes, true);
    if ($index === false) return 'dark';
    return $themes[($index + 1) % count($themes)];
}
function saveTheme($conn, $userId, $theme) {
    $code = themeCodes()[$theme];
    query($conn, 'INSERT INTO player_progress (user_id, red_theme) VALUES (?,?)
        ON DUPLICATE KEY UPDATE red_theme=VALUES(red_theme)', 'ii', $userId, $code);
}

// Losing the last first-place ranking removes an equipped gold theme.
function revokeGoldThemes($conn) {
    $leaders = champions(rankGroups($conn));
    $goldUsers = query($conn, 'SELECT user_id FROM player_progress WHERE red_theme=3');
    foreach ($goldUsers as $user) {
        $id = (int)$user['user_id'];
        if (!isset($leaders[$id])) saveTheme($conn, $id, 'dark');
    }
}

function progressInfo($conn, $id, $leaders = null) {
    $user = firstRow($conn, 'SELECT wins, games_played FROM users WHERE id=?', 'i', $id);
    if (!$user) throw new RuntimeException('Account not found. Sign in again.');
    $saved = firstRow($conn, 'SELECT magic, red_theme FROM player_progress WHERE user_id=?', 'i', $id);
    if (!$saved) $saved = ['magic'=>0, 'red_theme'=>0];
    $story = firstRow($conn, 'SELECT COALESCE(MAX(chapter),1) AS chapter FROM user_story WHERE user_id=?', 'i', $id);
    $chapter = (int)$story['chapter'];
    if ($leaders === null) $leaders = champions(rankGroups($conn));
    $leader = $leaders[$id] ?? null;
    $themes = availableThemes($chapter >= 6, $leader !== null);
    $theme = selectedTheme($saved['red_theme'], $themes);
    if (themeCodes()[$theme] !== (int)$saved['red_theme']) {
        // Only clear the old choice; do not overwrite a newer selection.
        query($conn, 'UPDATE player_progress SET red_theme=0 WHERE user_id=? AND red_theme=?',
            'ii', $id, $saved['red_theme']);
    }
    // Older builds awarded Perfect Delivery for up to 18 moves. Only exact solves qualify now.
    $badges = array_column(query($conn, "SELECT badge FROM user_rewards WHERE user_id=? AND badge<>'Perfect Delivery' ORDER BY badge", 'i', $id), 'badge');
    if (!in_array('The TRUE Perfect Delivery', $badges, true)) {
        $perfect = firstRow($conn, "SELECT p.match_id FROM puzzle_players p JOIN puzzle_matches m ON m.id=p.match_id
            WHERE p.user_id=? AND m.kind='story' AND m.chapter=5 AND m.status='finished'
            AND p.outcome='complete' AND p.finished_ms>0 AND p.moves=12 AND p.hints=0 LIMIT 1", 'i', $id);
        if ($perfect) {
            addBadge($conn, $id, 'The TRUE Perfect Delivery');
            $badges[] = 'The TRUE Perfect Delivery';
            sort($badges);
        }
    }
    return [
        'wins' => (int)$user['wins'],
        'played' => (int)$user['games_played'],
        'magic' => (int)$saved['magic'],
        'chapter' => $chapter,
        'availableThemes' => $themes,
        'theme' => $theme,
        'title' => playerTitle((int)$user['wins'], $leader),
        'badges' => $badges
    ];
}

// ========== 5. MAGIC AND REWARDS ==========
// Earned magic and permanent rewards.
function addBadge($conn, $uid, $badge) { query($conn, 'INSERT IGNORE INTO user_rewards (user_id,badge) VALUES (?,?)', 'is', $uid, $badge); }
function addMagic($conn, $uid, $amount) {
    query($conn, 'INSERT INTO player_progress (user_id,magic) VALUES (?,?) ON DUPLICATE KEY UPDATE magic=LEAST(5,magic+VALUES(magic))', 'ii', $uid, $amount);
}
// Wins earn a bonus point and win badges, even when the opponent forfeits.
function recordWin($conn, $uid, $match) {
    addMagic($conn, $uid, 1);
    addBadge($conn, $uid, 'First Victory');
    if ($match['mode'] === 'polar_express') addBadge($conn, $uid, 'Express Ticket');
    if ($match['mode'] === 'gingerbread') addBadge($conn, $uid, 'Smart Cookie');
    $wins = firstRow($conn, 'SELECT wins FROM users WHERE id=?', 'i', $uid)['wins'];
    if ($wins >= 25) addBadge($conn, $uid, 'Sleigh Veteran');
}
function recordCompletion($conn, $uid, $match) {
    addMagic($conn, $uid, 1);
    addBadge($conn, $uid, 'First Delivery');
    if ((int)$match['grid_size'] === 10) addBadge($conn, $uid, 'Frost Master');
    $modes = firstRow($conn, "SELECT COUNT(DISTINCT m.mode) AS n FROM puzzle_players p JOIN puzzle_matches m ON m.id=p.match_id WHERE p.user_id=? AND p.finished_ms>0 AND p.outcome IN ('win','loss','draw','complete')", 'i', $uid)['n'];
    if ($modes >= 3) addBadge($conn, $uid, 'Winter Wanderer');
}
// The chapter allows 18 moves; this badge requires a proven minimum of 12.
function perfectDelivery($match, $player) {
    return $match['kind'] === 'story' && (int)$match['chapter'] === 5
        && (int)$player['moves'] === 12 && (int)$player['hints'] === 0 && (int)$player['finished_ms'] > 0;
}

// ========== 6. SAVE MATCH RESULTS ==========
// Save completed matches while the match is locked.
function finishRanked($conn, $match, $players, $winner) {
    if ($match['status'] !== 'active') return;
    $matchId = (int)$match['id'];
    query($conn, "UPDATE puzzle_matches SET status='finished',winner_id=? WHERE id=?", 'ii', $winner, $matchId);
    foreach ($players as $player) {
        $id = (int)$player['user_id'];
        $won = $winner !== null && $id === $winner ? 1 : 0;
        $outcome = 'loss';
        if ($won) $outcome = 'win';
        elseif ($player['outcome'] === 'abandoned') $outcome = 'abandoned';
        elseif ($winner === null) $outcome = 'draw';
        $speed = $won && $match['mode'] === 'polar_express' ? 1 : 0;
        $moves = $won && $match['mode'] === 'gingerbread' ? 1 : 0;
        query($conn, 'UPDATE puzzle_players SET outcome=? WHERE match_id=? AND user_id=?', 'sii', $outcome, $matchId, $id);
        query($conn, 'UPDATE users SET wins=wins+?, speed_wins=speed_wins+?,
            moves_wins=moves_wins+?, games_played=games_played+1 WHERE id=?',
            'iiii', $won, $speed, $moves, $id);
        query($conn, 'INSERT INTO user_board_stats (user_id,grid_size,wins,speed_wins,moves_wins,games_played)
            VALUES (?,?,?,?,?,1) ON DUPLICATE KEY UPDATE wins=wins+VALUES(wins),
            speed_wins=speed_wins+VALUES(speed_wins), moves_wins=moves_wins+VALUES(moves_wins),
            games_played=games_played+1', 'iiiii', $id, $match['grid_size'], $won, $speed, $moves);
        if ((int)$player['finished_ms'] > 0) recordCompletion($conn, $id, $match);
        if ($won) recordWin($conn, $id, $match);
    }
    revokeGoldThemes($conn);
}

// Save a solo result. Story rewards are earned once per chapter.
function finishSolo($conn, $match, $player, $userId, $passed) {
    $outcome = $passed ? 'complete' : 'failed';
    query($conn, "UPDATE puzzle_matches SET status='finished' WHERE id=?", 'i', $match['id']);
    query($conn, 'UPDATE puzzle_players SET outcome=? WHERE match_id=? AND user_id=?',
        'sii', $outcome, $match['id'], $userId);
    if (!$passed) return;
    if ($match['kind'] !== 'story') {
        recordCompletion($conn, $userId, $match);
        return;
    }
    // A replay may earn the exact-move badge, but not another chapter reward.
    if (perfectDelivery($match, $player)) addBadge($conn, $userId, 'The TRUE Perfect Delivery');
    $next = (int)$match['chapter'] + 1;
    $existing = firstRow($conn, 'SELECT chapter FROM user_story WHERE user_id=? AND chapter=?',
        'ii', $userId, $next);
    if ($existing) return;
    query($conn, 'INSERT IGNORE INTO user_story (user_id,chapter) VALUES (?,?)', 'ii', $userId, $next);
    recordCompletion($conn, $userId, $match);
    if ($next === 6) {
        addBadge($conn, $userId, 'Santa’s Savior');
        saveTheme($conn, $userId, 'red');
    }
}
