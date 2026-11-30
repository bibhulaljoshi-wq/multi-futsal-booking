<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/booking_service.php';

require_role(['customer']);

$oidRaw = $_GET['oid'] ?? $_GET['booking_id'] ?? null;
$refId = trim((string)($_GET['refId'] ?? 'ES-' . time()));
$gatewayPayload = [];

// Verify eSewa v2 Base64 JSON response if present
if (!empty($_GET['data'])) {
    $decoded = json_decode((string)base64_decode((string)$_GET['data']), true);
    if (is_array($decoded)) {
        $gatewayPayload = $decoded;
        $refId = (string)($decoded['transaction_code'] ?? $refId);
        if (($decoded['status'] ?? '') !== 'COMPLETE') {
            flash_set('error', 'eSewa payment was not completed.');
            header('Location: dashboard.php');
            exit();
        }
    }
}

if (!$oidRaw) {
    flash_set('error', 'Invalid payment callback reference.');
    header('Location: dashboard.php');
    exit();
}

$bookingIds = array_values(array_filter(array_map('intval', explode(',', (string)$oidRaw))));
$res = confirm_booking_payment($pdo, $bookingIds, current_user_id(), 'esewa', $refId, $gatewayPayload);

if ($res['ok']) {
    $msg = "Payment successful! Your futsal booking is confirmed. You earned {$res['points_earned']} Loyalty Points!";
    if (!empty($res['reward_coupon'])) {
        $msg .= " Milestone unlocked: 50% off coupon {$res['reward_coupon']} (valid 30 days)!";
    }
    flash_set('success', $msg);
} else {
    flash_set('error', $res['error']);
}

header('Location: dashboard.php');
exit();
