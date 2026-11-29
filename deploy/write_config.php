<?php
// পরিবেশ ভেরিয়েবল থেকে config.php তৈরি (পাসওয়ার্ড কোডে লেখা থাকে না)
$e = fn($k, $d = '') => getenv($k) !== false ? getenv($k) : $d;
$cfg = [
  'db_dsn' => 'mysql:host=' . $e('DB_HOST', 'db') . ';dbname=' . $e('DB_NAME', 'dhakakitchen') . ';charset=utf8mb4',
  'db_user' => $e('DB_USER', 'dhakakitchen'),
  'db_pass' => $e('DB_PASS'),
  'admin_phone' => $e('ADMIN_PHONE'),
  'admin_password_hash' => $e('ADMIN_PASSWORD') !== '' ? password_hash($e('ADMIN_PASSWORD'), PASSWORD_DEFAULT) : '',
  'demo_password_hash' => $e('DEMO_PASSWORD') !== '' ? password_hash($e('DEMO_PASSWORD'), PASSWORD_DEFAULT) : '',
  'admin_reset' => $e('ADMIN_RESET', '0') === '1',
  'demo_seed' => $e('DEMO_SEED', '1') === '1',
];
echo "<?php\nreturn " . var_export($cfg, true) . ";\n";
