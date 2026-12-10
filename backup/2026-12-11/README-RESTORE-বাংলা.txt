OLB ওয়েবসাইট ফেরত আনার নিয়ম
================================

ক) যেকোনো সাধারণ হোস্টিংয়ে (cPanel / Hostinger Web Hosting, PHP 8+)
  1. site/ ফোল্ডারের সব ফাইল public_html-এ আপলোড করুন (.htaccess লুকানো ফাইলসহ)।
  2. live-data/data/ ফোল্ডারের ফাইলগুলো public_html/data/-এ বসান (আগের ফাইল প্রতিস্থাপন করুন)।
  3. live-data/admin/ ফোল্ডারের ফাইলগুলো (content-all.json ও লুকানো .seeded-* ফাইল) public_html/admin/-এ বসান।
  4. data/, uploads/, admin/ ফোল্ডারে ওয়েব সার্ভারকে লেখার অনুমতি দিন (সাধারণত 755)।
  5. https://আপনারডোমেইন/admin/ খুলে নতুন অ্যাডমিন অ্যাকাউন্ট তৈরি করুন।
     (সার্ভারে OLB_SETUP_CODE সেট করা থাকলে সেই কোড লাগবে; না থাকলে কোড ছাড়াই অ্যাকাউন্ট খুলবে —
      তাই ফাইল আপলোডের পরপরই অ্যাকাউন্ট তৈরি করুন।)

খ) বর্তমান Hostinger VPS-এ (Docker)
  - কোড GitHub থেকে আসে: mdmohsinmiiah-gif/Amanot-Pay, branch olb-website।
  - Docker প্রজেক্ট "olbbd": deploy/olbbd.yaml (Hostinger Docker Manager-এ GitHub raw লিংক দিয়ে তৈরি)।
    পরিবেশ ভেরিয়েবল: OLB_SETUP_CODE=<আপনার গোপন কোড>
  - ডেটা থাকে Docker volume "olbbd_www"-এ। ডেটা ফেরত আনতে live-data/ এর ফাইলগুলো ওই volume-এর
    data/ ও admin/ ফোল্ডারে কপি করুন।
  - ডোমেইন: Namecheap-এ olbbd.com ও www → A রেকর্ড 187.124.140.120।
  - গেটওয়ে: deploy/caddy-gateway-olbbd.txt-এর ব্লকটি "halotimor" প্রজেক্টের Caddyfile-এ থাকতে হবে।
