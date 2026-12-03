<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['admin']);
$user = current_user();
$pdo = db();
$pdoReady = database_ready($pdo);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if (!$pdoReady) {
        set_flash('danger', 'Database belum tersedia. Perubahan tidak dapat disimpan.');
        redirect('admin/meja.php');
    }

    if ($action === 'table_save') {
        $id = (int)($_POST['table_id'] ?? 0);
        $nomor = trim((string)($_POST['nomor'] ?? ''));
        $kapasitas = min(99, max(1, (int)($_POST['kapasitas'] ?? 4)));
        $status = ($_POST['status'] ?? 'tersedia') === 'terisi' ? 'terisi' : 'tersedia';
        if ($nomor === '') {
            set_flash('danger', 'Nomor meja wajib diisi.');
            redirect('admin/meja.php');
        }
        $duplicate = db_one('SELECT id FROM meja WHERE nomor = ? AND id <> ? LIMIT 1', [$nomor, $id]);
        if ($duplicate) {
            set_flash('danger', 'Nomor meja ' . $nomor . ' sudah dipakai.');
            redirect('admin/meja.php');
        }
        if ($id > 0) {
            $ok = db_exec('UPDATE meja SET nomor=?, kapasitas=?, status=?, updated_at=NOW() WHERE id=?', [$nomor, $kapasitas, $status, $id]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'meja', 'Ubah meja', 'meja#' . $id, 'Meja ' . $nomor . ' · ' . $kapasitas . ' kursi');
            }
        } else {
            $ok = db_exec('INSERT INTO meja (nomor, kapasitas, status, updated_at) VALUES (?, ?, ?, NOW())', [$nomor, $kapasitas, $status]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'meja', 'Tambah meja', 'meja#' . (int)$pdo->lastInsertId(), 'Meja ' . $nomor);
            }
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Data meja berhasil disimpan.' : 'Data meja gagal disimpan.');
        redirect('admin/meja.php');
    }

    if ($action === 'table_delete') {
        $id = (int)($_POST['table_id'] ?? 0);
        $row = db_one('SELECT nomor FROM meja WHERE id = ?', [$id]);
        if (!$row) {
            set_flash('danger', 'Meja tidak ditemukan.');
            redirect('admin/meja.php');
        }
        $active = (int)(db_one("SELECT COUNT(*) AS total FROM pesanan WHERE meja_id = ? AND status NOT IN ('Selesai','Dibatalkan')", [$id])['total'] ?? 0);
        if ($active > 0) {
            set_flash('danger', 'Meja masih memiliki pesanan aktif sehingga tidak dapat dihapus.');
            redirect('admin/meja.php');
        }
        $ok = db_exec('DELETE FROM meja WHERE id = ?', [$id]);
        if ($ok) {
            log_aktivitas($pdo, (int)$user['id'], 'meja', 'Hapus meja', 'meja#' . $id, 'Meja ' . $row['nomor']);
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Meja berhasil dihapus.' : 'Meja gagal dihapus.');
        redirect('admin/meja.php');
    }

    if ($action === 'category_save') {
        $id = (int)($_POST['category_id'] ?? 0);
        $nama = trim((string)($_POST['nama'] ?? ''));
        if ($nama === '') {
            set_flash('danger', 'Nama kategori wajib diisi.');
            redirect('admin/meja.php');
        }
        $duplicate = db_one('SELECT id FROM kategori WHERE LOWER(nama) = ? AND id <> ? LIMIT 1', [mb_strtolower($nama), $id]);
        if ($duplicate) {
            set_flash('danger', 'Kategori ' . $nama . ' sudah ada.');
            redirect('admin/meja.php');
        }
        if ($id > 0) {
            $ok = db_exec('UPDATE kategori SET nama=? WHERE id=?', [$nama, $id]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'kategori', 'Ubah kategori', 'kategori#' . $id, $nama);
            }
        } else {
            $ok = db_exec('INSERT INTO kategori (nama) VALUES (?)', [$nama]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'kategori', 'Tambah kategori', 'kategori#' . (int)$pdo->lastInsertId(), $nama);
            }
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Kategori berhasil disimpan.' : 'Kategori gagal disimpan.');
        redirect('admin/meja.php');
    }

    if ($action === 'category_delete') {
        $id = (int)($_POST['category_id'] ?? 0);
        $row = db_one('SELECT nama FROM kategori WHERE id = ?', [$id]);
        if (!$row) {
            set_flash('danger', 'Kategori tidak ditemukan.');
            redirect('admin/meja.php');
        }
        $used = (int)(db_one('SELECT COUNT(*) AS total FROM menu WHERE kategori_id = ?', [$id])['total'] ?? 0);
        if ($used > 0) {
            set_flash('danger', 'Kategori masih dipakai ' . $used . ' menu. Pindahkan menu tersebut terlebih dahulu.');
            redirect('admin/meja.php');
        }
        $ok = db_exec('DELETE FROM kategori WHERE id = ?', [$id]);
        if ($ok) {
            log_aktivitas($pdo, (int)$user['id'], 'kategori', 'Hapus kategori', 'kategori#' . $id, (string)$row['nama']);
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Kategori berhasil dihapus.' : 'Kategori gagal dihapus.');
        redirect('admin/meja.php');
    }
}

