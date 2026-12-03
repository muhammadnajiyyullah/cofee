<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
header('Content-Type: application/json; charset=utf-8');
wajib_login();
if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['success' => false, 'message' => 'Metode tidak diizinkan.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if (!verify_csrf($_POST['csrf_token'] ?? null)) {
    http_response_code(419);
    echo json_encode(['success' => false, 'message' => 'Sesi formulir kedaluwarsa.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
$role = (string)($user['role'] ?? '');
$orderId = (int)($_POST['order_id'] ?? 0);
$newStatus = trim((string)($_POST['status'] ?? ''));
$keterangan = trim((string)($_POST['keterangan'] ?? ''));

if (!in_array($role, ['owner', 'kasir', 'pelayan', 'dapur'], true) || $orderId < 1) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Anda tidak berwenang mengubah status ini.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Alur layanan setelah pembayaran dilakukan di kasir:
 *   Dapur   : Baru -> Diproses -> Siap Saji
 *   Pelayan : Siap Saji -> Diantar -> Selesai
 *   Kasir   : pesanan aktif -> Dibatalkan (pengembalian dana dicatat manual)
 * Owner dapat menjalankan seluruh tahap.
 */
$transisi = [
    'Baru' => ['Diproses', 'Dibatalkan'],
    'Diproses' => ['Siap Saji', 'Dibatalkan'],
    'Siap Saji' => ['Diantar', 'Dibatalkan'],
    'Diantar' => ['Selesai', 'Dibatalkan'],
    'Selesai' => [],
    'Dibatalkan' => [],
];
$boleh = [
    'Diproses' => ['dapur'],
    'Siap Saji' => ['dapur'],
    'Diantar' => ['pelayan'],
    'Selesai' => ['pelayan'],
    'Dibatalkan' => ['kasir'],
];
$pesanSukses = [
    'Diproses' => 'Pesanan mulai diproses dapur.',
    'Siap Saji' => 'Pesanan siap diantar pelayan.',
    'Diantar' => 'Pesanan sedang diantar ke meja.',
    'Selesai' => 'Pesanan selesai dan meja kembali tersedia.',
    'Dibatalkan' => 'Pesanan dibatalkan, stok dikembalikan, dan meja dilepas.',
];

if (!array_key_exists($newStatus, $boleh)) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Status baru tidak valid.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($role !== 'owner' && !in_array($role, $boleh[$newStatus], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Tahap ini hanya untuk: ' . implode('/', $boleh[$newStatus]) . '.'], JSON_UNESCAPED_UNICODE);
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
    $statement = $pdo->prepare('SELECT p.*, u.nama AS pelayan FROM pesanan p JOIN users u ON u.id = p.pelayan_id WHERE p.id = ? FOR UPDATE');
    $statement->execute([$orderId]);
    $order = $statement->fetch();
    if (!$order) {
        throw new RuntimeException('Pesanan tidak ditemukan.');
    }
    $oldStatus = (string)$order['status'];
    if (!in_array($newStatus, $transisi[$oldStatus] ?? [], true)) {
        throw new RuntimeException('Status ' . status_label($oldStatus) . ' tidak dapat diubah menjadi ' . status_label($newStatus) . '.');
    }

    if ($newStatus === 'Dibatalkan') {
        // Kembalikan stok, lepas meja, dan tandai seluruh item batal.
        // Karena pembayaran dilakukan di awal, dana yang sudah masuk dicatat
        // sebagai refund penuh agar laporan dan shift tetap seimbang.
        $items = $pdo->prepare('SELECT menu_id, qty FROM detail_pesanan WHERE pesanan_id = ?');
        $items->execute([$orderId]);
        $restore = $pdo->prepare('UPDATE menu SET stok = stok + ? WHERE id = ?');
        foreach ($items->fetchAll() as $item) {
            $restore->execute([(int)$item['qty'], (int)$item['menu_id']]);
        }

        $sudahBayar = (string)($order['status_bayar'] ?? '') === 'lunas';
        $catatanBatal = $keterangan !== ''
            ? $keterangan
            : 'Dibatalkan oleh ' . ($user['name'] ?? 'pengguna');

        $pembayaran = $pdo->prepare('SELECT * FROM pembayaran WHERE pesanan_id = ? ORDER BY id DESC LIMIT 1 FOR UPDATE');
        $pembayaran->execute([$orderId]);
        $payment = $pembayaran->fetch();
        $shiftId = $payment ? (int)($payment['shift_id'] ?? 0) : 0;

        if ($sudahBayar && $payment) {
            // Yang dikembalikan adalah uang yang benar-benar diterima
            // (jumlah bayar dikurangi kembalian), bukan seluruh uang yang
            // diserahkan pelanggan.
            $dibayarBersih = max(0, (float)$payment['jumlah_bayar'] - (float)($payment['kembalian'] ?? 0));
            $refundNominal = max(0, min($dibayarBersih, (float)$order['total']) - (float)($payment['refund_nominal'] ?? 0));
            if ($refundNominal > 0) {
                $pdo->prepare('UPDATE pembayaran SET refund_nominal = ?, refunded_at = NOW(), refund_by = ?, refund_alasan = ? WHERE id = ?')
                    ->execute([$refundNominal, (int)$user['id'], substr($catatanBatal, 0, 255), (int)$payment['id']]);
                $catatanBatal .= ' - refund ' . money($refundNominal) . ' dicatat';
            }
            $pdo->prepare("UPDATE pesanan SET status_bayar = 'refund' WHERE id = ?")->execute([$orderId]);
        }

        $pdo->prepare('UPDATE pesanan SET status = "Dibatalkan" WHERE id = ?')->execute([$orderId]);
        $pdo->prepare('UPDATE detail_pesanan SET status_item = "Dibatalkan" WHERE pesanan_id = ?')->execute([$orderId]);
        if (!empty($order['meja_id'])) {
            $pdo->prepare('UPDATE meja SET status = "tersedia", updated_at = NOW() WHERE id = ?')->execute([(int)$order['meja_id']]);
        }
        if ($shiftId > 0) {
            shift_sync($pdo, $shiftId);
        }
        catat_aktivitas($pdo, $orderId, (int)$user['id'], 'Batalkan pesanan', $oldStatus, 'Dibatalkan', $catatanBatal);
        $pdo->commit();
        echo json_encode([
            'success' => true,
            'message' => $pesanSukses['Dibatalkan'],
            'status' => 'Dibatalkan',
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    if ($newStatus === 'Siap Saji') {
        // Pastikan seluruh item kafe sudah ada di dapur; item UMKM memang
        // sudah siap sejak pesanan dibuat.
        $notReady = $pdo->prepare("SELECT COUNT(*) FROM detail_pesanan d JOIN menu m ON m.id = d.menu_id
                                    WHERE d.pesanan_id = ? AND m.tipe = 'cafe' AND d.status_item NOT IN ('Diproses', 'Baru', 'Siap Saji')");
        $notReady->execute([$orderId]);
        if ((int)$notReady->fetchColumn() > 0) {
            throw new RuntimeException('Masih ada item yang belum diproses dapur.');
        }
    }

    $pdo->prepare('UPDATE pesanan SET status = ? WHERE id = ?')->execute([$newStatus, $orderId]);
    // Item UMKM selalu siap; item cafe mengikuti tahap yang sedang berjalan.
    $pdo->prepare("UPDATE detail_pesanan d JOIN menu m ON m.id = d.menu_id
                    SET d.status_item = ? WHERE d.pesanan_id = ? AND m.tipe <> 'umkm'")->execute([$newStatus, $orderId]);

    if ($newStatus === 'Selesai' && !empty($order['meja_id'])) {
        $pdo->prepare('UPDATE meja SET status = "tersedia", updated_at = NOW() WHERE id = ?')->execute([(int)$order['meja_id']]);
    }

    catat_aktivitas($pdo, $orderId, (int)$user['id'], 'Ubah status', $oldStatus, $newStatus, $keterangan !== '' ? $keterangan : $pesanSukses[$newStatus]);
    $pdo->commit();
    echo json_encode([
        'success' => true,
        'message' => $pesanSukses[$newStatus],
        'status' => $newStatus,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    if ($pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => pesan_exception($exception, 'Status gagal diperbarui.')], JSON_UNESCAPED_UNICODE);
}
