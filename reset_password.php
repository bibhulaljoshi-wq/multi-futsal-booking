<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

$token = trim((string)($_GET['token'] ?? $_POST['token'] ?? ''));
$email = trim((string)($_GET['email'] ?? $_POST['email'] ?? ''));
$error = '';
$validRecord = null;

if ($token !== '' && $email !== '') {
    $tokenHash = hash('sha256', $token);
    $stmt = $pdo->prepare("
        SELECT * FROM password_resets
        WHERE email = ? AND token_hash = ? AND used_at IS NULL AND expires_at > NOW()
        LIMIT 1
    ");
    $stmt->execute([$email, $tokenHash]);
    $validRecord = $stmt->fetch();
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $newPass = (string)($_POST['password'] ?? '');
    $confirmPass = (string)($_POST['confirm_password'] ?? '');

    if (!$validRecord) {
        $error = 'Invalid or expired reset link. Please request a new password reset.';
    } elseif (strlen($newPass) < 6) {
        $error = 'Password must be at least 6 characters.';
    } elseif ($newPass !== $confirmPass) {
        $error = 'Passwords do not match.';
    } else {
        $hashed = password_hash($newPass, PASSWORD_DEFAULT);
        $pdo->prepare("UPDATE users SET password = ? WHERE email = ?")->execute([$hashed, $email]);
        // Keep legacy admins table synced if applicable
        $pdo->prepare("UPDATE admins SET password = ? WHERE email = ?")->execute([$hashed, $email]);
        $pdo->prepare("UPDATE password_resets SET used_at = NOW() WHERE id = ?")->execute([$validRecord['id']]);

        flash_set('success', 'Your password has been reset successfully. You can now log in.');
        header('Location: login.php');
        exit();
    }
}

render_head('Reset Password');
render_navbar('login');
?>
<main class="auth-wrapper">
    <div class="auth-box">
        <h2 style="margin-bottom:0.4rem;">Set New Password</h2>
        <p class="text-muted" style="margin-bottom:1.25rem;">Choose a strong password for <?= e($email ?: 'your account') ?>.</p>

        <?php if ($error): ?>
            <div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>

        <?php if (!$validRecord && $_SERVER['REQUEST_METHOD'] !== 'POST'): ?>
            <div class="alert alert-danger"><i class="fa-solid fa-triangle-exclamation"></i><span>This password reset token is invalid or has expired.</span></div>
            <a href="forgot_password.php" class="btn btn-primary btn-block">Request New Reset Link</a>
        <?php else: ?>
            <form method="POST">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <input type="hidden" name="email" value="<?= e($email) ?>">
                <div class="form-group">
                    <label for="password">New Password</label>
                    <input type="password" id="password" name="password" class="form-control" required minlength="6">
                </div>
                <div class="form-group">
                    <label for="confirm_password">Confirm New Password</label>
                    <input type="password" id="confirm_password" name="confirm_password" class="form-control" required minlength="6">
                </div>
                <button type="submit" class="btn btn-primary btn-block">Update Password</button>
            </form>
        <?php endif; ?>
    </div>
</main>
<?php render_footer(); ?>
