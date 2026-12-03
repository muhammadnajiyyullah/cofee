<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['kasir']);
$user = current_user();
$pdo = db();
$search = trim((string)($_GET['q'] ?? ''));
$statusBayar = in_array($_GET['status'] ?? '', ['belum', 'lunas'], true) ? (string)$_GET['status'] : 'all';
$filter = ['date' => date('Y-m-d'), 'limit' => 100];
if ($search !== '') {
    $filter['search'] = $search;
}
if ($statusBayar !== 'all') {
    $filter['status_bayar'] = $statusBayar;
}
$orders = data_orders($pdo, $filter);
$totalHariIni = array_sum(array_map(static fn(array $order): float => (float)$order['total'], $orders));
$belumBayar = count(array_filter($orders, static fn(array $order): bool => (string)($order['status_bayar'] ?? '') === 'belum'));
$lunas = count($orders) - $belumBayar;
$topbarStats = data_dashboard($pdo, 'kasir', (int)$user['id']);
$activeMenu = 'orders';
$pageTitle = 'Pesanan Hari Ini';
$pageSubtitle = 'Semua pesanan yang dibuat hari ini beserta status bayar dan tahap layanannya.';
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Kasir · Pesanan hari ini</span><h1 class="page-title">Pesanan Hari Ini</h1><p class="page-subtitle"><?= e($pageSubtitle) ?></p></div><div class="page-actions"><a class="btn btn-primary" href="<?= e(url('kasir/pesanan_baru.php')) ?>"><?= icon('plus') ?> Pesan &amp; bayar</a><a class="btn btn-ghost" href="<?= e(url('kasir/transaksi.php')) ?>"><?= icon('wallet') ?> Riwayat transaksi</a></div></div>
<div class="stats-grid">
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Pesanan hari ini</span><span class="stat-icon gold"><?= icon('receipt') ?></span></div><div class="stat-value"><?= count($orders) ?> pesanan</div><div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> <?= e(format_date_id(date('Y-m-d'), false)) ?></span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Sudah lunas</span><span class="stat-icon sage"><?= icon('check') ?></span></div><div class="stat-value"><?= $lunas ?> pesanan</div><div class="stat-foot"><span class="stat-trend"><?= icon('wallet') ?> dibayar di awal</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Belum bayar</span><span class="stat-icon clay"><?= icon('alert') ?></span></div><div class="stat-value"><?= $belumBayar ?> pesanan</div><div class="stat-foot"><span class="stat-trend"><?= icon('clock') ?> perlu pelunasan</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Nilai pesanan</span><span class="stat-icon blue"><?= icon('trend') ?></span></div><div class="stat-value"><?= e(money($totalHariIni)) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('clipboard') ?> seluruh status</span></div></article>
</div>
<section class="card mt-18">
  <div class="filter-bar">
    <form class="flex gap-9 items-center flex-wrap" method="get">
      <div class="search-box"><?= icon('search') ?><input class="form-control" name="q" value="<?= e($search) ?>" placeholder="Cari nama pelanggan, kode, atau meja"></div>
      <select class="form-select" name="status">
        <option value="all" <?= $statusBayar === 'all' ? 'selected' : '' ?>>Semua status bayar</option>
        <option value="lunas" <?= $statusBayar === 'lunas' ? 'selected' : '' ?>>Lunas</option>
        <option value="belum" <?= $statusBayar === 'belum' ? 'selected' : '' ?>>Belum bayar</option>
      </select>
      <button class="btn btn-primary btn-sm" type="submit"><?= icon('filter') ?> Cari</button>
    </form>
    <div class="filter-spacer"></div>
    <a class="btn btn-ghost btn-sm" href="<?= e(url('kasir/daftar_tagihan.php')) ?>"><?= icon('refresh') ?> Reset</a>
  </div>
  <div class="table-wrap"><table class="data-table"><thead><tr><th>Pesanan</th><th>Meja</th><th>Pelanggan</th><th>Item</th><th>Waktu</th><th>Status layanan</th><th>Pembayaran</th><th class="text-right">Total</th><th></th></tr></thead><tbody>
    <?php foreach ($orders as $order): $isPaid = (string)($order['status_bayar'] ?? '') === 'lunas'; ?>
      <tr>
        <td><div class="primary-cell"><?= e($order['kode_pesanan'] ?? '-') ?></div><div class="secondary-cell"><?= e($order['pelayan'] ?? '-') ?></div></td>
        <td><div class="table-number <?= !$order['meja'] ? 'takeaway' : '' ?>" style="width:32px;height:32px;font-size:13px"><?= $order['meja'] ? e($order['meja']) : '↗' ?></div></td>
        <td><div class="customer-cell"><span class="customer-avatar <?= e(avatar_color(order_pelanggan($order, 'anon'))) ?>"><?= e(initials(order_pelanggan($order, 'Pelanggan'))) ?></span><div><div class="primary-cell"><?= e(order_pelanggan($order)) ?></div><div class="secondary-cell"><?= e($order['tipe_pesanan'] === 'takeaway' ? 'Takeaway' : 'Makan di tempat') ?></div></div></div></td>
        <td><div class="primary-cell"><?= count($order['items'] ?? []) ?> item</div><div class="secondary-cell"><?= e(implode(', ', array_slice(array_map(static fn(array $item): string => $item['nama'], $order['items'] ?? []), 0, 2))) ?></div></td>
        <td class="muted"><?= e(relative_time($order['created_at'] ?? null)) ?></td>
        <td><span class="badge badge-<?= e(status_class((string)$order['status'])) ?>"><?= e(status_label((string)$order['status'])) ?></span></td>
        <td><span class="badge badge-<?= $isPaid ? 'paid' : 'waiting' ?>"><?= $isPaid ? 'Lunas' : 'Belum bayar' ?></span><?php if ($isPaid && !empty($order['nomor_struk'])): ?><div class="secondary-cell"><?= e($order['nomor_struk']) ?></div><?php endif; ?></td>
        <td class="text-right primary-cell"><?= e(money($order['total'] ?? 0)) ?></td>
        <td class="text-right">
          <?php if ($isPaid): ?>
            <a class="btn btn-ghost btn-sm" href="<?= e(url('kasir/struk.php?id=' . (int)$order['id'])) ?>"><?= icon('receipt') ?> Struk</a>
          <?php else: ?>
            <a class="btn btn-primary btn-sm" href="<?= e(url('kasir/proses_bayar.php?id=' . (int)$order['id'])) ?>"><?= icon('wallet') ?> Proses bayar</a>
          <?php endif; ?>
        </td>
      </tr>
    <?php endforeach; ?>
    <?php if (!$orders): ?><tr><td colspan="9"><div class="empty-state"><div class="empty-state-icon"><?= icon('receipt') ?></div><strong>Belum ada pesanan</strong><p>Pesanan hari ini akan muncul di sini setelah dibuat di kasir.</p><a class="btn btn-primary mt-14" href="<?= e(url('kasir/pesanan_baru.php')) ?>"><?= icon('plus') ?> Pesan &amp; bayar</a></div></td></tr><?php endif; ?>
  </tbody></table></div>
</section>
<?php require __DIR__ . '/../layout/footer.php'; ?>
