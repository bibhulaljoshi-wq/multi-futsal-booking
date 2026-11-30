<?php
/**
 * Idempotent Database Migration Script for Multi-Futsal Upgrade.
 * Preserves all existing users, admins, courts, bookings, payments, coupons, and posts.
 */
require_once __DIR__ . '/../db.php';

function columnExists(PDO $pdo, string $table, string $column): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.COLUMNS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
    ");
    $stmt->execute([$table, $column]);
    return (int)$stmt->fetchColumn() > 0;
}

function indexExists(PDO $pdo, string $table, string $index): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.STATISTICS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
    ");
    $stmt->execute([$table, $index]);
    return (int)$stmt->fetchColumn() > 0;
}

function fkExists(PDO $pdo, string $table, string $constraint): bool
{
    $stmt = $pdo->prepare("
        SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS
        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND CONSTRAINT_NAME = ? AND CONSTRAINT_TYPE = 'FOREIGN KEY'
    ");
    $stmt->execute([$table, $constraint]);
    return (int)$stmt->fetchColumn() > 0;
}

function addColumnIfMissing(PDO $pdo, string $table, string $column, string $definition): void
{
    if (!columnExists($pdo, $table, $column)) {
        $pdo->exec("ALTER TABLE `$table` ADD COLUMN `$column` $definition");
        echo "[+] Added $table.$column\n";
    }
}

echo "Starting Multi-Futsal DB Upgrade...\n";

// 1. Upgrade `users` table (preserve existing customers & add roles/location)
addColumnIfMissing($pdo, 'users', 'role', "ENUM('customer','owner','super_admin') NOT NULL DEFAULT 'customer' AFTER `password`");
addColumnIfMissing($pdo, 'users', 'status', "ENUM('active','pending','suspended') NOT NULL DEFAULT 'active' AFTER `role`");
addColumnIfMissing($pdo, 'users', 'city', "VARCHAR(100) DEFAULT 'Kathmandu' AFTER `status`");
addColumnIfMissing($pdo, 'users', 'area', "VARCHAR(120) DEFAULT NULL AFTER `city`");
addColumnIfMissing($pdo, 'users', 'latitude', "DECIMAL(10,7) DEFAULT NULL AFTER `area`");
addColumnIfMissing($pdo, 'users', 'longitude', "DECIMAL(10,7) DEFAULT NULL AFTER `latitude`");
addColumnIfMissing($pdo, 'users', 'legacy_admin_id', "INT DEFAULT NULL AFTER `longitude`");
addColumnIfMissing($pdo, 'users', 'updated_at', "TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");

// Sync existing admins into `users` with role = 'super_admin' (without deleting `admins`)
$admins = $pdo->query("SELECT * FROM admins")->fetchAll();
foreach ($admins as $adm) {
    $check = $pdo->prepare("SELECT id FROM users WHERE email = ?");
    $check->execute([$adm['email']]);
    if (!$check->fetch()) {
        $ins = $pdo->prepare("
            INSERT INTO users (name, email, phone_number, password, role, status, city, legacy_admin_id, created_at)
            VALUES (?, ?, '9800000000', ?, 'super_admin', 'active', 'Kathmandu', ?, ?)
        ");
        $ins->execute([$adm['username'], $adm['email'], $adm['password'], $adm['id'], $adm['created_at']]);
        echo "[+] Synced super_admin {$adm['email']} into users\n";
    } else {
        $upd = $pdo->prepare("UPDATE users SET role = 'super_admin', legacy_admin_id = ? WHERE email = ?");
        $upd->execute([$adm['id'], $adm['email']]);
    }
}

// 2. Run base CREATE TABLE IF NOT EXISTS DDL
$ddlPath = __DIR__ . '/migrations/001_multi_futsal_upgrade.sql';
$ddlSql = file_get_contents($ddlPath);
if ($ddlSql === false) {
    throw new RuntimeException("Could not read SQL migration file: $ddlPath");
}
// Remove USE futsal_db and SQL comment lines cleanly before splitting statements
$ddlSql = preg_replace('/^\s*--.*$/m', '', $ddlSql);
$statements = array_filter(array_map('trim', explode(';', $ddlSql)));
foreach ($statements as $sql) {
    if ($sql === '' || stripos($sql, 'USE ') === 0) {
        continue;
    }
    $pdo->exec($sql);
}
echo "[+] Ensured all new relational tables exist.\n";

// 3. Upgrade `courts` table
addColumnIfMissing($pdo, 'courts', 'futsal_id', "INT DEFAULT NULL AFTER `id`");
addColumnIfMissing($pdo, 'courts', 'court_type', "ENUM('5v5','6v6','7v7','Indoor','Outdoor') NOT NULL DEFAULT '5v5' AFTER `name`");
addColumnIfMissing($pdo, 'courts', 'surface_type', "VARCHAR(80) NOT NULL DEFAULT 'Artificial Turf' AFTER `court_type`");
addColumnIfMissing($pdo, 'courts', 'capacity', "INT NOT NULL DEFAULT 10 AFTER `surface_type`");
addColumnIfMissing($pdo, 'courts', 'status', "ENUM('active','maintenance','inactive') NOT NULL DEFAULT 'active' AFTER `base_rate`");
addColumnIfMissing($pdo, 'courts', 'is_indoor', "TINYINT(1) NOT NULL DEFAULT 1 AFTER `status`");
addColumnIfMissing($pdo, 'courts', 'peak_multiplier', "DECIMAL(4,2) NOT NULL DEFAULT 1.50 AFTER `is_indoor`");
addColumnIfMissing($pdo, 'courts', 'weekend_multiplier', "DECIMAL(4,2) NOT NULL DEFAULT 1.25 AFTER `peak_multiplier`");
addColumnIfMissing($pdo, 'courts', 'updated_at', "TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");

if (!indexExists($pdo, 'courts', 'idx_courts_futsal')) {
    $pdo->exec("CREATE INDEX idx_courts_futsal ON courts(futsal_id)");
}
if (!fkExists($pdo, 'courts', 'fk_courts_futsal')) {
    $pdo->exec("ALTER TABLE courts ADD CONSTRAINT fk_courts_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE");
    echo "[+] Linked courts.futsal_id -> futsals.id\n";
}

// 4. Upgrade `bookings` table (preserve all 53 rows!)
$pdo->exec("ALTER TABLE bookings MODIFY COLUMN status ENUM('pending','confirmed','paid','completed','cancelled','expired') DEFAULT 'pending'");
addColumnIfMissing($pdo, 'bookings', 'futsal_id', "INT DEFAULT NULL AFTER `user_id`");
addColumnIfMissing($pdo, 'bookings', 'booking_code', "VARCHAR(32) DEFAULT NULL AFTER `id`");
addColumnIfMissing($pdo, 'bookings', 'base_amount', "DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `end_time`");
addColumnIfMissing($pdo, 'bookings', 'discount_amount', "DECIMAL(10,2) NOT NULL DEFAULT 0.00 AFTER `base_amount`");
addColumnIfMissing($pdo, 'bookings', 'payment_status', "ENUM('unpaid','paid','refunded','failed') NOT NULL DEFAULT 'unpaid' AFTER `status`");
addColumnIfMissing($pdo, 'bookings', 'requested_at', "DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) AFTER `payment_status`");
addColumnIfMissing($pdo, 'bookings', 'expires_at', "DATETIME DEFAULT NULL AFTER `requested_at`");
addColumnIfMissing($pdo, 'bookings', 'confirmed_at', "DATETIME DEFAULT NULL AFTER `expires_at`");
addColumnIfMissing($pdo, 'bookings', 'cancelled_at', "DATETIME DEFAULT NULL AFTER `confirmed_at`");
addColumnIfMissing($pdo, 'bookings', 'cancelled_by', "INT DEFAULT NULL AFTER `cancelled_at`");
addColumnIfMissing($pdo, 'bookings', 'updated_at', "TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP AFTER `created_at`");

if (!indexExists($pdo, 'bookings', 'uniq_booking_code')) {
    // Backfill booking_code before adding UNIQUE key
    $pdo->exec("UPDATE bookings SET booking_code = CONCAT('FP-', LPAD(id, 5, '0')) WHERE booking_code IS NULL");
    $pdo->exec("CREATE UNIQUE INDEX uniq_booking_code ON bookings(booking_code)");
}
if (!indexExists($pdo, 'bookings', 'idx_bookings_futsal_date')) {
    $pdo->exec("CREATE INDEX idx_bookings_futsal_date ON bookings(futsal_id, booking_date, start_time)");
}
if (!indexExists($pdo, 'bookings', 'idx_bookings_pending_exp')) {
    $pdo->exec("CREATE INDEX idx_bookings_pending_exp ON bookings(status, expires_at)");
}
if (!fkExists($pdo, 'bookings', 'fk_bookings_futsal')) {
    $pdo->exec("ALTER TABLE bookings ADD CONSTRAINT fk_bookings_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE");
}

// 5. Upgrade `payments` table
$pdo->exec("ALTER TABLE payments MODIFY COLUMN status ENUM('pending','paid','completed','failed','cancelled','refunded') DEFAULT 'pending'");
addColumnIfMissing($pdo, 'payments', 'payment_method', "VARCHAR(50) NOT NULL DEFAULT 'esewa' AFTER `amount`");
addColumnIfMissing($pdo, 'payments', 'gateway_reference', "VARCHAR(120) DEFAULT NULL AFTER `transaction_id`");
addColumnIfMissing($pdo, 'payments', 'gateway_payload', "LONGTEXT DEFAULT NULL AFTER `gateway_reference`");
addColumnIfMissing($pdo, 'payments', 'paid_at', "DATETIME DEFAULT NULL AFTER `gateway_payload`");

$pdo->exec("UPDATE payments SET paid_at = created_at WHERE status IN ('paid','completed') AND paid_at IS NULL");

// 6. Seed Default System Settings
$defaultSettings = [
    ['pending_hold_minutes', '10', 'Minutes a temporary FCFS pending reservation stays locked before expiring'],
    ['default_cancellation_hours', '6', 'Minimum hours before match start to allow customer cancellation with refund'],
    ['default_refund_percentage', '80', 'Percentage refunded on valid customer cancellation'],
    ['weekend_multiplier', '1.25', 'Default weekend price multiplier'],
    ['peak_multiplier', '1.50', 'Default evening peak (17:00-21:00) price multiplier'],
    ['loyalty_points_per_booking', '100', 'Loyalty points awarded after confirmed payment'],
    ['site_name', 'FutsalPro', 'Platform display name']
];
$setStmt = $pdo->prepare("INSERT IGNORE INTO system_settings (setting_key, setting_value, description) VALUES (?, ?, ?)");
foreach ($defaultSettings as $s) {
    $setStmt->execute($s);
}

// 7. Seed Owner accounts and Multi-Futsal Venues if `futsals` is empty
$futsalCount = (int)$pdo->query("SELECT COUNT(*) FROM futsals")->fetchColumn();
$superAdminId = (int)$pdo->query("SELECT id FROM users WHERE role = 'super_admin' ORDER BY id ASC LIMIT 1")->fetchColumn();

if ($futsalCount === 0) {
    $ownerPass = password_hash('owner123', PASSWORD_DEFAULT);
    $owners = [
        ['Bibhu Arena Owner', 'owner1@futsalpro.local', '9841000101', 'Kathmandu', 'Thamel'],
        ['Northside Sports Owner', 'owner2@futsalpro.local', '9841000202', 'Kathmandu', 'Maharajgunj'],
        ['Valley Turf Group', 'owner3@futsalpro.local', '9841000303', 'Lalitpur', 'Jhamsikhel']
    ];
    $ownerIds = [];
    foreach ($owners as $ow) {
        $chk = $pdo->prepare("SELECT id FROM users WHERE email = ?");
        $chk->execute([$ow[1]]);
        $existingId = $chk->fetchColumn();
        if ($existingId) {
            $ownerIds[] = (int)$existingId;
        } else {
            $insOw = $pdo->prepare("INSERT INTO users (name, email, phone_number, password, role, status, city, area) VALUES (?, ?, ?, ?, 'owner', 'active', ?, ?)");
            $insOw->execute([$ow[0], $ow[1], $ow[2], $ownerPass, $ow[3], $ow[4]]);
            $ownerIds[] = (int)$pdo->lastInsertId();
        }
    }

    $venues = [
        [
            'owner_id' => $ownerIds[0],
            'name' => 'Kathmandu Kickoff Arena',
            'slug' => 'kathmandu-kickoff-arena',
            'description' => 'Flagship indoor synthetic turf complex in central Kathmandu featuring FIFA-grade 5v5 and 7v7 courts, LED floodlights, hot showers, and spectator lounge.',
            'phone' => '+977-9840404524',
            'email' => 'contact@kathmandukickoff.local',
            'facilities' => json_encode(['Parking', 'Floodlights', 'Changing Rooms', 'Showers', 'Drinking Water', 'First Aid', 'Cafeteria', 'WiFi']),
            'surface' => 'Synthetic Grass',
            'status' => 'approved',
            'featured' => 1,
            'address' => 'Lainchaur Road, Ward 26',
            'area' => 'Thamel / Lainchaur',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
            'lat' => 27.7172000,
            'lng' => 85.3140000,
            'landmark' => 'Near Lainchaur Scout Ground',
            'cover' => 'assets/images/futsals/arena-turf.jpg',
            'gallery' => ['assets/images/futsals/arena-turf.jpg', 'assets/images/futsals/match-action.jpg'],
            'existing_court_id' => 1,
            'extra_courts' => [
                ['Kathmandu 7v7 Turf Pitch', '7v7', 'Artificial Turf', 14, 1950.00, 1, 'Spacious 7-a-side high-density artificial turf pitch for corporate leagues and friendly matches.']
            ]
        ],
        [
            'owner_id' => $ownerIds[1],
            'name' => 'Northside Futsal Hub',
            'slug' => 'northside-futsal-hub',
            'description' => 'Modern multi-court arena in northern Kathmandu with cushioned indoor pitches, scoreboard displays, ample parking, and evening match leagues.',
            'phone' => '+977-9841000202',
            'email' => 'info@northsidefutsal.local',
            'facilities' => json_encode(['Parking', 'Floodlights', 'Changing Rooms', 'Showers', 'Drinking Water', 'Spectator Stand']),
            'surface' => 'Artificial Turf',
            'status' => 'approved',
            'featured' => 1,
            'address' => 'Maharajgunj Ring Road',
            'area' => 'Maharajgunj',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
            'lat' => 27.7375000,
            'lng' => 85.3315000,
            'landmark' => 'Opposite Teaching Hospital Gate',
            'cover' => 'assets/images/futsals/indoor-hardwood.jpg',
            'gallery' => ['assets/images/futsals/indoor-hardwood.jpg', 'assets/images/futsals/arena-turf.jpg'],
            'existing_court_id' => 2,
            'extra_courts' => [
                ['Northside Indoor Court 2', '5v5', 'Indoor Hardwood', 10, 1400.00, 1, 'Fast-paced indoor futsal court with anti-slip sports surface and pro LED lighting.']
            ]
        ],
        [
            'owner_id' => $ownerIds[2],
            'name' => 'Patan Heritage Futsal',
            'slug' => 'patan-heritage-futsal',
            'description' => 'Clean, community-loved turf center in Jhamsikhel offering shaded courts, equipment rentals, and flexible morning/afternoon pricing.',
            'phone' => '+977-9841000303',
            'email' => 'play@patanfutsal.local',
            'facilities' => json_encode(['Parking', 'Floodlights', 'Changing Rooms', 'Drinking Water', 'Bibs & Ball Rental', 'WiFi']),
            'surface' => 'Hybrid Turf',
            'status' => 'approved',
            'featured' => 1,
            'address' => 'Jhamsikhel Chowk Lane',
            'area' => 'Jhamsikhel',
            'city' => 'Lalitpur',
            'district' => 'Lalitpur',
            'lat' => 27.6788000,
            'lng' => 85.3082000,
            'landmark' => 'Behind Jhamsikhel Cafe Hub',
            'cover' => 'assets/images/futsals/hybrid-complex.jpg',
            'gallery' => ['assets/images/futsals/hybrid-complex.jpg', 'assets/images/futsals/match-action.jpg'],
            'existing_court_id' => null,
            'extra_courts' => [
                ['Patan Court A (5v5)', '5v5', 'Hybrid Turf', 10, 1100.00, 1, 'Shock-absorbing 5v5 turf ideal for evening matches.'],
                ['Patan Court B (6v6)', '6v6', 'Artificial Turf', 12, 1450.00, 0, 'Open-air fenced turf pitch with tall netting and floodlights.']
            ]
        ],
        [
            'owner_id' => $ownerIds[1],
            'name' => 'Boudha Kick Arena',
            'slug' => 'boudha-kick-arena',
            'description' => 'Eastern Kathmandu sports hub near Boudha Stupa with indoor hardwood and outdoor artificial turf courts plus player lounge.',
            'phone' => '+977-9841000404',
            'email' => 'hello@boudhakick.local',
            'facilities' => json_encode(['Parking', 'Floodlights', 'Changing Rooms', 'Cafeteria', 'First Aid']),
            'surface' => 'Indoor Hardwood',
            'status' => 'approved',
            'featured' => 0,
            'address' => 'Boudhanath Main Road',
            'area' => 'Boudha',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
            'lat' => 27.7215000,
            'lng' => 85.3620000,
            'landmark' => '500m East of Boudha Stupa',
            'cover' => 'assets/images/futsals/match-action.jpg',
            'gallery' => ['assets/images/futsals/match-action.jpg', 'assets/images/futsals/indoor-hardwood.jpg'],
            'existing_court_id' => null,
            'extra_courts' => [
                ['Boudha Pro Hardwood', '5v5', 'Indoor Hardwood', 10, 1350.00, 1, 'Competition-grade indoor futsal floor with zero-glare lights.'],
                ['Boudha Turf Pitch', '5v5', 'Artificial Turf', 10, 1000.00, 0, 'Value-priced outdoor artificial turf for daily training sessions.']
            ]
        ],
        [
            'owner_id' => $ownerIds[2],
            'name' => 'Bhaktapur Sports Turf',
            'slug' => 'bhaktapur-sports-turf',
            'description' => 'Affordable, spacious turf arena in Suryabinayak serving Bhaktapur clubs, college teams, and weekend tournaments.',
            'phone' => '+977-9841000505',
            'email' => 'team@bhaktapurturf.local',
            'facilities' => json_encode(['Parking', 'Floodlights', 'Drinking Water', 'Changing Rooms']),
            'surface' => 'Artificial Turf',
            'status' => 'approved',
            'featured' => 0,
            'address' => 'Araniko Highway, Suryabinayak',
            'area' => 'Suryabinayak',
            'city' => 'Bhaktapur',
            'district' => 'Bhaktapur',
            'lat' => 27.6650000,
            'lng' => 85.4255000,
            'landmark' => 'Near Suryabinayak Chowk',
            'cover' => 'assets/images/futsals/outdoor-turf.jpg',
            'gallery' => ['assets/images/futsals/outdoor-turf.jpg', 'assets/images/futsals/hybrid-complex.jpg'],
            'existing_court_id' => null,
            'extra_courts' => [
                ['Suryabinayak Main Turf', '5v5', 'Artificial Turf', 10, 950.00, 0, 'Budget-friendly synthetic turf with clear markings and perimeter netting.']
            ]
        ],
        [
            'owner_id' => $ownerIds[0],
            'name' => 'New Baneshwor Premier Futsal',
            'slug' => 'new-baneshwor-premier-futsal',
            'description' => 'Newly constructed twin-court indoor complex awaiting super admin verification.',
            'phone' => '+977-9841000606',
            'email' => 'admin@baneshworfutsal.local',
            'facilities' => json_encode(['Parking', 'Floodlights', 'Showers', 'WiFi']),
            'surface' => 'Synthetic Grass',
            'status' => 'pending',
            'featured' => 0,
            'address' => 'Shankhamul Marg, New Baneshwor',
            'area' => 'New Baneshwor',
            'city' => 'Kathmandu',
            'district' => 'Kathmandu',
            'lat' => 27.6889000,
            'lng' => 85.3358000,
            'landmark' => 'Near Shankhamul Park',
            'cover' => 'assets/images/hero-futsal.jpg',
            'gallery' => ['assets/images/hero-futsal.jpg'],
            'existing_court_id' => null,
            'extra_courts' => [
                ['Baneshwor Court 1', '5v5', 'Synthetic Grass', 10, 1250.00, 1, 'Brand new cushioned synthetic pitch.']
            ]
        ]
    ];

    $insFutsal = $pdo->prepare("
        INSERT INTO futsals (owner_id, name, slug, description, contact_phone, contact_email, cover_image, images, facilities, surface_type, verification_status, verified_by, verified_at, is_featured, is_active)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
    ");
    $insLoc = $pdo->prepare("
        INSERT INTO futsal_locations (futsal_id, address_line, area, city, district, latitude, longitude, landmark)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?)
    ");
    $insOh = $pdo->prepare("
        INSERT IGNORE INTO operating_hours (futsal_id, day_of_week, open_time, close_time, is_closed)
        VALUES (?, ?, '06:00:00', '22:00:00', 0)
    ");
    $insCourt = $pdo->prepare("
        INSERT INTO courts (futsal_id, name, court_type, surface_type, capacity, location, latitude, longitude, images, base_rate, status, is_indoor, description)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'active', ?, ?)
    ");

    foreach ($venues as $v) {
        $verifiedBy = $v['status'] === 'approved' ? $superAdminId : null;
        $verifiedAt = $v['status'] === 'approved' ? date('Y-m-d H:i:s') : null;
        $insFutsal->execute([
            $v['owner_id'], $v['name'], $v['slug'], $v['description'],
            $v['phone'], $v['email'], $v['cover'], json_encode($v['gallery']), $v['facilities'], $v['surface'],
            $v['status'], $verifiedBy, $verifiedAt, $v['featured']
        ]);
        $fid = (int)$pdo->lastInsertId();

        $insLoc->execute([
            $fid, $v['address'], $v['area'], $v['city'], $v['district'],
            $v['lat'], $v['lng'], $v['landmark']
        ]);

        for ($day = 1; $day <= 7; $day++) {
            $insOh->execute([$fid, $day]);
        }

        // Link preserved existing court if specified
        if ($v['existing_court_id']) {
            $pdo->prepare("UPDATE courts SET futsal_id = ?, location = ?, latitude = ?, longitude = ?, surface_type = ?, images = COALESCE(images, ?) WHERE id = ?")
                ->execute([$fid, $v['area'] . ', ' . $v['city'], $v['lat'], $v['lng'], $v['surface'], json_encode($v['gallery']), $v['existing_court_id']]);
        }

        foreach ($v['extra_courts'] as $ec) {
            $insCourt->execute([
                $fid, $ec[0], $ec[1], $ec[2], $ec[3],
                $v['area'] . ', ' . $v['city'], $v['lat'], $v['lng'],
                json_encode($v['gallery']), $ec[4], $ec[5], $ec[6]
            ]);
        }
    }
    echo "[+] Seeded multi-futsal venues, locations, operating hours, and courts while preserving courts #1 and #2.\n";
}

// 8. Backfill bookings.futsal_id, base_amount, payment_status, and booking_slot_locks
$pdo->exec("
    UPDATE bookings b
    JOIN courts c ON b.court_id = c.id
    SET b.futsal_id = c.futsal_id
    WHERE b.futsal_id IS NULL
");
$pdo->exec("UPDATE bookings SET base_amount = total_amount WHERE base_amount = 0");
$pdo->exec("UPDATE bookings SET payment_status = 'paid', confirmed_at = COALESCE(confirmed_at, created_at) WHERE status IN ('paid','confirmed','completed') AND payment_status = 'unpaid'");
$pdo->exec("UPDATE bookings SET cancelled_at = COALESCE(cancelled_at, created_at) WHERE status = 'cancelled' AND cancelled_at IS NULL");

// Populate time_slots for all courts (06:00 to 22:00 hourly templates)
$allCourts = $pdo->query("SELECT id, base_rate FROM courts")->fetchAll();
$tsStmt = $pdo->prepare("INSERT IGNORE INTO time_slots (court_id, start_time, end_time, slot_label, is_peak, is_active) VALUES (?, ?, ?, ?, ?, 1)");
foreach ($allCourts as $c) {
    for ($h = 6; $h < 22; $h++) {
        $st = sprintf('%02d:00:00', $h);
        $et = sprintf('%02d:00:00', $h + 1);
        $label = date('g A', strtotime($st)) . ' - ' . date('g A', strtotime($et));
        $isPeak = ($h >= 17 && $h <= 21) ? 1 : 0;
        $tsStmt->execute([$c['id'], $st, $et, $label, $isPeak]);
    }
}

// Backfill booking_slot_locks for active bookings (paid/confirmed/pending)
$activeBookings = $pdo->query("SELECT id, court_id, booking_date, start_time, end_time FROM bookings WHERE status IN ('paid','confirmed','pending')")->fetchAll();
$lockStmt = $pdo->prepare("INSERT IGNORE INTO booking_slot_locks (booking_id, court_id, booking_date, slot_start, active_flag) VALUES (?, ?, ?, ?, 1)");
foreach ($activeBookings as $ab) {
    $startH = (int)substr($ab['start_time'], 0, 2);
    $endH = (int)substr($ab['end_time'], 0, 2);
    if ($endH <= $startH) {
        $endH = $startH + 1;
    }
    for ($h = $startH; $h < $endH; $h++) {
        $slotStart = sprintf('%02d:00:00', $h);
        $lockStmt->execute([$ab['id'], $ab['court_id'], $ab['booking_date'], $slotStart]);
    }
}

// 9. Update overlap triggers so both 'cancelled' and 'expired' release the slot cleanly
$pdo->exec("DROP TRIGGER IF EXISTS prevent_overlapping_bookings");
$pdo->exec("DROP TRIGGER IF EXISTS update_prevent_overlapping_bookings");

$pdo->exec("
CREATE TRIGGER prevent_overlapping_bookings
BEFORE INSERT ON bookings
FOR EACH ROW
BEGIN
    DECLARE overlap_count INT;
    IF NEW.status NOT IN ('cancelled', 'expired') THEN
        SELECT COUNT(*) INTO overlap_count
        FROM bookings
        WHERE court_id = NEW.court_id
          AND booking_date = NEW.booking_date
          AND status NOT IN ('cancelled', 'expired')
          AND (
              (NEW.start_time >= start_time AND NEW.start_time < end_time) OR
              (NEW.end_time > start_time AND NEW.end_time <= end_time) OR
              (NEW.start_time <= start_time AND NEW.end_time >= end_time)
          );
        IF overlap_count > 0 THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Booking overlaps with an existing active reservation for this court.';
        END IF;
    END IF;
END
");

$pdo->exec("
CREATE TRIGGER update_prevent_overlapping_bookings
BEFORE UPDATE ON bookings
FOR EACH ROW
BEGIN
    DECLARE overlap_count INT;
    IF NEW.status NOT IN ('cancelled', 'expired') THEN
        SELECT COUNT(*) INTO overlap_count
        FROM bookings
        WHERE court_id = NEW.court_id
          AND id != NEW.id
          AND booking_date = NEW.booking_date
          AND status NOT IN ('cancelled', 'expired')
          AND (
              (NEW.start_time >= start_time AND NEW.start_time < end_time) OR
              (NEW.end_time > start_time AND NEW.end_time <= end_time) OR
              (NEW.start_time <= start_time AND NEW.end_time >= end_time)
          );
        IF overlap_count > 0 THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Booking overlaps with an existing active reservation for this court.';
        END IF;
    END IF;
END
");
echo "[+] Updated overlap-prevention triggers for expired & cancelled releases.\n";

echo "Migration complete! Verification counts:\n";
foreach (['users', 'futsals', 'futsal_locations', 'courts', 'operating_hours', 'time_slots', 'bookings', 'booking_slot_locks', 'payments'] as $t) {
    $cnt = $pdo->query("SELECT COUNT(*) FROM `$t`")->fetchColumn();
    echo " - $t: $cnt rows\n";
}
