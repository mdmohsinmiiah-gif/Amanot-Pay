<?php
// আমানত পে API
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

$CFG = require __DIR__ . '/config.php';
require __DIR__ . '/gateway.php';

function out($data, int $code = 200): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
function fail(string $msg, int $code = 400): void { out(['error' => $msg], $code); }

try {
  $db = new PDO($CFG['db_dsn'], $CFG['db_user'] ?? null, $CFG['db_pass'] ?? null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
} catch (Throwable $e) { fail('ডাটাবেস সংযোগ হয়নি', 500); }

function q(string $sql, array $p = []): PDOStatement { global $db; $s = $db->prepare($sql); $s->execute($p); return $s; }
function one(string $sql, array $p = []) { return q($sql, $p)->fetch() ?: null; }
function body(): array { $j = json_decode(file_get_contents('php://input') ?: '[]', true); return is_array($j) ? array_merge($_POST, $j) : $_POST; }
function str($v, int $max): string { return mb_substr(trim((string)($v ?? '')), 0, $max); }
function en(string $s): string { return strtr($s, ['০'=>'0','১'=>'1','২'=>'2','৩'=>'3','৪'=>'4','৫'=>'5','৬'=>'6','৭'=>'7','৮'=>'8','৯'=>'9']); }
function fee(int $p): int { global $CFG; return max((int)$CFG['fee_min'], (int)round($p * $CFG['fee_rate'])); }
function note(?int $uid, string $msg): void { if ($uid) q('INSERT INTO notes (user_id,msg,is_read,created_at) VALUES (?,?,0,?)', [$uid, mb_substr($msg, 0, 300), time()]); }
function tk(int $n): string { return '৳' . strtr(number_format($n), ['0'=>'০','1'=>'১','2'=>'২','3'=>'৩','4'=>'৪','5'=>'৫','6'=>'৬','7'=>'৭','8'=>'৮','9'=>'৯']); }

function auth(bool $required = true): ?array {
  $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_AUTH_TOKEN'] ?? '';
  $t = preg_replace('/^Bearer\s+/i', '', $h);
  if ($t !== '') {
    $row = one('SELECT u.* FROM tokens t JOIN users u ON u.id=t.user_id WHERE t.token_hash=? AND t.expires_at>?', [hash('sha256', $t), time()]);
    if ($row) return $row;
  }
  if ($required) fail('লগইন প্রয়োজন', 401);
  return null;
}
function need_role(array $u, array $roles): void { if (!in_array($u['role'], $roles, true)) fail('এই কাজের অনুমতি নেই', 403); }
function issue_token(int $uid): string { $t = bin2hex(random_bytes(32)); q('INSERT INTO tokens (token_hash,user_id,expires_at) VALUES (?,?,?)', [hash('sha256', $t), $uid, time() + 30 * 86400]); return $t; }
function me_json(array $u): array { global $CFG; return ['id'=>(int)$u['id'],'name'=>$u['name'],'phone'=>$u['phone'],'role'=>$u['role'],'shop'=>$u['shop'],'kyc'=>$u['kyc'],
  'kycFiles'=>$u['kyc_files'] ? json_decode($u['kyc_files'], true) : [], 'payout'=>$u['payout_method'] ? ['method'=>$u['payout_method'],'acct'=>$u['payout_acct'],'name'=>$u['payout_name']] : null]; }

function auto_release(): void {
  global $CFG; $cut = time() - $CFG['hold_hours'] * 3600;
  foreach (q("SELECT * FROM orders WHERE status='delivered' AND delivered_at<=?", [$cut])->fetchAll() as $o) {
    gateway_release($o, fee((int)$o['price']));
    q("UPDATE orders SET status='released',auto_released=1,updated_at=? WHERE id=? AND status='delivered'", [time(), $o['id']]);
    note((int)$o['seller_id'], $o['id'] . ': ২৪ ঘণ্টায় অভিযোগ না আসায় ' . tk($o['price'] - fee((int)$o['price'])) . ' আপনার অ্যাকাউন্টে পাঠানো হয়েছে।');
    note($o['buyer_id'] ? (int)$o['buyer_id'] : null, $o['id'] . ': অভিযোগ না আসায় লেনদেন সম্পন্ন হয়েছে।');
  }
}
function order_json(array $o, ?array $u): array {
  global $CFG; $seller = one('SELECT name,shop FROM users WHERE id=?', [$o['seller_id']]);
  $d = one('SELECT * FROM disputes WHERE order_id=?', [$o['id']]);
  $mine = $u && ($u['role'] === 'admin' || (int)$o['seller_id'] === (int)$u['id'] || (int)$o['buyer_id'] === (int)$u['id']);
  $j = ['id'=>$o['id'],'item'=>$o['item'],'desc'=>$o['descr'],'price'=>(int)$o['price'],'fee'=>fee((int)$o['price']),'policy'=>$o['policy'],
    'seller'=>$seller ? ($seller['shop'] ?: $seller['name']) : '','status'=>$o['status'],'created'=>(int)$o['created_at'] * 1000,
    'isSeller'=>$u && (int)$o['seller_id'] === (int)$u['id'],'isBuyer'=>$u && (int)$o['buyer_id'] === (int)$u['id']];
  if ($mine) {
    $j += ['buyer'=>$o['buyer_name'] ?: 'ক্রেতা','method'=>$o['method'],'courier'=>$o['courier'],'tracking'=>$o['tracking'],
      'deliveredAt'=>$o['delivered_at'] ? (int)$o['delivered_at'] * 1000 : null,'holdMs'=>$CFG['hold_hours'] * 3600000,'auto'=>(bool)$o['auto_released']];
    if ($d) $j['dispute'] = ['reason'=>$d['reason'],'note'=>$d['note'],'file'=>$d['file'],'reply'=>$d['reply'],'at'=>(int)$d['created_at'] * 1000];
  }
  return $j;
}
function load_order(string $id): array { $o = one('SELECT * FROM orders WHERE id=?', [$id]); if (!$o) fail('এই কোডে কোনো অর্ডার পাওয়া যায়নি', 404); return $o; }
function set_status(string $id, string $from, string $to, array $extra = []): void {
  $sets = 'status=?,updated_at=?'; $p = [$to, time()];
  foreach ($extra as $k => $v) { $sets .= ",$k=?"; $p[] = $v; }
  $p[] = $id; $p[] = $from;
  if (q("UPDATE orders SET $sets WHERE id=? AND status=?", $p)->rowCount() !== 1) fail('অর্ডারের অবস্থা বদলে গেছে, পাতা রিফ্রেশ করুন', 409);
}
function save_upload(string $field, array $exts, int $maxMb): string {
  $f = $_FILES[$field] ?? null;
  if (!$f || $f['error'] !== UPLOAD_ERR_OK) fail('ফাইল আপলোড হয়নি');
  if ($f['size'] > $maxMb * 1048576) fail("ফাইল {$maxMb} MB-এর বেশি হতে পারবে না");
  $ext = strtolower(pathinfo($f['name'], PATHINFO_EXTENSION));
  if (!in_array($ext, $exts, true)) fail('এই ধরনের ফাইল গ্রহণ করা হয় না');
  $dir = __DIR__ . '/uploads'; if (!is_dir($dir)) mkdir($dir, 0750, true);
  $name = date('Ymd') . '_' . bin2hex(random_bytes(8)) . '.' . $ext;
  if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) fail('ফাইল সংরক্ষণ করা যায়নি', 500);
  return $name;
}