$tables = data_tables($pdo);
$categories = data_categories($pdo);
$menuCounts = [];
if ($pdoReady) {
    foreach (db_all('SELECT kategori_id, COUNT(*) AS total FROM menu WHERE kategori_id IS NOT NULL GROUP BY kategori_id') as $row) {
        $menuCounts[(int)$row['kategori_id']] = (int)$row['total'];
    }
}
$topbarStats = data_dashboard($pdo, 'admin', (int)$user['id']);
$activeMenu = 'catalog';
$pageTitle = 'Meja & Kategori';
$pageSubtitle = 'Atur nomor meja, kapasitas, dan kategori yang dipakai katalog menu.';
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Catalog control</span><h1 class="page-title">Meja &amp; Kategori</h1><p class="page-subtitle">Meja yang aktif dipakai kasir saat memilih tempat pelanggan; kategori merapikan katalog menu.</p></div><div class="page-actions"><button class="btn btn-ghost" type="button" data-modal-target="categoryModal" data-add-category><?= icon('grid') ?> Tambah kategori</button><button class="btn btn-primary" type="button" data-modal-target="tableModal" data-add-table><?= icon('plus') ?> Tambah meja</button></div></div>

<div class="stats-grid">
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Total meja</span><span class="stat-icon sage"><?= icon('table') ?></span></div><div class="stat-value"><?= count($tables) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('check') ?> <?= count(array_filter($tables, static fn(array $t): bool => ($t['status'] ?? '') === 'tersedia')) ?> tersedia</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Meja terisi</span><span class="stat-icon clay"><?= icon('users') ?></span></div><div class="stat-value"><?= count(array_filter($tables, static fn(array $t): bool => ($t['status'] ?? '') === 'terisi')) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('clock') ?> sedang dipakai</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Kategori</span><span class="stat-icon gold"><?= icon('filter') ?></span></div><div class="stat-value"><?= count($categories) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('coffee') ?> katalog menu</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Total kursi</span><span class="stat-icon blue"><?= icon('users') ?></span></div><div class="stat-value"><?= array_sum(array_map(static fn(array $t): int => (int)($t['kapasitas'] ?? 0), $tables)) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> kapasitas</span></div></article>
</div>

<div class="content-grid half">
  <section class="card">
    <div class="card-header"><div><h3>Daftar meja</h3><p>Nomor meja harus unik.</p></div><button class="btn btn-ghost btn-sm" type="button" data-modal-target="tableModal" data-add-table><?= icon('plus') ?> Tambah</button></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Meja</th><th>Kapasitas</th><th>Status</th><th class="text-right">Aksi</th></tr></thead><tbody>
      <?php foreach ($tables as $table): ?><tr>
        <td><div class="table-product"><span class="avatar avatar-<?= e(avatar_color('meja' . $table['nomor'])) ?> avatar-sm"><?= e((string)$table['nomor']) ?></span><div class="table-product-copy"><strong>Meja <?= e((string)$table['nomor']) ?></strong><small><?= ($table['order_kode'] ?? null) ? 'Pesanan ' . e((string)$table['order_kode']) : 'Tidak ada pesanan aktif' ?></small></div></div></td>
        <td><?= (int)$table['kapasitas'] ?> kursi</td>
        <td><span class="badge badge-<?= ($table['status'] ?? '') === 'tersedia' ? 'ready' : 'received' ?>"><?= e(ucfirst((string)$table['status'])) ?></span></td>
        <td class="text-right"><div class="flex gap-6 justify-between"><button class="btn btn-ghost btn-sm" type="button" data-modal-target="tableModal" data-edit-table="<?= json_attr($table) ?>"><?= icon('edit') ?></button><form method="post" data-confirm="Hapus meja ini? Riwayat pesanan lama tetap tersimpan."><?= csrf_input() ?><input type="hidden" name="action" value="table_delete"><input type="hidden" name="table_id" value="<?= (int)$table['id'] ?>"><button class="btn btn-danger btn-sm btn-icon" type="submit" title="Hapus"><?= icon('trash') ?></button></form></div></td>
      </tr><?php endforeach; ?>
      <?php if (!$tables): ?><tr><td colspan="4"><div class="empty-state"><strong>Belum ada meja</strong><p>Tambahkan meja pertama.</p></div></td></tr><?php endif; ?>
    </tbody></table></div>
  </section>

  <section class="card">
    <div class="card-header"><div><h3>Kategori menu</h3><p>Kategori yang masih dipakai tidak dapat dihapus.</p></div><button class="btn btn-ghost btn-sm" type="button" data-modal-target="categoryModal" data-add-category><?= icon('plus') ?> Tambah</button></div>
    <div class="table-wrap"><table class="data-table"><thead><tr><th>Kategori</th><th>Jumlah menu</th><th class="text-right">Aksi</th></tr></thead><tbody>
      <?php foreach ($categories as $category): ?><tr>
        <td><strong><?= e($category['nama']) ?></strong></td>
        <td><?= (int)($menuCounts[(int)$category['id']] ?? 0) ?> menu</td>
        <td class="text-right"><div class="flex gap-6 justify-between"><button class="btn btn-ghost btn-sm" type="button" data-modal-target="categoryModal" data-edit-category="<?= json_attr($category) ?>"><?= icon('edit') ?></button><form method="post" data-confirm="Hapus kategori ini?"><?= csrf_input() ?><input type="hidden" name="action" value="category_delete"><input type="hidden" name="category_id" value="<?= (int)$category['id'] ?>"><button class="btn btn-danger btn-sm btn-icon" type="submit" title="Hapus"><?= icon('trash') ?></button></form></div></td>
      </tr><?php endforeach; ?>
      <?php if (!$categories): ?><tr><td colspan="3"><div class="empty-state"><strong>Belum ada kategori</strong><p>Tambahkan kategori pertama.</p></div></td></tr><?php endif; ?>
    </tbody></table></div>
  </section>
