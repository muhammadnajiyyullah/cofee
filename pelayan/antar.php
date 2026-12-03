<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['pelayan']);
$user = current_user();
$pdo = db();
$orders = data_orders($pdo, ['statuses' => ['Siap Saji', 'Diantar'], 'limit' => 100]);
// Pesanan paling lama menunggu tampil lebih dulu.
usort($orders, static fn(array $a, array $b): int => strcmp((string)$a['created_at'], (string)$b['created_at']));
$topbarStats = data_dashboard($pdo, 'pelayan', (int)$user['id']);
$activeMenu = 'deliveries';
$pageTitle = 'Antar Pesanan';
$pageSubtitle = 'Antar pesanan yang sudah siap saji, lalu tandai selesai saat pelanggan sudah menerima.';
$signatureParts = [];
foreach ($orders as $order) {
    $signatureParts[] = 'o' . (int)$order['id'] . ':' . (string)($order['status'] ?? '');
}
foreach (data_tables($pdo) as $table) {
    $signatureParts[] = 't' . (int)$table['id'] . ':' . (string)($table['status'] ?? '') . ':' . (int)($table['order_id'] ?? 0) . ':' . (string)($table['order_status'] ?? '');
}
sort($signatureParts);
$liveSignature = md5(implode('|', $signatureParts));
$pageScript = <<<'JS'
<script>
document.querySelectorAll('[data-deliver-action]').forEach((button)=>button.addEventListener('click',async()=>{
  button.disabled=true;
  const params=new URLSearchParams();
  params.append('csrf_token',Cafe.csrf);
  params.append('order_id',button.dataset.orderId);
  params.append('status',button.dataset.deliverAction);
  try{
    const result=await Cafe.request(Cafe.api('api/ubah_status.php'),{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:params.toString()});
    Cafe.notify(result.message,'success');
    setTimeout(()=>location.reload(),400);
  }catch(error){Cafe.notify(error.message,'danger');button.disabled=false;}
}));
(function(){
  const initialSignature='__SIGNATURE__';
  if(!initialSignature) return;
  let checking=false;
  async function checkLive(){
    if(checking||document.hidden) return;
    checking=true;
    try{
      const result=await Cafe.request(Cafe.api('api/get_pelayanan.php'));
      if(result.signature && result.signature!==initialSignature) location.reload();
    }catch(error){/* diamkan, coba lagi pada interval berikutnya */}
    finally{checking=false;}
  }
  setInterval(checkLive,15000);
  document.addEventListener('visibilitychange',()=>{if(!document.hidden)checkLive();});
}());
</script>
JS;
$pageScript = str_replace('__SIGNATURE__', $liveSignature, $pageScript);
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Pelayan · Antar pesanan</span><h1 class="page-title">Antar Pesanan</h1><p class="page-subtitle"><?= e($pageSubtitle) ?></p></div><div class="page-actions"><a class="btn btn-ghost" href="<?= e(url('pelayan/meja.php')) ?>"><?= icon('table') ?> Status meja</a><span class="demo-tag"><?= icon('check') ?> <?= count($orders) ?> pesanan</span></div></div>
<div class="queue-toolbar"><div class="queue-live"><i></i><strong><?= count(array_filter($orders, static fn(array $order): bool => $order['status'] === 'Siap Saji')) ?> siap diantar</strong><span class="muted">·</span><span><?= count(array_filter($orders, static fn(array $order): bool => $order['status'] === 'Diantar')) ?> sedang diantar</span></div><button class="btn btn-ghost btn-sm" type="button" onclick="location.reload()"><?= icon('refresh') ?> Muat ulang</button></div>
<div class="order-list">
<?php foreach ($orders as $order): ?>
  <article class="order-row-card">
    <div class="table-number <?= !$order['meja'] ? 'takeaway' : '' ?>"><?= $order['meja'] ? e($order['meja']) : '↗' ?></div>
    <div class="order-row-main">
      <div class="order-row-top">
        <strong><?= e($order['kode_pesanan'] ?? '-') ?></strong>
        <span class="badge badge-<?= e(status_class((string)$order['status'])) ?>"><?= e(status_label((string)$order['status'])) ?></span>
        <?php if (($order['tipe_pesanan'] ?? '') === 'takeaway'): ?><span class="badge badge-neutral">Takeaway</span><?php endif; ?>
        <span class="badge badge-<?= (($order['status_bayar'] ?? '') === 'lunas') ? 'paid' : 'waiting' ?>"><?= (($order['status_bayar'] ?? '') === 'lunas') ? 'Lunas' : 'Belum bayar' ?></span>
      </div>
      <small><span class="customer-chip"><?= icon('user') ?><strong><?= e(order_pelanggan($order)) ?></strong></span></small>
      <small><?= e(relative_time($order['created_at'] ?? null)) ?> · <?= count($order['items'] ?? []) ?> item · <?= e($order['catatan'] ?: 'Tanpa catatan umum') ?></small>
      <div class="flex gap-6 mt-6 flex-wrap">
        <?php foreach (array_slice($order['items'] ?? [], 0, 4) as $item): ?><span class="badge badge-neutral"><?= (int)$item['qty'] ?>× <?= e($item['nama']) ?></span><?php endforeach; ?>
        <?php if (count($order['items'] ?? []) > 4): ?><span class="muted" style="font-size:9px">+<?= count($order['items']) - 4 ?> item</span><?php endif; ?>
      </div>
    </div>
    <div class="order-row-total"><strong><?= e(money($order['total'] ?? 0)) ?></strong><small>Meja <?= $order['meja'] ? e($order['meja']) : 'Takeaway' ?></small></div>
    <div class="order-row-actions">
      <?php if ($order['status'] === 'Siap Saji'): ?>
        <button class="btn btn-sage btn-sm" type="button" data-order-id="<?= (int)$order['id'] ?>" data-deliver-action="Diantar"><?= icon('arrow-right') ?> Antar ke meja</button>
      <?php elseif ($order['status'] === 'Diantar'): ?>
        <button class="btn btn-primary btn-sm" type="button" data-order-id="<?= (int)$order['id'] ?>" data-deliver-action="Selesai"><?= icon('check') ?> Tandai selesai</button>
      <?php endif; ?>
    </div>
  </article>
<?php endforeach; ?>
<?php if (!$orders): ?><section class="card"><div class="empty-state"><div class="empty-state-icon"><?= icon('check') ?></div><strong>Tidak ada pesanan untuk diantar</strong><p>Pesanan akan muncul di sini setelah dapur menandainya siap saji.</p><a class="btn btn-ghost mt-14" href="<?= e(url('pelayan/meja.php')) ?>"><?= icon('table') ?> Lihat status meja</a></div></section><?php endif; ?>
</div>
<?= $pageScript ?>
<?php require __DIR__ . '/../layout/footer.php'; ?>
