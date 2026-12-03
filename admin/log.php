<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['admin']);
$user = current_user();
$pdo = db();

// Dua sumber audit: log_pesanan (perubahan status pesanan) dan log_aktivitas
// (menu, mitra, akun, meja, pengaturan, shift). Digabung agar Owner/Admin
// melihat satu jejak audit yang utuh.
$entries = [];
foreach (data_logs($pdo, 150) as $log) {
    $entries[] = [
        'waktu' => (string)($log['created_at'] ?? ''),
        'jenis' => 'Pesanan',
        'referensi' => (string)($log['kode_pesanan'] ?? '-'),
        'user_nama' => (string)($log['user_nama'] ?? 'System'),
        'user_email' => (string)($log['user_email'] ?? ''),
        'aksi' => (string)($log['aksi'] ?? '-'),
        'keterangan' => trim((string)($log['status_lama'] ?? '') . ' → ' . (string)($log['status_baru'] ?? ''), ' →'),
        'badge' => status_class((string)($log['status_baru'] ?? 'Baru')),
    ];
}
foreach (data_activity_logs($pdo, 200) as $log) {
    $entries[] = [
        'waktu' => (string)($log['created_at'] ?? ''),
        'jenis' => ucfirst((string)($log['modul'] ?? 'sistem')),
        'referensi' => (string)($log['referensi'] ?? '-'),
        'user_nama' => (string)($log['user_nama'] ?? 'System'),
        'user_email' => (string)($log['user_email'] ?? ''),
        'aksi' => (string)($log['aksi'] ?? '-'),
        'keterangan' => (string)($log['keterangan'] ?? ''),
        'badge' => 'neutral',
    ];
}
usort($entries, static fn(array $a, array $b): int => strcmp($b['waktu'], $a['waktu']));
$entries = array_slice($entries, 0, 200);

$topbarStats = data_dashboard($pdo, 'admin', (int)$user['id']);
$activeMenu = 'logs';
$pageTitle = 'Log Aktivitas';
$pageSubtitle = 'Jejak audit perubahan status, pesanan, menu, akun, dan pembayaran.';
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Audit trail</span><h1 class="page-title">Log Aktivitas</h1><p class="page-subtitle">Setiap tindakan penting dicatat agar operasional dapat ditelusuri kembali.</p></div><div class="page-actions"><button class="btn btn-ghost" type="button" data-print><?= icon('printer') ?> Cetak</button></div></div>
<section class="card"><div class="filter-bar"><div class="search-box"><?= icon('search') ?><input class="form-control" type="search" placeholder="Cari kode, nama, modul, atau aksi" data-table-filter="logTable"></div><div class="filter-spacer"></div><span class="muted" style="font-size:10px"><?= count($entries) ?> aktivitas terbaru</span></div><div class="table-wrap"><table class="data-table" id="logTable"><thead><tr><th>Waktu</th><th>Modul</th><th>Referensi</th><th>Pengguna</th><th>Aksi</th><th>Keterangan</th></tr></thead><tbody><?php foreach ($entries as $log): ?><tr><td><div class="primary-cell"><?= e(format_date_id($log['waktu'] ?: null)) ?></div><div class="secondary-cell"><?= e(relative_time($log['waktu'] ?: null)) ?></div></td><td><span class="badge badge-<?= e($log['jenis'] === 'Pesanan' ? 'received' : 'neutral') ?>"><?= e($log['jenis']) ?></span></td><td class="order-code"><?= e($log['referensi']) ?></td><td><div class="table-product"><span class="avatar avatar-<?= e(avatar_color($log['user_nama'])) ?> avatar-sm"><?= e(initials($log['user_nama'])) ?></span><div class="table-product-copy"><strong><?= e($log['user_nama']) ?></strong><small><?= e($log['user_email'] !== '' ? $log['user_email'] : 'otomatis') ?></small></div></div></td><td><span class="role-pill <?= str_contains(strtolower($log['aksi']), 'bayar') || str_contains(strtolower($log['aksi']), 'refund') ? 'kasir' : (str_contains(strtolower($log['aksi']), 'status') ? 'dapur' : 'admin') ?>"><?= e($log['aksi']) ?></span></td><td><span class="badge badge-<?= e($log['badge']) ?>"><?= e($log['keterangan'] !== '' ? $log['keterangan'] : '-') ?></span></td></tr><?php endforeach; ?><?php if (!$entries): ?><tr><td colspan="6"><div class="empty-state"><strong>Belum ada aktivitas</strong><p>Log akan terisi setelah ada transaksi.</p></div></td></tr><?php endif; ?></tbody></table></div></section>
<?php require __DIR__ . '/../layout/footer.php'; ?>
