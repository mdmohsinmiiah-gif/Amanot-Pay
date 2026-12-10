<?php
/* =====================================================================
   OLB Admin — simple content manager for Ophthalmic Legacy Bangladesh
   Upload / link videos, interviews, activities, articles & photos,
   manage advisors, social links (YouTube, Facebook, LinkedIn, TikTok,
   WhatsApp) and the introduction video. No database needed (JSON files).
   Requires PHP 8.0+ (any cPanel / Hostinger shared hosting).
   ===================================================================== */
declare(strict_types=1);
session_name('olb_admin');
session_set_cookie_params(['httponly' => true, 'samesite' => 'Strict', 'secure' => !empty($_SERVER['HTTPS']) || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https']);
session_start();
header('X-Frame-Options: DENY');
header('X-Content-Type-Options: nosniff');

const ROOT = __DIR__ . '/..';
const AUTH_FILE = __DIR__ . '/auth.json';           // protected by admin/.htaccess
const ALL_FILE = __DIR__ . '/content-all.json';     // everything incl. drafts (protected)
const PUB_FILE = ROOT . '/data/content.json';       // published only (read by the website)
const SET_FILE = ROOT . '/data/settings.json';
const UPLOAD_DIR = ROOT . '/uploads';
const ENQ_FILE = __DIR__ . '/enquiries.json';
const TX_FILE = ROOT . '/data/texts.json';                 // website text overrides
const TX_CAT = __DIR__ . '/_texts-catalog.json';            // every editable text (default bn/en)
const THEME_CSS = ROOT . '/data/theme.css';
const THEME_MAP = __DIR__ . '/_theme-map.json';
const PRESETS = ['classic' => ['OLB ক্লাসিক (নেভি · টিল · সোনালি)', '#103C49', '#167B80', '#C4A36A'], 'royal' => ['রয়্যাল ব্লু', '#0F2C5C', '#1F6FB2', '#E0A526'],
  'emerald' => ['এমারেল্ড সবুজ', '#0E3B2E', '#1E8A5C', '#D4A64A'], 'maroon' => ['মেরুন', '#4A1426', '#A8324E', '#D9B26A'], 'slate' => ['স্লেট ও কমলা', '#1F2937', '#0E7490', '#F59E0B'],
  'plum' => ['বেগুনি', '#2E1A47', '#6D4BA8', '#E3B04B']];
const MENUS = ['about' => 'আমাদের কথা', 'activities' => 'কার্যক্রম', 'media' => 'মিডিয়া', 'products' => 'প্রোডাক্ট', 'advisors' => 'উপদেষ্টা', 'episodes' => 'পর্বসমূহ', 'contact' => 'যোগাযোগ'];       // product enquiries (protected)
const MAX_MB = 200;                                 // also raise upload_max_filesize in hosting if needed

$TYPES = ['video' => 'ভিডিও / Video', 'interview' => 'সাক্ষাৎকার / Interview', 'activity' => 'কার্যক্রম / Activity',
          'article' => 'প্রবন্ধ / Article', 'photo' => 'ছবি / Photo'];
$INITS = ['' => '— নেই / None —', 'legacy-conversations' => 'Legacy Conversations', 'clinical-masterclass' => 'Clinical Masterclass',
          'surgical-insights' => 'Surgical Insights', 'expert-roundtable' => 'Expert Roundtable', 'next-generation' => 'Next Generation',
          'legacy-archive' => 'Legacy Archive'];
$SUBS = ['' => '— নেই / None —', 'cataract' => 'Cataract', 'glaucoma' => 'Glaucoma', 'retina' => 'Retina', 'cornea' => 'Cornea',
         'paediatric' => 'Paediatric', 'oculoplasty' => 'Oculoplasty', 'neuro' => 'Neuro-ophthalmology'];
$MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'video/mp4' => 'mp4', 'video/webm' => 'webm', 'application/pdf' => 'pdf'];

function h($s): string { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function readj(string $f, $def) { if (!is_file($f)) return $def; $d = json_decode((string)file_get_contents($f), true); return is_array($d) ? $d : $def; }
function writej(string $f, $data): void {
  if (!is_dir(dirname($f))) mkdir(dirname($f), 0755, true);
  $tmp = $f . '.tmp' . bin2hex(random_bytes(4));
  file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
  rename($tmp, $f);
}
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(16)); }
function check_csrf(): void { if (!hash_equals($_SESSION['csrf'] ?? '', $_POST['csrf'] ?? '')) { http_response_code(400); exit('Invalid request (CSRF). Reload the page.'); } }
function str(string $k, int $max = 2000): string { return mb_substr(trim((string)($_POST[$k] ?? '')), 0, $max); }
function url_ok(string $u): string { return ($u === '' || preg_match('~^https://~i', $u)) ? $u : ''; }
function go(string $q = '', string $flash = ''): void { if ($flash) $_SESSION['flash'] = $flash; header('Location: index.php' . $q); exit; }

/** Save an uploaded file after checking its real type. Returns relative path or ''. */
function save_upload(string $field, array $allowed): string {
  global $MIME;
  if (empty($_FILES[$field]) || $_FILES[$field]['error'] === UPLOAD_ERR_NO_FILE) return '';
  $f = $_FILES[$field];
  if ($f['error'] !== UPLOAD_ERR_OK) throw new RuntimeException('Upload failed (code ' . $f['error'] . '). The file may be larger than the hosting limit.');
  if ($f['size'] > MAX_MB * 1048576) throw new RuntimeException('File is larger than ' . MAX_MB . ' MB.');
  $mime = (new finfo(FILEINFO_MIME_TYPE))->file($f['tmp_name']);
  if (!isset($MIME[$mime]) || !in_array($mime, $allowed, true)) throw new RuntimeException('This file type is not allowed: ' . $mime);
  $sub = date('Y/m');
  $dir = UPLOAD_DIR . '/' . $sub;
  if (!is_dir($dir)) mkdir($dir, 0755, true);
  $name = date('Ymd-His') . '-' . bin2hex(random_bytes(5)) . '.' . $MIME[$mime];
  if (!move_uploaded_file($f['tmp_name'], "$dir/$name")) throw new RuntimeException('Could not store the file.');
  return "uploads/$sub/$name";
}
/** Save several uploaded images from one multiple-file field. */
function save_uploads(string $field, array $allowed, int $max = 12): array {
  if (empty($_FILES[$field]['name']) || !is_array($_FILES[$field]['name'])) return [];
  $out = []; $n = count($_FILES[$field]['name']);
  for ($k = 0; $k < $n && count($out) < $max; $k++) {
    if ($_FILES[$field]['error'][$k] === UPLOAD_ERR_NO_FILE) continue;
    $_FILES['__one'] = ['name' => $_FILES[$field]['name'][$k], 'type' => $_FILES[$field]['type'][$k], 'tmp_name' => $_FILES[$field]['tmp_name'][$k],
                        'error' => $_FILES[$field]['error'][$k], 'size' => $_FILES[$field]['size'][$k]];
    if ($r = save_upload('__one', $allowed)) $out[] = $r;
  }
  return $out;
}
function del_file(string $rel): void {
  if ($rel && str_starts_with($rel, 'uploads/') && !str_contains($rel, '..') && is_file(ROOT . '/' . $rel)) unlink(ROOT . '/' . $rel);
}
/* ---- theme colours: derive every shade from the three chosen base colours ---- */
function hex2hsl(string $h): array {
  $r = hexdec(substr($h, 1, 2)) / 255; $g = hexdec(substr($h, 3, 2)) / 255; $b = hexdec(substr($h, 5, 2)) / 255;
  $mx = max($r, $g, $b); $mn = min($r, $g, $b); $l = ($mx + $mn) / 2; $d = $mx - $mn; $hh = 0; $ss = 0;
  if ($d > 0) { $ss = $d / (1 - abs(2 * $l - 1));
    if ($mx == $r) $hh = 60 * fmod(($g - $b) / $d, 6); elseif ($mx == $g) $hh = 60 * (($b - $r) / $d + 2); else $hh = 60 * (($r - $g) / $d + 4); }
  return [fmod($hh + 360, 360), $ss, $l];
}
function hsl2hex(float $h, float $s, float $l): string {
  $s = max(0, min(1, $s)); $l = max(0, min(1, $l)); $h = fmod($h + 360, 360);
  $c = (1 - abs(2 * $l - 1)) * $s; $x = $c * (1 - abs(fmod($h / 60, 2) - 1)); $m = $l - $c / 2;
  [$r, $g, $b] = $h < 60 ? [$c, $x, 0] : ($h < 120 ? [$x, $c, 0] : ($h < 180 ? [0, $c, $x] : ($h < 240 ? [0, $x, $c] : ($h < 300 ? [$x, 0, $c] : [$c, 0, $x]))));
  return sprintf('#%02X%02X%02X', round(($r + $m) * 255), round(($g + $m) * 255), round(($b + $m) * 255));
}
function write_theme(array $base): void {
  $map = readj(THEME_MAP, []); $css = [];
  foreach (['p', 's', 'a'] as $f) {
    [$h0, $s0, $l0] = hex2hsl($map['base'][$f]); [$h1, $s1, $l1] = hex2hsl($base[$f]);
    foreach ($map['fam'][$f] as $shade) {
      [$h, $sx, $l] = hex2hsl($shade);
      $ns = $s0 > 0.01 ? $s1 * ($sx / $s0) : $sx;
      $css[] = $map['var'][strtoupper($shade)] . ':' . ($shade === $map['base'][$f] ? strtoupper($base[$f]) : hsl2hex($h1 + ($h - $h0), $ns, $l1 + ($l - $l0)));
    }
  }
  if (!is_dir(dirname(THEME_CSS))) mkdir(dirname(THEME_CSS), 0755, true);
  file_put_contents(THEME_CSS, "/* OLB theme — written by the admin panel */\n:root{" . implode(';', $css) . "}\n", LOCK_EX);
}
function publish(array $all): void {
  writej(ALL_FILE, $all);
  $items = array_values(array_filter($all['items'], fn($i) => !empty($i['published'])));
  usort($items, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));
  $adv = array_values(array_filter($all['advisors'], fn($a) => !empty($a['published'])));
  usort($adv, fn($a, $b) => ($a['order'] ?? 99) <=> ($b['order'] ?? 99));
  $prods = array_values(array_filter($all['products'] ?? [], fn($p) => !empty($p['published'])));
  usort($prods, fn($a, $b) => (($b['featured'] ?? false) <=> ($a['featured'] ?? false)) ?: (($a['order'] ?? 99) <=> ($b['order'] ?? 99)));
  $slides = array_values(array_filter($all['slides'] ?? [], fn($x) => !empty($x['published'])));
  usort($slides, fn($a, $b) => ($a['order'] ?? 5) <=> ($b['order'] ?? 5));
  writej(PUB_FILE, ['updated' => date('c'), 'items' => $items, 'advisors' => $adv, 'products' => $prods, 'slides' => $slides]);
}

