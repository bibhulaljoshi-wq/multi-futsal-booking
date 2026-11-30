<?php
/**
 * Bridge between Core PHP and Python ML Service (FastAPI HTTP primary + CLI fallback).
 */

function call_python_ml(string $endpoint, string $cliTask, array $payload): array
{
    $mlUrl = rtrim((string)env('ML_SERVICE_URL', 'http://127.0.0.1:5001'), '/') . $endpoint;

    // 1. Try FastAPI HTTP microservice first (fast warm process)
    if (function_exists('curl_init')) {
        $ch = curl_init($mlUrl);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload),
            CURLOPT_CONNECTTIMEOUT => 1,
            CURLOPT_TIMEOUT => 15,
        ]);
        $raw = curl_exec($ch);
        $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($raw !== false && $httpCode >= 200 && $httpCode < 300) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $decoded['transport'] = 'fastapi';
                return $decoded;
            }
        }
    }

    // 2. Fallback: execute ml_service/cli.py using project venv python cleanly
    $mlDir = dirname(__DIR__) . '/ml_service';
    $venvPython = $mlDir . '/.venv/Scripts/python.exe';
    $pythonBin = is_file($venvPython) ? $venvPython : 'python';
    $cliScript = $mlDir . '/cli.py';

    $payload['task'] = $cliTask;
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $cmd = '"' . $pythonBin . '" "' . $cliScript . '"';
    $proc = proc_open($cmd, $descriptors, $pipes, $mlDir);
    if (!is_resource($proc)) {
        return ['ok' => false, 'error' => 'Unable to start Python ML worker.'];
    }
    fwrite($pipes[0], json_encode($payload));
    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);

    if ($code !== 0 || !$stdout) {
        return ['ok' => false, 'error' => 'Python ML error: ' . ($stderr ?: 'Empty output')];
    }
    $decoded = json_decode($stdout, true);
    if (!is_array($decoded)) {
        return ['ok' => false, 'error' => 'Invalid JSON returned by Python ML engine.'];
    }
    $decoded['transport'] = 'python_cli_fallback';
    return $decoded;
}

