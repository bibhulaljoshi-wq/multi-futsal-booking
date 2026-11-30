<?php
require 'db.php';
try {
    $pdo->exec("ALTER TABLE users ADD COLUMN created_by INT DEFAULT NULL");
    $pdo->exec("ALTER TABLE users ADD CONSTRAINT fk_user_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL");
    echo "Migration successful: users table now linked to admins table.";
} catch(Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>