$auth = readj(AUTH_FILE, []);
$action = $_POST['action'] ?? '';

/* ---------- first-time setup ---------- */
if (!$auth) {
  if ($action === 'setup') {
    check_csrf();
    $need = (string)getenv('OLB_SETUP_CODE');
    if ($need !== '' && !hash_equals($need, trim((string)($_POST['code'] ?? '')))) { sleep(2); go('', 'সেটআপ কোডটি সঠিক নয়।'); }
    $u = str('user', 60); $p = (string)($_POST['pass'] ?? ''); $p2 = (string)($_POST['pass2'] ?? '');
    if ($u === '' || mb_strlen($p) < 10 || $p !== $p2) go('', 'ইউজারনেম দিন এবং কমপক্ষে ১০ অক্ষরের একই পাসওয়ার্ড দুবার লিখুন।');
    writej(AUTH_FILE, ['user' => $u, 'hash' => password_hash($p, PASSWORD_DEFAULT)]);
    if (!is_file(ALL_FILE)) publish(['items' => [], 'advisors' => []]);
    session_regenerate_id(true); $_SESSION['ok'] = true; go('', 'অ্যাডমিন অ্যাকাউন্ট তৈরি হয়েছে।');
  }
  page('প্রথমবার সেটআপ', fn() => form_setup()); exit;
}

/* ---------- login / logout ---------- */
if ($action === 'login') {
  check_csrf();
  $_SESSION['tries'] = ($_SESSION['tries'] ?? 0) + 1;
  if ($_SESSION['tries'] > 8) { sleep(3); }
  if (hash_equals($auth['user'], str('user', 60)) && password_verify((string)($_POST['pass'] ?? ''), $auth['hash'])) {
    session_regenerate_id(true); $_SESSION['ok'] = true; $_SESSION['tries'] = 0; go();
  }
  sleep(1); go('', 'ইউজারনেম বা পাসওয়ার্ড সঠিক নয়।');
}
if (empty($_SESSION['ok'])) { page('লগইন', fn() => form_login()); exit; }
if ($action === 'logout') { check_csrf(); session_destroy(); go(); }

/* ---------- authenticated actions ---------- */
$all = readj(ALL_FILE, ['items' => [], 'advisors' => [], 'products' => [], 'slides' => []]);
$all += ['items' => [], 'advisors' => [], 'products' => [], 'slides' => []];
$settings = readj(SET_FILE, []);

