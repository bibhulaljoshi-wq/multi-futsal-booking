<?php
require_once __DIR__ . '/includes/init.php';
require_once __DIR__ . '/includes/layout.php';

$error = '';
$info = '';
$demoResetLink = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $email = trim((string)($_POST['email'] ?? ''));

    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Please enter a valid email address.';
    } else {
        $stmt = $pdo->prepare("SELECT id, email FROM users WHERE email = ? LIMIT 1");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user) {
            $rawToken = bin2hex(random_bytes(24));
            $tokenHash = hash('sha256', $rawToken);
            $expiresAt = date('Y-m-d H:i:s', time() + 1800);

            $pdo->prepare("DELETE FROM password_resets WHERE email = ?")->execute([$email]);
            $pdo->prepare("INSERT INTO password_resets (email, token_hash, expires_at) VALUES (?, ?, ?)")
                ->execute([$email, $tokenHash, $expiresAt]);

            $resetUrl = project_base_url() . '/reset_password.php?token=' . urlencode($rawToken) . '&email=' . urlencode($email);
            $demoResetLink = $resetUrl;
        }
        $info = 'If that email is registered, a password reset link valid for 30 minutes has been generated.';
    }
}

render_head('Forgot Password');
render_navbar('login');
?>
<main class="auth-wrapper">
    <div class="auth-box">
        <h2 style="margin-bottom:0.4rem;">Forgot Password</h2>
        <p class="text-muted" style="margin-bottom:1.25rem;">Enter your account email to generate a secure password reset token.</p>

        <?php if ($error): ?>
            <div class="alert alert-danger"><i class="fa-solid fa-circle-exclamation"></i><span><?= e($error) ?></span></div>
        <?php endif; ?>
        <?php if ($info): ?>
            <div class="alert alert-success"><i class="fa-solid fa-envelope-circle-check"></i><span><?= e($info) ?></span></div>
        <?php endif; ?>
        <?php if ($demoResetLink): ?>
            <div class="alert alert-warning" style="flex-direction:column; align-items:flex-start;">
                <strong><i class="fa-solid fa-key"></i> Localhost Mail Preview (Dev Mode):</strong>
                <a href="<?= e($demoResetLink) ?>" style="word-break:break-all; font-size:0.85rem;"><?= e($demoResetLink) ?></a>
            </div>
        <?php endif; ?>

        <form method="POST">
            <?= csrf_field() ?>
            <div class="form-group">
                <label for="email">Registered Email Address</label>
                <input type="email" id="email" name="email" class="form-control" required placeholder="you@example.com">
            </div>
            <button type="submit" class="btn btn-primary btn-block">Request Password Reset</button>
        </form>

        <p style="text-align:center; margin-top:1.25rem; font-size:0.9rem;">
            <a href="login.php"><i class="fa-solid fa-arrow-left"></i> Back to Login</a>
        </p>
    </div>
</main>
<?php render_footer(); ?>
