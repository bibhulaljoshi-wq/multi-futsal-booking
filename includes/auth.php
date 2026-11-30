<?php
/**
 * Authentication & Role-Based Access Control (RBAC) Middleware
 */

function normalize_role(?string $role): ?string
{
    if ($role === 'admin') {
        return 'super_admin';
    }
    if ($role === 'user') {
        return 'customer';
    }
    return $role;
}

function is_logged_in(): bool
{
    return !empty($_SESSION['user_id']);
}

function current_user_id(): ?int
{
    return isset($_SESSION['user_id']) ? (int)$_SESSION['user_id'] : null;
}

function current_role(): ?string
{
    return isset($_SESSION['role']) ? normalize_role($_SESSION['role']) : null;
}

function login_user_session(array $userRow): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_regenerate_id(true);
    }
    $role = normalize_role($userRow['role'] ?? 'customer');
    $_SESSION['user_id'] = (int)$userRow['id'];
    $_SESSION['role'] = $role;
    $_SESSION['name'] = $userRow['name'] ?? ($userRow['username'] ?? 'User');
    $_SESSION['email'] = $userRow['email'] ?? '';
    $_SESSION['legacy_admin_id'] = !empty($userRow['legacy_admin_id']) ? (int)$userRow['legacy_admin_id'] : null;
}

function role_home_url(string $role, string $prefix = ''): string
{
    return match (normalize_role($role)) {
        'super_admin' => $prefix . 'admin/index.php',
        'owner'       => $prefix . 'owner/index.php',
        default       => $prefix . 'dashboard.php',
    };
}

function require_login(bool $isJson = false): void
{
    if (!is_logged_in()) {
        if ($isJson) {
            json_response(['error' => 'Authentication required. Please log in.'], 401);
        }
        header('Location: ' . base_path('login.php'));
        exit();
    }
}

function require_role(array $allowedRoles, bool $isJson = false): void
{
    require_login($isJson);
    $role = current_role();
    $normalizedAllowed = array_map('normalize_role', $allowedRoles);
    if (!in_array($role, $normalizedAllowed, true)) {
        if ($isJson) {
            json_response(['error' => 'Access denied. Insufficient permissions for this resource.'], 403);
        }
        flash_set('error', 'Access denied: you do not have permission to view that page.');
        header('Location: ' . role_home_url($role ?? 'customer', base_path('')));
        exit();
    }
}

function require_futsal_ownership(PDO $pdo, int $futsalId, bool $isJson = false): array
{
    require_role(['owner', 'super_admin'], $isJson);
    $stmt = $pdo->prepare("SELECT * FROM futsals WHERE id = ?");
    $stmt->execute([$futsalId]);
    $futsal = $stmt->fetch();
    if (!$futsal) {
        if ($isJson) {
            json_response(['error' => 'Futsal business not found.'], 404);
        }
        flash_set('error', 'Futsal not found.');
        header('Location: ' . role_home_url(current_role() ?? 'customer', base_path('')));
        exit();
    }
    if (current_role() === 'owner' && (int)$futsal['owner_id'] !== current_user_id()) {
        if ($isJson) {
            json_response(['error' => 'Unauthorized: you do not own this futsal business.'], 403);
        }
        flash_set('error', 'You can only manage your own futsal businesses.');
        header('Location: ' . base_path('owner/index.php'));
        exit();
    }
    return $futsal;
}
