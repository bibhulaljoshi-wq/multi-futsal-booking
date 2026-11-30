<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/booking_service.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['owner']);
$ownerId = current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    $bookingId = (int)($_POST['booking_id'] ?? 0);

    // Verify ownership
    $chk = $pdo->prepare("
        SELECT b.*, f.owner_id
        FROM bookings b
        JOIN futsals f ON f.id = b.futsal_id
        WHERE b.id = ? AND f.owner_id = ?
    ");
    $chk->execute([$bookingId, $ownerId]);
    $bk = $chk->fetch();

    if (!$bk) {
        flash_set('error', 'Booking not found or unauthorized.');
    } elseif ($action === 'cancel') {
        $res = cancel_booking_with_policy($pdo, $bookingId, $ownerId, 'owner', trim((string)($_POST['reason'] ?? 'Cancelled by venue owner')));
        flash_set($res['ok'] ? 'success' : 'error', $res['ok'] ? $res['message'] : $res['error']);
    } elseif ($action === 'confirm_cash' && $bk['status'] === 'pending') {
        if ($bk['expires_at'] && strtotime($bk['expires_at']) <= time()) {
            expire_pending_bookings($pdo);
            flash_set('error', 'This temporary hold already expired before confirmation.');
        } else {
            $pdo->beginTransaction();
            $pdo->prepare("
                UPDATE bookings
                SET status = 'confirmed', payment_status = 'paid', confirmed_at = NOW(), expires_at = NULL
                WHERE id = ? AND status = 'pending'
            ")->execute([$bookingId]);
            $pdo->prepare("
                INSERT INTO payments (booking_id, user_id, amount, payment_method, status, transaction_id, gateway_reference, paid_at)
                VALUES (?, ?, ?, 'cash_at_venue', 'paid', ?, ?, NOW())
            ")->execute([$bookingId, $bk['user_id'], $bk['total_amount'], 'CASH-' . $bookingId . '-' . time(), 'OWNER-CONFIRMED']);
            $pdo->prepare("INSERT INTO booking_history (booking_id, old_status, new_status, changed_by, note) VALUES (?, 'pending', 'confirmed', ?, 'Confirmed manually by futsal owner (cash/desk)')")
                ->execute([$bookingId, $ownerId]);
            $pdo->commit();
            flash_set('success', "Booking {$bk['booking_code']} confirmed!");
        }
    } elseif ($action === 'mark_completed' && in_array($bk['status'], ['paid', 'confirmed'], true)) {
        $pdo->beginTransaction();
        $pdo->prepare("UPDATE bookings SET status = 'completed' WHERE id = ?")->execute([$bookingId]);
        $pdo->prepare("INSERT INTO booking_history (booking_id, old_status, new_status, changed_by, note) VALUES (?, ?, 'completed', ?, 'Match marked completed by owner')")
            ->execute([$bookingId, $bk['status'], $ownerId]);
        $pdo->commit();
        flash_set('success', "Booking {$bk['booking_code']} marked completed.");
    }

    header('Location: manage_bookings.php');
    exit();
}

$fStmt = $pdo->prepare("SELECT id, name FROM futsals WHERE owner_id = ? ORDER BY name ASC");
$fStmt->execute([$ownerId]);
$myFutsals = $fStmt->fetchAll();

$filterFutsal = isset($_GET['futsal_id']) && is_numeric($_GET['futsal_id']) ? (int)$_GET['futsal_id'] : 0;
$filterStatus = trim((string)($_GET['status'] ?? ''));
$filterDate = trim((string)($_GET['date'] ?? ''));

$sql = "
    SELECT b.*, u.name AS customer_name, u.phone_number AS customer_phone,
           f.name AS futsal_name, c.name AS court_name
    FROM bookings b
    JOIN futsals f ON f.id = b.futsal_id
    JOIN courts c ON c.id = b.court_id
    JOIN users u ON u.id = b.user_id
    WHERE f.owner_id = ?
";
$params = [$ownerId];

if ($filterFutsal > 0) {
    $sql .= " AND b.futsal_id = ?";
    $params[] = $filterFutsal;
}
if ($filterStatus !== '' && in_array($filterStatus, ['pending', 'paid', 'confirmed', 'completed', 'cancelled', 'expired'], true)) {
    $sql .= " AND b.status = ?";
    $params[] = $filterStatus;
}
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $filterDate)) {
    $sql .= " AND b.booking_date = ?";
    $params[] = $filterDate;
}

$sql .= " ORDER BY b.booking_date DESC, b.start_time DESC, b.id DESC LIMIT 150";
$stmt = $pdo->prepare($sql);
$stmt->execute($params);
$bookings = $stmt->fetchAll();

