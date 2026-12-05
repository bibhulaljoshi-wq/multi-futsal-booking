<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['owner']);
$ownerId = current_user_id();

// Fetch owner's futsals with court counts
$fStmt = $pdo->prepare("
    SELECT f.*, fl.area, fl.city,
           COUNT(DISTINCT c.id) AS court_count
    FROM futsals f
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    LEFT JOIN courts c ON c.futsal_id = f.id
    WHERE f.owner_id = ?
    GROUP BY f.id
    ORDER BY f.created_at DESC
");
$fStmt->execute([$ownerId]);
$myFutsals = $fStmt->fetchAll();

// Owner KPI stats
$kpiStmt = $pdo->prepare("
    SELECT
        COUNT(CASE WHEN b.status IN ('paid','confirmed','completed') THEN 1 END) AS confirmed_bookings,
        COUNT(CASE WHEN b.booking_date = CURDATE() AND b.status IN ('paid','confirmed','pending') THEN 1 END) AS today_bookings,
        COUNT(CASE WHEN b.status = 'pending' AND (b.expires_at IS NULL OR b.expires_at > NOW()) THEN 1 END) AS active_holds,
        COALESCE(SUM(CASE WHEN b.status IN ('paid','confirmed','completed') THEN b.total_amount ELSE 0 END), 0) AS total_revenue
    FROM bookings b
    JOIN futsals f ON f.id = b.futsal_id
    WHERE f.owner_id = ?
");
$kpiStmt->execute([$ownerId]);
$kpis = $kpiStmt->fetch();

$totalCourts = 0;
$approvedCount = 0;
$pendingCount = 0;
foreach ($myFutsals as $f) {
    $totalCourts += (int)$f['court_count'];
    if ($f['verification_status'] === 'approved') {
        $approvedCount++;
    } elseif ($f['verification_status'] === 'pending') {
        $pendingCount++;
    }
}

// Recent bookings across owner's futsals
$rbStmt = $pdo->prepare("
    SELECT b.*, u.name AS customer_name, f.name AS futsal_name, c.name AS court_name
    FROM bookings b
    JOIN futsals f ON f.id = b.futsal_id
    JOIN courts c ON c.id = b.court_id
    JOIN users u ON u.id = b.user_id
    WHERE f.owner_id = ?
    ORDER BY b.created_at DESC
    LIMIT 8
");
$rbStmt->execute([$ownerId]);
$recentBookings = $rbStmt->fetchAll();

// Historical monthly trend for Chart.js
$trendStmt = $pdo->prepare("
    SELECT DATE_FORMAT(b.booking_date, '%Y-%m') AS ym,
           COUNT(*) AS booking_cnt,
           COALESCE(SUM(b.total_amount), 0) AS rev
    FROM bookings b
    JOIN futsals f ON f.id = b.futsal_id
    WHERE f.owner_id = ? AND b.status IN ('paid','confirmed','completed')
    GROUP BY ym
    ORDER BY ym ASC
    LIMIT 12
");
$trendStmt->execute([$ownerId]);
$trendRows = $trendStmt->fetchAll();

// Recent reviews
$revStmt = $pdo->prepare("
    SELECT r.*, u.name AS customer_name, f.name AS futsal_name
    FROM reviews r
    JOIN futsals f ON f.id = r.futsal_id
    JOIN users u ON u.id = r.user_id
    WHERE f.owner_id = ?
    ORDER BY r.created_at DESC
    LIMIT 4
");
$revStmt->execute([$ownerId]);
$recentReviews = $revStmt->fetchAll();

render_head('Owner Dashboard', '../', false, true);
render_navbar('owner_dash', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Futsal Owner Dashboard</h1>
            <p class="text-muted">Manage your futsal businesses, court schedules, live FCFS bookings, and AI demand forecasts.</p>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <a href="manage_futsals.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Register / Edit Futsal</a>
            <a href="analytics.php" class="btn btn-secondary btn-sm"><i class="fa-solid fa-brain"></i> AI Demand &amp; Segments</a>
        </div>
    </div>

    <?php render_flash_messages(); ?>

    <?php if ($pendingCount > 0): ?>
        <div class="alert alert-warning">
            <i class="fa-solid fa-clock"></i>
            <span>You have <strong><?= $pendingCount ?></strong> futsal venue(s) awaiting Super Admin verification before appearing publicly to customers.</span>
        </div>
    <?php endif; ?>

    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-building"></i></div>
            <div>
                <div class="kpi-label">My Futsals</div>
                <div class="kpi-value"><?= count($myFutsals) ?></div>
                <small class="text-muted"><?= $approvedCount ?> approved &bull; <?= $totalCourts ?> courts</small>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-calendar-day"></i></div>
            <div>
                <div class="kpi-label">Today's Matches</div>
                <div class="kpi-value"><?= (int)$kpis['today_bookings'] ?></div>
                <small class="text-muted"><?= (int)$kpis['active_holds'] ?> active FCFS hold(s)</small>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-check-double"></i></div>
            <div>
                <div class="kpi-label">Confirmed Bookings</div>
                <div class="kpi-value"><?= (int)$kpis['confirmed_bookings'] ?></div>
                <small class="text-muted">Paid &amp; completed total</small>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-sack-dollar"></i></div>
            <div>
                <div class="kpi-label">Total Revenue</div>
                <div class="kpi-value">Rs. <?= number_format((float)$kpis['total_revenue'], 0) ?></div>
                <small class="text-muted">Across your venues</small>
            </div>
        </div>
    </div>

    <!-- My Futsals Summary + Revenue Chart -->
    <div class="grid grid-2" style="margin-bottom:2rem; align-items:start;">
        <div class="surface-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3>My Futsal Businesses</h3>
                <a href="manage_futsals.php" class="btn btn-outline btn-sm">Manage All</a>
            </div>
            <?php if (empty($myFutsals)): ?>
                <p class="text-muted">You have not registered any futsal yet. Click <strong>Register / Edit Futsal</strong> to get started.</p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:0.85rem;">
                    <?php foreach ($myFutsals as $f): ?>
                        <div style="border:1px solid var(--border); border-radius:var(--radius-sm); padding:0.9rem; display:flex; justify-content:space-between; align-items:center; gap:0.75rem; flex-wrap:wrap;">
                            <div>
                                <div style="display:flex; align-items:center; gap:0.5rem; flex-wrap:wrap;">
                                    <strong><?= e($f['name']) ?></strong>
                                    <?php if ($f['verification_status'] === 'approved'): ?>
                                        <span class="badge badge-success">Approved</span>
                                    <?php elseif ($f['verification_status'] === 'pending'): ?>
                                        <span class="badge badge-warning">Pending Review</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger">Rejected</span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-muted" style="font-size:0.84rem;">
                                    <?= e($f['area']) ?>, <?= e($f['city']) ?> &bull; <?= (int)$f['court_count'] ?> court(s) &bull; <i class="fa-solid fa-star" style="color:var(--accent);"></i> <?= number_format((float)$f['avg_rating'], 1) ?>
                                </div>
                            </div>
                            <div style="display:flex; gap:0.4rem;">
                                <a href="manage_courts.php?futsal_id=<?= (int)$f['id'] ?>" class="btn btn-outline btn-sm">Courts</a>
                                <a href="manage_schedules.php?futsal_id=<?= (int)$f['id'] ?>" class="btn btn-outline btn-sm">Hours</a>
                                <a href="analytics.php?futsal_id=<?= (int)$f['id'] ?>" class="btn btn-secondary btn-sm">AI Forecast</a>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div class="surface-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3>Historical Revenue &amp; Bookings</h3>
                <a href="analytics.php" class="btn btn-outline btn-sm">Full AI Report</a>
            </div>
            <?php if (empty($trendRows)): ?>
                <p class="text-muted">No confirmed revenue recorded yet. Your chart will populate automatically as players book courts.</p>
            <?php else: ?>
                <canvas id="ownerTrendChart" height="170"></canvas>
            <?php endif; ?>
        </div>
    </div>

    <!-- Recent Bookings & Customer Reviews -->
    <div class="grid grid-3" style="align-items:start;">
        <div class="surface-card col-span-2">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3>Recent Venue Bookings</h3>
                <a href="manage_bookings.php" class="btn btn-outline btn-sm">All Bookings</a>
            </div>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Code</th>
                            <th>Customer</th>
                            <th>Venue / Court</th>
                            <th>Schedule</th>
                            <th>Amount</th>
                            <th>Status</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($recentBookings as $b): ?>
                            <tr>
                                <td><strong><?= e($b['booking_code'] ?: '#' . $b['id']) ?></strong></td>
                                <td><?= e($b['customer_name']) ?></td>
                                <td><?= e($b['futsal_name']) ?><br><small class="text-muted"><?= e($b['court_name']) ?></small></td>
                                <td><?= date('M j, Y', strtotime($b['booking_date'])) ?><br><small class="text-muted"><?= date('g:i A', strtotime($b['start_time'])) ?></small></td>
                                <td><strong>Rs. <?= number_format((float)$b['total_amount'], 0) ?></strong></td>
                                <td>
                                    <?php if (in_array($b['status'], ['paid', 'confirmed', 'completed'], true)): ?>
                                        <span class="badge badge-success"><?= ucfirst($b['status']) ?></span>
                                    <?php elseif ($b['status'] === 'pending'): ?>
                                        <span class="badge badge-warning">Pending Hold</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger"><?= ucfirst($b['status']) ?></span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($recentBookings)): ?>
                            <tr><td colspan="6" style="text-align:center;" class="text-muted">No bookings found for your futsals yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div class="surface-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3>Latest Reviews</h3>
                <a href="reviews.php" class="btn btn-outline btn-sm">Reply</a>
            </div>
            <?php if (empty($recentReviews)): ?>
                <p class="text-muted">No customer reviews submitted yet.</p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:0.85rem;">
                    <?php foreach ($recentReviews as $rev): ?>
                        <div style="border:1px solid var(--border); border-radius:var(--radius-sm); padding:0.85rem;">
                            <div style="display:flex; justify-content:space-between; font-size:0.85rem;">
                                <strong><?= e($rev['customer_name']) ?></strong>
                                <span class="rating-pill"><i class="fa-solid fa-star"></i> <?= (int)$rev['rating'] ?>/5</span>
                            </div>
                            <div class="text-muted" style="font-size:0.8rem; margin-bottom:0.35rem;"><?= e($rev['futsal_name']) ?></div>
                            <p style="font-size:0.88rem;"><?= e($rev['comment']) ?></p>
                            <?php if (!empty($rev['owner_reply'])): ?>
                                <div style="margin-top:0.4rem; font-size:0.82rem; color:var(--primary);">
                                    <i class="fa-solid fa-reply"></i> Replied: <?= e($rev['owner_reply']) ?>
                                </div>
                            <?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</main>

<?php if (!empty($trendRows)): ?>
<script>
const ctx = document.getElementById('ownerTrendChart');
new Chart(ctx, {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($trendRows, 'ym')) ?>,
        datasets: [
            {
                label: 'Revenue (Rs.)',
                data: <?= json_encode(array_map(fn($r) => (float)$r['rev'], $trendRows)) ?>,
                backgroundColor: 'rgba(118, 84, 61, 0.86)',
                borderRadius: 6,
                yAxisID: 'y'
            },
            {
                label: 'Confirmed Bookings',
                type: 'line',
                data: <?= json_encode(array_map(fn($r) => (int)$r['booking_cnt'], $trendRows)) ?>,
                borderColor: '#D99A42',
                backgroundColor: '#D99A42',
                tension: 0.3,
                yAxisID: 'y1'
            }
        ]
    },
    options: {
        responsive: true,
        scales: {
            y: { beginAtZero: true, title: { display: true, text: 'Revenue (Rs.)' } },
            y1: { beginAtZero: true, position: 'right', grid: { drawOnChartArea: false }, title: { display: true, text: 'Bookings' } }
        }
    }
});
</script>
<?php endif; ?>
<?php render_footer('../'); ?>
