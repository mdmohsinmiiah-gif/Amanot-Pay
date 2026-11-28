<?php
// এই ফাইলটা কপি করে config.php নাম দিন, তারপর নিজের তথ্য বসান।
// config.php কখনো GitHub-এ তুলবেন না (.gitignore-এ বাদ দেওয়া আছে)।
return [
  // Hostinger hPanel > Databases থেকে পাওয়া তথ্য
  'db_dsn'  => 'mysql:host=localhost;dbname=u000000000_amanatpay;charset=utf8mb4',
  'db_user' => 'u000000000_amanat',
  'db_pass' => 'এখানে-ডাটাবেসের-পাসওয়ার্ড',

  // ডেমো মোড: true থাকলে OTP কোড স্ক্রিনে দেখায় (SMS লাগে না),
  // "কুরিয়ার ডেলিভার্ড" আর "২৪ ঘণ্টা এগিয়ে দিন" বোতাম চালু থাকে,
  // আর পেমেন্ট শুধু ডেমো গেটওয়েতে হয় (আসল টাকা নয়)।
  'demo_mode' => true,

  // অ্যাডমিন: এই নম্বরগুলো + নিচের পাসওয়ার্ড দিয়ে অ্যাডমিন লগইন
  'admin_phones' => ['01700000000'],
  // পাসওয়ার্ডের hash বানাতে: php -r "echo password_hash('আপনার-পাসওয়ার্ড', PASSWORD_DEFAULT);"
  'admin_password_hash' => '',

  // কুরিয়ার ওয়েবহুক আর ক্রন চালানোর গোপন key (লম্বা এলোমেলো লেখা দিন)
  'webhook_secret' => 'এখানে-লম্বা-এলোমেলো-লেখা',

  'fee_rate' => 0.025,   // ২.৫%
  'fee_min'  => 20,      // সর্বনিম্ন ৳২০
  'hold_hours' => 24,    // ডেলিভারির পর ক্রেতার নিশ্চিত করার সময়

  // আসল গেটওয়ে যুক্ত হলে 'demo' বদলে 'sslcommerz' ইত্যাদি (gateway.php দেখুন)
  'gateway' => 'demo',
];
