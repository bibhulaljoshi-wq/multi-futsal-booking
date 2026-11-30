<?php
/**
 * FCFS Transactional Booking Service, Slot Engine, Dynamic Pricing, & Policy Cancellations.
 */

function calculate_slot_pricing(PDO $pdo, array $court, string $date, string $startTime, int $hours = 1): array
{
    $hours = max(1, min(4, $hours));
    $baseRate = (float)$court['base_rate'];
    $ts = strtotime("$date $startTime");
    $dayOfWeek = (int)date('N', $ts); // 6=Sat, 7=Sun (plus Friday/Saturday awareness in Nepal -> Sat is 6; keeping >=6 preserves existing logic!)
    $startHour = (int)date('H', $ts);

    $weekendMult = isset($court['weekend_multiplier']) && (float)$court['weekend_multiplier'] > 0
        ? (float)$court['weekend_multiplier']
        : (float)get_setting($pdo, 'weekend_multiplier', '1.25');
    $peakMult = isset($court['peak_multiplier']) && (float)$court['peak_multiplier'] > 0
        ? (float)$court['peak_multiplier']
        : (float)get_setting($pdo, 'peak_multiplier', '1.50');

    // Check custom slot rate in time_slots if set
    $tsStmt = $pdo->prepare("SELECT custom_rate, is_peak FROM time_slots WHERE court_id = ? AND start_time = ? LIMIT 1");
    $tsStmt->execute([$court['id'], date('H:i:s', $ts)]);
    $slotTemplate = $tsStmt->fetch();

    if ($slotTemplate && $slotTemplate['custom_rate'] !== null) {
        $baseRate = (float)$slotTemplate['custom_rate'];
    }

    $isWeekend = ($dayOfWeek >= 6);
    $isPeak = ($startHour >= 17 && $startHour <= 21) || ($slotTemplate && (int)$slotTemplate['is_peak'] === 1);

    $multiplier = 1.0;
    $conditions = [];
    if ($isWeekend) {
        $multiplier *= $weekendMult;
        $conditions[] = 'Weekend (+' . round(($weekendMult - 1) * 100) . '%)';
    }
    if ($isPeak) {
        $multiplier *= $peakMult;
        $conditions[] = 'Peak Hours (+' . round(($peakMult - 1) * 100) . '%)';
    }
    if (empty($conditions)) {
        $conditions[] = 'Standard Rate';
    }

    $ratePerHour = round($baseRate * $multiplier, 2);
    $totalBase = round($ratePerHour * $hours, 2);

    return [
        'base_rate' => $baseRate,
        'rate_per_hour' => $ratePerHour,
        'hours' => $hours,
        'total_base' => $totalBase,
        'conditions' => $conditions,
        'is_weekend' => $isWeekend,
        'is_peak' => $isPeak,
    ];
}

