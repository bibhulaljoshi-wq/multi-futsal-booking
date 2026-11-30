<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add') {
        $code = strtoupper(trim((string)($_POST['code'] ?? '')));
        $discount = max(1, min(100, (float)($_POST['discount_percent'] ?? 0)));
        $maxDiscount = max(1, (float)($_POST['max_discount'] ?? 0));
        $expiryDate = trim((string)($_POST['expiry_date'] ?? ''));

        $chk = $pdo->prepare("SELECT id FROM coupons WHERE code = ?");
        $chk->execute([$code]);
        if ($chk->fetch()) {
            flash_set('error', 'Coupon code already exists.');
        } else {
            $pdo->prepare("INSERT INTO coupons (code, discount_percent, max_discount, expiry_date, is_active) VALUES (?, ?, ?, ?, 1)")
                ->execute([$code, $discount, $maxDiscount, $expiryDate]);
            flash_set('success', "Coupon {$code} added successfully.");
        }
    } elseif ($action === 'toggle') {
        $id = (int)($_POST['coupon_id'] ?? 0);
        $pdo->prepare("UPDATE coupons SET is_active = 1 - is_active WHERE id = ?")->execute([$id]);
        flash_set('success', 'Coupon status toggled.');
    } elseif ($action === 'delete') {
        $id = (int)($_POST['coupon_id'] ?? 0);
        $pdo->prepare("DELETE FROM coupons WHERE id = ?")->execute([$id]);
        flash_set('success', 'Coupon deleted.');
    }

    header('Location: manage_coupons.php');
    exit();
}

$coupons = $pdo->query("SELECT * FROM coupons ORDER BY created_at DESC")->fetchAll();

render_head('Manage Promo Coupons', '../');
render_navbar('admin_coupons', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage Promo Coupons</h1>
            <p class="text-muted">Create discount vouchers redeemable by players with 1,000+ loyalty points.</p>
        </div>
        <a href="index.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Admin Dashboard</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-3" style="align-items:start;">
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Create New Coupon</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <div class="form-group">
                    <label>Coupon Code *</label>
                    <input type="text" name="code" class="form-control" required placeholder="e.g. FUTSAL25">
                </div>
                <div class="form-group">
                    <label>Discount Percentage (%) *</label>
                    <input type="number" step="0.5" min="1" max="100" name="discount_percent" class="form-control" required placeholder="20">
                </div>
                <div class="form-group">
                    <label>Maximum Discount Cap (Rs.) *</label>
                    <input type="number" step="10" min="10" name="max_discount" class="form-control" required placeholder="500">
                </div>
                <div class="form-group">
                    <label>Expiry Date *</label>
                    <input type="date" name="expiry_date" class="form-control" required min="<?= date('Y-m-d') ?>">
                </div>
                <button type="submit" class="btn btn-primary btn-block">Add Coupon</button>
            </form>
        </div>

        <div class="surface-card" style="grid-column: span 2;">
            <h3 style="margin-bottom:1rem;">Existing Coupons (<?= count($coupons) ?>)</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr><th>Code</th><th>Discount</th><th>Expiry Date</th><th>Status</th><th>Action</th></tr>
                    </thead>
                    <tbody>
                        <?php foreach ($coupons as $c): ?>
                            <tr>
                                <td><strong><?= e($c['code']) ?></strong></td>
                                <td><?= (float)$c['discount_percent'] ?>% (Max Rs. <?= number_format((float)$c['max_discount'], 0) ?>)</td>
                                <td><?= date('M j, Y', strtotime($c['expiry_date'])) ?></td>
                                <td>
                                    <span class="badge <?= (int)$c['is_active'] ? 'badge-success' : 'badge-neutral' ?>">
                                        <?= (int)$c['is_active'] ? 'Active' : 'Inactive' ?>
                                    </span>
                                </td>
                                <td>
                                    <div style="display:flex; gap:0.35rem;">
                                        <form method="POST" style="display:inline;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="coupon_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn btn-outline btn-sm"><?= (int)$c['is_active'] ? 'Disable' : 'Enable' ?></button>
                                        </form>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this coupon permanently?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="coupon_id" value="<?= (int)$c['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($coupons)): ?>
                            <tr><td colspan="5" style="text-align:center;" class="text-muted">No coupons created yet.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>
<?php render_footer('../'); ?>
