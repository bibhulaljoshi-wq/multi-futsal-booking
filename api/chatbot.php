<?php
require_once __DIR__ . '/../includes/init.php';
require_once __DIR__ . '/../includes/futsal_repository.php';
require_once __DIR__ . '/../includes/recommendations.php';
require_once __DIR__ . '/../includes/booking_service.php';

if ($_SERVER['REQUEST_METHOD'] === 'GET') {
    $sessionKey = session_id();
    $userId = current_user_id();
    if ($userId) {
        $stmt = $pdo->prepare("SELECT role, message, metadata, created_at FROM chatbot_conversations WHERE user_id = ? OR session_key = ? ORDER BY id ASC LIMIT 50");
        $stmt->execute([$userId, $sessionKey]);
    } else {
        $stmt = $pdo->prepare("SELECT role, message, metadata, created_at FROM chatbot_conversations WHERE session_key = ? ORDER BY id ASC LIMIT 50");
        $stmt->execute([$sessionKey]);
    }
    json_response(['ok' => true, 'messages' => $stmt->fetchAll()]);
}

require_csrf(true);

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) {
    $input = $_POST;
}

$message = trim((string)($input['message'] ?? ''));
$confirmDraft = !empty($input['confirm_booking']);
$lat = isset($input['lat']) && is_numeric($input['lat']) ? (float)$input['lat'] : null;
$lng = isset($input['lng']) && is_numeric($input['lng']) ? (float)$input['lng'] : null;
$userId = current_user_id();
$role = current_role();
$sessionKey = session_id();

if ($message === '' && !$confirmDraft) {
    json_response(['ok' => false, 'error' => 'Please enter a message.'], 400);
}

function log_chat_turn(PDO $pdo, string $sessionKey, ?int $userId, string $role, string $msg, ?string $intent = null, array $meta = []): void
{
    try {
        $pdo->prepare("INSERT INTO chatbot_conversations (session_key, user_id, role, message, intent, metadata) VALUES (?, ?, ?, ?, ?, ?)")
            ->execute([$sessionKey, $userId, $role, $msg, $intent, !empty($meta) ? json_encode($meta) : null]);
    } catch (Throwable $e) {
        // Non-fatal logging fallback
    }
}

function parse_target_date_from_text(string $lower): string
{
    if (preg_match('/\b(20\d{2}-\d{2}-\d{2})\b/', $lower, $m)) {
        return $m[1];
    }
    if (str_contains($lower, 'tomorrow')) {
        return date('Y-m-d', strtotime('+1 day'));
    }
    if (str_contains($lower, 'today')) {
        return date('Y-m-d');
    }
    foreach (['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'] as $day) {
        if (str_contains($lower, $day)) {
            $todayName = strtolower(date('l'));
            return ($todayName === $day) ? date('Y-m-d') : date('Y-m-d', strtotime("next $day"));
        }
    }
    return date('Y-m-d');
}

function parse_preferred_hours_from_text(string $lower): array
{
    if (preg_match('/\b(\d{1,2})\s*(am|pm)\b/i', $lower, $m)) {
        $hr = (int)$m[1];
        $ampm = strtolower($m[2]);
        if ($ampm === 'pm' && $hr < 12) $hr += 12;
        if ($ampm === 'am' && $hr === 12) $hr = 0;
        return [$hr, $hr + 1];
    }
    if (str_contains($lower, 'morning')) return [6, 11];
    if (str_contains($lower, 'afternoon')) return [12, 16];
    if (str_contains($lower, 'evening')) return [17, 20];
    if (str_contains($lower, 'night')) return [19, 21];
    return [6, 21];
}

