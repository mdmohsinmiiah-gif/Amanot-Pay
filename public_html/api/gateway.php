<?php
// পেমেন্ট গেটওয়ে অ্যাডাপ্টার।
// আসল গেটওয়ের সাথে এসক্রো চুক্তি হলে শুধু এই ফাইলের তিনটা ফাংশন বদলাতে হবে।
// গেটওয়ের key/password এখানে নয়, config.php-তে রাখুন।

function gateway_label(): string {
  global $CFG;
  return ['demo' => 'ডেমো গেটওয়ে', 'sslcommerz' => 'SSLCommerz', 'bkash' => 'bKash', 'shurjopay' => 'shurjoPay', 'aamarpay' => 'aamarPay'][$CFG['gateway']] ?? 'ডেমো গেটওয়ে';
}

// ক্রেতার টাকা এসক্রোতে আটকে রাখা। ফেরত দেয় ['txn' => লেনদেন নম্বর]
function gateway_pay(array $order, string $method): array {
  global $CFG;
  if ($CFG['gateway'] === 'demo') return ['txn' => 'DEMO-' . strtoupper(bin2hex(random_bytes(4)))];
  // উদাহরণ (SSLCommerz): এখানে সেশন API ডেকে ক্রেতাকে গেটওয়ের পাতায় পাঠাতে হবে,
  // আর IPN/validation আসার পর অর্ডার 'held' করতে হবে। চুক্তির পর তাদের ডকুমেন্টেশন অনুযায়ী লিখুন।
  fail('আসল গেটওয়ে এখনো যুক্ত হয়নি', 501);
}

// বিক্রেতাকে (দাম − ফি) আর আমানত পে-কে ফি পাঠানোর নির্দেশ (split settlement)
function gateway_release(array $order, int $fee): void {
  global $CFG;
  if ($CFG['gateway'] === 'demo') return;
  fail('আসল গেটওয়ে এখনো যুক্ত হয়নি', 501);
}

// ক্রেতাকে পুরো টাকা ফেরত
function gateway_refund(array $order): void {
  global $CFG;
  if ($CFG['gateway'] === 'demo') return;
  fail('আসল গেটওয়ে এখনো যুক্ত হয়নি', 501);
}
