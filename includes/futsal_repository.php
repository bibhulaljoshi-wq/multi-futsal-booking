<?php
/**
 * Futsal & Location Repository with Haversine Distance Filtering.
 */

function fetch_approved_futsals(PDO $pdo, array $filters = []): array
{
    $userLat = isset($filters['lat']) && is_numeric($filters['lat']) ? (float)$filters['lat'] : null;
    $userLng = isset($filters['lng']) && is_numeric($filters['lng']) ? (float)$filters['lng'] : null;
    $search = trim((string)($filters['q'] ?? ''));
    $city = trim((string)($filters['city'] ?? ''));
    $area = trim((string)($filters['area'] ?? ''));
    $minPrice = isset($filters['min_price']) && $filters['min_price'] !== '' ? (float)$filters['min_price'] : null;
    $maxPrice = isset($filters['max_price']) && $filters['max_price'] !== '' ? (float)$filters['max_price'] : null;
    $minRating = isset($filters['min_rating']) && $filters['min_rating'] !== '' ? (float)$filters['min_rating'] : null;
    $maxDistance = isset($filters['max_distance']) && $filters['max_distance'] !== '' ? (float)$filters['max_distance'] : null;
    $surface = trim((string)($filters['surface'] ?? ''));
    $facility = trim((string)($filters['facility'] ?? ''));
    $sort = (string)($filters['sort'] ?? ($userLat !== null ? 'nearest' : 'featured'));

    $sql = "
        SELECT
            f.*,
            fl.address_line, fl.area, fl.city, fl.district, fl.latitude, fl.longitude, fl.landmark,
            u.name AS owner_name,
            COUNT(DISTINCT CASE WHEN c.status = 'active' THEN c.id END) AS court_count,
            COALESCE(MIN(CASE WHEN c.status = 'active' THEN c.base_rate END), 0) AS min_price,
            COALESCE(MAX(CASE WHEN c.status = 'active' THEN c.base_rate END), 0) AS max_price
        FROM futsals f
        JOIN futsal_locations fl ON fl.futsal_id = f.id
        JOIN users u ON u.id = f.owner_id
        LEFT JOIN courts c ON c.futsal_id = f.id
        WHERE f.verification_status = 'approved' AND f.is_active = 1
    ";
    $params = [];

    if ($search !== '') {
        $sql .= " AND (f.name LIKE ? OR fl.city LIKE ? OR fl.area LIKE ? OR fl.address_line LIKE ? OR f.description LIKE ?)";
        $like = '%' . $search . '%';
        array_push($params, $like, $like, $like, $like, $like);
    }
    if ($city !== '') {
        $sql .= " AND fl.city LIKE ?";
        $params[] = '%' . $city . '%';
    }
    if ($area !== '') {
        $sql .= " AND fl.area LIKE ?";
        $params[] = '%' . $area . '%';
    }
    if ($surface !== '' && strtolower($surface) !== 'any') {
        $sql .= " AND (f.surface_type = ? OR EXISTS (SELECT 1 FROM courts cs WHERE cs.futsal_id = f.id AND cs.surface_type = ? AND cs.status = 'active'))";
        $params[] = $surface;
        $params[] = $surface;
    }
    if ($minRating !== null && $minRating > 0) {
        $sql .= " AND f.avg_rating >= ?";
        $params[] = $minRating;
    }

    $sql .= " GROUP BY f.id";
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $rows = $stmt->fetchAll();

    $results = [];
    foreach ($rows as $row) {
        $row['min_price'] = (float)$row['min_price'];
        $row['max_price'] = (float)$row['max_price'];
        $row['avg_rating'] = (float)$row['avg_rating'];
        $row['review_count'] = (int)$row['review_count'];
        $row['court_count'] = (int)$row['court_count'];
        $row['facilities_list'] = parse_facilities($row['facilities'] ?? '');
        $row['distance_km'] = ($userLat !== null && $userLng !== null)
            ? haversine_distance($userLat, $userLng, (float)$row['latitude'], (float)$row['longitude'])
            : null;

        if ($minPrice !== null && $row['max_price'] < $minPrice) {
            continue;
        }
        if ($maxPrice !== null && $row['min_price'] > $maxPrice) {
            continue;
        }
        if ($maxDistance !== null && $row['distance_km'] !== null && $row['distance_km'] > $maxDistance) {
            continue;
        }
        if ($facility !== '') {
            $matched = false;
            foreach ($row['facilities_list'] as $fac) {
                if (stripos($fac, $facility) !== false) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched) {
                continue;
            }
        }
        $results[] = $row;
    }

    usort($results, function (array $a, array $b) use ($sort): int {
        return match ($sort) {
            'nearest' => (($a['distance_km'] ?? 99999) <=> ($b['distance_km'] ?? 99999)),
            'cheapest' => ($a['min_price'] <=> $b['min_price']),
            'highest_rated' => ($b['avg_rating'] <=> $a['avg_rating']) ?: ($b['review_count'] <=> $a['review_count']),
            default => ($b['is_featured'] <=> $a['is_featured']) ?: (($a['distance_km'] ?? 99999) <=> ($b['distance_km'] ?? 99999)) ?: ($b['avg_rating'] <=> $a['avg_rating']),
        };
    });

    return $results;
}

