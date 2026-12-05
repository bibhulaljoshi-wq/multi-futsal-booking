<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/ml_bridge.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

$futsals = $pdo->query("SELECT id, name FROM futsals WHERE verification_status = 'approved' ORDER BY name ASC")->fetchAll();
$selectedFutsalId = isset($_REQUEST['futsal_id']) && is_numeric($_REQUEST['futsal_id']) && (int)$_REQUEST['futsal_id'] > 0
    ? (int)$_REQUEST['futsal_id']
    : null;
$targetDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_REQUEST['date'] ?? ''))
    ? (string)$_REQUEST['date']
    : date('Y-m-d', strtotime('+1 day'));

$doRetrain = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'retrain') {
    require_csrf();
    $doRetrain = true;
}

$venuePerf = $pdo->query("
    SELECT f.id, f.name, fl.area, fl.city, f.avg_rating,
           COUNT(DISTINCT c.id) AS court_count,
           COUNT(DISTINCT CASE WHEN b.status IN ('paid','confirmed','completed') THEN b.id END) AS paid_count,
           COUNT(DISTINCT CASE WHEN b.status IN ('cancelled','expired') THEN b.id END) AS lost_count,
           COALESCE(SUM(CASE WHEN b.status IN ('paid','confirmed','completed') THEN b.total_amount ELSE 0 END), 0) AS revenue
    FROM futsals f
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    LEFT JOIN courts c ON c.futsal_id = f.id
    LEFT JOIN bookings b ON b.futsal_id = f.id
    GROUP BY f.id
    ORDER BY revenue DESC, f.name ASC
")->fetchAll();

$demandPrediction = fetch_ml_demand_prediction($pdo, $selectedFutsalId, $targetDate, $doRetrain);
if ($doRetrain && ($demandPrediction['status'] ?? '') === 'predicted') {
    flash_set('success', "Random Forest model retrained ({$demandPrediction['model_version']}).");
}

$segmentsRes = fetch_ml_customer_segments($pdo, null, $selectedFutsalId);

render_head('Platform ML & Revenue Reports', '../', false, true);
render_navbar('admin_analytics', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Platform ML &amp; Revenue Analytics</h1>
            <p class="text-muted">Multi-futsal financial performance, Random Forest demand forecasts, and K-Means customer segments.</p>
        </div>
        <form method="GET" style="display:flex; gap:0.5rem; flex-wrap:wrap; align-items:center;">
            <select name="futsal_id" class="form-control" style="width:auto;" onchange="this.form.submit()">
                <option value="">Global (All Futsals)</option>
                <?php foreach ($futsals as $f): ?>
                    <option value="<?= (int)$f['id'] ?>" <?= $selectedFutsalId === (int)$f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="date" name="date" class="form-control" style="width:auto;" value="<?= e($targetDate) ?>" onchange="this.form.submit()">
        </form>
    </div>

    <?php render_flash_messages(); ?>

    <!-- 1. Multi-Futsal Performance Table -->
    <div class="surface-card" style="margin-bottom:2rem;">
        <h3 style="margin-bottom:1rem;">Multi-Futsal Revenue &amp; Booking Breakdown</h3>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr><th>Futsal Venue</th><th>Location</th><th>Courts</th><th>Paid Bookings</th><th>Cancelled / Expired</th><th>Rating</th><th>Revenue</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($venuePerf as $vp): ?>
                        <tr>
                            <td><strong><?= e($vp['name']) ?></strong></td>
                            <td><?= e($vp['area']) ?>, <?= e($vp['city']) ?></td>
                            <td><?= (int)$vp['court_count'] ?></td>
                            <td><span class="badge badge-success"><?= (int)$vp['paid_count'] ?></span></td>
                            <td><?= (int)$vp['lost_count'] ?></td>
                            <td><span class="rating-pill"><i class="fa-solid fa-star"></i> <?= number_format((float)$vp['avg_rating'], 1) ?></span></td>
                            <td><strong>Rs. <?= number_format((float)$vp['revenue'], 2) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </div>

    <!-- 2. Random Forest Demand Forecast -->
    <div class="surface-card" style="margin-bottom:2rem;">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:1rem; margin-bottom:1rem;">
            <div>
                <h2><i class="fa-solid fa-brain text-success"></i> Random Forest Demand Prediction</h2>
                <p class="text-muted" style="font-size:0.9rem;">
                    Scope: <strong><?= $selectedFutsalId ? 'Futsal #' . $selectedFutsalId : 'Platform-Wide' ?></strong> &bull;
                    Date: <strong><?= date('M j, Y', strtotime($targetDate)) ?></strong>
                    <?php if (!empty($demandPrediction['model_version'])): ?>
                        &bull; Model <code><?= e($demandPrediction['model_version']) ?></code>
                        &bull; MAE <?= $demandPrediction['mae_score'] ?> &bull; R&sup2; <?= $demandPrediction['r2_score'] ?>
                        &bull; <span class="badge badge-neutral"><?= e($demandPrediction['transport'] ?? 'python') ?></span>
                    <?php endif; ?>
                </p>
            </div>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="retrain">
                <input type="hidden" name="futsal_id" value="<?= (int)($selectedFutsalId ?? 0) ?>">
                <input type="hidden" name="date" value="<?= e($targetDate) ?>">
                <button type="submit" class="btn btn-secondary btn-sm"><i class="fa-solid fa-rotate"></i> Retrain RF Model</button>
            </form>
        </div>

        <?php if (($demandPrediction['status'] ?? '') !== 'predicted'): ?>
            <div class="alert alert-warning" style="margin-bottom:0;">
                <i class="fa-solid fa-circle-info"></i>
                <span><?= e($demandPrediction['message'] ?? 'Insufficient booking history to train model for this selection.') ?></span>
            </div>
        <?php else: ?>
            <div style="display:flex; gap:1.5rem; flex-wrap:wrap; margin-bottom:1rem;">
                <div><span class="text-muted">Expected Bookings:</span> <strong><?= number_format((float)$demandPrediction['total_expected_bookings'], 1) ?></strong></div>
                <div><span class="text-muted">Peak Hours:</span> <strong class="text-success"><?= e(implode(', ', $demandPrediction['peak_hours'])) ?></strong></div>
                <div><span class="text-muted">Low Hours:</span> <strong><?= e(implode(', ', $demandPrediction['low_demand_hours'])) ?></strong></div>
            </div>
            <canvas id="adminRfChart" height="105"></canvas>
        <?php endif; ?>
    </div>

    <!-- 3. K-Means Customer Segmentation -->
    <div class="surface-card">
        <div style="margin-bottom:1rem;">
            <h2><i class="fa-solid fa-users-viewfinder text-success"></i> Platform K-Means Customer Segmentation</h2>
            <p class="text-muted" style="font-size:0.9rem;">Behavioral clustering across customer frequency, average booking value, playing hour, weekend preference, and cancellation history.</p>
        </div>

        <?php if (!empty($segmentsRes['dataset_note'])): ?>
            <div class="alert <?= !empty($segmentsRes['small_dataset_warning']) ? 'alert-warning' : 'alert-success' ?>">
                <i class="fa-solid fa-circle-info"></i>
                <span><?= e($segmentsRes['dataset_note']) ?></span>
            </div>
        <?php endif; ?>

        <?php if (($segmentsRes['status'] ?? '') === 'clustered' && !empty($segmentsRes['customers'])): ?>
            <div class="grid grid-3" style="align-items:start;">
                <div><canvas id="adminKmeansChart" height="220"></canvas></div>
                <div class="col-span-2">
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr><th>Customer</th><th>Segment</th><th>Bookings</th><th>Avg Spend</th><th>Hour</th><th>Weekend %</th><th>Cancel %</th><th>Top Area</th></tr>
                            </thead>
                            <tbody>
                                <?php foreach ($segmentsRes['customers'] as $c): ?>
                                    <tr>
                                        <td><a href="user_profile.php?id=<?= (int)$c['user_id'] ?>"><strong><?= e($c['customer_name']) ?></strong></a></td>
                                        <td><span class="badge badge-success"><?= e($c['segment_name']) ?></span></td>
                                        <td><?= (int)$c['booking_frequency'] ?></td>
                                        <td>Rs. <?= number_format((float)$c['avg_booking_price'], 0) ?></td>
                                        <td><?= sprintf('%02d:00', (int)$c['preferred_hour']) ?></td>
                                        <td><?= round((float)$c['weekend_ratio'] * 100) ?>%</td>
                                        <td><?= round((float)$c['cancellation_rate'] * 100) ?>%</td>
                                        <td><?= e($c['preferred_location']) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php else: ?>
            <p class="text-muted">No customer bookings available in this scope for K-Means segmentation.</p>
        <?php endif; ?>
    </div>
</main>

<script>
<?php if (($demandPrediction['status'] ?? '') === 'predicted'): ?>
new Chart(document.getElementById('adminRfChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($demandPrediction['hourly_summary'], 'label')) ?>,
        datasets: [{
            label: 'Expected Hourly Bookings',
            data: <?= json_encode(array_column($demandPrediction['hourly_summary'], 'expected_bookings')) ?>,
            backgroundColor: '#76543D',
            borderRadius: 5
        }]
    },
    options: { responsive: true, scales: { y: { beginAtZero: true } } }
});
<?php endif; ?>

<?php if (($segmentsRes['status'] ?? '') === 'clustered' && !empty($segmentsRes['segment_counts'])): ?>
new Chart(document.getElementById('adminKmeansChart'), {
    type: 'doughnut',
    data: {
        labels: <?= json_encode(array_keys($segmentsRes['segment_counts'])) ?>,
        datasets: [{
            data: <?= json_encode(array_values($segmentsRes['segment_counts'])) ?>,
            backgroundColor: ['#76543D', '#D99A42', '#39865A', '#C4B3A0', '#D9534F']
        }]
    },
    options: { responsive: true }
});
<?php endif; ?>
</script>
<?php render_footer('../'); ?>
