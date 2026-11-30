<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/booking_service.php';
require_once __DIR__ . '/includes/recommendations.php';
require_once __DIR__ . '/includes/layout.php';

require_login();
if (current_role() !== 'customer') {
    header('Location: ' . role_home_url(current_role()));
    exit();
}

$userId = current_user_id();

// Handle POST Actions (Cancel booking, Update preferences, Change password)
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'cancel') {
        $res = cancel_booking_with_policy($pdo, (int)($_POST['booking_id'] ?? 0), $userId, 'customer', trim((string)($_POST['reason'] ?? 'Customer cancelled')));
        flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? $res['message'] : $res['error']);
        header('Location: dashboard.php');
        exit();
    }

    if ($action === 'save_preferences') {
        $city = trim((string)($_POST['preferred_city'] ?? 'Kathmandu'));
        $area = trim((string)($_POST['preferred_area'] ?? ''));
        $maxDist = max(1, (float)($_POST['max_distance_km'] ?? 15));
        $bMin = max(0, (float)($_POST['budget_min'] ?? 500));
        $bMax = max($bMin, (float)($_POST['budget_max'] ?? 2500));
        $timeSlot = in_array($_POST['preferred_time_slot'] ?? '', ['any','morning','afternoon','evening','night'], true)
            ? $_POST['preferred_time_slot'] : 'evening';
        $surface = trim((string)($_POST['preferred_surface'] ?? 'Any'));
        $facList = array_values(array_filter(array_map('trim', (array)($_POST['preferred_facilities'] ?? []))));

        $pdo->prepare("
            INSERT INTO user_preferences (user_id, preferred_city, preferred_area, max_distance_km, budget_min, budget_max, preferred_time_slot, preferred_surface, preferred_facilities)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
            ON DUPLICATE KEY UPDATE
                preferred_city = VALUES(preferred_city),
                preferred_area = VALUES(preferred_area),
                max_distance_km = VALUES(max_distance_km),
                budget_min = VALUES(budget_min),
                budget_max = VALUES(budget_max),
                preferred_time_slot = VALUES(preferred_time_slot),
                preferred_surface = VALUES(preferred_surface),
                preferred_facilities = VALUES(preferred_facilities)
        ")->execute([$userId, $city, $area, $maxDist, $bMin, $bMax, $timeSlot, $surface, json_encode($facList)]);

        flash_set('success', 'Your playing preferences were updated! Recommendations refreshed.');
        header('Location: dashboard.php#preferences');
        exit();
    }
}

$uStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$uStmt->execute([$userId]);
$user = $uStmt->fetch();

