<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');
wajib_login();
$role = (string)(current_user()['role'] ?? '');
if (!in_array($role, ['pelayan', 'owner'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses khusus pelayan.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$orders = data_orders(db(), ['statuses' => ['Siap Saji', 'Diantar'], 'limit' => 100]);
usort($orders, static fn(array $a, array $b): int => strcmp((string)$a['created_at'], (string)$b['created_at']));
$tables = data_tables(db());

// Tanda tangan ringan dipakai halaman pelayan untuk mendeteksi perubahan
// tanpa memuat ulang seluruh HTML setiap beberapa detik.
$parts = [];
foreach ($orders as $order) {
    $parts[] = 'o' . (int)$order['id'] . ':' . (string)($order['status'] ?? '');
}
foreach ($tables as $table) {
    $parts[] = 't' . (int)$table['id'] . ':' . (string)($table['status'] ?? '') . ':' . (int)($table['order_id'] ?? 0) . ':' . (string)($table['order_status'] ?? '');
}
sort($parts);

$payload = [];
foreach ($orders as $order) {
    $payload[] = [
        'id' => (int)$order['id'],
        'kode' => (string)($order['kode_pesanan'] ?? ''),
        'status' => (string)($order['status'] ?? ''),
        'meja' => (string)($order['meja'] ?? ''),
    ];
}

echo json_encode([
    'success' => true,
    'signature' => md5(implode('|', $parts)),
    'orders' => $payload,
    'siap' => count(array_filter($orders, static fn(array $o): bool => ($o['status'] ?? '') === 'Siap Saji')),
    'diantar' => count(array_filter($orders, static fn(array $o): bool => ($o['status'] ?? '') === 'Diantar')),
    'meja_tersedia' => count(array_filter($tables, static fn(array $t): bool => ($t['status'] ?? '') === 'tersedia')),
    'meja_terisi' => count(array_filter($tables, static fn(array $t): bool => ($t['status'] ?? '') === 'terisi')),
    'time' => date('H:i:s'),
], JSON_UNESCAPED_UNICODE);
