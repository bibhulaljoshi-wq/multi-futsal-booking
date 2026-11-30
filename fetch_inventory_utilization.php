<?php
require_once __DIR__ . '/includes/init.php';

if (!isset($_GET['date']) || !isset($_GET['start_time'])) {
    json_response(['surge_multiplier' => 1.0, 'surge_percentage' => 0]);
}

$date = trim((string)$_GET['date']);
$startTime = trim((string)$_GET['start_time']);
$futsalId = isset($_GET['futsal_id']) ? (int)$_GET['futsal_id'] : 0;

if ($futsalId > 0) {
    $cStmt = $pdo->prepare("SELECT COUNT(*) FROM courts WHERE futsal_id = ? AND status = 'active'");
    $cStmt->execute([$futsalId]);
    $totalCourts = (int)$cStmt->fetchColumn();
} else {
    $totalCourts = (int)$pdo->query("SELECT COUNT(*) FROM courts WHERE status = 'active'")->fetchColumn();
}

if ($totalCourts === 0) {
    json_response(['surge_multiplier' => 1.0, 'surge_percentage' => 0]);
}

$sql = "
    SELECT COUNT(DISTINCT court_id)
    FROM bookings
    WHERE booking_date = ?
      AND start_time <= ?
      AND end_time > ?
      AND (status IN ('paid','confirmed') OR (status = 'pending' AND (expires_at IS NULL OR expires_at > NOW())))
";
$params = [$date, $startTime, $startTime];
if ($futsalId > 0) {
    $sql .= " AND futsal_id = ?";
    $params[] = $futsalId;
}
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bookedCourts = (int)$stmt->fetchColumn();

$maxSurge = 0.30;
$utilRate = $bookedCourts / $totalCourts;
$surgeMult = 1.0 + ($utilRate * $maxSurge);

json_response([
    'surge_multiplier' => round($surgeMult, 2),
    'surge_percentage' => (int)round($utilRate * $maxSurge * 100),
    'booked_courts' => $bookedCourts,
    'total_courts' => $totalCourts,
]);
