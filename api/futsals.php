<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/futsal_repository.php';

$futsals = fetch_approved_futsals($pdo, $_GET);
foreach ($futsals as &$f) {
    $f['cover_url'] = get_futsal_cover($f);
    $f['gallery'] = get_futsal_gallery($f);
}
unset($f);

json_response([
    'ok' => true,
    'count' => count($futsals),
    'futsals' => $futsals,
]);
