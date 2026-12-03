<?php
declare(strict_types=1);

require_once __DIR__ . '/config/app.php';

header('Content-Type: application/manifest+json; charset=utf-8');

$nama = cafe_nama();
$short = function_exists('mb_substr') ? mb_substr($nama, 0, 18) : substr($nama, 0, 18);

$manifest = [
    'name' => $nama . ' — Operasional Cafe',
    'short_name' => $short,
    'description' => 'Kasir, dapur, pelayan, laporan, dan kemitraan UMKM ' . $nama . ' dalam satu aplikasi.',
    'lang' => 'id',
    'dir' => 'ltr',
    'start_url' => url('index.php'),
    'scope' => app_base_url(),
    'display' => 'standalone',
    'orientation' => 'portrait-primary',
    'background_color' => '#f6f1e7',
    'theme_color' => '#202a25',
    'categories' => ['business', 'food', 'productivity'],
    'icons' => [
        ['src' => url('assets/img/icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => url('assets/img/icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
        ['src' => url('assets/img/icon-maskable-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ['src' => url('assets/img/favicon.svg'), 'sizes' => 'any', 'type' => 'image/svg+xml'],
    ],
];

$logo = cafe_logo();
if ($logo !== '') {
    $types = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $extension = strtolower((string)pathinfo($logo, PATHINFO_EXTENSION));
    $manifest['icons'][] = [
        'src' => url($logo),
        'sizes' => 'any',
        'type' => $types[$extension] ?? 'image/png',
        'purpose' => 'any',
    ];
}

echo json_encode($manifest, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
