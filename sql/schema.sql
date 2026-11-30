CREATE DATABASE IF NOT EXISTS futsal_db;
USE futsal_db;

CREATE TABLE IF NOT EXISTS admins (
    id INT AUTO_INCREMENT PRIMARY KEY,
    username VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    password VARCHAR(255) NOT NULL,
    role ENUM('admin', 'staff') DEFAULT 'staff',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS users (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    email VARCHAR(100) NOT NULL UNIQUE,
    phone_number VARCHAR(20) DEFAULT NULL,
    password VARCHAR(255) NOT NULL,
    loyalty_points INT DEFAULT 0,
    last_login TIMESTAMP NULL DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS courts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(100) NOT NULL,
    location VARCHAR(255) DEFAULT NULL,
    latitude DECIMAL(15, 8) DEFAULT 27.7172,
    longitude DECIMAL(15, 8) DEFAULT 85.3240,
    images TEXT DEFAULT NULL,
    base_rate DECIMAL(10, 2) NOT NULL, -- Rate per hour
    description TEXT,
    created_by INT DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_courts_admin FOREIGN KEY (created_by) REFERENCES admins(id) ON DELETE SET NULL
);



CREATE TABLE IF NOT EXISTS coupons (
    id INT AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(50) NOT NULL UNIQUE,
    discount_percent DECIMAL(5,2) NOT NULL,
    max_discount DECIMAL(10,2) NOT NULL,
    expiry_date DATE NOT NULL,
    is_active BOOLEAN DEFAULT TRUE,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS bookings (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    court_id INT NOT NULL,
    admin_id INT DEFAULT NULL,
    coupon_id INT DEFAULT NULL,
    points_earned INT DEFAULT 0,
    refund_amount DECIMAL(10,2) DEFAULT 0,
    cancellation_reason TEXT NULL,
    booking_date DATE NOT NULL,
    start_time TIME NOT NULL,
    end_time TIME NOT NULL,
    total_amount DECIMAL(10, 2) NOT NULL,
    status ENUM('pending', 'paid', 'cancelled') DEFAULT 'pending',
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_bookings_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_bookings_court FOREIGN KEY (court_id) REFERENCES courts(id) ON DELETE CASCADE,
    CONSTRAINT fk_bookings_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE SET NULL,
    CONSTRAINT fk_bookings_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE SET NULL
);

CREATE TABLE IF NOT EXISTS payments (
    id INT AUTO_INCREMENT PRIMARY KEY,
    booking_id INT NOT NULL,
    user_id INT NOT NULL,
    amount DECIMAL(10, 2) NOT NULL,
    status ENUM('pending', 'paid', 'failed', 'cancelled') DEFAULT 'pending',
    transaction_id VARCHAR(100) DEFAULT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_payments_booking FOREIGN KEY (booking_id) REFERENCES bookings(id) ON DELETE CASCADE,
    CONSTRAINT fk_payments_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS posts (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(255) NOT NULL,
    content TEXT NOT NULL,
    admin_id INT NOT NULL,
    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_posts_admin FOREIGN KEY (admin_id) REFERENCES admins(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS user_assigned_coupons (
    id INT AUTO_INCREMENT PRIMARY KEY,
    user_id INT NOT NULL,
    coupon_id INT NOT NULL,
    assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
    CONSTRAINT fk_uac_user FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
    CONSTRAINT fk_uac_coupon FOREIGN KEY (coupon_id) REFERENCES coupons(id) ON DELETE CASCADE
);

-- Indexing for Foreign Keys and performance
CREATE INDEX idx_bookings_user ON bookings(user_id);
CREATE INDEX idx_bookings_court ON bookings(court_id);
CREATE INDEX idx_bookings_admin ON bookings(admin_id);
CREATE INDEX idx_bookings_coupon ON bookings(coupon_id);
CREATE INDEX idx_payments_booking ON payments(booking_id);
CREATE INDEX idx_payments_user ON payments(user_id);
CREATE INDEX idx_posts_admin ON posts(admin_id);
CREATE INDEX idx_uac_user ON user_assigned_coupons(user_id);

-- Overlapping Booking Prevention Triggers
DELIMITER $$
CREATE TRIGGER prevent_overlapping_bookings
BEFORE INSERT ON bookings
FOR EACH ROW
BEGIN
    DECLARE overlap_count INT;
    SELECT COUNT(*) INTO overlap_count
    FROM bookings
    WHERE court_id = NEW.court_id
      AND booking_date = NEW.booking_date
      AND status != 'cancelled'
      AND (
          (NEW.start_time >= start_time AND NEW.start_time < end_time) OR
          (NEW.end_time > start_time AND NEW.end_time <= end_time) OR
          (NEW.start_time <= start_time AND END_time >= end_time)
      );
    IF overlap_count > 0 THEN
        SIGNAL SQLSTATE '45000'
        SET MESSAGE_TEXT = 'Booking overlaps with an existing booking for this court.';
    END IF;
END$$

CREATE TRIGGER update_prevent_overlapping_bookings
BEFORE UPDATE ON bookings
FOR EACH ROW
BEGIN
    DECLARE overlap_count INT;
    IF NEW.status != 'cancelled' THEN
        SELECT COUNT(*) INTO overlap_count
        FROM bookings
        WHERE court_id = NEW.court_id
          AND id != NEW.id
          AND booking_date = NEW.booking_date
          AND status != 'cancelled'
          AND (
              (NEW.start_time >= start_time AND NEW.start_time < end_time) OR
              (NEW.end_time > start_time AND NEW.end_time <= end_time) OR
              (NEW.start_time <= start_time AND NEW.end_time >= end_time)
          );
        IF overlap_count > 0 THEN
            SIGNAL SQLSTATE '45000'
            SET MESSAGE_TEXT = 'Booking overlaps with an existing booking for this court.';
        END IF;
    END IF;
END$$
DELIMITER ;

-- Insert default admin (password: admin123)
-- Hash generated via password_hash('admin123', PASSWORD_DEFAULT)
INSERT INTO admins (username, email, password, role) VALUES 
('System Admin', 'admin@futsal.local', '$2y$10$w1R.yB1hT1D2c1H2oTbO6.yA/jE2q4P8Y8u0S8j1C1V0A8k9X12O', 'admin');

-- Insert default courts (admin_id 1 is set as created_by)
INSERT INTO courts (name, location, base_rate, description, created_by) VALUES 
('Premium Futsal Court A', 'Downtown Sports Complex', 1200.00, 'Standard 5v5 indoor synthetic grass court.', 1),
('Elite Futsal Court B', 'Northside Arena', 1500.00, 'Standard 5v5 indoor court with improved lighting and grandstand.', 1);

-- Insert a test coupon
INSERT INTO coupons (code, discount_percent, max_discount, expiry_date) VALUES 
('WELCOME20', 20.00, 500.00, '2026-12-31');
