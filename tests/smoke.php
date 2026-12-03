<?php
declare(strict_types=1);

/**
 * Smoke test KOPI NUSA.
 *
 * Jalankan dari root proyek:
 *   php tests/smoke.php
 *
 * Pemeriksaan ini tidak mengubah data: hanya membaca skema, data awal, dan
 * menguji helper perhitungan. Keluar dengan kode 1 bila ada pemeriksaan gagal.
 */

require_once __DIR__ . '/../config/app.php';
require_once __DIR__ . '/../config/data.php';

// manifest.php mengirim header, jadi keluaran ditangkap sebelum ada output.
ob_start();
require __DIR__ . '/../manifest.php';
$manifestJson = (string)ob_get_clean();
$manifestData = json_decode($manifestJson, true);

$failures = 0;
$warnings = 0;

function check(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    if ($ok) {
        echo "  [OK]   {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
        return;
    }
    $failures++;
    echo "  [FAIL] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
}

function warn(string $label, string $detail = ''): void
{
    global $warnings;
    $warnings++;
    echo "  [WARN] {$label}" . ($detail !== '' ? " ({$detail})" : '') . PHP_EOL;
}

echo 'KOPI NUSA smoke test · PHP ' . PHP_VERSION . PHP_EOL . PHP_EOL;

echo "1. Lingkungan" . PHP_EOL;
check('PHP minimal 8.1', version_compare(PHP_VERSION, '8.1.0', '>='), PHP_VERSION);
check('Ekstensi PDO MySQL aktif', extension_loaded('pdo_mysql'));
check('Ekstensi mbstring aktif', extension_loaded('mbstring'));
check('Manifest PWA dinamis tersedia', is_file(__DIR__ . '/../manifest.php'));
check('Favicon tersedia', is_file(__DIR__ . '/../assets/img/favicon.svg'));
check('Ikon PWA 192 tersedia', is_file(__DIR__ . '/../assets/img/icon-192.png'));
check('Ikon PWA 512 tersedia', is_file(__DIR__ . '/../assets/img/icon-512.png'));
check('Service worker tersedia', is_file(__DIR__ . '/../sw.js'));
check('Halaman profil tersedia', is_file(__DIR__ . '/../profil.php'));

echo PHP_EOL . '2. Koneksi database' . PHP_EOL;
$pdo = db();
check('Koneksi PDO berhasil', $pdo instanceof PDO);
if (!$pdo instanceof PDO) {
    echo PHP_EOL . "Database tidak tersedia. Periksa MySQL Laragon dan config/koneksi.php." . PHP_EOL;
    exit(1);
}

$ready = database_ready($pdo);
check('Tabel users tersedia', $ready);
if (!$ready) {
    echo PHP_EOL . "Impor database/db_cafe.sql terlebih dahulu." . PHP_EOL;
    exit(1);
}

echo PHP_EOL . '3. Skema versi 5' . PHP_EOL;
$requiredTables = ['users', 'kategori', 'meja', 'mitra_umkm', 'menu', 'pesanan', 'detail_pesanan',
    'pembayaran', 'log_pesanan', 'login_otp', 'remember_tokens', 'pengaturan', 'shift_kasir',
    'log_aktivitas', 'nomor_urut'];
foreach ($requiredTables as $table) {
    $exists = (bool)$pdo->query("SHOW TABLES LIKE " . $pdo->quote($table))->fetchColumn();
    check('Tabel ' . $table, $exists);
}

$requiredColumns = [
    'users' => ['foto', 'telepon', 'bio'],
    'pesanan' => ['subtotal', 'diskon_persen', 'diskon_nominal', 'pajak_persen', 'pajak_nominal', 'service_persen', 'service_nominal', 'status_bayar'],
    'pembayaran' => ['shift_id', 'refund_nominal', 'refunded_at', 'refund_by', 'refund_alasan'],
    'meja' => ['updated_at'],
    'login_otp' => ['ip'],
];
foreach ($requiredColumns as $table => $columns) {
    $existing = array_column($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(), 'Field');
    foreach ($columns as $column) {
        check("Kolom {$table}.{$column}", in_array($column, $existing, true));
    }
}

$version = (string)($pdo->query("SELECT nilai FROM pengaturan WHERE kunci = 'schema_version' LIMIT 1")->fetchColumn() ?: '');
check('schema_version = 5', $version === '5', $version !== '' ? $version : 'belum diisi');

