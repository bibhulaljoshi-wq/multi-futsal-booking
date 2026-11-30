<?php
/**
 * Content-Based Filtering Recommendation Engine
 * Weights: Location Suitability 35%, Rating 25%, Price Suitability 20%, Availability & Preferences 20%
 */
require_once __DIR__ . '/futsal_repository.php';
require_once __DIR__ . '/booking_service.php';

function get_user_recommendation_profile(PDO $pdo, ?int $userId, array $overrides = []): array
{
    $profile = [
        'lat' => isset($overrides['lat']) && is_numeric($overrides['lat']) ? (float)$overrides['lat'] : null,
        'lng' => isset($overrides['lng']) && is_numeric($overrides['lng']) ? (float)$overrides['lng'] : null,
        'preferred_city' => $overrides['city'] ?? 'Kathmandu',
        'preferred_area' => $overrides['area'] ?? null,
        'max_distance_km' => isset($overrides['max_distance_km']) ? (float)$overrides['max_distance_km'] : 15.0,
        'budget_min' => isset($overrides['budget_min']) ? (float)$overrides['budget_min'] : 800.0,
        'budget_max' => isset($overrides['budget_max']) ? (float)$overrides['budget_max'] : 1800.0,
        'preferred_time_slot' => $overrides['preferred_time_slot'] ?? 'evening',
        'preferred_surface' => $overrides['preferred_surface'] ?? 'Any',
        'preferred_facilities' => $overrides['preferred_facilities'] ?? [],
        'history_futsal_counts' => [],
        'history_avg_rate' => null,
        'history_surface' => null,
        'date' => $overrides['date'] ?? date('Y-m-d'),
    ];

    if ($userId) {
        $prefStmt = $pdo->prepare("SELECT * FROM user_preferences WHERE user_id = ?");
        $prefStmt->execute([$userId]);
        $pref = $prefStmt->fetch();
        if ($pref) {
            if ($profile['lat'] === null && $pref['preferred_lat'] !== null) {
                $profile['lat'] = (float)$pref['preferred_lat'];
                $profile['lng'] = (float)$pref['preferred_lng'];
            }
            $profile['preferred_city'] = $overrides['city'] ?? ($pref['preferred_city'] ?: 'Kathmandu');
            $profile['preferred_area'] = $overrides['area'] ?? $pref['preferred_area'];
            $profile['max_distance_km'] = (float)($pref['max_distance_km'] ?: 15.0);
            $profile['budget_min'] = (float)($pref['budget_min'] ?: 800.0);
            $profile['budget_max'] = (float)($pref['budget_max'] ?: 1800.0);
            $profile['preferred_time_slot'] = $pref['preferred_time_slot'] ?: 'evening';
            $profile['preferred_surface'] = $pref['preferred_surface'] ?: 'Any';
            $profile['preferred_facilities'] = parse_facilities($pref['preferred_facilities'] ?? '');
        } else {
            $uStmt = $pdo->prepare("SELECT city, area, latitude, longitude FROM users WHERE id = ?");
            $uStmt->execute([$userId]);
            $uRow = $uStmt->fetch();
            if ($uRow) {
                if ($profile['lat'] === null && $uRow['latitude'] !== null) {
                    $profile['lat'] = (float)$uRow['latitude'];
                    $profile['lng'] = (float)$uRow['longitude'];
                }
                if (!empty($uRow['city'])) {
                    $profile['preferred_city'] = $uRow['city'];
                }
                if (!empty($uRow['area'])) {
                    $profile['preferred_area'] = $uRow['area'];
                }
            }
        }

        // Learn from actual past bookings of this customer
        $histStmt = $pdo->prepare("
            SELECT b.futsal_id, c.surface_type, c.base_rate, HOUR(b.start_time) AS start_hour, COUNT(*) AS cnt
            FROM bookings b
            JOIN courts c ON c.id = b.court_id
            WHERE b.user_id = ? AND b.status IN ('paid','confirmed','completed')
            GROUP BY b.futsal_id, c.surface_type, c.base_rate, HOUR(b.start_time)
        ");
        $histStmt->execute([$userId]);
        $histRows = $histStmt->fetchAll();

        if (!empty($histRows)) {
            $rateSum = 0.0;
            $rateCnt = 0;
            $surfCounts = [];
            foreach ($histRows as $hr) {
                $fid = (int)$hr['futsal_id'];
                $cnt = (int)$hr['cnt'];
                $profile['history_futsal_counts'][$fid] = ($profile['history_futsal_counts'][$fid] ?? 0) + $cnt;
                $rateSum += ((float)$hr['base_rate']) * $cnt;
                $rateCnt += $cnt;
                $surfCounts[$hr['surface_type']] = ($surfCounts[$hr['surface_type']] ?? 0) + $cnt;
            }
            if ($rateCnt > 0) {
                $profile['history_avg_rate'] = $rateSum / $rateCnt;
                // Blend budget center with historical spending when user hasn't customized preferences
                if (!$pref) {
                    $profile['budget_min'] = max(400.0, $profile['history_avg_rate'] * 0.75);
                    $profile['budget_max'] = $profile['history_avg_rate'] * 1.25;
                }
            }
            if (!empty($surfCounts)) {
                arsort($surfCounts);
                $profile['history_surface'] = (string)array_key_first($surfCounts);
            }
        }
    }

    return $profile;
}

function get_personalized_recommendations(PDO $pdo, ?int $userId, array $overrides = [], int $limit = 6): array
{
    $profile = get_user_recommendation_profile($pdo, $userId, $overrides);
    $futsals = fetch_approved_futsals($pdo, [
        'lat' => $profile['lat'],
        'lng' => $profile['lng'],
    ]);

    $targetDate = $profile['date'];
    $scored = [];

    foreach ($futsals as $f) {
        if ((int)$f['court_count'] === 0) {
            continue;
        }

        $reasons = [];

        // 1. Location Suitability (35%) -> normalized [0, 1]
        $maxDist = max(1.0, (float)$profile['max_distance_km']);
        if ($f['distance_km'] !== null) {
            $dist = (float)$f['distance_km'];
            $locScore = max(0.0, min(1.0, 1.0 - ($dist / ($maxDist * 1.35))));
            if ($dist <= 3.0) {
                $reasons[] = "Very close to you ({$dist} km away)";
            } elseif ($dist <= $maxDist) {
                $reasons[] = "Within your {$maxDist} km radius ({$dist} km)";
            }
        } else {
            // Fallback city / area match when geolocation is unavailable
            $locScore = 0.45;
            if (!empty($profile['preferred_area']) && stripos((string)$f['area'], $profile['preferred_area']) !== false) {
                $locScore = 0.95;
                $reasons[] = "Matches your preferred area ({$f['area']})";
            } elseif (strcasecmp((string)$f['city'], (string)$profile['preferred_city']) === 0) {
                $locScore = 0.80;
                $reasons[] = "Located in {$f['city']}";
            }
        }

        // 2. Rating Score (25%) -> normalized [0, 1]
        if ((int)$f['review_count'] > 0) {
            $ratingScore = max(0.0, min(1.0, ((float)$f['avg_rating']) / 5.0));
            if ($f['avg_rating'] >= 4.0) {
                $reasons[] = sprintf("Highly rated (%.1f/5 from %d reviews)", $f['avg_rating'], $f['review_count']);
            }
        } else {
            // Honest neutral prior when no customer reviews exist yet
            $ratingScore = 0.60;
        }

        // 3. Price Suitability (20%) -> normalized [0, 1]
        $venuePrice = $f['min_price'];
        $bMin = $profile['budget_min'];
        $bMax = max($bMin + 100.0, $profile['budget_max']);
        $bMid = ($bMin + $bMax) / 2.0;

        if ($venuePrice >= $bMin && $venuePrice <= $bMax) {
            // Closer to budget midpoint or cheaper within budget gets high score
            $halfSpan = max(1.0, ($bMax - $bMin) / 2.0);
            $priceScore = 1.0 - (abs($venuePrice - $bMid) / ($halfSpan * 2.5));
            $priceScore = max(0.70, min(1.0, $priceScore));
            $reasons[] = "Fits your budget (from Rs. " . number_format($venuePrice, 0) . "/hr)";
        } elseif ($venuePrice < $bMin) {
            $priceScore = 0.92;
            $reasons[] = "Great value rate (from Rs. " . number_format($venuePrice, 0) . "/hr)";
        } else {
            $overRatio = ($venuePrice - $bMax) / max(1.0, $bMax);
            $priceScore = max(0.05, 0.70 - $overRatio);
        }

        // 4. Availability & Feature Match (20%) -> normalized [0, 1]
        $courtsStmt = $pdo->prepare("SELECT * FROM courts WHERE futsal_id = ? AND status = 'active'");
        $courtsStmt->execute([$f['id']]);
        $courts = $courtsStmt->fetchAll();

        $totalSlots = 0;
        $openSlots = 0;
        $sampleAvailableSlots = [];
        $prefHourRange = match ($profile['preferred_time_slot']) {
            'morning'   => [6, 11],
            'afternoon' => [12, 16],
            'evening'   => [17, 20],
            'night'     => [20, 22],
            default     => [6, 22],
        };
        $prefTimeOpen = 0;

        foreach ($courts as $c) {
            $slots = get_court_slots_for_date($pdo, (int)$c['id'], $targetDate);
            foreach ($slots as $sl) {
                if ($sl['is_past']) {
                    continue;
                }
                $totalSlots++;
                if ($sl['available']) {
                    $openSlots++;
                    $h = (int)substr($sl['start_time'], 0, 2);
                    if ($h >= $prefHourRange[0] && $h <= $prefHourRange[1]) {
                        $prefTimeOpen++;
                    }
                    if (count($sampleAvailableSlots) < 4) {
                        $sampleAvailableSlots[] = [
                            'court_id' => (int)$c['id'],
                            'court_name' => $c['name'],
                            'start_time' => $sl['start_time'],
                            'label' => $sl['label'],
                            'rate' => $sl['dynamic_rate'],
                        ];
                    }
                }
            }
        }

        $availRatio = $totalSlots > 0 ? ($openSlots / $totalSlots) : 0.0;
        $prefTimeBonus = $prefTimeOpen > 0 ? 0.20 : 0.0;

        // Surface & Facilities content similarity
        $surfaceMatch = 0.0;
        $targetSurface = ($profile['preferred_surface'] && $profile['preferred_surface'] !== 'Any')
            ? $profile['preferred_surface']
            : ($profile['history_surface'] ?? '');
        if ($targetSurface !== '' && strcasecmp($targetSurface, (string)$f['surface_type']) === 0) {
            $surfaceMatch = 0.15;
            $reasons[] = "Has your preferred {$f['surface_type']} surface";
        }

        $facOverlap = 0.0;
        if (!empty($profile['preferred_facilities']) && !empty($f['facilities_list'])) {
            $matches = count(array_intersect(
                array_map('strtolower', $profile['preferred_facilities']),
                array_map('strtolower', $f['facilities_list'])
            ));
            $facOverlap = 0.15 * ($matches / count($profile['preferred_facilities']));
            if ($matches > 0) {
                $reasons[] = "Includes $matches of your preferred facilities";
            }
        }

        if ($openSlots > 0) {
            $reasons[] = "$openSlots open slot(s) available on " . date('M j', strtotime($targetDate));
        }
        if (!empty($profile['history_futsal_counts'][(int)$f['id']])) {
            $reasons[] = "Matches your previous booking history";
        }

        $availabilityScore = max(0.0, min(1.0, ($availRatio * 0.65) + $prefTimeBonus + $surfaceMatch + $facOverlap));

        // Exact weighted sum (35% + 25% + 20% + 20% = 100%)
        $finalNormalized = ($locScore * 0.35)
            + ($ratingScore * 0.25)
            + ($priceScore * 0.20)
            + ($availabilityScore * 0.20);

        $f['recommendation_score'] = round($finalNormalized * 100, 1);
        $f['score_breakdown'] = [
            'location'     => round($locScore * 100, 1),
            'rating'       => round($ratingScore * 100, 1),
            'price'        => round($priceScore * 100, 1),
            'availability' => round($availabilityScore * 100, 1),
        ];
        $f['reasons'] = !empty($reasons) ? array_slice(array_values(array_unique($reasons)), 0, 3) : ['Balanced match across location, rate, and availability'];
        $f['open_slots_count'] = $openSlots;
        $f['available_slots'] = $sampleAvailableSlots;

        $scored[] = $f;
    }

    usort($scored, fn(array $a, array $b): int => $b['recommendation_score'] <=> $a['recommendation_score']);
    return array_slice($scored, 0, $limit);
}
