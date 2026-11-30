<?php
date_default_timezone_set('Asia/Kathmandu');
require_once __DIR__ . '/includes/env.php';

$host = env('DB_HOST', 'localhost');
$dbname = env('DB_NAME', 'futsal_db');
$user = env('DB_USER', 'root');
$pass = env('DB_PASS', '');

try {
    $pdo = new PDO("mysql:host=$host;dbname=$dbname;charset=utf8mb4", $user, $pass);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
    $pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);
    $pdo->exec("SET time_zone = '+05:45'");
} catch (PDOException $e) {
    die("<h3>Database Connection Failed!</h3><p>Please make sure MySQL is running and database <code>futsal_db</code> exists.</p><p>Error: " . htmlspecialchars($e->getMessage()) . "</p>");
}