echo PHP_EOL . '4. Pengaturan cafe' . PHP_EOL;
$settings = cafe_settings($pdo, true);
foreach (['nama_cafe', 'pajak_persen', 'service_persen', 'diskon_maks_persen', 'stok_minimum', 'qris_image', 'logo_cafe', 'zona_waktu'] as $key) {
    check('Pengaturan ' . $key, array_key_exists($key, $settings));
}
check('Nama cafe terisi', trim((string)$settings['nama_cafe']) !== '', (string)$settings['nama_cafe']);
check('Zona waktu valid', in_array((string)$settings['zona_waktu'], DateTimeZone::listIdentifiers(), true), (string)$settings['zona_waktu']);
check('cafe_nama() mengikuti pengaturan', cafe_nama() === trim((string)$settings['nama_cafe']), cafe_nama());
check('cafe_logo() mengikuti pengaturan', cafe_logo() === trim((string)($settings['logo_cafe'] ?? '')));
$logoHtml = cafe_logo_html('brand-logo');
check('cafe_logo_html() aman untuk tag img',
    $logoHtml === '' || (str_starts_with($logoHtml, '<img') && str_contains($logoHtml, 'brand-logo')));
check('app_pengaturan() selaras dengan cafe_settings()',
    (string)(app_pengaturan($pdo)['nama_cafe'] ?? '') === (string)$settings['nama_cafe']);
check('Zona waktu aktif di aplikasi', date_default_timezone_get() === (string)$settings['zona_waktu'], date_default_timezone_get());

check('manifest.php memakai nama cafe dinamis',
    is_array($manifestData) && str_starts_with((string)($manifestData['name'] ?? ''), cafe_nama()),
    is_array($manifestData) ? (string)($manifestData['name'] ?? '') : 'JSON tidak valid');

foreach (['kasir/pesanan_baru.php', 'kasir/proses_bayar.php'] as $file) {
    $source = (string)file_get_contents(__DIR__ . '/../' . $file);
    check('Pratinjau QRIS di ' . basename($file), str_contains($source, 'qrisPreview'));
}

foreach (['layout/sidebar.php', 'index.php', 'kasir/struk.php'] as $file) {
    $source = (string)file_get_contents(__DIR__ . '/../' . $file);
    check('Logo cafe via img di ' . basename($file), str_contains($source, 'cafe_logo_html'));
}

echo PHP_EOL . '5. Helper perhitungan' . PHP_EOL;
$biaya = hitung_biaya(100000, 10, 10, 5);
check('Subtotal', $biaya['subtotal'] === 100000.0, (string)$biaya['subtotal']);
check('Diskon 10% = 10.000', $biaya['diskon_nominal'] === 10000.0, (string)$biaya['diskon_nominal']);
check('Service 5% setelah diskon = 4.500', $biaya['service_nominal'] === 4500.0, (string)$biaya['service_nominal']);
check('Pajak 10% setelah service = 9.450', $biaya['pajak_nominal'] === 9450.0, (string)$biaya['pajak_nominal']);
check('Total = 103.950', $biaya['total'] === 103950.0, (string)$biaya['total']);
check('Diskon 100% menghasilkan total 0', hitung_biaya(50000, 100, 10, 5)['total'] === 0.0);
check('Nilai negatif dijepit ke 0', hitung_biaya(-100, -5, -5, -5)['total'] === 0.0);
check('money() format Rupiah', money(1234567) === 'Rp1.234.567', money(1234567));

echo PHP_EOL . '6. Query inti' . PHP_EOL;
$menus = data_menus($pdo);
check('data_menus() mengembalikan array', is_array($menus));
$tables = data_tables($pdo);
check('data_tables() mengembalikan array', is_array($tables));
$categories = data_categories($pdo);
check('data_categories() mengembalikan array', is_array($categories));
$summary = shift_summary($pdo, ['id' => 999999999, 'saldo_awal' => 0]);
check('shift_summary() memiliki kunci lengkap', isset($summary['total_tunai'], $summary['total_refund'], $summary['saldo_akhir_sistem']));
check('shift_summary() netral untuk shift kosong', (float)$summary['saldo_akhir_sistem'] === 0.0);
$dashboard = data_dashboard($pdo, 'owner', (int)($pdo->query("SELECT id FROM users WHERE role = 'owner' ORDER BY id LIMIT 1")->fetchColumn() ?: 0));
foreach (['omzet', 'transaksi', 'refund', 'chart'] as $key) {
    check('data_dashboard() kunci ' . $key, array_key_exists($key, $dashboard));
}
check('data_dashboard() chart 7 hari', count($dashboard['chart']) === 7);

echo PHP_EOL . '7. Ikon antarmuka' . PHP_EOL;
foreach (['grid', 'coffee', 'receipt', 'wallet', 'table', 'store', 'lock', 'printer', 'alert'] as $iconName) {
    check('icon(' . $iconName . ')', str_contains(icon($iconName), '<svg'));
}

echo PHP_EOL;
if ($failures === 0) {
    echo 'HASIL: semua pemeriksaan lulus' . ($warnings > 0 ? " dengan {$warnings} peringatan" : '') . '.' . PHP_EOL;
    exit(0);
}

echo "HASIL: {$failures} pemeriksaan gagal" . ($warnings > 0 ? " dan {$warnings} peringatan" : '') . '.' . PHP_EOL;
exit(1);
