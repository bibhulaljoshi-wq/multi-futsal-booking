<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/layout.php';

require_role(['super_admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'add_user') {
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $phone = trim((string)($_POST['phone_number'] ?? ''));
        $city = trim((string)($_POST['city'] ?? 'Kathmandu'));
        $pass = (string)($_POST['password'] ?? '');

        if ($name === '' || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($pass) < 6) {
            flash_set('error', 'Valid name, email, and 6+ character password required.');
        } else {
            $chk = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $chk->execute([$email]);
            if ($chk->fetch()) {
                flash_set('error', 'Email is already registered.');
            } else {
                $pdo->prepare("INSERT INTO users (name, email, phone_number, password, role, status, city, loyalty_points) VALUES (?, ?, ?, ?, 'customer', 'active', ?, 0)")
                    ->execute([$name, $email, $phone, password_hash($pass, PASSWORD_DEFAULT), $city]);
                flash_set('success', 'Customer added successfully.');
            }
        }
    } elseif ($action === 'edit_user') {
        $id = (int)($_POST['user_id'] ?? 0);
        $name = trim((string)($_POST['name'] ?? ''));
        $email = trim((string)($_POST['email'] ?? ''));
        $phone = trim((string)($_POST['phone_number'] ?? ''));
        $city = trim((string)($_POST['city'] ?? 'Kathmandu'));
        $status = in_array($_POST['status'] ?? '', ['active', 'suspended'], true) ? $_POST['status'] : 'active';

        if (!empty($_POST['password'])) {
            $pdo->prepare("UPDATE users SET name = ?, email = ?, phone_number = ?, city = ?, status = ?, password = ? WHERE id = ?")
                ->execute([$name, $email, $phone, $city, $status, password_hash($_POST['password'], PASSWORD_DEFAULT), $id]);
        } else {
            $pdo->prepare("UPDATE users SET name = ?, email = ?, phone_number = ?, city = ?, status = ? WHERE id = ?")
                ->execute([$name, $email, $phone, $city, $status, $id]);
        }
        flash_set('success', 'User updated successfully.');
    } elseif ($action === 'delete_user') {
        $id = (int)($_POST['user_id'] ?? 0);
        if ($id === current_user_id()) {
            flash_set('error', 'You cannot delete your active Super Admin account.');
        } else {
            $pdo->prepare("DELETE FROM users WHERE id = ?")->execute([$id]);
            flash_set('success', 'User deleted successfully.');
        }
    }

    header('Location: manage_users.php');
    exit();
}

