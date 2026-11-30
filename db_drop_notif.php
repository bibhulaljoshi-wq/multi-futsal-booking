<?php
require 'db.php';
try {
    $pdo->exec("DROP TABLE IF EXISTS notifications");
    echo "Notifications table dropped successfully.";
} catch(Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>
