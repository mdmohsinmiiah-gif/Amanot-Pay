<?php
// ডাটাবেস চালু হওয়া পর্যন্ত অপেক্ষা করে টেবিল বানায়; প্রথমবার নমুনা ডেটা দেয়
$root = $argv[1] ?? '/var/www/html';
require "$root/api/lib.php";
for ($i = 0; $i < 60; $i++) {
  try { db(); break; } catch (Throwable $t) { if ($i === 59) { fwrite(STDERR, "DB unreachable\n"); exit(1); } sleep(3); }
}
migrate();
echo "schema ok\n";
if (cfg('demo_seed') && cfg('demo_password_hash')) { require __DIR__ . '/seed.php'; }