function get_court_slots_for_date(PDO $pdo, int $courtId, string $date, int $hours = 1): array
{
    expire_pending_bookings($pdo);

    $cStmt = $pdo->prepare("SELECT * FROM courts WHERE id = ?");
    $cStmt->execute([$courtId]);
    $court = $cStmt->fetch();
    if (!$court || $court['status'] !== 'active') {
        return [];
    }

    $dayOfWeek = (int)date('N', strtotime($date));
    $ohStmt = $pdo->prepare("SELECT * FROM operating_hours WHERE futsal_id = ? AND day_of_week = ?");
    $ohStmt->execute([$court['futsal_id'], $dayOfWeek]);
    $oh = $ohStmt->fetch();

    if ($oh && (int)$oh['is_closed'] === 1) {
        return [];
    }

    $openHour = $oh ? (int)substr($oh['open_time'], 0, 2) : 6;
    $closeHour = $oh ? (int)substr($oh['close_time'], 0, 2) : 22;

    // Fetch disabled time slots from schedule management
    $disabledHours = [];
    $tsStmt = $pdo->prepare("SELECT start_time, is_active FROM time_slots WHERE court_id = ?");
    $tsStmt->execute([$courtId]);
    foreach ($tsStmt->fetchAll() as $tsRow) {
        if ((int)$tsRow['is_active'] === 0) {
            $disabledHours[(int)substr($tsRow['start_time'], 0, 2)] = true;
        }
    }

    // Fetch active reservations (paid, confirmed, or non-expired pending)
    $bStmt = $pdo->prepare("
        SELECT id, start_time, end_time, status, expires_at
        FROM bookings
        WHERE court_id = ?
          AND booking_date = ?
          AND status IN ('paid', 'confirmed', 'pending')
          AND (status != 'pending' OR expires_at IS NULL OR expires_at > NOW())
    ");
    $bStmt->execute([$courtId, $date]);
    $activeBookings = $bStmt->fetchAll();

    $nowTs = time();
    $slots = [];
    for ($h = $openHour; $h <= $closeHour - $hours; $h++) {
        $startStr = sprintf('%02d:00:00', $h);
        $endStr = sprintf('%02d:00:00', $h + $hours);
        $slotStartTs = strtotime("$date $startStr");
        $isPast = ($slotStartTs <= $nowTs);

        $isDisabled = false;
        for ($chk = $h; $chk < $h + $hours; $chk++) {
            if (isset($disabledHours[$chk])) {
                $isDisabled = true;
                break;
            }
        }

        $slotState = 'available';
        $expiresAt = null;
        $ourStartMin = $h * 60;
        $ourEndMin = ($h + $hours) * 60;

        foreach ($activeBookings as $b) {
            $bStartMin = ((int)substr($b['start_time'], 0, 2)) * 60 + (int)substr($b['start_time'], 3, 2);
            $bEndMin = ((int)substr($b['end_time'], 0, 2)) * 60 + (int)substr($b['end_time'], 3, 2);
            if ($ourStartMin < $bEndMin && $ourEndMin > $bStartMin) {
                $slotState = ($b['status'] === 'pending') ? 'held' : 'booked';
                $expiresAt = $b['expires_at'];
                break;
            }
        }

        if ($isDisabled) {
            $slotState = 'blocked';
        } elseif ($isPast && $slotState === 'available') {
            $slotState = 'past';
        }

        $pricing = calculate_slot_pricing($pdo, $court, $date, $startStr, $hours);

        $slots[] = [
            'start_time' => sprintf('%02d:00', $h),
            'end_time' => sprintf('%02d:00', $h + $hours),
            'label' => date('g A', strtotime($startStr)) . ' - ' . date('g A', strtotime($endStr)),
            'state' => $slotState,
            'available' => ($slotState === 'available'),
            'is_past' => $isPast,
            'expires_at' => $expiresAt,
            'dynamic_rate' => $pricing['rate_per_hour'],
            'total_amount' => $pricing['total_base'],
            'conditions' => $pricing['conditions'],
        ];
    }

    return $slots;
}

/**
 * First-Come-First-Served (FCFS) Transactional Booking Creation.
 * Enforces row-level locking (FOR UPDATE) + unique DB slot locks + auto-expiry of stale holds.
 */
function create_fcfs_booking(PDO $pdo, int $userId, int $courtId, string $date, string $startTime, int $hours = 1, string $couponCode = ''): array
{
    $hours = max(1, min(4, $hours));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
        return ['ok' => false, 'error' => 'Invalid booking date format.'];
    }
    if (!preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $startTime)) {
        return ['ok' => false, 'error' => 'Invalid start time format.'];
    }

    $startTs = strtotime("$date $startTime");
    if ($startTs === false || $startTs <= time()) {
        return ['ok' => false, 'error' => 'Cannot book a slot in the past.'];
    }
    $endTs = $startTs + ($hours * 3600);
    $startFormatted = date('H:i:s', $startTs);
    $endFormatted = date('H:i:s', $endTs);

    $holdMinutes = max(2, (int)get_setting($pdo, 'pending_hold_minutes', env('PENDING_BOOKING_TTL_MINUTES', '10')));

    try {
        $pdo->beginTransaction();

        // 1. Lock the court & parent futsal row to serialize competing FCFS requests on this court
        $cStmt = $pdo->prepare("
            SELECT c.*, f.id AS parent_futsal_id, f.verification_status, f.is_active AS futsal_active
            FROM courts c
            JOIN futsals f ON f.id = c.futsal_id
            WHERE c.id = ?
            FOR UPDATE
        ");
        $cStmt->execute([$courtId]);
        $court = $cStmt->fetch();

        if (!$court || $court['status'] !== 'active' || $court['verification_status'] !== 'approved' || (int)$court['futsal_active'] !== 1) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Selected court is currently unavailable for booking.'];
        }

        // 2. Check operating hours
        $dayOfWeek = (int)date('N', $startTs);
        $ohStmt = $pdo->prepare("SELECT * FROM operating_hours WHERE futsal_id = ? AND day_of_week = ?");
        $ohStmt->execute([$court['parent_futsal_id'], $dayOfWeek]);
        $oh = $ohStmt->fetch();
        if ($oh) {
            if ((int)$oh['is_closed'] === 1) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'This futsal is closed on the selected day.'];
            }
            if ($startFormatted < $oh['open_time'] || $endFormatted > $oh['close_time']) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Selected time falls outside futsal operating hours.'];
            }
        }

        // 3. Expire any overdue pending bookings on this court inside the transaction
        $expStmt = $pdo->prepare("
            SELECT id FROM bookings
            WHERE court_id = ? AND booking_date = ? AND status = 'pending' AND expires_at IS NOT NULL AND expires_at <= NOW()
            FOR UPDATE
        ");
        $expStmt->execute([$courtId, $date]);
        $expiredIds = $expStmt->fetchAll(PDO::FETCH_COLUMN);
        if (!empty($expiredIds)) {
            $ph = implode(',', array_fill(0, count($expiredIds), '?'));
            $pdo->prepare("UPDATE bookings SET status = 'expired', payment_status = 'failed' WHERE id IN ($ph)")->execute($expiredIds);
            $pdo->prepare("UPDATE booking_slot_locks SET active_flag = NULL WHERE booking_id IN ($ph)")->execute($expiredIds);
            $pdo->prepare("UPDATE payments SET status = 'failed' WHERE booking_id IN ($ph) AND status = 'pending'")->execute($expiredIds);
            $histExp = $pdo->prepare("INSERT INTO booking_history (booking_id, old_status, new_status, note) VALUES (?, 'pending', 'expired', 'Released prior to FCFS allocation')");
            foreach ($expiredIds as $eid) {
                $histExp->execute([$eid]);
            }
        }

        // 4. FCFS Overlap Check with FOR UPDATE row lock
        $ovStmt = $pdo->prepare("
            SELECT id, status, expires_at FROM bookings
            WHERE court_id = ? AND booking_date = ? AND status NOT IN ('cancelled', 'expired')
              AND ((start_time < ? AND end_time > ?) OR (start_time >= ? AND start_time < ?))
            FOR UPDATE
        ");
        $ovStmt->execute([$courtId, $date, $endFormatted, $startFormatted, $startFormatted, $endFormatted]);
        if ($ovStmt->fetch()) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Sorry, another player just claimed this court slot first (FCFS). Please pick another time.'];
        }

        // 5. Server-side Pricing & Coupon Calculation (never trust client amounts)
        $pricing = calculate_slot_pricing($pdo, $court, $date, $startFormatted, $hours);
        $baseAmount = $pricing['total_base'];
        $discountAmount = 0.0;
        $couponId = null;

        $couponCode = strtoupper(trim($couponCode));
        if ($couponCode !== '') {
            $cpStmt = $pdo->prepare("SELECT * FROM coupons WHERE code = ? AND is_active = 1 AND expiry_date >= CURRENT_DATE()");
            $cpStmt->execute([$couponCode]);
            $coupon = $cpStmt->fetch();
            if (!$coupon) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'Invalid or expired coupon code.'];
            }

            $uStmt = $pdo->prepare("SELECT loyalty_points FROM users WHERE id = ?");
            $uStmt->execute([$userId]);
            $userPts = (int)($uStmt->fetchColumn() ?: 0);

            $useStmt = $pdo->prepare("SELECT COUNT(*) FROM bookings WHERE user_id = ? AND coupon_id = ? AND status NOT IN ('cancelled','expired')");
            $useStmt->execute([$userId, $coupon['id']]);
            $usageCount = (int)$useStmt->fetchColumn();

            if ($userPts < 1000) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'You need at least 1,000 loyalty points to redeem a coupon.'];
            }
            if ($usageCount >= 2) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => 'You have already used this coupon the maximum of 2 times.'];
            }

            $couponId = (int)$coupon['id'];
            $discountAmount = round(($baseAmount * (float)$coupon['discount_percent']) / 100, 2);
            if ($discountAmount > (float)$coupon['max_discount']) {
                $discountAmount = (float)$coupon['max_discount'];
            }
        }

        $totalAmount = max(0.0, round($baseAmount - $discountAmount, 2));
        $bookingCode = 'FP-' . date('ymd') . '-' . strtoupper(bin2hex(random_bytes(3)));

        // 6. Insert Booking (FCFS timestamp + DB-clock temporary hold)
        $insStmt = $pdo->prepare("
            INSERT INTO bookings (
                booking_code, user_id, futsal_id, court_id, coupon_id,
                booking_date, start_time, end_time, base_amount, discount_amount,
                total_amount, status, payment_status, expires_at
            ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'pending', 'unpaid', DATE_ADD(NOW(), INTERVAL ? MINUTE))
        ");
        $insStmt->execute([
            $bookingCode, $userId, $court['parent_futsal_id'], $courtId, $couponId,
            $date, $startFormatted, $endFormatted, $baseAmount, $discountAmount,
            $totalAmount, $holdMinutes
        ]);
        $bookingId = (int)$pdo->lastInsertId();
        $expValStmt = $pdo->prepare("SELECT expires_at FROM bookings WHERE id = ?");
        $expValStmt->execute([$bookingId]);
        $expiresAt = (string)$expValStmt->fetchColumn();

        // 7. Insert DB-level UNIQUE slot locks (one per occupied hour)
        $startH = (int)date('H', $startTs);
        $lockStmt = $pdo->prepare("INSERT INTO booking_slot_locks (booking_id, court_id, booking_date, slot_start, active_flag) VALUES (?, ?, ?, ?, 1)");
        for ($i = 0; $i < $hours; $i++) {
            $slotStart = sprintf('%02d:00:00', $startH + $i);
            $lockStmt->execute([$bookingId, $courtId, $date, $slotStart]);
        }

        // 8. Record FCFS History
        $pdo->prepare("INSERT INTO booking_history (booking_id, old_status, new_status, changed_by, note) VALUES (?, NULL, 'pending', ?, ?)")
            ->execute([$bookingId, $userId, "FCFS reservation created; held for {$holdMinutes} minutes"]);

        $pdo->commit();

        return [
            'ok' => true,
            'booking_id' => $bookingId,
            'booking_code' => $bookingCode,
            'total_amount' => $totalAmount,
            'base_amount' => $baseAmount,
            'discount_amount' => $discountAmount,
            'expires_at' => $expiresAt,
            'hold_minutes' => $holdMinutes,
        ];
    } catch (PDOException $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        // Catch duplicate slot lock (23000) or overlap trigger (45000)
        if ($e->getCode() === '23000' || $e->getCode() === '45000') {
            return ['ok' => false, 'error' => 'Slot already claimed by an earlier FCFS request. Please select another time slot.'];
        }
        return ['ok' => false, 'error' => 'Booking could not be completed: ' . $e->getMessage()];
    }
}

