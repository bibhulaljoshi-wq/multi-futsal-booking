<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

require_login();
$userId = current_user_id();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (isset($_POST['update_profile'])) {
        $name = trim((string)($_POST['name'] ?? ''));
        $phone = trim((string)($_POST['phone_number'] ?? ''));
        $city = trim((string)($_POST['city'] ?? 'Kathmandu'));
        $area = trim((string)($_POST['area'] ?? ''));
        if ($name !== '') {
            $pdo->prepare("UPDATE users SET name = ?, phone_number = ?, city = ?, area = ? WHERE id = ?")
                ->execute([$name, $phone, $city, $area, $userId]);
            $_SESSION['name'] = $name;
            flash_set('success', 'Profile details updated.');
        }
    } elseif (isset($_POST['update_password'])) {
        $curr = (string)($_POST['current_password'] ?? '');
        $newP = (string)($_POST['new_password'] ?? '');
        $confP = (string)($_POST['confirm_password'] ?? '');

        $stmt = $pdo->prepare("SELECT password FROM users WHERE id = ?");
        $stmt->execute([$userId]);
        $hash = (string)$stmt->fetchColumn();

        if (!password_verify($curr, $hash)) {
            flash_set('error', 'Incorrect current password.');
        } elseif (strlen($newP) < 6) {
            flash_set('error', 'New password must be at least 6 characters.');
        } elseif ($newP !== $confP) {
            flash_set('error', 'New passwords do not match.');
        } else {
            $pdo->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([password_hash($newP, PASSWORD_DEFAULT), $userId]);
            flash_set('success', 'Password changed successfully.');
        }
    }
    header('Location: profile.php');
    exit();
}

$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$userId]);
$user = $stmt->fetch();

render_head('My Profile');
render_navbar('dashboard');
?>
<main class="container" style="max-width:920px; padding-bottom:3rem;">
    <div class="page-header">
        <div>
            <h1>Account &amp; Profile Settings</h1>
            <p class="text-muted">Manage your personal details, city fallback, and account security.</p>
        </div>
        <a href="<?= e(role_home_url(current_role() ?? 'customer')) ?>" class="btn btn-outline btn-sm">Back to Dashboard</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-2" style="align-items:start;">
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Personal Information</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="update_profile" value="1">
                <div class="form-group"><label>Full Name</label><input type="text" name="name" class="form-control" required value="<?= e($user['name']) ?>"></div>
                <div class="form-group"><label>Email</label><input type="email" class="form-control" disabled value="<?= e($user['email']) ?>"></div>
                <div class="form-group"><label>Phone Number</label><input type="tel" name="phone_number" class="form-control" value="<?= e($user['phone_number'] ?? '') ?>"></div>
                <div class="grid grid-2" style="gap:0.75rem;">
                    <div class="form-group"><label>City</label><input type="text" name="city" class="form-control" value="<?= e($user['city'] ?? 'Kathmandu') ?>"></div>
                    <div class="form-group"><label>Area</label><input type="text" name="area" class="form-control" value="<?= e($user['area'] ?? '') ?>"></div>
                </div>
                <p class="text-muted" style="font-size:0.85rem; margin-bottom:1rem;">Loyalty Points: <strong style="color:var(--primary);"><?= (int)$user['loyalty_points'] ?></strong> &bull; Joined <?= date('M j, Y', strtotime($user['created_at'])) ?></p>
                <button type="submit" class="btn btn-primary btn-sm">Save Profile</button>
            </form>
        </div>

        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Security &amp; Password</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="update_password" value="1">
                <div class="form-group"><label>Current Password</label><input type="password" name="current_password" class="form-control" required></div>
                <div class="form-group"><label>New Password</label><input type="password" name="new_password" class="form-control" required minlength="6"></div>
                <div class="form-group"><label>Confirm New Password</label><input type="password" name="confirm_password" class="form-control" required minlength="6"></div>
                <button type="submit" class="btn btn-secondary btn-sm">Update Password</button>
            </form>
        </div>
    </div>
</main>
<?php render_footer(); ?>
