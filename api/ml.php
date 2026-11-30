<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/ml_bridge.php';

require_role(['owner', 'super_admin'], true);

$action = trim((string)($_GET['action'] ?? $_POST['action'] ?? 'demand'));
$role = current_role();
$userId = current_user_id();

if ($action === 'retrain' || $_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf(true);
}

$futsalId = isset($_REQUEST['futsal_id']) && $_REQUEST['futsal_id'] !== '' ? (int)$_REQUEST['futsal_id'] : null;
if ($futsalId !== null) {
    require_futsal_ownership($pdo, $futsalId, true);
} elseif ($role === 'owner') {
    // Default owner to their first futsal for demand predictions
    $fStmt = $pdo->prepare("SELECT id FROM futsals WHERE owner_id = ? ORDER BY id ASC LIMIT 1");
    $fStmt->execute([$userId]);
    $firstFid = $fStmt->fetchColumn();
    $futsalId = $firstFid ? (int)$firstFid : null;
}

if ($action === 'segments') {
    $ownerScope = ($role === 'owner' && !$futsalId) ? $userId : null;
    $res = fetch_ml_customer_segments($pdo, $ownerScope, $futsalId);
    json_response($res);
}

$targetDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_REQUEST['date'] ?? ''))
    ? (string)$_REQUEST['date']
    : date('Y-m-d', strtotime('+1 day'));
$retrain = ($action === 'retrain' || !empty($_REQUEST['retrain']));

if ($role === 'owner' && !$futsalId) {
    json_response([
        'ok' => true,
        'status' => 'insufficient_data',
        'message' => 'Register a futsal venue first to generate demand predictions.',
    ]);
}

$res = fetch_ml_demand_prediction($pdo, $futsalId, $targetDate, $retrain);
json_response($res);
