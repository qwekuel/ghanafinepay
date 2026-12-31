-- Ticket numbers: given when a fine becomes active (a camera detection has none until an officer approves it)
ALTER TABLE fines
  ADD COLUMN ticket_number CHAR(10) NULL UNIQUE,
  ADD COLUMN liable_id INT NULL COMMENT 'Owner when the plate changed hands; NULL = the current owner answers for the fine',
  ADD COLUMN camera_id VARCHAR(40) NULL,
  ADD COLUMN confidence DECIMAL(4,3) NULL,
  ADD CONSTRAINT fk_fines_liable FOREIGN KEY (liable_id) REFERENCES users(user_id);
UPDATE fines SET ticket_number = LPAD(FLOOR(RAND() * 10000000000), 10, '0') WHERE fine_status <> 'REVIEW';

ALTER TABLE payments
  ADD COLUMN payer_id INT NULL COMMENT 'Account that paid; NULL = guest or USSD',
  ADD COLUMN provider_ref VARCHAR(20) NULL COMMENT 'Transaction ID from the payer''s Mobile Money message',
  ADD COLUMN channel ENUM('WEB','GUEST','USSD') NOT NULL DEFAULT 'WEB',
  ADD COLUMN refund_status ENUM('NONE','DUE','DONE') NOT NULL DEFAULT 'NONE',
  ADD INDEX idx_provider_ref (provider_ref),
  ADD CONSTRAINT fk_payments_payer FOREIGN KEY (payer_id) REFERENCES users(user_id);
UPDATE payments p JOIN fines f ON p.fine_id = f.fine_id JOIN vehicles v ON f.vehicle_id = v.vehicle_id SET p.payer_id = v.owner_id;
UPDATE payments SET refund_status = 'DUE' WHERE payment_id IN
  (SELECT record_id FROM audit_logs WHERE table_name = 'payments' AND action IN ('DUPLICATE_PAYMENT', 'PAYMENT_NEEDS_REVIEW'));

-- What the Mobile Money provider says was received. One line can settle one payment only.
CREATE TABLE IF NOT EXISTS momo_statement (
  statement_id INT AUTO_INCREMENT PRIMARY KEY,
  provider_ref VARCHAR(20) NOT NULL UNIQUE,
  network ENUM('MTN','TELECEL','AIRTELTIGO') NOT NULL,
  sender_phone VARCHAR(20) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  received_at DATETIME NOT NULL,
  source ENUM('SIMULATOR','IMPORT') NOT NULL,
  payment_id INT NULL UNIQUE,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (payment_id) REFERENCES payments(payment_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS rate_limits (
  bucket CHAR(64) NOT NULL PRIMARY KEY,
  hits INT NOT NULL,
  resets_at DATETIME NOT NULL,
  INDEX idx_rate_reset (resets_at)
) ENGINE=InnoDB;
