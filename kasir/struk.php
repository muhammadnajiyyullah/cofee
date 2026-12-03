<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
// Struk memuat data pembayaran pelanggan, jadi hanya kasir/admin/Owner yang
// boleh membukanya. Pelayan tidak lagi dapat mengintip struk lewat URL ?id=N.
wajib_role(['kasir', 'admin']);
$user = current_user();
$pdo = db();
$orderId = (int)($_GET['id'] ?? 0);
$order = $orderId > 0 ? data_order($pdo, $orderId) : null;
if (!$order) {
    set_flash('danger', 'Data struk tidak ditemukan.');
    redirect('dashboard.php');
}
$payment = $order['payment'] ?? null;
$settings = cafe_settings($pdo);
$refundNominal = (float)($payment['refund_nominal'] ?? 0);
$statusBayar = (string)($order['status_bayar'] ?? 'belum');
$subtotal = (float)($order['subtotal'] ?? $order['total'] ?? 0);
if ($subtotal <= 0) {
    $subtotal = (float)($order['total'] ?? 0);
}
$topbarStats = data_dashboard($pdo, (string)$user['role'], (int)$user['id']);
$activeMenu = $user['role'] === 'kasir' ? 'bills' : 'dashboard';
$pageTitle = 'Struk Pembayaran';
$pageSubtitle = 'Bukti transaksi berformat thermal, siap dicetak atau disimpan.';
require __DIR__ . '/../layout/header.php';
?>
<div class="receipt-page"><div class="receipt-toolbar"><div><span class="eyebrow">Payment proof · <?= e($payment['nomor_struk'] ?? 'BELUM DIBAYAR') ?></span><h1 class="page-title" style="font-size:2rem">Struk siap dicetak</h1><p class="page-subtitle">Simpan nomor struk sebagai bukti pembayaran pelanggan.</p></div><div class="page-actions"><a class="btn btn-ghost" href="<?= e(url('kasir/daftar_tagihan.php')) ?>"><?= icon('arrow-right') ?> Kembali</a><button class="btn btn-primary" type="button" data-print><?= icon('printer') ?> Cetak struk</button></div></div>
<div class="receipt-paper"><div class="receipt-brand"><?= cafe_logo_html('receipt-logo') ?><strong><?= e((string)$settings['nama_cafe']) ?></strong><span>CAFE · COFFEE · COMMUNITY</span><?php if (($settings['alamat'] ?? '') !== ''): ?><span><?= e((string)$settings['alamat']) ?><?= ($settings['telepon'] ?? '') !== '' ? ' · ' . e((string)$settings['telepon']) : '' ?></span><?php endif; ?></div>
<div class="receipt-meta"><div><span>No. struk</span><strong><?= e($payment['nomor_struk'] ?? '-') ?></strong></div><div><span>Waktu</span><strong><?= e(format_date_id($payment['waktu_bayar'] ?? ($order['created_at'] ?? null))) ?></strong></div><div><span>Pesanan</span><strong><?= e($order['kode_pesanan'] ?? '-') ?></strong></div><div><span>Pelanggan</span><strong><?= e(order_pelanggan($order)) ?></strong></div><div><span>Kasir</span><strong><?= e($payment['kasir_nama'] ?? $user['name']) ?></strong></div><?php if ($statusBayar === 'refund'): ?><div><span>Status</span><strong>REFUND</strong></div><?php endif; ?></div>
<div class="receipt-items"><?php foreach ($order['items'] ?? [] as $item): ?><div class="receipt-line"><span><?= (int)$item['qty'] ?>× <?= e($item['nama']) ?><small><?= e(money($item['harga_satuan'])) ?> / item<?= ($item['catatan_item'] ?? '') ? ' · ' . e($item['catatan_item']) : '' ?></small></span><strong><?= e(money($item['subtotal'])) ?></strong></div><?php endforeach; ?></div>
<div class="receipt-summary">
  <div class="receipt-line"><span>Subtotal</span><strong><?= e(money($subtotal)) ?></strong></div>
  <?php if ((float)($order['diskon_nominal'] ?? 0) > 0): ?><div class="receipt-line"><span>Diskon<?= (float)($order['diskon_persen'] ?? 0) > 0 ? ' (' . e((string)(float)$order['diskon_persen']) . '%)' : '' ?></span><strong>−<?= e(money($order['diskon_nominal'])) ?></strong></div><?php endif; ?>
  <?php if ((float)($order['service_nominal'] ?? 0) > 0): ?><div class="receipt-line"><span>Service<?= (float)($order['service_persen'] ?? 0) > 0 ? ' (' . e((string)(float)$order['service_persen']) . '%)' : '' ?></span><strong><?= e(money($order['service_nominal'])) ?></strong></div><?php endif; ?>
  <?php if ((float)($order['pajak_nominal'] ?? 0) > 0): ?><div class="receipt-line"><span>Pajak<?= (float)($order['pajak_persen'] ?? 0) > 0 ? ' (' . e((string)(float)$order['pajak_persen']) . '%)' : '' ?></span><strong><?= e(money($order['pajak_nominal'])) ?></strong></div><?php endif; ?>
</div>
<div class="receipt-total"><span>TOTAL</span><strong><?= e(money($order['total'] ?? 0)) ?></strong></div>
<?php if ($payment): ?><div class="receipt-payment"><div><span>Metode</span><strong><?= e(strtoupper((string)($payment['metode'] ?? '-'))) ?></strong></div><div><span>Bayar</span><strong><?= e(money($payment['jumlah_bayar'] ?? 0)) ?></strong></div><div><span>Kembalian</span><strong><?= e(money($payment['kembalian'] ?? 0)) ?></strong></div><?php if ($refundNominal > 0): ?><div><span>Refund</span><strong>−<?= e(money($refundNominal)) ?></strong></div><?php endif; ?></div><?php else: ?><div class="receipt-payment"><div><span>Status</span><strong>BELUM DIBAYAR</strong></div></div><?php endif; ?>
<?php if ($refundNominal > 0): ?><div class="receipt-foot" style="border-top:1px dashed #bbb"><strong>Dana dikembalikan <?= e(money($refundNominal)) ?></strong><?php if (!empty($payment['refund_alasan'])): ?><br><small><?= e((string)$payment['refund_alasan']) ?></small><?php endif; ?><?php if (!empty($payment['refunded_at'])): ?><br><small><?= e(format_date_id((string)$payment['refunded_at'])) ?></small><?php endif; ?></div><?php endif; ?>
<div class="receipt-foot"><?= nl2br(e((string)($settings['footer_struk'] ?? 'Terima kasih sudah singgah.'))) ?></div></div></div>
<?php require __DIR__ . '/../layout/footer.php'; ?>
