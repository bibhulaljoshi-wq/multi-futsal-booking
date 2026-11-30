<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

$courtId = (int)($_GET['id'] ?? 0);
if ($courtId <= 0) {
    header('Location: explore.php');
    exit();
}

$stmt = $pdo->prepare("
    SELECT c.*, f.name AS futsal_name, f.id AS parent_futsal_id, fl.area, fl.city, fl.address_line
    FROM courts c
    JOIN futsals f ON f.id = c.futsal_id
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    WHERE c.id = ?
");
$stmt->execute([$courtId]);
$court = $stmt->fetch();

if (!$court) {
    header('Location: explore.php');
    exit();
}

$images = !empty($court['images']) ? json_decode($court['images'], true) : [];
if (!is_array($images) || empty($images)) {
    $images = ['assets/images/fallback-futsal.jpg'];
}

render_head($court['name']);
render_navbar('explore');
?>
<main class="container" style="padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <a href="futsal_details.php?id=<?= (int)$court['parent_futsal_id'] ?>" class="text-muted" style="font-size:0.9rem;"><i class="fa-solid fa-arrow-left"></i> <?= e($court['futsal_name']) ?></a>
            <h1 style="margin-top:0.25rem;"><?= e($court['name']) ?></h1>
            <p class="text-muted"><?= e($court['area']) ?>, <?= e($court['city']) ?> &bull; <?= e($court['court_type']) ?> &bull; <?= e($court['surface_type']) ?></p>
        </div>
        <a href="book.php?futsal_id=<?= (int)$court['parent_futsal_id'] ?>&court_id=<?= (int)$court['id'] ?>" class="btn btn-primary">Book This Court</a>
    </div>

    <div class="surface-card" style="margin-bottom:1.5rem;">
        <div class="grid grid-3" style="margin-bottom:1rem;">
            <div><strong>Base Rate:</strong> Rs. <?= number_format((float)$court['base_rate'], 2) ?> / hr</div>
            <div><strong>Capacity:</strong> <?= (int)$court['capacity'] ?> Players</div>
            <div><strong>Environment:</strong> <?= (int)$court['is_indoor'] ? 'Indoor Covered' : 'Outdoor Turf' ?></div>
        </div>
        <?php if (!empty($court['description'])): ?>
            <p class="text-muted"><?= nl2br(e($court['description'])) ?></p>
        <?php endif; ?>
    </div>

    <div class="surface-card">
        <h3 style="margin-bottom:1rem;">Court Photos</h3>
        <div class="gallery-grid">
            <?php foreach ($images as $img): ?>
                <img src="<?= e($img) ?>" alt="<?= e($court['name']) ?>" class="gallery-img" onerror="this.src='assets/images/fallback-futsal.jpg'">
            <?php endforeach; ?>
        </div>
    </div>
</main>
<?php render_footer(); ?>
