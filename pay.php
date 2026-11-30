<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/booking_service.php';
require_once __DIR__ . '/includes/layout.php';

require_role(['customer']);

$rawIds = [];
if (isset($_GET['ids'])) {
    $rawIds = explode(',', (string)$_GET['ids']);
} elseif (isset($_GET['id'])) {
    $rawIds = [(string)$_GET['id']];
}

$bookingIds = array_values(array_filter(array_map('intval', $rawIds)));
if (empty($bookingIds)) {
    flash_set('error', 'No pending booking specified for payment.');
    header('Location: dashboard.php');
    exit();
}

$placeholders = implode(',', array_fill(0, count($bookingIds), '?'));
$params = array_merge($bookingIds, [current_user_id()]);
$stmt = $pdo->prepare("
    SELECT b.*, c.name AS court_name, f.name AS futsal_name, fl.area, fl.city
    FROM bookings b
    JOIN courts c ON c.id = b.court_id
    JOIN futsals f ON f.id = b.futsal_id
    JOIN futsal_locations fl ON fl.futsal_id = f.id
    WHERE b.id IN ($placeholders) AND b.user_id = ? AND b.status = 'pending'
");
$stmt->execute($params);
$bookings = $stmt->fetchAll();

if (empty($bookings)) {
    flash_set('error', 'Reservation not found, already paid, or expired.');
    header('Location: dashboard.php');
    exit();
}

// Handle direct simulated/local checkout submission securely via POST + CSRF
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['instant_pay'])) {
    require_csrf();
    $method = in_array($_POST['payment_method'] ?? '', ['esewa_sandbox', 'khalti_mock', 'card_mock'], true)
        ? $_POST['payment_method']
        : 'esewa_sandbox';
    $ref = strtoupper($method) . '-' . time() . '-' . strtoupper(bin2hex(random_bytes(3)));
    $res = confirm_booking_payment($pdo, array_column($bookings, 'id'), current_user_id(), $method, $ref, ['mode' => 'local_verified']);
    if ($res['ok']) {
        $msg = "Payment confirmed! {$res['confirmed_count']} booking(s) locked and confirmed. Earned {$res['points_earned']} loyalty points.";
        if (!empty($res['reward_coupon'])) {
            $msg .= " Milestone unlocked! 50% off coupon: {$res['reward_coupon']}";
        }
        flash_set('success', $msg);
        header('Location: dashboard.php');
        exit();
    }
    flash_set('error', $res['error']);
    header('Location: dashboard.php');
    exit();
}

$totalAmount = array_sum(array_map(fn($b) => (float)$b['total_amount'], $bookings));
$earliestExpiry = null;
foreach ($bookings as $bk) {
    if (!empty($bk['expires_at'])) {
        $ts = strtotime($bk['expires_at']);
        if ($earliestExpiry === null || $ts < $earliestExpiry) {
            $earliestExpiry = $ts;
        }
    }
}

$esewaUrl = env('ESEWA_URL', 'https://rc-epay.esewa.com.np/api/epay/main/v2/form');
$productCode = env('ESEWA_PRODUCT_CODE', 'EPAYTEST');
$secret = env('ESEWA_SECRET', '8gBm/:&EnhH.1/q');
$txUuid = 'FP_' . implode('-', array_column($bookings, 'id')) . '_' . time();
$baseUrl = project_base_url();
$successUrl = $baseUrl . '/payment_success.php?oid=' . implode(',', array_column($bookings, 'id'));
$failureUrl = $baseUrl . '/payment_failed.php?booking_id=' . (int)$bookings[0]['id'];
$message = "total_amount={$totalAmount},transaction_uuid={$txUuid},product_code={$productCode}";
$signature = base64_encode(hash_hmac('sha256', $message, $secret, true));

// Log or update single pending payment attempt without duplicating rows on page reload
foreach ($bookings as $bk) {
    $chkPay = $pdo->prepare("SELECT id FROM payments WHERE booking_id = ? AND status = 'pending' LIMIT 1");
    $chkPay->execute([$bk['id']]);
    $pendingPayId = $chkPay->fetchColumn();
    if ($pendingPayId) {
        $pdo->prepare("UPDATE payments SET amount = ?, transaction_id = ? WHERE id = ?")
            ->execute([$bk['total_amount'], $txUuid, $pendingPayId]);
    } else {
        $pdo->prepare("INSERT INTO payments (booking_id, user_id, amount, payment_method, status, transaction_id) VALUES (?, ?, ?, 'esewa', 'pending', ?)")
            ->execute([$bk['id'], current_user_id(), $bk['total_amount'], $txUuid]);
    }
}

