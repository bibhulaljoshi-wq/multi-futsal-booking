<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/booking_service.php';

$courtId = (int)($_GET['court_id'] ?? 0);
$date = trim((string)($_GET['date'] ?? date('Y-m-d')));
$hours = max(1, min(4, (int)($_GET['hours'] ?? 1)));

if ($courtId <= 0 || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
    json_response(['ok' => false, 'error' => 'Valid court_id and date (YYYY-MM-DD) are required.'], 400);
}

$slots = get_court_slots_for_date($pdo, $courtId, $date, $hours);
json_response([
    'ok' => true,
    'court_id' => $courtId,
    'date' => $date,
    'hours' => $hours,
    'slots' => $slots,
]);