function call_configured_llm(string $userMsg, array $groundTruth): ?string
{
    $provider = strtolower((string)env('AI_PROVIDER', ''));
    $geminiKey = env('GEMINI_API_KEY');
    $openaiKey = env('OPENAI_API_KEY');

    if (!$provider) {
        if ($geminiKey) $provider = 'gemini';
        elseif ($openaiKey) $provider = 'openai';
    }

    $systemPrompt = "You are the FutsalPro AI Assistant. Answer concisely and helpfully using ONLY the verified database JSON below. Never invent venues, courts, prices, slots, or confirm a booking on your own. If the user wants to book, explain the exact price and tell them to click Confirm Booking.\n\nDATABASE_GROUND_TRUTH:\n" . json_encode($groundTruth);

    if ($provider === 'gemini' && $geminiKey && function_exists('curl_init')) {
        $model = env('GEMINI_MODEL', 'gemini-2.0-flash');
        $url = "https://generativelanguage.googleapis.com/v1beta/models/{$model}:generateContent?key=" . urlencode($geminiKey);
        $body = [
            'contents' => [
                ['role' => 'user', 'parts' => [['text' => $systemPrompt . "\n\nCustomer question: " . $userMsg]]]
            ],
            'generationConfig' => ['temperature' => 0.2, 'maxOutputTokens' => 350],
        ];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($body),
            CURLOPT_TIMEOUT => 12,
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res && $code >= 200 && $code < 300) {
            $json = json_decode($res, true);
            $txt = $json['candidates'][0]['content']['parts'][0]['text'] ?? null;
            if ($txt) return trim($txt);
        }
    }

    if ($provider === 'openai' && $openaiKey && function_exists('curl_init')) {
        $model = env('OPENAI_MODEL', 'gpt-4o-mini');
        $ch = curl_init('https://api.openai.com/v1/chat/completions');
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'Authorization: Bearer ' . $openaiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode([
                'model' => $model,
                'temperature' => 0.2,
                'max_tokens' => 350,
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userMsg],
                ],
            ]),
            CURLOPT_TIMEOUT => 12,
        ]);
        $res = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($res && $code >= 200 && $code < 300) {
            $json = json_decode($res, true);
            $txt = $json['choices'][0]['message']['content'] ?? null;
            if ($txt) return trim($txt);
        }
    }

    return null;
}

// 1. Handle explicit booking confirmation for staged draft
$lower = strtolower($message);
if ($confirmDraft || (isset($_SESSION['chat_booking_draft']) && preg_match('/^(yes|confirm|book it|proceed|lock it)\b/i', $lower))) {
    if (!$userId || $role !== 'customer') {
        $reply = 'Please log in with a customer account first so I can safely create your FCFS reservation.';
        log_chat_turn($pdo, $sessionKey, $userId, 'user', $message ?: 'Confirm booking', 'booking_confirm_auth_required');
        log_chat_turn($pdo, $sessionKey, $userId, 'assistant', $reply, 'booking_confirm_auth_required');
        json_response(['ok' => true, 'reply' => $reply, 'actions' => [['label' => 'Log In', 'url' => 'login.php']]]);
    }
    $draft = $_SESSION['chat_booking_draft'] ?? null;
    if (!$draft) {
        $reply = 'There is no pending slot selection to confirm. Tell me which futsal, date, and hour you would like to reserve first.';
        json_response(['ok' => true, 'reply' => $reply]);
    }

    log_chat_turn($pdo, $sessionKey, $userId, 'user', $message ?: 'Confirm booking', 'confirm_booking');
    $res = create_fcfs_booking($pdo, $userId, (int)$draft['court_id'], $draft['date'], $draft['start_time'], (int)$draft['hours']);
    unset($_SESSION['chat_booking_draft']);

    if ($res['ok']) {
        $reply = "Confirmed! Reservation {$res['booking_code']} at {$draft['futsal_name']} ({$draft['court_name']}) on {$draft['date']} at {$draft['start_time']} is held for {$res['hold_minutes']} minutes under FCFS. Total: Rs. " . number_format($res['total_amount'], 2) . ".";
        $actions = [['label' => 'Pay Now', 'url' => 'pay.php?ids=' . $res['booking_id']]];
        log_chat_turn($pdo, $sessionKey, $userId, 'assistant', $reply, 'booking_created', ['booking_id' => $res['booking_id']]);
        json_response(['ok' => true, 'reply' => $reply, 'actions' => $actions]);
    } else {
        $reply = "I could not lock that slot: {$res['error']}";
        log_chat_turn($pdo, $sessionKey, $userId, 'assistant', $reply, 'booking_conflict');
        json_response(['ok' => true, 'reply' => $reply]);
    }
}

