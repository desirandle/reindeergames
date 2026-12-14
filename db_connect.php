<?php
// Local setup: put ReindeerGames in htdocs and start Apache and MySQL.
// Save ReindeerGames_Local_Setup.sql in C:/xampp/.
// In XAMPP Shell: mysql -u root (add -p if your account has a password).
// Run: SOURCE C:/xampp/ReindeerGames_Local_Setup.sql;
// Check: USE reindeer_preview; SHOW TABLES;
// Change the settings below to match your own MySQL account.
// Open http://localhost/ReindeerGames/login.php.
// Never commit real database passwords.
$host = '127.0.0.1';
$db_user = 'root';
$db_pass = '';
$db_name = 'reindeer_preview';
$port = 3306;

// Connect to MySQL. Pages can show an error if the connection fails.
$conn = null;
try {
    mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
    $conn = new mysqli($host, $db_user, $db_pass, $db_name, $port);
    $conn->set_charset('utf8mb4');
} catch (mysqli_sql_exception | Error $e) {
    error_log('Reindeer Games: database connection failed.');
    $conn = null;
}