function fetch_futsal_detail(PDO $pdo, int $futsalId): ?array
{
    $stmt = $pdo->prepare("
        SELECT f.*, fl.address_line, fl.area, fl.city, fl.district, fl.latitude, fl.longitude, fl.landmark,
               u.name AS owner_name, u.phone_number AS owner_phone
        FROM futsals f
        JOIN futsal_locations fl ON fl.futsal_id = f.id
        JOIN users u ON u.id = f.owner_id
        WHERE f.id = ?
    ");
    $stmt->execute([$futsalId]);
    $futsal = $stmt->fetch();
    if (!$futsal) {
        return null;
    }

    $futsal['facilities_list'] = parse_facilities($futsal['facilities'] ?? '');

    $courtsStmt = $pdo->prepare("SELECT * FROM courts WHERE futsal_id = ? ORDER BY base_rate ASC, id ASC");
    $courtsStmt->execute([$futsalId]);
    $futsal['courts'] = $courtsStmt->fetchAll();

    $ohStmt = $pdo->prepare("SELECT * FROM operating_hours WHERE futsal_id = ? ORDER BY day_of_week ASC");
    $ohStmt->execute([$futsalId]);
    $futsal['operating_hours'] = $ohStmt->fetchAll();

    $revStmt = $pdo->prepare("
        SELECT r.*, u.name AS customer_name
        FROM reviews r
        JOIN users u ON u.id = r.user_id
        WHERE r.futsal_id = ?
        ORDER BY r.created_at DESC
    ");
    $revStmt->execute([$futsalId]);
    $futsal['reviews'] = $revStmt->fetchAll();

    return $futsal;
}

function fetch_distinct_cities(PDO $pdo): array
{
    return $pdo->query("
        SELECT fl.city, COUNT(*) AS venue_count
        FROM futsal_locations fl
        JOIN futsals f ON f.id = fl.futsal_id
        WHERE f.verification_status = 'approved' AND f.is_active = 1
        GROUP BY fl.city
        ORDER BY venue_count DESC, fl.city ASC
    ")->fetchAll();
}

function fetch_distinct_areas(PDO $pdo): array
{
    return $pdo->query("
        SELECT fl.area, fl.city, AVG(fl.latitude) AS lat, AVG(fl.longitude) AS lng, COUNT(*) AS venue_count
        FROM futsal_locations fl
        JOIN futsals f ON f.id = fl.futsal_id
        WHERE f.verification_status = 'approved' AND f.is_active = 1
        GROUP BY fl.area, fl.city
        ORDER BY venue_count DESC, fl.area ASC
    ")->fetchAll();
}
