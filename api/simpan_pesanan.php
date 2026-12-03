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
    echo json_encode(['success' => false, 'message' => 'Sesi formulir kedaluwarsa. Muat ulang halaman.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$user = current_user();
$role = (string)($user['role'] ?? '');
// Owner memegang kendali penuh dan dapat mengambil alih meja kasir.
if (!in_array($role, ['kasir', 'owner'], true)) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Pesanan baru dibuat oleh kasir atau Owner.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$rawItems = json_decode((string)($_POST['items'] ?? '[]'), true);
$items = is_array($rawItems) ? $rawItems : [];
$tipePesanan = ($_POST['tipe_pesanan'] ?? 'dine_in') === 'takeaway' ? 'takeaway' : 'dine_in';
$mejaId = (int)($_POST['meja_id'] ?? 0);
$catatan = trim((string)($_POST['catatan'] ?? ''));
$namaPelanggan = sanitize_pelanggan($_POST['nama_pelanggan'] ?? '');
$metode = in_array($_POST['metode'] ?? '', ['tunai', 'qris', 'transfer'], true) ? (string)$_POST['metode'] : 'tunai';
$jumlahBayar = (float)($_POST['jumlah_bayar'] ?? 0);
$diskonPersen = (float)($_POST['diskon_persen'] ?? 0);

if (!$items) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Keranjang masih kosong.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($namaPelanggan === '') {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Isi nama pelanggan terlebih dahulu.'], JSON_UNESCAPED_UNICODE);
    exit;
}
if ($tipePesanan === 'dine_in' && $mejaId < 1) {
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => 'Pilih meja sebelum menyimpan pesanan.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
if (!database_ready($pdo)) {
    http_response_code(503);
    echo json_encode(['success' => false, 'message' => 'Database belum tersedia. Periksa koneksi MySQL terlebih dahulu.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$logNote = $catatan;
if ($namaPelanggan !== '') {
    $logNote = $logNote !== '' ? 'Pelanggan: ' . $namaPelanggan . ' - ' . $logNote : 'Pelanggan: ' . $namaPelanggan;
}

$settings = cafe_settings($pdo);
$pajakPersen = (float)($settings['pajak_persen'] ?? 0);
$servicePersen = (float)($settings['service_persen'] ?? 0);
$diskonMaks = (float)($settings['diskon_maks_persen'] ?? 100);
$diskonPersen = min(max(0, $diskonPersen), max(0, $diskonMaks));

$transaction = false;
try {
    $pdo->beginTransaction();
    $transaction = true;

    if ($tipePesanan === 'dine_in') {
        $tableStatement = $pdo->prepare('SELECT id FROM meja WHERE id = ? AND status = "tersedia" FOR UPDATE');
        $tableStatement->execute([$mejaId]);
        if (!$tableStatement->fetch()) {
            throw new RuntimeException('Meja sudah terisi. Pilih meja lain.');
        }
    }

    // Gabungkan kuantitas per menu lebih dulu. Tanpa ini, dua baris dengan
    // menu yang sama masing-masing lolos validasi stok lalu stok bisa minus.
    $qtyByMenu = [];
    foreach ($items as $raw) {
        $menuId = (int)($raw['menu_id'] ?? 0);
        $qty = max(1, min(99, (int)($raw['qty'] ?? 1)));
        if ($menuId < 1) {
            throw new RuntimeException('Item pesanan tidak valid.');
        }
        $qtyByMenu[$menuId] = ($qtyByMenu[$menuId] ?? 0) + $qty;
    }
    ksort($qtyByMenu);

    $menuStatement = $pdo->prepare('SELECT id, kode, nama, harga, stok, tipe FROM menu WHERE id = ? AND is_tersedia = 1 FOR UPDATE');
    $menuById = [];
    $subtotal = 0.0;
    $hasCafeItem = false;
    foreach ($qtyByMenu as $menuId => $qty) {
        $menuStatement->execute([$menuId]);
        $menu = $menuStatement->fetch();
        if (!$menu) {
            throw new RuntimeException('Salah satu menu sudah tidak tersedia.');
        }
        if ((int)$menu['stok'] < $qty) {
            throw new RuntimeException('Stok ' . $menu['nama'] . ' tidak mencukupi (tersedia ' . (int)$menu['stok'] . ' pcs).');
        }
        $menuById[$menuId] = $menu;
        $subtotal += (float)$menu['harga'] * $qty;
        $hasCafeItem = $hasCafeItem || $menu['tipe'] === 'cafe';
    }

    // Baris detail tetap mengikuti input kasir agar catatan per item tidak
    // hilang, tetapi stok dipotong sekali berdasarkan total kuantitas.
    $validItems = [];
    foreach ($items as $raw) {
        $menuId = (int)($raw['menu_id'] ?? 0);
        if (!isset($menuById[$menuId])) {
            throw new RuntimeException('Salah satu menu sudah tidak tersedia.');
        }
        $qty = max(1, min(99, (int)($raw['qty'] ?? 1)));
        $validItems[] = [
            'menu' => $menuById[$menuId],
            'qty' => $qty,
            'subtotal' => (float)$menuById[$menuId]['harga'] * $qty,
            'note' => trim((string)($raw['catatan_item'] ?? '')),
        ];
    }

    if ($subtotal <= 0) {
        throw new RuntimeException('Total pesanan tidak valid.');
    }

    $biaya = hitung_biaya($subtotal, $diskonPersen, $pajakPersen, $servicePersen);
    $total = (float)$biaya['total'];
    if ($total <= 0) {
        throw new RuntimeException('Total pesanan tidak valid.');
    }
    if ($metode === 'tunai') {
        if ($jumlahBayar <= 0) {
            throw new RuntimeException('Masukkan jumlah uang tunai yang diterima.');
        }
        if ($jumlahBayar < $total) {
            throw new RuntimeException('Uang tunai yang diterima kurang dari total pesanan.');
        }
    } else {
        // QRIS/transfer dibayar tepat sebesar total.
        $jumlahBayar = $total;
    }
    $kembalian = max(0, $jumlahBayar - $total);

    $code = next_kode_pesanan($pdo);
    // Item UMKM sudah siap saji. Bila seluruh item UMKM, pesanan langsung
    // siap diantar tanpa melewati dapur.
    $status = $hasCafeItem ? 'Baru' : 'Siap Saji';
    $statement = $pdo->prepare('INSERT INTO pesanan (kode_pesanan, meja_id, tipe_pesanan, pelayan_id, nama_pelanggan, status, status_bayar, subtotal, diskon_persen, diskon_nominal, pajak_persen, pajak_nominal, service_persen, service_nominal, total, catatan)
                                VALUES (?, ?, ?, ?, ?, ?, "lunas", ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $statement->execute([
        $code,
        $tipePesanan === 'dine_in' ? $mejaId : null,
        $tipePesanan,
        (int)$user['id'],
        $namaPelanggan !== '' ? $namaPelanggan : null,
        $status,
        $biaya['subtotal'],
        $biaya['diskon_persen'],
        $biaya['diskon_nominal'],
        $biaya['pajak_persen'],
        $biaya['pajak_nominal'],
        $biaya['service_persen'],
        $biaya['service_nominal'],
        $total,
        $catatan !== '' ? $catatan : null,
    ]);
    $orderId = (int)$pdo->lastInsertId();

    $detail = $pdo->prepare('INSERT INTO detail_pesanan (pesanan_id, menu_id, qty, harga_satuan, subtotal, catatan_item, status_item) VALUES (?, ?, ?, ?, ?, ?, ?)');
    foreach ($validItems as $item) {
        $detail->execute([
            $orderId,
            $item['menu']['id'],
            $item['qty'],
            $item['menu']['harga'],
            $item['subtotal'],
            $item['note'] !== '' ? $item['note'] : null,
            $item['menu']['tipe'] === 'umkm' ? 'Siap Saji' : 'Baru',
        ]);
    }
    $updateStock = $pdo->prepare('UPDATE menu SET stok = stok - ? WHERE id = ? AND stok >= ?');
    foreach ($qtyByMenu as $menuId => $qty) {
        $updateStock->execute([$qty, $menuId, $qty]);
        if ($updateStock->rowCount() < 1) {
            throw new RuntimeException('Stok ' . $menuById[$menuId]['nama'] . ' berubah saat transaksi. Coba lagi.');
        }
    }

    // Catat pembayaran di kasir pada saat pesanan dibuat.
    $struk = next_nomor_struk($pdo);
    $shiftId = shift_ensure($pdo, (int)$user['id']);
    $payment = $pdo->prepare('INSERT INTO pembayaran (pesanan_id, kasir_id, shift_id, nomor_struk, metode, jumlah_bayar, kembalian) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $payment->execute([$orderId, (int)$user['id'], $shiftId, $struk, $metode, $jumlahBayar, $kembalian]);
    shift_sync($pdo, $shiftId);

    if ($tipePesanan === 'dine_in') {
        $tableUpdate = $pdo->prepare('UPDATE meja SET status = "terisi", updated_at = NOW() WHERE id = ?');
        $tableUpdate->execute([$mejaId]);
    }

    catat_aktivitas($pdo, $orderId, (int)$user['id'], 'Pesan & bayar', '-', $status, trim($logNote . ' - ' . strtoupper($metode) . ' ' . money($jumlahBayar)));
    $pdo->commit();
    $transaction = false;

    echo json_encode([
        'success' => true,
        'message' => 'Pesanan dibayar dan dikirim ke dapur.',
        'redirect' => url('kasir/struk.php?id=' . $orderId),
        'order_id' => $orderId,
        'kode' => $code,
        'struk' => $struk,
    ], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    if ($transaction && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    http_response_code(422);
    echo json_encode(['success' => false, 'message' => pesan_exception($exception, 'Pesanan gagal disimpan. Silakan coba lagi.')], JSON_UNESCAPED_UNICODE);
}
