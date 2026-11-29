<?php
// ঢাকা কিচেন — সাধারণ ফাংশন (ডাটাবেস, লগইন, নোটিফিকেশন, ওয়ালেট)
date_default_timezone_set('Asia/Kuala_Lumpur');

function cfg($k = null, $d = null) {
  static $c = null;
  if ($c === null) {
    $f = __DIR__ . '/config.php';
    $c = file_exists($f) ? require $f : [];
  }
  return $k === null ? $c : ($c[$k] ?? $d);
}

function db() {
  static $pdo = null;
  if ($pdo) return $pdo;
  $dsn = cfg('db_dsn', 'sqlite:' . __DIR__ . '/uploads/private/local.sqlite');
  $pdo = new PDO($dsn, cfg('db_user'), cfg('db_pass'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
  ]);
  if (str_starts_with($dsn, 'sqlite:')) $pdo->exec('PRAGMA foreign_keys=OFF');
  return $pdo;
}
function is_sqlite() { return db()->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite'; }
function q($sql, $p = []) { $s = db()->prepare($sql); $s->execute($p); return $s; }
function one($sql, $p = []) { $r = q($sql, $p)->fetch(); return $r ?: null; }
function all($sql, $p = []) { return q($sql, $p)->fetchAll(); }
function ins($table, $row) {
  $cols = array_keys($row);
  q("INSERT INTO $table (" . implode(',', $cols) . ") VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")", array_values($row));
  return (int)db()->lastInsertId();
}
function upd($table, $row, $id) {
  if (!$row) return;
  $set = implode(',', array_map(fn($c) => "$c=?", array_keys($row)));
  q("UPDATE $table SET $set WHERE id=?", [...array_values($row), $id]);
}
function now() { return date('Y-m-d H:i:s'); }
function money($v) { return round((float)$v, 2); }

function migrate() {
  $sql = '';
  foreach ([dirname(__DIR__, 2) . '/database/schema.sql', '/opt/app/database/schema.sql'] as $f) if (is_file($f)) { $sql = file_get_contents($f); break; }
  if (!$sql) throw new RuntimeException('schema.sql পাওয়া যায়নি');
  $sql = preg_replace('/^--.*$/m', '', $sql);
  if (is_sqlite()) {
    $sql = str_replace('INT AUTO_INCREMENT PRIMARY KEY', 'INTEGER PRIMARY KEY AUTOINCREMENT', $sql);
    $sql = preg_replace('/\)\s*ENGINE=[^;]*;/', ');', $sql);
  }
  foreach (array_filter(array_map('trim', explode(';', $sql))) as $st) {
    try { db()->exec($st); }
    catch (Throwable $t) {
      $m = $t->getMessage();
      if (stripos($m, 'Duplicate key') === false && stripos($m, 'already exists') === false) throw $t;
    }
  }
  // নতুন কলাম (পুরোনো ডাটাবেসেও যোগ হবে)
  foreach (['google_id VARCHAR(64) NULL', 'facebook_id VARCHAR(64) NULL', 'avatar VARCHAR(255) NULL'] as $col) {
    try { db()->exec("ALTER TABLE users ADD COLUMN $col"); }
    catch (Throwable $t) { if (stripos($t->getMessage(), 'duplicate column') === false) throw $t; }
  }
  // ডিফল্ট সেটিংস
  foreach (default_settings() as $k => $v) {
    if (!one('SELECT k FROM settings WHERE k=?', [$k])) ins('settings', ['k' => $k, 'v' => json_encode($v, JSON_UNESCAPED_UNICODE)]);
  }
  // সাপোর্ট WhatsApp নম্বর ফাঁকা থাকলে ডিফল্ট বসানো
  $app = setting('app');
  if (empty($app['whatsapp'])) { $app['whatsapp'] = DEFAULT_WHATSAPP; if (empty($app['support_phone'])) $app['support_phone'] = DEFAULT_WHATSAPP; set_setting('app', $app); }
  // অ্যাডমিন অ্যাকাউন্ট (প্রথমবার তৈরি হয়; পরে পাসওয়ার্ড অ্যাপ থেকে বদলানো যায়)
  $ap = cfg('admin_phone'); $hash = cfg('admin_password_hash');
  if ($ap && $hash) {
    $u = one('SELECT id FROM users WHERE phone=?', [norm_phone($ap)]);
    if (!$u) ins('users', ['name' => 'অ্যাডমিন', 'phone' => norm_phone($ap), 'pass' => $hash, 'role' => 'admin', 'status' => 'active', 'created_at' => now()]);
    elseif (cfg('admin_reset')) q("UPDATE users SET role='admin', status='active', pass=? WHERE id=?", [$hash, $u['id']]);
    else q("UPDATE users SET role='admin', status='active' WHERE id=?", [$u['id']]);
  }
}

const DEFAULT_WHATSAPP = '60148668618';
function default_settings() {
  return [
    'app' => ['name' => 'ঢাকা কিচেন', 'tagline' => 'মালয়েশিয়ায় ঘরের স্বাদের বাংলা খাবার', 'support_phone' => DEFAULT_WHATSAPP, 'whatsapp' => DEFAULT_WHATSAPP],
    'auth' => ['google_client_id' => '', 'facebook_app_id' => '', 'facebook_app_secret' => ''],
    'commission_rate' => 10,
    'delivery' => ['default_fee' => 5, 'delivery_minutes' => 30, 'free_above' => 0],
    'payment' => [
      'tng' => ['enabled' => true, 'name' => '', 'number' => '', 'qr' => '', 'note' => 'Touch ’n Go eWallet দিয়ে পাঠিয়ে রেফারেন্স নম্বর দিন'],
      'bank' => ['enabled' => true, 'bank' => '', 'account_name' => '', 'account_no' => '', 'note' => 'ব্যাংক / DuitNow ট্রান্সফার করে রেফারেন্স দিন'],
      'cod' => ['enabled' => true, 'note' => 'খাবার হাতে পেয়ে নগদ টাকা দিন'],
    ],
    'social' => ['facebook' => '', 'tiktok' => '', 'youtube' => '', 'linkedin' => '', 'instagram' => '', 'whatsapp' => ''],
    'couriers' => [
      'lalamove' => ['enabled' => false, 'api_key' => '', 'api_secret' => '', 'market' => 'MY', 'sandbox' => true],
      'grab' => ['enabled' => false, 'client_id' => '', 'client_secret' => '', 'sandbox' => true],
      'bolt' => ['enabled' => false, 'api_key' => ''],
      'custom' => ['enabled' => false, 'name' => '', 'webhook_url' => '', 'secret' => ''],
    ],
    'districts' => ['Kuala Lumpur', 'Petaling Jaya', 'Shah Alam', 'Subang Jaya', 'Klang', 'Puchong', 'Cheras', 'Ampang', 'Kajang', 'Seri Kembangan', 'Rawang', 'Selayang', 'Putrajaya', 'Cyberjaya', 'Seremban', 'Melaka', 'Johor Bahru', 'Penang', 'Ipoh', 'Kota Kinabalu', 'Kuching'],
  ];
}
function setting($k) {
  if (!array_key_exists($k, $GLOBALS['__settings'] ??= [])) {
    $r = one('SELECT v FROM settings WHERE k=?', [$k]);
    $GLOBALS['__settings'][$k] = $r ? json_decode($r['v'], true) : (default_settings()[$k] ?? null);
  }
  return $GLOBALS['__settings'][$k];
}
function set_setting($k, $v) {
  $j = json_encode($v, JSON_UNESCAPED_UNICODE);
  if (one('SELECT k FROM settings WHERE k=?', [$k])) q('UPDATE settings SET v=? WHERE k=?', [$j, $k]);
  else ins('settings', ['k' => $k, 'v' => $j]);
  $GLOBALS['__settings'][$k] = $v;
}

// ---------- উত্তর ----------
function out($data, $code = 200) {
  http_response_code($code);
  header('Content-Type: application/json; charset=utf-8');
  echo json_encode($data, JSON_UNESCAPED_UNICODE);
  exit;
}
function fail($msg, $code = 400) { out(['error' => $msg], $code); }
function input() {
  static $in = null;
  if ($in !== null) return $in;
  $ct = $_SERVER['CONTENT_TYPE'] ?? '';
  if (stripos($ct, 'application/json') !== false) $in = json_decode(file_get_contents('php://input'), true) ?: [];
  else $in = $_POST;
  return $in;
}
function inp($k, $d = null) { $v = input()[$k] ?? $d; return is_string($v) ? trim($v) : $v; }
function norm_phone($p) {
  $p = preg_replace('/[^0-9+]/', '', (string)$p);
  if (str_starts_with($p, '+')) $p = substr($p, 1);
  if (str_starts_with($p, '0')) $p = '6' . $p;           // মালয়েশিয়া: 01x → 601x
  return $p;
}

// ---------- লগইন ----------
function current_user() {
  static $u = false;
  if ($u !== false) return $u;
  $h = $_SERVER['HTTP_AUTHORIZATION'] ?? ($_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? '');
  if (!$h && function_exists('apache_request_headers')) { foreach (apache_request_headers() as $k => $v) if (strtolower($k) === 'authorization') $h = $v; }
  $t = $_SERVER['HTTP_X_DK_TOKEN'] ?? '';
  if (!$t) $t = str_starts_with($h, 'Bearer ') ? substr($h, 7) : ($_GET['t'] ?? '');
  $u = null;
  if ($t) {
    $u = one('SELECT u.* FROM tokens t JOIN users u ON u.id=t.user_id WHERE t.token=?', [$t]);
    if ($u && $u['status'] === 'blocked') $u = null;
  }
  return $u;
}
function need($roles = null) {
  $u = current_user();
  if (!$u) fail('অনুগ্রহ করে লগইন করুন', 401);
  if ($roles && !in_array($u['role'], (array)$roles, true)) fail('এই কাজের অনুমতি নেই', 403);
  return $u;
}
function public_user($u) {
  unset($u['pass']);
  return $u;
}
function my_restaurant($u) {
  return one('SELECT * FROM restaurants WHERE owner_id=? ORDER BY id LIMIT 1', [$u['id']]);
}

// ---------- নোটিফিকেশন ----------
function notify($userIds, $title, $body = '', $link = '') {
  foreach (array_unique(array_filter((array)$userIds)) as $uid)
    ins('notifications', ['user_id' => $uid, 'title' => $title, 'body' => $body, 'link' => $link, 'is_read' => 0, 'created_at' => now()]);
}
function admin_ids() { return array_column(all("SELECT id FROM users WHERE role='admin' AND status='active'"), 'id'); }

// ---------- ফাইল আপলোড ----------
function save_upload($field, $private = false) {
  if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return null;
  $f = $_FILES[$field];
  if ($f['error'] !== UPLOAD_ERR_OK) fail('ফাইল আপলোড হয়নি');
  if ($f['size'] > 6 * 1024 * 1024) fail('ছবি ৬ MB-এর বেশি হতে পারবে না');
  $info = @getimagesize($f['tmp_name']);
  $ext = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'][$info['mime'] ?? ''] ?? null;
  if (!$ext) fail('শুধু ছবি (JPG, PNG, WEBP) দেওয়া যাবে');
  $name = bin2hex(random_bytes(12)) . '.' . $ext;
  $dir = $private ? __DIR__ . '/uploads/private' : dirname(__DIR__) . '/uploads';
  if (!is_dir($dir)) mkdir($dir, 0775, true);
  if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) fail('ছবি রাখা যায়নি');
  return $private ? $name : 'uploads/' . $name;
}

