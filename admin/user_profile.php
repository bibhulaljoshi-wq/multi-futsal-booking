<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

$userId = isset($_GET['id']) ? (int)$_GET['id'] : 0;
if ($userId <= 0) {
    header('Location: manage_users.php');
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$userId]);
$userInfo = $stmt->fetch();
if (!$userInfo) {
    flash_set('error', 'User not found.');
    header('Location: manage_users.php');
    exit();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'change_password') {
        $newPass = (string)($_POST['new_password'] ?? '');
        if (strlen($newPass) < 6) {
            flash_set('error', 'Password must be at least 6 characters.');
        } else {
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")
                ->execute([password_hash($newPass, PASSWORD_DEFAULT), $userId]);
            flash_set('success', 'Password updated successfully.');
        }
    } elseif ($action === 'assign_coupon') {
        $couponId = (int)($_POST['coupon_id'] ?? 0);
        if ($couponId > 0) {
            $dup = $pdo->prepare("SELECT id FROM user_assigned_coupons WHERE user_id = ? AND coupon_id = ?");
            $dup->execute([$userId, $couponId]);
            if ($dup->fetch()) {
                flash_set('error', 'This coupon is already assigned to this user.');
            } else {
                $pdo->prepare("INSERT INTO user_assigned_coupons (user_id, coupon_id) VALUES (?, ?)")
                    ->execute([$userId, $couponId]);
                flash_set('success', 'Coupon successfully assigned to user.');
            }
        }
    } elseif ($action === 'remove_coupon') {
        $uacId = (int)($_POST['uac_id'] ?? 0);
        $pdo->prepare("DELETE FROM user_assigned_coupons WHERE id = ? AND user_id = ?")->execute([$uacId, $userId]);
        flash_set('success', 'Coupon removed from user.');
    }

    header('Location: user_profile.php?id=' . $userId);
    exit();
}

