<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

if (is_logged_in()) {
    header('Location: ' . role_home_url(current_role() ?? 'customer'));
    exit();
}

$error = '';
$selectedRole = (($_GET['role'] ?? '') === 'owner') ? 'owner' : 'customer';
$name = '';
$email = '';
$phone = '';
$city = 'Kathmandu';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $name = trim((string)($_POST['name'] ?? ''));
    $email = trim((string)($_POST['email'] ?? ''));
    $phone = trim((string)($_POST['phone_number'] ?? ''));
    $city = trim((string)($_POST['city'] ?? 'Kathmandu'));
    $password = (string)($_POST['password'] ?? '');
    $confirm = (string)($_POST['confirm_password'] ?? '');
    $roleInput = ($_POST['account_type'] ?? 'customer') === 'owner' ? 'owner' : 'customer';
    $selectedRole = $roleInput;

    if ($name === '' || $email === '' || $phone === '' || $password === '') {
        $error = 'All required fields must be filled.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } elseif (strlen($password) < 6) {
        $error = 'Password must be at least 6 characters long.';
    } elseif ($password !== $confirm) {
        $error = 'Passwords do not match.';
    } else {
        $chk = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $chk->execute([$email]);
        if ($chk->fetch()) {
            $error = 'An account with this email is already registered.';
        } else {
            $hashed = password_hash($password, PASSWORD_DEFAULT);
            $ins = $pdo->prepare("
                INSERT INTO users (name, email, phone_number, password, role, status, city, loyalty_points)
                VALUES (?, ?, ?, ?, ?, 'active', ?, 0)
            ");
            $ins->execute([$name, $email, $phone, $hashed, $roleInput, $city ?: 'Kathmandu']);
            $newId = (int)$pdo->lastInsertId();

            if ($roleInput === 'customer') {
                $pdo->prepare("INSERT IGNORE INTO user_preferences (user_id, preferred_city) VALUES (?, ?)")
                    ->execute([$newId, $city ?: 'Kathmandu']);
            }

            $uStmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
            $uStmt->execute([$newId]);
            login_user_session($uStmt->fetch());

            if ($roleInput === 'owner') {
                flash_set('success', 'Owner account created! Register your first futsal business to submit for Super Admin approval.');
                header('Location: owner/manage_futsals.php');
            } else {
                flash_set('success', 'Welcome to FutsalPro! Your account is ready.');
                header('Location: dashboard.php');
            }
            exit();
        }
    }
}

render_head('Sign Up');
render_navbar('register');
?>
<main class="auth-wrapper">
    <div class="auth-box">
        <div style="text-align:center; margin-bottom:1.5rem;">
            <h2>Create Your Account</h2>
            <p class="text-muted">Book courts across multiple venues or register your futsal business.</p>
        </div>

        <?php if ($error): ?>
            <div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <form method="POST">
            <?= csrf_field() ?>
            <div class="form-group">
                <label>I am registering as</label>
                <div class="grid grid-2" style="gap:0.65rem;">
                    <label style="display:flex; align-items:center; gap:0.5rem; padding:0.65rem; border:1px solid var(--border); border-radius:8px; cursor:pointer;">
                        <input type="radio" name="account_type" value="customer" <?= $selectedRole === 'customer' ? 'checked' : '' ?>>
                        <span>Player / Customer</span>
                    </label>
                    <label style="display:flex; align-items:center; gap:0.5rem; padding:0.65rem; border:1px solid var(--border); border-radius:8px; cursor:pointer;">
                        <input type="radio" name="account_type" value="owner" <?= $selectedRole === 'owner' ? 'checked' : '' ?>>
                        <span>Futsal Owner</span>
                    </label>
                </div>
            </div>

            <div class="form-group">
                <label for="name">Full Name</label>
                <input type="text" id="name" name="name" class="form-control" required value="<?= e($name) ?>" placeholder="Your full name">
            </div>
            <div class="form-group">
                <label for="email">Email Address</label>
                <input type="email" id="email" name="email" class="form-control" required value="<?= e($email) ?>" placeholder="you@example.com">
            </div>
            <div class="grid grid-2" style="gap:0.75rem;">
                <div class="form-group">
                    <label for="phone_number">Phone Number</label>
                    <input type="tel" id="phone_number" name="phone_number" class="form-control" required value="<?= e($phone) ?>" placeholder="98XXXXXXXX">
                </div>
                <div class="form-group">
                    <label for="city">City</label>
                    <input type="text" id="city" name="city" class="form-control" value="<?= e($city) ?>" placeholder="Kathmandu">
                </div>
            </div>
            <div class="grid grid-2" style="gap:0.75rem;">
                <div class="form-group">
                    <label for="password">Password</label>
                    <input type="password" id="password" name="password" class="form-control" required minlength="6" placeholder="Min 6 characters">
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-control" required minlength="6" placeholder="Repeat password">
                </div>
            </div>
            <button type="submit" class="btn btn-primary btn-block btn-lg">Create Account</button>
        </form>

        <p style="text-align:center; margin-top:1.25rem; font-size:0.92rem;" class="text-muted">
            Already have an account? <a href="login.php">Log in</a>
        </p>
    </div>
</main>
<?php render_footer(); ?>
