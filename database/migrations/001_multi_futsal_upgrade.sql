-- Multi-Futsal Upgrade Migration (Non-Destructive / Preserves Existing futsal_db Data)
-- Run via: php database/migrate.php (recommended, handles idempotent ALTER checks)

USE futsal_db;

-- 1. System Settings
CREATE TABLE IF NOT EXISTS system_settings (
    setting_key VARCHAR(80) PRIMARY KEY,
    setting_value TEXT NOT NULL,
    description VARCHAR(255) DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 2. Password Resets
CREATE TABLE IF NOT EXISTS password_resets (
    id INT AUTO_INCREMENT PRIMARY KEY,
    email VARCHAR(120) NOT NULL,
    token_hash VARCHAR(255) NOT NULL,
    expires_at DATETIME NOT NULL,
    used_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pr_email (email),
    INDEX idx_pr_expires (expires_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 3. Futsals (Parent business entity)
CREATE TABLE IF NOT EXISTS futsals (
    id INT AUTO_INCREMENT PRIMARY KEY,
    owner_id INT NOT NULL,
    name VARCHAR(150) NOT NULL,
    slug VARCHAR(170) NOT NULL UNIQUE,
    description TEXT,
    contact_phone VARCHAR(30) DEFAULT NULL,
    contact_email VARCHAR(120) DEFAULT NULL,
    website_or_social VARCHAR(255) DEFAULT NULL,
    cover_image VARCHAR(255) DEFAULT NULL,
    images LONGTEXT DEFAULT NULL,
    facilities LONGTEXT DEFAULT NULL,
    surface_type VARCHAR(80) NOT NULL DEFAULT 'Artificial Turf',
    cancellation_policy_hours INT NOT NULL DEFAULT 6,
    refund_percentage DECIMAL(5,2) NOT NULL DEFAULT 80.00,
    verification_status ENUM('pending','approved','rejected') NOT NULL DEFAULT 'pending',
    rejection_reason VARCHAR(255) DEFAULT NULL,
    verified_by INT DEFAULT NULL,
    verified_at DATETIME DEFAULT NULL,
    is_featured TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    avg_rating DECIMAL(3,2) NOT NULL DEFAULT 0.00,
    review_count INT NOT NULL DEFAULT 0,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    INDEX idx_futsals_owner (owner_id),
    INDEX idx_futsals_status (verification_status, is_active),
    CONSTRAINT fk_futsals_owner FOREIGN KEY (owner_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_futsals_verifier FOREIGN KEY (verified_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 4. Futsal Locations
CREATE TABLE IF NOT EXISTS futsal_locations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    futsal_id INT NOT NULL UNIQUE,
    address_line VARCHAR(255) NOT NULL,
    area VARCHAR(120) NOT NULL,
    city VARCHAR(100) NOT NULL,
    district VARCHAR(100) DEFAULT 'Kathmandu',
    postal_code VARCHAR(20) DEFAULT NULL,
    latitude DECIMAL(10,7) NOT NULL,
    longitude DECIMAL(10,7) NOT NULL,
    landmark VARCHAR(255) DEFAULT NULL,
    INDEX idx_loc_city_area (city, area),
    INDEX idx_loc_coords (latitude, longitude),
    CONSTRAINT fk_fl_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 5. Operating Hours
CREATE TABLE IF NOT EXISTS operating_hours (
    id INT AUTO_INCREMENT PRIMARY KEY,
    futsal_id INT NOT NULL,
    day_of_week TINYINT NOT NULL COMMENT '1=Mon .. 7=Sun',
    open_time TIME NOT NULL DEFAULT '06:00:00',
    close_time TIME NOT NULL DEFAULT '22:00:00',
    is_closed TINYINT(1) NOT NULL DEFAULT 0,
    UNIQUE KEY uniq_futsal_day (futsal_id, day_of_week),
    CONSTRAINT fk_oh_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 6. Time Slots (Court-level schedule templates & custom rates)
CREATE TABLE IF NOT EXISTS time_slots (
    id INT AUTO_INCREMENT PRIMARY KEY,
    court_id INT NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    slot_label VARCHAR(50) DEFAULT NULL,
    custom_rate DECIMAL(10,2) DEFAULT NULL,
    is_peak TINYINT(1) NOT NULL DEFAULT 0,
    is_active TINYINT(1) NOT NULL DEFAULT 1,
    UNIQUE KEY uniq_court_slot_time (court_id, start_time, end_time),
    CONSTRAINT fk_ts_court FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 7. Booking Slot Locks (DB-level UNIQUE concurrency guard for FCFS)
CREATE TABLE IF NOT EXISTS booking_slot_locks (
    id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    court_id INT NOT NULL,
    booking_date DATE NOT NULL,
    slot_start TIME NOT NULL,
    active_flag TINYINT DEFAULT 1,
    UNIQUE KEY uniq_active_court_slot (court_id, booking_date, slot_start, active_flag),
    INDEX idx_bsl_booking (booking_id),
    CONSTRAINT fk_bsl_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_bsl_court FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 8. Reviews & Ratings
CREATE TABLE IF NOT EXISTS reviews (
    id INT AUTO_INCREMENT PRIMARY KEY,
    futsal_id INT NOT NULL,
    court_id INT DEFAULT NULL,
    user_id INT NOT NULL,
    booking_id INT DEFAULT NULL,
    rating TINYINT NOT NULL,
    comment TEXT NOT NULL,
    owner_reply TEXT DEFAULT NULL,
    replied_at DATETIME DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_reviews_futsal (futsal_id),
    INDEX idx_reviews_user (user_id),
    CONSTRAINT fk_rev_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE,
    CONSTRAINT fk_rev_court FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE SET NULL,
    CONSTRAINT fk_rev_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_rev_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 9. Favorites
CREATE TABLE IF NOT EXISTS favorites (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    futsal_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    UNIQUE KEY uniq_fav_user_futsal (user_id, futsal_id),
    CONSTRAINT fk_fav_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_fav_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 10. User Preferences (Content-Based Filtering)
CREATE TABLE IF NOT EXISTS user_preferences (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL UNIQUE,
    preferred_city VARCHAR(100) DEFAULT 'Kathmandu',
    preferred_area VARCHAR(120) DEFAULT NULL,
    preferred_lat DECIMAL(10,7) DEFAULT NULL,
    preferred_lng DECIMAL(10,7) DEFAULT NULL,
    max_distance_km DECIMAL(6,2) DEFAULT 15.00,
    budget_min DECIMAL(10,2) DEFAULT 500.00,
    budget_max DECIMAL(10,2) DEFAULT 2500.00,
    preferred_time_slot ENUM('any','morning','afternoon','evening','night') DEFAULT 'evening',
    preferred_surface VARCHAR(80) DEFAULT 'Any',
    preferred_facilities LONGTEXT DEFAULT NULL,
    updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
    CONSTRAINT fk_up_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 11. Booking History Audit Log
CREATE TABLE IF NOT EXISTS booking_history (
    id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    old_status VARCHAR(30) DEFAULT NULL,
    new_status VARCHAR(30) NOT NULL,
    changed_by INT DEFAULT NULL,
    note VARCHAR(255) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_bh_booking (booking_id),
    CONSTRAINT fk_bh_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_bh_user FOREIGN KEY (changed_by) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 12. Chatbot Conversations
CREATE TABLE IF NOT EXISTS chatbot_conversations (
    id INT AUTO_INCREMENT PRIMARY KEY,
    session_key VARCHAR(100) NOT NULL,
    user_id INT DEFAULT NULL,
    role ENUM('user','assistant','system') NOT NULL,
    message TEXT NOT NULL,
    intent VARCHAR(80) DEFAULT NULL,
    metadata LONGTEXT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_chat_session (session_key),
    INDEX idx_chat_user (user_id),
    CONSTRAINT fk_chat_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 13. Prediction Logs (Random Forest Regression)
CREATE TABLE IF NOT EXISTS prediction_logs (
    id INT AUTO_INCREMENT PRIMARY KEY,
    futsal_id INT NOT NULL,
    court_id INT DEFAULT NULL,
    target_date DATE NOT NULL,
    target_hour TINYINT NOT NULL,
    predicted_bookings DECIMAL(8,3) NOT NULL,
    demand_level ENUM('Low','Medium','High','Peak') NOT NULL,
    model_version VARCHAR(50) NOT NULL,
    training_samples INT NOT NULL,
    mae_score DECIMAL(8,4) DEFAULT NULL,
    r2_score DECIMAL(8,4) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_pred_futsal_date (futsal_id, target_date),
    CONSTRAINT fk_pred_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE,
    CONSTRAINT fk_pred_court FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;

-- 14. Customer Segments (K-Means Clustering)
CREATE TABLE IF NOT EXISTS customer_segments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    futsal_id INT DEFAULT NULL,
    cluster_id INT NOT NULL,
    segment_name VARCHAR(80) NOT NULL,
    booking_frequency INT NOT NULL DEFAULT 0,
    avg_booking_price DECIMAL(10,2) NOT NULL DEFAULT 0.00,
    preferred_hour TINYINT DEFAULT NULL,
    weekend_ratio DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
    cancellation_rate DECIMAL(5,4) NOT NULL DEFAULT 0.0000,
    preferred_location VARCHAR(120) DEFAULT NULL,
    computed_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_cs_futsal (futsal_id),
    INDEX idx_cs_user (user_id),
    CONSTRAINT fk_cs_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_cs_futsal FOREIGN KEY (futsal_id) REFERENCES futsals(id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci;
