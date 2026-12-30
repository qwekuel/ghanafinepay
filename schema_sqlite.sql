-- SQLite version of schema.sql, used only by the zero-setup demo (php demo.php)
CREATE TABLE IF NOT EXISTS users (
  user_id INTEGER PRIMARY KEY AUTOINCREMENT,
  full_name TEXT NOT NULL,
  phone TEXT NOT NULL UNIQUE,
  ghana_card TEXT NOT NULL UNIQUE,
  id_type TEXT NOT NULL DEFAULT 'GHANA_CARD' CHECK (id_type IN ('GHANA_CARD','ECOWAS_CARD')),
  nationality TEXT,
  email TEXT UNIQUE,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL DEFAULT 'citizen' CHECK (role IN ('citizen','officer','admin')),
  officer_badge TEXT UNIQUE,
  is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS vehicles (
  vehicle_id INTEGER PRIMARY KEY AUTOINCREMENT,
  plate_number TEXT NOT NULL UNIQUE,
  owner_id INTEGER NULL REFERENCES users(user_id) ON DELETE SET NULL,
  vehicle_type TEXT NOT NULL DEFAULT 'private' CHECK (vehicle_type IN ('private','commercial','motorcycle','okada','dealer','foreign')),
  make TEXT, color TEXT,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS fines (
  fine_id INTEGER PRIMARY KEY AUTOINCREMENT,
  vehicle_id INTEGER NOT NULL REFERENCES vehicles(vehicle_id),
  offence_code TEXT NOT NULL,
  offence_type TEXT NOT NULL,
  location TEXT NOT NULL,
  fine_amount REAL NOT NULL,
  fine_status TEXT NOT NULL DEFAULT 'UNPAID' CHECK (fine_status IN ('UNPAID','PENDING','PAID','COURT','REVIEW','CONTESTED','CANCELLED')),
  source TEXT NOT NULL DEFAULT 'OFFICER' CHECK (source IN ('OFFICER','ANPR')),
  officer_id INTEGER REFERENCES users(user_id),
  offence_count_24months INTEGER NOT NULL DEFAULT 1,
  evidence_image TEXT,
  latitude REAL, longitude REAL,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP,
  due_date TEXT DEFAULT (datetime('now','+14 days')),
  reviewed_by INTEGER REFERENCES users(user_id),
  reviewed_at TEXT NULL
);
CREATE TABLE IF NOT EXISTS payments (
  payment_id INTEGER PRIMARY KEY AUTOINCREMENT,
  fine_id INTEGER NOT NULL REFERENCES fines(fine_id),
  momo_network TEXT NOT NULL DEFAULT 'MTN' CHECK (momo_network IN ('MTN','VODAFONE','TELECEL','AIRTELTIGO')),
  momo_txn_ref TEXT NOT NULL UNIQUE,
  momo_phone TEXT NOT NULL,
  amount_paid REAL NOT NULL,
  payment_status TEXT NOT NULL DEFAULT 'PENDING' CHECK (payment_status IN ('PENDING','PAID','FAILED')),
  verified_by INTEGER REFERENCES users(user_id),
  verified_at TEXT NULL,
  receipt_number TEXT UNIQUE,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE TABLE IF NOT EXISTS audit_logs (
  log_id INTEGER PRIMARY KEY AUTOINCREMENT,
  user_id INTEGER REFERENCES users(user_id),
  action TEXT NOT NULL,
  table_name TEXT, record_id INTEGER, details TEXT, ip_address TEXT,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
CREATE INDEX IF NOT EXISTS idx_fines_vc ON fines(vehicle_id, created_at);
CREATE TABLE IF NOT EXISTS contests (
  contest_id INTEGER PRIMARY KEY AUTOINCREMENT,
  fine_id INTEGER NOT NULL REFERENCES fines(fine_id),
  citizen_id INTEGER NOT NULL REFERENCES users(user_id),
  reason TEXT NOT NULL,
  status TEXT NOT NULL DEFAULT 'PENDING' CHECK (status IN ('PENDING','UPHELD','DISMISSED')),
  decided_by INTEGER REFERENCES users(user_id),
  decision_note TEXT,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP,
  decided_at TEXT NULL
);
CREATE TABLE IF NOT EXISTS sms_log (
  sms_id INTEGER PRIMARY KEY AUTOINCREMENT,
  fine_id INTEGER NULL,
  to_phone TEXT NOT NULL,
  message TEXT NOT NULL,
  status TEXT NOT NULL CHECK (status IN ('SENT','FAILED','LOGGED')),
  provider_response TEXT,
  created_at TEXT DEFAULT CURRENT_TIMESTAMP
);
