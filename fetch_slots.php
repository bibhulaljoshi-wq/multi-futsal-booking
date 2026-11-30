<?php
require_once __DIR__ . '/includes/init.php';

if (!isset($_GET['court_id']) || !isset($_GET['date'])) {
    json_response(['error' => 'Missing parameters'], 400);
}

$courtId = (int)$_GET['court_id'];
$date = trim((string)$_GET['date']);

$stmt = $pdo->prepare("
    SELECT start_time, end_time, status, expires_at
    FROM bookings
    WHERE court_id = ?
      AND booking_date = ?
      AND status IN ('paid', 'confirmed', 'pending')
      AND (status != 'pending' OR expires_at IS NULL OR expires_at > NOW())
");
$stmt->execute([$courtId, $date]);
$bookings = $stmt->fetchAll();

json_response(['bookings' => $bookings]);
