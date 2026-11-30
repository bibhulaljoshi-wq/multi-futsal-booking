<?php
require_once __DIR__ . '/../includes/init.php';

require_role(['customer'], true);
require_csrf(true);

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$futsalId = (int)($input['futsal_id'] ?? 0);
if ($futsalId <= 0) {
    json_response(['ok' => false, 'error' => 'Invalid futsal ID.'], 400);
}

$userId = current_user_id();
$chk = $pdo->prepare("SELECT id FROM favorites WHERE user_id = ? AND futsal_id = ?");
$chk->execute([$userId, $futsalId]);
$existing = $chk->fetchColumn();

if ($existing) {
    $pdo->prepare("DELETE FROM favorites WHERE id = ?")->execute([$existing]);
    json_response(['ok' => true, 'favorited' => false, 'message' => 'Removed from favorites.']);
} else {
    $pdo->prepare("INSERT INTO favorites (user_id, futsal_id) VALUES (?, ?)")->execute([$userId, $futsalId]);
    json_response(['ok' => true, 'favorited' => true, 'message' => 'Added to favorites!']);
}
