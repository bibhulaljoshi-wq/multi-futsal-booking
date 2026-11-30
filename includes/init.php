<?php
/**
 * Central bootstrap for all pages and APIs.
 */
date_default_timezone_set('Asia/Kathmandu');

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    ini_set('session.cookie_httponly', '1');
    ini_set('session.cookie_samesite', 'Lax');
    session_start();
}

require_once __DIR__ . '/env.php';
require_once dirname(__DIR__) . '/db.php';
require_once __DIR__ . '/csrf.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/upload.php';

// Keep FCFS temporary holds clean on requests
expire_pending_bookings($pdo);
