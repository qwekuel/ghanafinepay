-- Upgrade a GhanaFinePay database created with the first version (run once, in phpMyAdmin > SQL, with the ghanafinepay database selected)
USE ghanafinepay;
ALTER TABLE vehicles MODIFY vehicle_type ENUM('private','commercial','motorcycle','okada','dealer','foreign') NOT NULL DEFAULT 'private';
ALTER TABLE fines MODIFY fine_status ENUM('UNPAID','PENDING','PAID','COURT','REVIEW','CONTESTED','CANCELLED') NOT NULL DEFAULT 'UNPAID';
ALTER TABLE fines ADD COLUMN reviewed_by INT NULL, ADD COLUMN reviewed_at TIMESTAMP NULL, ADD FOREIGN KEY (reviewed_by) REFERENCES users(user_id);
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

-- Foreign (ECOWAS card) sign-up
ALTER TABLE users MODIFY phone VARCHAR(20) NOT NULL, MODIFY ghana_card VARCHAR(30) NOT NULL,
  ADD COLUMN id_type ENUM('GHANA_CARD','ECOWAS_CARD') NOT NULL DEFAULT 'GHANA_CARD',
  ADD COLUMN nationality CHAR(2) NULL;
ALTER TABLE payments MODIFY momo_phone VARCHAR(20) NOT NULL;

-- TELECEL network (Vodafone's new name)
ALTER TABLE payments MODIFY momo_network ENUM('MTN','VODAFONE','TELECEL','AIRTELTIGO') NOT NULL DEFAULT 'MTN';