$users = $pdo->query("
    SELECT * FROM users
    WHERE role = 'customer'
    ORDER BY loyalty_points DESC, created_at DESC
")->fetchAll();

render_head('Manage Customers', '../');
render_navbar('admin_users', '../');
?>
<main class="container" style="padding-bottom:3.5rem;">
    <div class="page-header">
        <div>
            <h1>Manage Customers</h1>
            <p class="text-muted">View registered players, loyalty points, reward coupons, and account status.</p>
        </div>
        <a href="manage_owners.php" class="btn btn-outline btn-sm"><i class="fa-solid fa-user-tie"></i> View Futsal Owners</a>
    </div>

    <?php render_flash_messages(); ?>

    <div class="grid grid-3" style="align-items:start;">
        <div class="surface-card">
            <h3 id="form_title" style="margin-bottom:1rem;">Add New Customer</h3>
            <form method="POST" id="userForm">
                <?= csrf_field() ?>
                <input type="hidden" name="action" id="form_action" value="add_user">
                <input type="hidden" name="user_id" id="form_user_id" value="">

                <div class="form-group">
                    <label>Full Name *</label>
                    <input type="text" name="name" id="form_name" class="form-control" required placeholder="Customer Name">
                </div>
                <div class="form-group">
                    <label>Email Address *</label>
                    <input type="email" name="email" id="form_email" class="form-control" required placeholder="player@example.com">
                </div>
                <div class="grid grid-2" style="gap:0.65rem;">
                    <div class="form-group">
                        <label>Phone *</label>
                        <input type="tel" name="phone_number" id="form_phone_number" class="form-control" required placeholder="98XXXXXXXX">
                    </div>
                    <div class="form-group">
                        <label>City</label>
                        <input type="text" name="city" id="form_city" class="form-control" value="Kathmandu">
                    </div>
                </div>
                <div class="form-group" id="status_group" style="display:none;">
                    <label>Account Status</label>
                    <select name="status" id="form_status" class="form-control">
                        <option value="active">Active</option>
                        <option value="suspended">Suspended</option>
                    </select>
                </div>
                <div class="form-group">
                    <label>Password <small class="text-muted" id="password_hint" style="display:none;">(Leave blank to keep unchanged)</small></label>
                    <input type="password" name="password" id="form_password" class="form-control" required minlength="6" placeholder="Min 6 characters">
                </div>
                <div style="display:flex; gap:0.5rem;">
                    <button type="submit" class="btn btn-primary" id="form_submit_btn" style="flex:1;">Add Customer</button>
                    <button type="button" class="btn btn-outline" id="form_cancel_btn" style="display:none;" onclick="resetUserForm()">Cancel</button>
                </div>
            </form>
        </div>

        <div class="surface-card col-span-2">
            <h3 style="margin-bottom:1rem;">Registered Customers (<?= count($users) ?>)</h3>
            <div class="table-responsive">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Player</th>
                            <th>Contact</th>
                            <th>Points</th>
                            <th>Status</th>
                            <th>Joined</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($users as $u): ?>
                            <tr>
                                <td><strong><?= e($u['name']) ?></strong></td>
                                <td><?= e($u['email']) ?><br><small class="text-muted"><?= e($u['phone_number'] ?? '-') ?></small></td>
                                <td><span class="badge badge-success"><i class="fa-solid fa-star"></i> <?= (int)$u['loyalty_points'] ?></span></td>
                                <td><span class="badge <?= ($u['status'] ?? 'active') === 'active' ? 'badge-success' : 'badge-danger' ?>"><?= ucfirst($u['status'] ?? 'active') ?></span></td>
                                <td><?= date('M j, Y', strtotime($u['created_at'])) ?></td>
                                <td>
                                    <div style="display:flex; gap:0.3rem; flex-wrap:wrap;">
                                        <a href="user_profile.php?id=<?= (int)$u['id'] ?>" class="btn btn-secondary btn-sm">Profile</a>
                                        <button type="button" class="btn btn-outline btn-sm" onclick='editUser(<?= json_encode([
                                            "id" => (int)$u["id"],
                                            "name" => $u["name"],
                                            "email" => $u["email"],
                                            "phone_number" => $u["phone_number"],
                                            "city" => $u["city"] ?? "Kathmandu",
                                            "status" => $u["status"] ?? "active"
                                        ]) ?>)'>Edit</button>
                                        <form method="POST" style="display:inline;" onsubmit="return confirm('Permanently delete this customer and their history?')">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="delete_user">
                                            <input type="hidden" name="user_id" value="<?= (int)$u['id'] ?>">
                                            <button type="submit" class="btn btn-danger btn-sm">Delete</button>
                                        </form>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (empty($users)): ?>
                            <tr><td colspan="6" style="text-align:center;" class="text-muted">No customers registered.</td></tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<script>
function editUser(user) {
    document.getElementById('form_title').innerText = 'Edit Customer';
    document.getElementById('form_action').value = 'edit_user';
    document.getElementById('form_user_id').value = user.id;
    document.getElementById('form_name').value = user.name;
    document.getElementById('form_email').value = user.email;
    document.getElementById('form_phone_number').value = user.phone_number || '';
    document.getElementById('form_city').value = user.city || 'Kathmandu';
    document.getElementById('form_status').value = user.status || 'active';
    document.getElementById('status_group').style.display = 'block';
    document.getElementById('form_password').required = false;
    document.getElementById('form_password').value = '';
    document.getElementById('password_hint').style.display = 'inline';
    document.getElementById('form_submit_btn').innerText = 'Update Customer';
    document.getElementById('form_cancel_btn').style.display = 'inline-block';
    window.scrollTo({ top: 0, behavior: 'smooth' });
}
function resetUserForm() {
    document.getElementById('form_title').innerText = 'Add New Customer';
    document.getElementById('form_action').value = 'add_user';
    document.getElementById('form_user_id').value = '';
    document.getElementById('userForm').reset();
    document.getElementById('status_group').style.display = 'none';
    document.getElementById('form_password').required = true;
    document.getElementById('password_hint').style.display = 'none';
    document.getElementById('form_submit_btn').innerText = 'Add Customer';
    document.getElementById('form_cancel_btn').style.display = 'none';
}
</script>
<?php render_footer('../'); ?>
