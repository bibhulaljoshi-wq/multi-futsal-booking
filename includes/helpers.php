<?php
/**
 * Common application helpers: escaping, URLs, Haversine distance, FCFS expiration, images.
 */

function e(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES, 'UTF-8');
}

function project_base_url(): string
{
    if (PHP_SAPI === 'cli') {
        return 'http://localhost/futsal_booking(document/futsal_booking';
    }
    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    // Strip /admin/..., /owner/..., /api/... to always resolve project root
    $dir = preg_replace('#/(admin|owner|api|includes)/[^/]*$#', '', $script);
    if ($dir === $script) {
        $dir = dirname($script);
    }
    $dir = rtrim($dir, '/');
    return $scheme . '://' . $host . $dir;
}

function base_path(string $relative = ''): string
{
    $script = str_replace('\\', '/', $_SERVER['SCRIPT_NAME'] ?? '');
    $prefix = '';
    if (preg_match('#/(admin|owner|api)/#', $script)) {
        $prefix = '../';
    }
    return $prefix . ltrim($relative, '/');
}

function json_response(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload);
    exit();
}

function flash_set(string $type, string $message): void
{
    $_SESSION['flash_' . $type] = $message;
}

function get_setting(PDO $pdo, string $key, string $default = ''): string
{
    static $cache = [];
    if (isset($cache[$key])) {
        return $cache[$key];
    }
    try {
        $stmt = $pdo->prepare("SELECT setting_value FROM system_settings WHERE setting_key = ?");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        $cache[$key] = ($val !== false && $val !== null) ? (string)$val : $default;
    } catch (Throwable $t) {
        $cache[$key] = $default;
    }
    return $cache[$key];
}

/**
 * Exact Haversine geographical distance in kilometers.
 */
function haversine_distance(float $lat1, float $lon1, float $lat2, float $lon2): float
{
    $earthRadiusKm = 6371.0;
    $dLat = deg2rad($lat2 - $lat1);
    $dLon = deg2rad($lon2 - $lon1);
    $a = sin($dLat / 2) * sin($dLat / 2)
        + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
        * sin($dLon / 2) * sin($dLon / 2);
    $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
    return round($earthRadiusKm * $c, 2);
}

/**
 * Automatically expires overdue FCFS pending reservations and frees slot locks.
 */
function expire_pending_bookings(PDO $pdo): int
{
    static $swept = false;
    if ($swept) {
        return 0;
    }
    $swept = true;

    try {
        $stmt = $pdo->query("
            SELECT id FROM bookings
            WHERE status = 'pending' AND expires_at IS NOT NULL AND expires_at <= NOW()
        ");
        $expiredIds = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (empty($expiredIds)) {
            return 0;
        }

        $placeholders = implode(',', array_fill(0, count($expiredIds), '?'));

        $pdo->prepare("UPDATE bookings SET status = 'expired', payment_status = 'failed' WHERE id IN ($placeholders) AND status = 'pending'")
            ->execute($expiredIds);

        $pdo->prepare("UPDATE booking_slot_locks SET active_flag = NULL WHERE booking_id IN ($placeholders)")
            ->execute($expiredIds);

        $pdo->prepare("UPDATE payments SET status = 'failed' WHERE booking_id IN ($placeholders) AND status = 'pending'")
            ->execute($expiredIds);

        $histStmt = $pdo->prepare("INSERT INTO booking_history (booking_id, old_status, new_status, note) VALUES (?, 'pending', 'expired', 'FCFS temporary reservation hold expired automatically')");
        foreach ($expiredIds as $bid) {
            $histStmt->execute([$bid]);
        }

        return count($expiredIds);
    } catch (Throwable $e) {
        return 0;
    }
}

function get_futsal_cover(array $futsal, string $prefix = ''): string
{
    if (!empty($futsal['cover_image']) && file_exists(dirname(__DIR__) . '/' . ltrim($futsal['cover_image'], '/'))) {
        return $prefix . ltrim($futsal['cover_image'], '/');
    }
    if (!empty($futsal['images'])) {
        $imgs = is_array($futsal['images']) ? $futsal['images'] : json_decode((string)$futsal['images'], true);
        if (is_array($imgs) && !empty($imgs[0])) {
            return $prefix . ltrim($imgs[0], '/');
        }
    }
    return $prefix . 'assets/images/fallback-futsal.jpg';
}

function get_futsal_gallery(array $futsal, string $prefix = ''): array
{
    $list = [];
    if (!empty($futsal['cover_image'])) {
        $list[] = $prefix . ltrim($futsal['cover_image'], '/');
    }
    if (!empty($futsal['images'])) {
        $imgs = is_array($futsal['images']) ? $futsal['images'] : json_decode((string)$futsal['images'], true);
        if (is_array($imgs)) {
            foreach ($imgs as $img) {
                $p = $prefix . ltrim($img, '/');
                if (!in_array($p, $list, true)) {
                    $list[] = $p;
                }
            }
        }
    }
    if (empty($list)) {
        $list[] = $prefix . 'assets/images/fallback-futsal.jpg';
    }
    return $list;
}

function parse_facilities(?string $raw): array
{
    if (empty($raw)) {
        return [];
    }
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        return array_values(array_filter(array_map('trim', $decoded)));
    }
    return array_values(array_filter(array_map('trim', explode(',', $raw))));
}

function slugify(string $text): string
{
    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9-]+/', '-', $text), '-'));
    return $slug ?: 'futsal-' . time();
}