// ---------- অর্ডার ও ওয়ালেট ----------
const STATUS_BN = [
  'pending' => 'নতুন অর্ডার', 'accepted' => 'গ্রহণ করা হয়েছে', 'preparing' => 'রান্না হচ্ছে', 'ready' => 'প্রস্তুত',
  'on_the_way' => 'ডেলিভারিতে আছে', 'delivered' => 'পৌঁছে গেছে', 'cancelled' => 'বাতিল', 'rejected' => 'নেওয়া হয়নি',
];
function order_event($oid, $status, $note = '', $by = null) {
  ins('order_events', ['order_id' => $oid, 'status' => $status, 'note' => $note, 'by_user' => $by, 'created_at' => now()]);
}
function order_people($o) {
  $owner = one('SELECT owner_id FROM restaurants WHERE id=?', [$o['restaurant_id']]);
  return ['customer' => (int)$o['customer_id'], 'partner' => (int)($owner['owner_id'] ?? 0), 'rider' => (int)($o['rider_id'] ?? 0)];
}
// ডেলিভারির পর পার্টনারের হিসাবে লেখা:
// নগদ টাকা পার্টনারের হাতে (নিজে ডেলিভারি/পিকআপ, COD) → কমিশন পার্টনারের "বাকি" (-)।
// বাকি সব ক্ষেত্রে টাকা প্ল্যাটফর্মের কাছে → পার্টনারের পাওনা (+ খাবারের দাম − কমিশন)।
function settle_order($o) {
  if ((int)$o['settled']) return;
  $partnerHoldsCash = $o['payment_method'] === 'cod' && in_array($o['delivery_mode'], ['partner_self', 'pickup'], true);
  if ($partnerHoldsCash) {
    ins('ledger', ['restaurant_id' => $o['restaurant_id'], 'order_id' => $o['id'], 'type' => 'commission', 'amount' => -money($o['commission']), 'note' => "অর্ডার {$o['code']}: নগদ আপনার কাছে, কমিশন {$o['commission_rate']}% বাকি", 'created_at' => now()]);
  } else {
    ins('ledger', ['restaurant_id' => $o['restaurant_id'], 'order_id' => $o['id'], 'type' => 'sale', 'amount' => money($o['partner_net']), 'note' => "অর্ডার {$o['code']}: বিক্রি RM {$o['items_total']} − কমিশন RM {$o['commission']}", 'created_at' => now()]);
  }
  q('UPDATE orders SET settled=1 WHERE id=?', [$o['id']]);
}
function wallet_summary($rid) {
  $bal = (float)(one('SELECT COALESCE(SUM(amount),0) s FROM ledger WHERE restaurant_id=?', [$rid])['s'] ?? 0);
  $sales = one("SELECT COALESCE(SUM(items_total),0) s, COALESCE(SUM(commission),0) c, COUNT(*) n FROM orders WHERE restaurant_id=? AND status='delivered'", [$rid]);
  $pending = one("SELECT COALESCE(SUM(amount),0) s FROM wallet_requests WHERE restaurant_id=? AND type='payout' AND status='pending'", [$rid]);
  return [
    'balance' => money($bal),                       // + হলে প্ল্যাটফর্ম পার্টনারকে দেবে, − হলে পার্টনারের বাকি
    'payable' => money(max(0, $bal)),
    'due' => money(max(0, -$bal)),
    'total_sales' => money($sales['s']), 'total_commission' => money($sales['c']), 'delivered_orders' => (int)$sales['n'],
    'payout_pending' => money($pending['s']),
  ];
}
function order_full($o) {
  $o['items'] = all('SELECT name, unit, price, qty, subtotal FROM order_items WHERE order_id=?', [$o['id']]);
  $o['events'] = all('SELECT status, note, created_at FROM order_events WHERE order_id=? ORDER BY id', [$o['id']]);
  $r = one('SELECT id, name, phone, address, district, logo FROM restaurants WHERE id=?', [$o['restaurant_id']]);
  $o['restaurant'] = $r;
  if ($o['rider_id']) { $rd = one('SELECT name, phone, vehicle FROM users WHERE id=?', [$o['rider_id']]); $o['rider'] = $rd; }
  $o['status_bn'] = STATUS_BN[$o['status']] ?? $o['status'];
  return $o;
}

