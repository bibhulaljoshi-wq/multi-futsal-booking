<?php
require_once __DIR__ . '/../includes/init.php';

require_login(true);
require_csrf(true);

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$action = (string)($input['action'] ?? 'add');
$userId = current_user_id();
$role = current_role();

if ($action === 'reply') {
    require_role(['owner', 'super_admin'], true);
    $reviewId = (int)($input['review_id'] ?? 0);
    $reply = trim((string)($input['reply'] ?? ''));
    if ($reviewId <= 0 || $reply === '') {
        json_response(['ok' => false, 'error' => 'Reply text is required.'], 400);
    }
    $rStmt = $pdo->prepare("SELECT r.*, f.owner_id FROM reviews r JOIN futsals f ON f.id = r.futsal_id WHERE r.id = ?");
    $rStmt->execute([$reviewId]);
    $rev = $rStmt->fetch();
    if (!$rev) {
        json_response(['ok' => false, 'error' => 'Review not found.'], 404);
    }
    if ($role === 'owner' && (int)$rev['owner_id'] !== $userId) {
        json_response(['ok' => false, 'error' => 'Unauthorized to reply to this review.'], 403);
    }
    $pdo->prepare("UPDATE reviews SET owner_reply = ?, replied_at = NOW() WHERE id = ?")->execute([$reply, $reviewId]);
    json_response(['ok' => true, 'message' => 'Reply posted successfully.']);
}

if ($role !== 'customer') {
    json_response(['ok' => false, 'error' => 'Only customer accounts can submit reviews.'], 403);
}

$futsalId = (int)($input['futsal_id'] ?? 0);
$rating = (int)($input['rating'] ?? 0);
$comment = trim((string)($input['comment'] ?? ''));

if ($futsalId <= 0 || $rating < 1 || $rating > 5 || strlen($comment) < 5) {
    json_response(['ok' => false, 'error' => 'Please select a rating (1-5) and write at least 5 characters.'], 400);
}

// Check if customer has booked this futsal before (verified booking badge if yes)
$bkStmt = $pdo->prepare("SELECT id, court_id FROM bookings WHERE user_id = ? AND futsal_id = ? AND status IN ('paid','confirmed','completed') ORDER BY booking_date DESC LIMIT 1");
$bkStmt->execute([$userId, $futsalId]);
$booking = $bkStmt->fetch();

if (!$booking) {
    json_response(['ok' => false, 'error' => 'You can submit a review after completing or paying for a booking at this futsal.'], 403);
}

$dupStmt = $pdo->prepare("SELECT id FROM reviews WHERE user_id = ? AND futsal_id = ?");
$dupStmt->execute([$userId, $futsalId]);
if ($dupStmt->fetch()) {
    $pdo->prepare("UPDATE reviews SET rating = ?, comment = ?, created_at = NOW() WHERE user_id = ? AND futsal_id = ?")
        ->execute([$rating, $comment, $userId, $futsalId]);
} else {
    $pdo->prepare("INSERT INTO reviews (futsal_id, court_id, user_id, booking_id, rating, comment) VALUES (?, ?, ?, ?, ?, ?)")
        ->execute([$futsalId, $booking['court_id'], $userId, $booking['id'], $rating, $comment]);
}

// Recompute aggregate rating & count on futsals
$agg = $pdo->prepare("SELECT COALESCE(AVG(rating), 0) AS avg_r, COUNT(*) AS cnt FROM reviews WHERE futsal_id = ?");
$agg->execute([$futsalId]);
$stats = $agg->fetch();
$pdo->prepare("UPDATE futsals SET avg_rating = ?, review_count = ? WHERE id = ?")
    ->execute([round((float)$stats['avg_r'], 2), (int)$stats['cnt'], $futsalId]);

json_response(['ok' => true, 'message' => 'Thank you! Your review has been published.', 'avg_rating' => round((float)$stats['avg_r'], 2), 'review_count' => (int)$stats['cnt']]);
