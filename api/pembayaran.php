<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
header('Content-Type: application/json; charset=utf-8');
wajib_login();

$user = current_user();
$role = (string)($user['role'] ?? '');
// Pembayaran utama dilakukan saat pesanan dibuat. Endpoint ini dipakai
// untuk melunasi pesanan yang masih berstatus "belum" (mis. pesanan lama
// atau pembayaran susulan yang diizinkan Owner).
if ($_SERVER['REQUEST_METHOD'] !== 'POST' || !in_array($role, ['kasir', 'owner'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Akses khusus kasir atau Owner.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    http_response_code(419);
    echo json_encode(['success' => false, 'message' => 'Sesi formulir kedaluwarsa.'], JSON_UNESCAPED_UNICODE);
    exit;
}
$orderId = (int)($_POST['order_id'] ?? 0);
$method = in_array($_POST['metode'] ?? '', ['tunai', 'qris', 'transfer'], true) ? (string)$_POST['metode'] : 'tunai';
$paid = (float)($_POST['jumlah_bayar'] ?? 0);
if ($orderId < 1 || $paid < 0) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Data pembayaran tidak valid.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
if (!database_ready($pdo)) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Database belum tersedia. Periksa koneksi MySQL terlebih dahulu.'], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $pdo->beginTransaction();
    $statement = $pdo->prepare('SELECT * FROM pesanan WHERE id = ? FOR UPDATE');
    $statement->execute([$orderId]);
    $order = $statement->fetch();
    if (!$order) {
        throw new RuntimeException('Pesanan tidak ditemukan.');
    }
    if ((string)$order['status'] === 'Dibatalkan') {
        throw new RuntimeException('Pesanan sudah dibatalkan dan tidak dapat dibayar.');
    }
    if ((string)($order['status_bayar'] ?? 'belum') === 'lunas') {
        throw new RuntimeException('Pesanan ini sudah lunas.');
    }
    $total = (float)$order['total'];
    if ($method === 'tunai') {
        if ($paid < $total) {
            throw new RuntimeException('Uang tunai yang diterima kurang dari total pesanan.');
        }
    } else {
        $paid = $total;
    }
    $kembalian = max(0, $paid - $total);

    $struk = next_nomor_struk($pdo);
    $shiftId = shift_ensure($pdo, (int)$user['id']);
    $payment = $pdo->prepare('INSERT INTO pembayaran (pesanan_id, kasir_id, shift_id, nomor_struk, metode, jumlah_bayar, kembalian) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $payment->execute([$orderId, (int)$user['id'], $shiftId, $struk, $method, $paid, $kembalian]);
    shift_sync($pdo, $shiftId);
    $pdo->prepare('UPDATE pesanan SET status_bayar = "lunas" WHERE id = ?')->execute([$orderId]);
    catat_aktivitas($pdo, $orderId, (int)$user['id'], 'Pelunasan', (string)$order['status_bayar'], 'lunas', strtoupper($method) . ' ' . money($paid));
    $pdo->commit();
    echo json_encode([
        'success' => true,
        'message' => 'Pembayaran berhasil dikonfirmasi.',
        'redirect' => url('kasir/struk.php?id=' . $orderId),
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => pesan_exception($exception, 'Pembayaran gagal diproses.')], JSON_UNESCAPED_UNICODE);
}
