<?php
/* One-time product seed, run by the server at start-up (CLI only). Adds the starter products once;
   after that the marker file stops it, so admin edits and deletions are never undone. */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$dir = __DIR__; $root = dirname(__DIR__);
$marker = "$dir/.seeded-products-v1"; $markerA = "$dir/.seeded-advisors-v1";
if (is_file($marker) && is_file($markerA)) { echo "seed: already done\n"; exit; }
$seed = is_file($marker) ? [] : (json_decode((string)@file_get_contents("$dir/_seed-products.json"), true) ?: []);
$seedA = is_file($markerA) ? [] : (json_decode((string)@file_get_contents("$dir/_seed-advisors.json"), true) ?: []);
$allF = "$dir/content-all.json";
$all = json_decode((string)@file_get_contents($allF), true) ?: [];
$all += ['items' => [], 'advisors' => [], 'products' => []];
$have = array_column($all['products'], 'id'); $n = 0;
foreach ($seed as $p) if (!in_array($p['id'], $have, true)) { $all['products'][] = $p; $n++; }
$haveA = array_column($all['advisors'], 'id'); $na = 0;
foreach ($seedA as $a) if (!in_array($a['id'], $haveA, true)) { $all['advisors'][] = $a; $na++; }
$w = fn($f, $d) => file_put_contents($f, json_encode($d, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
$w($allF, $all);
$items = array_values(array_filter($all['items'], fn($i) => !empty($i['published'])));
usort($items, fn($a, $b) => strcmp($b['date'] ?? '', $a['date'] ?? ''));
$adv = array_values(array_filter($all['advisors'], fn($a) => !empty($a['published'])));
usort($adv, fn($a, $b) => ($a['order'] ?? 99) <=> ($b['order'] ?? 99));
$prods = array_values(array_filter($all['products'], fn($p) => !empty($p['published'])));
usort($prods, fn($a, $b) => (($b['featured'] ?? false) <=> ($a['featured'] ?? false)) ?: (($a['order'] ?? 99) <=> ($b['order'] ?? 99)));
$slides = array_values(array_filter($all['slides'] ?? [], fn($x) => !empty($x['published'])));
usort($slides, fn($a, $b) => ($a['order'] ?? 5) <=> ($b['order'] ?? 5));
$w("$root/data/content.json", ['updated' => date('c'), 'items' => $items, 'advisors' => $adv, 'products' => $prods, 'slides' => $slides]);
touch($marker); touch($markerA);
echo "seed: added $n products, $na advisors\n";