try {
  if ($action === 'save_item') {
    check_csrf();
    $id = preg_replace('/[^a-z0-9]/', '', (string)($_POST['id'] ?? '')) ?: bin2hex(random_bytes(6));
    $idx = array_search($id, array_column($all['items'], 'id'), true);
    $old = $idx === false ? [] : $all['items'][$idx];
    $item = [
      'id' => $id,
      'type' => array_key_exists($_POST['type'] ?? '__', $TYPES) ? (string)$_POST['type'] : 'video',
      'initiative' => array_key_exists($_POST['initiative'] ?? '__', $INITS) ? (string)$_POST['initiative'] : '',
      'subspecialty' => array_key_exists($_POST['subspecialty'] ?? '__', $SUBS) ? (string)$_POST['subspecialty'] : '',
      'title_bn' => str('title_bn', 200), 'title_en' => str('title_en', 200),
      'desc_bn' => str('desc_bn'), 'desc_en' => str('desc_en'),
      'speaker' => str('speaker', 200),
      'date' => preg_match('/^\d{4}-\d{2}-\d{2}$/', $_POST['date'] ?? '') ? $_POST['date'] : date('Y-m-d'),
      'url' => url_ok(str('url', 500)),
      'file' => $old['file'] ?? '', 'thumb' => $old['thumb'] ?? '',
      'upcoming' => !empty($_POST['upcoming']), 'featured' => !empty($_POST['featured']),
      'published' => !empty($_POST['published']),
    ];
    if ($item['title_bn'] === '' && $item['title_en'] === '') throw new RuntimeException('শিরোনাম (বাংলা বা ইংরেজি) দিন।');
    if (!empty($_POST['remove_file'])) { del_file($item['file']); $item['file'] = ''; }
    if ($f = save_upload('file', array_keys($MIME))) { del_file($item['file']); $item['file'] = $f; }
    if ($t = save_upload('thumb', ['image/jpeg', 'image/png', 'image/webp'])) { del_file($item['thumb']); $item['thumb'] = $t; }
    if ($idx === false) $all['items'][] = $item; else $all['items'][$idx] = $item;
    publish($all); go('', 'সংরক্ষিত হয়েছে: ' . ($item['title_bn'] ?: $item['title_en']));
  }
  if ($action === 'delete_item') {
    check_csrf();
    foreach ($all['items'] as $k => $i) if ($i['id'] === ($_POST['id'] ?? '')) { del_file($i['file']); del_file($i['thumb']); unset($all['items'][$k]); }
    $all['items'] = array_values($all['items']); publish($all); go('', 'মুছে ফেলা হয়েছে।');
  }
  if ($action === 'save_adv') {
    check_csrf();
    $id = preg_replace('/[^a-z0-9]/', '', (string)($_POST['id'] ?? '')) ?: bin2hex(random_bytes(6));
    $idx = array_search($id, array_column($all['advisors'], 'id'), true);
    $old = $idx === false ? [] : $all['advisors'][$idx];
    $a = ['id' => $id, 'name_bn' => str('name_bn', 120), 'name_en' => str('name_en', 120), 'role_bn' => str('role_bn', 200),
          'role_en' => str('role_en', 200), 'group' => ($_POST['group'] ?? '') === 'team' ? 'team' : 'advisor',
          'order' => (int)($_POST['order'] ?? 99), 'photo' => $old['photo'] ?? '', 'published' => !empty($_POST['published']),
          'specialty_bn' => str('specialty_bn', 200), 'specialty_en' => str('specialty_en', 200), 'qual_bn' => str('qual_bn', 2000), 'qual_en' => str('qual_en', 2000),
          'achieve_bn' => str('achieve_bn', 4000), 'achieve_en' => str('achieve_en', 4000), 'bio_bn' => str('bio_bn', 6000), 'bio_en' => str('bio_en', 6000),
          'sample' => !empty($_POST['sample'])];
    if ($a['name_bn'] === '' && $a['name_en'] === '') throw new RuntimeException('নাম দিন।');
    if ($p = save_upload('photo', ['image/jpeg', 'image/png', 'image/webp'])) { del_file($a['photo']); $a['photo'] = $p; }
    if ($idx === false) $all['advisors'][] = $a; else $all['advisors'][$idx] = $a;
    publish($all); go('?view=advisors', 'সংরক্ষিত হয়েছে।');
  }
  if ($action === 'delete_adv') {
    check_csrf();
    foreach ($all['advisors'] as $k => $a) if ($a['id'] === ($_POST['id'] ?? '')) { del_file($a['photo']); unset($all['advisors'][$k]); }
    $all['advisors'] = array_values($all['advisors']); publish($all); go('?view=advisors', 'মুছে ফেলা হয়েছে।');
  }
  if ($action === 'save_prod') {
    check_csrf();
    $id = preg_replace('/[^a-z0-9]/', '', (string)($_POST['id'] ?? '')) ?: bin2hex(random_bytes(6));
    $idx = array_search($id, array_column($all['products'], 'id'), true);
    $old = $idx === false ? [] : $all['products'][$idx];
    $imgs = $old['images'] ?? [];
    $drop = array_map('strval', (array)($_POST['drop_img'] ?? []));
    foreach ($imgs as $k => $im) if (in_array($im, $drop, true)) { del_file($im); unset($imgs[$k]); }
    $imgs = array_values($imgs);
    $cover = (string)($_POST['cover'] ?? '');
    if ($cover !== '' && ($ci = array_search($cover, $imgs, true)) !== false) { array_splice($imgs, $ci, 1); array_unshift($imgs, $cover); }
    $imgs = array_merge($imgs, save_uploads('images', ['image/jpeg', 'image/png', 'image/webp'], max(0, 12 - count($imgs))));
    $pr = ['id' => $id, 'name_bn' => str('name_bn', 160), 'name_en' => str('name_en', 160), 'category' => str('category', 80),
      'sku' => str('sku', 60), 'desc_bn' => str('desc_bn', 6000), 'desc_en' => str('desc_en', 6000), 'price' => str('price', 60),
      'order' => (int)($_POST['order'] ?? 10), 'images' => $imgs, 'featured' => !empty($_POST['featured']), 'published' => !empty($_POST['published'])];
    if ($pr['name_bn'] === '' && $pr['name_en'] === '') throw new RuntimeException('প্রোডাক্টের নাম দিন।');
    if ($idx === false) $all['products'][] = $pr; else $all['products'][$idx] = $pr;
    publish($all); go('?view=products', 'প্রোডাক্ট সংরক্ষিত হয়েছে: ' . ($pr['name_bn'] ?: $pr['name_en']));
  }
  if ($action === 'delete_prod') {
    check_csrf();
    foreach ($all['products'] as $k => $p) if ($p['id'] === ($_POST['id'] ?? '')) { foreach ($p['images'] ?? [] as $im) del_file($im); unset($all['products'][$k]); }
    $all['products'] = array_values($all['products']); publish($all); go('?view=products', 'প্রোডাক্ট মুছে ফেলা হয়েছে।');
  }
  if ($action === 'enq_status' || $action === 'enq_delete') {
    check_csrf();
    $fp = fopen(ENQ_FILE, 'c+'); flock($fp, LOCK_EX);
    $list = json_decode((string)stream_get_contents($fp), true) ?: [];
    foreach ($list as $k => $e) if (($e['id'] ?? '') === ($_POST['id'] ?? '')) {
      if ($action === 'enq_delete') unset($list[$k]); else $list[$k]['status'] = ($e['status'] ?? 'new') === 'done' ? 'new' : 'done';
    }
    ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode(array_values($list), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); flock($fp, LOCK_UN); fclose($fp);
    go('?view=enquiries');
  }
  if ($action === 'save_texts') {
    check_csrf();
    $cat = readj(TX_CAT, []); $tx = readj(TX_FILE, []); $n = 0;
    foreach ((array)($_POST['t'] ?? []) as $k => $v) {
      if (!isset($cat[$k]) || !is_array($v)) continue;
      $bn = mb_substr(trim(str_replace("\r", '', (string)($v['bn'] ?? ''))), 0, 3000); $en = mb_substr(trim(str_replace("\r", '', (string)($v['en'] ?? ''))), 0, 3000);
      $o = [];
      if ($bn !== '' && $bn !== $cat[$k]['bn']) $o['bn'] = $bn;
      if ($en !== '' && $en !== $cat[$k]['en']) $o['en'] = $en;
      if ($o) { $tx[$k] = $o; $n++; } else unset($tx[$k]);
    }
    writej(TX_FILE, (object)$tx); go('?view=texts&g=' . (int)($_POST['g'] ?? 0), 'লেখা সংরক্ষিত হয়েছে। ওয়েবসাইটে দেখতে পেজটি রিফ্রেশ করুন।');
  }
  if ($action === 'reset_text') {
    check_csrf(); $tx = readj(TX_FILE, []); unset($tx[(string)($_POST['k'] ?? '')]); writej(TX_FILE, (object)$tx);
    go('?view=texts&g=' . (int)($_POST['g'] ?? 0), 'মূল লেখায় ফেরত নেওয়া হয়েছে।');
  }
  if ($action === 'save_logo') {
    check_csrf();
    $cur = readj(SET_FILE, []); $g = $cur['logo'] ?? [];
    if (!empty($_POST['reset_logo'])) { del_file($g['image'] ?? ''); del_file($g['favicon'] ?? ''); $g = []; }
    else {
      if (!empty($_POST['remove_image'])) { del_file($g['image'] ?? ''); $g['image'] = ''; }
      if (!empty($_POST['remove_favicon'])) { del_file($g['favicon'] ?? ''); $g['favicon'] = ''; }
      if ($p = save_upload('logo', ['image/png', 'image/jpeg', 'image/webp'])) { del_file($g['image'] ?? ''); $g['image'] = $p; }
      if ($p = save_upload('favicon', ['image/png', 'image/jpeg', 'image/webp'])) { del_file($g['favicon'] ?? ''); $g['favicon'] = $p; }
      $g['name'] = str('name', 40); $g['tagline'] = str('tagline', 80);
      $g['showText'] = !empty($_POST['showText']); $g['plate'] = !empty($_POST['plate']);
    }
    writej(SET_FILE, array_merge($cur, ['logo' => $g])); go('?view=logo', 'লোগো সংরক্ষিত হয়েছে। ওয়েবসাইট রিফ্রেশ করে দেখুন।');
  }
  if ($action === 'save_theme') {
    check_csrf();
    $ok = fn($c) => preg_match('/^#[0-9a-fA-F]{6}$/', (string)$c) ? strtoupper($c) : null;
    $pre = PRESETS[$_POST['preset'] ?? ''] ?? null;
    $base = $pre && ($_POST['use'] ?? '') === 'preset' ? ['p' => $pre[1], 's' => $pre[2], 'a' => $pre[3]]
          : ['p' => $ok($_POST['c_p'] ?? '') ?? '#103C49', 's' => $ok($_POST['c_s'] ?? '') ?? '#167B80', 'a' => $ok($_POST['c_a'] ?? '') ?? '#C4A36A'];
    if ($base === ['p' => '#103C49', 's' => '#167B80', 'a' => '#C4A36A']) { @unlink(THEME_CSS); } else write_theme($base);
    writej(SET_FILE, array_merge(readj(SET_FILE, []), ['theme' => $base]));
    go('?view=theme', 'থিম কালার সংরক্ষিত হয়েছে। ওয়েবসাইট রিফ্রেশ করে দেখুন।');
  }
  if ($action === 'save_builtin') {
    check_csrf(); $b = [];
    foreach (['b1', 'b2', 'b3'] as $k) $b[$k] = ['show' => !empty($_POST["show_$k"]), 'order' => (int)($_POST["order_$k"] ?? 10)];
    writej(SET_FILE, array_merge(readj(SET_FILE, []), ['builtin' => $b])); go('?view=slides', 'স্লাইডের ক্রম ও দেখানো সংরক্ষিত হয়েছে।');
  }
  if ($action === 'save_slide') {
    check_csrf();
    $id = preg_replace('/[^a-z0-9]/', '', (string)($_POST['id'] ?? '')) ?: bin2hex(random_bytes(6));
    $idx = array_search($id, array_column($all['slides'], 'id'), true);
    $old = $idx === false ? [] : $all['slides'][$idx];
    $lnk = fn($k) => preg_match('~^(#[\w-]*|https://|tel:|mailto:)~i', $v = str($k, 300)) ? $v : '';
    $x = ['id' => $id, 'layout' => ($_POST['layout'] ?? '') === 'full' ? 'full' : 'split', 'order' => (int)($_POST['order'] ?? 5),
      'badge_bn' => str('badge_bn', 80), 'badge_en' => str('badge_en', 80), 'title_bn' => str('title_bn', 200), 'title_en' => str('title_en', 200),
      'text_bn' => str('text_bn', 600), 'text_en' => str('text_en', 600), 'btn1_bn' => str('btn1_bn', 60), 'btn1_en' => str('btn1_en', 60), 'btn1_link' => $lnk('btn1_link'),
      'btn2_bn' => str('btn2_bn', 60), 'btn2_en' => str('btn2_en', 60), 'btn2_link' => $lnk('btn2_link'), 'image' => $old['image'] ?? '', 'published' => !empty($_POST['published'])];
    if ($x['title_bn'] === '' && $x['title_en'] === '') throw new RuntimeException('স্লাইডের শিরোনাম দিন।');
    if (!empty($_POST['remove_image'])) { del_file($x['image']); $x['image'] = ''; }
    if ($p = save_upload('image', ['image/jpeg', 'image/png', 'image/webp'])) { del_file($x['image']); $x['image'] = $p; }
    if ($idx === false) $all['slides'][] = $x; else $all['slides'][$idx] = $x;
    publish($all); go('?view=slides', 'ব্যানার সংরক্ষিত হয়েছে।');
  }
  if ($action === 'delete_slide') {
    check_csrf();
    foreach ($all['slides'] as $k => $x) if ($x['id'] === ($_POST['id'] ?? '')) { del_file($x['image']); unset($all['slides'][$k]); }
    $all['slides'] = array_values($all['slides']); publish($all); go('?view=slides', 'ব্যানার মুছে ফেলা হয়েছে।');
  }
  if ($action === 'save_settings') {
    check_csrf();
    $settings = ['email' => filter_var(str('email', 120), FILTER_VALIDATE_EMAIL) ?: 'adminolb@gmail.com',
      'introVideo' => url_ok(str('introVideo', 300)),
      'social' => ['youtube' => url_ok(str('youtube', 300)), 'facebook' => url_ok(str('facebook', 300)),
                   'linkedin' => url_ok(str('linkedin', 300)), 'tiktok' => url_ok(str('tiktok', 300))],
      'whatsapp' => preg_replace('/\D/', '', str('whatsapp', 20)),
      'whatsappText' => str('whatsappText', 200), 'phone' => str('phone', 40) ?: '+880 1755-619998',
      'menus' => array_map(fn($k) => !empty($_POST['menu_' . $k]), array_combine(array_keys(MENUS), array_keys(MENUS)))];
    writej(SET_FILE, array_merge(readj(SET_FILE, []), $settings)); go('?view=settings', 'সেটিংস সংরক্ষিত হয়েছে।');
  }
  if ($action === 'change_pass') {
    check_csrf();
    $p = (string)($_POST['pass'] ?? '');
    if (!password_verify((string)($_POST['old'] ?? ''), $auth['hash']) || mb_strlen($p) < 10 || $p !== ($_POST['pass2'] ?? ''))
      throw new RuntimeException('পুরনো পাসওয়ার্ড সঠিক নয়, অথবা নতুন পাসওয়ার্ড ১০ অক্ষরের কম / মিলছে না।');
    $auth['hash'] = password_hash($p, PASSWORD_DEFAULT); writej(AUTH_FILE, $auth); go('?view=settings', 'পাসওয়ার্ড বদলানো হয়েছে।');
  }
} catch (RuntimeException $e) { $_SESSION['flash'] = '⚠ ' . $e->getMessage(); }