function cancel_booking_with_policy(PDO $pdo, int $bookingId, int $actorUserId, string $actorRole, string $reason = ''): array
{
    try {
        $pdo->beginTransaction();

        $stmt = $pdo->prepare("
            SELECT b.*, f.owner_id, f.cancellation_policy_hours, f.refund_percentage
            FROM bookings b
            JOIN futsals f ON f.id = b.futsal_id
            WHERE b.id = ?
            FOR UPDATE
        ");
        $stmt->execute([$bookingId]);
        $b = $stmt->fetch();

        if (!$b) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Booking not found.'];
        }

        // Ownership authorization check
        if ($actorRole === 'customer' && (int)$b['user_id'] !== $actorUserId) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Unauthorized: this booking belongs to another account.'];
        }
        if ($actorRole === 'owner' && (int)$b['owner_id'] !== $actorUserId) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Unauthorized: booking belongs to another futsal business.'];
        }

        if (in_array($b['status'], ['cancelled', 'expired', 'completed'], true)) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'Booking is already ' . $b['status'] . '.'];
        }

        $matchStartTs = strtotime($b['booking_date'] . ' ' . $b['start_time']);
        $hoursRemaining = ($matchStartTs - time()) / 3600;
        $policyHours = (int)($b['cancellation_policy_hours'] ?? 6);
        $refundPct = (float)($b['refund_percentage'] ?? 80);

        $refundAmount = 0.0;
        $newPaymentStatus = $b['payment_status'];

        if (in_array($b['status'], ['paid', 'confirmed'], true)) {
            if ($actorRole === 'customer' && $hoursRemaining < $policyHours) {
                $pdo->rollBack();
                return [
                    'ok' => false,
                    'error' => "Paid bookings can only be cancelled at least {$policyHours} hours before kickoff according to this futsal's policy."
                ];
            }
            $refundAmount = ($actorRole === 'super_admin' || $actorRole === 'owner')
                ? (float)$b['total_amount']
                : round(((float)$b['total_amount'] * $refundPct) / 100, 2);
            $newPaymentStatus = 'refunded';
        }

        $pdo->prepare("
            UPDATE bookings
            SET status = 'cancelled', payment_status = ?, refund_amount = ?, cancellation_reason = ?, cancelled_at = NOW(), cancelled_by = ?
            WHERE id = ?
        ")->execute([$newPaymentStatus, $refundAmount, $reason ?: 'Cancelled by ' . $actorRole, $actorUserId, $bookingId]);

        $pdo->prepare("UPDATE booking_slot_locks SET active_flag = NULL WHERE booking_id = ?")->execute([$bookingId]);

        if ($newPaymentStatus === 'refunded') {
            $pdo->prepare("UPDATE payments SET status = 'refunded' WHERE booking_id = ? AND status IN ('paid','completed')")->execute([$bookingId]);
        }

        $pdo->prepare("INSERT INTO booking_history (booking_id, old_status, new_status, changed_by, note) VALUES (?, ?, 'cancelled', ?, ?)")
            ->execute([$bookingId, $b['status'], $actorUserId, $reason ?: "Cancelled (Refund: Rs. $refundAmount)"]);

        $pdo->commit();

        return [
            'ok' => true,
            'refund_amount' => $refundAmount,
            'message' => $refundAmount > 0
                ? "Booking cancelled. Refund of Rs. " . number_format($refundAmount, 2) . " recorded per cancellation policy."
                : "Booking cancelled and slot released immediately."
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Cancellation failed: ' . $e->getMessage()];
    }
}