render_head('Complete Payment');
render_navbar('dashboard');
?>
<main class="container" style="max-width:780px; padding:2rem 1.25rem 3.5rem;">
    <div class="surface-card">
        <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:0.75rem; margin-bottom:1.25rem;">
            <div>
                <h1>Complete Booking Payment</h1>
                <p class="text-muted">Your court slot is temporarily reserved under FCFS.</p>
            </div>
            <?php if ($earliestExpiry): ?>
                <span class="badge badge-warning" style="font-size:0.9rem; padding:0.45rem 0.85rem;">
                    <i class="fa-solid fa-hourglass-half"></i> Hold expires in <span id="holdTimer">--:--</span>
                </span>
            <?php endif; ?>
        </div>

        <div class="table-responsive" style="margin-bottom:1.5rem;">
            <table class="data-table">
                <thead>
                    <tr>
                        <th>Ref</th>
                        <th>Futsal &amp; Court</th>
                        <th>Date &amp; Time</th>
                        <th>Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($bookings as $bk): ?>
                        <tr>
                            <td><strong><?= e($bk['booking_code'] ?: '#' . $bk['id']) ?></strong></td>
                            <td><?= e($bk['futsal_name']) ?><br><small class="text-muted"><?= e($bk['court_name']) ?> &bull; <?= e($bk['area']) ?></small></td>
                            <td><?= date('M j, Y', strtotime($bk['booking_date'])) ?><br><small class="text-muted"><?= date('g:i A', strtotime($bk['start_time'])) ?> – <?= date('g:i A', strtotime($bk['end_time'])) ?></small></td>
                            <td><strong>Rs. <?= number_format((float)$bk['total_amount'], 2) ?></strong></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div style="display:flex; justify-content:space-between; align-items:center; padding:1rem; background:var(--secondary); border-radius:var(--radius-sm); margin-bottom:1.5rem;">
            <strong>Total Payable</strong>
            <strong style="font-size:1.35rem; color:var(--primary);">Rs. <?= number_format($totalAmount, 2) ?></strong>
        </div>

        <div class="grid grid-2" style="gap:1rem;">
            <!-- External eSewa Sandbox Form -->
            <form action="<?= e($esewaUrl) ?>" method="POST" class="surface-card" style="box-shadow:none;">
                <h3 style="font-size:1.05rem; margin-bottom:0.4rem;">eSewa ePay v2 Sandbox</h3>
                <p class="text-muted" style="font-size:0.84rem; margin-bottom:1rem;">Redirect to official eSewa test gateway.</p>
                <input type="hidden" name="amount" value="<?= e((string)$totalAmount) ?>">
                <input type="hidden" name="tax_amount" value="0">
                <input type="hidden" name="total_amount" value="<?= e((string)$totalAmount) ?>">
                <input type="hidden" name="transaction_uuid" value="<?= e($txUuid) ?>">
                <input type="hidden" name="product_code" value="<?= e($productCode) ?>">
                <input type="hidden" name="product_service_charge" value="0">
                <input type="hidden" name="product_delivery_charge" value="0">
                <input type="hidden" name="success_url" value="<?= e($successUrl) ?>">
                <input type="hidden" name="failure_url" value="<?= e($failureUrl) ?>">
                <input type="hidden" name="signed_field_names" value="total_amount,transaction_uuid,product_code">
                <input type="hidden" name="signature" value="<?= e($signature) ?>">
                <button type="submit" class="btn btn-primary btn-block"><i class="fa-solid fa-wallet"></i> Pay via eSewa Sandbox</button>
            </form>

            <!-- Local Verified Instant Gateway -->
            <form method="POST" class="surface-card" style="box-shadow:none;">
                <?= csrf_field() ?>
                <input type="hidden" name="instant_pay" value="1">
                <h3 style="font-size:1.05rem; margin-bottom:0.4rem;">Instant Checkout Verification</h3>
                <p class="text-muted" style="font-size:0.84rem; margin-bottom:0.75rem;">Verify payment locally when testing offline or if eSewa sandbox is unavailable.</p>
                <div class="form-group" style="margin-bottom:0.75rem;">
                    <select name="payment_method" class="form-control">
                        <option value="esewa_sandbox">eSewa Wallet (Simulated)</option>
                        <option value="khalti_mock">Khalti Wallet (Simulated)</option>
                        <option value="card_mock">Debit / Credit Card (Simulated)</option>
                    </select>
                </div>
                <button type="submit" class="btn btn-secondary btn-block"><i class="fa-solid fa-check-double"></i> Confirm &amp; Pay Instantly</button>
            </form>
        </div>
    </div>
</main>
<?php if ($earliestExpiry): ?>
<script>
const expTs = <?= (int)$earliestExpiry ?> * 1000;
function tickHold() {
    const diff = Math.max(0, Math.floor((expTs - Date.now()) / 1000));
    const m = String(Math.floor(diff / 60)).padStart(2, '0');
    const s = String(diff % 60).padStart(2, '0');
    document.getElementById('holdTimer').textContent = `${m}:${s}`;
    if (diff === 0) {
        alert('Your FCFS hold timer expired and the slot was released.');
        window.location.href = 'dashboard.php';
    }
}
tickHold();
setInterval(tickHold, 1000);
</script>
<?php endif; ?>
<?php render_footer(); ?>
