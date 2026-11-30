<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/booking_service.php';

require_login(true);

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $userId = current_user_id();
    $role = current_role();

    if ($role === 'super_admin') {
        $stmt = $pdo->query("SELECT b.*, f.name AS futsal_name, c.name AS court_name FROM bookings b JOIN futsals f ON f.id = b.futsal_id JOIN courts c ON c.id = b.court_id ORDER BY b.created_at DESC LIMIT 50");
        json_response(['ok' => true, 'bookings' => $stmt->fetchAll()]);
    } elseif ($role === 'owner') {
        $stmt = $pdo->prepare("SELECT b.*, f.name AS futsal_name, c.name AS court_name FROM bookings b JOIN futsals f ON f.id = b.futsal_id JOIN courts c ON c.id = b.court_id WHERE f.owner_id = ? ORDER BY b.created_at DESC LIMIT 50");
        $stmt->execute([$userId]);
        json_response(['ok' => true, 'bookings' => $stmt->fetchAll()]);
    } else {
        $stmt = $pdo->prepare("SELECT b.*, f.name AS futsal_name, c.name AS court_name FROM bookings b JOIN futsals f ON f.id = b.futsal_id JOIN courts c ON c.id = b.court_id WHERE b.user_id = ? ORDER BY b.booking_date DESC, b.start_time DESC");
        $stmt->execute([$userId]);
        json_response(['ok' => true, 'bookings' => $stmt->fetchAll()]);
    }
}

require_csrf(true);
$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = (string)($input['action'] ?? 'create');

if ($action === 'cancel') {
    $bookingId = (int)($input['booking_id'] ?? 0);
    $reason = trim((string)($input['reason'] ?? ''));
    $res = cancel_booking_with_policy($pdo, $bookingId, current_user_id(), current_role() ?? 'customer', $reason);
    json_response($res, $res['ok'] ? 200 : 400);
}

if (current_role() !== 'customer') {
    json_response(['ok' => false, 'error' => 'Please sign in with a customer account to book a court.'], 403);
}

$courtId = (int)($input['court_id'] ?? 0);
$date = trim((string)($input['booking_date'] ?? ''));
$startTime = trim((string)($input['start_time'] ?? ''));
$hours = max(1, min(4, (int)($input['hours'] ?? 1)));
$couponCode = trim((string)($input['coupon_code'] ?? ''));

$res = create_fcfs_booking($pdo, current_user_id(), $courtId, $date, $startTime, $hours, $couponCode);
json_response($res, $res['ok'] ? 201 : 409);
