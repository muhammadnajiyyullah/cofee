<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_role(['admin']);
$user = current_user();
$pdo = db();
$pdoReady = database_ready($pdo);

/**
 * Akun UMKM yang belum tertaut ke mitra mana pun. Akun yang sudah tertaut
 * hanya boleh muncul pada mitra pemiliknya sendiri, sehingga admin tidak
 * tidak sengaja memindahkan mitra ke akun orang lain.
 */
function umkm_unlinked_users(?PDO $pdo, int $exceptPartnerId = 0): array
{
    if (!database_ready($pdo)) {
        return [];
    }
    return db_all("SELECT u.id, u.nama, u.email
                   FROM users u
                   WHERE u.role = 'umkm'
                     AND NOT EXISTS (
                         SELECT 1 FROM mitra_umkm m
                         WHERE m.user_id = u.id AND m.id <> ?
                     )
                   ORDER BY u.nama", [$exceptPartnerId]);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? '');

    if ($action === 'partner_save') {
        $id = (int)($_POST['mitra_id'] ?? 0);
        $linkedUserId = (int)($_POST['user_id'] ?? 0) ?: null;
        $payload = [
            'nama_usaha' => trim((string)($_POST['nama_usaha'] ?? '')),
            'pemilik' => trim((string)($_POST['pemilik'] ?? '')),
            'kontak' => trim((string)($_POST['kontak'] ?? '')),
            'komisi_persen' => min(50, max(0, (float)($_POST['komisi_persen'] ?? 10))),
            'status' => in_array($_POST['status'] ?? '', ['pending', 'aktif', 'nonaktif'], true) ? (string)$_POST['status'] : 'pending',
        ];
        if (!$pdoReady) {
            set_flash('danger', 'Database belum tersedia. Data mitra tidak dapat disimpan.');
            redirect('admin/umkm.php');
        }
        if ($payload['nama_usaha'] === '') {
            set_flash('danger', 'Nama usaha mitra wajib diisi.');
            redirect('admin/umkm.php');
        }
        if ($linkedUserId !== null) {
            $account = db_one("SELECT id FROM users WHERE id = ? AND role = 'umkm' AND is_active = 1", [$linkedUserId]);
            $used = db_one('SELECT id FROM mitra_umkm WHERE user_id = ? AND id <> ? LIMIT 1', [$linkedUserId, $id]);
            if (!$account) {
                set_flash('danger', 'Akun UMKM yang dipilih tidak valid.');
                redirect('admin/umkm.php');
            }
            if ($used) {
                set_flash('danger', 'Akun tersebut sudah tertaut ke mitra lain. Lepaskan tautannya terlebih dahulu.');
                redirect('admin/umkm.php');
            }
        }
        if ($id > 0) {
            $ok = db_exec('UPDATE mitra_umkm SET user_id=?, nama_usaha=?, pemilik=?, kontak=?, komisi_persen=?, status=? WHERE id=?', [
                $linkedUserId, $payload['nama_usaha'], $payload['pemilik'] ?: null, $payload['kontak'] ?: null,
                $payload['komisi_persen'], $payload['status'], $id,
            ]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'mitra', 'Ubah mitra', 'mitra#' . $id, $payload['nama_usaha']);
            }
        } else {
            $ok = db_exec('INSERT INTO mitra_umkm (user_id, nama_usaha, pemilik, kontak, komisi_persen, status) VALUES (?, ?, ?, ?, ?, ?)', [
                $linkedUserId, $payload['nama_usaha'], $payload['pemilik'] ?: null, $payload['kontak'] ?: null,
                $payload['komisi_persen'], $payload['status'],
            ]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'mitra', 'Tambah mitra', 'mitra#' . (int)$pdo->lastInsertId(), $payload['nama_usaha']);
            }
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Data mitra UMKM berhasil disimpan.' : 'Data mitra belum dapat disimpan.');
        redirect('admin/umkm.php');
    }

    if ($action === 'partner_status') {
        $id = (int)($_POST['mitra_id'] ?? 0);
        $status = ($_POST['status'] ?? '') === 'aktif' ? 'aktif' : 'nonaktif';
        $ok = $pdoReady ? db_exec('UPDATE mitra_umkm SET status=? WHERE id=?', [$status, $id]) : false;
        if ($ok) {
            log_aktivitas($pdo, (int)$user['id'], 'mitra', 'Ubah status mitra', 'mitra#' . $id, $status);
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Status mitra diperbarui.' : 'Status mitra gagal diperbarui.');
        redirect('admin/umkm.php');
    }

    if ($action === 'product_save') {
        $id = (int)($_POST['menu_id'] ?? 0);
        $mitraId = (int)($_POST['mitra_id'] ?? 0) ?: null;
        $payload = [
            'kode' => trim((string)($_POST['kode'] ?? '')),
            'nama' => trim((string)($_POST['nama'] ?? '')),
            'harga' => max(0, (int)($_POST['harga'] ?? 0)),
            'stok' => max(0, (int)($_POST['stok'] ?? 0)),
            'deskripsi' => trim((string)($_POST['deskripsi'] ?? '')),
            'is_tersedia' => isset($_POST['is_tersedia']) ? 1 : 0,
        ];
        if (!$pdoReady || $payload['nama'] === '' || !$mitraId) {
            set_flash('danger', 'Nama produk dan mitra wajib diisi.');
            redirect('admin/umkm.php');
        }
        $mitra = db_one('SELECT id FROM mitra_umkm WHERE id = ?', [$mitraId]);
        if (!$mitra) {
            set_flash('danger', 'Mitra yang dipilih tidak ditemukan.');
            redirect('admin/umkm.php');
        }
        // Kategori UMKM dicari berdasarkan nama agar tidak bergantung pada id
        // hasil import. Bila belum ada, produk disimpan tanpa kategori.
        $kategori = db_one("SELECT id FROM kategori WHERE nama = 'Produk UMKM' LIMIT 1");
        $kategoriId = (int)($kategori['id'] ?? 0) ?: null;
        if ($id > 0) {
            $existing = db_one("SELECT id, foto FROM menu WHERE id = ? AND tipe = 'umkm'", [$id]);
            if (!$existing) {
                set_flash('danger', 'Produk UMKM tidak ditemukan.');
                redirect('admin/umkm.php');
            }
            $ok = db_exec('UPDATE menu SET kode=?, nama=?, kategori_id=?, harga=?, stok=?, mitra_id=?, deskripsi=?, is_tersedia=? WHERE id=? AND tipe="umkm"', [
                $payload['kode'] ?: null, $payload['nama'], $kategoriId, $payload['harga'], $payload['stok'],
                $mitraId, $payload['deskripsi'] ?: null, $payload['is_tersedia'], $id,
            ]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'umkm', 'Ubah produk', 'menu#' . $id, $payload['nama']);
            }
        } else {
            $ok = db_exec('INSERT INTO menu (kode, nama, kategori_id, harga, stok, foto, tipe, mitra_id, deskripsi, is_tersedia) VALUES (?, ?, ?, ?, ?, "assets/img/menu/default.svg", "umkm", ?, ?, ?)', [
                $payload['kode'] ?: null, $payload['nama'], $kategoriId, $payload['harga'], $payload['stok'],
                $mitraId, $payload['deskripsi'] ?: null, $payload['is_tersedia'],
            ]);
            if ($ok) {
                log_aktivitas($pdo, (int)$user['id'], 'umkm', 'Tambah produk', 'menu#' . (int)$pdo->lastInsertId(), $payload['nama']);
            }
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Produk UMKM berhasil disimpan.' : 'Produk UMKM gagal disimpan.');
        redirect('admin/umkm.php');
    }

    if ($action === 'product_delete') {
        $id = (int)($_POST['menu_id'] ?? 0);
        if (!$pdoReady) {
            set_flash('danger', 'Database belum tersedia.');
            redirect('admin/umkm.php');
        }
        $product = db_one("SELECT nama FROM menu WHERE id = ? AND tipe = 'umkm'", [$id]);
        if (!$product) {
            set_flash('danger', 'Produk UMKM tidak ditemukan.');
            redirect('admin/umkm.php');
        }
        $used = (int)(db_one('SELECT COUNT(*) AS total FROM detail_pesanan WHERE menu_id = ?', [$id])['total'] ?? 0);
        if ($used > 0) {
            set_flash('danger', 'Produk sudah pernah terjual sehingga tidak dapat dihapus. Nonaktifkan saja agar riwayat transaksi tetap utuh.');
            redirect('admin/umkm.php');
        }
        $ok = db_exec("DELETE FROM menu WHERE id = ? AND tipe = 'umkm'", [$id]);
        if ($ok) {
            log_aktivitas($pdo, (int)$user['id'], 'umkm', 'Hapus produk', 'menu#' . $id, (string)$product['nama']);
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Produk dihapus dari katalog.' : 'Produk gagal dihapus.');
        redirect('admin/umkm.php');
    }
}

$partners = data_partners($pdo);
$products = data_menus($pdo, ['tipe' => 'umkm', 'include_inactive' => true]);
$umkmAccounts = umkm_unlinked_users($pdo);
$topbarStats = data_dashboard($pdo, 'admin', (int)$user['id']);
$activeMenu = 'umkm';
$pageTitle = 'Mitra UMKM';
$pageSubtitle = 'Kelola titipan produk, komisi cafe, dan rekap penjualan mitra.';
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Shared prosperity</span><h1 class="page-title">Mitra UMKM</h1><p class="page-subtitle">Produk titipan tetap satu katalog, sementara komisi dan laporan untuk setiap mitra.</p></div><div class="page-actions"><button class="btn btn-ghost" type="button" data-modal-target="productModal" data-add-product><?= icon('package') ?> Tambah produk</button><button class="btn btn-primary" type="button" data-modal-target="partnerModal" data-add-partner><?= icon('plus') ?> Tambah mitra</button></div></div>
<div class="stats-grid"><article class="card stat-card"><div class="stat-top"><span class="stat-label">Mitra terdaftar</span><span class="stat-icon sage"><?= icon('store') ?></span></div><div class="stat-value"><?= count($partners) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('trend-up') ?> <?= count(array_filter($partners, static fn(array $p): bool => ($p['status'] ?? '') === 'aktif')) ?> aktif</span></div></article><article class="card stat-card"><div class="stat-top"><span class="stat-label">Produk titipan</span><span class="stat-icon clay"><?= icon('package') ?></span></div><div class="stat-value"><?= count($products) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> <?= count(array_filter($products, static fn(array $p): bool => (int)$p['is_tersedia'] === 1)) ?> tersedia</span></div></article><article class="card stat-card"><div class="stat-top"><span class="stat-label">Penjualan UMKM</span><span class="stat-icon gold"><?= icon('wallet') ?></span></div><div class="stat-value"><?= e(money($topbarStats['umkm_sales'])) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('trend-up') ?> transparan</span></div></article><article class="card stat-card"><div class="stat-top"><span class="stat-label">Komisi cafe</span><span class="stat-icon blue"><?= icon('trend') ?></span></div><div class="stat-value"><?= e(money(array_sum(array_map(static fn(array $p): float => (float)($p['komisi'] ?? 0), $partners)))) ?></div><div class="stat-foot"><span class="stat-trend"><?= icon('clipboard') ?> dihitung otomatis</span></div></article></div>
<div class="content-grid half mb-18"><section class="card"><div class="card-header"><div><h3>Daftar mitra</h3><p>Persetujuan, akun, dan skema komisi</p></div></div><div class="table-wrap"><table class="data-table"><thead><tr><th>Mitra</th><th>Komisi</th><th>Produk</th><th>Status</th><th></th></tr></thead><tbody><?php foreach ($partners as $partner): ?><tr><td><div class="table-product"><span class="avatar avatar-<?= e(avatar_color((string)$partner['nama_usaha'])) ?> avatar-sm"><?= e(initials((string)$partner['nama_usaha'])) ?></span><div class="table-product-copy"><strong><?= e($partner['nama_usaha']) ?></strong><small><?= e($partner['pemilik'] ?? 'Pemilik belum diisi') ?><?= !empty($partner['email']) ? ' · ' . e($partner['email']) : ' · akun belum tertaut' ?></small></div></div></td><td><strong><?= e((string)(float)$partner['komisi_persen']) ?>%</strong><div class="secondary-cell"><?= e(money($partner['komisi'] ?? 0)) ?></div></td><td><?= (int)($partner['produk'] ?? 0) ?> item</td><td><span class="badge badge-<?= e(($partner['status'] ?? '') === 'aktif' ? 'ready' : (($partner['status'] ?? '') === 'pending' ? 'received' : 'cancelled')) ?>"><?= e(ucfirst((string)($partner['status'] ?? 'pending'))) ?></span></td><td class="text-right"><div class="flex gap-6 justify-between"><button class="btn btn-ghost btn-sm" data-modal-target="partnerModal" data-edit-partner="<?= json_attr($partner) ?>" type="button" title="Ubah mitra"><?= icon('edit') ?></button><?php if (($partner['status'] ?? '') !== 'aktif'): ?><form method="post"><?= csrf_input() ?><input type="hidden" name="action" value="partner_status"><input type="hidden" name="mitra_id" value="<?= (int)$partner['id'] ?>"><input type="hidden" name="status" value="aktif"><button class="btn btn-sage btn-sm" type="submit" title="Aktifkan"><?= icon('check') ?></button></form><?php else: ?><form method="post" data-confirm="Nonaktifkan mitra ini? Produknya tetap ada tetapi sebaiknya dinonaktifkan juga."><?= csrf_input() ?><input type="hidden" name="action" value="partner_status"><input type="hidden" name="mitra_id" value="<?= (int)$partner['id'] ?>"><input type="hidden" name="status" value="nonaktif"><button class="btn btn-ghost btn-sm" type="submit" title="Nonaktifkan"><?= icon('x') ?></button></form><?php endif; ?></div></td></tr><?php endforeach; ?><?php if (!$partners): ?><tr><td colspan="5"><div class="empty-state"><strong>Belum ada mitra</strong><p>Tambahkan mitra UMKM pertama.</p></div></td></tr><?php endif; ?></tbody></table></div></section>
<section class="card"><div class="card-header"><div><h3>Produk dalam katalog</h3><p>Barang jadi, langsung siap saji</p></div><button class="btn btn-ghost btn-sm" type="button" data-modal-target="productModal" data-add-product><?= icon('plus') ?> Tambah</button></div><div class="card-body"><div class="order-list"><?php foreach ($products as $product): ?><div class="order-row-card"><img class="table-product-thumb" src="<?= e(image_url($product['foto'] ?? null)) ?>" alt=""><div class="order-row-main"><div class="order-row-top"><strong><?= e($product['nama']) ?></strong><span class="badge badge-umkm">UMKM</span><?php if (!(int)$product['is_tersedia']): ?><span class="badge badge-cancelled">Nonaktif</span><?php endif; ?></div><small><?= e($product['mitra'] ?? 'Mitra belum ditentukan') ?> · <?= (int)$product['stok'] ?> pcs · terjual <?= (int)($product['terjual'] ?? 0) ?></small></div><strong><?= e(money($product['harga'])) ?></strong><div class="flex gap-6"><button class="btn btn-ghost btn-sm btn-icon" type="button" data-modal-target="productModal" data-edit-product="<?= json_attr($product) ?>" title="Ubah produk"><?= icon('edit') ?></button><form method="post" data-confirm="Hapus produk ini dari katalog?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="product_delete"><input type="hidden" name="menu_id" value="<?= (int)$product['id'] ?>"><button class="btn btn-danger btn-sm btn-icon" type="submit" title="Hapus"><?= icon('trash') ?></button></form></div></div><?php endforeach; ?><?php if (!$products): ?><div class="empty-state"><strong>Belum ada produk UMKM</strong><p>Tambahkan produk titipan pertama.</p></div><?php endif; ?></div></div></section></div>

<div class="modal-backdrop-custom" id="partnerModal"><div class="modal-card"><div class="modal-head"><div><h3 id="partnerTitle">Tambah mitra UMKM</h3><p>Data ini muncul di rekap komisi.</p></div><button class="modal-close" type="button" data-modal-close="partnerModal"><?= icon('x') ?></button></div><form method="post" id="partnerForm"><?= csrf_input() ?><input type="hidden" name="action" value="partner_save"><input type="hidden" name="mitra_id" id="partnerId"><div class="modal-body"><div class="form-grid"><div class="form-group full"><label class="form-label">Nama usaha</label><input class="form-control" name="nama_usaha" id="partnerName" required></div><div class="form-group"><label class="form-label">Nama pemilik</label><input class="form-control" name="pemilik" id="partnerOwner"></div><div class="form-group"><label class="form-label">Kontak</label><input class="form-control" name="kontak" id="partnerContact"></div><div class="form-group"><label class="form-label">Komisi cafe (%)</label><input class="form-control" name="komisi_persen" id="partnerCommission" type="number" min="0" max="50" step=".01" value="10" required></div><div class="form-group"><label class="form-label">Status</label><select class="form-select" name="status" id="partnerStatus"><option value="pending">Pending</option><option value="aktif">Aktif</option><option value="nonaktif">Nonaktif</option></select></div><div class="form-group full"><label class="form-label">Akun UMKM <span class="form-hint">(opsional, untuk login dashboard mitra)</span></label><select class="form-select" name="user_id" id="partnerAccount"><option value="">Tidak ditautkan</option><?php foreach ($umkmAccounts as $account): ?><option value="<?= (int)$account['id'] ?>"><?= e($account['nama']) ?> · <?= e($account['email'] ?? '-') ?></option><?php endforeach; ?></select></div></div></div><div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close="partnerModal">Batal</button><button class="btn btn-primary" type="submit"><?= icon('check') ?> Simpan mitra</button></div></form></div></div>
<div class="modal-backdrop-custom" id="productModal"><div class="modal-card"><div class="modal-head"><div><h3 id="productTitle">Tambah produk UMKM</h3><p>Produk akan langsung masuk ke katalog pelayan.</p></div><button class="modal-close" type="button" data-modal-close="productModal"><?= icon('x') ?></button></div><form method="post" id="productForm"><?= csrf_input() ?><input type="hidden" name="action" value="product_save"><input type="hidden" name="menu_id" id="productId"><div class="modal-body"><div class="form-grid"><div class="form-group full"><label class="form-label">Nama produk</label><input class="form-control" name="nama" id="productName" required></div><div class="form-group"><label class="form-label">Kode</label><input class="form-control" name="kode" id="productCode" placeholder="UMKM-009"></div><div class="form-group"><label class="form-label">Harga (Rp)</label><input class="form-control" type="number" min="0" name="harga" id="productPrice" required></div><div class="form-group"><label class="form-label">Stok</label><input class="form-control" type="number" min="0" name="stok" id="productStock" value="0" required></div><div class="form-group"><label class="form-label">Mitra</label><select class="form-select" name="mitra_id" id="productPartner" required><option value="">Pilih mitra</option><?php foreach ($partners as $partner): ?><option value="<?= (int)$partner['id'] ?>"><?= e($partner['nama_usaha']) ?></option><?php endforeach; ?></select></div><div class="form-group full"><label class="form-label">Deskripsi</label><textarea class="form-control" name="deskripsi" id="productDescription"></textarea></div><div class="form-group full"><label class="checkbox-line"><input type="checkbox" name="is_tersedia" id="productAvailable" checked> Tampilkan di katalog</label></div></div></div><div class="modal-foot"><button type="button" class="btn btn-ghost" data-modal-close="productModal">Batal</button><button class="btn btn-primary" type="submit"><?= icon('check') ?> Simpan produk</button></div></form></div></div>
<script>
(function(){
  const partnerForm=document.getElementById('partnerForm');
  document.querySelectorAll('[data-edit-partner]').forEach((button)=>button.addEventListener('click',()=>{
    const data=JSON.parse(button.dataset.editPartner||'{}');
    document.getElementById('partnerId').value=data.id||'';
    document.getElementById('partnerName').value=data.nama_usaha||'';
    document.getElementById('partnerOwner').value=data.pemilik_usaha||data.pemilik||'';
    document.getElementById('partnerContact').value=data.kontak||'';
    document.getElementById('partnerCommission').value=data.komisi_persen||10;
    document.getElementById('partnerStatus').value=data.status||'pending';
    const account=document.getElementById('partnerAccount');
    const linked=String(data.user_id||'');
    if(linked && !Array.from(account.options).some((option)=>option.value===linked)){
      const option=document.createElement('option');
      option.value=linked;
      option.textContent=(data.nama_akun||data.pemilik||'Akun tertaut')+(data.email?' · '+data.email:'');
      account.appendChild(option);
    }
    account.value=linked;
    document.getElementById('partnerTitle').textContent='Ubah mitra UMKM';
  }));
  document.querySelectorAll('[data-add-partner]').forEach((button)=>button.addEventListener('click',()=>{
    partnerForm.reset();
    document.getElementById('partnerId').value='';
    document.getElementById('partnerTitle').textContent='Tambah mitra UMKM';
  }));

  const productForm=document.getElementById('productForm');
  document.querySelectorAll('[data-edit-product]').forEach((button)=>button.addEventListener('click',()=>{
    const data=JSON.parse(button.dataset.editProduct||'{}');
    document.getElementById('productId').value=data.id||'';
    document.getElementById('productName').value=data.nama||'';
    document.getElementById('productCode').value=data.kode||'';
    document.getElementById('productPrice').value=data.harga||0;
    document.getElementById('productStock').value=data.stok||0;
    document.getElementById('productPartner').value=data.mitra_id||'';
    document.getElementById('productDescription').value=data.deskripsi||'';
    document.getElementById('productAvailable').checked=Number(data.is_tersedia||0)===1;
    document.getElementById('productTitle').textContent='Ubah produk UMKM';
  }));
  document.querySelectorAll('[data-add-product]').forEach((button)=>button.addEventListener('click',()=>{
    productForm.reset();
    document.getElementById('productId').value='';
    document.getElementById('productAvailable').checked=true;
    document.getElementById('productTitle').textContent='Tambah produk UMKM';
  }));
}());
</script>
<?php require __DIR__ . '/../layout/footer.php'; ?>