function fetch_ml_demand_prediction(PDO $pdo, ?int $futsalId, string $targetDate, bool $retrain = false): array
{
    if ($futsalId !== null && $futsalId > 0) {
        $scope = 'futsal_' . $futsalId;
        $cStmt = $pdo->prepare("SELECT id, futsal_id, name, base_rate FROM courts WHERE futsal_id = ? AND status = 'active'");
        $cStmt->execute([$futsalId]);
        $courts = $cStmt->fetchAll();

        $bStmt = $pdo->prepare("SELECT futsal_id, court_id, booking_date, start_time, end_time, total_amount, status FROM bookings WHERE futsal_id = ?");
        $bStmt->execute([$futsalId]);
        $bookings = $bStmt->fetchAll();
    } else {
        $scope = 'global';
        $courts = $pdo->query("SELECT id, futsal_id, name, base_rate FROM courts WHERE status = 'active'")->fetchAll();
        $bookings = $pdo->query("SELECT futsal_id, court_id, booking_date, start_time, end_time, total_amount, status FROM bookings")->fetchAll();
    }

    $res = call_python_ml('/api/ml/predict-demand', 'predict_demand', [
        'scope' => $scope,
        'target_date' => $targetDate,
        'retrain' => $retrain,
        'courts' => $courts,
        'bookings' => $bookings,
    ]);

    // Persist predicted demand logs to MySQL when prediction succeeds
    if (!empty($res['ok']) && ($res['status'] ?? '') === 'predicted' && !empty($res['court_predictions'])) {
        $ins = $pdo->prepare("
            INSERT INTO prediction_logs (futsal_id, court_id, target_date, target_hour, predicted_bookings, demand_level, model_version, training_samples, mae_score, r2_score)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ");
        // Avoid spamming duplicate logs for same model_version + target_date + futsal_id
        $chkSql = "SELECT COUNT(*) FROM prediction_logs WHERE target_date = ? AND model_version = ?";
        $chkParams = [$targetDate, $res['model_version']];
        if ($futsalId) {
            $chkSql .= " AND futsal_id = ?";
            $chkParams[] = $futsalId;
        }
        $chk = $pdo->prepare($chkSql);
        $chk->execute($chkParams);
        if ((int)$chk->fetchColumn() === 0) {
            foreach ($res['court_predictions'] as $cp) {
                $ins->execute([
                    $cp['futsal_id'],
                    $cp['court_id'],
                    $targetDate,
                    $cp['hour'],
                    $cp['predicted_bookings'],
                    $cp['demand_level'],
                    $res['model_version'],
                    $res['training_samples'],
                    $res['mae_score'],
                    $res['r2_score'],
                ]);
            }
        }
    }

    return $res;
}

function fetch_ml_customer_segments(PDO $pdo, ?int $ownerId = null, ?int $futsalId = null): array
{
    if ($futsalId !== null && $futsalId > 0) {
        $scope = 'futsal_' . $futsalId;
        $stmt = $pdo->prepare("
            SELECT b.user_id, u.name AS customer_name, b.futsal_id, b.booking_date, b.start_time, b.total_amount, b.status, fl.area
            FROM bookings b
            JOIN users u ON u.id = b.user_id
            JOIN futsal_locations fl ON fl.futsal_id = b.futsal_id
            WHERE b.futsal_id = ?
        ");
        $stmt->execute([$futsalId]);
        $bookings = $stmt->fetchAll();
    } elseif ($ownerId !== null && $ownerId > 0) {
        $scope = 'owner_' . $ownerId;
        $stmt = $pdo->prepare("
            SELECT b.user_id, u.name AS customer_name, b.futsal_id, b.booking_date, b.start_time, b.total_amount, b.status, fl.area
            FROM bookings b
            JOIN users u ON u.id = b.user_id
            JOIN futsals f ON f.id = b.futsal_id
            JOIN futsal_locations fl ON fl.futsal_id = f.id
            WHERE f.owner_id = ?
        ");
        $stmt->execute([$ownerId]);
        $bookings = $stmt->fetchAll();
    } else {
        $scope = 'global';
        $bookings = $pdo->query("
            SELECT b.user_id, u.name AS customer_name, b.futsal_id, b.booking_date, b.start_time, b.total_amount, b.status, fl.area
            FROM bookings b
            JOIN users u ON u.id = b.user_id
            JOIN futsal_locations fl ON fl.futsal_id = b.futsal_id
        ")->fetchAll();
    }

    $res = call_python_ml('/api/ml/cluster-customers', 'cluster_customers', [
        'scope' => $scope,
        'bookings' => $bookings,
    ]);

    // Sync results to customer_segments table for historical persistence
    if (!empty($res['ok']) && ($res['status'] ?? '') === 'clustered' && !empty($res['customers'])) {
        if ($futsalId) {
            $pdo->prepare("DELETE FROM customer_segments WHERE futsal_id = ?")->execute([$futsalId]);
        } elseif ($ownerId === null) {
            $pdo->exec("DELETE FROM customer_segments WHERE futsal_id IS NULL");
        }
        if ($futsalId || $ownerId === null) {
            $ins = $pdo->prepare("
                INSERT INTO customer_segments (user_id, futsal_id, cluster_id, segment_name, booking_frequency, avg_booking_price, preferred_hour, weekend_ratio, cancellation_rate, preferred_location)
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
            foreach ($res['customers'] as $c) {
                $ins->execute([
                    $c['user_id'],
                    $futsalId,
                    $c['cluster_id'],
                    $c['segment_name'],
                    $c['booking_frequency'],
                    $c['avg_booking_price'],
                    $c['preferred_hour'],
                    $c['weekend_ratio'],
                    $c['cancellation_rate'],
                    $c['preferred_location'],
                ]);
            }
        }
    }

    return $res;
}