$route = trim($_GET['r'] ?? '', '/');
$parts = $route === '' ? [] : explode('/', $route);
$M = $_SERVER['REQUEST_METHOD'];
$B = $M === 'POST' ? body() : [];
auto_release();

// ---------- সাধারণ ----------
if ($route === 'config') out(['demo'=>(bool)$CFG['demo_mode'],'feeRate'=>$CFG['fee_rate'],'feeMin'=>$CFG['fee_min'],'holdHours'=>$CFG['hold_hours'],'gateway'=>gateway_label()]);

// ---------- লগইন ----------
if ($route === 'auth/otp' && $M === 'POST') {
  $phone = en(str($B['phone'] ?? '', 15));
  if (!preg_match('/^01[3-9]\d{8}$/', $phone)) fail('সঠিক ১১ অঙ্কের মোবাইল নম্বর দিন');
  $recent = (int)one('SELECT COUNT(*) c FROM otps WHERE phone=? AND created_at>?', [$phone, time() - 3600])['c'];
  if ($recent >= 5) fail('অনেকবার চেষ্টা হয়েছে, এক ঘণ্টা পরে আবার চেষ্টা করুন', 429);
  $code = (string)random_int(100000, 999999);
  q('INSERT INTO otps (phone,code_hash,tries,expires_at,created_at) VALUES (?,?,0,?,?)', [$phone, password_hash($code, PASSWORD_DEFAULT), time() + 600, time()]);
  $exists = (bool)one('SELECT id FROM users WHERE phone=?', [$phone]);
  // আসল অ্যাপে এখানে SMS গেটওয়ে দিয়ে কোড পাঠানো হবে
  out(['sent'=>true,'existing'=>$exists] + ($CFG['demo_mode'] ? ['demoCode'=>$code] : []));
}
if ($route === 'auth/verify' && $M === 'POST') {
  $phone = en(str($B['phone'] ?? '', 15)); $code = en(str($B['code'] ?? '', 6));
  $o = one('SELECT * FROM otps WHERE phone=? AND expires_at>? ORDER BY id DESC LIMIT 1', [$phone, time()]);
  if (!$o || $o['tries'] >= 5) fail('কোডের মেয়াদ শেষ, নতুন কোড নিন');
  q('UPDATE otps SET tries=tries+1 WHERE id=?', [$o['id']]);
  if (!password_verify($code, $o['code_hash'])) fail('কোড মেলেনি');
  q('DELETE FROM otps WHERE phone=?', [$phone]);
  $u = one('SELECT * FROM users WHERE phone=?', [$phone]);
  if (!$u) {
    $name = str($B['name'] ?? '', 60); $role = in_array($B['role'] ?? '', ['seller','buyer'], true) ? $B['role'] : 'buyer';
    if (mb_strlen($name) < 2) fail('নাম লিখুন');
    if (empty($B['agree'])) fail('শর্তাবলিতে রাজি হতে হবে');
    $shop = $role === 'seller' ? str($B['shop'] ?? '', 60) : '';
    if ($role === 'seller' && mb_strlen($shop) < 2) fail('দোকানের নাম লিখুন');
    q('INSERT INTO users (phone,name,role,shop,kyc,created_at) VALUES (?,?,?,?,?,?)', [$phone, $name, $role, $shop, 'none', time()]);
    $u = one('SELECT * FROM users WHERE phone=?', [$phone]);
    note((int)$u['id'], 'আমানত পে-তে স্বাগতম! প্রথম লেনদেনের আগে সাহায্য পাতায় ফি আর রিটার্ন নীতি দেখে নিন।');
  }
  out(['token'=>issue_token((int)$u['id']),'user'=>me_json($u)]);
}
if ($route === 'auth/admin' && $M === 'POST') {
  $phone = en(str($B['phone'] ?? '', 15));
  if (!in_array($phone, $CFG['admin_phones'], true) || !$CFG['admin_password_hash'] || !password_verify((string)($B['password'] ?? ''), $CFG['admin_password_hash'])) { sleep(1); fail('নম্বর বা পাসওয়ার্ড ভুল', 401); }
  $u = one('SELECT * FROM users WHERE phone=?', [$phone]);
  if (!$u) { q('INSERT INTO users (phone,name,role,shop,kyc,created_at) VALUES (?,?,?,?,?,?)', [$phone, 'অ্যাডমিন', 'admin', '', 'verified', time()]); $u = one('SELECT * FROM users WHERE phone=?', [$phone]); }
  elseif ($u['role'] !== 'admin') { q("UPDATE users SET role='admin' WHERE id=?", [$u['id']]); $u['role'] = 'admin'; }
  out(['token'=>issue_token((int)$u['id']),'user'=>me_json($u)]);
}
if ($route === 'auth/logout' && $M === 'POST') { $h = $_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['REDIRECT_HTTP_AUTHORIZATION'] ?? $_SERVER['HTTP_X_AUTH_TOKEN'] ?? ''; q('DELETE FROM tokens WHERE token_hash=?', [hash('sha256', preg_replace('/^Bearer\s+/i', '', $h))]); out(['ok'=>true]); }