log_chat_turn($pdo, $sessionKey, $userId, 'user', $message);

// 2. Analyze user message & fetch REAL database facts
$targetDate = parse_target_date_from_text($lower);
[$hourMin, $hourMax] = parse_preferred_hours_from_text($lower);

$allFutsals = fetch_approved_futsals($pdo, ['lat' => $lat, 'lng' => $lng]);
$matchedLocation = '';
foreach ($allFutsals as $f) {
    foreach ([$f['city'], $f['area'], $f['name']] as $token) {
        if ($token && stripos($message, $token) !== false) {
            $matchedLocation = $token;
            break 2;
        }
    }
}
// Partial area keywords
foreach (['kathmandu', 'lalitpur', 'patan', 'bhaktapur', 'thamel', 'maharajgunj', 'jhamsikhel', 'boudha', 'suryabinayak'] as $kw) {
    if (str_contains($lower, $kw)) {
        $matchedLocation = $kw;
        break;
    }
}

$filteredFutsals = $allFutsals;
if ($matchedLocation !== '') {
    $filteredFutsals = array_values(array_filter($allFutsals, function ($f) use ($matchedLocation) {
        $haystack = strtolower($f['name'] . ' ' . $f['city'] . ' ' . $f['area'] . ' ' . $f['address_line']);
        if (str_contains($matchedLocation, 'patan')) {
            return str_contains($haystack, 'patan') || str_contains($haystack, 'lalitpur');
        }
        return str_contains($haystack, strtolower($matchedLocation));
    }));
}

$intent = 'search';
$actions = [];
$fallbackReply = '';
$groundTruth = ['target_date' => $targetDate];

