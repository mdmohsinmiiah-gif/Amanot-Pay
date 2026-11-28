<?php
// পরিবেশ ভেরিয়েবল থেকে config.php তৈরি (পাসওয়ার্ড কোডে লেখা থাকে না)
$e = fn($k, $d = '') => getenv($k) !== false ? getenv($k) : $d;
$cfg = [
  'db_dsn' => 'mysql:host=' . $e('DB_HOST', 'db') . ';dbname=' . $e('DB_NAME', 'amanatpay') . ';charset=utf8mb4',
  'db_user' => $e('DB_USER', 'amanatpay'),
  'db_pass' => $e('DB_PASS'),
  'demo_mode' => $e('DEMO_MODE', '1') === '1',
  'admin_phones' => array_values(array_filter(array_map('trim', explode(',', $e('ADMIN_PHONE'))))),
  'admin_password_hash' => $e('ADMIN_PASSWORD') !== '' ? password_hash($e('ADMIN_PASSWORD'), PASSWORD_DEFAULT) : '',
  'webhook_secret' => $e('WEBHOOK_SECRET'),
  'fee_rate' => (float)$e('FEE_RATE', '0.025'),
  'fee_min' => (int)$e('FEE_MIN', '20'),
  'hold_hours' => (int)$e('HOLD_HOURS', '24'),
  'gateway' => $e('GATEWAY', 'demo'),
];
echo "<?php\nreturn " . var_export($cfg, true) . ";\n";