$uacStmt = $pdo->prepare("
    SELECT uac.id AS uac_id, c.code, c.discount_percent, uac.assigned_at
    FROM user_assigned_coupons uac
    JOIN coupons c ON uac.coupon_id = c.id
    WHERE uac.user_id = ?
");
$uacStmt->execute([$userId]);
$assignedCps = $uacStmt->fetchAll();

$availableCoupons = $pdo->query("SELECT id, code, discount_percent FROM coupons WHERE is_active = 1 AND expiry_date >= CURRENT_DATE() ORDER BY code ASC")->fetchAll();

$bStmt = $pdo->prepare("
    SELECT b.*, c.name AS court_name, f.name AS futsal_name
    FROM bookings b
    JOIN courts c ON b.court_id = c.id
    JOIN futsals f ON f.id = b.futsal_id
    WHERE b.user_id = ?
    ORDER BY b.booking_date DESC, b.start_time DESC
");
$bStmt->execute([$userId]);
$bookings = $bStmt->fetchAll();

render_head('User Profile: ' . e($userInfo['name']), '../');
render_navbar('admin_users', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>User Profile: <?= e($userInfo['name']) ?></h1>
            <p class="text-muted">Role: <span class="badge badge-neutral"><?= e($userInfo['role']) ?></span> &bull; Account ID #<?= (int)$userInfo['id'] ?></p>
        </div>
        <a href="manage_users.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Back to Customers</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-2" style="margin-bottom:2rem; align-items:start;">
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Contact &amp; Account Details</h3>
            <div style="display:flex; flex-direction:column; gap:0.65rem;">
                <div><span class="text-muted">Email:</span> <strong><?= e($userInfo['email']) ?></strong></div>
                <div><span class="text-muted">Phone:</span> <strong><?= e($userInfo['phone_number'] ?? 'Not Provided') ?></strong></div>
                <div><span class="text-muted">City / Area:</span> <strong><?= e(($userInfo['area'] ? $userInfo['area'] . ', ' : '') . ($userInfo['city'] ?? 'Kathmandu')) ?></strong></div>
                <div><span class="text-muted">Registered:</span> <strong><?= date('M j, Y g:i A', strtotime($userInfo['created_at'])) ?></strong></div>
                <div><span class="text-muted">Last Login:</span> <strong><?= !empty($userInfo['last_login']) ? date('M j, Y g:i A', strtotime($userInfo['last_login'])) : 'Never' ?></strong></div>
                <div><span class="text-muted">Loyalty Points:</span> <span class="badge badge-success"><i class="fa-solid fa-star"></i> <?= (int)($userInfo['loyalty_points'] ?? 0) ?></span></div>
            </div>

            <hr style="border:none; border-top:1px solid var(--border); margin:1.25rem 0;">
            <h4 style="margin-bottom:0.75rem;">Gifted Coupons (<?= count($assignedCps) ?>)</h4>
            <?php if (empty($assignedCps)): ?>
                <p class="text-muted" style="font-size:0.9rem;">No coupons assigned yet.</p>
            <?php else: ?>
                <div style="display:flex; flex-direction:column; gap:0.5rem;">
                    <?php foreach ($assignedCps as $cp): ?>
                        <div style="display:flex; justify-content:space-between; align-items:center; border:1px solid var(--border); padding:0.5rem 0.75rem; border-radius:var(--radius-sm);">
                            <div>
                                <strong><?= e($cp['code']) ?></strong> (<?= (float)$cp['discount_percent'] ?>% OFF)<br>
                                <small class="text-muted">Gifted <?= date('M j, Y', strtotime($cp['assigned_at'])) ?></small>
                            </div>
                            <form method="POST" onsubmit="return confirm('Remove this coupon from user?')">
                                <?= csrf_field() ?>
                                <input type="hidden" name="action" value="remove_coupon">
                                <input type="hidden" name="uac_id" value="<?= (int)$cp['uac_id'] ?>">
                                <button type="submit" class="btn btn-danger btn-sm">Remove</button>
                            </form>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>

        <div style="display:flex; flex-direction:column; gap:1.5rem;">
            <div class="surface-card">
                <h3 style="margin-bottom:0.85rem;">Assign Reward Coupon</h3>
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="assign_coupon">
                    <div class="form-group">
                        <label>Active Coupon</label>
                        <select name="coupon_id" class="form-control" required>
                            <option value="" disabled selected>-- Choose a coupon --</option>
                            <?php foreach ($availableCoupons as $ac): ?>
                                <option value="<?= (int)$ac['id'] ?>"><?= e($ac['code']) ?> (<?= (float)$ac['discount_percent'] ?>% OFF)</option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <button type="submit" class="btn btn-primary btn-block">Gift Coupon to User</button>
                </form>
            </div>

            <div class="surface-card surface-card-danger">
                <h3 class="text-danger" style="margin-bottom:0.85rem;">Danger Zone: Reset Password</h3>
                <form method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="change_password">
                    <div class="form-group">
                        <label>New Password (Min 6 characters)</label>
                        <input type="password" name="new_password" class="form-control" required minlength="6" placeholder="New password">
                    </div>
                    <button type="submit" class="btn btn-danger" onclick="return confirm('Forcibly reset this user password?')">Reset Password</button>
                </form>
            </div>
        </div>
    </div>

    <div class="surface-card">
        <h3 style="margin-bottom:1rem;">Booking History (<?= count($bookings) ?>)</h3>
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr><th>Code</th><th>Futsal &amp; Court</th><th>Date &amp; Time</th><th>Amount</th><th>Status</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($bookings as $b): ?>
                        <tr>
                            <td><strong><?= e($b['booking_code'] ?: '#' . $b['id']) ?></strong></td>
                            <td><?= e($b['futsal_name']) ?><br><small class="text-muted"><?= e($b['court_name']) ?></small></td>
                            <td><?= date('M j, Y', strtotime($b['booking_date'])) ?> &bull; <?= date('g:i A', strtotime($b['start_time'])) ?></td>
                            <td><strong>Rs. <?= number_format((float)$b['total_amount'], 2) ?></strong></td>
                            <td>
                                <?php if (in_array($b['status'], ['paid', 'confirmed', 'completed'], true)): ?>
                                    <span class="badge badge-success"><?= ucfirst($b['status']) ?></span>
                                <?php elseif ($b['status'] === 'pending'): ?>
                                    <span class="badge badge-warning">Pending</span>
                                <?php else: ?>
                                    <span class="badge badge-danger"><?= ucfirst($b['status']) ?></span>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($bookings)): ?>
                        <tr><td colspan="5" style="text-align:center;" class="text-muted">No bookings available.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>
<?php render_footer('../'); ?>