$view = $_GET['view'] ?? 'list';
page('ড্যাশবোর্ড', function () use ($view, $all, $settings) {
  nav($view);
  if ($view === 'edit') form_item($all);
  elseif ($view === 'advisors') view_adv($all);
  elseif ($view === 'settings') form_settings($settings);
  elseif ($view === 'products') view_products($all);
  elseif ($view === 'enquiries') view_enquiries();
  elseif ($view === 'texts') view_texts();
  elseif ($view === 'slides') view_slides($all, $settings);
  elseif ($view === 'theme') view_theme($settings);
  elseif ($view === 'logo') view_logo($settings);
  else view_list($all);
});

/* ======================= views ======================= */
function page(string $title, callable $body): void { ?>
<!DOCTYPE html><html lang="bn"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex,nofollow"><title><?= h($title) ?> — OLB Admin</title><link rel="icon" href="../assets/favicon.svg"><link href="https://fonts.googleapis.com/css2?family=Hind+Siliguri:wght@400;600&display=swap" rel="stylesheet">
<style>
:root{--navy:#103C49;--teal:#167B80;--gold:#C4A36A;--line:#D8E3E5}*{box-sizing:border-box}
body{margin:0;font:16px/1.55 "Hind Siliguri",system-ui,sans-serif;background:#F3F7F7;color:#14262C}
header{background:var(--navy);color:#fff;padding:14px 20px;display:flex;align-items:center;gap:14px;flex-wrap:wrap}
header img{height:40px}header nav{display:flex;gap:6px;flex-wrap:wrap;margin-left:auto}
header nav a,header nav button{color:#E5F0F0;text-decoration:none;padding:8px 12px;border-radius:8px;background:none;border:0;font:inherit;cursor:pointer}
header nav a.on,header nav a:hover{background:rgba(255,255,255,.12);color:#fff}
main{max-width:1100px;margin:24px auto;padding:0 18px}
.box{background:#fff;border:1px solid var(--line);border-radius:14px;padding:22px;margin-bottom:18px}
h1{font-size:24px;margin:0 0 14px;color:var(--navy)}h2{font-size:19px;margin:0 0 12px;color:var(--navy)}
label{display:grid;gap:5px;font-weight:600;font-size:15px}.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));gap:14px}
input,select,textarea{font:inherit;font-size:16px;padding:10px 12px;border:1px solid #C3D3D6;border-radius:9px;width:100%;background:#fff}
textarea{min-height:90px}.chk{display:flex;gap:8px;align-items:center;font-weight:500}.chk input{width:auto}
.btn{display:inline-flex;align-items:center;gap:6px;background:var(--teal);color:#fff;border:0;border-radius:999px;padding:10px 20px;font:inherit;font-weight:600;cursor:pointer;text-decoration:none}
.btn.gold{background:var(--gold);color:#0E2A33}.btn.red{background:#B3261E}.btn.sm{padding:6px 14px;font-size:14px}
.flash{background:#FFF7E6;border:1px solid var(--gold);padding:12px 16px;border-radius:10px;margin-bottom:16px}
table{width:100%;border-collapse:collapse}td,th{padding:10px 8px;border-bottom:1px solid var(--line);text-align:left;vertical-align:middle}
th{font-size:14px;color:#4D6268}.tag{font-size:13px;padding:2px 9px;border-radius:99px;background:#E6F2F2;color:var(--teal);white-space:nowrap}
.tag.draft{background:#F3E8E7;color:#8C2A22}.thumb{width:72px;height:44px;object-fit:cover;border-radius:6px;background:#dde}
.hint{font-size:14px;color:#4D6268;font-weight:400}.row{display:flex;gap:10px;flex-wrap:wrap;align-items:center}
.center{max-width:420px;margin:8vh auto}
@media(max-width:700px){td:nth-child(1),th:nth-child(1),td:nth-child(4),th:nth-child(4){display:none}}
</style></head><body>
<header><img src="../assets/olb-logo-horizontal-reverse.svg" alt="OLB"><strong>Admin</strong><?php if (!empty($_SESSION['ok'])): ?>
<nav><a href="index.php" class="<?= ($_GET['view'] ?? 'list') === 'list' ? 'on' : '' ?>">কনটেন্ট</a><a href="?view=edit" class="<?= ($_GET['view'] ?? '') === 'edit' ? 'on' : '' ?>">+ নতুন আপলোড</a>
<a href="?view=products" class="<?= ($_GET['view'] ?? '') === 'products' ? 'on' : '' ?>">প্রোডাক্ট</a><a href="?view=enquiries" class="<?= ($_GET['view'] ?? '') === 'enquiries' ? 'on' : '' ?>">ইনকোয়ারি<?php $nq = count(array_filter(readj(ENQ_FILE, []), fn($e) => ($e['status'] ?? 'new') === 'new')); if ($nq) echo ' <span class="tag" style="background:#C4A36A;color:#0E2A33">' . $nq . '</span>'; ?></a>
<a href="?view=slides" class="<?= ($_GET['view'] ?? '') === 'slides' ? 'on' : '' ?>">স্লাইড / ব্যানার</a><a href="?view=logo" class="<?= ($_GET['view'] ?? '') === 'logo' ? 'on' : '' ?>">লোগো</a><a href="?view=theme" class="<?= ($_GET['view'] ?? '') === 'theme' ? 'on' : '' ?>">থিম কালার</a><a href="?view=texts" class="<?= ($_GET['view'] ?? '') === 'texts' ? 'on' : '' ?>">ওয়েবসাইটের লেখা</a><a href="?view=advisors" class="<?= ($_GET['view'] ?? '') === 'advisors' ? 'on' : '' ?>">উপদেষ্টা ও টিম</a><a href="?view=settings" class="<?= ($_GET['view'] ?? '') === 'settings' ? 'on' : '' ?>">সোশ্যাল ও সেটিংস</a>
<a href="../" target="_blank">ওয়েবসাইট দেখুন ↗</a><form method="post" style="margin:0"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><button name="action" value="logout">লগআউট</button></form></nav><?php endif; ?></header>
<main><?php if (!empty($_SESSION['flash'])) { echo '<div class="flash">' . h($_SESSION['flash']) . '</div>'; unset($_SESSION['flash']); } $body(); ?></main>
</body></html><?php }

function nav(string $v): void {}

function form_setup(): void { ?>
<div class="box center"><h1>প্রথমবার সেটআপ</h1><p class="hint">অ্যাডমিন ইউজারনেম ও পাসওয়ার্ড তৈরি করুন। এটি একবারই দেখাবে।</p>
<form method="post" class="grid" style="grid-template-columns:1fr"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
<?php if (getenv('OLB_SETUP_CODE')): ?><label>সেটআপ কোড <span class="hint">(Claude আপনাকে যে কোড দিয়েছে)</span><input name="code" required autocomplete="off"></label><?php endif; ?>
<label>ইউজারনেম<input name="user" required autocomplete="username"></label>
<label>পাসওয়ার্ড (কমপক্ষে ১০ অক্ষর)<input name="pass" type="password" required minlength="10" autocomplete="new-password"></label>
<label>আবার পাসওয়ার্ড<input name="pass2" type="password" required minlength="10" autocomplete="new-password"></label>
<button class="btn gold" name="action" value="setup">অ্যাকাউন্ট তৈরি করুন</button></form></div><?php }

function form_login(): void { ?>
<div class="box center"><h1>অ্যাডমিন লগইন</h1>
<form method="post" class="grid" style="grid-template-columns:1fr"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>">
<label>ইউজারনেম<input name="user" required autocomplete="username"></label>
<label>পাসওয়ার্ড<input name="pass" type="password" required autocomplete="current-password"></label>
<button class="btn gold" name="action" value="login">লগইন</button></form></div><?php }

function view_list(array $all): void { global $TYPES;
  $items = $all['items']; usort($items, fn($a, $b) => strcmp($b['date'], $a['date'])); ?>
<div class="box"><div class="row" style="justify-content:space-between"><h1 style="margin:0">কনটেন্ট (<?= count($items) ?>)</h1><a class="btn gold" href="?view=edit">+ নতুন ভিডিও / সাক্ষাৎকার / কার্যক্রম</a></div>
<?php if (!$items): ?><p class="hint" style="margin-top:16px">এখনও কিছু আপলোড করা হয়নি। “নতুন আপলোড” চাপুন।</p><?php else: ?>
<table style="margin-top:14px"><tr><th></th><th>শিরোনাম</th><th>ধরন</th><th>তারিখ</th><th>অবস্থা</th><th></th></tr>
<?php foreach ($items as $i): ?><tr>
<td><?php if ($i['thumb'] || preg_match('/\.(jpe?g|png|webp)$/', $i['file'])): ?><img class="thumb" src="../<?= h($i['thumb'] ?: $i['file']) ?>" alt=""><?php endif; ?></td>
<td><strong><?= h($i['title_bn'] ?: $i['title_en']) ?></strong><br><span class="hint"><?= h($i['title_en']) ?></span></td>
<td><span class="tag"><?= h(explode(' / ', $TYPES[$i['type']] ?? $i['type'])[0]) ?></span></td><td><?= h($i['date']) ?></td>
<td><?= $i['published'] ? '<span class="tag">প্রকাশিত</span>' : '<span class="tag draft">খসড়া</span>' ?><?= $i['upcoming'] ? ' <span class="tag">আসন্ন</span>' : '' ?><?= $i['featured'] ? ' <span class="tag">★</span>' : '' ?></td>
<td><div class="row"><a class="btn sm" href="?view=edit&id=<?= h($i['id']) ?>">সম্পাদনা</a>
<form method="post" onsubmit="return confirm('মুছে ফেলবেন?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($i['id']) ?>"><button class="btn sm red" name="action" value="delete_item">মুছুন</button></form></div></td></tr>
<?php endforeach; ?></table><?php endif; ?></div><?php }

function sel(string $name, array $opts, string $cur): string { $o = ''; foreach ($opts as $k => $v) $o .= '<option value="' . h($k) . '"' . ($k === $cur ? ' selected' : '') . '>' . h($v) . '</option>'; return "<select name=\"$name\">$o</select>"; }

function form_item(array $all): void { global $TYPES, $INITS, $SUBS;
  $i = ['id' => '', 'type' => 'video', 'initiative' => '', 'subspecialty' => '', 'title_bn' => '', 'title_en' => '', 'desc_bn' => '', 'desc_en' => '',
        'speaker' => '', 'date' => date('Y-m-d'), 'url' => '', 'file' => '', 'thumb' => '', 'upcoming' => false, 'featured' => false, 'published' => true];
  foreach ($all['items'] as $x) if ($x['id'] === ($_GET['id'] ?? '-')) $i = $x; ?>
<form method="post" enctype="multipart/form-data"><div class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($i['id']) ?>">
<h1><?= $i['id'] ? 'সম্পাদনা' : 'নতুন আপলোড' ?></h1>
<div class="grid"><label>ধরন<?= sel('type', $TYPES, $i['type']) ?></label><label>উদ্যোগ (Initiative)<?= sel('initiative', $INITS, $i['initiative']) ?></label>
<label>সাবস্পেশালিটি<?= sel('subspecialty', $SUBS, $i['subspecialty']) ?></label><label>তারিখ<input type="date" name="date" value="<?= h($i['date']) ?>"></label></div><br>
<div class="grid"><label>শিরোনাম (বাংলা)<input name="title_bn" value="<?= h($i['title_bn']) ?>"></label><label>Title (English)<input name="title_en" value="<?= h($i['title_en']) ?>"></label></div><br>
<label>বক্তা / অতিথি (যেমন: অধ্যাপক ডা. …)<input name="speaker" value="<?= h($i['speaker']) ?>"></label><br>
<div class="grid"><label>বিবরণ (বাংলা)<textarea name="desc_bn"><?= h($i['desc_bn']) ?></textarea></label><label>Description (English)<textarea name="desc_en"><?= h($i['desc_en']) ?></textarea></label></div>
</div><div class="box"><h2>ভিডিও / ফাইল</h2><p class="hint">যেকোনো একটি দিন: লিংক (YouTube, Facebook, TikTok, LinkedIn) <b>অথবা</b> সরাসরি ফাইল আপলোড। বড় ভিডিওর জন্য YouTube-এ আপলোড করে লিংক দেওয়াই সবচেয়ে দ্রুত ও সাশ্রয়ী।</p>
<label>লিংক (https://…)<input name="url" type="url" value="<?= h($i['url']) ?>" placeholder="https://www.youtube.com/watch?v=…"></label><br>
<div class="grid"><label>ফাইল আপলোড <span class="hint">ছবি JPG/PNG/WebP, ভিডিও MP4/WebM, PDF — সর্বোচ্চ <?= MAX_MB ?> MB</span><input type="file" name="file" accept=".jpg,.jpeg,.png,.webp,.mp4,.webm,.pdf"></label>
<label>থাম্বনেইল ছবি (ঐচ্ছিক)<input type="file" name="thumb" accept=".jpg,.jpeg,.png,.webp"></label></div>
<?php if ($i['file']): ?><p class="row">বর্তমান ফাইল: <a href="../<?= h($i['file']) ?>" target="_blank"><?= h(basename($i['file'])) ?></a> <label class="chk"><input type="checkbox" name="remove_file" value="1"> ফাইলটি সরান</label></p><?php endif; ?>
</div><div class="box"><div class="row" style="gap:22px">
<label class="chk"><input type="checkbox" name="published" value="1" <?= $i['published'] ? 'checked' : '' ?>> ওয়েবসাইটে প্রকাশ করুন</label>
<label class="chk"><input type="checkbox" name="featured" value="1" <?= $i['featured'] ? 'checked' : '' ?>> ★ ফিচার্ড (উপরে দেখাবে)</label>
<label class="chk"><input type="checkbox" name="upcoming" value="1" <?= $i['upcoming'] ? 'checked' : '' ?>> আসন্ন পর্ব হিসেবে দেখান</label></div>
<p class="hint">মনে রাখুন: রোগীর ছবি/ফুটেজ ও সাক্ষাৎকারের জন্য লিখিত সম্মতি নিয়েছেন কি না নিশ্চিত করুন। স্পনসরড কনটেন্ট হলে বিবরণে উল্লেখ করুন।</p>
<div class="row"><button class="btn gold" name="action" value="save_item">সংরক্ষণ করুন</button><a class="btn" style="background:#6A7F84" href="index.php">বাতিল</a></div></div></form><?php }

function view_adv(array $all): void {
  $e = ['id' => '', 'name_bn' => '', 'name_en' => '', 'role_bn' => '', 'role_en' => '', 'group' => 'advisor', 'order' => 10, 'photo' => '', 'published' => true,
        'specialty_bn' => '', 'specialty_en' => '', 'qual_bn' => '', 'qual_en' => '', 'achieve_bn' => '', 'achieve_en' => '', 'bio_bn' => '', 'bio_en' => '', 'sample' => false];
  foreach ($all['advisors'] as $x) if ($x['id'] === ($_GET['id'] ?? '-')) $e = $x + $e; ?>
<form method="post" enctype="multipart/form-data" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($e['id']) ?>">
<h1><?= $e['id'] ? 'প্রোফাইল সম্পাদনা' : 'নতুন উপদেষ্টা / টিম সদস্য' ?></h1>
<div class="grid"><label>নাম (বাংলা)<input name="name_bn" value="<?= h($e['name_bn']) ?>"></label><label>Name (English)<input name="name_en" value="<?= h($e['name_en']) ?>"></label>
<label>পদবি (বাংলা)<input name="role_bn" value="<?= h($e['role_bn']) ?>"></label><label>Designation (English)<input name="role_en" value="<?= h($e['role_en']) ?>"></label>
<label>বিভাগ<?= sel('group', ['advisor' => 'ক্লিনিক্যাল উপদেষ্টা', 'team' => 'টিম'], $e['group']) ?></label><label>ক্রম (ছোট সংখ্যা আগে)<input type="number" name="order" value="<?= h($e['order']) ?>"></label>
<label>বিশেষজ্ঞতা (বাংলা) <span class="hint">যেমন: গ্লুকোমা বিশেষজ্ঞ</span><input name="specialty_bn" value="<?= h($e['specialty_bn']) ?>"></label><label>Specialty (English)<input name="specialty_en" value="<?= h($e['specialty_en']) ?>"></label>
<label>ছবি (সম্মতিসহ)<?php if ($e['photo']): ?> <img src="../<?= h($e['photo']) ?>" alt="" style="width:44px;height:44px;border-radius:50%;object-fit:cover;vertical-align:middle"><?php endif; ?><input type="file" name="photo" accept=".jpg,.jpeg,.png,.webp"></label></div><br>
<p class="hint">নিচের ঘরগুলোতে প্রতিটি লাইন আলাদা পয়েন্ট হিসেবে দেখাবে।</p>
<div class="grid"><label>শিক্ষাগত যোগ্যতা (বাংলা)<textarea name="qual_bn"><?= h($e['qual_bn']) ?></textarea></label><label>Qualifications (English)<textarea name="qual_en"><?= h($e['qual_en']) ?></textarea></label>
<label>অর্জন (বাংলা)<textarea name="achieve_bn"><?= h($e['achieve_bn']) ?></textarea></label><label>Achievements (English)<textarea name="achieve_en"><?= h($e['achieve_en']) ?></textarea></label>
<label>পরিচিতি (বাংলা)<textarea name="bio_bn" style="min-height:120px"><?= h($e['bio_bn']) ?></textarea></label><label>About (English)<textarea name="bio_en" style="min-height:120px"><?= h($e['bio_en']) ?></textarea></label></div><br>
<div class="row" style="gap:22px"><label class="chk"><input type="checkbox" name="published" value="1" <?= $e['published'] ? 'checked' : '' ?>> যাচাইকৃত — ওয়েবসাইটে প্রকাশ করুন</label>
<label class="chk"><input type="checkbox" name="sample" value="1" <?= $e['sample'] ? 'checked' : '' ?>> "নমুনা প্রোফাইল" লেবেল দেখান <span class="hint">(আসল চিকিৎসকের তথ্য বসানোর পর টিক তুলে দিন)</span></label>
<button class="btn gold" name="action" value="save_adv">সংরক্ষণ</button></div></form>
<div class="box"><h2>তালিকা</h2><?php if (!$all['advisors']) echo '<p class="hint">এখনও কোনো প্রোফাইল নেই।</p>'; ?><table>
<?php foreach ($all['advisors'] as $a): ?><tr><td><?php if ($a['photo']): ?><img class="thumb" style="width:44px;border-radius:50%" src="../<?= h($a['photo']) ?>" alt=""><?php endif; ?></td>
<td><strong><?= h($a['name_bn'] ?: $a['name_en']) ?></strong><br><span class="hint"><?= h($a['role_bn'] ?: $a['role_en']) ?></span></td><td><?= $a['group'] === 'team' ? 'টিম' : 'উপদেষ্টা' ?></td>
<td><?= $a['published'] ? '<span class="tag">প্রকাশিত</span>' : '<span class="tag draft">খসড়া</span>' ?></td>
<td><div class="row"><a class="btn sm" href="?view=advisors&id=<?= h($a['id']) ?>">সম্পাদনা</a><form method="post" onsubmit="return confirm('মুছে ফেলবেন?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($a['id']) ?>"><button class="btn sm red" name="action" value="delete_adv">মুছুন</button></form></div></td></tr><?php endforeach; ?></table></div><?php }

function view_products(array $all): void {
  $e = ['id' => '', 'name_bn' => '', 'name_en' => '', 'category' => '', 'sku' => '', 'desc_bn' => '', 'desc_en' => '', 'price' => '', 'order' => 10, 'images' => [], 'featured' => false, 'published' => true];
  foreach ($all['products'] as $x) if ($x['id'] === ($_GET['id'] ?? '-')) $e = $x; ?>
<form method="post" enctype="multipart/form-data"><div class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($e['id']) ?>">
<h1><?= $e['id'] ? 'প্রোডাক্ট সম্পাদনা' : 'নতুন প্রোডাক্ট' ?></h1>
<div class="grid"><label>প্রোডাক্টের নাম (বাংলা)<input name="name_bn" value="<?= h($e['name_bn']) ?>"></label><label>Product name (English)<input name="name_en" value="<?= h($e['name_en']) ?>"></label>
<label>ক্যাটাগরি <span class="hint">যেমন: বই, যন্ত্রপাতি, কোর্স</span><input name="category" value="<?= h($e['category']) ?>"></label><label>কোড / SKU (ঐচ্ছিক)<input name="sku" value="<?= h($e['sku']) ?>"></label>
<label>মূল্য <span class="hint">ফাঁকা রাখলে ওয়েবসাইটে "N/A" দেখাবে। যেমন: ৳ 2,500</span><input name="price" value="<?= h($e['price']) ?>" placeholder="N/A"></label><label>ক্রম (ছোট সংখ্যা আগে)<input type="number" name="order" value="<?= h($e['order']) ?>"></label></div><br>
<div class="grid"><label>বিবরণ (বাংলা)<textarea name="desc_bn" style="min-height:140px"><?= h($e['desc_bn']) ?></textarea></label><label>Description (English)<textarea name="desc_en" style="min-height:140px"><?= h($e['desc_en']) ?></textarea></label></div></div>
<div class="box"><h2>ছবি (একাধিক, সর্বোচ্চ ১২টি)</h2>
<?php if ($e['images']): ?><div class="row" style="gap:14px;margin-bottom:14px"><?php foreach ($e['images'] as $n => $im): ?>
<div style="border:1px solid var(--line);border-radius:10px;padding:8px;width:150px"><img src="../<?= h($im) ?>" alt="" style="width:100%;height:100px;object-fit:cover;border-radius:6px">
<label class="chk"><input type="radio" name="cover" value="<?= h($im) ?>" <?= $n === 0 ? 'checked' : '' ?>> প্রধান ছবি</label>
<label class="chk"><input type="checkbox" name="drop_img[]" value="<?= h($im) ?>"> মুছুন</label></div><?php endforeach; ?></div><?php endif; ?>
<label>নতুন ছবি যোগ করুন <span class="hint">একসাথে কয়েকটি বেছে নিতে পারেন — JPG/PNG/WebP</span><input type="file" name="images[]" multiple accept=".jpg,.jpeg,.png,.webp"></label></div>
<div class="box"><div class="row" style="gap:22px"><label class="chk"><input type="checkbox" name="published" value="1" <?= $e['published'] ? 'checked' : '' ?>> ওয়েবসাইটে প্রকাশ করুন</label>
<label class="chk"><input type="checkbox" name="featured" value="1" <?= $e['featured'] ? 'checked' : '' ?>> ★ ফিচার্ড</label>
<button class="btn gold" name="action" value="save_prod">সংরক্ষণ করুন</button><?php if ($e['id']): ?><a class="btn" style="background:#6A7F84" href="?view=products">নতুন প্রোডাক্ট</a><?php endif; ?></div></div></form>
<div class="box"><h2>প্রোডাক্ট তালিকা (<?= count($all['products']) ?>)</h2><?php if (!$all['products']) echo '<p class="hint">এখনও কোনো প্রোডাক্ট নেই।</p>'; ?><table>
<?php foreach ($all['products'] as $p): ?><tr><td><?php if (!empty($p['images'][0])): ?><img class="thumb" src="../<?= h($p['images'][0]) ?>" alt=""><?php endif; ?></td>
<td><strong><?= h($p['name_bn'] ?: $p['name_en']) ?></strong><br><span class="hint"><?= h($p['category']) ?> · <?= count($p['images'] ?? []) ?> ছবি</span></td><td><?= h($p['price'] !== '' ? $p['price'] : 'N/A') ?></td>
<td><?= $p['published'] ? '<span class="tag">প্রকাশিত</span>' : '<span class="tag draft">খসড়া</span>' ?></td>
<td><div class="row"><a class="btn sm" href="?view=products&id=<?= h($p['id']) ?>">সম্পাদনা</a><form method="post" onsubmit="return confirm('প্রোডাক্টটি মুছে ফেলবেন?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($p['id']) ?>"><button class="btn sm red" name="action" value="delete_prod">মুছুন</button></form></div></td></tr><?php endforeach; ?></table></div><?php }

function view_enquiries(): void {
  $list = readj(ENQ_FILE, []); usort($list, fn($a, $b) => strcmp($b['time'] ?? '', $a['time'] ?? ''));
  $TY = ['info' => 'প্রোডাক্ট সম্পর্কে জানতে চান', 'price' => 'মূল্য জানতে চান', 'cart' => 'কার্টের কোটেশন / অর্ডার অনুরোধ']; ?>
<div class="box"><h1>ইনকোয়ারি (<?= count($list) ?>)</h1><p class="hint">ওয়েবসাইট থেকে আসা প্রোডাক্ট ও মূল্যের প্রশ্ন এবং কার্টের অনুরোধ এখানে জমা হয়। ফোন নম্বরে চাপ দিলে WhatsApp খুলবে।</p>
<?php if (!$list) echo '<p class="hint">এখনও কোনো ইনকোয়ারি আসেনি।</p>'; foreach ($list as $q): $wa = preg_replace('/\D/', '', $q['phone'] ?? ''); ?>
<div style="border:1px solid var(--line);border-left:4px solid <?= ($q['status'] ?? 'new') === 'done' ? '#9DB3B7' : '#C4A36A' ?>;border-radius:12px;padding:16px;margin-top:14px">
<div class="row" style="justify-content:space-between"><strong><?= h($TY[$q['type'] ?? ''] ?? '') ?></strong><span class="hint"><?= h(str_replace('T', ' ', substr($q['time'] ?? '', 0, 16))) ?></span></div>
<p style="margin:8px 0"><?= h($q['name'] ?? '') ?> · <?php if ($wa): ?><a href="https://wa.me/<?= h($wa) ?>" target="_blank"><?= h($q['phone']) ?></a><?php endif; ?><?= !empty($q['email']) ? ' · <a href="mailto:' . h($q['email']) . '">' . h($q['email']) . '</a>' : '' ?></p>
<ul style="margin:6px 0 8px;padding-left:20px"><?php foreach ($q['items'] ?? [] as $it): ?><li><?= h($it['name'] ?? '') ?> × <?= (int)($it['qty'] ?? 1) ?></li><?php endforeach; ?></ul>
<?php if (!empty($q['message'])): ?><p style="white-space:pre-line;background:#F3F7F7;padding:10px;border-radius:8px;margin:0 0 10px"><?= h($q['message']) ?></p><?php endif; ?>
<div class="row"><form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($q['id']) ?>"><button class="btn sm" name="action" value="enq_status"><?= ($q['status'] ?? 'new') === 'done' ? 'আবার নতুন করুন' : '✓ উত্তর দেওয়া হয়েছে' ?></button></form>
<form method="post" onsubmit="return confirm('মুছে ফেলবেন?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($q['id']) ?>"><button class="btn sm red" name="action" value="enq_delete">মুছুন</button></form></div></div>
<?php endforeach; ?></div><?php }

function view_texts(): void {
  $cat = readj(TX_CAT, []); $tx = readj(TX_FILE, []);
  $groups = []; foreach ($cat as $k => $c) $groups[$c['group']][$k] = $c;
  $names = array_keys($groups); $g = max(0, min(count($names) - 1, (int)($_GET['g'] ?? 0))); $cur = $groups[$names[$g]] ?? []; ?>
<div class="box"><h1>ওয়েবসাইটের লেখা</h1>
<p class="hint">ওয়েবসাইটের প্রতিটি মেনু, শিরোনাম, বাটন ও বর্ণনা এখান থেকে বদলানো যায়। অংশ বেছে নিন, লেখা বদলান, তারপর "সংরক্ষণ" চাপুন। নতুন লাইনের জন্য Enter চাপুন; কোনো শব্দ সোনালি/গাঢ় করতে **দুই তারার মাঝে** লিখুন। বদলানো লেখা হলুদ দাগে চিহ্নিত থাকে।</p>
<div class="row" style="gap:6px;margin-top:12px"><?php foreach ($names as $i => $n): $cnt = count(array_intersect_key($groups[$n], $tx)); ?>
<a class="btn sm" style="<?= $i === $g ? '' : 'background:#E6F2F2;color:#103C49' ?>" href="?view=texts&g=<?= $i ?>"><?= h(explode(' · ', $n)[0]) ?><?= $cnt ? " ($cnt)" : '' ?></a><?php endforeach; ?></div></div>
<form method="post" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="g" value="<?= $g ?>">
<h2><?= h($names[$g] ?? '') ?></h2>
<?php foreach ($cur as $k => $c): $o = $tx[$k] ?? []; $rows = max(1, min(6, (int)ceil(mb_strlen($c['bn']) / 70) + substr_count($c['bn'], "\n"))); ?>
<div style="border-top:1px solid var(--line);padding:12px 0;<?= $o ? 'border-left:4px solid #C4A36A;padding-left:12px' : '' ?>">
<div class="grid" style="grid-template-columns:1fr 1fr"><label>বাংলা<textarea name="t[<?= h($k) ?>][bn]" rows="<?= $rows ?>" style="min-height:0"><?= h($o['bn'] ?? $c['bn']) ?></textarea></label>
<label>English<textarea name="t[<?= h($k) ?>][en]" rows="<?= $rows ?>" style="min-height:0"><?= h($o['en'] ?? $c['en']) ?></textarea></label></div>
<?php if ($o): ?><button class="btn sm" style="background:#6A7F84;margin-top:6px" form="rs-<?= h($k) ?>">মূল লেখায় ফেরত নিন</button><?php endif; ?></div>
<?php endforeach; ?><br><button class="btn gold" name="action" value="save_texts">সংরক্ষণ করুন</button></form>
<?php foreach ($cur as $k => $c): if (isset($tx[$k])): ?><form id="rs-<?= h($k) ?>" method="post" style="display:none"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="reset_text"><input type="hidden" name="k" value="<?= h($k) ?>"><input type="hidden" name="g" value="<?= $g ?>"></form><?php endif; endforeach; ?>
<?php }

function view_slides(array $all, array $s): void {
  $B = $s['builtin'] ?? []; $BN = ['b1' => 'স্লাইড ১ — ব্র্যান্ড (চোখের লোগো)', 'b2' => 'স্লাইড ২ — ভিডিও (OLB TV)', 'b3' => 'স্লাইড ৩ — যুক্ত হোন (নেটওয়ার্ক)'];
  $e = ['id' => '', 'layout' => 'split', 'order' => 5, 'badge_bn' => '', 'badge_en' => '', 'title_bn' => '', 'title_en' => '', 'text_bn' => '', 'text_en' => '',
        'btn1_bn' => '', 'btn1_en' => '', 'btn1_link' => '', 'btn2_bn' => '', 'btn2_en' => '', 'btn2_link' => '', 'image' => '', 'published' => true];
  foreach ($all['slides'] as $x) if ($x['id'] === ($_GET['id'] ?? '-')) $e = $x + $e; ?>
<div class="box"><h1>হোম পেজের স্লাইড / ব্যানার</h1>
<p class="hint">হোম পেজের স্লাইডারে কোন স্লাইড কোন ক্রমে দেখাবে তা এখান থেকে ঠিক করুন। ছোট সংখ্যা আগে দেখায়। নিচে নিজের ছবি দিয়ে যত খুশি নতুন ব্যানার যোগ করুন। তৈরি-করা ৩টি স্লাইডের লেখা বদলাতে "ওয়েবসাইটের লেখা" → "হোম: স্লাইড ও পরিচিতি" দেখুন।</p>
<form method="post"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><table><tr><th>তৈরি-করা স্লাইড</th><th>দেখাবে</th><th>ক্রম</th></tr>
<?php foreach ($BN as $k => $lbl): $c = $B[$k] ?? []; ?><tr><td><?= h($lbl) ?></td><td><input type="checkbox" name="show_<?= $k ?>" value="1" <?= ($c['show'] ?? true) ? 'checked' : '' ?> style="width:auto"></td>
<td><input type="number" name="order_<?= $k ?>" value="<?= h($c['order'] ?? (int)substr($k, 1) * 10) ?>" style="width:90px"></td></tr><?php endforeach; ?>
<?php foreach ($all['slides'] as $x): ?><tr><td><strong><?= h($x['title_bn'] ?: $x['title_en']) ?></strong> <span class="tag"><?= $x['layout'] === 'full' ? 'পূর্ণ ছবি' : 'ছবি পাশে' ?></span> <?= $x['published'] ? '' : '<span class="tag draft">খসড়া</span>' ?></td><td>—</td><td><?= (int)$x['order'] ?></td></tr><?php endforeach; ?></table><br>
<button class="btn" name="action" value="save_builtin">ক্রম ও দেখানো সংরক্ষণ করুন</button></form></div>
<form method="post" enctype="multipart/form-data"><div class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($e['id']) ?>">
<h2><?= $e['id'] ? 'ব্যানার সম্পাদনা' : '+ নতুন কাস্টম ব্যানার' ?></h2>
<div class="grid"><label>ডিজাইন<?= sel('layout', ['split' => 'ছবি পাশে (বাঁয়ে লেখা, ডানে ছবি)', 'full' => 'পূর্ণ ছবি (পুরো ব্যানার জুড়ে ছবি, উপরে লেখা)'], $e['layout']) ?></label>
<label>ক্রম <span class="hint">তৈরি-করা স্লাইডগুলো ১০, ২০, ৩০ — প্রথমে দেখাতে ৫ দিন</span><input type="number" name="order" value="<?= h($e['order']) ?>"></label>
<label>ছবি <span class="hint">পূর্ণ ছবি: ১৯২০×৮০০, পাশে: ১২০০×৯০০ — JPG/PNG/WebP</span><?php if ($e['image']): ?> <img src="../<?= h($e['image']) ?>" alt="" style="height:44px;border-radius:6px;vertical-align:middle"><?php endif; ?><input type="file" name="image" accept=".jpg,.jpeg,.png,.webp"></label></div>
<?php if ($e['image']): ?><label class="chk"><input type="checkbox" name="remove_image" value="1"> ছবি সরান</label><?php endif; ?><br>
<div class="grid"><label>ছোট লেবেল (বাংলা) <span class="hint">যেমন: নতুন</span><input name="badge_bn" value="<?= h($e['badge_bn']) ?>"></label><label>Badge (English)<input name="badge_en" value="<?= h($e['badge_en']) ?>"></label>
<label>শিরোনাম (বাংলা) <span class="hint">**দুই তারার মাঝে** = সোনালি শব্দ</span><textarea name="title_bn" rows="2" style="min-height:0"><?= h($e['title_bn']) ?></textarea></label><label>Title (English)<textarea name="title_en" rows="2" style="min-height:0"><?= h($e['title_en']) ?></textarea></label>
<label>বর্ণনা (বাংলা)<textarea name="text_bn" rows="3" style="min-height:0"><?= h($e['text_bn']) ?></textarea></label><label>Text (English)<textarea name="text_en" rows="3" style="min-height:0"><?= h($e['text_en']) ?></textarea></label>
<label>প্রথম বাটন (বাংলা)<input name="btn1_bn" value="<?= h($e['btn1_bn']) ?>"></label><label>Button 1 (English)<input name="btn1_en" value="<?= h($e['btn1_en']) ?>"></label>
<label>প্রথম বাটনের লিংক <span class="hint">যেমন: #products, #contact বা https://…</span><input name="btn1_link" value="<?= h($e['btn1_link']) ?>"></label><span></span>
<label>দ্বিতীয় বাটন (বাংলা)<input name="btn2_bn" value="<?= h($e['btn2_bn']) ?>"></label><label>Button 2 (English)<input name="btn2_en" value="<?= h($e['btn2_en']) ?>"></label>
<label>দ্বিতীয় বাটনের লিংক<input name="btn2_link" value="<?= h($e['btn2_link']) ?>"></label></div><br>
<div class="row"><label class="chk"><input type="checkbox" name="published" value="1" <?= $e['published'] ? 'checked' : '' ?>> ওয়েবসাইটে দেখান</label>
<button class="btn gold" name="action" value="save_slide">ব্যানার সংরক্ষণ করুন</button><?php if ($e['id']): ?><a class="btn" style="background:#6A7F84" href="?view=slides">নতুন ব্যানার</a><?php endif; ?></div></div></form>
<?php if ($all['slides']): ?><div class="box"><h2>কাস্টম ব্যানার</h2><table><?php foreach ($all['slides'] as $x): ?><tr>
<td><?php if ($x['image']): ?><img class="thumb" src="../<?= h($x['image']) ?>" alt=""><?php endif; ?></td><td><strong><?= h($x['title_bn'] ?: $x['title_en']) ?></strong><br><span class="hint">ক্রম <?= (int)$x['order'] ?> · <?= $x['layout'] === 'full' ? 'পূর্ণ ছবি' : 'ছবি পাশে' ?></span></td>
<td><?= $x['published'] ? '<span class="tag">দেখাচ্ছে</span>' : '<span class="tag draft">খসড়া</span>' ?></td>
<td><div class="row"><a class="btn sm" href="?view=slides&id=<?= h($x['id']) ?>">সম্পাদনা</a><form method="post" onsubmit="return confirm('ব্যানারটি মুছে ফেলবেন?')"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="id" value="<?= h($x['id']) ?>"><button class="btn sm red" name="action" value="delete_slide">মুছুন</button></form></div></td></tr><?php endforeach; ?></table></div><?php endif; ?>
<?php }

function view_logo(array $s): void {
  $g = ($s['logo'] ?? []) + ['image' => '', 'favicon' => '', 'name' => '', 'tagline' => '', 'showText' => true, 'plate' => false]; ?>
<form method="post" enctype="multipart/form-data" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><h1>লোগো ও ওয়েবসাইটের নাম</h1>
<p class="hint">এখানে লোগো বদলালে হেডার ও ফুটার — দুই জায়গাতেই নতুন লোগো দেখাবে। স্বচ্ছ (transparent) ব্যাকগ্রাউন্ডের PNG সবচেয়ে ভালো দেখায়। হেডারের রং গাঢ়, তাই সাদা বা হালকা রঙের লোগো ভালো মানায়; গাঢ় রঙের লোগো হলে নিচের "সাদা ব্যাকগ্রাউন্ড" টিক দিন।</p>
<h2>বর্তমান লোগো</h2>
<div style="display:flex;align-items:center;gap:14px;background:#103C49;border-radius:12px;padding:14px 18px;margin-bottom:16px;width:max-content;max-width:100%">
<?php if ($g['image']): ?><img src="../<?= h($g['image']) ?>" alt="" style="height:48px;max-width:240px;object-fit:contain;<?= $g['plate'] ? 'background:#fff;border-radius:10px;padding:4px 8px' : '' ?>"><?php else: ?><img src="../assets/favicon.svg" alt="" style="height:48px"><?php endif; ?>
<?php if ($g['showText']): ?><span style="color:#fff"><b style="font:700 22px Lora,serif"><?= h($g['name'] ?: 'OLB') ?></b><br><small style="color:#9FD3D2;font-size:11px;letter-spacing:.06em"><?= h($g['tagline'] ?: 'OPHTHALMIC LEGACY BANGLADESH') ?></small></span><?php endif; ?></div>
<div class="grid"><label>নতুন লোগো আপলোড <span class="hint">PNG/JPG/WebP — উচ্চতা কমপক্ষে ১০০ পিক্সেল</span><input type="file" name="logo" accept=".png,.jpg,.jpeg,.webp"></label>
<label>ব্রাউজার ট্যাবের আইকন (favicon) <span class="hint">বর্গাকার PNG, যেমন ৫১২×৫১২</span><?php if ($g['favicon']): ?> <img src="../<?= h($g['favicon']) ?>" alt="" style="width:28px;height:28px;vertical-align:middle"><?php endif; ?><input type="file" name="favicon" accept=".png,.jpg,.jpeg,.webp"></label>
<label>ওয়েবসাইটের নাম (লোগোর পাশে) <span class="hint">ফাঁকা রাখলে "OLB"</span><input name="name" value="<?= h($g['name']) ?>" placeholder="OLB"></label>
<label>ট্যাগলাইন (হেডারে নামের নিচে) <span class="hint">ফুটারের বাংলা লাইনটি "ওয়েবসাইটের লেখা" থেকে বদলান</span><input name="tagline" value="<?= h($g['tagline']) ?>" placeholder="OPHTHALMIC LEGACY BANGLADESH"></label></div><br>
<div class="row" style="gap:22px"><label class="chk"><input type="checkbox" name="showText" value="1" <?= $g['showText'] ? 'checked' : '' ?>> লোগোর পাশে নাম ও ট্যাগলাইন দেখান <span class="hint">(লোগোর ভেতরেই নাম লেখা থাকলে টিক তুলে দিন)</span></label>
<label class="chk"><input type="checkbox" name="plate" value="1" <?= $g['plate'] ? 'checked' : '' ?>> লোগোর পেছনে সাদা ব্যাকগ্রাউন্ড</label>
<?php if ($g['image']): ?><label class="chk"><input type="checkbox" name="remove_image" value="1"> আপলোড করা লোগো সরান</label><?php endif; ?>
<?php if ($g['favicon']): ?><label class="chk"><input type="checkbox" name="remove_favicon" value="1"> আপলোড করা favicon সরান</label><?php endif; ?></div><br>
<div class="row"><button class="btn gold" name="action" value="save_logo">লোগো সংরক্ষণ করুন</button>
<button class="btn" style="background:#6A7F84" name="reset_logo" value="1" onclick="this.form.action.value='save_logo';return confirm('মূল OLB লোগোতে ফেরত যাবেন?')">মূল OLB লোগোতে ফেরত যান</button><input type="hidden" name="action" value="save_logo"></div></form>
<?php }

function view_theme(array $s): void {
  $t = $s['theme'] ?? ['p' => '#103C49', 's' => '#167B80', 'a' => '#C4A36A']; [, , $lp] = hex2hsl($t['p']); ?>
<form method="post" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><h1>থিম কালার</h1>
<p class="hint">পুরো ওয়েবসাইটের রং তিনটি মূল রং থেকে তৈরি হয় — এগুলো বদলালে হেডার, ব্যানার, বাটন, কার্ড, ফুটারসহ সব জায়গার হালকা-গাঢ় শেডও নিজে থেকে মিলিয়ে বদলে যায়।</p>
<h2>১. তৈরি-করা থিম থেকে বেছে নিন</h2><div class="grid" style="grid-template-columns:repeat(auto-fit,minmax(200px,1fr))">
<?php foreach (PRESETS as $k => [$lbl, $p, $sc, $a]): $on = strtoupper($t['p']) === $p && strtoupper($t['s']) === $sc && strtoupper($t['a']) === $a; ?>
<label style="border:2px solid <?= $on ? '#C4A36A' : 'var(--line)' ?>;border-radius:12px;padding:12px;cursor:pointer;font-weight:500"><span class="row" style="gap:8px"><input type="radio" name="preset" value="<?= $k ?>" <?= $on ? 'checked' : '' ?> style="width:auto"> <?= h($lbl) ?></span>
<span style="display:flex;height:34px;border-radius:8px;overflow:hidden;margin-top:8px"><i style="flex:3;background:<?= $p ?>"></i><i style="flex:2;background:<?= $sc ?>"></i><i style="flex:1;background:<?= $a ?>"></i></span></label><?php endforeach; ?></div><br>
<button class="btn gold" name="use" value="preset" onclick="this.form.action.value='save_theme'">এই থিম প্রয়োগ করুন</button><input type="hidden" name="action" value="save_theme"></form>
<form method="post" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_theme"><input type="hidden" name="use" value="custom">
<h2>২. নিজের পছন্দের রং দিন</h2><div class="grid">
<label>মূল রং (হেডার, ব্যানার, ফুটার) <span class="hint">গাঢ় রং ভালো দেখায়</span><input type="color" name="c_p" value="<?= h($t['p']) ?>" style="height:56px;padding:4px"></label>
<label>দ্বিতীয় রং (বাটন, আইকন, লিংক)<input type="color" name="c_s" value="<?= h($t['s']) ?>" style="height:56px;padding:4px"></label>
<label>হাইলাইট রং (সোনালি অংশ, মূল বাটন)<input type="color" name="c_a" value="<?= h($t['a']) ?>" style="height:56px;padding:4px"></label></div>
<?php if ($lp > 0.4): ?><p class="flash">⚠ মূল রংটি বেশ হালকা — সাদা লেখা পড়তে কষ্ট হতে পারে। আরও গাঢ় রং বেছে নিন।</p><?php endif; ?><br>
<div class="row"><button class="btn gold">রং সংরক্ষণ করুন</button></div></form>
<form method="post" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><input type="hidden" name="action" value="save_theme"><input type="hidden" name="use" value="preset"><input type="hidden" name="preset" value="classic">
<p class="hint" style="margin:0 0 10px">লোগো ফাইল, ব্যানারের ছবি ও প্রোডাক্টের ছবির রং বদলাবে না — শুধু ওয়েবসাইটের ডিজাইনের রং বদলায়।</p><button class="btn" style="background:#6A7F84">মূল OLB রঙে ফেরত যান</button></form>
<?php }

function form_settings(array $s): void { $so = $s['social'] ?? []; ?>
<form method="post" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><h1>সোশ্যাল মিডিয়া ও সেটিংস</h1>
<div class="grid">
<label>YouTube চ্যানেল লিংক<input name="youtube" type="url" value="<?= h($so['youtube'] ?? '') ?>" placeholder="https://www.youtube.com/@…"></label>
<label>Facebook পেজ লিংক<input name="facebook" type="url" value="<?= h($so['facebook'] ?? '') ?>" placeholder="https://www.facebook.com/…"></label>
<label>LinkedIn পেজ লিংক<input name="linkedin" type="url" value="<?= h($so['linkedin'] ?? '') ?>" placeholder="https://www.linkedin.com/company/…"></label>
<label>TikTok লিংক<input name="tiktok" type="url" value="<?= h($so['tiktok'] ?? '') ?>" placeholder="https://www.tiktok.com/@…"></label>
<label>WhatsApp নম্বর <span class="hint">দেশের কোডসহ, যেমন 8801XXXXXXXXX</span><input name="whatsapp" value="<?= h($s['whatsapp'] ?? '8801755619998') ?>" inputmode="numeric"></label>
<label>WhatsApp-এর প্রথম বার্তা<input name="whatsappText" value="<?= h($s['whatsappText'] ?? 'আসসালামু আলাইকুম, OLB সম্পর্কে জানতে চাই।') ?>"></label>
<label>মোবাইল নম্বর (ওয়েবসাইটে যেভাবে দেখাবে)<input name="phone" value="<?= h($s['phone'] ?? '+880 1755-619998') ?>"></label>
<label>যোগাযোগ ইমেইল<input name="email" type="email" value="<?= h($s['email'] ?? 'adminolb@gmail.com') ?>"></label>
<label>পরিচিতিমূলক ভিডিও (YouTube লিংক)<input name="introVideo" type="url" value="<?= h($s['introVideo'] ?? '') ?>"></label></div><br>
<h2>মেনু দেখানো / লুকানো</h2><p class="hint">টিক তুলে দিলে মেনুটি ও তার পেজ ওয়েবসাইট থেকে লুকিয়ে যাবে। মেনুর নাম বদলাতে "ওয়েবসাইটের লেখা" দেখুন।</p>
<div class="row" style="gap:18px;margin-bottom:16px"><?php foreach (MENUS as $k => $lbl): ?><label class="chk"><input type="checkbox" name="menu_<?= $k ?>" value="1" <?= (($s['menus'][$k] ?? true) !== false) ? 'checked' : '' ?>> <?= h($lbl) ?></label><?php endforeach; ?></div>
<button class="btn gold" name="action" value="save_settings">সংরক্ষণ করুন</button></form>
<form method="post" class="box"><input type="hidden" name="csrf" value="<?= h(csrf()) ?>"><h2>পাসওয়ার্ড পরিবর্তন</h2><div class="grid">
<label>বর্তমান পাসওয়ার্ড<input name="old" type="password" autocomplete="current-password"></label><label>নতুন পাসওয়ার্ড<input name="pass" type="password" minlength="10" autocomplete="new-password"></label>
<label>আবার নতুন পাসওয়ার্ড<input name="pass2" type="password" minlength="10" autocomplete="new-password"></label></div><br>
<button class="btn" name="action" value="change_pass">পাসওয়ার্ড বদলান</button></form><?php }
