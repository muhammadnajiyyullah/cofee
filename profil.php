<?php
declare(strict_types=1);

require_once __DIR__ . '/config/cek_akses.php';
require_once __DIR__ . '/config/data.php';
wajib_login();

$user = current_user();
$pdo = db();
$userId = (int)$user['id'];
$ready = database_ready($pdo);

// Data awal diambil dari session agar halaman tetap tampil bila database
// belum siap. Saat database tersedia, nilai session ditimpa data terbaru.
$profile = [
    'id' => $userId,
    'nama' => (string)($user['name'] ?? 'Pengguna'),
    'email' => (string)($user['email'] ?? ''),
    'role' => (string)($user['role'] ?? ''),
    'foto' => (string)($user['foto'] ?? ''),
    'telepon' => (string)($user['telepon'] ?? ''),
    'bio' => (string)($user['bio'] ?? ''),
    'is_active' => 1,
    'created_at' => null,
    'last_login' => null,
];
if ($ready) {
    $row = db_one('SELECT id, nama, email, role, foto, telepon, bio, is_active, created_at, last_login FROM users WHERE id = ? LIMIT 1', [$userId]);
    if ($row) {
        $profile = array_merge($profile, $row);
    }
}

/**
 * Simpan foto profil ke folder aset. Sama seperti foto menu/QRIS, hanya
 * gambar raster yang diterima dan MIME-nya diverifikasi dari isi file.
 */
function profil_upload_foto(string $current, int $userId): string
{
    if (!empty($_POST['hapus_foto'])) {
        if ($current !== '' && str_starts_with($current, 'assets/img/profil/')) {
            $old = __DIR__ . '/' . $current;
            if (is_file($old)) {
                @unlink($old);
            }
        }
        return '';
    }

    if (empty($_FILES['foto_upload']['tmp_name']) || !is_uploaded_file($_FILES['foto_upload']['tmp_name'])) {
        return $current;
    }

    $file = $_FILES['foto_upload'];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int)$file['size'] > 2 * 1024 * 1024) {
        set_flash('danger', 'Foto profil gagal diunggah: ukuran maksimal 2 MB.');
        return $current;
    }

    // SVG tidak diterima karena dapat memuat JavaScript (stored XSS).
    $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if (!isset($allowed[$extension])) {
        set_flash('danger', 'Foto profil harus berformat JPG, PNG, atau WEBP.');
        return $current;
    }

    $tmp = (string)$file['tmp_name'];
    $mime = '';
    if (class_exists('finfo')) {
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        $mime = (string)$finfo->file($tmp);
    } elseif (function_exists('mime_content_type')) {
        $mime = (string)mime_content_type($tmp);
    }
    if ($mime !== $allowed[$extension] || @getimagesize($tmp) === false) {
        set_flash('danger', 'Foto profil bukan gambar yang valid.');
        return $current;
    }

    $folder = __DIR__ . '/assets/img/profil';
    if (!is_dir($folder)) {
        mkdir($folder, 0775, true);
    }
    $filename = 'user-' . $userId . '-' . bin2hex(random_bytes(5)) . '.' . $extension;
    if (move_uploaded_file($tmp, $folder . '/' . $filename)) {
        if ($current !== '' && str_starts_with($current, 'assets/img/profil/')) {
            $old = __DIR__ . '/' . $current;
            if (is_file($old)) {
                @unlink($old);
            }
        }
        return 'assets/img/profil/' . $filename;
    }

    set_flash('danger', 'Foto profil gagal disimpan.');
    return $current;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();

    if (!$ready) {
        set_flash('danger', 'Database belum tersedia. Profil tidak dapat disimpan.');
        redirect('profil.php');
    }

    // Setiap crew hanya dapat mengubah profilnya sendiri: id diambil dari
    // session, bukan dari form.
    $nama = sanitize_pelanggan($_POST['nama'] ?? '', 100);
    $telepon = trim((string)($_POST['telepon'] ?? ''));
    $bio = trim(strip_tags((string)($_POST['bio'] ?? '')));
    $bio = (string)preg_replace('/\s+/u', ' ', $bio);
    if (function_exists('mb_substr')) {
        $bio = mb_substr($bio, 0, 255);
    } else {
        $bio = substr($bio, 0, 255);
    }
    $namaLength = function_exists('mb_strlen') ? mb_strlen($nama) : strlen($nama);

    if ($namaLength < 2) {
        set_flash('danger', 'Nama wajib diisi dan minimal 2 karakter.');
        redirect('profil.php');
    }
    if ($telepon !== '' && !preg_match('/^(?=.*[0-9])[0-9+\s()\-]{5,30}$/u', $telepon)) {
        set_flash('danger', 'Nomor telepon tidak valid. Gunakan angka, spasi, +, -, atau tanda kurung.');
        redirect('profil.php');
    }

    $foto = profil_upload_foto((string)($profile['foto'] ?? ''), $userId);
    $ok = db_exec('UPDATE users SET nama = ?, telepon = ?, bio = ?, foto = ? WHERE id = ?', [$nama, $telepon, $bio, $foto, $userId]);

    if ($ok) {
        if ($nama !== (string)$profile['nama']) {
            // Jaga agar nama mitra UMKM tetap sinkron dengan akun yang ditautkan.
            db_exec('UPDATE mitra_umkm SET pemilik = ? WHERE user_id = ?', [$nama, $userId]);
        }
        $_SESSION['user']['name'] = $nama;
        $_SESSION['user']['telepon'] = $telepon;
        $_SESSION['user']['bio'] = $bio;
        $_SESSION['user']['foto'] = $foto;
        log_aktivitas($pdo, $userId, 'profil', 'Ubah profil', 'user#' . $userId, 'Nama: ' . $nama);
        set_flash('success', 'Profil berhasil disimpan. Nama baru langsung dipakai di seluruh aplikasi.');
    } else {
        set_flash('danger', 'Profil gagal disimpan. Coba lagi.');
    }
    redirect('profil.php');
}