function confirm_booking_payment(PDO $pdo, array $bookingIds, int $userId, string $method, string $refId, array $gatewayPayload = []): array
{
    try {
        $pdo->beginTransaction();

        $pointsPerBooking = (int)get_setting($pdo, 'loyalty_points_per_booking', '100');
        $confirmedCount = 0;
        $totalEarned = 0;

        foreach ($bookingIds as $bid) {
            $bid = (int)$bid;
            if ($bid <= 0) {
                continue;
            }
            $stmt = $pdo->prepare("SELECT *, TIMESTAMPDIFF(SECOND, NOW(), expires_at) AS hold_remaining_sec FROM bookings WHERE id = ? AND user_id = ? FOR UPDATE");
            $stmt->execute([$bid, $userId]);
            $bk = $stmt->fetch();
            if (!$bk) {
                continue;
            }

            if ($bk['status'] === 'expired' || ($bk['status'] === 'pending' && $bk['expires_at'] && (int)$bk['hold_remaining_sec'] <= 0)) {
                $pdo->rollBack();
                return ['ok' => false, 'error' => "Reservation {$bk['booking_code']} expired before payment was completed. Please re-book the slot."];
            }

            if ($bk['status'] === 'pending') {
                $pdo->prepare("
                    UPDATE bookings
                    SET status = 'paid', payment_status = 'paid', confirmed_at = NOW(), expires_at = NULL, points_earned = ?
                    WHERE id = ?
                ")->execute([$pointsPerBooking, $bid]);

                $updPay = $pdo->prepare("
                    UPDATE payments
                    SET status = 'paid', payment_method = ?, transaction_id = ?, gateway_reference = ?, gateway_payload = ?, paid_at = NOW()
                    WHERE booking_id = ? AND status = 'pending'
                ");
                $updPay->execute([$method, $refId, $refId, json_encode($gatewayPayload), $bid]);

                if ($updPay->rowCount() === 0) {
                    $pdo->prepare("
                        INSERT INTO payments (booking_id, user_id, amount, payment_method, status, transaction_id, gateway_reference, gateway_payload, paid_at)
                        VALUES (?, ?, ?, ?, 'paid', ?, ?, ?, NOW())
                    ")->execute([$bid, $userId, $bk['total_amount'], $method, $refId, $refId, json_encode($gatewayPayload)]);
                }

                $pdo->prepare("UPDATE users SET loyalty_points = loyalty_points + ? WHERE id = ?")->execute([$pointsPerBooking, $userId]);
                $pdo->prepare("INSERT INTO booking_history (booking_id, old_status, new_status, changed_by, note) VALUES (?, 'pending', 'paid', ?, ?)")
                    ->execute([$bid, $userId, "Payment verified via {$method} ({$refId})"]);

                $confirmedCount++;
                $totalEarned += $pointsPerBooking;
            } elseif (in_array($bk['status'], ['paid', 'confirmed'], true)) {
                $confirmedCount++;
            }
        }

        if ($confirmedCount === 0) {
            $pdo->rollBack();
            return ['ok' => false, 'error' => 'No valid pending bookings found to confirm.'];
        }

        // Preserve original 1000-point loyalty reward coupon milestone
        $rewardCode = null;
        $ptsStmt = $pdo->prepare("SELECT loyalty_points FROM users WHERE id = ?");
        $ptsStmt->execute([$userId]);
        if ((int)$ptsStmt->fetchColumn() >= 1000) {
            $pdo->prepare("UPDATE users SET loyalty_points = loyalty_points - 1000 WHERE id = ?")->execute([$userId]);
            $rewardCode = 'REWARD-' . strtoupper(substr(md5(uniqid('', true)), 0, 6));
            $pdo->prepare("INSERT INTO coupons (code, discount_percent, max_discount, expiry_date, is_active) VALUES (?, 50, 1000, DATE_ADD(CURRENT_DATE, INTERVAL 30 DAY), 1)")
                ->execute([$rewardCode]);
        }

        $pdo->commit();

        return [
            'ok' => true,
            'confirmed_count' => $confirmedCount,
            'points_earned' => $totalEarned,
            'reward_coupon' => $rewardCode,
        ];
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        return ['ok' => false, 'error' => 'Payment confirmation error: ' . $e->getMessage()];
    }
}
