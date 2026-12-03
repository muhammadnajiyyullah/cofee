<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/auth.php';
require_once __DIR__ . '/../config/data.php';
wajib_owner();
$user = current_user();
$pdo = db();

function owner_count_active(?PDO $pdo): int
{
    if (!database_ready($pdo)) {
        return 0;
    }
    return (int)(db_one("SELECT COUNT(*) AS total FROM users WHERE role = 'owner' AND is_active = 1")['total'] ?? 0);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    $action = (string)($_POST['action'] ?? 'save');
    $id = (int)($_POST['user_id'] ?? 0);
    $pdoReady = database_ready($pdo);

    if (!$pdoReady) {
        set_flash('danger', 'Database belum tersedia. Akun tidak dapat disimpan.');
        redirect('owner/user.php');
    }

    $target = $id > 0 ? db_one('SELECT * FROM users WHERE id = ?', [$id]) : null;
    if ($id > 0 && !$target) {
        set_flash('danger', 'Akun tidak ditemukan.');
        redirect('owner/user.php');
    }

    if ($action === 'delete') {
        if ($id === (int)$user['id']) {
            set_flash('danger', 'Akun yang sedang Anda gunakan tidak dapat dihapus.');
            redirect('owner/user.php');
        }
        if ($target && $target['role'] === 'owner' && owner_count_active($pdo) <= 1) {
            set_flash('danger', 'Minimal satu Owner aktif harus tetap ada.');
            redirect('owner/user.php');
        }
        $used = db_one('SELECT
            (SELECT COUNT(*) FROM pesanan WHERE pelayan_id = ?) +
            (SELECT COUNT(*) FROM pembayaran WHERE kasir_id = ? OR refund_by = ?) +
            (SELECT COUNT(*) FROM mitra_umkm WHERE user_id = ?) +
            (SELECT COUNT(*) FROM shift_kasir WHERE kasir_id = ?) AS total', [$id, $id, $id, $id, $id]);
        if ((int)($used['total'] ?? 0) > 0) {
            db_exec('UPDATE users SET is_active = 0 WHERE id = ?', [$id]);
            log_aktivitas($pdo, (int)$user['id'], 'akun', 'Nonaktifkan akun', 'user#' . $id, (string)($target['email'] ?? $target['nama'] ?? ''));
            set_flash('success', 'Akun sudah dipakai pada riwayat operasional, jadi dinonaktifkan agar data lama tetap utuh.');
            redirect('owner/user.php');
        }
        db_exec('DELETE FROM remember_tokens WHERE user_id = ?', [$id]);
        $ok = db_exec('DELETE FROM users WHERE id = ?', [$id]);
        if ($ok) {
            log_aktivitas($pdo, (int)$user['id'], 'akun', 'Hapus akun', 'user#' . $id, (string)($target['email'] ?? $target['nama'] ?? ''));
        }
        set_flash($ok ? 'success' : 'danger', $ok ? 'Akun berhasil dihapus.' : 'Akun gagal dihapus.');
        redirect('owner/user.php');
    }

    $nama = trim((string)($_POST['nama'] ?? ''));
    $email = strtolower(trim((string)($_POST['email'] ?? '')));
    $role = (string)($_POST['role'] ?? 'pelayan');
    $isActive = isset($_POST['is_active']) ? 1 : 0;
    $allowedRoles = ['owner', 'admin', 'kasir', 'pelayan', 'dapur', 'umkm'];

    if ($nama === '' || !auth_valid_email($email)) {
        set_flash('danger', 'Nama dan alamat Gmail yang valid wajib diisi.');
        redirect('owner/user.php');
    }
    if (!in_array($role, $allowedRoles, true)) {
        set_flash('danger', 'Role yang dipilih tidak dikenal.');
        redirect('owner/user.php');
    }
    if ($id > 0 && $id === (int)$user['id'] && ($role !== 'owner' || $isActive !== 1)) {
        set_flash('danger', 'Anda tidak dapat menurunkan role atau menonaktifkan akun sendiri.');
        redirect('owner/user.php');
    }
    if ($target && $target['role'] === 'owner' && ($role !== 'owner' || $isActive !== 1) && owner_count_active($pdo) <= 1) {
        set_flash('danger', 'Minimal satu Owner aktif harus tetap ada.');
        redirect('owner/user.php');
    }
    $duplicate = db_one('SELECT id FROM users WHERE LOWER(email) = ? AND id <> ? LIMIT 1', [$email, $id]);
    if ($duplicate) {
        set_flash('danger', 'Gmail tersebut sudah terdaftar pada akun lain.');
        redirect('owner/user.php');
    }

    if ($id > 0) {
        $emailChanged = strtolower((string)($target['email'] ?? '')) !== $email;
        $ok = db_exec('UPDATE users SET nama = ?, email = ?, role = ?, is_active = ? WHERE id = ?', [$nama, $email, $role, $isActive, $id]);
        if ($ok) {
            db_exec('UPDATE mitra_umkm SET pemilik = ? WHERE user_id = ?', [$nama, $id]);
            if ($emailChanged) {
                // Email berubah: perangkat yang diingat harus login ulang.
                db_exec('DELETE FROM remember_tokens WHERE user_id = ?', [$id]);
            }
            log_aktivitas($pdo, (int)$user['id'], 'akun', 'Ubah akun', 'user#' . $id, $email . ' · ' . $role . ' · ' . ($isActive ? 'aktif' : 'nonaktif'));
        }
    } else {
        $ok = db_exec('INSERT INTO users (nama, email, role, is_active) VALUES (?, ?, ?, ?)', [$nama, $email, $role, $isActive]);
        if ($ok) {
            $newId = db_insert_id();
            // Tautkan mitra UMKM yang belum punya akun bila namanya sama.
            db_exec('UPDATE mitra_umkm SET user_id = ? WHERE user_id IS NULL AND LOWER(pemilik) = ?', [$newId, strtolower($nama)]);
            log_aktivitas($pdo, (int)$user['id'], 'akun', 'Tambah akun', 'user#' . $newId, $email . ' · ' . $role);
        }
    }
    set_flash($ok ? 'success' : 'danger', $ok ? 'Akun berhasil disimpan. Pengguna dapat masuk memakai OTP ke Gmail tersebut.' : 'Akun gagal disimpan. Periksa kembali data yang diisi.');
    redirect('owner/user.php');
}

$users = data_users($pdo);
$totalActive = count(array_filter($users, static fn(array $row): bool => (int)$row['is_active'] === 1));
$topbarStats = data_dashboard($pdo, 'owner', (int)$user['id']);
$activeMenu = 'users';
$pageTitle = 'Kelola Akses';
$pageSubtitle = 'Daftarkan Gmail tim, atur role, dan tentukan siapa yang masih boleh masuk.';
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading">
  <div class="page-heading-copy">
    <span class="eyebrow">Owner control · people &amp; access</span>
    <h1 class="page-title">Kelola Akses</h1>
    <p class="page-subtitle">Hanya Owner yang dapat menambah, mengubah, dan menonaktifkan akun. Login memakai Gmail dan kode OTP.</p>
  </div>
  <div class="page-actions"><button class="btn btn-primary" type="button" data-modal-target="userModal"><?= icon('plus') ?> Tambah akun</button></div>
</div>

<div class="stats-grid">
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Total akun</span><span class="stat-icon sage"><?= icon('users') ?></span></div><div class="stat-value"><?= count($users) ?> akun</div><div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> terdaftar</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Akun aktif</span><span class="stat-icon clay"><?= icon('check') ?></span></div><div class="stat-value"><?= $totalActive ?> akun</div><div class="stat-foot"><span class="stat-trend"><?= icon('lock') ?> dapat login</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Owner</span><span class="stat-icon gold"><?= icon('user') ?></span></div><div class="stat-value"><?= count(array_filter($users, static fn(array $row): bool => $row['role'] === 'owner')) ?> akun</div><div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> kendali penuh</span></div></article>
  <article class="card stat-card"><div class="stat-top"><span class="stat-label">Perangkat diingat</span><span class="stat-icon blue"><?= icon('phone') ?></span></div><div class="stat-value"><?= (int)(db_one('SELECT COUNT(*) AS total FROM remember_tokens WHERE expires_at > NOW()')['total'] ?? 0) ?> sesi</div><div class="stat-foot"><span class="stat-trend"><?= icon('clock') ?> 30 hari</span></div></article>
</div>

<section class="card">
  <div class="filter-bar"><div class="search-box"><?= icon('search') ?><input class="form-control" type="search" placeholder="Cari nama atau Gmail" data-table-filter="userTable"></div><div class="filter-spacer"></div><span class="muted" style="font-size:10px"><?= count($users) ?> akun terdaftar</span></div>
  <div class="table-wrap"><table class="data-table" id="userTable"><thead><tr><th>Pengguna</th><th>Gmail</th><th>Role</th><th>Status</th><th>Login terakhir</th><th class="text-right">Aksi</th></tr></thead><tbody>
  <?php foreach ($users as $row): ?><tr>
    <td><div class="table-product"><?= avatar_html($row, 'avatar-sm') ?><div class="table-product-copy"><strong><?= e($row['nama']) ?> <?php if ((int)$row['id'] === (int)$user['id']): ?><span class="badge badge-ready">Anda</span><?php endif; ?></strong><small>Bergabung <?= e(format_date_id($row['created_at'] ?? null, false)) ?></small></div></div></td>
    <td class="primary-cell"><?= e($row['email'] ?? '-') ?></td>
    <td><span class="role-pill <?= e($row['role']) ?>"><?= e(role_label((string)$row['role'])) ?></span></td>
    <td><span class="badge badge-<?= (int)($row['is_active'] ?? 0) ? 'ready' : 'cancelled' ?>"><?= (int)($row['is_active'] ?? 0) ? 'Aktif' : 'Nonaktif' ?></span></td>
    <td class="muted"><?= e(($row['last_login'] ?? null) ? relative_time($row['last_login']) : 'Belum pernah') ?></td>
    <td><div class="flex gap-6 justify-between"><button class="btn btn-ghost btn-sm" type="button" data-modal-target="userModal" data-edit-user="<?= json_attr($row) ?>"><?= icon('edit') ?> Ubah</button><?php if ((int)$row['id'] !== (int)$user['id']): ?><form method="post" data-confirm="Hapus atau nonaktifkan akun ini?"><input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>"><input type="hidden" name="action" value="delete"><input type="hidden" name="user_id" value="<?= (int)$row['id'] ?>"><button class="btn btn-danger btn-sm btn-icon" type="submit" title="Hapus"><?= icon('trash') ?></button></form><?php endif; ?></div></td>
  </tr><?php endforeach; ?>
  <?php if (!$users): ?><tr><td colspan="6"><div class="empty-state"><strong>Belum ada akun</strong><p>Tambahkan Gmail pengguna pertama.</p></div></td></tr><?php endif; ?>
  </tbody></table></div>
</section>

<div class="modal-backdrop-custom" id="userModal"><div class="modal-card"><div class="modal-head"><div><h3 id="userModalTitle">Tambah akun</h3><p>Pengguna akan masuk memakai OTP yang dikirim ke Gmail ini.</p></div><button class="modal-close" type="button" data-modal-close="userModal"><?= icon('x') ?></button></div><form method="post" id="userForm"><?= csrf_input() ?><input type="hidden" name="action" value="save"><input type="hidden" name="user_id" id="userId"><div class="modal-body"><div class="form-grid"><div class="form-group full"><label class="form-label" for="userName">Nama lengkap</label><input class="form-control" id="userName" name="nama" required placeholder="Nama pengguna"></div><div class="form-group full"><label class="form-label" for="userEmail">Alamat Gmail</label><input class="form-control" id="userEmail" name="email" type="email" required placeholder="nama@gmail.com"><small class="form-hint">Kode OTP akan dikirim ke alamat ini.</small></div><div class="form-group"><label class="form-label" for="userRole">Role</label><select class="form-select" id="userRole" name="role"><option value="owner">Owner</option><option value="admin">Administrator</option><option value="kasir">Kasir</option><option value="pelayan">Pelayan / Antar</option><option value="dapur">Dapur</option><option value="umkm">Mitra UMKM</option></select></div><div class="form-group"><label class="form-label">&nbsp;</label><label class="checkbox-line"><input type="checkbox" name="is_active" id="userActive" checked> Akun aktif dan dapat login</label></div></div></div><div class="modal-foot"><button class="btn btn-ghost" type="button" data-modal-close="userModal">Batal</button><button class="btn btn-primary" type="submit"><?= icon('check') ?> Simpan akun</button></div></form></div></div>
<script>
(function(){
  const form=document.getElementById('userForm'), title=document.getElementById('userModalTitle');
  document.querySelectorAll('[data-edit-user]').forEach((button)=>button.addEventListener('click',()=>{
    const data=JSON.parse(button.dataset.editUser||'{}');
    document.getElementById('userId').value=data.id||'';
    document.getElementById('userName').value=data.nama||'';
    document.getElementById('userEmail').value=data.email||'';
    document.getElementById('userRole').value=data.role||'pelayan';
    document.getElementById('userActive').checked=Number(data.is_active||0)===1;
    form.querySelector('[name="action"]').value='save';
    title.textContent='Ubah akun';
  }));
  document.querySelector('[data-modal-target="userModal"]').addEventListener('click',()=>{
    form.reset(); document.getElementById('userId').value=''; form.querySelector('[name="action"]').value='save';
    document.getElementById('userActive').checked=true; title.textContent='Tambah akun';
  });
}());
</script>
<?php require __DIR__ . '/../layout/footer.php'; ?>
