<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

$stats = $pdo->query("
    SELECT
        COUNT(CASE WHEN status IN ('paid','confirmed','completed') THEN 1 END) AS paid_bookings,
        COUNT(CASE WHEN status = 'pending' AND (expires_at IS NULL OR expires_at > NOW()) THEN 1 END) AS active_holds,
        COALESCE(SUM(CASE WHEN status IN ('paid','confirmed','completed') THEN total_amount ELSE 0 END), 0) AS total_revenue
    FROM bookings
")->fetch();

$fStats = $pdo->query("
    SELECT
        COUNT(*) AS total_futsals,
        COUNT(CASE WHEN verification_status = 'approved' THEN 1 END) AS approved_futsals,
        COUNT(CASE WHEN verification_status = 'pending' THEN 1 END) AS pending_futsals
    FROM futsals
")->fetch();

$uStats = $pdo->query("
    SELECT
        COUNT(CASE WHEN role = 'customer' THEN 1 END) AS customers,
        COUNT(CASE WHEN role = 'owner' THEN 1 END) AS owners
    FROM users
")->fetch();

$totalCourts = (int)$pdo->query("SELECT COUNT(*) FROM courts")->fetchColumn();

// Pending futsal approvals
$pendingFutsals = $pdo->query("
    SELECT f.*, fl.area, fl.city, u.name AS owner_name, u.email AS owner_email
    FROM futsals f
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    JOIN users u ON u.id = f.owner_id
    WHERE f.verification_status = 'pending'
    ORDER BY f.created_at DESC
    LIMIT 6
")->fetchAll();

// Revenue per futsal for Chart.js
$revByFutsal = $pdo->query("
    SELECT f.name,
           COUNT(CASE WHEN b.status IN ('paid','confirmed','completed') THEN 1 END) AS bookings_cnt,
           COALESCE(SUM(CASE WHEN b.status IN ('paid','confirmed','completed') THEN b.total_amount ELSE 0 END), 0) AS rev
    FROM futsals f
    LEFT JOIN bookings b ON b.futsal_id = f.id
    GROUP BY f.id
    ORDER BY rev DESC, f.name ASC
")->fetchAll();

// Recent bookings platform-wide
$recentBookings = $pdo->query("
    SELECT b.*, u.name AS user_name, c.name AS court_name, f.name AS futsal_name
    FROM bookings b
    JOIN users u ON b.user_id = u.id
    JOIN courts c ON b.court_id = c.id
    JOIN futsals f ON b.futsal_id = f.id
    ORDER BY b.created_at DESC
    LIMIT 8
")->fetchAll();

render_head('Super Admin Overview', '../', false, true);
render_navbar('admin_dash', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Platform Super Admin Overview</h1>
            <p class="text-muted">Monitor multi-futsal businesses, approve new registrations, track platform revenue, and inspect ML insights.</p>
        </div>
        <div style="display:flex; gap:0.5rem; flex-wrap:wrap;">
            <a href="manage_futsals.php?status=pending" class="btn btn-primary btn-sm">
                <i class="fa-solid fa-clipboard-check"></i> Approvals (<?= (int)$fStats['pending_futsals'] ?>)
            </a>
            <a href="analytics.php" class="btn btn-secondary btn-sm"><i class="fa-solid fa-brain"></i> Platform ML &amp; Reports</a>
        </div>
    </div>

    <?php render_flash_messages(); ?>

    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-futbol"></i></div>
            <div>
                <div class="kpi-label">Registered Futsals</div>
                <div class="kpi-value"><?= (int)$fStats['total_futsals'] ?></div>
                <small class="text-muted"><?= (int)$fStats['approved_futsals'] ?> approved &bull; <?= (int)$fStats['pending_futsals'] ?> pending</small>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-table-cells"></i></div>
            <div>
                <div class="kpi-label">Total Courts</div>
                <div class="kpi-value"><?= $totalCourts ?></div>
                <small class="text-muted">Across <?= (int)$uStats['owners'] ?> futsal owner(s)</small>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-users"></i></div>
            <div>
                <div class="kpi-label">Registered Players</div>
                <div class="kpi-value"><?= (int)$uStats['customers'] ?></div>
                <small class="text-muted"><a href="manage_users.php">Manage Customers</a></small>
            </div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-sack-dollar"></i></div>
            <div>
                <div class="kpi-label">Platform Revenue</div>
                <div class="kpi-value">Rs. <?= number_format((float)$stats['total_revenue'], 0) ?></div>
                <small class="text-muted"><?= (int)$stats['paid_bookings'] ?> paid bookings &bull; <?= (int)$stats['active_holds'] ?> holds</small>
            </div>
        </div>
    </div>

    <div class="grid grid-2" style="margin-bottom:2rem; align-items:start;">
        <!-- Pending Approvals Queue -->
        <div class="surface-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3>Pending Futsal Verifications</h3>
                <a href="manage_futsals.php" class="btn btn-outline btn-sm">All Futsals</a>
            </div>
            <?php if (empty($pendingFutsals)): ?>
                <div class="alert alert-success" style="margin-bottom:0;">
                    <i class="fa-solid fa-circle-check"></i>
                    <span>All registered futsals have been reviewed. No pending verification requests.</span>
                </div>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:0.75rem;">
                    <?php foreach ($pendingFutsals as $pf): ?>
                        <div style="border:1px solid var(--border); border-radius:var(--radius-sm); padding:0.85rem; display:flex; justify-content:space-between; align-items:center; gap:0.75rem; flex-wrap:wrap;">
                            <div>
                                <strong><?= e($pf['name']) ?></strong>
                                <div class="text-muted" style="font-size:0.84rem;">
                                    <?= e($pf['area']) ?>, <?= e($pf['city']) ?> &bull; Owner: <?= e($pf['owner_name']) ?>
                                </div>
                            </div>
                            <a href="manage_futsals.php?status=pending" class="btn btn-primary btn-sm">Review &amp; Approve</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Revenue by Futsal Chart -->
        <div class="surface-card">
            <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
                <h3>Revenue by Futsal Venue</h3>
                <a href="analytics.php" class="btn btn-outline btn-sm">Full Analytics</a>
            </div>
            <canvas id="adminVenueChart" height="185"></canvas>
        </div>
    </div>

    <!-- Recent Platform Bookings -->
    <div class="surface-card">
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:1rem;">
            <h3>Recent Platform Bookings</h3>
            <a href="manage_bookings.php" class="btn btn-outline btn-sm">View All Bookings</a>
        </div>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Code</th>
                        <th>Customer</th>
                        <th>Futsal Venue</th>
                        <th>Court</th>
                        <th>Date &amp; Time</th>
                        <th>Amount</th>
                        <th>Status</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentBookings as $b): ?>
                        <tr>
                            <td><strong><?= e($b['booking_code'] ?: '#' . $b['id']) ?></strong></td>
                            <td><a href="user_profile.php?id=<?= (int)$b['user_id'] ?>"><strong><?= e($b['user_name']) ?></strong></a></td>
                            <td><?= e($b['futsal_name']) ?></td>
                            <td><?= e($b['court_name']) ?></td>
                            <td><?= date('M j, Y', strtotime($b['booking_date'])) ?> &bull; <?= date('g:i A', strtotime($b['start_time'])) ?></td>
                            <td><strong>Rs. <?= number_format((float)$b['total_amount'], 2) ?></strong></td>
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
                        <tr><td colspan="7" style="text-align:center;" class="text-muted">No bookings found.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>

<script>
new Chart(document.getElementById('adminVenueChart'), {
    type: 'bar',
    data: {
        labels: <?= json_encode(array_column($revByFutsal, 'name')) ?>,
        datasets: [{
            label: 'Total Revenue (Rs.)',
            data: <?= json_encode(array_map(fn($r) => (float)$r['rev'], $revByFutsal)) ?>,
            backgroundColor: '#76543D',
            borderRadius: 6
        }]
    },
    options: { responsive: true, scales: { y: { beginAtZero: true } } }
});
</script>
<?php render_footer('../'); ?>
