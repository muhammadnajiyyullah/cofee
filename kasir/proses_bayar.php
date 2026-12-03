<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['kasir']);
$user = current_user();
$pdo = db();
$orderId = (int)($_GET['id'] ?? $_POST['order_id'] ?? 0);
$order = $orderId > 0 ? data_order($pdo, $orderId) : null;
if (!$order) {
    set_flash('danger', 'Pesanan tidak ditemukan.');
    redirect('kasir/daftar_tagihan.php');
}
if ((string)($order['status'] ?? '') === 'Dibatalkan') {
    set_flash('danger', 'Pesanan sudah dibatalkan dan tidak dapat dibayar.');
    redirect('kasir/daftar_tagihan.php');
}
$isPaid = (string)($order['status_bayar'] ?? '') === 'lunas';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$isPaid) {
    require_csrf();
    $method = in_array($_POST['metode'] ?? '', ['tunai', 'qris', 'transfer'], true) ? (string)$_POST['metode'] : 'tunai';
    $paid = (float)($_POST['jumlah_bayar'] ?? 0);
    $total = (float)$order['total'];
    if ($method === 'tunai' && $paid < $total) {
        set_flash('danger', 'Jumlah uang tunai yang diterima kurang dari total tagihan.');
        redirect('kasir/proses_bayar.php?id=' . $orderId);
    }
    if ($method !== 'tunai') {
        $paid = $total;
    }
    try {
        $pdo->beginTransaction();
        $statement = $pdo->prepare('SELECT * FROM pesanan WHERE id = ? FOR UPDATE');
        $statement->execute([$orderId]);
        $locked = $statement->fetch();
        if (!$locked) {
            throw new RuntimeException('Pesanan tidak ditemukan.');
        }
        if ((string)$locked['status'] === 'Dibatalkan') {
            throw new RuntimeException('Pesanan sudah dibatalkan.');
        }
        if ((string)($locked['status_bayar'] ?? 'belum') === 'lunas') {
            throw new RuntimeException('Pesanan sudah lunas.');
        }
        $total = (float)$locked['total'];
        if ($method === 'tunai' && $paid < $total) {
            throw new RuntimeException('Uang tunai yang diterima kurang dari total pesanan.');
        }
        if ($method !== 'tunai') {
            $paid = $total;
        }
        $struk = next_nomor_struk($pdo);
        $shiftId = shift_ensure($pdo, (int)$user['id']);
        $payment = $pdo->prepare('INSERT INTO pembayaran (pesanan_id, kasir_id, shift_id, nomor_struk, metode, jumlah_bayar, kembalian) VALUES (?, ?, ?, ?, ?, ?, ?)');
        $payment->execute([$orderId, (int)$user['id'], $shiftId, $struk, $method, $paid, max(0, $paid - $total)]);
        $pdo->prepare('UPDATE pesanan SET status_bayar = "lunas" WHERE id = ?')->execute([$orderId]);
        shift_sync($pdo, $shiftId);
        catat_aktivitas($pdo, $orderId, (int)$user['id'], 'Pelunasan', (string)$locked['status_bayar'], 'lunas', strtoupper($method) . ' ' . money($paid));
        $pdo->commit();
        set_flash('success', 'Pembayaran berhasil dikonfirmasi. Struk siap dicetak.');
        redirect('kasir/struk.php?id=' . $orderId);
    } catch (Throwable $exception) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        set_flash('danger', pesan_exception($exception, 'Pembayaran gagal diproses.'));
        redirect('kasir/proses_bayar.php?id=' . $orderId);
    }
}