render_head('Manage Bookings', '../');
render_navbar('owner_bookings', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Venue Bookings</h1>
            <p class="text-muted">View and manage FCFS reservations, confirm desk payments, and process cancellations across your courts.</p>
        </div>
        <a href="index.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Owner Dashboard</a>
    </div>

    <?php render_flash_messages(); ?>

    <!-- Filter Bar -->
    <form method="GET" class="surface-card" style="margin-bottom:1.5rem; display:grid; grid-template-columns:repeat(auto-fit, minmax(170px, 1fr)); gap:0.75rem; align-items:end;">
        <div>
            <label style="font-size:0.82rem; font-weight:600; display:block; margin-bottom:0.25rem;">Futsal</label>
            <select name="futsal_id" class="form-control">
                <option value="">All My Futsals</option>
                <?php foreach ($myFutsals as $f): ?>
                    <option value="<?= (int)$f['id'] ?>" <?= $filterFutsal === (int)$f['id'] ? 'selected' : '' ?>><?= e($f['name']) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label style="font-size:0.82rem; font-weight:600; display:block; margin-bottom:0.25rem;">Status</label>
            <select name="status" class="form-control">
                <option value="">All Statuses</option>
                <?php foreach (['pending', 'paid', 'confirmed', 'completed', 'cancelled', 'expired'] as $st): ?>
                    <option value="<?= $st ?>" <?= $filterStatus === $st ? 'selected' : '' ?>><?= ucfirst($st) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div>
            <label style="font-size:0.82rem; font-weight:600; display:block; margin-bottom:0.25rem;">Match Date</label>
            <input type="date" name="date" class="form-control" value="<?= e($filterDate) ?>">
        </div>
        <div style="display:flex; gap:0.5rem;">
            <button type="submit" class="btn btn-primary" style="flex:1;">Filter</button>
            <a href="manage_bookings.php" class="btn btn-outline">Reset</a>
        </div>
    </form>

    <div class="surface-card">
        <div class="table-responsive">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Code &amp; FCFS</th>
                        <th>Customer</th>
                        <th>Futsal &amp; Court</th>
                        <th>Schedule</th>
                        <th>Amount</th>
                        <th>Status</th>
                        <th>Actions</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bookings as $b): ?>
                        <tr>
                            <td>
                                <strong><?= e($b['booking_code'] ?: '#' . $b['id']) ?></strong><br>
                                <small class="text-muted"><?= date('M j, H:i:s', strtotime($b['requested_at'] ?? $b['created_at'])) ?></small>
                            </td>
                            <td>
                                <strong><?= e($b['customer_name']) ?></strong><br>
                                <small class="text-muted"><?= e($b['customer_phone'] ?? '') ?></small>
                            </td>
                            <td>
                                <strong><?= e($b['futsal_name']) ?></strong><br>
                                <small class="text-muted"><?= e($b['court_name']) ?></small>
                            </td>
                            <td>
                                <?= date('M j, Y', strtotime($b['booking_date'])) ?><br>
                                <small class="text-muted"><?= date('g:i A', strtotime($b['start_time'])) ?> – <?= date('g:i A', strtotime($b['end_time'])) ?></small>
                            </td>
                            <td>
                                <strong>Rs. <?= number_format((float)$b['total_amount'], 2) ?></strong>
                                <?php if ((float)$b['refund_amount'] > 0): ?>
                                    <br><small class="text-danger">Refunded Rs. <?= number_format((float)$b['refund_amount'], 0) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (in_array($b['status'], ['paid', 'confirmed', 'completed'], true)): ?>
                                    <span class="badge badge-success"><?= ucfirst($b['status']) ?></span>
                                <?php elseif ($b['status'] === 'pending'): ?>
                                    <span class="badge badge-warning">Pending Hold</span>
                                    <?php if (!empty($b['expires_at'])): ?>
                                        <br><small class="text-muted">Exp <?= date('g:i A', strtotime($b['expires_at'])) ?></small>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span class="badge badge-danger"><?= ucfirst($b['status']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div style="display:flex; gap:0.35rem; flex-wrap:wrap;">
                                    <?php if ($b['status'] === 'pending'): ?>
                                        <form method="POST" style="display:inline;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="confirm_cash">
                                            <input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>">
                                            <button type="submit" class="btn btn-primary btn-sm">Confirm Paid</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (in_array($b['status'], ['paid', 'confirmed'], true)): ?>
                                        <form method="POST" style="display:inline;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="mark_completed">
                                            <input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>">
                                            <button type="submit" class="btn btn-secondary btn-sm">Complete</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if (in_array($b['status'], ['pending', 'paid', 'confirmed'], true)): ?>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Cancel this booking and release the FCFS slot?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="cancel">
                                            <input type="hidden" name="booking_id" value="<?= (int)$b['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Cancel</button>
                                        </form>
                                    <?php else: ?>
                                        <span class="text-muted">-</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (empty($bookings)): ?>
                        <tr><td colspan="7" style="text-align:center;" class="text-muted">No bookings match your filters.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</main>
<?php render_footer('../'); ?>
