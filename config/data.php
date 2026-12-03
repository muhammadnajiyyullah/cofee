<?php
declare(strict_types=1);

require_once __DIR__ . '/schema.php';

/**
 * Pastikan database benar-benar siap dipakai. Semua halaman bekerja dengan
 * data MySQL; tidak ada lagi cadangan data demo di session.
 */
function database_ready(?PDO $pdo): bool
{
    if (!$pdo) {
        return false;
    }
    try {
        $statement = $pdo->query("SHOW TABLES LIKE 'users'");
        if (!$statement->fetchColumn()) {
            return false;
        }
    } catch (Throwable $exception) {
        return false;
    }
    ensure_schema($pdo);
    return true;
}

function data_categories(?PDO $pdo): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    return db_all('SELECT id, nama FROM kategori ORDER BY nama', []);
}

/**
 * Membuat nomor urut harian yang bebas tabrakan, misalnya ORD-20260926-0004.
 *
 * Angka diambil dari sufiks terbesar yang sudah dipakai, bukan dari COUNT(*),
 * sehingga penghapusan pesanan lama tidak menyebabkan nomor terpakai ulang.
 */
function next_daily_code(PDO $pdo, string $table, string $column, string $prefix): string
{
    $statement = $pdo->prepare("SELECT `{$column}` FROM `{$table}` WHERE `{$column}` LIKE ?");
    $statement->execute([$prefix . '%']);
    $max = 0;
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $code) {
        $max = max($max, (int)substr((string)$code, strlen($prefix)));
    }
    return $prefix . str_pad((string)($max + 1), 4, '0', STR_PAD_LEFT);
}

function next_kode_pesanan(PDO $pdo): string
{
    return next_daily_code($pdo, 'pesanan', 'kode_pesanan', 'ORD-' . date('Ymd') . '-');
}

function next_nomor_struk(PDO $pdo): string
{
    return next_daily_code($pdo, 'pembayaran', 'nomor_struk', 'STR-' . date('Ymd') . '-');
}

function data_menus(?PDO $pdo, array $filters = []): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    $where = [];
    $params = [];
    if (empty($filters['include_inactive'])) {
        $where[] = 'm.is_tersedia = 1';
    }
    if (!empty($filters['category_id'])) {
        $where[] = 'm.kategori_id = :category_id';
        $params['category_id'] = (int)$filters['category_id'];
    }
    if (!empty($filters['search'])) {
        // Placeholder bernama tidak boleh diulang: PDO dengan emulate_prepares
        // mati hanya mengikat satu kemunculan per nama.
        $where[] = '(m.nama LIKE :search_nama OR m.kode LIKE :search_kode)';
        $params['search_nama'] = '%' . $filters['search'] . '%';
        $params['search_kode'] = '%' . $filters['search'] . '%';
    }
    if (!empty($filters['tipe'])) {
        $where[] = 'm.tipe = :tipe';
        $params['tipe'] = $filters['tipe'];
    }
    if (!empty($filters['mitra_id'])) {
        $where[] = 'm.mitra_id = :mitra_id';
        $params['mitra_id'] = (int)$filters['mitra_id'];
    }
    $sql = "SELECT m.*, k.nama AS kategori, p.nama_usaha AS mitra,
                   (SELECT COALESCE(SUM(d.qty), 0)
                      FROM detail_pesanan d
                      JOIN pesanan pes ON pes.id = d.pesanan_id
                     WHERE d.menu_id = m.id
                       AND pes.status_bayar = 'lunas'
                       AND pes.status <> 'Dibatalkan') AS terjual,
                   (SELECT COALESCE(SUM(d.subtotal), 0)
                      FROM detail_pesanan d
                      JOIN pesanan pes ON pes.id = d.pesanan_id
                     WHERE d.menu_id = m.id
                       AND pes.status_bayar = 'lunas'
                       AND pes.status <> 'Dibatalkan') AS penjualan
            FROM menu m
            LEFT JOIN kategori k ON k.id = m.kategori_id
            LEFT JOIN mitra_umkm p ON p.id = m.mitra_id";
    if ($where) {
        $sql .= ' WHERE ' . implode(' AND ', $where);
    }
    $sql .= ' ORDER BY m.tipe ASC, m.nama ASC';
    return db_all($sql, $params);
}

