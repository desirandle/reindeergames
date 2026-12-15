-- Local database setup. Run through the MySQL command line in XAMPP.
-- IF NOT EXISTS keeps existing tables and accounts; it does not upgrade old columns.
-- InnoDB supports foreign keys and transactions for related game updates.

-- 1. Database and player accounts. UTF-8 also supports holiday symbols.
CREATE DATABASE IF NOT EXISTS reindeer_preview CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE reindeer_preview;

-- Unique usernames and emails prevent duplicate accounts.
CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(32) NOT NULL UNIQUE,
    email VARCHAR(254) NOT NULL UNIQUE,
    -- Store the salted password hash, not the original password.
    password_hash VARCHAR(255) NOT NULL,
    -- Overall ranked wins and matches, across all board sizes.
    wins INT NOT NULL DEFAULT 0,
    speed_wins INT NOT NULL DEFAULT 0,
    moves_wins INT NOT NULL DEFAULT 0,
    games_played INT NOT NULL DEFAULT 0,
    -- Kept from the original account schema; current Gold uses live rankings.
    champion_theme TINYINT NOT NULL DEFAULT 0
    ) ENGINE=InnoDB;

-- 2. Story progress. Chapter 1 is unlocked at registration; 6 means finished.
-- The two-column key prevents unlocking the same chapter twice.
CREATE TABLE IF NOT EXISTS user_story (
    user_id INT NOT NULL,
    chapter INT NOT NULL,
    PRIMARY KEY (user_id, chapter),
    FOREIGN KEY (user_id) REFERENCES users(id)
    ) ENGINE=InnoDB;

-- 3. Totals per player and board size. Actual rankings use completed match records.
CREATE TABLE IF NOT EXISTS user_board_stats (
    user_id INT NOT NULL,
    grid_size TINYINT UNSIGNED NOT NULL,
    wins INT NOT NULL DEFAULT 0,
    speed_wins INT NOT NULL DEFAULT 0,
    moves_wins INT NOT NULL DEFAULT 0,
    games_played INT NOT NULL DEFAULT 0,
    PRIMARY KEY (user_id, grid_size),
    -- Index the board size and win totals for quicker lookups.
    INDEX board_rank (grid_size, wins),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB;

-- 4. Match setup and the shared starting board.
-- Both ranked players use the same settings, picture and starting puzzle.
CREATE TABLE IF NOT EXISTS puzzle_matches (
    id INT AUTO_INCREMENT PRIMARY KEY,
    kind ENUM('practice','ranked','story') NOT NULL,
    mode VARCHAR(24) NOT NULL,
    grid_size TINYINT UNSIGNED NOT NULL,
    -- Normal is used for regular play; story and older records retain difficulty.
    difficulty VARCHAR(10) NOT NULL,
    assisted TINYINT NOT NULL,
    chapter TINYINT NOT NULL DEFAULT 0,
    picture VARCHAR(32) NOT NULL,
    -- JSON arrays store the board and its known solution route.
    start_board TEXT NOT NULL,
    solution_path TEXT NOT NULL,
    status ENUM('waiting','active','finished','cancelled') NOT NULL,
    -- Store server times in milliseconds to compare close finishes.
    created_ms BIGINT NOT NULL,
    started_ms BIGINT NOT NULL DEFAULT 0,
    deadline_ms BIGINT NOT NULL DEFAULT 0,
    winner_id INT NULL,
    -- Find waiting opponents with the same rules quickly.
    INDEX queue_lookup (kind, status, mode, grid_size, difficulty, assisted),
    FOREIGN KEY (winner_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB;

-- 5. Player state and results. The server owns the board and counters.
-- One row per player per match keeps duplicate results from creating extra rows.
CREATE TABLE IF NOT EXISTS puzzle_players (
    match_id INT NOT NULL,
    user_id INT NOT NULL,
    board TEXT NOT NULL,
    -- Recovery helps with hints; move history is replayed to verify a solve.
    recovery TEXT NOT NULL,
    move_history TEXT NOT NULL,
    moves INT NOT NULL DEFAULT 0,
    hints INT NOT NULL DEFAULT 0,
    -- Revision changes after accepted actions so old requests can be rejected.
    revision INT NOT NULL DEFAULT 0,
    finished_ms BIGINT NOT NULL DEFAULT 0,
    elapsed_ms BIGINT NOT NULL DEFAULT 0,
    outcome ENUM('pending','win','loss','draw','complete','failed','abandoned') NOT NULL DEFAULT 'pending',
    PRIMARY KEY (match_id, user_id),
    -- Find a player's saved rounds; delete match rows with their parent match.
    INDEX player_history (user_id, match_id),
    FOREIGN KEY (match_id) REFERENCES puzzle_matches(id) ON DELETE CASCADE,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;

-- 6. Earned magic and saved theme choice. PHP enforces the five-point limit.
CREATE TABLE IF NOT EXISTS player_progress (
    user_id INT PRIMARY KEY,
    magic INT NOT NULL DEFAULT 0,
    -- Original column name retained to avoid a schema migration.
    -- Saved theme: 0 dark, 1 red, 2 light, 3 gold.
    red_theme TINYINT NOT NULL DEFAULT 0,
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
-- 7. Permanent badges. The combined key prevents awarding a badge twice.
CREATE TABLE IF NOT EXISTS user_rewards (
    user_id INT NOT NULL,
    badge VARCHAR(40) NOT NULL,
    PRIMARY KEY (user_id, badge),
    FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB;
