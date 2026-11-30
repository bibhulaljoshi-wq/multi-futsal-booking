<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['owner']);
$ownerId = current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $reviewId = (int)($_POST['review_id'] ?? 0);
    $reply = trim((string)($_POST['owner_reply'] ?? ''));

    if ($reviewId <= 0 || $reply === '') {
        flash_set('error', 'Reply text cannot be empty.');
    } else {
        $chk = $pdo->prepare("SELECT r.id FROM reviews r JOIN futsals f ON f.id = r.futsal_id WHERE r.id = ? AND f.owner_id = ?");
        $chk->execute([$reviewId, $ownerId]);
        if (!$chk->fetch()) {
            flash_set('error', 'Review not found or unauthorized.');
        } else {
            $pdo->prepare("UPDATE reviews SET owner_reply = ?, replied_at = NOW() WHERE id = ?")
                ->execute([$reply, $reviewId]);
            flash_set('success', 'Owner reply published!');
        }
    }
    header('Location: reviews.php');
    exit();
}

$fStmt = $pdo->prepare("SELECT id, name, avg_rating, review_count FROM futsals WHERE owner_id = ? ORDER BY name ASC");
$fStmt->execute([$ownerId]);
$myFutsals = $fStmt->fetchAll();

$rStmt = $pdo->prepare("
    SELECT r.*, u.name AS customer_name, f.name AS futsal_name, c.name AS court_name
    FROM reviews r
    JOIN futsals f ON f.id = r.futsal_id
    JOIN users u ON u.id = r.user_id
    LEFT JOIN courts c ON c.id = r.court_id
    WHERE f.owner_id = ?
    ORDER BY r.created_at DESC
");
$rStmt->execute([$ownerId]);
$reviews = $rStmt->fetchAll();

render_head('Customer Reviews', '../');
render_navbar('owner_reviews', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Customer Reviews &amp; Ratings</h1>
            <p class="text-muted">Respond to verified customer reviews across your futsal businesses.</p>
        </div>
        <a href="index.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Owner Dashboard</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="kpi-grid">
        <?php foreach ($myFutsals as $f): ?>
            <div class="kpi-card">
                <div class="kpi-icon"><i class="fa-solid fa-star"></i></div>
                <div>
                    <div class="kpi-label"><?= e($f['name']) ?></div>
                    <div class="kpi-value"><?= number_format((float)$f['avg_rating'], 1) ?> / 5.0</div>
                    <small class="text-muted"><?= (int)$f['review_count'] ?> verified review(s)</small>
                </div>
            </div>
        <?php endforeach; ?>
    </div>

    <div class="surface-card">
        <h3 style="margin-bottom:1rem;">All Customer Reviews (<?= count($reviews) ?>)</h3>
        <?php if (empty($reviews)): ?>
            <p class="text-muted">No customer reviews yet. Verified players can review your futsal after paid bookings.</p>
        <?php else: ?>
            <div style="display:flex; flex-direction:column; gap:1rem;">
                <?php foreach ($reviews as $rev): ?>
                    <div style="border:1px solid var(--border); border-radius:var(--radius-sm); padding:1rem; background:var(--background);">
                        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.5rem;">
                            <div>
                                <strong><?= e($rev['customer_name']) ?></strong>
                                <span class="text-muted" style="font-size:0.86rem;"> &bull; <?= e($rev['futsal_name']) ?> <?= $rev['court_name'] ? '(' . e($rev['court_name']) . ')' : '' ?></span>
                            </div>
                            <div style="display:flex; align-items:center; gap:0.65rem;">
                                <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$rev['rating'] ?>/5</span>
                                <small class="text-muted"><?= date('M j, Y', strtotime($rev['created_at'])) ?></small>
                            </div>
                        </div>

                        <p style="margin:0.65rem 0;"><?= e($rev['comment']) ?></p>

                        <form method="POST" style="display:flex; gap:0.5rem; flex-wrap:wrap; margin-top:0.5rem;">
                            <?= csrf_field() ?>
                            <input type="hidden" name="review_id" value="<?= (int)$rev['id'] ?>">
                            <input type="text" name="owner_reply" class="form-control" style="flex:1; min-width:240px;"
                                   value="<?= e($rev['owner_reply'] ?? '') ?>"
                                   placeholder="Write an official owner response...">
                            <button type="submit" class="btn btn-primary btn-sm">
                                <?= !empty($rev['owner_reply']) ? 'Update Reply' : 'Post Reply' ?>
                            </button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
</main>
<?php render_footer('../'); ?>
