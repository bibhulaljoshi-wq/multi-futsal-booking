<?php
require_once __DIR__ . '/includes/init.php';

$bookingId = (int)($_GET['booking_id'] ?? 0);
if ($bookingId > 0) {
    $pdo->prepare("UPDATE payments SET status = 'failed' WHERE booking_id = ? AND status = 'pending'")
        ->execute([$bookingId]);
}

flash_set('error', 'Payment was cancelled or failed. Your pending hold remains until its expiration time, or you can retry from your dashboard.');
header('Location: dashboard.php');
exit();
