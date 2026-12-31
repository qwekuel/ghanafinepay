ALTER TABLE users
  ADD COLUMN phone_verified_at DATETIME NULL,
  ADD COLUMN failed_logins INT NOT NULL DEFAULT 0,
  ADD COLUMN locked_until DATETIME NULL,
  ADD COLUMN session_version INT NOT NULL DEFAULT 1,
  ADD COLUMN must_change_password BOOLEAN NOT NULL DEFAULT FALSE,
  ADD COLUMN totp_secret VARCHAR(64) NULL,
  ADD COLUMN totp_last_step BIGINT NULL;

-- Accounts that already exist stay usable
UPDATE users SET phone_verified_at = created_at;
-- One phone format for Ghana numbers (rows that would collide are left as they are)
UPDATE IGNORE users SET phone = CONCAT('0', SUBSTRING(phone, 5)) WHERE phone LIKE '+233%';

CREATE TABLE IF NOT EXISTS otp_codes (
  code_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  purpose ENUM('VERIFY','RESET') NOT NULL,
  code_hash VARCHAR(255) NOT NULL,
  expires_at DATETIME NOT NULL,
  attempts INT NOT NULL DEFAULT 0,
  used BOOLEAN NOT NULL DEFAULT FALSE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
  INDEX idx_otp_user (user_id, purpose)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS ownership_claims (
  claim_id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  vehicle_id INT NOT NULL,
  vehicle_type VARCHAR(20) NOT NULL,
  status ENUM('PENDING','APPROVED','REJECTED') NOT NULL DEFAULT 'PENDING',
  decided_by INT NULL,
  decided_at DATETIME NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(user_id) ON DELETE CASCADE,
  FOREIGN KEY (vehicle_id) REFERENCES vehicles(vehicle_id),
  FOREIGN KEY (decided_by) REFERENCES users(user_id),
  INDEX idx_claim_status (status)
) ENGINE=InnoDB;