if (str_contains($lower, 'cancel') || str_contains($lower, 'refund') || str_contains($lower, 'policy')) {
    $intent = 'cancellation_policy';
    $policies = array_map(fn($f) => [
        'futsal' => $f['name'],
        'hours_before' => (int)$f['cancellation_policy_hours'],
        'refund_pct' => (float)$f['refund_percentage'],
    ], $allFutsals);
    $groundTruth['policies'] = $policies;
    $lines = ["Here is how cancellations work on FutsalPro:"];
    $lines[] = "• Pending holds expire automatically after 10 minutes if unpaid, releasing the slot back immediately.";
    foreach ($policies as $p) {
        $lines[] = "• {$p['futsal']}: Cancel at least {$p['hours_before']} hours before kickoff for a {$p['refund_pct']}% refund.";
    }
    $fallbackReply = implode("\n", $lines);
    $actions[] = ['label' => 'Manage My Bookings', 'url' => 'dashboard.php'];
} elseif (str_contains($lower, 'my booking') || str_contains($lower, 'booking status') || str_contains($lower, 'history')) {
    $intent = 'my_bookings';
    if (!$userId) {
        $fallbackReply = 'Please log in to view your upcoming, pending, or past bookings.';
        $actions[] = ['label' => 'Log In', 'url' => 'login.php'];
    } else {
        $bStmt = $pdo->prepare("
            SELECT b.booking_code, f.name AS futsal_name, c.name AS court_name, b.booking_date, b.start_time, b.end_time, b.total_amount, b.status
            FROM bookings b
            JOIN futsals f ON f.id = b.futsal_id
            JOIN courts c ON c.id = b.court_id
            WHERE b.user_id = ?
            ORDER BY b.booking_date DESC, b.start_time DESC
            LIMIT 5
        ");
        $bStmt->execute([$userId]);
        $myB = $bStmt->fetchAll();
        $groundTruth['my_bookings'] = $myB;
        if (empty($myB)) {
            $fallbackReply = 'You do not have any bookings yet. Ask me to find an available court to get started!';
            $actions[] = ['label' => 'Explore Futsals', 'url' => 'explore.php'];
        } else {
            $lines = ['Your latest bookings:'];
            foreach ($myB as $b) {
                $lines[] = "• {$b['booking_code']}: {$b['futsal_name']} ({$b['court_name']}) on {$b['booking_date']} at " . date('g:i A', strtotime($b['start_time'])) . " — Rs. " . number_format((float)$b['total_amount'], 0) . " [{$b['status']}]";
            }
            $fallbackReply = implode("\n", $lines);
            $actions[] = ['label' => 'Open Dashboard', 'url' => 'dashboard.php'];
        }
    }
} elseif (str_contains($lower, 'recommend') || str_contains($lower, 'best') || str_contains($lower, 'suggest')) {
    $intent = 'recommend';
    $recs = get_personalized_recommendations($pdo, $userId, ['lat' => $lat, 'lng' => $lng, 'date' => $targetDate], 3);
    $groundTruth['recommendations'] = array_map(fn($r) => [
        'id' => $r['id'], 'name' => $r['name'], 'area' => $r['area'], 'city' => $r['city'],
        'score' => $r['recommendation_score'], 'min_price' => $r['min_price'], 'reasons' => $r['reasons'],
    ], $recs);
    $lines = ["Top recommended futsals for you on {$targetDate}:"];
    foreach ($recs as $r) {
        $lines[] = "• {$r['name']} ({$r['area']}, {$r['city']}) — {$r['recommendation_score']}% Match | From Rs. " . number_format($r['min_price'], 0) . "/hr (" . implode(', ', $r['reasons']) . ")";
        $actions[] = ['label' => 'Book ' . $r['name'], 'url' => 'book.php?futsal_id=' . $r['id']];
    }
    $fallbackReply = implode("\n", $lines);
} elseif (str_contains($lower, 'loyalty') || str_contains($lower, 'point') || str_contains($lower, 'coupon') || str_contains($lower, 'esewa') || str_contains($lower, 'pay')) {
    $intent = 'faq';
    $fallbackReply = "FutsalPro Payment & Loyalty FAQ:\n• Payments support eSewa Sandbox, Khalti/Card checkout, and verified local confirmation.\n• Every paid booking earns 100 Loyalty Points. At 1,000 points you unlock a 50% off reward coupon (and can redeem promo codes like WELCOME20).\n• Unpaid slots are held for 10 minutes under FCFS before releasing automatically.";
    $actions[] = ['label' => 'Book a Court', 'url' => 'book.php'];
} else {
    // Search, Cheapest, Compare, Nearby, Availability, or Staging a Booking Draft
    $isCheapest = str_contains($lower, 'cheap') || str_contains($lower, 'lowest') || str_contains($lower, 'budget') || str_contains($lower, 'price') || str_contains($lower, 'compare');
    $isNearby = str_contains($lower, 'near') || str_contains($lower, 'closest') || str_contains($lower, 'distance');
    $wantsBook = str_contains($lower, 'book ') || str_contains($lower, 'reserve ') || str_contains($lower, 'hold ');

    $candidates = !empty($filteredFutsals) ? $filteredFutsals : $allFutsals;
    if ($isCheapest) {
        usort($candidates, fn($a, $b) => $a['min_price'] <=> $b['min_price']);
        $intent = 'cheapest_compare';
    } elseif ($isNearby && $lat !== null && $lng !== null) {
        usort($candidates, fn($a, $b) => ($a['distance_km'] ?? 9999) <=> ($b['distance_km'] ?? 9999));
        $intent = 'nearby';
    }

    $matchedVenues = [];
    foreach (array_slice($candidates, 0, 3) as $f) {
        $cStmt = $pdo->prepare("SELECT * FROM courts WHERE futsal_id = ? AND status = 'active' ORDER BY base_rate ASC");
        $cStmt->execute([$f['id']]);
        $courts = $cStmt->fetchAll();

        $availList = [];
        foreach ($courts as $c) {
            $slots = get_court_slots_for_date($pdo, (int)$c['id'], $targetDate, 1);
            foreach ($slots as $sl) {
                $h = (int)substr($sl['start_time'], 0, 2);
                if ($sl['available'] && $h >= $hourMin && $h <= $hourMax) {
                    $availList[] = [
                        'court_id' => (int)$c['id'],
                        'court_name' => $c['name'],
                        'start_time' => $sl['start_time'],
                        'label' => $sl['label'],
                        'rate' => $sl['dynamic_rate'],
                    ];
                }
            }
        }
        $matchedVenues[] = [
            'id' => (int)$f['id'],
            'name' => $f['name'],
            'area' => $f['area'],
            'city' => $f['city'],
            'distance_km' => $f['distance_km'],
            'min_price' => $f['min_price'],
            'max_price' => $f['max_price'],
            'court_count' => $f['court_count'],
            'available_slots' => array_slice($availList, 0, 4),
        ];
    }

    $groundTruth['venues'] = $matchedVenues;
    $_SESSION['chat_last_venues'] = $matchedVenues;

    if ($wantsBook && !empty($matchedVenues) && !empty($matchedVenues[0]['available_slots'])) {
        $v = $matchedVenues[0];
        $slot = $v['available_slots'][0];
        $_SESSION['chat_booking_draft'] = [
            'futsal_id' => $v['id'],
            'futsal_name' => $v['name'],
            'court_id' => $slot['court_id'],
            'court_name' => $slot['court_name'],
            'date' => $targetDate,
            'start_time' => $slot['start_time'],
            'hours' => 1,
            'rate' => $slot['rate'],
        ];
        $intent = 'stage_booking';
        $fallbackReply = "I found an available slot to reserve:\n• Venue: {$v['name']} ({$v['area']}, {$v['city']})\n• Court: {$slot['court_name']}\n• Date & Time: {$targetDate} ({$slot['label']})\n• Dynamic Price: Rs. " . number_format($slot['rate'], 2) . "\n\nPlease confirm if you want me to lock this slot under FCFS.";
        $actions = [
            ['label' => 'Confirm & Lock Slot', 'type' => 'confirm_booking'],
            ['label' => 'Open Booking Page', 'url' => "book.php?futsal_id={$v['id']}&court_id={$slot['court_id']}&date={$targetDate}&time={$slot['start_time']}"],
        ];
    } else {
        $header = $isCheapest
            ? "Here are the available futsals ranked from cheapest on {$targetDate}:"
            : "I found " . count($matchedVenues) . " futsal venue(s) matching your request for {$targetDate}:";
        $lines = [$header];
        foreach ($matchedVenues as $v) {
            $distStr = $v['distance_km'] !== null ? " ({$v['distance_km']} km away)" : '';
            $slotPreview = !empty($v['available_slots'])
                ? implode(', ', array_map(fn($s) => "{$s['label']} @ Rs. " . number_format($s['rate'], 0), array_slice($v['available_slots'], 0, 2)))
                : 'No slots open in that window';
            $lines[] = "• {$v['name']} — {$v['area']}, {$v['city']}{$distStr} | Base Rs. " . number_format($v['min_price'], 0) . "/hr+ | Open: {$slotPreview}";
            $actions[] = ['label' => 'Book ' . $v['name'], 'url' => "book.php?futsal_id={$v['id']}&date={$targetDate}"];
        }
        $lines[] = "\nWant me to compare them side-by-side or hold the best slot for you?";
        $fallbackReply = implode("\n", $lines);
    }
}

$llmReply = call_configured_llm($message, $groundTruth);
$finalReply = $llmReply ?: $fallbackReply;

log_chat_turn($pdo, $sessionKey, $userId, 'assistant', $finalReply, $intent, ['actions' => $actions]);

json_response([
    'ok' => true,
    'intent' => $intent,
    'reply' => $finalReply,
    'used_llm' => (bool)$llmReply,
    'actions' => $actions,
]);
