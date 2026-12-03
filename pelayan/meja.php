<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['pelayan']);
$user = current_user();
$pdo = db();

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'kosongkan') {
    require_csrf();
    $tableId = (int)($_POST['table_id'] ?? 0);
    if (!database_ready($pdo)) {
        set_flash('danger', 'Database belum tersedia.');
    } else {
        $statement = $pdo->prepare("SELECT COUNT(*) FROM pesanan WHERE meja_id = ? AND status NOT IN ('Selesai', 'Dibatalkan')");
        $statement->execute([$tableId]);
        if ((int)$statement->fetchColumn() > 0) {
            set_flash('danger', 'Meja masih memiliki pesanan aktif. Selesaikan pesanan terlebih dahulu.');
        } else {
            $pdo->prepare('UPDATE meja SET status = "tersedia", updated_at = NOW() WHERE id = ?')->execute([$tableId]);
            catat_aktivitas($pdo, null, (int)$user['id'], 'Kosongkan meja', 'terisi', 'tersedia', 'Meja #' . $tableId . ' dilepas oleh ' . $user['name']);
            set_flash('success', 'Meja berhasil ditandai tersedia.');
        }
    }
    redirect('pelayan/meja.php');
}

$tables = data_tables($pdo);
$topbarStats = data_dashboard($pdo, 'pelayan', (int)$user['id']);
$activeMenu = 'tables';
$pageTitle = 'Status Meja';
$pageSubtitle = 'Pantau meja kosong dan terisi, antar pesanan, lalu lepaskan meja setelah selesai.';
$terisi = count(array_filter($tables, static fn(array $table): bool => $table['status'] === 'terisi'));
$tersedia = count($tables) - $terisi;
$pageScript = <<<'JS'
<script>
document.querySelectorAll('[data-table-action]').forEach((button)=>button.addEventListener('click',async()=>{
  button.disabled=true;
  const params=new URLSearchParams();
  params.append('csrf_token',Cafe.csrf);
  params.append('order_id',button.dataset.orderId);
  params.append('status',button.dataset.tableAction);
  try{
    const result=await Cafe.request(Cafe.api('api/ubah_status.php'),{method:'POST',headers:{'Content-Type':'application/x-www-form-urlencoded'},body:params.toString()});
    Cafe.notify(result.message,'success');
    setTimeout(()=>location.reload(),400);
  }catch(error){Cafe.notify(error.message,'danger');button.disabled=false;}
}));
</script>
JS;
$liveOrders = data_orders($pdo, ['statuses' => ['Siap Saji', 'Diantar'], 'limit' => 100]);
$signatureParts = [];
foreach ($liveOrders as $liveOrder) {
    $signatureParts[] = 'o' . (int)$liveOrder['id'] . ':' . (string)($liveOrder['status'] ?? '');
}
foreach ($tables as $table) {
    $signatureParts[] = 't' . (int)$table['id'] . ':' . (string)($table['status'] ?? '') . ':' . (int)($table['order_id'] ?? 0) . ':' . (string)($table['order_status'] ?? '');
}
sort($signatureParts);
$liveSignature = md5(implode('|', $signatureParts));
$pageScript .= <<<'JS'
<script>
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
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Pelayan · Meja</span><h1 class="page-title">Status Meja</h1><p class="page-subtitle"><?= e($pageSubtitle) ?></p></div><div class="page-actions"><a class="btn btn-ghost" href="<?= e(url('pelayan/antar.php')) ?>"><?= icon('receipt') ?> Antar pesanan</a><span class="demo-tag"><?= icon('table') ?> <?= $tersedia ?> tersedia · <?= $terisi ?> terisi</span></div></div>
<div class="stats-grid">
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Meja tersedia</span><span class="stat-icon sage"><?= icon('table') ?></span></div><div class="stat-value"><?= $tersedia ?> meja</div><div class="stat-foot"><span class="stat-trend"><?= icon('check') ?> siap dipakai</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Meja terisi</span><span class="stat-icon clay"><?= icon('users') ?></span></div><div class="stat-value"><?= $terisi ?> meja</div><div class="stat-foot"><span class="stat-trend"><?= icon('clock') ?> sedang dilayani</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Siap diantar</span><span class="stat-icon gold"><?= icon('receipt') ?></span></div><div class="stat-value"><?= (int)($topbarStats['ready_orders'] ?? 0) ?> pesanan</div><div class="stat-foot"><span class="stat-trend"><?= icon('arrow-right') ?> ke meja</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Sedang diantar</span><span class="stat-icon blue"><?= icon('arrow-right') ?></span></div><div class="stat-value"><?= (int)($topbarStats['delivery_orders'] ?? 0) ?> pesanan</div><div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> menuju meja</span></div></article>
</div>
<section class="card mt-18">
  <div class="card-header"><div><h3>Denah meja</h3><p>Klik aksi pada meja untuk mengantar atau menyelesaikan pesanan.</p></div><span class="badge badge-ready">Live</span></div>
  <div class="card-body">
    <div class="table-grid table-detail-grid">
      <?php foreach ($tables as $table): $occupied = $table['status'] === 'terisi'; $orderStatus = (string)($table['order_status'] ?? ''); ?>
        <article class="table-card table-card-detail <?= $occupied ? 'occupied' : '' ?>">
          <span><?= e($table['nomor']) ?></span>
          <small><?= $occupied ? 'Terisi' : 'Tersedia' ?></small>
          <?php if ($table['order_id']): ?>
            <div class="table-order-meta">
              <small><?= e(order_pelanggan(['nama_pelanggan' => $table['order_pelanggan'] ?? ''])) ?></small>
              <small><?= e($table['order_kode'] ?? '-') ?> · <?= e(status_label($orderStatus)) ?></small>
              <small><?= e(money($table['order_total'] ?? 0)) ?> · <?= (($table['order_status_bayar'] ?? '') === 'lunas') ? 'Lunas' : 'Belum bayar' ?></small>
            </div>
            <div class="table-order-actions">
              <?php if ($orderStatus === 'Siap Saji'): ?>
                <button class="btn btn-sage btn-sm" type="button" data-order-id="<?= (int)$table['order_id'] ?>" data-table-action="Diantar"><?= icon('arrow-right') ?> Antar</button>
              <?php elseif ($orderStatus === 'Diantar'): ?>
                <button class="btn btn-primary btn-sm" type="button" data-order-id="<?= (int)$table['order_id'] ?>" data-table-action="Selesai"><?= icon('check') ?> Selesai</button>
              <?php else: ?>
                <span class="badge badge-<?= e(status_class($orderStatus)) ?>"><?= e(status_label($orderStatus)) ?></span>
              <?php endif; ?>
            </div>
          <?php elseif ($occupied): ?>
            <form method="post" data-confirm="Tandai meja ini kosong?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="kosongkan"><input type="hidden" name="table_id" value="<?= (int)$table['id'] ?>"><button class="btn btn-ghost btn-sm mt-6" type="submit"><?= icon('refresh') ?> Kosongkan</button></form>
          <?php else: ?>
            <small class="muted">Siap menerima tamu</small>
          <?php endif; ?>
        </article>
      <?php endforeach; ?>
      <?php if (!$tables): ?><p class="muted">Belum ada meja. Tambahkan melalui database.</p><?php endif; ?>
    </div>
  </div>
</section>
<?= $pageScript ?>
<?php require __DIR__ . '/../layout/footer.php'; ?>
