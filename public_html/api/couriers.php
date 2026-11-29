<?php
// ঢাকা কিচেন — বাইরের কুরিয়ার সংযোগ (Lalamove, GrabExpress, Bolt, নিজস্ব ওয়েবহুক)
// API কী অ্যাডমিন > সেটিংস > কুরিয়ার থেকে বসাতে হয়। কী না থাকলে "ম্যানুয়াল" বুকিং:
// অ্যাডমিন কুরিয়ার অ্যাপে বুক করে রেফারেন্স ও ট্র্যাকিং লিংক অর্ডারে লিখে রাখেন।

const COURIERS = [
  'lalamove' => 'Lalamove',
  'grab' => 'GrabExpress',
  'bolt' => 'Bolt',
  'custom' => 'অন্যান্য (ওয়েবহুক)',
];

function http_json($method, $url, $headers, $body = null) {
  $ch = curl_init($url);
  curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 25, CURLOPT_HTTPHEADER => $headers]);
  if ($body !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
  $res = curl_exec($ch); $code = curl_getinfo($ch, CURLINFO_HTTP_CODE); $err = curl_error($ch);
  curl_close($ch);
  return [$code, $res === false ? null : json_decode($res, true), $err ?: $res];
}

function courier_book($provider, $o, $r) {
  $all = setting('couriers');
  $c = $all[$provider] ?? null;
  if (!$c || empty($c['enabled'])) return ['ok' => false, 'manual' => true, 'msg' => (COURIERS[$provider] ?? $provider) . ' এখনো চালু নেই। কুরিয়ার অ্যাপে বুক করে রেফারেন্স লিখে দিন।'];
  if ($provider === 'lalamove') return lalamove_book($c, $o, $r);
  if ($provider === 'grab') return grab_book($c, $o, $r);
  if ($provider === 'custom') return custom_book($c, $o, $r);
  return ['ok' => false, 'manual' => true, 'msg' => 'এই কুরিয়ারের সরাসরি API সংযোগ এখনো নেই। অ্যাপে বুক করে রেফারেন্স লিখে দিন।'];
}

// ---- Lalamove API v3 (HMAC স্বাক্ষর) ----
function lalamove_call($c, $method, $path, $body) {
  $base = !empty($c['sandbox']) ? 'https://rest.sandbox.lalamove.com' : 'https://rest.lalamove.com';
  $ts = (string)round(microtime(true) * 1000);
  $json = $body === null ? '' : json_encode($body, JSON_UNESCAPED_UNICODE);
  $sig = hash_hmac('sha256', "$ts\r\n$method\r\n$path\r\n\r\n$json", $c['api_secret']);
  return http_json($method, $base . $path, [
    'Content-Type: application/json', 'Authorization: hmac ' . $c['api_key'] . ":$ts:$sig",
    'Market: ' . ($c['market'] ?: 'MY'), 'Request-ID: ' . bin2hex(random_bytes(8)),
  ], $json ?: null);
}
function lalamove_book($c, $o, $r) {
  if (!$r['lat'] || !$o['lat']) return ['ok' => false, 'manual' => true, 'msg' => 'Lalamove-এর জন্য রেস্টুরেন্ট ও কাস্টমারের লোকেশন (ম্যাপ পিন) লাগবে।'];
  $stops = [
    ['coordinates' => ['lat' => (string)$r['lat'], 'lng' => (string)$r['lng']], 'address' => $r['address'] ?: $r['name']],
    ['coordinates' => ['lat' => (string)$o['lat'], 'lng' => (string)$o['lng']], 'address' => $o['address']],
  ];
  [$code, $q, $raw] = lalamove_call($c, 'POST', '/v3/quotations', ['data' => ['serviceType' => 'MOTORCYCLE', 'language' => 'en_MY', 'stops' => $stops, 'item' => ['quantity' => '1', 'weight' => 'LESS_THAN_3KG', 'categories' => ['FOOD_DELIVERY']]]]);
  if ($code >= 300 || empty($q['data']['quotationId'])) return ['ok' => false, 'msg' => 'Lalamove কোটেশন হয়নি: ' . mb_substr((string)$raw, 0, 200)];
  $qd = $q['data'];
  [$code2, $ord, $raw2] = lalamove_call($c, 'POST', '/v3/orders', ['data' => [
    'quotationId' => $qd['quotationId'],
    'sender' => ['stopId' => $qd['stops'][0]['stopId'], 'name' => $r['name'], 'phone' => '+' . norm_phone($r['phone'])],
    'recipients' => [['stopId' => $qd['stops'][1]['stopId'], 'name' => $o['customer_name'], 'phone' => '+' . norm_phone($o['phone']), 'remarks' => 'Order ' . $o['code']]],
    'isPODEnabled' => false,
  ]]);
  if ($code2 >= 300 || empty($ord['data']['orderId'])) return ['ok' => false, 'msg' => 'Lalamove বুকিং হয়নি: ' . mb_substr((string)$raw2, 0, 200)];
  return ['ok' => true, 'ref' => $ord['data']['orderId'], 'tracking_url' => $ord['data']['shareLink'] ?? '', 'fee' => $qd['priceBreakdown']['total'] ?? null];
}

