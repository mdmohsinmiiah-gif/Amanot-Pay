<?php
// ঢাকা কিচেন — API রাউটার। ব্যবহার: /api/?r=path
require __DIR__ . '/lib.php';
require __DIR__ . '/couriers.php';

header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: same-origin');
$M = $_SERVER['REQUEST_METHOD'];
if ($M === 'OPTIONS') exit;
$r = trim($_GET['r'] ?? '', '/');
$P = explode('/', $r);

try {
  route($M, $r, $P);
  fail('পাওয়া যায়নি', 404);
} catch (PDOException $e) {
  error_log('[dk] ' . $e->getMessage());
  fail('সার্ভারে সমস্যা হয়েছে, একটু পরে চেষ্টা করুন', 500);
}

function route($M, $r, $P) {
  // ================= সাধারণ =================
  if ($r === 'config') {
    $pay = setting('payment');
    $cour = [];
    foreach (setting('couriers') as $k => $c) if (!empty($c['enabled'])) $cour[$k] = $k === 'custom' ? ($c['name'] ?: COURIERS[$k]) : COURIERS[$k];
    out([
      'app' => setting('app'), 'districts' => setting('districts'), 'social' => setting('social'),
      'auth' => ['google_client_id' => setting('auth')['google_client_id'] ?? '', 'facebook_app_id' => setting('auth')['facebook_app_id'] ?? ''],
      'delivery' => setting('delivery'), 'couriers' => $cour, 'all_couriers' => COURIERS, 'status_bn' => STATUS_BN,
      'payment' => [
        'tng' => array_intersect_key($pay['tng'], array_flip(['enabled', 'name', 'number', 'qr', 'note'])),
        'bank' => $pay['bank'], 'cod' => $pay['cod'],
      ],
    ]);
  }

  if ($r === 'auth/register' && $M === 'POST') {
    $name = inp('name'); $phone = norm_phone(inp('phone')); $pw = (string)inp('password');
    $role = inp('role') === 'partner' ? 'partner' : 'customer';
    if (mb_strlen($name) < 2) fail('নাম লিখুন');
    if (strlen($phone) < 9) fail('সঠিক মোবাইল নম্বর দিন');
    if (strlen($pw) < 6) fail('পাসওয়ার্ড কমপক্ষে ৬ অক্ষরের হতে হবে');
    if (one('SELECT id FROM users WHERE phone=?', [$phone])) fail('এই নম্বরে আগেই অ্যাকাউন্ট আছে, লগইন করুন');
    $uid = ins('users', ['name' => $name, 'phone' => $phone, 'email' => inp('email') ?: null, 'pass' => password_hash($pw, PASSWORD_DEFAULT),
      'role' => $role, 'status' => 'active', 'district' => inp('district'), 'address' => inp('address'), 'created_at' => now()]);
    if ($role === 'partner') {
      $rn = inp('restaurant_name') ?: $name;
      $rid = ins('restaurants', ['owner_id' => $uid, 'name' => $rn, 'kind' => inp('kind') === 'home' ? 'home' : 'restaurant',
        'description' => inp('description'), 'district' => inp('district'), 'address' => inp('address'), 'phone' => $phone,
        'status' => 'pending', 'is_open' => 1, 'prep_minutes' => 30, 'created_at' => now()]);
      notify(admin_ids(), 'নতুন পার্টনার আবেদন', "$rn (" . inp('district') . ") যোগ দিতে চায়। অনুমোদন দিন।", '#/admin/partners');
    }
    $t = bin2hex(random_bytes(24));
    ins('tokens', ['token' => $t, 'user_id' => $uid, 'created_at' => now()]);
    out(['token' => $t, 'user' => public_user(one('SELECT * FROM users WHERE id=?', [$uid]))]);
  }

  if ($r === 'auth/login' && $M === 'POST') {
    $ph = norm_phone(inp('phone'));
    $u = one('SELECT * FROM users WHERE phone=?', [$ph]);
    if (!$u) {
      // ভুল দেশের কোড বেছে নিলেও নম্বরের শেষ অংশ মিলিয়ে খোঁজা (পাসওয়ার্ড তো লাগবেই)
      $nat = preg_replace('/^(880|670|60|65|62|91)/', '', $ph);
      $nat = ltrim($nat, '0');
      if (strlen($nat) >= 8) {
        $c = all('SELECT * FROM users WHERE phone LIKE ? LIMIT 3', ['%' . $nat]);
        $c = array_values(array_filter($c, fn($x) => password_verify((string)inp('password'), $x['pass'])));
        if (count($c) === 1) $u = $c[0];
      }
    }
    if (!$u || !password_verify((string)inp('password'), $u['pass'])) { usleep(600000); fail('নম্বর বা পাসওয়ার্ড ভুল'); }
    if ($u['status'] === 'blocked') fail('এই অ্যাকাউন্ট বন্ধ আছে। অ্যাডমিনের সাথে যোগাযোগ করুন।');
    $t = bin2hex(random_bytes(24));
    ins('tokens', ['token' => $t, 'user_id' => $u['id'], 'created_at' => now()]);
    out(['token' => $t, 'user' => public_user($u)]);
  }
  if ($r === 'auth/google' && $M === 'POST') {
    $cid = setting('auth')['google_client_id'] ?? '';
    if (!$cid) fail('Google লগইন এখনো চালু করা হয়নি');
    [$code, $d] = http_json('GET', 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode((string)inp('credential')), []);
    if ($code !== 200 || ($d['aud'] ?? '') !== $cid || !in_array($d['iss'] ?? '', ['accounts.google.com', 'https://accounts.google.com'], true)) fail('Google লগইন যাচাই হয়নি, আবার চেষ্টা করুন');
    social_user('google', $d['sub'], $d['name'] ?? '', ($d['email_verified'] ?? '') === 'true' ? ($d['email'] ?? null) : null, $d['picture'] ?? null);
  }
  if ($r === 'auth/facebook' && $M === 'POST') {
    $a = setting('auth'); $app = $a['facebook_app_id'] ?? ''; $sec = $a['facebook_app_secret'] ?? '';
    if (!$app || !$sec) fail('Facebook লগইন এখনো চালু করা হয়নি');
    $tok = (string)inp('access_token');
    [$c1, $dbg] = http_json('GET', 'https://graph.facebook.com/debug_token?input_token=' . urlencode($tok) . '&access_token=' . urlencode("$app|$sec"), []);
    if ($c1 !== 200 || empty($dbg['data']['is_valid']) || (string)($dbg['data']['app_id'] ?? '') !== (string)$app) fail('Facebook লগইন যাচাই হয়নি, আবার চেষ্টা করুন');
    [$c2, $me] = http_json('GET', 'https://graph.facebook.com/me?fields=id,name,email&access_token=' . urlencode($tok), []);
    if ($c2 !== 200 || empty($me['id'])) fail('Facebook থেকে তথ্য পাওয়া যায়নি');
    social_user('facebook', $me['id'], $me['name'] ?? '', $me['email'] ?? null, 'https://graph.facebook.com/' . $me['id'] . '/picture?type=large');
  }
  if ($r === 'auth/logout') { $u = current_user(); if ($u) q('DELETE FROM tokens WHERE user_id=? AND token=?', [$u['id'], $_SERVER['HTTP_X_DK_TOKEN'] ?? substr($_SERVER['HTTP_AUTHORIZATION'] ?? '', 7)]); out(['ok' => true]); }

  if ($r === 'me') {
    $u = need();
    if ($M === 'POST') {
      $row = [];
      foreach (['name', 'email', 'district', 'address'] as $k) if (inp($k) !== null) $row[$k] = inp($k);
      if (inp('phone')) {
        $ph = norm_phone(inp('phone'));
        if (strlen($ph) < 9) fail('সঠিক মোবাইল নম্বর দিন');
        $ex = one('SELECT id FROM users WHERE phone=? AND id<>?', [$ph, $u['id']]);
        if ($ex) fail('এই নম্বরে অন্য অ্যাকাউন্ট আছে');
        $row['phone'] = $ph;
      }
      if (inp('password')) { if (strlen(inp('password')) < 6) fail('পাসওয়ার্ড কমপক্ষে ৬ অক্ষর'); $row['pass'] = password_hash(inp('password'), PASSWORD_DEFAULT); }
      upd('users', $row, $u['id']);
      $u = one('SELECT * FROM users WHERE id=?', [$u['id']]);
    }
    $res = ['user' => public_user($u)];
    if ($u['role'] === 'partner') $res['restaurant'] = my_restaurant($u);
    out($res);
  }

  // ================= রেস্টুরেন্ট (সবার জন্য) =================
  if ($r === 'restaurants') {
    $w = "r.status='approved'"; $p = [];
    if (!empty($_GET['district'])) { $w .= ' AND r.district=?'; $p[] = $_GET['district']; }
    if (!empty($_GET['kind'])) { $w .= ' AND r.kind=?'; $p[] = $_GET['kind']; }
    if (!empty($_GET['q'])) { $w .= ' AND (r.name LIKE ? OR r.id IN (SELECT restaurant_id FROM items WHERE name LIKE ?))'; $p[] = '%' . $_GET['q'] . '%'; $p[] = '%' . $_GET['q'] . '%'; }
    $rows = all("SELECT r.id,r.name,r.kind,r.description,r.district,r.banner,r.logo,r.hours,r.min_order,r.delivery_fee,r.prep_minutes,r.is_open,
      (SELECT COUNT(*) FROM items i WHERE i.restaurant_id=r.id AND i.is_available=1) item_count,
      (SELECT COUNT(*) FROM orders o WHERE o.restaurant_id=r.id AND o.status='delivered') sold
      FROM restaurants r WHERE $w ORDER BY r.is_open DESC, sold DESC, r.id DESC", $p);
    $df = setting('delivery');
    foreach ($rows as &$x) {
      $x['top_items'] = all('SELECT id,name,price,unit,image FROM items WHERE restaurant_id=? AND is_available=1 ORDER BY sort, id LIMIT 4', [$x['id']]);
      $x['delivery_fee'] = $x['delivery_fee'] === null ? $df['default_fee'] : $x['delivery_fee'];
      $x['eta'] = (int)$x['prep_minutes'] + (int)$df['delivery_minutes'];
    }
    out(['restaurants' => $rows]);
  }
  if ($P[0] === 'restaurant' && isset($P[1])) {
    $x = one('SELECT id,name,kind,description,district,address,phone,banner,logo,hours,min_order,delivery_fee,prep_minutes,is_open,status,social FROM restaurants WHERE id=?', [(int)$P[1]]);
    $u = current_user();
    if (!$x || ($x['status'] !== 'approved' && !($u && ($u['role'] === 'admin')))) fail('রেস্টুরেন্ট পাওয়া যায়নি', 404);
    $df = setting('delivery');
    if ($x['delivery_fee'] === null) $x['delivery_fee'] = $df['default_fee'];
    $x['eta'] = (int)$x['prep_minutes'] + (int)$df['delivery_minutes'];
    $x['social'] = json_decode($x['social'] ?: '{}', true);
    $x['items'] = all('SELECT id,name,description,category,price,unit,prep_minutes,image,is_available FROM items WHERE restaurant_id=? ORDER BY sort, id', [$x['id']]);
    out($x);
  }

  // ================= অর্ডার =================
  if ($r === 'orders' && $M === 'POST') {
    $u = need(['customer', 'admin', 'partner', 'rider']);
    $rest = one("SELECT * FROM restaurants WHERE id=? AND status='approved'", [(int)inp('restaurant_id')]);
    if (!$rest) fail('রেস্টুরেন্ট পাওয়া যায়নি');
    if (!(int)$rest['is_open']) fail('রেস্টুরেন্টটি এখন বন্ধ আছে');
    $lines = input()['items'] ?? [];
    if (is_string($lines)) $lines = json_decode($lines, true) ?: [];
    if (!$lines) fail('কার্টে কোনো খাবার নেই');
    $sum = 0; $rows = []; $prep = (int)$rest['prep_minutes'];
    foreach ($lines as $l) {
      $it = one('SELECT * FROM items WHERE id=? AND restaurant_id=?', [(int)($l['id'] ?? 0), $rest['id']]);
      $qty = max(1, min(50, (int)($l['qty'] ?? 1)));
      if (!$it || !(int)$it['is_available']) fail('কিছু খাবার এখন পাওয়া যাচ্ছে না, কার্ট আবার দেখুন');
      $sub = money($it['price'] * $qty); $sum += $sub;
      $prep = max($prep, (int)$it['prep_minutes']);
      $rows[] = ['item_id' => $it['id'], 'name' => $it['name'], 'unit' => $it['unit'], 'price' => $it['price'], 'qty' => $qty, 'subtotal' => $sub];
    }
    $sum = money($sum);
    if ($sum < (float)$rest['min_order']) fail('ন্যূনতম অর্ডার RM ' . $rest['min_order']);
    $df = setting('delivery');
    $fee = $rest['delivery_fee'] === null ? (float)$df['default_fee'] : (float)$rest['delivery_fee'];
    if ((float)$df['free_above'] > 0 && $sum >= (float)$df['free_above']) $fee = 0;
    $pm = inp('payment_method');
    $pay = setting('payment');
    if (!in_array($pm, ['tng', 'bank', 'cod'], true) || empty($pay[$pm]['enabled'])) fail('পেমেন্টের পদ্ধতি বাছাই করুন');
    $name = inp('name') ?: $u['name']; $phone = inp('phone') ?: $u['phone']; $addr = inp('address');
    if (mb_strlen((string)$addr) < 5) fail('ডেলিভারির পূর্ণ ঠিকানা লিখুন');
    $rate = $rest['commission_rate'] !== null ? (float)$rest['commission_rate'] : (float)setting('commission_rate');
    $comm = money($sum * $rate / 100);
    $code = 'DK' . date('ymd') . strtoupper(substr(bin2hex(random_bytes(3)), 0, 4));
    $ref = inp('payment_ref');
    $oid = ins('orders', [
      'code' => $code, 'customer_id' => $u['id'], 'restaurant_id' => $rest['id'], 'status' => 'pending',
      'items_total' => $sum, 'delivery_fee' => money($fee), 'total' => money($sum + $fee),
      'commission_rate' => $rate, 'commission' => $comm, 'partner_net' => money($sum - $comm),
      'payment_method' => $pm, 'payment_status' => $pm === 'cod' ? 'cod' : ($ref ? 'submitted' : 'unpaid'), 'payment_ref' => $ref ?: null,
      'delivery_mode' => inp('pickup') ? 'pickup' : 'own_rider',
      'customer_name' => $name, 'phone' => $phone, 'address' => $addr, 'district' => inp('district'),
      'lat' => is_numeric(inp('lat')) ? inp('lat') : null, 'lng' => is_numeric(inp('lng')) ? inp('lng') : null,
      'note' => inp('note'), 'eta_minutes' => $prep + (int)$df['delivery_minutes'], 'settled' => 0,
      'created_at' => now(), 'updated_at' => now(),
    ]);
    foreach ($rows as $row) ins('order_items', ['order_id' => $oid] + $row);
    order_event($oid, 'pending', 'অর্ডার করা হয়েছে', $u['id']);
    $pmBn = ['tng' => 'Touch ’n Go', 'bank' => 'ব্যাংক ট্রান্সফার', 'cod' => 'ক্যাশ অন ডেলিভারি'][$pm];
    $msg = "অর্ডার $code · RM " . money($sum + $fee) . " · $pmBn";
    notify(admin_ids(), '🛎️ নতুন অর্ডার — ' . $rest['name'], $msg, "#/order/$oid");
    notify([$rest['owner_id']], '🛎️ নতুন অর্ডার এসেছে!', $msg . '। দ্রুত গ্রহণ করুন।', "#/order/$oid");
    notify([$u['id']], '✅ অর্ডার পাঠানো হয়েছে', "$code — {$rest['name']} আপনার অর্ডার পেয়েছে। আনুমানিক " . ($prep + (int)$df['delivery_minutes']) . ' মিনিট।', "#/order/$oid");
    out(['ok' => true, 'id' => $oid, 'code' => $code]);
  }

  if ($r === 'orders') {
    $u = need();
    $w = '1=1'; $p = [];
    if ($u['role'] === 'customer') { $w = 'o.customer_id=?'; $p[] = $u['id']; }
    elseif ($u['role'] === 'partner') { $rest = my_restaurant($u); $w = 'o.restaurant_id=?'; $p[] = $rest['id'] ?? 0; }
    elseif ($u['role'] === 'rider') { $w = 'o.rider_id=?'; $p[] = $u['id']; }
    if (!empty($_GET['status'])) {
      if ($_GET['status'] === 'active') $w .= " AND o.status NOT IN ('delivered','cancelled','rejected')";
      else { $w .= ' AND o.status=?'; $p[] = $_GET['status']; }
    }
    if (!empty($_GET['restaurant_id']) && $u['role'] === 'admin') { $w .= ' AND o.restaurant_id=?'; $p[] = (int)$_GET['restaurant_id']; }
    $lim = min(300, max(10, (int)($_GET['limit'] ?? 100)));
    $rows = all("SELECT o.*, r.name restaurant_name FROM orders o JOIN restaurants r ON r.id=o.restaurant_id WHERE $w ORDER BY o.id DESC LIMIT $lim", $p);
    foreach ($rows as &$o) { $o['status_bn'] = STATUS_BN[$o['status']] ?? $o['status']; $o['item_count'] = (int)(one('SELECT SUM(qty) n FROM order_items WHERE order_id=?', [$o['id']])['n'] ?? 0); }
    out(['orders' => $rows]);
  }

  if ($P[0] === 'orders' && isset($P[1]) && ctype_digit($P[1])) {
    $u = need();
    $o = one('SELECT * FROM orders WHERE id=?', [(int)$P[1]]);
    if (!$o) fail('অর্ডার পাওয়া যায়নি', 404);
    $pp = order_people($o);
    $isAdmin = $u['role'] === 'admin';
    $isPartner = $u['role'] === 'partner' && $pp['partner'] === (int)$u['id'];
    $isCust = (int)$o['customer_id'] === (int)$u['id'];
    $isRider = $u['role'] === 'rider' && $pp['rider'] === (int)$u['id'];
    if (!($isAdmin || $isPartner || $isCust || $isRider)) fail('এই অর্ডার দেখার অনুমতি নেই', 403);
    $act = $P[2] ?? '';

    if ($act === '') {
      $full = order_full($o);
      if (!$isAdmin) unset($full['commission_rate'], $full['commission'], $full['partner_net']);
      if ($isPartner) { $full['commission_rate'] = $o['commission_rate']; $full['commission'] = $o['commission']; $full['partner_net'] = $o['partner_net']; }
      $full['can'] = ['admin' => $isAdmin, 'partner' => $isPartner, 'customer' => $isCust, 'rider' => $isRider];
      if ($isAdmin) $full['riders'] = all("SELECT id,name,phone,vehicle FROM users WHERE role='rider' AND status='active' ORDER BY name");
      out($full);
    }

    if ($act === 'status' && $M === 'POST') {
      $to = inp('status'); $from = $o['status'];
      $allowed = [];
      if ($isAdmin) $allowed = array_keys(STATUS_BN);
      else {
        if ($isPartner) {
          $map = ['pending' => ['accepted', 'rejected'], 'accepted' => ['preparing', 'cancelled'], 'preparing' => ['ready'], 'ready' => [], 'on_the_way' => []];
          if (in_array($o['delivery_mode'], ['partner_self', 'pickup'], true)) { $map['ready'] = $o['delivery_mode'] === 'pickup' ? ['delivered'] : ['on_the_way']; $map['on_the_way'] = ['delivered']; }
          $allowed = $map[$from] ?? [];
        }
        if ($isRider) $allowed = array_merge($allowed, ['ready' => ['on_the_way'], 'preparing' => ['on_the_way'], 'on_the_way' => ['delivered']][$from] ?? []);
        if ($isCust && $from === 'pending') $allowed[] = 'cancelled';
      }
      if (!isset(STATUS_BN[$to]) || !in_array($to, $allowed, true)) fail('এই ধাপে এটা করা যাবে না');
      $row = ['status' => $to, 'updated_at' => now()];
      if ($to === 'delivered') { $row['delivered_at'] = now(); if ($o['payment_method'] === 'cod') $row['payment_status'] = 'paid'; }
      if (in_array($to, ['cancelled', 'rejected'], true) && $o['payment_status'] === 'paid') $row['payment_status'] = 'refund_due';
      upd('orders', $row, $o['id']);
      order_event($o['id'], $to, inp('note') ?: '', $u['id']);
      $o = one('SELECT * FROM orders WHERE id=?', [$o['id']]);
      if ($to === 'delivered') settle_order($o);
      $rn = one('SELECT name FROM restaurants WHERE id=?', [$o['restaurant_id']])['name'];
      $title = "অর্ডার {$o['code']}: " . STATUS_BN[$to];
      $body = $rn . (inp('note') ? ' — ' . inp('note') : '');
      $targets = [$pp['customer'], $pp['partner'], ...admin_ids()];
      if ($pp['rider']) $targets[] = $pp['rider'];
      notify(array_diff($targets, [(int)$u['id']]), $title, $body, "#/order/{$o['id']}");
      out(['ok' => true]);
    }

    if ($act === 'proof' && $M === 'POST') {
      if (!$isCust && !$isAdmin) fail('অনুমতি নেই', 403);
      $f = save_upload('proof', true);
      $row = ['updated_at' => now()];
      if ($f) $row['payment_proof'] = $f;
      if (inp('payment_ref')) $row['payment_ref'] = inp('payment_ref');
      if ($o['payment_status'] === 'unpaid' && ($f || inp('payment_ref'))) $row['payment_status'] = 'submitted';
      upd('orders', $row, $o['id']);
      notify(admin_ids(), "পেমেন্টের প্রমাণ জমা: {$o['code']}", 'যাচাই করে নিশ্চিত করুন', "#/order/{$o['id']}");
      out(['ok' => true]);
    }

    if ($act === 'payment' && $M === 'POST') {
      if (!$isAdmin) fail('শুধু অ্যাডমিন পেমেন্ট নিশ্চিত করতে পারেন', 403);
      $a = inp('action');
      $map = ['confirm' => 'paid', 'reject' => 'unpaid', 'refunded' => 'refunded'];
      if (!isset($map[$a])) fail('ভুল অনুরোধ');
      upd('orders', ['payment_status' => $map[$a], 'updated_at' => now()], $o['id']);
      $t = ['confirm' => '💳 পেমেন্ট পাওয়া গেছে', 'reject' => '⚠️ পেমেন্ট মেলেনি', 'refunded' => 'টাকা ফেরত দেওয়া হয়েছে'][$a];
      order_event($o['id'], 'payment_' . $map[$a], inp('note') ?: '', $u['id']);
      notify([$pp['customer'], $pp['partner']], "$t — {$o['code']}", inp('note') ?: '', "#/order/{$o['id']}");
      out(['ok' => true]);
    }

    if ($act === 'delivery' && $M === 'POST') {
      $mode = inp('mode');
      if (!in_array($mode, ['own_rider', 'courier', 'partner_self', 'pickup'], true)) fail('ডেলিভারির ধরন বাছাই করুন');
      if (!$isAdmin && !($isPartner && in_array($mode, ['partner_self', 'own_rider'], true))) fail('অনুমতি নেই', 403);
      $row = ['delivery_mode' => $mode, 'updated_at' => now()];
      $msg = '';
      if ($mode === 'own_rider') {
        $rid = (int)inp('rider_id');
        if ($rid) {
          $rd = one("SELECT id,name,phone FROM users WHERE id=? AND role='rider'", [$rid]);
          if (!$rd) fail('ডেলিভারি ম্যান পাওয়া যায়নি');
          $row['rider_id'] = $rid;
          notify([$rid], "🛵 নতুন ডেলিভারি: {$o['code']}", "{$o['address']} · RM {$o['total']}" . ($o['payment_method'] === 'cod' ? ' (নগদ নিতে হবে)' : ''), "#/order/{$o['id']}");
          $msg = "ডেলিভারি ম্যান: {$rd['name']} ({$rd['phone']})";
        }
      } else { $row['rider_id'] = null; }
      if ($mode === 'courier') {
        $prov = inp('provider');
        if (!isset(COURIERS[$prov])) fail('কুরিয়ার বাছাই করুন');
        $row['courier_provider'] = $prov;
        if (inp('courier_ref') || inp('tracking_url')) { $row['courier_ref'] = inp('courier_ref'); $row['tracking_url'] = inp('tracking_url'); $msg = COURIERS[$prov] . ' বুকিং: ' . inp('courier_ref'); }
        elseif (inp('book')) {
          $rest = one('SELECT * FROM restaurants WHERE id=?', [$o['restaurant_id']]);
          $res = courier_book($prov, $o, $rest);
          if (!$res['ok']) out(['ok' => false, 'manual' => $res['manual'] ?? false, 'error' => $res['msg']], 200);
          $row['courier_ref'] = $res['ref']; $row['tracking_url'] = $res['tracking_url'];
          $msg = COURIERS[$prov] . ' বুক হয়েছে: ' . $res['ref'];
        }
      }
      upd('orders', $row, $o['id']);
      $labels = ['own_rider' => 'নিজস্ব ডেলিভারি ম্যান', 'courier' => 'কুরিয়ার', 'partner_self' => 'রেস্টুরেন্ট নিজে ডেলিভারি দেবে', 'pickup' => 'কাস্টমার নিজে নেবেন'];
      order_event($o['id'], 'delivery', $labels[$mode] . ($msg ? " — $msg" : ''), $u['id']);
      if ($msg) notify([$pp['customer']], "ডেলিভারির তথ্য: {$o['code']}", $msg, "#/order/{$o['id']}");
      out(['ok' => true, 'message' => $msg]);
    }
    fail('পাওয়া যায়নি', 404);
  }

  // পেমেন্ট প্রমাণের ছবি (গোপন)
  if ($P[0] === 'file' && isset($P[1])) {
    $u = need();
    $name = basename($P[1]);
    $o = one('SELECT * FROM orders WHERE payment_proof=?', [$name]);
    $ok = $u['role'] === 'admin' || ($o && (int)$o['customer_id'] === (int)$u['id']);
    $path = __DIR__ . '/uploads/private/' . $name;
    if (!$ok || !is_file($path) || str_ends_with($name, '.sqlite')) fail('পাওয়া যায়নি', 404);
    header('Content-Type: ' . (mime_content_type($path) ?: 'image/jpeg'));
    header('Cache-Control: private, max-age=600');
    readfile($path); exit;
  }

  // ================= নোটিফিকেশন =================
  if ($r === 'notifications') {
    $u = need();
    $since = (int)($_GET['since'] ?? 0);
    $rows = all('SELECT * FROM notifications WHERE user_id=? AND id>? ORDER BY id DESC LIMIT 60', [$u['id'], $since]);
    $unread = (int)one('SELECT COUNT(*) n FROM notifications WHERE user_id=? AND is_read=0', [$u['id']])['n'];
    out(['items' => $rows, 'unread' => $unread]);
  }
  if ($r === 'notifications/read' && $M === 'POST') { $u = need(); q('UPDATE notifications SET is_read=1 WHERE user_id=?', [$u['id']]); out(['ok' => true]); }

  // ================= পার্টনার =================
  if ($r === 'partner/restaurant') {
    $u = need(['partner', 'admin']);
    $rest = $u['role'] === 'admin' && !empty($_GET['id']) ? one('SELECT * FROM restaurants WHERE id=?', [(int)$_GET['id']]) : my_restaurant($u);
    if (!$rest) fail('রেস্টুরেন্ট পাওয়া যায়নি', 404);
    if ($M === 'POST') {
      $row = [];
      foreach (['name', 'description', 'district', 'address', 'phone', 'hours'] as $k) if (inp($k) !== null) $row[$k] = inp($k);
      foreach (['min_order', 'prep_minutes'] as $k) if (inp($k) !== null && inp($k) !== '') $row[$k] = (float)inp($k);
      if (inp('delivery_fee') !== null) $row['delivery_fee'] = inp('delivery_fee') === '' ? null : (float)inp('delivery_fee');
      if (inp('is_open') !== null) $row['is_open'] = inp('is_open') ? 1 : 0;
      if (inp('kind') !== null) $row['kind'] = inp('kind') === 'home' ? 'home' : 'restaurant';
      foreach (['lat', 'lng'] as $k) if (inp($k) !== null) $row[$k] = is_numeric(inp($k)) ? inp($k) : null;
      if (inp('social') !== null) {
        $s = is_string(inp('social')) ? json_decode(inp('social'), true) : inp('social');
        $clean = [];
        foreach (['facebook', 'tiktok', 'youtube', 'linkedin', 'instagram', 'whatsapp'] as $k) $clean[$k] = safe_link((string)($s[$k] ?? ''), $k);
        $row['social'] = json_encode($clean, JSON_UNESCAPED_UNICODE);
      }
      if ($b = save_upload('banner')) $row['banner'] = $b;
      if ($l = save_upload('logo')) $row['logo'] = $l;
      upd('restaurants', $row, $rest['id']);
      $rest = one('SELECT * FROM restaurants WHERE id=?', [$rest['id']]);
    }
    $rest['social'] = json_decode($rest['social'] ?: '{}', true);
    $rest['wallet'] = wallet_summary($rest['id']);
    out($rest);
  }

  if ($P[0] === 'partner' && ($P[1] ?? '') === 'items') {
    $u = need(['partner', 'admin']);
    $rest = $u['role'] === 'admin' && !empty($_REQUEST['restaurant_id']) ? one('SELECT * FROM restaurants WHERE id=?', [(int)$_REQUEST['restaurant_id']]) : my_restaurant($u);
    if (!$rest) fail('রেস্টুরেন্ট পাওয়া যায়নি', 404);
    $id = (int)($P[2] ?? 0); $act = $P[3] ?? '';
    if ($id) { $it = one('SELECT * FROM items WHERE id=? AND restaurant_id=?', [$id, $rest['id']]); if (!$it) fail('খাবার পাওয়া যায়নি', 404); }
    if ($M === 'GET') out(['items' => all('SELECT * FROM items WHERE restaurant_id=? ORDER BY sort, id', [$rest['id']])]);
    if ($act === 'delete') { q('DELETE FROM items WHERE id=?', [$id]); out(['ok' => true]); }
    if ($act === 'toggle') { q('UPDATE items SET is_available=1-is_available WHERE id=?', [$id]); out(['ok' => true]); }
    $name = inp('name'); $price = (float)inp('price');
    if (mb_strlen((string)$name) < 2) fail('খাবারের নাম লিখুন');
    if ($price <= 0) fail('দাম লিখুন');
    $row = ['name' => $name, 'description' => inp('description'), 'category' => inp('category') ?: 'অন্যান্য', 'price' => money($price),
      'unit' => inp('unit'), 'prep_minutes' => inp('prep_minutes') !== '' && inp('prep_minutes') !== null ? (int)inp('prep_minutes') : null,
      'is_available' => inp('is_available') === null ? 1 : (inp('is_available') ? 1 : 0), 'sort' => (int)inp('sort', 0)];
    if ($img = save_upload('image')) $row['image'] = $img;
    if ($id) upd('items', $row, $id);
    else $id = ins('items', $row + ['restaurant_id' => $rest['id'], 'created_at' => now()]);
    out(['ok' => true, 'id' => $id]);
  }

  if ($r === 'partner/stats') {
    $u = need(['partner']);
    $rest = my_restaurant($u);
    $today = date('Y-m-d');
    $s = one("SELECT COUNT(*) n, COALESCE(SUM(items_total),0) sales FROM orders WHERE restaurant_id=? AND status='delivered' AND delivered_at>=?", [$rest['id'], "$today 00:00:00"]);
    $act = one("SELECT COUNT(*) n FROM orders WHERE restaurant_id=? AND status IN ('pending','accepted','preparing','ready','on_the_way')", [$rest['id']]);
    $new = one("SELECT COUNT(*) n FROM orders WHERE restaurant_id=? AND status='pending'", [$rest['id']]);
    out(['today_orders' => (int)$s['n'], 'today_sales' => money($s['sales']), 'active' => (int)$act['n'], 'new' => (int)$new['n'], 'wallet' => wallet_summary($rest['id']), 'restaurant' => $rest]);
  }

  // ================= ওয়ালেট =================
  if ($r === 'wallet') {
    $u = need(['partner', 'admin']);
    $rid = $u['role'] === 'admin' ? (int)($_GET['restaurant_id'] ?? 0) : (int)(my_restaurant($u)['id'] ?? 0);
    if (!$rid) fail('রেস্টুরেন্ট বাছাই করুন');
    out(['summary' => wallet_summary($rid),
      'ledger' => all('SELECT l.*, o.code FROM ledger l LEFT JOIN orders o ON o.id=l.order_id WHERE l.restaurant_id=? ORDER BY l.id DESC LIMIT 200', [$rid]),
      'requests' => all('SELECT * FROM wallet_requests WHERE restaurant_id=? ORDER BY id DESC LIMIT 50', [$rid]),
      'restaurant' => one('SELECT id,name FROM restaurants WHERE id=?', [$rid])]);
  }
  if ($r === 'wallet/request' && $M === 'POST') {
    $u = need(['partner']);
    $rest = my_restaurant($u);
    $type = inp('type') === 'deposit' ? 'deposit' : 'payout';
    $amt = money(inp('amount'));
    if ($amt <= 0) fail('টাকার পরিমাণ লিখুন');
    $w = wallet_summary($rest['id']);
    if ($type === 'payout' && $amt > $w['payable'] - $w['payout_pending']) fail('আপনার তোলার মতো ব্যালেন্স RM ' . money($w['payable'] - $w['payout_pending']));
    if ($type === 'deposit' && !inp('ref')) fail('টাকা পাঠানোর রেফারেন্স নম্বর দিন');
    ins('wallet_requests', ['restaurant_id' => $rest['id'], 'type' => $type, 'amount' => $amt, 'method' => inp('method'), 'ref' => inp('ref'), 'status' => 'pending', 'created_at' => now()]);
    notify(admin_ids(), $type === 'payout' ? "💸 পেমেন্ট চাওয়া হয়েছে: {$rest['name']}" : "💰 বাকি জমা দিয়েছে: {$rest['name']}", "RM $amt · " . (inp('method') ?: '') . ' ' . (inp('ref') ?: ''), '#/admin/wallets');
    out(['ok' => true]);
  }

  // ================= অ্যাডমিন =================
  if ($P[0] === 'admin') admin_route($M, $r, $P);
}

function admin_route($M, $r, $P) {
  $u = need(['admin']);
  if ($r === 'admin/stats') {
    $today = date('Y-m-d') . ' 00:00:00';
    $t = one("SELECT COUNT(*) n, COALESCE(SUM(total),0) gmv, COALESCE(SUM(commission),0) c FROM orders WHERE status='delivered' AND delivered_at>=?", [$today]);
    $all = one("SELECT COUNT(*) n, COALESCE(SUM(total),0) gmv, COALESCE(SUM(commission),0) c, COALESCE(SUM(delivery_fee),0) d FROM orders WHERE status='delivered'");
    out([
      'today' => ['orders' => (int)$t['n'], 'gmv' => money($t['gmv']), 'commission' => money($t['c'])],
      'all' => ['orders' => (int)$all['n'], 'gmv' => money($all['gmv']), 'commission' => money($all['c']), 'delivery' => money($all['d'])],
      'active_orders' => (int)one("SELECT COUNT(*) n FROM orders WHERE status IN ('pending','accepted','preparing','ready','on_the_way')")['n'],
      'payments_to_verify' => (int)one("SELECT COUNT(*) n FROM orders WHERE payment_status='submitted'")['n'],
      'pending_partners' => (int)one("SELECT COUNT(*) n FROM restaurants WHERE status='pending'")['n'],
      'pending_requests' => (int)one("SELECT COUNT(*) n FROM wallet_requests WHERE status='pending'")['n'],
      'customers' => (int)one("SELECT COUNT(*) n FROM users WHERE role='customer'")['n'],
      'partners' => (int)one("SELECT COUNT(*) n FROM restaurants WHERE status='approved'")['n'],
      'riders' => (int)one("SELECT COUNT(*) n FROM users WHERE role='rider'")['n'],
    ]);
  }
  if ($r === 'admin/restaurants') {
    $rows = all('SELECT r.*, u.name owner_name, u.phone owner_phone FROM restaurants r JOIN users u ON u.id=r.owner_id ORDER BY (r.status=\'pending\') DESC, r.id DESC');
    foreach ($rows as &$x) { $x['wallet'] = wallet_summary($x['id']); $x['item_count'] = (int)one('SELECT COUNT(*) n FROM items WHERE restaurant_id=?', [$x['id']])['n']; }
    out(['restaurants' => $rows, 'default_rate' => setting('commission_rate')]);
  }
  if (($P[1] ?? '') === 'restaurants' && isset($P[2]) && $M === 'POST') {
    $rest = one('SELECT * FROM restaurants WHERE id=?', [(int)$P[2]]);
    if (!$rest) fail('পাওয়া যায়নি', 404);
    $row = [];
    if (in_array(inp('status'), ['pending', 'approved', 'suspended'], true)) $row['status'] = inp('status');
    if (inp('commission_rate') !== null) $row['commission_rate'] = inp('commission_rate') === '' ? null : max(0, min(50, (float)inp('commission_rate')));
    upd('restaurants', $row, $rest['id']);
    if (($row['status'] ?? '') === 'approved' && $rest['status'] !== 'approved') notify([$rest['owner_id']], '🎉 আপনার রেস্টুরেন্ট অনুমোদিত হয়েছে', 'এখন মেনু যোগ করে বিক্রি শুরু করুন।', '#/partner/menu');
    if (($row['status'] ?? '') === 'suspended') notify([$rest['owner_id']], 'আপনার রেস্টুরেন্ট সাময়িক বন্ধ করা হয়েছে', 'অ্যাডমিনের সাথে যোগাযোগ করুন।', '#/partner');
    out(['ok' => true]);
  }
  if ($r === 'admin/users') {
    if ($M === 'POST') {
      $role = inp('role');
      if (!in_array($role, ['rider', 'admin', 'partner', 'customer'], true)) fail('ভূমিকা বাছাই করুন');
      $phone = norm_phone(inp('phone'));
      if (strlen($phone) < 9 || strlen((string)inp('password')) < 6) fail('নম্বর ও কমপক্ষে ৬ অক্ষরের পাসওয়ার্ড দিন');
      if (one('SELECT id FROM users WHERE phone=?', [$phone])) fail('এই নম্বরে আগেই অ্যাকাউন্ট আছে');
      $id = ins('users', ['name' => inp('name'), 'phone' => $phone, 'pass' => password_hash(inp('password'), PASSWORD_DEFAULT), 'role' => $role, 'status' => 'active',
        'district' => inp('district'), 'vehicle' => inp('vehicle'), 'created_at' => now()]);
      if ($role === 'partner') ins('restaurants', ['owner_id' => $id, 'name' => inp('restaurant_name') ?: inp('name'), 'kind' => inp('kind') === 'home' ? 'home' : 'restaurant', 'district' => inp('district'), 'phone' => $phone, 'status' => 'approved', 'is_open' => 1, 'prep_minutes' => 30, 'created_at' => now()]);
      out(['ok' => true, 'id' => $id]);
    }
    $role = $_GET['role'] ?? '';
    $w = $role ? 'WHERE role=?' : ''; $p = $role ? [$role] : [];
    $rows = all("SELECT id,name,phone,email,role,status,district,address,vehicle,created_at,
      (SELECT COUNT(*) FROM orders o WHERE o.customer_id=users.id) orders_count,
      (SELECT COUNT(*) FROM orders o WHERE o.rider_id=users.id AND o.status='delivered') deliveries
      FROM users $w ORDER BY id DESC LIMIT 500", $p);
    out(['users' => $rows]);
  }
  if (($P[1] ?? '') === 'users' && isset($P[2]) && $M === 'POST') {
    $target = one('SELECT * FROM users WHERE id=?', [(int)$P[2]]);
    if (!$target) fail('পাওয়া যায়নি', 404);
    if ((int)$target['id'] === (int)$u['id']) fail('নিজের অ্যাকাউন্ট এখান থেকে বদলানো যাবে না');
    $row = [];
    if (in_array(inp('status'), ['active', 'blocked'], true)) $row['status'] = inp('status');
    if (inp('password')) $row['pass'] = password_hash(inp('password'), PASSWORD_DEFAULT);
    upd('users', $row, $target['id']);
    if (($row['status'] ?? '') === 'blocked') q('DELETE FROM tokens WHERE user_id=?', [$target['id']]);
    out(['ok' => true]);
  }
  if ($r === 'admin/requests') out(['requests' => all('SELECT w.*, r.name restaurant_name FROM wallet_requests w JOIN restaurants r ON r.id=w.restaurant_id ORDER BY (w.status=\'pending\') DESC, w.id DESC LIMIT 200')]);
  if (($P[1] ?? '') === 'requests' && isset($P[2]) && $M === 'POST') {
    $w = one('SELECT * FROM wallet_requests WHERE id=?', [(int)$P[2]]);
    if (!$w || $w['status'] !== 'pending') fail('অনুরোধটি আর খোলা নেই');
    $ok = inp('action') === 'approve';
    upd('wallet_requests', ['status' => $ok ? 'approved' : 'rejected', 'admin_note' => inp('note'), 'processed_at' => now()], $w['id']);
    if ($ok) ins('ledger', ['restaurant_id' => $w['restaurant_id'], 'order_id' => null, 'type' => $w['type'],
      'amount' => $w['type'] === 'payout' ? -money($w['amount']) : money($w['amount']),
      'note' => ($w['type'] === 'payout' ? 'পার্টনারকে পরিশোধ' : 'পার্টনারের বাকি জমা') . ($w['ref'] ? " · রেফ {$w['ref']}" : '') . (inp('note') ? ' · ' . inp('note') : ''), 'created_at' => now()]);
    $owner = one('SELECT owner_id FROM restaurants WHERE id=?', [$w['restaurant_id']])['owner_id'];
    notify([$owner], ($w['type'] === 'payout' ? 'পেমেন্ট ' : 'জমা ') . ($ok ? 'অনুমোদিত ✅' : 'বাতিল ❌') . " · RM {$w['amount']}", inp('note') ?: '', '#/partner/wallet');
    out(['ok' => true]);
  }
  if ($r === 'admin/ledger' && $M === 'POST') {
    $rid = (int)inp('restaurant_id'); $amt = money(inp('amount'));
    $type = inp('type');
    if (!one('SELECT id FROM restaurants WHERE id=?', [$rid]) || !$amt) fail('রেস্টুরেন্ট ও টাকার পরিমাণ দিন');
    $signed = ['payout' => -abs($amt), 'deposit' => abs($amt), 'adjust' => $amt][$type] ?? null;
    if ($signed === null) fail('ধরন বাছাই করুন');
    ins('ledger', ['restaurant_id' => $rid, 'order_id' => null, 'type' => $type, 'amount' => $signed, 'note' => inp('note') ?: 'অ্যাডমিনের এন্ট্রি', 'created_at' => now()]);
    out(['ok' => true]);
  }
  if ($r === 'admin/settings') {
    $keys = ['app', 'commission_rate', 'delivery', 'payment', 'social', 'couriers', 'districts', 'auth'];
    if ($M === 'POST') {
      $in = input();
      if (isset($in['data']) && is_string($in['data'])) $in = json_decode($in['data'], true) ?: [];
      foreach ($keys as $k) if (array_key_exists($k, $in)) {
        $v = $in[$k];
        if ($k === 'commission_rate') $v = max(0, min(50, (float)$v));
        if ($k === 'social' && is_array($v)) foreach ($v as $sk => $sv) $v[$sk] = safe_link((string)$sv, $sk);
        if ($k === 'districts') $v = array_values(array_filter(array_map('trim', is_array($v) ? $v : explode("\n", (string)$v))));
        set_setting($k, $v);
      }
    }
    $o = []; foreach ($keys as $k) $o[$k] = setting($k);
    out($o);
  }
  if ($r === 'admin/upload' && $M === 'POST') { $f = save_upload('file'); if (!$f) fail('ছবি দিন'); out(['url' => $f]); }
  fail('পাওয়া যায়নি', 404);
}
