<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/futsal_repository.php';
require_once __DIR__ . '/includes/layout.php';

$allFutsals = fetch_approved_futsals($pdo, ['sort' => 'featured']);
$idsParam = trim((string)($_GET['ids'] ?? ''));
$selectedIds = array_values(array_filter(array_map('intval', explode(',', $idsParam))));

if (empty($selectedIds)) {
    $selectedIds = array_map(fn($f) => (int)$f['id'], array_slice($allFutsals, 0, 3));
}
$selectedIds = array_slice($selectedIds, 0, 4);

$compared = array_values(array_filter($allFutsals, fn($f) => in_array((int)$f['id'], $selectedIds, true)));

render_head('Compare Futsals');
render_navbar('compare');
?>
<main class="container" style="padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <h1>Compare Futsal Venues</h1>
            <p class="text-muted">Compare prices, facilities, surface types, ratings, and cancellation policies side-by-side.</p>
        </div>
        <a href="explore.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-compass"></i> Pick More From Explore</a>
    </div>

    <form method="GET" class="surface-card" style="margin-bottom:1.5rem;">
        <label style="font-weight:700; display:block; margin-bottom:0.6rem;">Select up to 4 futsals to compare:</label>
        <div style="display:flex; gap:0.75rem; flex-wrap:wrap;">
            <?php foreach ($allFutsals as $f): ?>
                <label class="chip" style="padding:0.45rem 0.75rem; cursor:pointer; font-size:0.86rem;">
                    <input type="checkbox" class="cmp-check" value="<?= (int)$f['id'] ?>" <?= in_array((int)$f['id'], $selectedIds, true) ? 'checked' : '' ?>>
                    <span><?= e($f['name']) ?> (<?= e($f['area']) ?>)</span>
                </label>
            <?php endforeach; ?>
        </div>
        <button type="button" class="btn btn-primary btn-sm" style="margin-top:0.85rem;" onclick="applyCompareSelection()">Update Comparison</button>
    </form>

    <?php if (count($compared) >= 2): ?>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Feature</th>
                        <?php foreach ($compared as $f): ?>
                            <th>
                                <a href="futsal_details.php?id=<?= (int)$f['id'] ?>" style="font-size:1rem;"><?= e($f['name']) ?></a>
                                <div class="text-muted" style="font-weight:500; text-transform:none;"><?= e($f['area']) ?>, <?= e($f['city']) ?></div>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                    <tr>
                        <td><strong>Preview</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td><img src="<?= e(get_futsal_cover($f)) ?>" alt="<?= e($f['name']) ?>" style="width:180px;height:105px;object-fit:cover;border-radius:8px;" onerror="this.src='assets/images/fallback-futsal.jpg'"></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Hourly Price Range</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td><strong style="color:var(--primary);">Rs. <?= number_format($f['min_price'], 0) ?> – <?= number_format($f['max_price'], 0) ?></strong> / hr</td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Available Courts</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td><?= (int)$f['court_count'] ?> Active Court(s)</td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Rating</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td><span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$f['review_count'] > 0 ? number_format($f['avg_rating'], 1) . " ({$f['review_count']})" : 'New Venue' ?></span></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Surface Type</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td><?= e($f['surface_type']) ?></td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Facilities</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td>
                                <div class="chip-row">
                                    <?php foreach ($f['facilities_list'] as $fac): ?>
                                        <span class="chip"><?= e($fac) ?></span>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Cancellation Policy</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td><?= (int)$f['cancellation_policy_hours'] ?>h prior &bull; <?= (float)$f['refund_percentage'] ?>% refund</td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Distance From You</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td class="cmp-dist" data-lat="<?= e((string)$f['latitude']) ?>" data-lng="<?= e((string)$f['longitude']) ?>">—</td>
                        <?php endforeach; ?>
                    </tr>
                    <tr>
                        <td><strong>Action</strong></td>
                        <?php foreach ($compared as $f): ?>
                            <td><a href="book.php?futsal_id=<?= (int)$f['id'] ?>" class="btn btn-primary btn-sm">Book Court</a></td>
                        <?php endforeach; ?>
                    </tr>
                </tbody>
            </table>
        </div>
    <?php else: ?>
        <div class="surface-card"><p class="text-muted">Select at least two futsals to compare side-by-side.</p></div>
    <?php endif; ?>
</main>
<script src="assets/js/location.js"></script>
<script>
function applyCompareSelection() {
    const checked = Array.from(document.querySelectorAll('.cmp-check:checked')).map(el => el.value).slice(0, 4);
    if (checked.length < 2) {
        alert('Please select at least 2 futsals.');
        return;
    }
    localStorage.setItem('futsalpro_compare_ids', JSON.stringify(checked.map(Number)));
    window.location.href = 'compare.php?ids=' + checked.join(',');
}
if (window.USER_COORDS) {
    document.querySelectorAll('.cmp-dist').forEach(td => {
        const d = haversineKm(window.USER_COORDS.lat, window.USER_COORDS.lng, Number(td.dataset.lat), Number(td.dataset.lng));
        td.innerHTML = `<strong>${d} km</strong>`;
    });
}
</script>
<?php render_footer(); ?>