/**
 * Daftar meja beserta pesanan aktif (bila ada) agar pelayan tahu meja mana
 * yang masih terisi dan siapa pelanggannya.
 */
function data_tables(?PDO $pdo): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    $sql = "SELECT t.*, p.id AS order_id, p.kode_pesanan AS order_kode,
                   p.nama_pelanggan AS order_pelanggan, p.status AS order_status,
                   p.status_bayar AS order_status_bayar, p.total AS order_total
            FROM meja t
            LEFT JOIN (
                SELECT meja_id, MAX(id) AS active_order_id
                FROM pesanan
                WHERE meja_id IS NOT NULL AND status NOT IN ('Selesai', 'Dibatalkan')
                GROUP BY meja_id
            ) latest ON latest.meja_id = t.id
            LEFT JOIN pesanan p ON p.id = latest.active_order_id
            ORDER BY t.nomor";
    return db_all($sql, []);
}

function data_order_items(?PDO $pdo, int $orderId): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    return db_all('SELECT d.*, m.kode, m.nama, m.tipe, m.foto, p.nama_usaha AS mitra
                   FROM detail_pesanan d
                   JOIN menu m ON m.id = d.menu_id
                   LEFT JOIN mitra_umkm p ON p.id = m.mitra_id
                   WHERE d.pesanan_id = ?
                   ORDER BY d.id', [$orderId]);
}

/**
 * Ambil pesanan dengan filter. Pembayaran sekarang terjadi di awal sehingga
 * status pesanan (dapur/antar) dipisahkan dari status_bayar (belum/lunas).
 */
