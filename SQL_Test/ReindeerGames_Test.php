<?php
// Run from the project folder: php SQL_Test/ReindeerGames_Test.php
// No arguments: test rules without MySQL. --seed-demo / --clear-demo: local fixtures.
// CLI only so these commands cannot be run from a browser.
if (PHP_SAPI !== 'cli') exit;
require_once __DIR__ . '/../puzzle.php';
require_once __DIR__ . '/../rankings.php';
// Stop at the first failed check and report the reason.
function check($test,$message) { if (!$test) throw new RuntimeException($message); }

// ========== 1. OPTIONAL DEMO DATA ==========
// Demo accounts cannot sign in. Never use their rows as real match evidence.
function demoUsers($conn) {
    return query($conn, "SELECT id FROM users WHERE password_hash='DEMO_ONLY_NO_LOGIN'
        AND email IN ('rg-demo-a@example.invalid','rg-demo-b@example.invalid','rg-demo-c@example.invalid')");
}
// Delete only identified demo accounts and their demo-only matches.
function clearDemo($conn) {
    $demoIds = array_map('intval', array_column(demoUsers($conn), 'id'));
    foreach ($demoIds as $id) {
        // These accounts cannot sign in, so their matches are fixture-only.
        foreach (query($conn, 'SELECT match_id FROM puzzle_players WHERE user_id=?', 'i', $id) as $row) {
            foreach (participants($conn, $row['match_id']) as $player) {
                if (!in_array((int)$player['user_id'], $demoIds, true)) throw new RuntimeException('Demo match contains a real account. Cleanup stopped.');
            }
            query($conn, 'DELETE FROM puzzle_matches WHERE id=?', 'i', $row['match_id']);
        }
        query($conn, 'DELETE FROM user_story WHERE user_id=?', 'i', $id);
        query($conn, 'DELETE FROM users WHERE id=?', 'i', $id);
    }
}
// Rotate the leading player between sizes, modes and assistance tabs.
function demoOrder($ids, $sizeIndex, $modeIndex, $assisted) {
    $leader = $ids[($sizeIndex + $modeIndex + $assisted) % count($ids)];
    $others = array_values(array_diff($ids, [$leader]));
    shuffle($others);
    return array_merge([$leader], $others);
}

// Keep demo times slow and moves high, with different ranges for each place.
function demoRun($generated, $mode, $size, $assisted, $place, $hints = null) {
    $board = $generated['board'];
    $blank = array_search(0, $board, true);
    $goal = goalBoard($size);
    $safeTiles = array_filter(legalTiles($board, $size), function ($tile) use ($board, $size, $goal) {
        return slideTile($board, $size, $tile) !== $goal;
    });
    $safeTiles = array_values($safeTiles);
    // Legal out-and-back slides make the test records easier to beat.
    $loops = $mode === 'gingerbread'
        ? $size * (4 + 4 * $place) + random_int(0, $size)
        : random_int(3 * $size, 6 * $size);
    $history = [];
    for ($i = 0; $i < $loops; $i++) {
        $history[] = $safeTiles[array_rand($safeTiles)];
        $history[] = $blank;
    }
    // Stop at the first solved board, just like a real round.
    foreach ($generated['path'] as $tile) {
        $history[] = $tile;
        $board = slideTile($board, $size, $tile);
        if ($board === $goal) break;
    }
    if ($mode === 'polar_express') {
        // Use percentages of the countdown so records scale with board size.
        // The fastest 3x3 demo takes about 7.6–8.1 minutes.
        $ranges = [[76,81],[83,88],[91,97]];
        [$low, $high] = $ranges[$place];
        $limit = durationMs($size);
        $elapsed = random_int((int)($limit * $low / 100), (int)($limit * $high / 100));
    } else {
        $elapsed = random_int($size * 25000, $size * 55000);
    }
    return ['history'=>$history, 'time'=>$elapsed, 'hints'=>$assisted ? ($hints ?? random_int(0,3)) : 0];
}

// Record two demo players on one shared, solvable board.
function demoMatch($conn, $winner, $loser, $mode, $size, $assisted, $place, $hints = null) {
    $generated = shuffleBoard($size, 'normal');
    $board = json_encode($generated['board']);
    $path = json_encode($generated['path']);
    $start = nowMs() - random_int(2800000, 604800000);
    $limit = durationMs($size);
    $picture = ['reindeer'=>'village.png','polar_express'=>'aurora.png','gingerbread'=>'gingerbread.png'][$mode];
    query($conn, "INSERT INTO puzzle_matches (kind,mode,grid_size,difficulty,assisted,chapter,picture,start_board,solution_path,status,created_ms,started_ms,deadline_ms)
        VALUES ('ranked',?,?,'normal',?,0,?,?,?,'active',?,?,?)", 'siisssiii',
        $mode, $size, $assisted, $picture, $board, $path, $start, $start, $start + $limit);
    $matchId = (int)firstRow($conn, 'SELECT LAST_INSERT_ID() AS id')['id'];
    addPlayer($conn, $matchId, $winner, $board, $path);
    addPlayer($conn, $matchId, $loser, $board, $path);
    foreach ([$winner, $loser] as $index => $id) {
        $runPlace = $index && $mode === 'gingerbread' ? 3 : $place;
        $run = demoRun($generated, $mode, $size, $assisted, $runPlace, $index ? null : $hints);
        $history = $run['history'];
        $finished = !$index || $mode === 'gingerbread';
        // The losing racer has an unfinished board when the winner solves it.
        $recovery = [];
        if (!$finished) {
            $length = random_int(1, count($history)-1);
            $recovery = array_slice($history, $length);
            $history = array_slice($history, 0, $length);
        }
        $current = replayMoves($generated['board'], $size, $history);
        check($current !== null && ($current === goalBoard($size)) === $finished, 'Demo path invalid');
        $elapsed = $finished ? $run['time'] : 0;
        $finishTime = $finished ? $start + $elapsed : 0;
        // Keep the saved counters consistent with the fixture actions.
        $revision = count($history) + $run['hints'];
        query($conn, 'UPDATE puzzle_players SET board=?, recovery=?, move_history=?, moves=?, hints=?, revision=?,
            finished_ms=?, elapsed_ms=? WHERE match_id=? AND user_id=?', 'sssiiiiiii',
            json_encode($current), json_encode($recovery), json_encode($history), count($history),
            $run['hints'], $revision, $finishTime, $elapsed, $matchId, $id);
    }
    $match = loadMatch($conn, $matchId);
    finishRanked($conn, $match, participants($conn, $matchId), $winner);
}
// Replace previous demo rows, then randomize names across categories.
function seedDemo($conn) {
    clearDemo($conn);
    $ids = [];
    foreach (['a'=>'Demo_Snowball','b'=>'Demo_Cookie','c'=>'Demo_Express'] as $key => $name) {
        query($conn, 'INSERT INTO users (username,email,password_hash) VALUES (?,?,?)', 'sss',
            $name, "rg-demo-$key@example.invalid", 'DEMO_ONLY_NO_LOGIN');
        $ids[] = (int)firstRow($conn, 'SELECT LAST_INSERT_ID() AS id')['id'];
    }
    shuffle($ids);
    // Six Classic matches spread across board sizes and hint settings.
    $classic = $ids;
    shuffle($classic);
    $sizes = [3,4,6,8,10];
    foreach ([0,0,0,1,1,2] as $place) {
        demoMatch($conn, $classic[$place], $classic[($place+1)%3], 'reindeer', $sizes[array_rand($sizes)], random_int(0,1), $place);
    }
    // Each speed and moves category has three differently ranked demo players.
    foreach (['polar_express','gingerbread'] as $modeIndex => $mode) {
        foreach ($sizes as $sizeIndex => $size) foreach ([0,1] as $assisted) {
            $order = demoOrder($ids, $sizeIndex, $modeIndex, $assisted);
            $hintCounts = [0,random_int(1,2),3];
            shuffle($hintCounts);
            foreach ($order as $place => $winner) {
                demoMatch($conn, $winner, $order[($place+1)%3], $mode, $size, $assisted, $place, $hintCounts[$place]);
            }
        }
    }
}
// ========== 2. LOCAL DEMO COMMANDS ==========
// Use XAMPP only. A transaction protects existing accounts if a fixture fails.
if (in_array($argv[1] ?? '', ['--seed-demo','--clear-demo'], true)) {
    require_once __DIR__ . '/../db_connect.php';
    if (!$conn || $db_name !== 'reindeer_preview' || !in_array($host, ['127.0.0.1','localhost'], true)) {
        fwrite(STDERR, "Demo commands require the local reindeer_preview database.\n");
        exit(1);
    }
    if (!beginGameUpdate($conn)) exit("The database is busy. Try again.\n");
    try {
        if ($argv[1] === '--seed-demo') seedDemo($conn);
        else clearDemo($conn);
        finishGameUpdate($conn);
        echo $argv[1] === '--seed-demo' ? "Demo leaderboard data added. Three Demo_ accounts, 66 randomized example matches.\n" : "Demo accounts and their matches removed.\n";
    } catch (Throwable $error) {
        cancelGameUpdate($conn);
        fwrite(STDERR, "Demo command failed: " . $error->getMessage() . "\n");
        exit(1);
    }
    exit;
}

// ========== 3. PUZZLE RULE TESTS ==========
// Check all sizes, internal shuffle difficulties and recovery after extra moves.
$count=0;
foreach([3,4,6,8,10] as $n) foreach(['easy','normal','hard'] as $d) for($i=0;$i<20;$i++) {
    $g=shuffleBoard($n,$d); $b=$g['board']; $r=$g['path']; $sorted=$b; sort($sorted);
    check($sorted===range(0,$n*$n-1),'Tile invariant');
    check($b!==goalBoard($n),'Already solved');
    check(replayMoves($b,$n,$r)===goalBoard($n),'Unsolvable shuffle');
    for($j=0;$j<30;$j++) {
        $tiles=legalTiles($b,$n); $tile=$tiles[array_rand($tiles)];
        array_unshift($r,array_search(0,$b,true)); $b=slideTile($b,$n,$tile); $r=recoveryPath($b,$n,$r);
    }
    check(replayMoves($b,$n,$r)===goalBoard($n),'Unsolvable recovery');
    check(lowerBound($b,$n)<=count($r),'Invalid lower bound');
    if ($b!==goalBoard($n) && $i===0) {
        $h=nextHint($b,$n,$r);
        check(in_array($h['tile'],legalTiles($b,$n),true),'Illegal hint');
        if ($n===3) check($h['optimal'],'3x3 hint not proven');
    }
    $count++;
}
echo "PASS: $count shuffles and recovery after 30 extra actions each.\n";
// A row slide solves this board in one action; a diagonal is illegal.
$b=[1,2,3,4,5,6,0,7,8];
check(slideTile($b,3,8)===goalBoard(3),'Chain move failed');
check(slideTile($b,3,1)===null,'Invalid move accepted');
check(nextHint($b,3,[8])['optimal'],'Simple hint not optimal');
echo "PASS: legal chain, invalid move and exact hint.\n";

// Prove each final board needs 12 actions, not just 12 shuffle steps.
// Any solution of at most 11 moves must meet within 6 + 5 actions.
function reachWithin($start,$depth) {
    $seen=[boardKey($start)=>true]; $front=[$start];
    for($d=0;$d<$depth;$d++) {
        $next=[];
        foreach($front as $b) foreach(legalTiles($b,4) as $tile) {
            $c=slideTile($b,4,$tile); $k=boardKey($c);
            if(!isset($seen[$k])) { $seen[$k]=true; $next[]=$c; }
        }
        $front=$next;
    }
    return $seen;
}
$nearGoal=reachWithin(goalBoard(4),6);
$boards=finalBoards();$unique=[];
foreach($boards as $g) {
    check(count($g['path'])===12 && replayMoves($g['board'],4,$g['path'])===goalBoard(4),'Invalid final challenge');
    check(!array_intersect_key($nearGoal,reachWithin($g['board'],5)),'Shorter final solution found');
    $unique[boardKey($g['board'])]=true;
}
check(count($unique)===count($boards),'Duplicate final boards');
echo 'PASS: '.count($boards)." unique final boards, exactly 12 moves each.\n";

// ========== 4. RANKING AND PROGRESSION TESTS ==========
// Fixture records test rankings without needing a database.
function fixture($id,$match,$mode,$size,$diff,$assist,$time,$moves,$outcome='win',$hints=0) {
    return ['user_id'=>$id,'username'=>'Player '.$id,'match_id'=>$match,'mode'=>$mode,'grid_size'=>$size,'difficulty'=>$diff,'assisted'=>$assist,'elapsed_ms'=>$time,'moves'=>$moves,'hints'=>$hints,'finished_ms'=>$time?1:0,'outcome'=>$outcome];
}
$rows=[fixture(1,1,'polar_express',4,'normal',0,5000,20),fixture(2,2,'polar_express',4,'normal',0,6000,10),fixture(1,3,'polar_express',4,'normal',0,7000,3),fixture(1,4,'polar_express',4,'normal',0,9000,5),fixture(2,5,'polar_express',3,'normal',0,1000,2),fixture(2,6,'polar_express',4,'easy',0,1000,2),fixture(2,7,'polar_express',4,'normal',1,1000,2),fixture(1,8,'gingerbread',4,'normal',0,4000,20),fixture(2,9,'gingerbread',4,'normal',0,7000,10)];
$groups=rankRows($rows);$speed=$groups['4:polar_express:normal:0'];
check($speed[0]['user_id']===1 && $speed[0]['best']['moves']===20,'Speed rank or best-run mismatch');
check(count($groups)===5,'Categories mixed');
check($groups['4:gingerbread:normal:0'][0]['user_id']===2,'Fewest-moves rank');
check(isset(champions($groups)[1]),'Champion missing');
check(playerTitle(7,champions($groups)[1])==='Elf Prodigy','Title rule');
$rows[]=fixture(2,10,'polar_express',4,'normal',0,2000,5);
check(!isset(champions(rankRows($rows))[1]),'Former champion retained gold eligibility');
echo "PASS: ranking order, category separation, same-run metrics and changing champions.\n";

// Themes are available only while the saved conditions are true.
check(availableThemes(false,false)===['light','dark'],'Default themes');
check(availableThemes(true,false)===['light','dark','red'],'Story unlock');
check(availableThemes(false,true)===['light','dark','gold'],'Champion unlock');
$themes=availableThemes(true,true);
check(nextTheme('light',$themes)==='dark','Cycle light');
check(nextTheme('dark',$themes)==='red','Cycle dark');
check(nextTheme('red',$themes)==='gold','Cycle red');
check(nextTheme('gold',$themes)==='light','Cycle gold');
check(selectedTheme(3,availableThemes(true,false))==='dark','Gold must revert to dark');
check(selectedTheme(1,availableThemes(true,false))==='red','Red remains available');
check(selectedTheme(1,availableThemes(false,false))==='dark','Red must remain locked');
check(selectedTheme(2,availableThemes(false,false))==='light','Light preference');
echo "PASS: theme availability, cycling, saved preferences and gold revocation.\n";

// Only an actual first-place record grants Gold; empty boards do not.
$single = rankRows([fixture(9, 20, 'reindeer', 3, 'normal', 0, 8000, 10)]);
check(isset(champions($single)[9]), 'First verified winner must qualify');
check(champions([]) === [], 'Empty boards cannot grant gold');
$old = rankRows([fixture(9, 20, 'reindeer', 3, 'easy', 0, 8000, 10)]);
check(isset(champions($old)[9]), 'Older ranked wins count toward overall Gold');
$twoCategories = [fixture(1, 21, 'polar_express', 4, 'normal', 0, 3000, 8), fixture(2, 22, 'polar_express', 4, 'normal', 0, 2000, 7), fixture(1, 23, 'gingerbread', 3, 'normal', 0, 4000, 4)];
check(isset(champions(rankRows($twoCategories))[1]), 'Another first-place category should keep gold');
echo "PASS: empty boards, first verified rank and multiple first-place categories.\n";

// ========== 5. MATCH VALIDATION TESTS ==========
// Reject old requests and choose winners using the selected competition rules.
$match = ['status'=>'active', 'started_ms'=>1000];
$player = ['outcome'=>'pending', 'finished_ms'=>0, 'revision'=>4];
check(actionError($match,$player,['revision'=>4],2000)===null,'Current action rejected');
check(actionError($match,$player,['revision'=>3],2000)!==null,'Stale action accepted');
check(actionError($match,$player,['revision'=>4],999)!==null,'Early action accepted');
$match['status'] = 'finished';
check(actionError($match,$player,['revision'=>4],2000)!==null,'Duplicate finish accepted');
$match['status'] = 'active';
$player['finished_ms'] = 2000;
check(actionError($match,$player,['revision'=>4],2001)!==null,'Solved player can still move');
$fast = ['user_id'=>1,'moves'=>20,'elapsed_ms'=>5000];
$few = ['user_id'=>2,'moves'=>10,'elapsed_ms'=>6000];
check(betterFinish($fast,$few,'polar_express'),'Speed winner');
check(betterFinish($few,$fast,'gingerbread'),'Fewest moves winner');
check(betterFinish($fast,$fast + ['unused'=>1],'reindeer')===false,'Identical result');
$tie = $fast; $tie['user_id'] = 3;
check(betterFinish($fast,$tie,'reindeer'),'Account tie-break');
echo "PASS: action guards and competition winner rules.\n";

// Classic combines wins from every mode, size and assistance setting.
$classicRows = [fixture(1,30,'reindeer',3,'normal',0,8000,10),
    fixture(1,31,'reindeer',10,'normal',1,50000,40),
    fixture(2,32,'reindeer',4,'normal',1,9000,11),
    fixture(2,33,'reindeer',8,'normal',0,0,5,'loss'),
    fixture(2,34,'polar_express',4,'normal',0,1000,3)];
$combined = rankRows($classicRows);
$key = categoryKey(4,'reindeer','normal',0);
check($key === categoryKey(10,'reindeer','normal',1),'Classic filters must be combined');
check(count($combined)===2,'Unexpected Classic category');
check($combined[$key][0]['user_id']===1 && $combined[$key][0]['wins']===2,'Classic combined wins');
check($combined[$key][0]['best']===null,'Classic must not compare unlike times');
check($combined[$key][1]['played']===3 && $combined[$key][1]['wins']===2,'All modes count toward overall totals');
$accounts = [['id'=>1,'username'=>'Player 1','wins'=>2,'games_played'=>2], ['id'=>2,'username'=>'Player 2','wins'=>5,'games_played'=>6], ['id'=>3,'username'=>'New player','wins'=>0,'games_played'=>0]];
$overall = rankRows($classicRows, $accounts)[$key];
check($overall[0]['user_id']===2 && $overall[0]['wins']===5 && $overall[0]['played']===6,'Classic must use saved overall account totals');
check($overall[2]['user_id']===3 && $overall[2]['wins']===0,'New account missing');
check(champions(rankRows([], [$accounts[2]]))===[], 'Zero wins must not grant Gold');
check(count(champions($combined)[1]['sizes'])===0,'Overall Classic must not count as a board size');
check(isset(champions($combined)[1]),'Classic first place must qualify for Gold');
// Real accounts must appear even when only demo players have Classic match history.
$visibleAccounts = [['id'=>1,'username'=>'Real player A','wins'=>6,'games_played'=>8],
    ['id'=>2,'username'=>'Real player B','wins'=>1,'games_played'=>8],
    ['id'=>3,'username'=>'Demo_Snowball','wins'=>3,'games_played'=>4]];
$visible = rankRows([fixture(3,50,'reindeer',3,'normal',0,10000,15)], $visibleAccounts)[$key];
check(array_column($visible,'user_id') === [1,3,2], 'Real accounts missing or overall rank order is wrong');
check(array_column($visible,'wins') === [6,3,1] && array_column($visible,'played') === [8,4,8], 'Overall totals must match the player collection');
echo "PASS: overall wins across modes, all accounts, saved totals and Gold eligibility.\n";

// Old practice records can recover a damaged path from their accepted history.
$generated = shuffleBoard(4, 'normal');
$start = $generated['board'];
$tile = legalTiles($start, 4)[0];
$after = slideTile($start, 4, $tile);
$match = ['grid_size'=>4, 'start_board'=>json_encode($start), 'solution_path'=>json_encode($generated['path'])];
$player = ['board'=>json_encode($after), 'recovery'=>'[]', 'move_history'=>json_encode([$tile]), 'moves'=>1];
check(replayMoves($after, 4, savedRecovery($match, $player)) === goalBoard(4), 'Saved route repair');
echo "PASS: recovery of a damaged saved practice route.\n";

// ========== 6. HINT AND DEMO VARIATION TESTS ==========
// Hints only break a tie after the main and secondary scores match.
foreach (['polar_express','gingerbread'] as $mode) {
    $rows = [fixture(1,40,$mode,3,'normal',1,5000,20,'win',3),
        fixture(2,41,$mode,3,'normal',1,5000,20,'win',1),
        fixture(2,42,$mode,3,'normal',1,5000,20,'win',0),
        fixture(2,43,$mode,3,'normal',1,6000,21,'win',0),
        fixture(1,44,$mode,3,'normal',0,5000,20,'win',0),
        fixture(2,45,$mode,3,'normal',0,5000,20,'win',0)];
    $groups = rankRows($rows);
    $assisted = $groups[categoryKey(3,$mode,'normal',1)];
    $unassisted = $groups[categoryKey(3,$mode,'normal',0)];
    check($assisted[0]['user_id']===2,'Fewer hints must win the tie');
    check($assisted[0]['best']['match']===42 && $assisted[0]['best']['hints']===0,'Hints must belong to the best run');
    check($unassisted[0]['user_id']===1,'Unassisted tie uses account ID');
    $a = ['user_id'=>1,'moves'=>20,'elapsed_ms'=>5000,'hints'=>3];
    $b = ['user_id'=>2,'moves'=>20,'elapsed_ms'=>5000,'hints'=>0];
    check(betterFinish($b,$a,$mode,true),'Assisted match tie');
    check(betterFinish($a,$b,$mode,false),'Unassisted match tie');
    $a['moves'] = 19;
    check(betterFinish($a,$b,$mode,true),'Score must come before hints');
}
check(betterFinish($a,$b,'reindeer',true),'Classic ignores hint counts');
echo "PASS: assisted hint tie-breaks, same-run hint counts and unassisted ordering.\n";

// Check the same hint guard used by PHP: allow three uses, never a fourth.
$magic = 5;
for ($used=0; $used<3; $used++) {
    check(hintError(true,$used,$magic)===null,'Allowed hint rejected');
    $magic--;
}
check(hintError(true,3,$magic)!==null && $magic===2,'Fourth hint must not spend magic');
check(hintError(true,0,0)!==null,'No magic must block a hint');
check(hintError(false,0,5)!==null,'Unassisted hint accepted');
echo "PASS: three-hint limit, empty magic balance and unassisted restrictions.\n";

// Demo fixtures should be beatable, legal and varied across tabs.
$ids = [1,2,3];
shuffle($ids);
$sizes = [3,4,6,8,10];
foreach (['polar_express','gingerbread'] as $modeIndex => $mode) {
    foreach ($sizes as $sizeIndex => $size) foreach ([0,1] as $assisted) {
        $order = demoOrder($ids,$sizeIndex,$modeIndex,$assisted);
        check(count(array_unique($order))===3,'Demo order has duplicate players');
        if ($sizeIndex) check($order[0]!==demoOrder($ids,$sizeIndex-1,$modeIndex,$assisted)[0],'Demo leaders must vary by size');
        if ($assisted) check($order[0]!==demoOrder($ids,$sizeIndex,$modeIndex,0)[0],'Demo leaders must vary by assistance');
        if ($modeIndex) check($order[0]!==demoOrder($ids,$sizeIndex,0,$assisted)[0],'Demo leaders must vary by mode');
        $lastScore = 0;
        foreach ($order as $place => $id) {
            $generated = shuffleBoard($size,'normal');
            $run = demoRun($generated,$mode,$size,$assisted,$place,$place === 2 ? 3 : $place);
            $score = $mode === 'polar_express' ? $run['time'] : count($run['history']);
            check($score>$lastScore,'Demo placement is not consistent');
            $lastScore = $score;
            $current = $generated['board'];
            foreach ($run['history'] as $index => $tile) {
                $current = slideTile($current,$size,$tile);
                check($current!==null,'Illegal demo move');
                check(($current===goalBoard($size))===($index===count($run['history'])-1),'Demo solved too early or not at all');
            }
            check($run['hints']>=0 && $run['hints']<=3 && ($assisted || $run['hints']===0),'Demo hint count');
            if ($mode==='polar_express') {
                check($run['time']<durationMs($size),'Demo speed exceeded deadline');
                if ($size===3) check($run['time']>=456000,'3x3 speed demo too fast');
            }
        }
    }
}
echo "PASS: variable demo ranks, beatable speed times, legal histories and hint counts.\n";

// ========== 7. COUNTDOWN AND STORY LIMITS ==========
// The timer starts after three seconds; early moves are rejected.
$start = roundStartTime(1000);
check($start === 4000, 'Countdown must last three seconds');
$match = ['status'=>'active', 'started_ms'=>$start];
$player = ['outcome'=>'pending', 'finished_ms'=>0, 'revision'=>1];
check(actionError($match,$player,['revision'=>1],3999)!==null, 'Move during countdown');
check(actionError($match,$player,['revision'=>1],4000)===null, 'Move at start rejected');
check(storyMoveLimit(5)===18, 'Final target changed');
check(meetsMoveLimit(5,12) && meetsMoveLimit(5,17) && meetsMoveLimit(5,18) && !meetsMoveLimit(5,19), 'Final target must be a maximum');
// A reversible pair of moves gives a player room to correct mistakes.
$final = finalBoards()[0];
$blank = array_search(0, $final['board'], true);
$tile = legalTiles($final['board'], 4)[0];
foreach ([0, 1, 2, 3, 4] as $pairs) {
    $path = array_merge(array_merge([], ...array_fill(0, $pairs, [$tile, $blank])), $final['path']);
    check(replayMoves($final['board'], 4, $path)===goalBoard(4), 'Recovery route failed');
    check(meetsMoveLimit(5,count($path))===($pairs<=3), 'Final chapter allowance incorrect');
}
check(meetsMoveLimit(1,100), 'Regular chapter should not cap moves');
echo "PASS: three-second countdown and inclusive story move limit.\n";

// ========== 8. FORFEITS AND PERFECT DELIVERY ========== 
// A paired player wins immediately when the other player leaves.
foreach (['reindeer', 'polar_express', 'gingerbread'] as $mode) {
    $match = ['kind'=>'ranked', 'status'=>'active', 'mode'=>$mode, 'assisted'=>1];
    $a = ['user_id'=>1, 'outcome'=>'pending', 'finished_ms'=>0, 'elapsed_ms'=>0, 'moves'=>3, 'hints'=>0];
    $b = ['user_id'=>2, 'outcome'=>'pending', 'finished_ms'=>0, 'elapsed_ms'=>0, 'moves'=>1, 'hints'=>0];
    check(rankedResult($match, [$a,$b])===null, 'Unfinished match ended early');
    $b['outcome'] = 'abandoned';
    check(rankedResult($match, [$a,$b])===['winner'=>1], 'Forfeit must award immediate win');
    $b['finished_ms'] = 5000;
    check(rankedResult($match, [$a,$b])===['winner'=>1], 'Leaving after a solve still forfeits');
    $a['outcome'] = 'abandoned';
    check(rankedResult($match, [$a,$b])===['winner'=>null], 'Both abandoned');
    $match['status'] = 'finished';
    check(rankedResult($match, [$a,$b])===null, 'Finished match cannot award another win');
    $match['status'] = 'waiting';
    check(rankedResult($match, [$a])===null, 'Cancelling a queue must not award a win');
    $rows = rankRows([fixture(1,90,$mode,3,'normal',1,0,3,'win'), fixture(2,90,$mode,3,'normal',1,0,1,'abandoned')]);
    $ranked = $rows[categoryKey(3,$mode,'normal',1)];
    if ($mode === 'reindeer') check($ranked[0]['wins']===1 && $ranked[0]['completed']===0, 'Classic forfeit win missing');
    else check($ranked===[], 'Unsolved forfeit must not create a personal best');
}
$match = ['kind'=>'ranked', 'status'=>'active', 'mode'=>'gingerbread', 'assisted'=>0];
$a = ['user_id'=>1,'outcome'=>'pending','finished_ms'=>5000,'elapsed_ms'=>4000,'moves'=>20];
$b = ['user_id'=>2,'outcome'=>'pending','finished_ms'=>0,'elapsed_ms'=>0,'moves'=>0];
check(rankedResult($match,[$a,$b])===null,'Fewest moves must wait for opponent');
$b['finished_ms']=6000; $b['elapsed_ms']=5000; $b['moves']=12;
check(rankedResult($match,[$a,$b])===['winner'=>2],'Fewest moves winner changed');
echo "PASS: immediate forfeits, queue cancellation, duplicate protection and no false personal bests.\n";

// Completing the story and mastering it are separate achievements.
$match = ['kind'=>'story', 'chapter'=>5];
$player = ['finished_ms'=>5000, 'hints'=>0, 'moves'=>12];
check(perfectDelivery($match,$player),'Exact 12-move solve must earn badge');
foreach ([11,13,18,19] as $moves) {
    $player['moves']=$moves;
    check(!perfectDelivery($match,$player),'Only 12 moves qualify for perfect badge');
}
$player['moves']=12; $player['hints']=1;
check(!perfectDelivery($match,$player),'Hints must disqualify perfect badge');
$player['hints']=0; $player['finished_ms']=0;
check(!perfectDelivery($match,$player),'Unfinished board cannot earn badge');
$player['finished_ms']=5000; $match['chapter']=4;
check(!perfectDelivery($match,$player),'Wrong chapter cannot earn badge');
echo "PASS: exact 12-move badge separate from the 18-move story limit.\n";

// All regular modes expire together. Neither unfinished player earns a win.
foreach ([3=>600,4=>720,6=>900,8=>1080,10=>1200] as $size=>$seconds) {
    check(durationMs($size)===$seconds*1000, 'Incorrect regular time limit');
}
foreach (['reindeer','polar_express','gingerbread'] as $mode) {
    $match = ['kind'=>'ranked','status'=>'active','mode'=>$mode,'assisted'=>0];
    $a = ['user_id'=>1,'outcome'=>'pending','finished_ms'=>0,'elapsed_ms'=>0,'moves'=>3,'hints'=>0];
    $b = ['user_id'=>2,'outcome'=>'pending','finished_ms'=>0,'elapsed_ms'=>0,'moves'=>5,'hints'=>0];
    check(rankedResult($match,[$a,$b])===null,'Match ended before the deadline');
    check(rankedResult($match,[$a,$b],true)===['winner'=>null],'Two unfinished players must draw at timeout');
    $match['status']='finished';
    check(rankedResult($match,[$a,$b],true)===null,'Timeout must not finalize twice');
}
$match = ['kind'=>'ranked','status'=>'active','mode'=>'gingerbread','assisted'=>0];
$a['finished_ms']=5000; $a['elapsed_ms']=4000;
check(rankedResult($match,[$a,$b],true)===['winner'=>1],'Completed fewest-moves run must beat an unfinished run');
check(chapters()[3][4]===180 && chapters()[4][4]===120,'Story timers changed');
echo "PASS: regular time limits, timeout draws, and unchanged story timers.\n";

// A reset uses the current limit, even when the saved round used an older timer.
foreach ([1=>0,2=>0,3=>180000,4=>120000,5=>0] as $chapter=>$limit) {
    check(durationMs(4,$chapter)===$limit,'Story reset changed its time limit');
}
check(durationMs(3,0)===600000 && durationMs(10,0)===1200000,'Practice reset must use current limits');
echo "PASS: reset durations use current limits and preserve story rules.\n";