</div>

<div class="modal-backdrop-custom" id="tableModal"><div class="modal-card"><div class="modal-head"><div><h3 id="tableTitle">Tambah meja</h3><p>Nomor tampil di layar kasir dan pelayan.</p></div><button class="modal-close" type="button" data-modal-close="tableModal"><?= icon('x') ?></button></div><form method="post" id="tableForm"><?= csrf_input() ?><input type="hidden" name="action" value="table_save"><input type="hidden" name="table_id" id="tableId"><div class="modal-body"><div class="form-grid"><div class="form-group"><label class="form-label" for="tableNumber">Nomor meja</label><input class="form-control" id="tableNumber" name="nomor" required maxlength="10" placeholder="11"></div><div class="form-group"><label class="form-label" for="tableCapacity">Kapasitas</label><input class="form-control" id="tableCapacity" name="kapasitas" type="number" min="1" max="99" value="4" required></div><div class="form-group full"><label class="form-label" for="tableStatus">Status</label><select class="form-select" id="tableStatus" name="status"><option value="tersedia">Tersedia</option><option value="terisi">Terisi</option></select></div></div></div><div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close="tableModal">Batal</button><button class="btn btn-primary" type="submit"><?= icon('check') ?> Simpan meja</button></div></form></div></div>
<div class="modal-backdrop-custom" id="categoryModal"><div class="modal-card"><div class="modal-head"><div><h3 id="categoryTitle">Tambah kategori</h3><p>Contoh: Minuman, Makanan, Produk UMKM.</p></div><button class="modal-close" type="button" data-modal-close="categoryModal"><?= icon('x') ?></button></div><form method="post" id="categoryForm"><?= csrf_input() ?><input type="hidden" name="action" value="category_save"><input type="hidden" name="category_id" id="categoryId"><div class="modal-body"><div class="form-group"><label class="form-label" for="categoryName">Nama kategori</label><input class="form-control" id="categoryName" name="nama" required maxlength="50"></div></div><div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close="categoryModal">Batal</button><button class="btn btn-primary" type="submit"><?= icon('check') ?> Simpan kategori</button></div></form></div></div>
<script>
(function(){
  const tableForm=document.getElementById('tableForm');
  document.querySelectorAll('[data-edit-table]').forEach((button)=>button.addEventListener('click',()=>{
    const data=JSON.parse(button.dataset.editTable||'{}');
    document.getElementById('tableId').value=data.id||'';
    document.getElementById('tableNumber').value=data.nomor||'';
    document.getElementById('tableCapacity').value=data.kapasitas||4;
    document.getElementById('tableStatus').value=data.status||'tersedia';
    document.getElementById('tableTitle').textContent='Ubah meja';
  }));
  document.querySelectorAll('[data-add-table]').forEach((button)=>button.addEventListener('click',()=>{
    tableForm.reset(); document.getElementById('tableId').value=''; document.getElementById('tableCapacity').value=4;
    document.getElementById('tableTitle').textContent='Tambah meja';
  }));
  const categoryForm=document.getElementById('categoryForm');
  document.querySelectorAll('[data-edit-category]').forEach((button)=>button.addEventListener('click',()=>{
    const data=JSON.parse(button.dataset.editCategory||'{}');
    document.getElementById('categoryId').value=data.id||'';
    document.getElementById('categoryName').value=data.nama||'';
    document.getElementById('categoryTitle').textContent='Ubah kategori';
  }));
  document.querySelectorAll('[data-add-category]').forEach((button)=>button.addEventListener('click',()=>{
    categoryForm.reset(); document.getElementById('categoryId').value='';
    document.getElementById('categoryTitle').textContent='Tambah kategori';
  }));
}());
</script>
<?php require __DIR__ . '/../layout/footer.php'; ?>
