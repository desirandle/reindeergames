<?php
// Local setup: put ReindeerGames in htdocs. Run XAMPP as administrator, then start Apache and MySQL.
// The SQL setup file is in SQL_Test.
// In XAMPP Shell: mysql -u root (add -p if your account has a password).
// Run: SOURCE C:/xampp/htdocs/ReindeerGames/SQL_Test/ReindeerGames_Local_Setup.sql;
// Check: USE reindeer_preview; SHOW TABLES;
// Change the settings below to match your own MySQL account.
// Open http://localhost/ReindeerGames/login.php.
// Never commit real database passwords.
$host = '127.0.0.1';
$db_user = 'root';
$db_pass = '';
$db_name = 'reindeer_preview';
$port = 3306;

// Each page starts its own session; this file only connects to MySQL.
// Pages can show an error if the connection fails.
$conn = null;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn = new mysqli($host, $db_user, $db_pass, $db_name, $port);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception | Error $e) {
    error_log('Reindeer Games: database connection failed (code ' . $e->getCode() . ').');
    $conn = null;
}