// লিংক নিরাপদ রাখা: শুধু http(s) লিংক, WhatsApp-এ শুধু নম্বর
function safe_link($v, $k = '') {
  $v = trim($v);
  if ($v === '') return '';
  if ($k === 'whatsapp' && preg_match('/^\+?[0-9 \-]{8,20}$/', $v)) return preg_replace('/\D/', '', $v);
  if (!preg_match('#^https?://#i', $v)) $v = 'https://' . ltrim($v, '/');
  return filter_var($v, FILTER_VALIDATE_URL) && preg_match('#^https?://#i', $v) ? $v : '';
}

// সোশ্যাল লগইন: আইডি দিয়ে ইউজার খোঁজা বা নতুন কাস্টমার বানানো
function social_user($provider, $pid, $name, $email, $avatar = null) {
  $col = $provider === 'google' ? 'google_id' : 'facebook_id';
  $u = one("SELECT * FROM users WHERE $col=?", [$pid]);
  if (!$u && $email) {
    $u = one('SELECT * FROM users WHERE email=?', [$email]);
    if ($u) q("UPDATE users SET $col=? WHERE id=?", [$pid, $u['id']]);
  }
  if (!$u) {
    $id = ins('users', ['name' => $name ?: 'কাস্টমার', 'phone' => substr($provider, 0, 1) . '_' . $pid, 'email' => $email ?: null,
      'pass' => password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), 'role' => 'customer', 'status' => 'active',
      $col => $pid, 'avatar' => $avatar, 'created_at' => now()]);
    $u = one('SELECT * FROM users WHERE id=?', [$id]);
  }
  if ($u['status'] === 'blocked') fail('এই অ্যাকাউন্ট বন্ধ আছে। অ্যাডমিনের সাথে যোগাযোগ করুন।');
  $t = bin2hex(random_bytes(24));
  ins('tokens', ['token' => $t, 'user_id' => $u['id'], 'created_at' => now()]);
  out(['token' => $t, 'user' => public_user(one('SELECT * FROM users WHERE id=?', [$u['id']]))]);
}
