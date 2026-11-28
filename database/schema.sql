-- আমানত পে: MySQL ডাটাবেস কাঠামো
-- Hostinger hPanel > Databases > phpMyAdmin-এ এই ফাইলটা Import করুন।

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  phone VARCHAR(15) NOT NULL UNIQUE,
  name VARCHAR(60) NOT NULL,
  role VARCHAR(10) NOT NULL DEFAULT 'buyer',
  shop VARCHAR(60) NOT NULL DEFAULT '',
  kyc VARCHAR(10) NOT NULL DEFAULT 'none',
  kyc_files TEXT NULL,
  kyc_address TEXT NULL,
  payout_method VARCHAR(30) NULL,
  payout_acct VARCHAR(30) NULL,
  payout_name VARCHAR(60) NULL,
  created_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS otps (
  id INT AUTO_INCREMENT PRIMARY KEY,
  phone VARCHAR(15) NOT NULL,
  code_hash VARCHAR(255) NOT NULL,
  tries INT NOT NULL DEFAULT 0,
  expires_at INT NOT NULL,
  created_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tokens (
  token_hash CHAR(64) PRIMARY KEY,
  user_id INT NOT NULL,
  expires_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS orders (
  id VARCHAR(12) PRIMARY KEY,
  seller_id INT NOT NULL,
  buyer_id INT NULL,
  item VARCHAR(80) NOT NULL,
  descr VARCHAR(300) NOT NULL DEFAULT '',
  price INT NOT NULL,
  policy VARCHAR(60) NOT NULL,
  buyer_name VARCHAR(60) NOT NULL DEFAULT '',
  status VARCHAR(12) NOT NULL DEFAULT 'created',
  method VARCHAR(20) NULL,
  txn VARCHAR(60) NULL,
  courier VARCHAR(30) NULL,
  tracking VARCHAR(40) NULL,
  delivered_at INT NULL,
  auto_released INT NOT NULL DEFAULT 0,
  created_at INT NOT NULL,
  updated_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS disputes (
  order_id VARCHAR(12) PRIMARY KEY,
  reason VARCHAR(60) NOT NULL,
  note TEXT NOT NULL,
  file VARCHAR(120) NOT NULL,
  reply TEXT NULL,
  decision VARCHAR(10) NULL,
  created_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notes (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  msg VARCHAR(300) NOT NULL,
  is_read INT NOT NULL DEFAULT 0,
  created_at INT NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX idx_orders_seller ON orders (seller_id);
CREATE INDEX idx_orders_buyer ON orders (buyer_id);
CREATE INDEX idx_orders_status ON orders (status);
CREATE INDEX idx_notes_user ON notes (user_id);
CREATE INDEX idx_otps_phone ON otps (phone);