// ---- GrabExpress (OAuth2 client credentials) ----
function grab_book($c, $o, $r) {
  if (!$r['lat'] || !$o['lat']) return ['ok' => false, 'manual' => true, 'msg' => 'GrabExpress-এর জন্য রেস্টুরেন্ট ও কাস্টমারের লোকেশন লাগবে।'];
  $base = !empty($c['sandbox']) ? 'https://partner-api.grab.com/grab-express-sandbox' : 'https://partner-api.grab.com/grab-express';
  [$tc, $tok, $traw] = http_json('POST', 'https://api.grab.com/grabid/v1/oauth2/token', ['Content-Type: application/json'], json_encode([
    'client_id' => $c['client_id'], 'client_secret' => $c['client_secret'], 'grant_type' => 'client_credentials', 'scope' => 'grab_express.partner_deliveries']));
  if (empty($tok['access_token'])) return ['ok' => false, 'msg' => 'Grab লগইন হয়নি: ' . mb_substr((string)$traw, 0, 200)];
  $payload = [
    'merchantOrderID' => $o['code'], 'serviceType' => 'INSTANT', 'vehicleType' => 'BIKE',
    'packages' => [['name' => 'Food', 'description' => 'Food order ' . $o['code'], 'quantity' => 1, 'price' => (float)$o['items_total'], 'dimensions' => ['height' => 0, 'width' => 0, 'depth' => 0, 'weight' => 0]]],
    'cashOnDelivery' => ['enable' => $o['payment_method'] === 'cod', 'amount' => $o['payment_method'] === 'cod' ? (float)$o['total'] : 0],
    'sender' => ['firstName' => $r['name'], 'phone' => norm_phone($r['phone']), 'smsEnabled' => true],
    'recipient' => ['firstName' => $o['customer_name'], 'phone' => norm_phone($o['phone']), 'smsEnabled' => true],
    'origin' => ['address' => $r['address'] ?: $r['name'], 'coordinates' => ['latitude' => (float)$r['lat'], 'longitude' => (float)$r['lng']]],
    'destination' => ['address' => $o['address'], 'coordinates' => ['latitude' => (float)$o['lat'], 'longitude' => (float)$o['lng']]],
  ];
  [$code, $d, $raw] = http_json('POST', "$base/v1/deliveries", ['Content-Type: application/json', 'Authorization: Bearer ' . $tok['access_token']], json_encode($payload));
  if ($code >= 300 || empty($d['deliveryID'])) return ['ok' => false, 'msg' => 'Grab বুকিং হয়নি: ' . mb_substr((string)$raw, 0, 200)];
  return ['ok' => true, 'ref' => $d['deliveryID'], 'tracking_url' => $d['trackingURL'] ?? '', 'fee' => $d['quote']['amount'] ?? null];
}

// ---- নিজস্ব/অন্য কুরিয়ার: ওয়েবহুকে অর্ডার পাঠানো ----
function custom_book($c, $o, $r) {
  if (empty($c['webhook_url'])) return ['ok' => false, 'manual' => true, 'msg' => 'ওয়েবহুক URL দেওয়া নেই।'];
  $body = json_encode(['order' => $o['code'], 'pickup' => ['name' => $r['name'], 'phone' => $r['phone'], 'address' => $r['address'], 'lat' => $r['lat'], 'lng' => $r['lng']],
    'dropoff' => ['name' => $o['customer_name'], 'phone' => $o['phone'], 'address' => $o['address'], 'lat' => $o['lat'], 'lng' => $o['lng']],
    'cod_amount' => $o['payment_method'] === 'cod' ? (float)$o['total'] : 0], JSON_UNESCAPED_UNICODE);
  [$code, $d, $raw] = http_json('POST', $c['webhook_url'], ['Content-Type: application/json', 'X-Signature: ' . hash_hmac('sha256', $body, (string)$c['secret'])], $body);
  if ($code >= 300) return ['ok' => false, 'msg' => "কুরিয়ার ওয়েবহুক উত্তর দেয়নি ($code)"];
  return ['ok' => true, 'ref' => $d['ref'] ?? ('WH-' . $o['code']), 'tracking_url' => $d['tracking_url'] ?? ''];
}