$bStmt = $pdo->prepare("
    SELECT b.*, c.name AS court_name, c.court_type, f.name AS futsal_name, f.cancellation_policy_hours, f.refund_percentage,
           fl.area, fl.city, fl.latitude, fl.longitude
    FROM bookings b
    JOIN courts c ON c.id = b.court_id
    JOIN futsals f ON f.id = b.futsal_id
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    WHERE b.user_id = ?
    ORDER BY b.booking_date DESC, b.start_time DESC
");
$bStmt->execute([$userId]);
$allBookings = $bStmt->fetchAll();

$today = date('Y-m-d');
$nowTime = date('H:i:s');
$upcoming = [];
$pending = [];
$previous = [];
$cancelled = [];

foreach ($allBookings as $b) {
    if ($b['status'] === 'pending') {
        $pending[] = $b;
    } elseif (in_array($b['status'], ['cancelled', 'expired'], true)) {
        $cancelled[] = $b;
    } elseif ($b['booking_date'] > $today || ($b['booking_date'] === $today && $b['end_time'] >= $nowTime)) {
        $upcoming[] = $b;
    } else {
        $previous[] = $b;
    }
}

$cpStmt = $pdo->prepare("
    SELECT c.code, c.discount_percent, c.max_discount, c.expiry_date, uac.assigned_at
    FROM user_assigned_coupons uac
    JOIN coupons c ON c.id = uac.coupon_id
    WHERE uac.user_id = ? AND c.is_active = 1
    ORDER BY uac.assigned_at DESC
");
$cpStmt->execute([$userId]);
$assignedCoupons = $cpStmt->fetchAll();

$favStmt = $pdo->prepare("
    SELECT f.*, fl.area, fl.city, COALESCE(MIN(c.base_rate), 0) AS min_price
    FROM favorites fav
    JOIN futsals f ON f.id = fav.futsal_id
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    LEFT JOIN courts c ON c.futsal_id = f.id AND c.status = 'active'
    WHERE fav.user_id = ?
    GROUP BY f.id
");
$favStmt->execute([$userId]);
$favorites = $favStmt->fetchAll();

$prefStmt = $pdo->prepare("SELECT * FROM user_preferences WHERE user_id = ?");
$prefStmt->execute([$userId]);
$prefs = $prefStmt->fetch() ?: [];
$prefFacilities = parse_facilities($prefs['preferred_facilities'] ?? '');

$recommendations = get_personalized_recommendations($pdo, $userId, [], 3);

render_head('Customer Dashboard');
render_navbar('dashboard');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Welcome, <?= e($user['name']) ?></h1>
            <p class="text-muted">Manage your upcoming matches, FCFS holds, favorites, loyalty points, and personalized preferences.</p>
        </div>
        <div style="display:flex; gap:0.5rem;">
            <a href="profile.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-user-gear"></i> Profile</a>
            <a href="book.php" class="btn btn-primary btn-sm"><i class="fa-solid fa-plus"></i> Book New Slot</a>
        </div>
    </div>

    <?php render_flash_messages(); ?>

    <div class="kpi-grid">
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-calendar-check"></i></div>
            <div><div class="kpi-label">Upcoming Matches</div><div class="kpi-value"><?= count($upcoming) ?></div></div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-hourglass-half"></i></div>
            <div><div class="kpi-label">Pending Holds</div><div class="kpi-value"><?= count($pending) ?></div></div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-clock-rotate-left"></i></div>
            <div><div class="kpi-label">Completed / Past</div><div class="kpi-value"><?= count($previous) ?></div></div>
        </div>
        <div class="kpi-card">
            <div class="kpi-icon"><i class="fa-solid fa-star"></i></div>
            <div><div class="kpi-label">Loyalty Points</div><div class="kpi-value"><?= (int)$user['loyalty_points'] ?></div></div>
        </div>
    </div>

    <?php if (!empty($assignedCoupons)): ?>
        <div class="alert alert-success" style="justify-content:space-between; flex-wrap:wrap;">
            <div>
                <strong><i class="fa-solid fa-ticket"></i> Reward Coupons Ready:</strong>
                <?php foreach ($assignedCoupons as $ac): ?>
                    <span class="badge badge-success" style="background:#fff; margin-left:0.35rem;"><?= e($ac['code']) ?> (<?= (float)$ac['discount_percent'] ?>% OFF)</span>
                <?php endforeach; ?>
            </div>
            <small>Requires 1,000+ loyalty points at checkout</small>
        </div>
    <?php endif; ?>

    <!-- Bookings Tabs -->
    <div class="surface-card" style="margin-bottom:2rem;">
        <div class="tab-bar">
            <button class="tab-btn active" onclick="switchDashTab('upcoming', this)">Upcoming (<?= count($upcoming) ?>)</button>
            <button class="tab-btn" onclick="switchDashTab('pending', this)">Pending Holds (<?= count($pending) ?>)</button>
            <button class="tab-btn" onclick="switchDashTab('previous', this)">Previous Bookings (<?= count($previous) ?>)</button>
            <button class="tab-btn" onclick="switchDashTab('cancelled', this)">Cancelled &amp; Expired (<?= count($cancelled) ?>)</button>
        </div>

        <?php
        $tabs = ['upcoming' => $upcoming, 'pending' => $pending, 'previous' => $previous, 'cancelled' => $cancelled];
        foreach ($tabs as $tabKey => $rows):
        ?>
        <div id="tab-<?= $tabKey ?>" class="dash-tab-pane" style="<?= $tabKey === 'upcoming' ? '' : 'display:none;' ?>">
            <?php if (empty($rows)): ?>
                <p class="text-muted" style="padding:1rem 0;">No bookings in this category.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Ref</th>
                                <th>Futsal &amp; Court</th>
                                <th>Date &amp; Time</th>
                                <th>Total</th>
                                <th>Status</th>
                                <th>Actions</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($rows as $b): ?>
                                <tr>
                                    <td><strong><?= e($b['booking_code'] ?: '#' . $b['id']) ?></strong></td>
                                    <td>
                                        <a href="futsal_details.php?id=<?= (int)$b['futsal_id'] ?>"><strong><?= e($b['futsal_name']) ?></strong></a><br>
                                        <small class="text-muted"><?= e($b['court_name']) ?> &bull; <?= e($b['area']) ?></small>
                                    </td>
                                    <td>
                                        <?= date('M j, Y', strtotime($b['booking_date'])) ?><br>
                                        <small class="text-muted"><?= date('g:i A', strtotime($b['start_time'])) ?> – <?= date('g:i A', strtotime($b['end_time'])) ?></small>
                                    </td>
                                    <td><strong>Rs. <?= number_format((float)$b['total_amount'], 2) ?></strong></td>
                                    <td>
                                        <?php if (in_array($b['status'], ['paid', 'confirmed', 'completed'], true)): ?>
                                            <span class="badge badge-success"><?= ucfirst($b['status']) ?></span>
                                        <?php elseif ($b['status'] === 'pending'): ?>
                                            <span class="badge badge-warning">Pending Hold</span>
                                            <?php if (!empty($b['expires_at'])): ?>
                                                <br><small class="text-muted">Until <?= date('g:i A', strtotime($b['expires_at'])) ?></small>
                                            <?php endif; ?>
                                        <?php else: ?>
                                            <span class="badge badge-danger"><?= ucfirst($b['status']) ?></span>
                                            <?php if ((float)$b['refund_amount'] > 0): ?>
                                                <br><small class="text-muted">Refund: Rs. <?= number_format((float)$b['refund_amount'], 2) ?></small>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <div style="display:flex; gap:0.4rem; flex-wrap:wrap;">
                                            <?php if ($b['status'] === 'pending'): ?>
                                                <a href="pay.php?id=<?= (int)$b['id'] ?>" class="btn btn-primary btn-sm">Pay Now</a>
                                                <form method="POST" onsubmit="return confirm('Cancel this reservation hold and release the slot?')">
                                                    <?= csrf_field() ?>
                                                    <input type="hidden" name="action" value="cancel">
                                                    <input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>">
                                                    <button type="submit" class="btn btn-danger btn-sm">Cancel</button>
                                                </form>
                                            <?php elseif (in_array($b['status'], ['paid', 'confirmed'], true) && $tabKey === 'upcoming'): ?>
                                                <?php
                                                $hrsLeft = (strtotime($b['booking_date'] . ' ' . $b['start_time']) - time()) / 3600;
                                                if ($hrsLeft >= (int)$b['cancellation_policy_hours']):
                                                ?>
                                                    <form method="POST" onsubmit="return confirm('Cancel booking? Policy grants <?= (float)$b['refund_percentage'] ?>% refund when cancelled >= <?= (int)$b['cancellation_policy_hours'] ?>h prior.')">
                                                        <?= csrf_field() ?>
                                                        <input type="hidden" name="action" value="cancel">
                                                        <input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>">
                                                        <button type="submit" class="btn btn-danger btn-sm">Cancel (Policy)</button>
                                                    </form>
                                                <?php else: ?>
                                                    <span class="text-muted" style="font-size:0.8rem;">Within <?= (int)$b['cancellation_policy_hours'] ?>h lock</span>
                                                <?php endif; ?>
                                            <?php elseif ($tabKey === 'previous'): ?>
                                                <a href="futsal_details.php?id=<?= (int)$b['futsal_id'] ?>#reviews" class="btn btn-outline btn-sm">Leave Review</a>
                                            <?php else: ?>
                                                <span class="text-muted">-</span>
                                            <?php endif; ?>
                                        </div>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php endforeach; ?>
    </div>

    <!-- Recommended For You -->
    <div style="margin-bottom:2rem;">
        <div class="section-header" style="margin-bottom:1rem;">
            <div>
                <h2 style="font-size:1.4rem;">Recommended For You</h2>
                <p class="text-muted" style="font-size:0.9rem;">Based on your saved preferences and booking history.</p>
            </div>
        </div>
        <div class="grid grid-3">
            <?php foreach ($recommendations as $rec): ?>
                <article class="futsal-card">
                    <div class="futsal-thumb">
                        <img src="<?= e(get_futsal_cover($rec)) ?>" alt="<?= e($rec['name']) ?>" onerror="this.src='assets/images/fallback-futsal.jpg'">
                        <span class="thumb-badge-top"><?= $rec['recommendation_score'] ?>% Match</span>
                    </div>
                    <div class="futsal-body">
                        <h3 class="futsal-title"><a href="futsal_details.php?id=<?= (int)$rec['id'] ?>"><?= e($rec['name']) ?></a></h3>
                        <div class="chip-row">
                            <?php foreach ($rec['reasons'] as $r): ?><span class="chip chip-primary"><?= e($r) ?></span><?php endforeach; ?>
                        </div>
                        <div class="futsal-footer">
                            <div class="price-tag"><strong>Rs. <?= number_format($rec['min_price'], 0) ?></strong><span>/hr</span></div>
                            <a href="book.php?futsal_id=<?= (int)$rec['id'] ?>" class="btn btn-primary btn-sm">Book</a>
                        </div>
                    </div>
                </article>
            <?php endforeach; ?>
        </div>
    </div>

    <div class="grid grid-2" style="align-items:start;">
        <!-- Favorites -->
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Favorite Futsals</h3>
            <?php if (empty($favorites)): ?>
                <p class="text-muted">You haven't saved any favorite futsals yet. Browse <a href="explore.php">Explore Futsals</a> to heart your top picks.</p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:0.75rem;">
                    <?php foreach ($favorites as $fv): ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; border:1px solid var(--border); padding:0.75rem; border-radius:var(--radius-sm);">
                            <div>
                                <a href="futsal_details.php?id=<?= (int)$fv['id'] ?>"><strong><?= e($fv['name']) ?></strong></a>
                                <div class="text-muted" style="font-size:0.84rem;"><?= e($fv['area']) ?>, <?= e($fv['city']) ?> &bull; From Rs. <?= number_format((float)$fv['min_price'], 0) ?>/hr</div>
                            </div>
                            <a href="book.php?futsal_id=<?= (int)$fv['id'] ?>" class="btn btn-primary btn-sm">Book</a>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <!-- Recommendation Preferences -->
        <div class="surface-card" id="preferences">
            <h3 style="margin-bottom:0.4rem;">My Recommendation Preferences</h3>
            <p class="text-muted" style="font-size:0.86rem; margin-bottom:1rem;">Tune your Content-Based Filtering profile.</p>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="save_preferences">
                <div class="grid grid-2" style="gap:0.75rem;">
                    <div class="form-group"><label>Preferred City</label><input type="text" name="preferred_city" class="form-control" value="<?= e($prefs['preferred_city'] ?? 'Kathmandu') ?>"></div>
                    <div class="form-group"><label>Preferred Area</label><input type="text" name="preferred_area" class="form-control" value="<?= e($prefs['preferred_area'] ?? '') ?>" placeholder="e.g. Thamel, Jhamsikhel"></div>
                    <div class="form-group"><label>Min Budget (Rs.)</label><input type="number" name="budget_min" class="form-control" value="<?= e((string)($prefs['budget_min'] ?? 500)) ?>"></div>
                    <div class="form-group"><label>Max Budget (Rs.)</label><input type="number" name="budget_max" class="form-control" value="<?= e((string)($prefs['budget_max'] ?? 2000)) ?>"></div>
                    <div class="form-group"><label>Max Distance (km)</label><input type="number" step="0.5" name="max_distance_km" class="form-control" value="<?= e((string)($prefs['max_distance_km'] ?? 15)) ?>"></div>
                    <div class="form-group">
                        <label>Preferred Time</label>
                        <select name="preferred_time_slot" class="form-control">
                            <?php foreach (['any' => 'Any Time', 'morning' => 'Morning', 'afternoon' => 'Afternoon', 'evening' => 'Evening', 'night' => 'Night'] as $k => $v): ?>
                                <option value="<?= $k ?>" <?= ($prefs['preferred_time_slot'] ?? 'evening') === $k ? 'selected' : '' ?>><?= $v ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="form-group">
                    <label>Preferred Surface</label>
                    <select name="preferred_surface" class="form-control">
                        <?php foreach (['Any', 'Artificial Turf', 'Synthetic Grass', 'Hybrid Turf', 'Indoor Hardwood'] as $sf): ?>
                            <option value="<?= e($sf) ?>" <?= ($prefs['preferred_surface'] ?? 'Any') === $sf ? 'selected' : '' ?>><?= e($sf) ?></option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="form-group">
                    <label>Must-Have Facilities</label>
                    <div style="display:flex; flex-wrap:wrap; gap:0.5rem;">
                        <?php foreach (['Parking', 'Floodlights', 'Showers', 'Changing Rooms', 'Cafeteria', 'WiFi'] as $fac): ?>
                            <label class="chip" style="cursor:pointer;">
                                <input type="checkbox" name="preferred_facilities[]" value="<?= e($fac) ?>" <?= in_array($fac, $prefFacilities, true) ? 'checked' : '' ?>> <?= e($fac) ?>
                            </label>
                        <?php endforeach; ?>
                    </div>
                </div>
                <button type="submit" class="btn btn-primary btn-sm">Save Preferences</button>
            </form>
        </div>
    </div>
</main>
<script>
function switchDashTab(key, btn) {
    document.querySelectorAll('.dash-tab-pane').forEach(p => p.style.display = 'none');
    document.querySelectorAll('.tab-btn').forEach(b => b.classList.remove('active'));
    document.getElementById('tab-' + key).style.display = 'block';
    btn.classList.add('active');
}
</script>
<?php render_footer(); ?>
