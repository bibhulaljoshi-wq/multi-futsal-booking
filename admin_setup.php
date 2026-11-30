<?php
require 'db.php';

$email = 'admin@futsal.local';
$password = 'admin123';
$hashed = password_hash($password, PASSWORD_DEFAULT);

$stmt = $pdo->prepare("SELECT id FROM admins WHERE email = ?");
$stmt->execute([$email]);

if($stmt->rowCount() > 0) {
    // Update the existing admin if it got corrupted
    $update = $pdo->prepare("UPDATE admins SET password = ? WHERE email = ?");
    $update->execute([$hashed, $email]);
    echo "<h2 style='color: green; font-family: sans-serif;'>Admin password reset successfully!</h2>";
    echo "<p style='font-family: sans-serif;'>You can now go to <a href='login.php'>Login</a> using <strong>$email</strong> and password <strong>$password</strong></p>";
} else {
    // Force insert a fresh admin profile
    $insert = $pdo->prepare("INSERT INTO admins (username, email, password) VALUES ('System Admin', ?, ?)");
    $insert->execute([$email, $hashed]);
    echo "<h2 style='color: green; font-family: sans-serif;'>Admin account safely hardcoded!</h2>";
    echo "<p style='font-family: sans-serif;'>You can now go to <a href='login.php'>Login</a> using <strong>$email</strong> and password <strong>$password</strong></p>";
}
?>
