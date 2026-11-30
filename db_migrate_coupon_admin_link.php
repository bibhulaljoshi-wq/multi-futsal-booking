<?php
require 'db.php';
try {
    $pdo->exec("ALTER TABLE coupons ADD COLUMN created_by INT DEFAULT NULL");
    $pdo->exec("ALTER TABLE coupons ADD CONSTRAINT fk_coupon_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL");
    echo "Migration successful: coupons table now linked to admins table.";
} catch(Exception $e) {
    echo "Error: " . $e->getMessage();
}
?>