// ---------- প্রোফাইল ----------
if ($route === 'me') out(['user'=>me_json(auth())]);
if ($route === 'me/role' && $M === 'POST') {
  $u = auth(); if ($u['role'] === 'admin') fail('অ্যাডমিন ভূমিকা বদলানো যায় না');
  $r = in_array($B['role'] ?? '', ['seller','buyer'], true) ? $B['role'] : fail('ভুল ভূমিকা');
  $shop = $r === 'seller' && !$u['shop'] ? str($B['shop'] ?? $u['name'], 60) : $u['shop'];
  q('UPDATE users SET role=?,shop=? WHERE id=?', [$r, $shop, $u['id']]); out(['user'=>me_json(one('SELECT * FROM users WHERE id=?', [$u['id']]))]);
}
if ($route === 'me/kyc' && $M === 'POST') {
  $u = auth(); need_role($u, ['seller']);
  $files = [save_upload('nid_front', ['jpg','jpeg','png','webp','heic'], 8), save_upload('nid_back', ['jpg','jpeg','png','webp','heic'], 8)];
  if (!empty($_FILES['license']['name'])) $files[] = save_upload('license', ['jpg','jpeg','png','webp','pdf'], 8);
  $addr = str($B['address'] ?? '', 200); if (mb_strlen($addr) < 10) fail('পূর্ণ ঠিকানা লিখুন');
  q("UPDATE users SET kyc='pending',kyc_files=?,kyc_address=? WHERE id=?", [json_encode($files), $addr, $u['id']]);
  note((int)$u['id'], 'KYC কাগজ জমা হয়েছে। যাচাই চলছে।');
  out(['user'=>me_json(one('SELECT * FROM users WHERE id=?', [$u['id']]))]);
}
if ($route === 'me/payout' && $M === 'POST') {
  $u = auth(); need_role($u, ['seller']);
  $acct = preg_replace('/\D/', '', en(str($B['acct'] ?? '', 30))); if (strlen($acct) < 8) fail('সঠিক অ্যাকাউন্ট নম্বর দিন');
  q('UPDATE users SET payout_method=?,payout_acct=?,payout_name=? WHERE id=?', [str($B['method'] ?? '', 30), $acct, str($B['name'] ?? '', 60), $u['id']]);
  out(['user'=>me_json(one('SELECT * FROM users WHERE id=?', [$u['id']]))]);
}

