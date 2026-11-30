<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/ml_bridge.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['owner']);
$ownerId = current_user_id();

$fStmt = $pdo->prepare("SELECT id, name FROM futsals WHERE owner_id = ? ORDER BY id ASC");
$fStmt->execute([$ownerId]);
$myFutsals = $fStmt->fetchAll();

$selectedFutsalId = isset($_REQUEST['futsal_id']) && is_numeric($_REQUEST['futsal_id'])
    ? (int)$_REQUEST['futsal_id']
    : (!empty($myFutsals) ? (int)$myFutsals[0]['id'] : 0);

if ($selectedFutsalId > 0) {
    require_futsal_ownership($pdo, $selectedFutsalId);
}

$targetDate = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($_REQUEST['date'] ?? ''))
    ? (string)$_REQUEST['date']
    : date('Y-m-d', strtotime('+1 day'));

$doRetrain = false;
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'retrain') {
    require_csrf();
    $doRetrain = true;
}

// Historical Hourly Bookings for selected futsal (or all owner futsals)
$histHours = [];
$histDates = [];
if ($selectedFutsalId > 0) {
    $hhStmt = $pdo->prepare("
        SELECT HOUR(start_time) AS hr, COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS rev
        FROM bookings
        WHERE futsal_id = ? AND status IN ('paid','confirmed','completed')
        GROUP BY HOUR(start_time)
        ORDER BY hr ASC
    ");
    $hhStmt->execute([$selectedFutsalId]);
    $histHours = $hhStmt->fetchAll();

    $hdStmt = $pdo->prepare("
        SELECT booking_date, COUNT(*) AS cnt, COALESCE(SUM(total_amount),0) AS rev
        FROM bookings
        WHERE futsal_id = ? AND status IN ('paid','confirmed','completed')
        GROUP BY booking_date
        ORDER BY booking_date DESC
        LIMIT 14
    ");
    $hdStmt->execute([$selectedFutsalId]);
    $histDates = array_reverse($hdStmt->fetchAll());
}

$demandPrediction = $selectedFutsalId > 0
    ? fetch_ml_demand_prediction($pdo, $selectedFutsalId, $targetDate, $doRetrain)
    : ['ok' => true, 'status' => 'insufficient_data', 'message' => 'Register a futsal first.'];

if ($doRetrain && ($demandPrediction['status'] ?? '') === 'predicted') {
    flash_set('success', "Random Forest model retrained cleanly ({$demandPrediction['model_version']}).");
}

// K-Means Customer Segmentation strictly scoped to selected owner's futsal / owner account
$segmentsRes = fetch_ml_customer_segments($pdo, $ownerId, $selectedFutsalId > 0 ? $selectedFutsalId : null);

render_head('AI Demand & Customer Analytics', '../', false, true);
render_navbar('owner_analytics', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>AI Business Analytics &amp; ML Forecasting</h1>
            <p class="text-muted">Random Forest demand predictions &amp; K-Means customer behavioral segments powered by Python &amp; Scikit-learn.</p>
        </div>
        <form method="GET" style="display:flex; gap:0.5rem; flex-wrap:wrap; align-items:center;">
            <select name="futsal_id" class="form-control" style="width:auto;" onchange="this.form.submit()">
                <?php foreach ($myFutsals as $f): ?>
                    <option value="<?= (int)$f['id'] ?>" <?= $selectedFutsalId === (int)$f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?></option>
                <?php endforeach; ?>
            </select>
            <input type="date" name="date" class="form-control" style="width:auto;" value="<?= e($targetDate) ?>" onchange="this.form.submit()">
        </form>
    </div>

    <?php render_flash_messages(); ?>

    <!-- 1. Random Forest Demand Prediction -->
    <div class="surface-card" style="margin-bottom:2rem;">
        <div style="display:flex; justify-content:space-between; align-items:flex-start; flex-wrap:wrap; gap:1rem; margin-bottom:1rem;">
            <div>
                <h2><i class="fa-solid fa-chart-line text-success"></i> Random Forest Future Demand Prediction</h2>
                <p class="text-muted" style="font-size:0.9rem;">
                    Forecast date: <strong><?= date('l, M j, Y', strtotime($targetDate)) ?></strong>
                    <?php if (!empty($demandPrediction['model_version'])): ?>
                        &bull; Model <code><?= e($demandPrediction['model_version']) ?></code>
                        &bull; Trained on <?= (int)$demandPrediction['booking_count'] ?> paid bookings (<?= (int)$demandPrediction['training_samples'] ?> slot samples)
                        &bull; MAE <?= $demandPrediction['mae_score'] ?> &bull; R&sup2; <?= $demandPrediction['r2_score'] ?>
                        &bull; Engine: <span class="badge badge-neutral"><?= e($demandPrediction['transport'] ?? 'python') ?></span>
                    <?php endif; ?>
                </p>
            </div>
            <?php if ($selectedFutsalId > 0): ?>
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="retrain">
                    <input type="hidden" name="futsal_id" value="<?= $selectedFutsalId ?>">
                    <input type="hidden" name="date" value="<?= e($targetDate) ?>">
                    <button type="submit" class="btn btn-secondary btn-sm"><i class="fa-solid fa-rotate"></i> Retrain Model</button>
                </form>
            <?php endif; ?>
        </div>

        <?php if (($demandPrediction['status'] ?? '') !== 'predicted'): ?>
            <div class="alert alert-warning" style="margin-bottom:0;">
                <i class="fa-solid fa-circle-info"></i>
                <div>
                    <strong>Insufficient Historical Training Data:</strong>
                    <?= e($demandPrediction['message'] ?? 'At least 10 confirmed/paid historical bookings are required to train Random Forest Regression for this venue.') ?>
                </div>
            </div>
        <?php else: ?>
            <div class="kpi-grid" style="margin-bottom:1.25rem;">
                <div class="kpi-card">
                    <div class="kpi-icon"><i class="fa-solid fa-calendar-plus"></i></div>
                    <div>
                        <div class="kpi-label">Expected Bookings</div>
                        <div class="kpi-value"><?= number_format((float)$demandPrediction['total_expected_bookings'], 1) ?></div>
                        <small class="text-muted">Predicted slot bookings</small>
                    </div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-icon"><i class="fa-solid fa-fire"></i></div>
                    <div>
                        <div class="kpi-label">Peak Hours</div>
                        <div class="kpi-value" style="font-size:1.1rem;"><?= e(implode(', ', $demandPrediction['peak_hours'])) ?></div>
                        <small class="text-muted">Recommended peak pricing</small>
                    </div>
                </div>
                <div class="kpi-card">
                    <div class="kpi-icon"><i class="fa-solid fa-moon"></i></div>
                    <div>
                        <div class="kpi-label">Low-Demand Hours</div>
                        <div class="kpi-value" style="font-size:1.1rem;"><?= e(implode(', ', $demandPrediction['low_demand_hours'])) ?></div>
                        <small class="text-muted">Ideal for promo discounts</small>
                    </div>
                </div>
            </div>

            <div class="grid grid-2" style="align-items:start;">
                <div>
                    <h4 style="margin-bottom:0.65rem;">Predicted Hourly Occupancy &amp; Bookings</h4>
                    <canvas id="rfDemandChart" height="190"></canvas>
                </div>
                <div>
                    <h4 style="margin-bottom:0.65rem;">Historical Booking Distribution (By Hour)</h4>
                    <?php if (empty($histHours)): ?>
                        <p class="text-muted">No historical bookings found.</p>
                    <?php else: ?>
                        <canvas id="histHoursChart" height="190"></canvas>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

    <!-- 2. Historical Daily Bookings Chart -->
    <div class="surface-card" style="margin-bottom:2rem;">
        <h3 style="margin-bottom:0.75rem;">Historical Booking Activity (Recent Active Dates)</h3>
        <?php if (empty($histDates)): ?>
            <p class="text-muted">No paid bookings recorded yet for this futsal.</p>
        <?php else: ?>
            <canvas id="histDailyChart" height="100"></canvas>
        <?php endif; ?>
    </div>

    <!-- 3. K-Means Customer Segmentation -->
    <div class="surface-card">
        <div style="margin-bottom:1rem;">
            <h2><i class="fa-solid fa-users-rays text-success"></i> K-Means Customer Segmentation</h2>
            <p class="text-muted" style="font-size:0.9rem;">Customers clustered strictly from your own venue booking behavior (frequency, spend, preferred hour, weekend vs weekday, cancellations).</p>
        </div>

        <?php if (!empty($segmentsRes['dataset_note'])): ?>
            <div class="alert <?= !empty($segmentsRes['small_dataset_warning']) ? 'alert-warning' : 'alert-success' ?>">
                <i class="fa-solid fa-circle-info"></i>
                <span><?= e($segmentsRes['dataset_note']) ?></span>
            </div>
        <?php endif; ?>

        <?php if (($segmentsRes['status'] ?? '') !== 'clustered' || empty($segmentsRes['customers'])): ?>
            <p class="text-muted">No customer bookings recorded for this venue yet to run K-Means segmentation.</p>
        <?php else: ?>
            <div class="grid grid-3" style="align-items:start;">
                <div>
                    <h4 style="margin-bottom:0.75rem;">Segment Distribution</h4>
                    <canvas id="kmeansChart" height="220"></canvas>
                </div>
                <div style="grid-column: span 2;">
                    <div class="table-responsive">
                        <table class="data-table">
                            <thead>
                                <tr>
                                    <th>Customer</th>
                                    <th>Segment</th>
                                    <th>Bookings</th>
                                    <th>Avg Price</th>
                                    <th>Pref Hour</th>
                                    <th>Weekend %</th>
                                    <th>Cancel %</th>
                                </tr>
                            </thead>
                            <tbody>
                                <?php foreach ($segmentsRes['customers'] as $cust): ?>
                                    <tr>
                                        <td><strong><?= e($cust['customer_name']) ?></strong></td>
                                        <td><span class="badge badge-success"><?= e($cust['segment_name']) ?></span></td>
                                        <td><?= (int)$cust['booking_frequency'] ?></td>
                                        <td>Rs. <?= number_format((float)$cust['avg_booking_price'], 0) ?></td>
                                        <td><?= sprintf('%02d:00', (int)$cust['preferred_hour']) ?></td>
                                        <td><?= round((float)$cust['weekend_ratio'] * 100) ?>%</td>
                                        <td><?= round((float)$cust['cancellation_rate'] * 100) ?>%</td>
                                    </tr>
                                <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        <?php endif; ?>
    </div>
</main>

<script>
<?php if (($demandPrediction['status'] ?? '') === 'predicted'): ?>
new Chart(document.getElementById('rfDemandChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($demandPrediction['hourly_summary'], 'label')) ?>,
        datasets: [{
            label: 'Expected Bookings',
            data: <?= json_encode(array_column($demandPrediction['hourly_summary'], 'expected_bookings')) ?>,
            backgroundColor: <?= json_encode(array_map(function ($r) {
                return match ($r['demand_level']) {
                    'Peak' => '#238B57',
                    'High' => '#299D63',
                    'Medium' => '#F4B942',
                    default => '#cbd8cf'
                };
            }, $demandPrediction['hourly_summary'])) ?>,
            borderRadius: 5
        }]
    },
    options: { responsive: true, scales: { y: { beginAtZero: true } } }
});
<?php endif; ?>

<?php if (!empty($histHours)): ?>
const histHoursCanvas = document.getElementById('histHoursChart');
if (histHoursCanvas) {
    new Chart(histHoursCanvas, {
        type: 'line',
        data: {
            labels: <?= json_encode(array_map(fn($r) => sprintf('%02d:00', (int)$r['hr']), $histHours)) ?>,
            datasets: [{
                label: 'Historical Paid Bookings',
                data: <?= json_encode(array_map(fn($r) => (int)$r['cnt'], $histHours)) ?>,
                borderColor: '#238B57',
                backgroundColor: 'rgba(35, 139, 87, 0.12)',
                fill: true,
                tension: 0.3
            }]
        },
        options: { responsive: true, scales: { y: { beginAtZero: true } } }
    });
}
<?php endif; ?>

<?php if (!empty($histDates)): ?>
new Chart(document.getElementById('histDailyChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($histDates, 'booking_date')) ?>,
        datasets: [{
            label: 'Paid Bookings per Day',
            data: <?= json_encode(array_map(fn($r) => (int)$r['cnt'], $histDates)) ?>,
            backgroundColor: '#299D63',
            borderRadius: 4
        }]
    },
    options: { responsive: true, scales: { y: { beginAtZero: true } } }
});
<?php endif; ?>

<?php if (($segmentsRes['status'] ?? '') === 'clustered' && !empty($segmentsRes['segment_counts'])): ?>
new Chart(document.getElementById('kmeansChart'), {
    type: 'doughnut',
    data: {
        labels: <?= json_encode(array_keys($segmentsRes['segment_counts'])) ?>,
        datasets: [{
            data: <?= json_encode(array_values($segmentsRes['segment_counts'])) ?>,
            backgroundColor: ['#238B57', '#F4B942', '#4F7762', '#8FA89B', '#E45B5B']
        }]
    },
    options: { responsive: true }
});
<?php endif; ?>
</script>
<?php render_footer('../'); ?>
