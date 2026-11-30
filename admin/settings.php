<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

$settingMeta = [
    'site_name' => ['label' => 'Platform Name', 'type' => 'text', 'default' => 'FutsalPro'],
    'pending_hold_minutes' => ['label' => 'FCFS Pending Reservation Hold (Minutes)', 'type' => 'number', 'default' => '10'],
    'default_cancellation_hours' => ['label' => 'Default Minimum Cancellation Notice (Hours)', 'type' => 'number', 'default' => '6'],
    'default_refund_percentage' => ['label' => 'Default Cancellation Refund Percentage (%)', 'type' => 'number', 'default' => '80'],
    'weekend_multiplier' => ['label' => 'Default Weekend Price Multiplier', 'type' => 'number', 'step' => '0.05', 'default' => '1.25'],
    'peak_multiplier' => ['label' => 'Default Evening Peak Price Multiplier', 'type' => 'number', 'step' => '0.05', 'default' => '1.50'],
    'loyalty_points_per_booking' => ['label' => 'Loyalty Points Awarded Per Confirmed Booking', 'type' => 'number', 'default' => '100'],
];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $upd = $pdo->prepare("
        INSERT INTO system_settings (setting_key, setting_value)
        VALUES (?, ?)
        ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value)
    ");
    foreach ($settingMeta as $key => $cfg) {
        if (isset($_POST['settings'][$key])) {
            $val = trim((string)$_POST['settings'][$key]);
            if ($val !== '') {
                $upd->execute([$key, $val]);
            }
        }
    }
    flash_set('success', 'System settings updated successfully.');
    header('Location: settings.php');
    exit();
}

$rows = $pdo->query("SELECT setting_key, setting_value, description FROM system_settings")->fetchAll();
$current = [];
foreach ($rows as $r) {
    $current[$r['setting_key']] = $r;
}

render_head('System Settings', '../');
render_navbar('admin_settings', '../');
?>
<main class="container" style="padding-bottom:3.5rem; max-width:860px;">
    <div class="page-header">
        <div>
            <h1>Platform System Settings</h1>
            <p class="text-muted">Configure global FCFS hold timers, cancellation rules, dynamic pricing defaults, and loyalty points.</p>
        </div>
        <a href="index.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-arrow-left"></i> Admin Dashboard</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="surface-card">
        <form method="POST">
            <?= csrf_field() ?>
            <?php foreach ($settingMeta as $key => $cfg):
                $val = $current[$key]['setting_value'] ?? $cfg['default'];
                $desc = $current[$key]['description'] ?? '';
            ?>
                <div class="form-group">
                    <label for="set_<?= e($key) ?>"><?= e($cfg['label']) ?></label>
                    <input id="set_<?= e($key) ?>"
                           type="<?= e($cfg['type']) ?>"
                           <?= !empty($cfg['step']) ? 'step="' . e($cfg['step']) . '"' : '' ?>
                           name="settings[<?= e($key) ?>]"
                           class="form-control"
                           required
                           value="<?= e($val) ?>">
                    <?php if ($desc): ?>
                        <small class="text-muted"><?= e($desc) ?></small>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>
            <button type="submit" class="btn btn-primary btn-lg">
                <i class="fa-solid fa-save"></i> Save System Settings
            </button>
        </form>
    </div>
</main>
<?php render_footer('../'); ?>
