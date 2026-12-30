-- Requires MySQL 8.0.13+ or MariaDB 10.4+ (XAMPP). Upgrading an older database? Run migrate_v2.sql instead.
CREATE DATABASE IF NOT EXISTS ghanafinepay CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
USE ghanafinepay;

CREATE TABLE IF NOT EXISTS users (
  user_id INT AUTO_INCREMENT PRIMARY KEY,
  full_name VARCHAR(100) NOT NULL,
  phone VARCHAR(20) NOT NULL UNIQUE,
  ghana_card VARCHAR(30) NOT NULL UNIQUE COMMENT 'National ID number: Ghana Card, or ECOWAS card as CC-number for foreign nationals',
  id_type ENUM('GHANA_CARD','ECOWAS_CARD') NOT NULL DEFAULT 'GHANA_CARD',
  nationality CHAR(2) NULL,
  email VARCHAR(100) UNIQUE,
  password_hash VARCHAR(255) NOT NULL,
  role ENUM('citizen','officer','admin') NOT NULL DEFAULT 'citizen',
  officer_badge VARCHAR(20) UNIQUE,
  is_active BOOLEAN NOT NULL DEFAULT TRUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_role (role)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS vehicles (
  vehicle_id INT AUTO_INCREMENT PRIMARY KEY,
  plate_number VARCHAR(20) NOT NULL UNIQUE,
  owner_id INT NULL,
  vehicle_type ENUM('private','commercial','motorcycle','okada','dealer','foreign') NOT NULL DEFAULT 'private',
  make VARCHAR(50),
  color VARCHAR(30),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (owner_id) REFERENCES users(user_id) ON DELETE SET NULL,
  INDEX idx_owner (owner_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS fines (
  fine_id INT AUTO_INCREMENT PRIMARY KEY,
  vehicle_id INT NOT NULL,
  offence_code VARCHAR(30) NOT NULL,
  offence_type VARCHAR(150) NOT NULL,
  location VARCHAR(150) NOT NULL,
  fine_amount DECIMAL(10,2) NOT NULL,
  fine_status ENUM('UNPAID','PENDING','PAID','COURT','REVIEW','CONTESTED','CANCELLED') NOT NULL DEFAULT 'UNPAID',
  source ENUM('OFFICER','ANPR') NOT NULL DEFAULT 'OFFICER',
  officer_id INT,
  offence_count_24months INT NOT NULL DEFAULT 1,
  evidence_image VARCHAR(255),
  latitude DECIMAL(10,8),
  longitude DECIMAL(11,8),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  due_date DATETIME DEFAULT (CURRENT_TIMESTAMP + INTERVAL 14 DAY),
  reviewed_by INT NULL,
  reviewed_at TIMESTAMP NULL,
  FOREIGN KEY (reviewed_by) REFERENCES users(user_id),
  FOREIGN KEY (vehicle_id) REFERENCES vehicles(vehicle_id),
  FOREIGN KEY (officer_id) REFERENCES users(user_id),
  INDEX idx_status (fine_status),
  INDEX idx_vehicle (vehicle_id),
  INDEX idx_created (created_at),
  INDEX idx_vehicle_created (vehicle_id, created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS payments (
  payment_id INT AUTO_INCREMENT PRIMARY KEY,
  fine_id INT NOT NULL,
  momo_network ENUM('MTN','VODAFONE','TELECEL','AIRTELTIGO') NOT NULL DEFAULT 'MTN',
  momo_txn_ref VARCHAR(100) NOT NULL UNIQUE,
  momo_phone VARCHAR(20) NOT NULL,
  amount_paid DECIMAL(10,2) NOT NULL,
  payment_status ENUM('PENDING','PAID','FAILED') NOT NULL DEFAULT 'PENDING',
  verified_by INT,
  verified_at TIMESTAMP NULL,
  receipt_number VARCHAR(30) UNIQUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (fine_id) REFERENCES fines(fine_id),
  FOREIGN KEY (verified_by) REFERENCES users(user_id),
  INDEX idx_fine (fine_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS audit_logs (
  log_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT,
  action VARCHAR(100) NOT NULL,
  table_name VARCHAR(50),
  record_id INT,
  details JSON,
  ip_address VARCHAR(45),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(user_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS contests (
  contest_id INT AUTO_INCREMENT PRIMARY KEY,
  fine_id INT NOT NULL,
  citizen_id INT NOT NULL,
  reason TEXT NOT NULL,
  status ENUM('PENDING','UPHELD','DISMISSED') NOT NULL DEFAULT 'PENDING',
  decided_by INT NULL,
  decision_note VARCHAR(255),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  decided_at TIMESTAMP NULL,
  FOREIGN KEY (fine_id) REFERENCES fines(fine_id),
  FOREIGN KEY (citizen_id) REFERENCES users(user_id),
  FOREIGN KEY (decided_by) REFERENCES users(user_id),
  INDEX idx_contest_status (status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS sms_log (
  sms_id INT AUTO_INCREMENT PRIMARY KEY,
  fine_id INT NULL,
  to_phone VARCHAR(20) NOT NULL,
  message VARCHAR(480) NOT NULL,
  status ENUM('SENT','FAILED','LOGGED') NOT NULL,
  provider_response VARCHAR(255),
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  INDEX idx_sms_created (created_at)
) ENGINE=InnoDB;
-- Demo users: run seed.php (or open public/setup.php). Passwords are hashed with bcrypt at runtime.