// ---------- নোটিফিকেশন ----------
if ($route === 'notes') { $u = auth(); out(['notes'=>array_map(fn($n)=>['msg'=>$n['msg'],'read'=>(bool)$n['is_read'],'t'=>(int)$n['created_at'] * 1000], q('SELECT * FROM notes WHERE user_id=? ORDER BY id DESC LIMIT 100', [$u['id']])->fetchAll())]); }
if ($route === 'notes/read' && $M === 'POST') { $u = auth(); q('UPDATE notes SET is_read=1 WHERE user_id=?', [$u['id']]); out(['ok'=>true]); }

// ---------- অর্ডার ----------
if ($route === 'orders' && $M === 'GET') {
  $u = auth();
  $rows = $u['role'] === 'admin' ? q('SELECT * FROM orders ORDER BY created_at DESC LIMIT 300')->fetchAll()
    : q('SELECT * FROM orders WHERE seller_id=? OR buyer_id=? ORDER BY created_at DESC LIMIT 300', [$u['id'], $u['id']])->fetchAll();
  out(['orders'=>array_map(fn($o)=>order_json($o, $u), $rows)]);
}
if ($route === 'orders' && $M === 'POST') {
  $u = auth(); need_role($u, ['seller']);
  $item = str($B['item'] ?? '', 80); $price = (int)en((string)($B['price'] ?? 0));
  if (mb_strlen($item) < 2) fail('পণ্যের নাম লিখুন');
  if ($price < 50 || $price > 500000) fail('দাম ৳৫০ থেকে ৳৫,০০,০০০-এর মধ্যে হতে হবে');
  $policy = in_array($B['policy'] ?? '', ['ভুল বা ক্ষতিগ্রস্ত হলে রিটার্ন','৭ দিনে পছন্দ না হলে ফেরত'], true) ? $B['policy'] : 'ভুল বা ক্ষতিগ্রস্ত হলে রিটার্ন';
  do { $id = 'AP-' . random_int(100000, 999999); } while (one('SELECT id FROM orders WHERE id=?', [$id]));
  q('INSERT INTO orders (id,seller_id,item,descr,price,policy,buyer_name,status,created_at,updated_at) VALUES (?,?,?,?,?,?,?,?,?,?)',
    [$id, $u['id'], $item, str($B['desc'] ?? '', 300), $price, $policy, str($B['buyer'] ?? '', 60), 'created', time(), time()]);
  out(['order'=>order_json(load_order($id), $u)]);
}
if (($parts[0] ?? '') === 'orders' && isset($parts[1])) {
  $id = strtoupper(en($parts[1])); $act = $parts[2] ?? ''; $u = auth();
  $o = load_order($id); $isS = (int)$o['seller_id'] === (int)$u['id']; $isB = $o['buyer_id'] && (int)$o['buyer_id'] === (int)$u['id']; $isA = $u['role'] === 'admin';
  if ($act === '' && $M === 'GET') { if (!$isS && !$isB && !$isA && $o['status'] !== 'created') fail('এই অর্ডার অন্য ক্রেতার', 403); out(['order'=>order_json($o, $u)]); }
  if ($M !== 'POST') fail('ভুল অনুরোধ', 405);
  $p = (int)$o['price'];
  switch ($act) {
    case 'pay':
      if ($isS) fail('নিজের লিংকে নিজে পেমেন্ট করা যায় না');
      if ($o['status'] !== 'created') fail('এই লিংকে আগেই পেমেন্ট হয়ে গেছে', 409);
      if (empty($B['agree'])) fail('রিটার্ন নীতির শর্তে রাজি হতে হবে');
      $method = in_array($B['method'] ?? '', ['bKash','Nagad','Rocket','কার্ড'], true) ? $B['method'] : 'bKash';
      $r = gateway_pay($o, $method);
      set_status($id, 'created', 'held', ['buyer_id'=>$u['id'], 'buyer_name'=>$o['buyer_name'] ?: $u['name'], 'method'=>$method, 'txn'=>$r['txn']]);
      note((int)$o['seller_id'], "$id: " . tk($p) . ' পেমেন্ট এসক্রোতে জমা হয়েছে। এখন কুরিয়ারে পাঠান।');
      note((int)$u['id'], "$id: আপনার " . tk($p) . ' এসক্রোতে সুরক্ষিত আছে।'); break;
    case 'ship':
      if (!$isS) fail('শুধু বিক্রেতা পাঠাতে পারেন', 403);
      $tr = str($B['tracking'] ?? '', 40); if (mb_strlen($tr) < 4) fail('সঠিক ট্র্যাকিং নম্বর দিন');
      set_status($id, 'held', 'shipped', ['courier'=>str($B['courier'] ?? '', 30), 'tracking'=>$tr]);
      note((int)$o['buyer_id'], "$id কুরিয়ারে পাঠানো হয়েছে। ট্র্যাকিং: $tr"); break;
    case 'deliver': // ডেমো: আসল অ্যাপে কুরিয়ার ওয়েবহুক এটা করবে
      if (!$CFG['demo_mode']) fail('ডেলিভারি শুধু কুরিয়ার API থেকে আসে', 403);
      if (!$isS && !$isB && !$isA) fail('অনুমতি নেই', 403);
      set_status($id, 'shipped', 'delivered', ['delivered_at'=>time()]);
      note((int)$o['buyer_id'], "$id ডেলিভার্ড। {$CFG['hold_hours']} ঘণ্টার মধ্যে পণ্য দেখে নিশ্চিত করুন বা অভিযোগ করুন।");
      note((int)$o['seller_id'], "$id ডেলিভার্ড। ক্রেতার নিশ্চিতকরণের অপেক্ষা।"); break;
    case 'fastforward':
      if (!$CFG['demo_mode']) fail('শুধু ডেমো মোডে', 403);
      if ($o['status'] !== 'delivered') fail('অর্ডারটা ডেলিভার্ড অবস্থায় নেই');
      q('UPDATE orders SET delivered_at=? WHERE id=?', [time() - $CFG['hold_hours'] * 3600 - 1, $id]); auto_release(); break;
    case 'confirm':
      if (!$isB) fail('শুধু ক্রেতা নিশ্চিত করতে পারেন', 403);
      gateway_release($o, fee($p)); set_status($id, 'delivered', 'released');
      note((int)$o['seller_id'], "$id: ক্রেতা নিশ্চিত করেছেন। " . tk($p - fee($p)) . ' আপনার অ্যাকাউন্টে পাঠানো হচ্ছে।'); break;
    case 'dispute':
      if (!$isB) fail('শুধু ক্রেতা অভিযোগ করতে পারেন', 403);
      if ($o['status'] !== 'delivered') fail('নিশ্চিতকরণের সময় পার হয়ে গেছে', 409);
      $note = str($B['note'] ?? '', 1000); if (mb_strlen($note) < 20) fail('সমস্যাটা কমপক্ষে ২০ অক্ষরে লিখুন');
      if (empty($B['agree'])) fail('ভিডিওর শর্ত নিশ্চিত করুন');
      $file = save_upload('video', ['mp4','mov','m4v','3gp','webm','mkv'], 100);
      set_status($id, 'delivered', 'disputed');
      q('INSERT INTO disputes (order_id,reason,note,file,created_at) VALUES (?,?,?,?,?)', [$id, str($B['reason'] ?? '', 60), $note, $file, time()]);
      note((int)$o['seller_id'], "$id-এ ক্রেতা অভিযোগ করেছেন। অ্যাপে প্রমাণ দেখে জবাব দিন।"); break;
    case 'reply':
      if (!$isS) fail('শুধু বিক্রেতা জবাব দিতে পারেন', 403);
      if ($o['status'] !== 'disputed') fail('খোলা অভিযোগ নেই');
      $t = !empty($B['accept']) ? 'বিক্রেতা অভিযোগ মেনে রিটার্ন নিতে রাজি।' : str($B['reply'] ?? '', 1000);
      if (mb_strlen($t) < 10) fail('জবাব কমপক্ষে ১০ অক্ষরে লিখুন');
      q('UPDATE disputes SET reply=? WHERE order_id=?', [$t, $id]); break;
    case 'resolve':
      if (!$isA) fail('শুধু অ্যাডমিন', 403);
      if (($B['decision'] ?? '') === 'refund') { gateway_refund($o); set_status($id, 'disputed', 'refunded'); q("UPDATE disputes SET decision='refund' WHERE order_id=?", [$id]);
        note((int)$o['buyer_id'], "$id: অভিযোগ গৃহীত। " . tk($p) . ' আপনাকে ফেরত দেওয়া হচ্ছে।'); note((int)$o['seller_id'], "$id: অভিযোগ গৃহীত, ক্রেতাকে রিফান্ড।"); }
      else { gateway_release($o, fee($p)); set_status($id, 'disputed', 'released'); q("UPDATE disputes SET decision='release' WHERE order_id=?", [$id]);
        note((int)$o['seller_id'], "$id: অভিযোগ খারিজ। " . tk($p - fee($p)) . ' আপনাকে পাঠানো হচ্ছে।'); note((int)$o['buyer_id'], "$id: প্রমাণ যথেষ্ট না হওয়ায় অভিযোগ খারিজ হয়েছে।"); }
      break;
    default: fail('অজানা কাজ', 404);
  }
  out(['order'=>order_json(load_order($id), $u)]);
}