$topbarStats = data_dashboard($pdo, 'kasir', (int)$user['id']);
$activeMenu = 'orders';
$pageTitle = 'Proses Pembayaran';
$pageSubtitle = 'Periksa rincian pesanan, konfirmasi metode, lalu terbitkan struk.';
$paymentMethod = (string)($_POST['metode'] ?? 'tunai');
$qrisImage = trim((string)(cafe_settings($pdo)['qris_image'] ?? ''));
$pageScript = <<<'JS'
<script>
(function(){
 const total=__TOTAL__, input=document.getElementById('paidAmount'), change=document.getElementById('changeAmount'), warning=document.getElementById('changeWarning');
 const cashBox=document.getElementById('cashBox'), qrisPreview=document.getElementById('qrisPreview');
 function update(){const value=Number(input?.value||0);if(change)change.textContent=Cafe.money(Math.max(0,value-total));if(warning)warning.textContent=value>0&&value<total?'Uang diterima masih kurang dari total.':'';}
 function selectedMethod(){return document.querySelector('input[name="metode"]:checked')?.value||'tunai';}
 function syncMethod(){
   const method=selectedMethod();
   if(cashBox) cashBox.hidden=method!=='tunai';
   if(qrisPreview) qrisPreview.hidden=method!=='qris';
   if(method!=='tunai' && input) input.value=total;
   update();
 }
 input?.addEventListener('input',update);
 document.querySelectorAll('input[name="metode"]').forEach((radio)=>radio.addEventListener('change',syncMethod));
 document.querySelectorAll('[data-quick-set]').forEach((btn)=>btn.addEventListener('click',()=>{if(input){input.value=btn.dataset.quickSet;update();}}));
 syncMethod();
}());
</script>
JS;
$pageScript = str_replace('__TOTAL__', (string)(float)($order['total'] ?? 0), $pageScript);
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Kasir · Pelunasan</span><h1 class="page-title">Proses Pembayaran</h1><p class="page-subtitle">Pesanan <span class="order-code"><?= e($order['kode_pesanan'] ?? '-') ?></span> · <?= $order['meja'] ? 'Meja ' . e($order['meja']) : 'Takeaway' ?> · Pelanggan <strong><?= e(order_pelanggan($order)) ?></strong></p></div><div class="page-actions"><a class="btn btn-ghost" href="<?= e(url('kasir/daftar_tagihan.php')) ?>"><?= icon('arrow-right') ?> Kembali</a></div></div>
<?php if ($isPaid): ?>
  <section class="card"><div class="empty-state"><div class="empty-state-icon"><?= icon('check') ?></div><strong>Pesanan sudah lunas</strong><p>Pembayaran <?= e($order['payment']['nomor_struk'] ?? 'sudah tercatat') ?> telah dikonfirmasi.</p><a class="btn btn-primary mt-14" href="<?= e(url('kasir/struk.php?id=' . $orderId)) ?>"><?= icon('receipt') ?> Buka struk</a></div></section>
