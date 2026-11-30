<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add_owner') {
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $phone = trim((string)($_POST['phone_number'] ?? ''));
        $city = trim((string)($_POST['city'] ?? 'Kathmandu'));
        $area = trim((string)($_POST['area'] ?? ''));
        $pass = (string)($_POST['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 6) {
            flash_set('error', 'Valid name, email, and 6+ character password are required.');
        } else {
            $chk = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $chk->execute([$email]);
            if ($chk->fetch()) {
                flash_set('error', 'An account with this email already exists.');
            } else {
                $pdo->prepare("
                    INSERT INTO users (name, email, phone_number, password, role, status, city, area)
                    VALUES (?, ?, ?, ?, 'owner', 'active', ?, ?)
                ")->execute([$name, $email, $phone, password_hash($pass, PASSWORD_DEFAULT), $city, $area]);
                flash_set('success', "Futsal owner {$name} created.");
            }
        }
    } elseif ($action === 'toggle_status') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $pdo->prepare("UPDATE users SET status = IF(status = 'active', 'suspended', 'active') WHERE id = ? AND role = 'owner'")
            ->execute([$uid]);
        flash_set('success', 'Owner account status updated.');
    } elseif ($action === 'delete_owner') {
        $uid = (int)($_POST['user_id'] ?? 0);
        $pdo->prepare("DELETE FROM users WHERE id = ? AND role = 'owner'")->execute([$uid]);
        flash_set('success', 'Owner account removed.');
    }

    header('Location: manage_owners.php');
    exit();
}

$owners = $pdo->query("
    SELECT u.*,
           COUNT(DISTINCT f.id) AS futsal_count,
           COUNT(DISTINCT c.id) AS court_count,
           COALESCE(SUM(CASE WHEN b.status IN ('paid','confirmed','completed') THEN b.total_amount ELSE 0 END), 0) AS revenue
    FROM users u
    LEFT JOIN futsals f ON f.owner_id = u.id
    LEFT JOIN courts c ON c.futsal_id = f.id
    LEFT JOIN bookings b ON b.futsal_id = f.id
    WHERE u.role = 'owner'
    GROUP BY u.id
    ORDER BY u.created_at DESC
")->fetchAll();

render_head('Manage Futsal Owners', '../');
render_navbar('admin_owners', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage Futsal Owners</h1>
            <p class="text-muted">Create owner accounts, audit owned futsal venues &amp; revenue, or suspend non-compliant accounts.</p>
        </div>
        <a href="manage_futsals.php" class="btn btn-secondary btn-sm"><i class="fa-solid fa-futbol"></i> Inspect Futsals</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-3" style="align-items:start;">
        <div class="surface-card">
            <h3 style="margin-bottom:1rem;">Add Futsal Owner</h3>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add_owner">
                <div class="form-group">
                    <label>Owner Name *</label>
                    <input type="text" name="name" class="form-control" required placeholder="Owner Full Name">
                </div>
                <div class="form-group">
                    <label>Email Address *</label>
                    <input type="email" name="email" class="form-control" required placeholder="owner@futsal.local">
                </div>
                <div class="form-group">
                    <label>Phone Number *</label>
                    <input type="tel" name="phone_number" class="form-control" required placeholder="98XXXXXXXX">
                </div>
                <div class="grid grid-2" style="gap:0.65rem;">
                    <div class="form-group"><label>City</label><input type="text" name="city" class="form-control" value="Kathmandu"></div>
                    <div class="form-group"><label>Area</label><input type="text" name="area" class="form-control" placeholder="e.g. Baneshwor"></div>
                </div>
                <div class="form-group">
                    <label>Initial Password *</label>
                    <input type="password" name="password" class="form-control" required minlength="6" placeholder="Min 6 characters">
                </div>
                <button type="submit" class="btn btn-primary btn-block">Create Owner Account</button>
            </form>
        </div>

        <div class="surface-card" style="grid-column: span 2;">
            <h3 style="margin-bottom:1rem;">Registered Owners (<?= count($owners) ?>)</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Owner</th>
                            <th>Location</th>
                            <th>Portfolio</th>
                            <th>Revenue</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($owners as $ow): ?>
                            <tr>
                                <td>
                                    <strong><?= e($ow['name']) ?></strong><br>
                                    <small class="text-muted"><?= e($ow['email']) ?><br><?= e($ow['phone_number'] ?? '') ?></small>
                                </td>
                                <td><?= e($ow['area'] ?: '-') ?>, <?= e($ow['city'] ?: 'Kathmandu') ?></td>
                                <td><?= (int)$ow['futsal_count'] ?> futsal(s)<br><small class="text-muted"><?= (int)$ow['court_count'] ?> court(s)</small></td>
                                <td><strong>Rs. <?= number_format((float)$ow['revenue'], 0) ?></strong></td>
                                <td>
                                    <span class="badge <?= $ow['status'] === 'active' ? 'badge-success' : 'badge-danger' ?>">
                                        <?= ucfirst($ow['status']) ?>
                                    </span>
                                </td>
                                <td>
                                    <div style="display:flex; gap:0.35rem;">
                                        <form method="POST" style="display:inline;">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle_status">
                                            <input type="hidden" name="user_id" value="<?= (int)$ow['id'] ?>">
                                            <button type="submit" class="btn btn-outline btn-sm">
                                                <?= $ow['status'] === 'active' ? 'Suspend' : 'Activate' ?>
                                            </button>
                                        </form>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Delete this owner and all their futsals/courts?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_owner">
                                            <input type="hidden" name="user_id" value="<?= (int)$ow['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($owners)): ?>
                            <tr><td colspan="6" style="text-align:center;" class="text-muted">No futsal owners registered.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>
<?php render_footer('../'); ?>