// ---------- অ্যাডমিন ----------
if (($parts[0] ?? '') === 'file' && isset($parts[1])) {
  $u = auth(); need_role($u, ['admin']);
  $name = basename($parts[1]); $path = __DIR__ . '/uploads/' . $name;
  if (!preg_match('/^\d{8}_[a-f0-9]{16}\.[a-z0-9]+$/', $name) || !is_file($path)) fail('ফাইল পাওয়া যায়নি', 404);
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($path) ?: 'application/octet-stream';
  header('Content-Type: ' . $mime); header('Content-Length: ' . filesize($path)); readfile($path); exit;
}
if ($route === 'admin/stats') {
  $u = auth(); need_role($u, ['admin']);
  $live = one("SELECT COALESCE(SUM(price),0) s, COUNT(*) c FROM orders WHERE status IN ('held','shipped','delivered','disputed')");
  $rel = q("SELECT price FROM orders WHERE status='released'")->fetchAll();
  out(['escrow'=>(int)$live['s'],'live'=>(int)$live['c'],'disputes'=>(int)one("SELECT COUNT(*) c FROM orders WHERE status='disputed'")['c'],
    'commission'=>array_sum(array_map(fn($r)=>fee((int)$r['price']), $rel)),'users'=>(int)one('SELECT COUNT(*) c FROM users')['c'],
    'kycPending'=>array_map(fn($r)=>['id'=>(int)$r['id'],'name'=>$r['name'],'shop'=>$r['shop'],'phone'=>$r['phone']], q("SELECT * FROM users WHERE kyc='pending'")->fetchAll())]);
}
if ($route === 'admin/kyc' && $M === 'POST') {
  $u = auth(); need_role($u, ['admin']);
  $st = ($B['decision'] ?? '') === 'approve' ? 'verified' : 'none';
  q('UPDATE users SET kyc=? WHERE id=?', [$st, (int)($B['userId'] ?? 0)]);
  note((int)($B['userId'] ?? 0), $st === 'verified' ? 'আপনার পরিচয় যাচাই সম্পন্ন হয়েছে।' : 'KYC কাগজ গ্রহণ করা যায়নি, আবার জমা দিন।'); out(['ok'=>true]);
}

// ---------- কুরিয়ার ওয়েবহুক ও ক্রন ----------
if ($route === 'courier/webhook' && $M === 'POST') {
  if (!hash_equals((string)$CFG['webhook_secret'], (string)($_GET['key'] ?? ''))) fail('অনুমতি নেই', 403);
  $o = one("SELECT * FROM orders WHERE tracking=? AND status='shipped'", [str($B['tracking'] ?? '', 40)]);
  if ($o && ($B['status'] ?? '') === 'delivered') { set_status($o['id'], 'shipped', 'delivered', ['delivered_at'=>time()]);
    note((int)$o['buyer_id'], "{$o['id']} ডেলিভার্ড। {$CFG['hold_hours']} ঘণ্টার মধ্যে পণ্য দেখে নিশ্চিত করুন।"); }
  out(['ok'=>true]);
}
if ($route === 'cron') { if (!hash_equals((string)$CFG['webhook_secret'], (string)($_GET['key'] ?? ''))) fail('অনুমতি নেই', 403); out(['ok'=>true]); }

fail('পাওয়া যায়নি', 404);