function data_orders(?PDO $pdo, array $filters = []): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    $where = ['1 = 1'];
    $params = [];
    if (!empty($filters['statuses']) && is_array($filters['statuses'])) {
        $statuses = array_values(array_filter(array_map('strval', $filters['statuses'])));
        if ($statuses) {
            $where[] = 'p.status IN (' . implode(',', array_fill(0, count($statuses), '?')) . ')';
            $params = array_merge($params, $statuses);
        }
    }
    if (!empty($filters['user_id'])) {
        $where[] = 'p.pelayan_id = ?';
        $params[] = (int)$filters['user_id'];
    }
    if (!empty($filters['unpaid'])) {
        $where[] = "p.status_bayar = 'belum' AND p.status <> 'Dibatalkan'";
    }
    if (!empty($filters['status_bayar'])) {
        $where[] = 'p.status_bayar = ?';
        $params[] = (string)$filters['status_bayar'];
    }
    if (!empty($filters['tipe_pesanan'])) {
        $where[] = 'p.tipe_pesanan = ?';
        $params[] = (string)$filters['tipe_pesanan'];
    }
    if (!empty($filters['date'])) {
        $where[] = 'DATE(p.created_at) = ?';
        $params[] = (string)$filters['date'];
    }
    if (!empty($filters['search'])) {
        // Pakai placeholder posisional berulang: PDO dengan emulate_prepares
        // mati tidak mencampur parameter bernama dan posisional.
        $where[] = '(p.kode_pesanan LIKE ? OR p.nama_pelanggan LIKE ? OR t.nomor LIKE ? OR u.nama LIKE ?)';
        $needle = '%' . $filters['search'] . '%';
        $params = array_merge($params, [$needle, $needle, $needle, $needle]);
    }
    if (!empty($filters['pelanggan'])) {
        $where[] = 'p.nama_pelanggan = ?';
        $params[] = (string)$filters['pelanggan'];
    }
    if (!empty($filters['menu_mitra_id'])) {
        $where[] = 'EXISTS (SELECT 1 FROM detail_pesanan dx JOIN menu mx ON mx.id = dx.menu_id
                              WHERE dx.pesanan_id = p.id AND mx.mitra_id = ?)';
        $params[] = (int)$filters['menu_mitra_id'];
    }
    $limit = min(200, max(1, (int)($filters['limit'] ?? 100)));
    $sql = 'SELECT p.*, u.nama AS pelayan, u.email AS pelayan_email, t.nomor AS meja_nomor,
                   pay.metode, pay.nomor_struk, pay.waktu_bayar, pay.refund_nominal, pay.refunded_at
            FROM pesanan p
            JOIN users u ON u.id = p.pelayan_id
            LEFT JOIN meja t ON t.id = p.meja_id
            LEFT JOIN pembayaran pay ON pay.id = (
                SELECT pay2.id FROM pembayaran pay2
                WHERE pay2.pesanan_id = p.id
                ORDER BY pay2.id DESC LIMIT 1
            )
            WHERE ' . implode(' AND ', $where) . '
            ORDER BY FIELD(p.status, "Baru", "Diproses", "Siap Saji", "Diantar", "Selesai", "Dibatalkan"), p.created_at DESC
            LIMIT ' . $limit;
    $orders = db_all($sql, $params);
    if (!$orders) {
        return [];
    }

    // Ambil seluruh item dalam satu query, lalu kelompokkan per pesanan.
    // Sebelumnya setiap pesanan menjalankan query sendiri (N+1).
    $orderIds = array_values(array_unique(array_map(static fn(array $order): int => (int)$order['id'], $orders)));
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $itemRows = db_all("SELECT d.*, m.kode, m.nama, m.tipe, m.foto, mp.nama_usaha AS mitra
                        FROM detail_pesanan d
                        JOIN menu m ON m.id = d.menu_id
                        LEFT JOIN mitra_umkm mp ON mp.id = m.mitra_id
                        WHERE d.pesanan_id IN ($placeholders)
                        ORDER BY d.id", $orderIds);
    $grouped = [];
    foreach ($itemRows as $itemRow) {
        $grouped[(int)$itemRow['pesanan_id']][] = $itemRow;
    }
    foreach ($orders as $index => $order) {
        $orders[$index]['meja'] = $order['meja_nomor'];
        $orders[$index]['items'] = $grouped[(int)$order['id']] ?? [];
    }
    return $orders;
}