$stats = ['orders' => 0, 'payments' => 0, 'omzet' => 0, 'shifts' => 0, 'activities' => 0];
$activities = [];
$partner = null;
if ($ready) {
    $stats = [
        'orders' => (int)(db_one('SELECT COUNT(*) AS total FROM pesanan WHERE pelayan_id = ?', [$userId])['total'] ?? 0),
        'payments' => (int)(db_one('SELECT COUNT(*) AS total FROM pembayaran WHERE kasir_id = ?', [$userId])['total'] ?? 0),
        'omzet' => (float)(db_one('SELECT COALESCE(SUM(jumlah_bayar - refund_nominal), 0) AS total FROM pembayaran WHERE kasir_id = ?', [$userId])['total'] ?? 0),
        'shifts' => (int)(db_one('SELECT COUNT(*) AS total FROM shift_kasir WHERE kasir_id = ?', [$userId])['total'] ?? 0),
        'activities' => (int)(db_one('SELECT COUNT(*) AS total FROM log_aktivitas WHERE user_id = ?', [$userId])['total'] ?? 0),
    ];
    $partner = db_one('SELECT nama_usaha, kontak, komisi_persen, status FROM mitra_umkm WHERE user_id = ? LIMIT 1', [$userId]);

    foreach (db_all('SELECT created_at, modul, aksi, keterangan FROM log_aktivitas WHERE user_id = ? ORDER BY created_at DESC LIMIT 8', [$userId]) as $log) {
        $activities[] = [
            'time' => (string)$log['created_at'],
            'title' => (string)$log['aksi'],
            'detail' => trim((string)$log['modul'] . ((string)$log['keterangan'] !== '' ? ' · ' . (string)$log['keterangan'] : '')),
            'icon' => 'spark',
            'tone' => 'sage',
        ];
    }
    foreach (db_all('SELECT l.created_at, l.aksi, l.status_baru, p.kode_pesanan
                     FROM log_pesanan l LEFT JOIN pesanan p ON p.id = l.pesanan_id
                     WHERE l.user_id = ? ORDER BY l.created_at DESC LIMIT 8', [$userId]) as $log) {
        $reference = (string)($log['kode_pesanan'] ?? '') !== '' ? 'Pesanan ' . (string)$log['kode_pesanan'] : 'Pesanan';
        $status = (string)($log['status_baru'] ?? '');
        $activities[] = [
            'time' => (string)$log['created_at'],
            'title' => (string)$log['aksi'],
            'detail' => trim($reference . ($status !== '' ? ' · ' . status_label($status) : '')),
            'icon' => 'clipboard',
            'tone' => 'clay',
        ];
    }
    usort($activities, static fn(array $a, array $b): int => (int)strtotime($b['time']) <=> (int)strtotime($a['time']));
    $activities = array_slice($activities, 0, 8);
}

$statCards = [
    ['label' => 'Pesanan ditangani', 'value' => number_format($stats['orders'], 0, ',', '.') . ' pesanan', 'icon' => 'receipt', 'tone' => 'sage', 'caption' => 'sebagai pelayan'],
    ['label' => 'Pembayaran dicatat', 'value' => number_format($stats['payments'], 0, ',', '.') . ' transaksi', 'icon' => 'wallet', 'tone' => 'clay', 'caption' => money($stats['omzet']) . ' neto'],
    ['label' => 'Shift dibuka', 'value' => number_format($stats['shifts'], 0, ',', '.') . ' shift', 'icon' => 'clock', 'tone' => 'gold', 'caption' => 'riwayat kasir'],
    ['label' => 'Aktivitas tercatat', 'value' => number_format($stats['activities'], 0, ',', '.') . ' log', 'icon' => 'clipboard', 'tone' => 'blue', 'caption' => 'perubahan data'],
];

$activeMenu = 'profil';
$pageTitle = 'Profil Saya';
$pageSubtitle = 'Kelola identitas dan lihat ringkasan aktivitas Anda di workspace ' . cafe_nama() . '.';
$topbarStats = $ready ? data_dashboard($pdo, (string)$profile['role'], $userId) : [];
require __DIR__ . '/layout/header.php';
?>
<div class="page-heading">
  <div class="page-heading-copy">
    <span class="eyebrow">Profil crew · identitas &amp; aktivitas</span>
    <h1 class="page-title">Profil Saya</h1>
    <p class="page-subtitle">Nama yang Anda ubah di sini langsung dipakai di dashboard, dapur, antar pesanan, dan struk. Email &amp; role tetap dikelola Owner.</p>
  </div>
  <div class="page-actions"><a class="btn btn-ghost" href="<?= e(url('dashboard.php')) ?>"><?= icon('arrow-right') ?> Kembali</a><a class="btn btn-primary" href="#formProfil"><?= icon('edit') ?> Ubah profil</a></div>
</div>

<section class="profile-hero">
  <div class="profile-hero-body">
    <?= avatar_html($profile, 'profile-avatar') ?>
    <div class="profile-identity">
      <span class="eyebrow"><?= e(strtoupper(role_label((string)$profile['role']))) ?></span>
      <h2><?= e($profile['nama']) ?></h2>
      <p><?= icon('lock') ?> <?= e($profile['email'] !== '' ? $profile['email'] : 'Email belum diisi') ?></p>
      <div class="profile-badges">
        <span class="profile-badge"><?= icon('check') ?> <?= (int)($profile['is_active'] ?? 1) === 1 ? 'Akun aktif' : 'Akun nonaktif' ?></span>
        <span class="profile-badge"><?= icon('calendar') ?> Bergabung <?= e(format_date_id($profile['created_at'] ?? null, false)) ?></span>
        <span class="profile-badge"><?= icon('clock') ?> Login terakhir <?= e(relative_time($profile['last_login'] ?? null)) ?></span>
      </div>
    </div>
    <a class="btn btn-light profile-hero-cta" href="#formProfil"><?= icon('edit') ?> Perbarui data</a>
  </div>
</section>

<div class="stats-grid">
  <?php foreach ($statCards as $card): ?>
    <article class="card stat-card">
      <div class="stat-top"><span class="stat-label"><?= e($card['label']) ?></span><span class="stat-icon <?= e($card['tone']) ?>"><?= icon($card['icon']) ?></span></div>
      <div class="stat-value"><?= e($card['value']) ?></div>
      <div class="stat-foot"><span class="stat-trend"><?= icon('spark') ?> Pribadi</span><span><?= e($card['caption']) ?></span></div>
    </article>
  <?php endforeach; ?>
</div>

<div class="content-grid two-thirds">
  <div class="stack">
    <section class="card">
      <div class="card-header"><div><h3>Informasi akun</h3><p>Data yang tersimpan pada profil Anda</p></div><span class="badge badge-ready">Terverifikasi</span></div>
      <div class="card-body">
        <div class="profile-info-list">
          <div class="profile-info-row"><span>Nama lengkap</span><strong><?= e($profile['nama']) ?></strong></div>
          <div class="profile-info-row"><span>Email Gmail</span><strong><?= e($profile['email'] !== '' ? $profile['email'] : '-') ?></strong></div>
          <div class="profile-info-row"><span>Role / jabatan</span><strong><span class="role-pill <?= e($profile['role']) ?>"><?= e(role_label((string)$profile['role'])) ?></span></strong></div>
          <div class="profile-info-row"><span>Nomor telepon</span><strong><?= e($profile['telepon'] !== '' ? $profile['telepon'] : '-') ?></strong></div>
          <div class="profile-info-row"><span>Catatan singkat</span><strong><?= e($profile['bio'] !== '' ? $profile['bio'] : '-') ?></strong></div>
          <div class="profile-info-row"><span>Bergabung</span><strong><?= e(format_date_id($profile['created_at'] ?? null)) ?></strong></div>
          <div class="profile-info-row"><span>Login terakhir</span><strong><?= e(format_date_id($profile['last_login'] ?? null)) ?></strong></div>
        </div>
        <?php if ($partner): ?>
          <div class="profile-partner"><span class="notification-symbol sage"><?= icon('store') ?></span><div><strong>Mitra: <?= e($partner['nama_usaha']) ?></strong><small><?= e($partner['komisi_persen']) ?>% komisi cafe · <?= e($partner['status']) ?> · <?= e($partner['kontak'] ?? '-') ?></small></div></div>
        <?php endif; ?>
      </div>
    </section>

    <section class="card">
      <div class="card-header"><div><h3>Aktivitas terbaru</h3><p>Riwayat tindakan yang tercatat atas nama Anda</p></div><?= icon('clipboard') ?></div>
      <div class="card-body">
        <div class="profile-timeline">
          <?php foreach ($activities as $activity): ?>
            <div class="profile-timeline-item"><span class="activity-icon <?= e($activity['tone']) ?>"><?= icon($activity['icon']) ?></span><div class="activity-copy"><strong><?= e($activity['title']) ?></strong><span><?= e($activity['detail']) ?></span></div><span class="activity-time"><?= e(relative_time($activity['time'])) ?></span></div>
          <?php endforeach; ?>
          <?php if (!$activities): ?><div class="empty-state"><div class="empty-state-icon"><?= icon('clipboard') ?></div><strong>Belum ada aktivitas</strong><p>Tindakan Anda di workspace akan tercatat di sini.</p></div><?php endif; ?>
        </div>
      </div>
    </section>
  </div>

  <section class="card" id="formProfil">
    <div class="card-header"><div><h3>Ubah profil</h3><p>Perbarui data diri Anda sendiri</p></div><?= icon('user') ?></div>
    <form method="post" enctype="multipart/form-data">
      <?= csrf_input() ?>
      <input type="hidden" name="action" value="update">
      <div class="card-body">
        <div class="form-grid">
          <div class="form-group full"><label class="form-label" for="profileNama">Nama crew</label><input class="form-control" id="profileNama" name="nama" value="<?= e($profile['nama']) ?>" maxlength="100" required placeholder="Nama yang dipakai di aplikasi"><small class="form-hint">Nama Anda sendiri yang dapat diubah. Perubahan langsung terlihat di seluruh halaman.</small></div>
          <div class="form-group full"><label class="form-label" for="profileTelepon">Nomor telepon <span class="form-hint">(opsional)</span></label><input class="form-control" id="profileTelepon" name="telepon" value="<?= e($profile['telepon']) ?>" maxlength="30" placeholder="08xxxxxxxxxx"></div>
          <div class="form-group full"><label class="form-label" for="profileBio">Catatan singkat <span class="form-hint">(opsional)</span></label><textarea class="form-control" id="profileBio" name="bio" rows="3" maxlength="255" placeholder="Contoh: Bertugas di shift sore"><?= e($profile['bio']) ?></textarea></div>
          <div class="form-group full"><label class="form-label" for="profileFoto">Foto profil</label><input class="form-control" id="profileFoto" name="foto_upload" type="file" accept="image/jpeg,image/png,image/webp"><small class="form-hint">JPG/PNG/WEBP, maksimal 2 MB. Kosongkan bila tidak ingin mengganti.</small></div>
          <div class="form-group full"><label class="form-label">Foto saat ini</label><div class="flex gap-10" style="align-items:center"><?= avatar_html($profile, 'avatar-lg') ?><label class="checkbox-line"><input type="checkbox" name="hapus_foto" value="1"> Hapus foto profil</label></div></div>
        </div>
        <div class="profile-note"><?= icon('lock') ?><span>Email dan role tidak dapat diubah sendiri. Hubungi Owner bila data login perlu diperbarui.</span></div>
      </div>
      <div class="modal-foot"><button class="btn btn-primary" type="submit"><?= icon('check') ?> Simpan profil</button></div>
    </form>
  </section>
</div>
<?php require __DIR__ . '/layout/footer.php'; ?>
