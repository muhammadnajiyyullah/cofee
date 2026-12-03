<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['kasir']);
$user = current_user();
$pdo = db();
$pdoReady = database_ready($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');
    if (!$pdoReady) {
        set_flash('danger', 'Database belum tersedia. Shift tidak dapat diproses.');
        redirect('kasir/shift.php');
    }
    $active = shift_active($pdo, (int)$user['id']);

    if ($action === 'open') {
        if ($active) {
            set_flash('info', 'Masih ada shift terbuka. Tutup shift berjalan terlebih dahulu.');
            redirect('kasir/shift.php');
        }
        $saldoAwal = max(0, (float)($_POST['saldo_awal'] ?? 0));
        $catatan = trim((string)($_POST['catatan'] ?? ''));
        $ok = db_exec("INSERT INTO shift_kasir (kasir_id, saldo_awal, catatan, status) VALUES (?, ?, ?, 'buka')", [
            (int)$user['id'], $saldoAwal, $catatan !== '' ? substr($catatan, 0, 255) : null,
        ]);
        if ($ok) {
            log_aktivitas($pdo, (int)$user['id'], 'shift', 'Buka shift', 'shift#' . (int)$pdo->lastInsertId(), 'Saldo awal ' . money($saldoAwal));
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Shift dibuka. Selamat bekerja.' : 'Shift gagal dibuka.');
        redirect('kasir/shift.php');
    }

    if ($action === 'close') {
        if (!$active) {
            set_flash('info', 'Tidak ada shift yang sedang terbuka.');
            redirect('kasir/shift.php');
        }
        $summary = shift_summary($pdo, $active);
        $saldoFisik = max(0, (float)($_POST['saldo_akhir_fisik'] ?? 0));
        $catatan = trim((string)($_POST['catatan'] ?? ''));
        $selisih = $saldoFisik - (float)$summary['saldo_akhir_sistem'];
        try {
            $pdo->prepare("UPDATE shift_kasir
                           SET selesai = NOW(), total_tunai = ?, total_qris = ?, total_transfer = ?,
                               total_refund = ?, saldo_akhir_sistem = ?, saldo_akhir_fisik = ?,
                               selisih = ?, catatan = ?, status = 'tutup'
                           WHERE id = ?")
                ->execute([
                    $summary['total_tunai'], $summary['total_qris'], $summary['total_transfer'],
                    $summary['total_refund'], $summary['saldo_akhir_sistem'], $saldoFisik,
                    $selisih, $catatan !== '' ? substr($catatan, 0, 255) : null, (int)$active['id'],
                ]);
            log_aktivitas($pdo, (int)$user['id'], 'shift', 'Tutup shift', 'shift#' . (int)$active['id'],
                'Sistem ' . money($summary['saldo_akhir_sistem']) . ' · fisik ' . money($saldoFisik) . ' · selisih ' . money($selisih));
            set_flash('success', 'Shift ditutup. Selisih kas: ' . money($selisih) . '.');
        } catch (Throwable $exception) {
            set_flash('danger', pesan_exception($exception, 'Shift gagal ditutup.'));
        }
        redirect('kasir/shift.php');
    }
}

$active = $pdoReady ? shift_active($pdo, (int)$user['id']) : null;
$summary = $active ? shift_summary($pdo, $active) : null;
$history = $pdoReady
    ? db_all('SELECT s.*, u.nama AS kasir_nama FROM shift_kasir s JOIN users u ON u.id = s.kasir_id ORDER BY s.id DESC LIMIT 20')
    : [];
$todayPayments = $pdoReady
    ? db_one("SELECT COUNT(*) AS transaksi, COALESCE(SUM(p.total),0) AS total
              FROM pembayaran pay JOIN pesanan p ON p.id = pay.pesanan_id
              WHERE pay.kasir_id = ? AND DATE(pay.waktu_bayar) = CURDATE()", [(int)$user['id']]) ?: ['transaksi' => 0, 'total' => 0]
    : ['transaksi' => 0, 'total' => 0];
$topbarStats = data_dashboard($pdo, 'kasir', (int)$user['id']);
$activeMenu = 'shift';
$pageTitle = 'Shift Kasir';
$pageSubtitle = 'Buka shift di awal, tutup di akhir, dan pastikan kas fisik sesuai sistem.';
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Cashier · cash control</span><h1 class="page-title">Shift Kasir</h1><p class="page-subtitle">Semua pembayaran otomatis masuk ke shift yang sedang terbuka.</p></div><div class="page-actions"><span class="badge badge-<?= $active ? 'ready' : 'cancelled' ?>"><?= $active ? 'Shift terbuka' : 'Shift tertutup' ?></span></div></div>

<div class="stats-grid">
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Transaksi hari ini</span><span class="stat-icon sage"><?= icon('receipt') ?></span></div><div class="stat-value"><?= (int)$todayPayments['transaksi'] ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('wallet') ?> <?= e(money($todayPayments['total'])) ?></span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Tunai shift</span><span class="stat-icon clay"><?= icon('wallet') ?></span></div><div class="stat-value"><?= e(money($summary['total_tunai'] ?? 0)) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('trend-down') ?> refund <?= e(money($summary['refund_tunai'] ?? 0)) ?></span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">QRIS / Transfer</span><span class="stat-icon gold"><?= icon('phone') ?></span></div><div class="stat-value"><?= e(money(($summary['total_qris'] ?? 0) + ($summary['total_transfer'] ?? 0))) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> non-tunai</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Kas sistem</span><span class="stat-icon blue"><?= icon('receipt') ?></span></div><div class="stat-value"><?= e(money($summary['saldo_akhir_sistem'] ?? 0)) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('lock') ?> saldo awal <?= e(money($summary['saldo_awal'] ?? 0)) ?></span></div></article>
</div>

<div class="content-grid half mb-18">
  <?php if ($active): ?>
  <section class="card">
    <div class="card-header"><div><h3>Shift berjalan</h3><p>Dibuka <?= e(format_date_id($active['mulai'] ?? null)) ?></p></div><span class="badge badge-ready">LIVE</span></div>
    <div class="card-body">
      <div class="bill-summary">
        <div class="bill-summary-row"><span>Saldo awal</span><strong><?= e(money($summary['saldo_awal'])) ?></strong></div>
        <div class="bill-summary-row"><span>Tunai diterima</span><strong><?= e(money($summary['total_tunai'])) ?></strong></div>
        <div class="bill-summary-row"><span>Refund tunai</span><strong>−<?= e(money($summary['refund_tunai'])) ?></strong></div>
        <div class="bill-summary-row"><span>QRIS</span><strong><?= e(money($summary['total_qris'])) ?></strong></div>
        <div class="bill-summary-row"><span>Transfer</span><strong><?= e(money($summary['total_transfer'])) ?></strong></div>
        <div class="bill-summary-row grand"><span>Kas seharusnya</span><strong><?= e(money($summary['saldo_akhir_sistem'])) ?></strong></div>
      </div>
    </div>
  </section>
  <section class="card">
    <div class="card-header"><div><h3>Tutup shift</h3><p>Hitung uang fisik di laci kasir.</p></div><?= icon('lock') ?></div>
    <div class="card-body">
      <form method="post" data-confirm="Tutup shift sekarang? Pembayaran berikutnya akan masuk shift baru.">
        <?= csrf_input() ?><input type="hidden" name="action" value="close">
        <div class="form-group"><label class="form-label" for="saldoFisik">Uang fisik di kasir (Rp)</label><input class="form-control" id="saldoFisik" name="saldo_akhir_fisik" type="number" min="0" step="500" value="<?= e((string)(float)$summary['saldo_akhir_sistem']) ?>" required></div>
        <div class="form-group"><label class="form-label" for="catatanTutup">Catatan</label><textarea class="form-control" id="catatanTutup" name="catatan" rows="2" placeholder="Opsional, misalnya alasan selisih."></textarea></div>
        <button class="btn btn-danger btn-block mt-14" type="submit"><?= icon('lock') ?> Tutup shift</button>
      </form>
    </div>
  </section>
  <?php else: ?>
  <section class="card">
    <div class="card-header"><div><h3>Buka shift baru</h3><p>Masukkan modal awal di laci kasir.</p></div><?= icon('clock') ?></div>
    <div class="card-body">
      <form method="post">
        <?= csrf_input() ?><input type="hidden" name="action" value="open">
        <div class="form-group"><label class="form-label" for="saldoAwal">Saldo awal / modal (Rp)</label><input class="form-control" id="saldoAwal" name="saldo_awal" type="number" min="0" step="500" value="0" required></div>
        <div class="form-group"><label class="form-label" for="catatanBuka">Catatan</label><textarea class="form-control" id="catatanBuka" name="catatan" rows="2" placeholder="Opsional"></textarea></div>
        <button class="btn btn-primary btn-block mt-14" type="submit"><?= icon('check') ?> Buka shift</button>
      </form>
    </div>
  </section>
  <section class="card"><div class="empty-state" style="padding:36px 20px"><div class="empty-state-icon"><?= icon('wallet') ?></div><strong>Belum ada shift terbuka</strong><p>Transaksi pertama hari ini akan membuat shift otomatis dengan saldo awal 0 bila Anda belum membukanya. Tetap disarankan membuka shift agar kas awal tercatat.</p></div></section>
  <?php endif; ?>
</div>

<section class="card">
  <div class="card-header"><div><h3>Riwayat shift</h3><p>20 shift terakhir seluruh kasir</p></div><button class="btn btn-ghost btn-sm" type="button" data-print><?= icon('printer') ?> Cetak</button></div>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Kasir</th><th>Mulai</th><th>Selesai</th><th>Tunai</th><th>Non-tunai</th><th>Refund</th><th>Kas sistem</th><th>Fisik</th><th>Selisih</th><th>Status</th></tr></thead><tbody>
    <?php foreach ($history as $row): ?><tr>
      <td><strong><?= e($row['kasir_nama']) ?></strong></td>
      <td class="muted"><?= e(format_date_id($row['mulai'] ?? null, true)) ?></td>
      <td class="muted"><?= e($row['selesai'] ? format_date_id($row['selesai'], true) : '-') ?></td>
      <td><?= e(money($row['total_tunai'])) ?></td>
      <td><?= e(money((float)$row['total_qris'] + (float)$row['total_transfer'])) ?></td>
      <td><?= e(money($row['total_refund'])) ?></td>
      <td><?= e(money($row['saldo_akhir_sistem'])) ?></td>
      <td><?= e(money($row['saldo_akhir_fisik'])) ?></td>
      <td><strong style="color:<?= abs((float)$row['selisih']) > 0.5 ? 'var(--danger,#c0392b)' : 'inherit' ?>"><?= e(money($row['selisih'])) ?></strong></td>
      <td><span class="badge badge-<?= ($row['status'] ?? '') === 'buka' ? 'ready' : 'neutral' ?>"><?= e(ucfirst((string)$row['status'])) ?></span></td>
    </tr><?php endforeach; ?>
    <?php if (!$history): ?><tr><td colspan="10"><div class="empty-state"><strong>Belum ada riwayat shift</strong><p>Buka shift untuk mulai mencatat.</p></div></td></tr><?php endif; ?>
  </tbody></table></div>
</section>
<?php require __DIR__ . '/../layout/footer.php'; ?>
