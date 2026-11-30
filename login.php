<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

if (is_logged_in()) {
    header('Location: ' . role_home_url(current_role() ?? 'customer'));
    exit();
}

$error = '';
$emailVal = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $emailVal = trim((string)($_POST['email'] ?? ''));
    $password = (string)($_POST['password'] ?? '');

    if ($emailVal === '' || $password === '') {
        $error = 'Please enter both email and password.';
    } else {
        // 1. Check unified `users` table (customers, owners, super_admins)
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$emailVal]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            if (($user['status'] ?? 'active') === 'suspended') {
                $error = 'Your account has been suspended. Please contact platform support.';
            } else {
                login_user_session($user);
                $pdo->prepare("UPDATE users SET last_login = CURRENT_TIMESTAMP WHERE id = ?")->execute([$user['id']]);
                header('Location: ' . role_home_url($user['role']));
                exit();
            }
        } else {
            // 2. Fallback check legacy `admins` table for backwards compatibility
            $aStmt = $pdo->prepare("SELECT * FROM admins WHERE email = ? LIMIT 1");
            $aStmt->execute([$emailVal]);
            $admin = $aStmt->fetch();
            if ($admin && password_verify($password, $admin['password'])) {
                $ins = $pdo->prepare("
                    INSERT INTO users (name, email, phone_number, password, role, status, legacy_admin_id)
                    VALUES (?, ?, '9800000000', ?, 'super_admin', 'active', ?)
                    ON DUPLICATE KEY UPDATE role = 'super_admin', legacy_admin_id = VALUES(legacy_admin_id)
                ");
                $ins->execute([$admin['username'], $admin['email'], $admin['password'], $admin['id']]);
                $uStmt = $pdo->prepare("SELECT * FROM users WHERE email = ? LIMIT 1");
                $uStmt->execute([$admin['email']]);
                $syncedUser = $uStmt->fetch();
                login_user_session($syncedUser);
                header('Location: admin/index.php');
                exit();
            }
            $error = 'Invalid email or password.';
        }
    }
}

render_head('Login');
render_navbar('login');
?>
<main class="auth-wrapper">
    <div class="auth-box">
        <div style="text-align:center; margin-bottom:1.5rem;">
            <span class="badge badge-success" style="margin-bottom:0.5rem;"><i class="fa-solid fa-futbol"></i> Multi-Futsal Platform</span>
            <h2>Welcome Back</h2>
            <p class="text-muted">Sign in as a Customer, Futsal Owner, or Super Admin.</p>
        </div>

        <?php render_flash_messages(); ?>
        <?php if ($error): ?>
            <div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <form method="POST">
            <?= csrf_field() ?>
            <div class="form-group">
                <label for="email">Email Address</label>
                <input type="email" id="email" name="email" class="form-control" required value="<?= e($emailVal) ?>" placeholder="you@example.com">
            </div>
            <div class="form-group">
                <div style="display:flex; justify-content:space-between; align-items:center;">
                    <label for="password" style="margin-bottom:0.4rem;">Password</label>
                    <a href="forgot_password.php" style="font-size:0.84rem; margin-bottom:0.4rem;">Forgot password?</a>
                </div>
                <input type="password" id="password" name="password" class="form-control" required placeholder="Enter your password">
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Log In</button>
        </form>

        <p style="text-align:center; margin-top:1.25rem; font-size:0.92rem;" class="text-muted">
            New to FutsalPro? <a href="register.php">Create an account</a> &bull;
            <a href="register.php?role=owner">List your futsal</a>
        </p>
    </div>
</main>
<?php render_footer(); ?>
