<?php
/* OLB — receives product / price enquiries and cart requests from the website.
   Saves them to admin/enquiries.json (not publicly readable) for the admin "Enquiries" page. */
declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store');

function out(int $code, array $data): void { http_response_code($code); echo json_encode($data, JSON_UNESCAPED_UNICODE); exit; }
if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') out(405, ['ok' => false, 'error' => 'method']);

$raw = file_get_contents('php://input', false, null, 0, 20000);
$in = json_decode((string)$raw, true);
if (!is_array($in)) out(400, ['ok' => false, 'error' => 'bad_request']);
if (!empty($in['website'])) out(200, ['ok' => true]);                       // spam honeypot: pretend success

$t = fn($k, $max) => mb_substr(trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', (string)($in[$k] ?? ''))), 0, $max);
$type = in_array($in['type'] ?? '', ['info', 'price', 'cart'], true) ? $in['type'] : 'info';
$name = $t('name', 120); $phone = $t('phone', 40); $email = $t('email', 160); $msg = $t('message', 3000);
if ($name === '' || ($phone === '' && $email === '')) out(422, ['ok' => false, 'error' => 'missing']);
if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) out(422, ['ok' => false, 'error' => 'email']);
if ($phone !== '' && !preg_match('/^[+\d][\d\s\-()]{5,}$/', $phone)) out(422, ['ok' => false, 'error' => 'phone']);

// Only accept products that really exist on the site
$pub = json_decode((string)@file_get_contents(__DIR__ . '/../data/content.json'), true) ?: [];
$known = [];
foreach ($pub['products'] ?? [] as $p) $known[$p['id']] = $p['name_bn'] ?: $p['name_en'];
$items = [];
foreach (array_slice((array)($in['items'] ?? []), 0, 50) as $it) {
  $id = (string)($it['id'] ?? '');
  if (isset($known[$id])) $items[] = ['id' => $id, 'name' => $known[$id], 'qty' => max(1, min(999, (int)($it['qty'] ?? 1)))];
}
if (!$items && $type !== 'info') out(422, ['ok' => false, 'error' => 'items']);

// Simple rate limit: 6 enquiries per 10 minutes per visitor
$rlFile = __DIR__ . '/../admin/ratelimit.json';
$ip = trim(explode(',', (string)($_SERVER['HTTP_X_FORWARDED_FOR'] ?? $_SERVER['REMOTE_ADDR'] ?? ''))[0]);
$ipKey = hash('sha256', $ip . 'olb');
$fp = fopen($rlFile, 'c+'); flock($fp, LOCK_EX);
$rl = json_decode((string)stream_get_contents($fp), true) ?: [];
$now = time();
foreach ($rl as $k => $ts) { $rl[$k] = array_values(array_filter((array)$ts, fn($x) => $x > $now - 600)); if (!$rl[$k]) unset($rl[$k]); }
if (count($rl[$ipKey] ?? []) >= 6) { flock($fp, LOCK_UN); fclose($fp); out(429, ['ok' => false, 'error' => 'rate']); }
$rl[$ipKey][] = $now;
ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($rl)); flock($fp, LOCK_UN); fclose($fp);

$entry = ['id' => bin2hex(random_bytes(6)), 'time' => date('c'), 'type' => $type, 'status' => 'new',
          'name' => $name, 'phone' => $phone, 'email' => $email, 'message' => $msg, 'items' => $items];
$file = __DIR__ . '/../admin/enquiries.json';
$fp = fopen($file, 'c+'); flock($fp, LOCK_EX);
$list = json_decode((string)stream_get_contents($fp), true) ?: [];
$list[] = $entry;
if (count($list) > 2000) $list = array_slice($list, -2000);
ftruncate($fp, 0); rewind($fp); fwrite($fp, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)); flock($fp, LOCK_UN); fclose($fp);
out(200, ['ok' => true, 'id' => $entry['id']]);