function data_order(?PDO $pdo, int $id): ?array
{
    if (!database_ready($pdo)) {
        return null;
    }
    $order = db_one('SELECT p.*, u.nama AS pelayan, u.email AS pelayan_email, t.nomor AS meja_nomor
                     FROM pesanan p
                     JOIN users u ON u.id = p.pelayan_id
                     LEFT JOIN meja t ON t.id = p.meja_id
                     WHERE p.id = ?', [$id]);
    if (!$order) {
        return null;
    }
    $order['meja'] = $order['meja_nomor'];
    $order['items'] = data_order_items($pdo, $id);
    $payment = db_one('SELECT pay.*, u.nama AS kasir_nama, u.email AS kasir_email
                       FROM pembayaran pay
                       JOIN users u ON u.id = pay.kasir_id
                       WHERE pay.pesanan_id = ?
                       ORDER BY pay.id DESC LIMIT 1', [$id]);
    $order['payment'] = $payment;
    return $order;
}

function data_partners(?PDO $pdo): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    // Kolom ditulis eksplisit, bukan p.*. JOIN users memakai alias u supaya
    // kolom mitra_umkm.pemilik tidak tertimpa. Pemilik yang tampil = nama akun
    // mitra bila tertaut ke users, jika tidak pakai kolom pemilik bebas.
    $rows = db_all("SELECT p.id, p.user_id, p.nama_usaha, p.kontak, p.komisi_persen, p.status, p.created_at,
                    COALESCE(u.nama, p.pemilik) AS pemilik,
                    p.pemilik AS pemilik_usaha,
                    u.nama AS nama_akun, u.email,
                    COUNT(DISTINCT m.id) AS produk,
                    COALESCE(SUM(CASE WHEN pes.status_bayar = 'lunas' AND pes.status <> 'Dibatalkan' THEN d.qty ELSE 0 END), 0) AS terjual,
                    COALESCE(SUM(CASE WHEN pes.status_bayar = 'lunas' AND pes.status <> 'Dibatalkan' THEN d.subtotal ELSE 0 END), 0) AS penjualan,
                    COALESCE(SUM(CASE WHEN pes.status_bayar = 'lunas' AND pes.status <> 'Dibatalkan' THEN d.subtotal * p.komisi_persen / 100 ELSE 0 END), 0) AS komisi
                    FROM mitra_umkm p
                    LEFT JOIN users u ON u.id = p.user_id
                    LEFT JOIN menu m ON m.mitra_id = p.id AND m.tipe = 'umkm'
                    LEFT JOIN detail_pesanan d ON d.menu_id = m.id
                    LEFT JOIN pesanan pes ON pes.id = d.pesanan_id
                    GROUP BY p.id, p.user_id, p.nama_usaha, p.kontak, p.komisi_persen, p.status, p.created_at, p.pemilik, u.nama, u.email
                    ORDER BY p.status = 'aktif' DESC, p.nama_usaha");
    return $rows;
}

function data_users(?PDO $pdo): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    return db_all('SELECT id, nama, email, role, is_active, last_login, created_at, foto, telepon, bio FROM users ORDER BY role = "owner" DESC, nama', []);
}

function data_logs(?PDO $pdo, int $limit = 100): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    return db_all('SELECT l.*, p.kode_pesanan, u.nama AS user_nama, u.email AS user_email
                   FROM log_pesanan l
                   LEFT JOIN pesanan p ON p.id = l.pesanan_id
                   LEFT JOIN users u ON u.id = l.user_id
                   ORDER BY l.created_at DESC LIMIT ' . min(200, max(1, $limit)), []);
}

function data_activity_logs(?PDO $pdo, int $limit = 100): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    return db_all('SELECT l.*, u.nama AS user_nama, u.email AS user_email
                   FROM log_aktivitas l
                   LEFT JOIN users u ON u.id = l.user_id
                   ORDER BY l.created_at DESC LIMIT ' . min(200, max(1, $limit)), []);
}

/**
 * Nilai pengaturan cafe. Hasil di-cache per request agar struk dan halaman
 * lain tidak menembak query berulang.
 */
function cafe_settings(?PDO $pdo, bool $refresh = false): array
{
    // Satu sumber kebenaran dengan identitas aplikasi & zona waktu.
    if ($refresh) {
        app_pengaturan_refresh();
    }
    return app_pengaturan($pdo);
}

function cafe_setting(?PDO $pdo, string $key, string $default = ''): string
{
    $settings = cafe_settings($pdo);
    return array_key_exists($key, $settings) ? (string)$settings[$key] : $default;
}

function cafe_setting_save(?PDO $pdo, array $values): bool
{
    if (!$pdo || !database_ready($pdo)) {
        return false;
    }
    try {
        $allowed = ['nama_cafe', 'alamat', 'telepon', 'footer_struk', 'pajak_persen', 'service_persen',
            'diskon_maks_persen', 'stok_minimum', 'qris_image', 'logo_cafe', 'zona_waktu'];
        $statement = $pdo->prepare('INSERT INTO pengaturan (kunci, nilai) VALUES (?, ?)
                                    ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)');
        foreach ($values as $key => $value) {
            if (!in_array($key, $allowed, true)) {
                continue;
            }
            $statement->execute([$key, (string)$value]);
        }
        cafe_settings($pdo, true);
        if (isset($values['zona_waktu']) && in_array((string)$values['zona_waktu'], DateTimeZone::listIdentifiers(), true)) {
            date_default_timezone_set((string)$values['zona_waktu']);
        }
        return true;
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Gagal menyimpan pengaturan: ' . $exception->getMessage());
        return false;
    }
}

/**
 * Shift kasir: satu shift terbuka per kasir. Pembayaran otomatis masuk ke
 * shift yang sedang terbuka; bila belum ada, shift baru dibuat dengan saldo
 * awal 0 agar transaksi tetap tercatat.
 */
function shift_active(?PDO $pdo, int $kasirId): ?array
{
    if (!$pdo || !database_ready($pdo) || $kasirId < 1) {
        return null;
    }
    return db_one("SELECT * FROM shift_kasir WHERE kasir_id = ? AND status = 'buka' ORDER BY id DESC LIMIT 1", [$kasirId]);
}

function shift_ensure(?PDO $pdo, int $kasirId): ?int
{
    if (!$pdo || $kasirId < 1) {
        return null;
    }
    $active = shift_active($pdo, $kasirId);
    if ($active) {
        return (int)$active['id'];
    }
    try {
        $statement = $pdo->prepare("INSERT INTO shift_kasir (kasir_id, saldo_awal, status) VALUES (?, 0, 'buka')");
        $statement->execute([$kasirId]);
        return (int)$pdo->lastInsertId();
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Gagal membuat shift: ' . $exception->getMessage());
        return null;
    }
}

/**
 * Ringkasan shift dihitung langsung dari pembayaran agar selalu konsisten
 * meskipun ada refund atau koreksi manual.
 */
function shift_summary(?PDO $pdo, array $shift): array
{
    $empty = [
        'total_tunai' => 0.0, 'total_qris' => 0.0, 'total_transfer' => 0.0,
        'total_refund' => 0.0, 'refund_tunai' => 0.0, 'transaksi' => 0,
        'saldo_awal' => (float)($shift['saldo_awal'] ?? 0), 'saldo_akhir_sistem' => (float)($shift['saldo_awal'] ?? 0),
    ];
    if (!$pdo || !database_ready($pdo) || empty($shift['id'])) {
        return $empty;
    }
    $row = db_one("SELECT
            COALESCE(SUM(CASE WHEN pay.metode = 'tunai' THEN p.total ELSE 0 END), 0) AS total_tunai,
            COALESCE(SUM(CASE WHEN pay.metode = 'qris' THEN p.total ELSE 0 END), 0) AS total_qris,
            COALESCE(SUM(CASE WHEN pay.metode = 'transfer' THEN p.total ELSE 0 END), 0) AS total_transfer,
            COALESCE(SUM(pay.refund_nominal), 0) AS total_refund,
            COALESCE(SUM(CASE WHEN pay.metode = 'tunai' THEN pay.refund_nominal ELSE 0 END), 0) AS refund_tunai,
            COUNT(*) AS transaksi
        FROM pembayaran pay
        JOIN pesanan p ON p.id = pay.pesanan_id
        WHERE pay.shift_id = ?", [(int)$shift['id']]) ?: [];
    $saldoAwal = (float)($shift['saldo_awal'] ?? 0);
    $result = array_merge($empty, [
        'total_tunai' => (float)($row['total_tunai'] ?? 0),
        'total_qris' => (float)($row['total_qris'] ?? 0),
        'total_transfer' => (float)($row['total_transfer'] ?? 0),
        'total_refund' => (float)($row['total_refund'] ?? 0),
        'refund_tunai' => (float)($row['refund_tunai'] ?? 0),
        'transaksi' => (int)($row['transaksi'] ?? 0),
        'saldo_awal' => $saldoAwal,
    ]);
    $result['saldo_akhir_sistem'] = $saldoAwal + $result['total_tunai'] - $result['refund_tunai'];
    return $result;
}

function shift_sync(?PDO $pdo, ?int $shiftId): void
{
    if (!$pdo || !$shiftId) {
        return;
    }
    try {
        $shift = db_one('SELECT * FROM shift_kasir WHERE id = ? LIMIT 1', [$shiftId]);
        if (!$shift) {
            return;
        }
        $summary = shift_summary($pdo, $shift);
        $pdo->prepare('UPDATE shift_kasir SET total_tunai = ?, total_qris = ?, total_transfer = ?,
                       total_refund = ?, saldo_akhir_sistem = ? WHERE id = ?')
            ->execute([
                $summary['total_tunai'], $summary['total_qris'], $summary['total_transfer'],
                $summary['total_refund'], $summary['saldo_akhir_sistem'], (int)$shiftId,
            ]);
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Sinkronisasi shift gagal: ' . $exception->getMessage());
    }
}


function data_dashboard(?PDO $pdo, string $role, int $userId): array
{
    if (!database_ready($pdo)) {
        return [
            'omzet' => 0, 'transaksi' => 0, 'refund' => 0, 'active_orders' => 0, 'ready_orders' => 0,
            'waiting_orders' => 0, 'queue_orders' => 0, 'delivery_orders' => 0,
            'umkm_sales' => 0, 'umkm_items' => 0, 'avg_transaction' => 0,
            'chart' => [], 'recent_orders' => [], 'top_menus' => [], 'low_stock' => [], 'partners' => [],
            'partner' => null,
        ];
    }

    $settings = cafe_settings($pdo);
    $lowStockLimit = max(0, (int)($settings['stok_minimum'] ?? 8));

    // Omzet dihitung dari pembayaran yang benar-benar diterima kasir, bukan
    // dari status pesanan, karena pesanan dibayar di awal. Refund mengurangi
    // omzet dan pesanan yang dibatalkan tidak dihitung sebagai transaksi.
    $today = db_one("SELECT COALESCE(SUM(GREATEST(p.total - pay.refund_nominal, 0)), 0) AS omzet,
                            SUM(CASE WHEN p.status <> 'Dibatalkan' THEN 1 ELSE 0 END) AS transaksi,
                            COALESCE(SUM(pay.refund_nominal), 0) AS refund
                     FROM pembayaran pay JOIN pesanan p ON p.id = pay.pesanan_id
                     WHERE DATE(pay.waktu_bayar) = CURDATE()") ?: ['omzet' => 0, 'transaksi' => 0, 'refund' => 0];
    $active = (int)(db_one("SELECT COUNT(*) AS total FROM pesanan WHERE status NOT IN ('Selesai','Dibatalkan')")['total'] ?? 0);
    $ready = (int)(db_one("SELECT COUNT(*) AS total FROM pesanan WHERE status = 'Siap Saji'")['total'] ?? 0);
    $delivery = (int)(db_one("SELECT COUNT(*) AS total FROM pesanan WHERE status = 'Diantar'")['total'] ?? 0);
    $unpaid = (int)(db_one("SELECT COUNT(*) AS total FROM pesanan WHERE status_bayar = 'belum' AND status <> 'Dibatalkan'")['total'] ?? 0);
    $queue = (int)(db_one("SELECT COUNT(*) AS total FROM pesanan WHERE status IN ('Baru','Diproses')")['total'] ?? 0);

    $allPartners = data_partners($pdo);
    $myPartner = null;
    if ($role === 'umkm') {
        // Hanya tautan user_id yang diakui. Pencocokan nama dihapus agar akun
        // tidak dapat melihat data mitra lain yang kebetulan bernama sama.
        foreach ($allPartners as $partner) {
            if ((int)($partner['user_id'] ?? 0) === $userId) {
                $myPartner = $partner;
                break;
            }
        }
    }

    if ($role === 'umkm') {
        $umkm = [
            'sales' => (float)($myPartner['penjualan'] ?? 0),
            'items' => (int)($myPartner['terjual'] ?? 0),
        ];
        $partners = $myPartner ? [$myPartner] : [];
    } else {
        $umkm = db_one("SELECT COALESCE(SUM(d.subtotal),0) AS sales, COALESCE(SUM(d.qty),0) AS items
                        FROM detail_pesanan d JOIN menu m ON m.id=d.menu_id JOIN pesanan p ON p.id=d.pesanan_id
                        WHERE m.tipe='umkm' AND p.status_bayar='lunas' AND p.status <> 'Dibatalkan'
                          AND DATE(p.created_at)=CURDATE()") ?: ['sales' => 0, 'items' => 0];
        $partners = $allPartners;
    }

    $chart = [];
    for ($i = 6; $i >= 0; $i--) {
        $date = date('Y-m-d', strtotime('-' . $i . ' days'));
        if ($role === 'umkm') {
            // Mitra hanya melihat penjualan produknya sendiri, bukan omzet cafe.
            $value = $myPartner
                ? (float)(db_one("SELECT COALESCE(SUM(d.subtotal),0) AS total
                                  FROM detail_pesanan d
                                  JOIN menu m ON m.id = d.menu_id
                                  JOIN pesanan p ON p.id = d.pesanan_id
                                  WHERE m.mitra_id = ? AND p.status_bayar = 'lunas'
                                    AND p.status <> 'Dibatalkan' AND DATE(p.created_at) = ?",
                    [(int)$myPartner['id'], $date])['total'] ?? 0)
                : 0.0;
        } else {
            $value = (float)(db_one('SELECT COALESCE(SUM(GREATEST(p.total - pay.refund_nominal, 0)),0) AS total
                                     FROM pembayaran pay JOIN pesanan p ON p.id = pay.pesanan_id
                                     WHERE DATE(pay.waktu_bayar) = ?', [$date])['total'] ?? 0);
        }
        $chart[] = ['label' => date('d M', strtotime($date)), 'value' => $value];
    }

    $recent = [];
    if ($role === 'umkm') {
        if ($myPartner) {
            $recent = data_orders($pdo, ['menu_mitra_id' => (int)$myPartner['id'], 'limit' => 6]);
        }
    } else {
        $recent = data_orders($pdo, ['limit' => 6]);
    }

    $soldExpression = "COALESCE(SUM(CASE WHEN p.status_bayar = 'lunas' AND p.status <> 'Dibatalkan' THEN d.qty ELSE 0 END),0)";
    if ($role === 'umkm' && $myPartner) {
        $top = db_all("SELECT m.id, m.nama, m.kode, m.foto, m.harga, m.stok, $soldExpression AS terjual
                       FROM menu m
                       LEFT JOIN detail_pesanan d ON d.menu_id=m.id
                       LEFT JOIN pesanan p ON p.id=d.pesanan_id
                       WHERE m.mitra_id = ?
                       GROUP BY m.id ORDER BY terjual DESC, m.nama LIMIT 5", [(int)$myPartner['id']]);
        $low = db_all("SELECT id, nama, kode, stok, harga, foto, tipe FROM menu
                       WHERE mitra_id = ? AND is_tersedia=1 AND stok <= ? ORDER BY stok LIMIT 6",
            [(int)$myPartner['id'], $lowStockLimit]);
    } else {
        $top = db_all("SELECT m.id, m.nama, m.kode, m.foto, m.harga, m.stok, $soldExpression AS terjual
                       FROM menu m
                       LEFT JOIN detail_pesanan d ON d.menu_id=m.id
                       LEFT JOIN pesanan p ON p.id=d.pesanan_id
                       GROUP BY m.id ORDER BY terjual DESC, m.nama LIMIT 5");
        $low = db_all('SELECT id, nama, kode, stok, harga, foto, tipe FROM menu
                       WHERE is_tersedia=1 AND stok <= ? ORDER BY stok LIMIT 6', [$lowStockLimit]);
    }

    $paid = (int)$today['transaksi'];
    return [
        'omzet' => (float)$today['omzet'],
        'transaksi' => $paid,
        'refund' => (float)($today['refund'] ?? 0),
        'active_orders' => $active,
        'ready_orders' => $ready,
        'waiting_orders' => $unpaid,
        'queue_orders' => $queue,
        'delivery_orders' => $delivery,
        'umkm_sales' => (float)$umkm['sales'],
        'umkm_items' => (int)$umkm['items'],
        'avg_transaction' => $paid ? (int)round((float)$today['omzet'] / $paid) : 0,
        'chart' => $chart,
        'recent_orders' => $recent,
        'top_menus' => $top,
        'low_stock' => $low,
        'partners' => $partners,
        'partner' => $myPartner,
    ];
}

function data_report(?PDO $pdo, string $from, string $to): array
{
    if (!database_ready($pdo)) {
        return ['from' => $from, 'to' => $to, 'omzet' => 0, 'transaksi' => 0, 'items' => 0, 'refund' => 0, 'orders' => [], 'partners' => []];
    }
    $summary = db_one("SELECT COALESCE(SUM(GREATEST(p.total - pay.refund_nominal, 0)),0) AS omzet,
                              SUM(CASE WHEN p.status <> 'Dibatalkan' THEN 1 ELSE 0 END) AS transaksi,
                              COALESCE(SUM(pay.refund_nominal),0) AS refund,
                              COALESCE(SUM(CASE WHEN p.status <> 'Dibatalkan'
                                  THEN (SELECT COALESCE(SUM(d.qty),0) FROM detail_pesanan d WHERE d.pesanan_id=p.id)
                                  ELSE 0 END),0) AS items
                       FROM pembayaran pay JOIN pesanan p ON p.id=pay.pesanan_id
                       WHERE DATE(pay.waktu_bayar) BETWEEN ? AND ?", [$from, $to]) ?: [];
    $orders = db_all("SELECT p.*, u.nama AS pelayan, t.nomor AS meja_nomor, pay.nomor_struk, pay.metode, pay.waktu_bayar,
                             pay.refund_nominal, pay.refunded_at, pay.refund_alasan
                      FROM pembayaran pay JOIN pesanan p ON p.id=pay.pesanan_id
                      JOIN users u ON u.id=p.pelayan_id LEFT JOIN meja t ON t.id=p.meja_id
                      WHERE DATE(pay.waktu_bayar) BETWEEN ? AND ?
                      ORDER BY pay.waktu_bayar DESC", [$from, $to]);
    $partners = db_all("SELECT p.nama_usaha, p.komisi_persen,
                        COALESCE(SUM(d.subtotal),0) AS penjualan,
                        COALESCE(SUM(d.subtotal * p.komisi_persen / 100),0) AS komisi,
                        COALESCE(SUM(d.qty),0) AS terjual
                        FROM mitra_umkm p JOIN menu m ON m.mitra_id=p.id AND m.tipe='umkm'
                        JOIN detail_pesanan d ON d.menu_id=m.id
                        JOIN pesanan pes ON pes.id=d.pesanan_id AND pes.status_bayar='lunas' AND pes.status <> 'Dibatalkan'
                        JOIN pembayaran pay ON pay.pesanan_id=pes.id AND pay.refund_nominal = 0
                        WHERE DATE(pay.waktu_bayar) BETWEEN ? AND ?
                        GROUP BY p.id ORDER BY penjualan DESC", [$from, $to]);
    return [
        'from' => $from,
        'to' => $to,
        'omzet' => (float)($summary['omzet'] ?? 0),
        'transaksi' => (int)($summary['transaksi'] ?? 0),
        'items' => (int)($summary['items'] ?? 0),
        'refund' => (float)($summary['refund'] ?? 0),
        'orders' => $orders,
        'partners' => $partners,
    ];
}

function data_dashboard_orders(?PDO $pdo, string $role, int $userId): array
{
    if ($role === 'dapur') {
        return data_orders($pdo, ['statuses' => ['Baru', 'Diproses'], 'limit' => 100]);
    }
    if ($role === 'kasir') {
        return data_orders($pdo, ['date' => date('Y-m-d'), 'limit' => 100]);
    }
    if ($role === 'pelayan') {
        return data_orders($pdo, ['statuses' => ['Siap Saji', 'Diantar'], 'limit' => 100]);
    }
    if ($role === 'umkm') {
        $partner = db_one('SELECT id FROM mitra_umkm WHERE user_id = ? ORDER BY id LIMIT 1', [$userId]);
        if (!$partner) {
            return [];
        }
        return data_orders($pdo, ['menu_mitra_id' => (int)$partner['id'], 'limit' => 30]);
    }
    return data_orders($pdo, ['limit' => 8]);
}