<?php else: ?>
<div class="payment-layout">
  <section class="card bill-card">
    <div class="bill-head"><div><span class="eyebrow" style="color:var(--gold)">Tagihan</span><h2>Rincian pesanan</h2><p><span class="customer-chip"><?= icon('user') ?><strong><?= e(order_pelanggan($order)) ?></strong></span></p><p><?= e(relative_time($order['created_at'] ?? null)) ?> · <?= e($order['pelayan'] ?? 'Kasir') ?></p></div><div class="bill-total-badge"><small>Total</small><strong><?= e(money($order['total'])) ?></strong></div></div>
    <div class="bill-items"><?php foreach ($order['items'] ?? [] as $item): ?><div class="bill-item"><span class="bill-item-qty"><?= (int)$item['qty'] ?>×</span><div class="bill-item-copy"><strong><?= e($item['nama']) ?></strong><small><?= e(money($item['harga_satuan'])) ?> / item<?= ($item['catatan_item'] ?? '') ? ' · ' . e($item['catatan_item']) : '' ?></small></div><strong class="bill-item-price"><?= e(money($item['subtotal'])) ?></strong></div><?php endforeach; ?></div>
    <div class="bill-summary"><div class="bill-summary-row"><span>Subtotal</span><strong><?= e(money($order['subtotal'] ?? $order['total'])) ?></strong></div><?php if ((float)($order['diskon_nominal'] ?? 0) > 0): ?><div class="bill-summary-row"><span>Diskon<?= (float)($order['diskon_persen'] ?? 0) > 0 ? ' (' . e((string)(float)$order['diskon_persen']) . '%)' : '' ?></span><strong style="color:var(--danger,#c0392b)">−<?= e(money($order['diskon_nominal'])) ?></strong></div><?php endif; ?><?php if ((float)($order['service_nominal'] ?? 0) > 0): ?><div class="bill-summary-row"><span>Service<?= (float)($order['service_persen'] ?? 0) > 0 ? ' (' . e((string)(float)$order['service_persen']) . '%)' : '' ?></span><strong><?= e(money($order['service_nominal'])) ?></strong></div><?php endif; ?><?php if ((float)($order['pajak_nominal'] ?? 0) > 0): ?><div class="bill-summary-row"><span>Pajak<?= (float)($order['pajak_persen'] ?? 0) > 0 ? ' (' . e((string)(float)$order['pajak_persen']) . '%)' : '' ?></span><strong><?= e(money($order['pajak_nominal'])) ?></strong></div><?php endif; ?><div class="bill-summary-row grand"><span>Total tagihan</span><strong><?= e(money($order['total'])) ?></strong></div></div>
  </section>
  <section class="card">
    <div class="card-header"><div><h3>Konfirmasi pembayaran</h3><p>Pilih metode yang digunakan pelanggan</p></div><span class="badge badge-ready"><?= icon('lock') ?> Aman</span></div>
    <div class="card-body">
      <form method="post">
        <?= csrf_input() ?><input type="hidden" name="order_id" value="<?= $orderId ?>">
        <div class="method-list">
          <div class="method-option"><input id="methodCash" type="radio" name="metode" value="tunai" <?= $paymentMethod === 'tunai' ? 'checked' : '' ?>><label for="methodCash"><span class="method-icon"><?= icon('wallet') ?></span><span class="method-copy"><strong>Tunai</strong><small>Bayar di kasir</small></span></label></div>
          <div class="method-option"><input id="methodQris" type="radio" name="metode" value="qris" <?= $paymentMethod === 'qris' ? 'checked' : '' ?>><label for="methodQris"><span class="method-icon"><?= icon('phone') ?></span><span class="method-copy"><strong>QRIS</strong><small>Pindai kode QR</small></span></label></div>
          <div class="method-option"><input id="methodTransfer" type="radio" name="metode" value="transfer" <?= $paymentMethod === 'transfer' ? 'checked' : '' ?>><label for="methodTransfer"><span class="method-icon"><?= icon('store') ?></span><span class="method-copy"><strong>Transfer</strong><small>Transfer bank</small></span></label></div>
        </div>
        <div id="qrisPreview" class="qris-preview" hidden>
          <?php if ($qrisImage !== ''): ?>
            <img src="<?= e(image_url($qrisImage)) ?>" alt="Kode QRIS cafe">
            <div class="qris-preview-copy"><strong>Tunjukkan kode ini ke pelanggan</strong><small>Setelah pembayaran diterima, konfirmasi di bawah untuk menerbitkan struk.</small></div>
          <?php else: ?>
            <div class="qris-empty"><?= icon('alert') ?><span>Belum ada gambar QRIS. Hubungi Owner untuk mengunggahnya di Pengaturan Cafe.</span></div>
          <?php endif; ?>
        </div>
        <div id="cashBox" class="cash-box mt-14"><label class="form-label" for="paidAmount">Uang diterima</label><div class="cash-input-row"><input class="form-control" id="paidAmount" name="jumlah_bayar" type="number" min="0" step="500" inputmode="numeric" value="<?= e((string)(float)$order['total']) ?>" required><button class="btn btn-ghost btn-sm" type="button" data-quick-set="<?= e((string)(float)$order['total']) ?>">Uang pas</button></div><div class="cash-quick"><button type="button" data-quick-set="50000">50rb</button><button type="button" data-quick-set="100000">100rb</button><button type="button" data-quick-set="150000">150rb</button><button type="button" data-quick-set="200000">200rb</button></div><div class="cash-change">Kembalian <strong id="changeAmount">Rp0</strong></div><small class="text-danger" id="changeWarning"></small></div>
        <button class="btn btn-primary btn-block mt-18" type="submit"><?= icon('check') ?> Konfirmasi pembayaran</button>
      </form>
    </div>
  </section>
</div>
<?= $pageScript ?>
<?php endif; ?>
<?php require __DIR__ . '/../layout/footer.php'; ?>
