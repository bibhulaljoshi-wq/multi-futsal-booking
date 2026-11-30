<?php
require 'db.php';
try {
    $sql = "ALTER TABLE courts ADD COLUMN latitude DECIMAL(15, 8) DEFAULT 27.7172, ADD COLUMN longitude DECIMAL(15, 8) DEFAULT 85.3240";
    $pdo->exec($sql);
    echo "Migration successful - Added latitude and longitude to courts table.\n";
} catch(Exception $e) {
    echo "Error: " . $e->getMessage() . "\n";
}
?>
