-- ঢাকা কিচেন — ডাটাবেস স্কিমা (MariaDB/MySQL; লোকাল পরীক্ষায় SQLite-এ রূপান্তর হয়)
-- বারবার চালালেও ক্ষতি নেই (IF NOT EXISTS)

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  name VARCHAR(120) NOT NULL,
  phone VARCHAR(30) NOT NULL UNIQUE,
  email VARCHAR(150) NULL,
  pass VARCHAR(255) NOT NULL,
  role VARCHAR(20) NOT NULL DEFAULT 'customer',
  status VARCHAR(20) NOT NULL DEFAULT 'active',
  district VARCHAR(80) NULL,
  address TEXT NULL,
  vehicle VARCHAR(80) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS tokens (
  token VARCHAR(80) PRIMARY KEY,
  user_id INT NOT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS restaurants (
  id INT AUTO_INCREMENT PRIMARY KEY,
  owner_id INT NOT NULL,
  name VARCHAR(150) NOT NULL,
  kind VARCHAR(20) NOT NULL DEFAULT 'restaurant',
  description TEXT NULL,
  district VARCHAR(80) NULL,
  address TEXT NULL,
  phone VARCHAR(30) NULL,
  banner VARCHAR(255) NULL,
  logo VARCHAR(255) NULL,
  hours VARCHAR(120) NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  min_order DECIMAL(10,2) NOT NULL DEFAULT 0,
  delivery_fee DECIMAL(10,2) NULL,
  prep_minutes INT NOT NULL DEFAULT 30,
  is_open INT NOT NULL DEFAULT 1,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  commission_rate DECIMAL(5,2) NULL,
  social TEXT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  restaurant_id INT NOT NULL,
  name VARCHAR(150) NOT NULL,
  description TEXT NULL,
  category VARCHAR(80) NULL,
  price DECIMAL(10,2) NOT NULL,
  unit VARCHAR(60) NULL,
  prep_minutes INT NULL,
  image VARCHAR(255) NULL,
  is_available INT NOT NULL DEFAULT 1,
  sort INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS orders (
  id INT AUTO_INCREMENT PRIMARY KEY,
  code VARCHAR(20) NOT NULL UNIQUE,
  customer_id INT NOT NULL,
  restaurant_id INT NOT NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  items_total DECIMAL(10,2) NOT NULL,
  delivery_fee DECIMAL(10,2) NOT NULL DEFAULT 0,
  total DECIMAL(10,2) NOT NULL,
  commission_rate DECIMAL(5,2) NOT NULL,
  commission DECIMAL(10,2) NOT NULL,
  partner_net DECIMAL(10,2) NOT NULL,
  payment_method VARCHAR(10) NOT NULL,
  payment_status VARCHAR(20) NOT NULL DEFAULT 'unpaid',
  payment_ref VARCHAR(120) NULL,
  payment_proof VARCHAR(255) NULL,
  delivery_mode VARCHAR(20) NOT NULL DEFAULT 'own_rider',
  rider_id INT NULL,
  courier_provider VARCHAR(30) NULL,
  courier_ref VARCHAR(120) NULL,
  tracking_url VARCHAR(255) NULL,
  customer_name VARCHAR(120) NOT NULL,
  phone VARCHAR(30) NOT NULL,
  address TEXT NOT NULL,
  district VARCHAR(80) NULL,
  lat DECIMAL(10,7) NULL,
  lng DECIMAL(10,7) NULL,
  note TEXT NULL,
  eta_minutes INT NOT NULL DEFAULT 45,
  settled INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL,
  updated_at DATETIME NOT NULL,
  delivered_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS order_items (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  item_id INT NOT NULL,
  name VARCHAR(150) NOT NULL,
  unit VARCHAR(60) NULL,
  price DECIMAL(10,2) NOT NULL,
  qty INT NOT NULL,
  subtotal DECIMAL(10,2) NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS order_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  order_id INT NOT NULL,
  status VARCHAR(30) NOT NULL,
  note TEXT NULL,
  by_user INT NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS notifications (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NOT NULL,
  title VARCHAR(200) NOT NULL,
  body TEXT NULL,
  link VARCHAR(200) NULL,
  is_read INT NOT NULL DEFAULT 0,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS ledger (
  id INT AUTO_INCREMENT PRIMARY KEY,
  restaurant_id INT NOT NULL,
  order_id INT NULL,
  type VARCHAR(20) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS wallet_requests (
  id INT AUTO_INCREMENT PRIMARY KEY,
  restaurant_id INT NOT NULL,
  type VARCHAR(20) NOT NULL,
  amount DECIMAL(10,2) NOT NULL,
  method VARCHAR(60) NULL,
  ref VARCHAR(160) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'pending',
  admin_note VARCHAR(255) NULL,
  created_at DATETIME NOT NULL,
  processed_at DATETIME NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS settings (
  k VARCHAR(60) PRIMARY KEY,
  v TEXT NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE INDEX IF NOT EXISTS idx_items_rest ON items (restaurant_id);
CREATE INDEX IF NOT EXISTS idx_orders_cust ON orders (customer_id);
CREATE INDEX IF NOT EXISTS idx_orders_rest ON orders (restaurant_id);
CREATE INDEX IF NOT EXISTS idx_orders_rider ON orders (rider_id);
CREATE INDEX IF NOT EXISTS idx_oi_order ON order_items (order_id);
CREATE INDEX IF NOT EXISTS idx_ev_order ON order_events (order_id);
CREATE INDEX IF NOT EXISTS idx_notif_user ON notifications (user_id);
CREATE INDEX IF NOT EXISTS idx_ledger_rest ON ledger (restaurant_id);
