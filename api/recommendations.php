<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/recommendations.php';

$userId = current_user_id();
$overrides = [
    'lat' => $_GET['lat'] ?? null,
    'lng' => $_GET['lng'] ?? null,
    'city' => $_GET['city'] ?? null,
    'area' => $_GET['area'] ?? null,
    'date' => $_GET['date'] ?? date('Y-m-d'),
];
$limit = max(1, min(12, (int)($_GET['limit'] ?? 6)));

$recs = get_personalized_recommendations($pdo, $userId, $overrides, $limit);
foreach ($recs as &$r) {
    $r['cover_url'] = get_futsal_cover($r);
}
unset($r);

json_response([
    'ok' => true,
    'count' => count($recs),
    'recommendations' => $recs,
]);
