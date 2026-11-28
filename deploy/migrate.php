<?php
// ডাটাবেস চালু হওয়া পর্যন্ত অপেক্ষা করে টেবিল বানায় (আগে থাকলে কিছু বদলায় না)
$cfg = require '/var/www/html/api/config.php';
for ($i = 0; $i < 60; $i++) {
  try { $db = new PDO($cfg['db_dsn'], $cfg['db_user'], $cfg['db_pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); break; }
  catch (Throwable $t) { if ($i === 59) { fwrite(STDERR, "DB unreachable: " . $t->getMessage() . "\n"); exit(1); } sleep(3); }
}
$sql = file_get_contents('/opt/app/database/schema.sql');
foreach (array_filter(array_map('trim', preg_split('/;\s*\n/', preg_replace('/^--.*$/m', '', $sql)))) as $stmt) {
  try { $db->exec($stmt); } catch (Throwable $t) { if (stripos($t->getMessage(), 'Duplicate key name') === false) throw $t; }
}
echo "schema ok\n";
