<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
require_once __DIR__ . '/../config/data.php';
wajib_owner();
$user = current_user();
$pdo = db();
$settings = cafe_settings($pdo, true);

/**
 * Bersihkan teks pengaturan dari karakter kontrol, lalu batasi panjangnya.
 */
function pengaturan_teks(string $value, int $max, bool $multiline = false): string
{
    $value = str_replace(["\0", "\r"], '', $value);
    $value = preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $value) ?? $value;
    if ($multiline) {
        $value = preg_replace('/[ \t]+/u', ' ', $value) ?? $value;
        $value = preg_replace("/\n{3,}/u", "\n\n", $value) ?? $value;
    } else {
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
    }
    $value = trim($value);
    return function_exists('mb_substr') ? mb_substr($value, 0, $max) : substr($value, 0, $max);
}

/** Ambil persentase pengaturan dan jepit ke rentang yang aman. */
function pengaturan_persen(string $key, float $default, float $max = 100): float
{
    $raw = $_POST[$key] ?? $default;
    if (!is_numeric($raw)) {
        return $default;
    }
    return round(min($max, max(0, (float)$raw)), 2);
}

/** Hapus berkas gambar lama di dalam folder pengaturan. */
function pengaturan_hapus_gambar(string $path, string $folder): void
{
    if ($path !== '' && str_starts_with($path, $folder . '/')) {
        $file = __DIR__ . '/../' . $path;
        if (is_file($file)) {
            @unlink($file);
        }
    }
}

function pengaturan_hapus_qris(string $path): void
{
    pengaturan_hapus_gambar($path, 'assets/img/qris');
}

function pengaturan_hapus_logo(string $path): void
{
    pengaturan_hapus_gambar($path, 'assets/img/logo');
}

/**
 * Simpan gambar pengaturan (QRIS/logo) ke folder aset. Hanya gambar raster
 * yang diterima; ekstensi, MIME asli, dan isi gambar semuanya diverifikasi.
 *
 * @param list<string> $errors
 */
function pengaturan_upload_gambar(
    string $field,
    string $folder,
    string $prefix,
    string $label,
    string $current,
    array &$errors
): string {
    if (empty($_FILES[$field]['tmp_name']) || !is_uploaded_file($_FILES[$field]['tmp_name'])) {
        return $current;
    }
    $file = $_FILES[$field];
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK || (int)$file['size'] > 2 * 1024 * 1024) {
        $errors[] = 'Gambar ' . $label . ' gagal diunggah (maksimal 2 MB).';
        return $current;
    }
    $allowed = ['jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];
    $extension = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
    if (!isset($allowed[$extension])) {
        $errors[] = 'Gambar ' . $label . ' harus berformat JPG, PNG, atau WEBP.';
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
        $errors[] = 'Gambar ' . $label . ' tidak valid.';
        return $current;
    }
    $absoluteFolder = __DIR__ . '/../' . $folder;
    if (!is_dir($absoluteFolder) && !mkdir($absoluteFolder, 0775, true)) {
        $errors[] = 'Folder unggahan ' . $label . ' tidak dapat dibuat.';
        return $current;
    }
    $filename = $prefix . '-' . bin2hex(random_bytes(5)) . '.' . $extension;
    if (move_uploaded_file($tmp, $absoluteFolder . '/' . $filename)) {
        return $folder . '/' . $filename;
    }
    $errors[] = 'Gambar ' . $label . ' gagal disimpan.';
    return $current;
}

/** @param list<string> $errors */
function pengaturan_upload_qris(string $current, array &$errors): string
{
    return pengaturan_upload_gambar('qris_upload', 'assets/img/qris', 'qris', 'QRIS', $current, $errors);
}

/** @param list<string> $errors */
function pengaturan_upload_logo(string $current, array &$errors): string
{
    return pengaturan_upload_gambar('logo_upload', 'assets/img/logo', 'logo', 'logo cafe', $current, $errors);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_csrf();
    if (!database_ready($pdo)) {
        set_flash('danger', 'Database belum tersedia. Pengaturan tidak dapat disimpan.');
        redirect('owner/pengaturan.php');
    }
    $nama = pengaturan_teks((string)($_POST['nama_cafe'] ?? ''), 80);
    $alamat = pengaturan_teks((string)($_POST['alamat'] ?? ''), 255);
    $telepon = pengaturan_teks((string)($_POST['telepon'] ?? ''), 30);
    $footer = pengaturan_teks((string)($_POST['footer_struk'] ?? ''), 500, true);
    $zona = trim((string)($_POST['zona_waktu'] ?? 'Asia/Jakarta'));
    if (!in_array($zona, DateTimeZone::listIdentifiers(), true)) {
        $zona = 'Asia/Jakarta';
    }
    if ($nama === '') {
        set_flash('danger', 'Nama cafe wajib diisi.');
        redirect('owner/pengaturan.php');
    }
    $pajak = pengaturan_persen('pajak_persen', 0.0);
    $service = pengaturan_persen('service_persen', 0.0);
    $diskonMaks = pengaturan_persen('diskon_maks_persen', 100.0);
    $stokMinimum = min(99999, max(0, (int)($_POST['stok_minimum'] ?? 8)));

    $qrisLama = (string)($settings['qris_image'] ?? '');
    $logoLama = (string)($settings['logo_cafe'] ?? '');
    $uploadErrors = [];
    $hapusQris = isset($_POST['hapus_qris']);
    $hapusLogo = isset($_POST['hapus_logo']);
    $qris = $hapusQris ? '' : pengaturan_upload_qris($qrisLama, $uploadErrors);
    $logo = $hapusLogo ? '' : pengaturan_upload_logo($logoLama, $uploadErrors);
    $values = [
        'nama_cafe' => $nama,
        'alamat' => $alamat,
        'telepon' => $telepon,
        'footer_struk' => $footer,
        'pajak_persen' => (string)$pajak,
        'service_persen' => (string)$service,
        'diskon_maks_persen' => (string)$diskonMaks,
        'stok_minimum' => (string)$stokMinimum,
        'qris_image' => $qris,
        'logo_cafe' => $logo,
        'zona_waktu' => $zona,
    ];
    $ok = cafe_setting_save($pdo, $values);
    if ($ok) {
        date_default_timezone_set($zona);
        if ($hapusQris || ($qris !== '' && $qris !== $qrisLama)) {
            pengaturan_hapus_qris($qrisLama);
        }
        if ($hapusLogo || ($logo !== '' && $logo !== $logoLama)) {
            pengaturan_hapus_logo($logoLama);
        }
        $detail = 'Nama: ' . $nama . ' · Zona: ' . $zona . ' · Pajak ' . $pajak . '% · Service ' . $service
            . '% · QRIS ' . ($qris !== '' ? 'aktif' : 'kosong') . ' · Logo ' . ($logo !== '' ? 'aktif' : 'kosong');
        log_aktivitas($pdo, (int)$user['id'], 'pengaturan', 'Simpan pengaturan', 'pengaturan#umum',
            function_exists('mb_substr') ? mb_substr($detail, 0, 255) : substr($detail, 0, 255));
    }
    if (!$ok) {
        set_flash('danger', 'Pengaturan cafe gagal disimpan.');
    } elseif ($uploadErrors) {
        set_flash('danger', 'Pengaturan tersimpan, tetapi sebagian gambar gagal: ' . implode(' ', $uploadErrors));
    } else {
        set_flash('success', 'Pengaturan cafe berhasil disimpan dan langsung dipakai seluruh aplikasi.');
    }
    redirect('owner/pengaturan.php');
}

$settings = cafe_settings($pdo, true);
$topbarStats = data_dashboard($pdo, 'owner', (int)$user['id']);
$activeMenu = 'settings';
$pageTitle = 'Pengaturan Cafe';
$pageSubtitle = 'Identitas toko, pajak, service, dan tampilan struk yang dipakai seluruh modul.';
require __DIR__ . '/../layout/header.php';
?>
<div class="page-heading"><div class="page-heading-copy"><span class="eyebrow">Owner control · store profile</span><h1 class="page-title">Pengaturan Cafe</h1><p class="page-subtitle">Perubahan di sini langsung dipakai di sidebar, judul halaman, login, PWA, kasir, dan struk.</p></div><div class="page-actions"><span class="demo-tag"><?= icon('lock') ?> Khusus Owner</span></div></div>

<section class="card identity-preview mb-18" aria-live="polite">
  <div class="identity-preview-mark"><?= cafe_logo_html('identity-preview-logo') ?: icon('coffee') ?></div>
  <div class="identity-preview-copy">
    <span class="eyebrow">Pratinjau identitas</span>
    <strong id="previewNama"><?= e((string)$settings['nama_cafe']) ?></strong>
    <small id="previewAlamat"><?= e((string)($settings['alamat'] ?? '')) ?></small>
    <small id="previewKontak"><?= ($settings['telepon'] ?? '') !== '' ? e((string)$settings['telepon']) : 'Telepon belum diisi' ?></small>
  </div>
  <div class="identity-preview-foot"><?= icon('spark') ?> Zona waktu <strong id="previewZona"><?= e((string)$settings['zona_waktu']) ?></strong> · berlaku setelah disimpan.</div>
</section>

<form method="post" enctype="multipart/form-data">
  <?= csrf_input() ?>
  <div class="content-grid two-thirds mb-18">
    <section class="card">
      <div class="card-header"><div><h3>Identitas &amp; struk</h3><p>Muncul pada struk thermal dan halaman publik.</p></div><?= icon('store') ?></div>
      <div class="card-body">
        <div class="form-grid">
          <div class="form-group full"><label class="form-label" for="namaCafe">Nama cafe</label><input class="form-control" id="namaCafe" name="nama_cafe" value="<?= e((string)$settings['nama_cafe']) ?>" required></div>
          <div class="form-group full"><label class="form-label" for="alamatCafe">Alamat</label><input class="form-control" id="alamatCafe" name="alamat" value="<?= e((string)$settings['alamat']) ?>" placeholder="Jl. Rasa Nusantara No. 08"></div>
          <div class="form-group"><label class="form-label" for="teleponCafe">Telepon / WhatsApp</label><input class="form-control" id="teleponCafe" name="telepon" value="<?= e((string)$settings['telepon']) ?>" placeholder="0812 3456 7890"></div>
          <div class="form-group"><label class="form-label" for="zonaWaktu">Zona waktu</label><select class="form-select" id="zonaWaktu" name="zona_waktu"><?php foreach (['Asia/Jakarta', 'Asia/Makassar', 'Asia/Jayapura'] as $zone): ?><option value="<?= e($zone) ?>" <?= (string)$settings['zona_waktu'] === $zone ? 'selected' : '' ?>><?= e($zone) ?></option><?php endforeach; ?></select></div>
          <div class="form-group full">
            <label class="form-label" for="logoUpload">Logo / foto profil cafe</label>
            <div class="settings-image-row">
              <div class="settings-image-box">
                <?php if (($settings['logo_cafe'] ?? '') !== ''): ?>
                  <img id="logoPreview" src="<?= e(image_url((string)$settings['logo_cafe'])) ?>" alt="Logo cafe">
                <?php else: ?>
                  <span id="logoPlaceholder"><?= icon('coffee') ?></span>
                  <img id="logoPreview" src="" alt="Logo cafe" hidden>
                <?php endif; ?>
              </div>
              <div class="settings-image-copy">
                <input class="form-control" id="logoUpload" name="logo_upload" type="file" accept="image/jpeg,image/png,image/webp">
                <small class="form-hint">JPG/PNG/WEBP, maksimal 2 MB. Dipakai di sidebar, halaman login, pratinjau identitas, struk, dan PWA.</small>
                <?php if (($settings['logo_cafe'] ?? '') !== ''): ?><label class="checkbox-line"><input type="checkbox" name="hapus_logo" value="1"> Hapus logo</label><?php endif; ?>
              </div>
            </div>
          </div>
          <div class="form-group full"><label class="form-label" for="footerStruk">Catatan kaki struk</label><textarea class="form-control" id="footerStruk" name="footer_struk" rows="2" placeholder="Terima kasih sudah singgah."><?= e((string)$settings['footer_struk']) ?></textarea></div>
        </div>
      </div>
    </section>

    <section class="card">
      <div class="card-header"><div><h3>Biaya tambahan</h3><p>Pajak dihitung setelah service.</p></div><?= icon('receipt') ?></div>
      <div class="card-body">
        <div class="form-grid">
          <div class="form-group"><label class="form-label" for="pajakPersen">Pajak (%)</label><input class="form-control" id="pajakPersen" name="pajak_persen" type="number" min="0" max="100" step="0.01" value="<?= e((string)(float)$settings['pajak_persen']) ?>"></div>
          <div class="form-group"><label class="form-label" for="servicePersen">Service (%)</label><input class="form-control" id="servicePersen" name="service_persen" type="number" min="0" max="100" step="0.01" value="<?= e((string)(float)$settings['service_persen']) ?>"></div>
          <div class="form-group"><label class="form-label" for="diskonMaks">Diskon maksimal (%)</label><input class="form-control" id="diskonMaks" name="diskon_maks_persen" type="number" min="0" max="100" step="0.01" value="<?= e((string)(float)$settings['diskon_maks_persen']) ?>"><small class="form-hint">Batas diskon manual yang dapat diberikan kasir.</small></div>
          <div class="form-group"><label class="form-label" for="stokMinimum">Ambang stok menipis</label><input class="form-control" id="stokMinimum" name="stok_minimum" type="number" min="0" step="1" value="<?= e((string)(int)$settings['stok_minimum']) ?>"><small class="form-hint">Dipakai untuk peringatan di dashboard.</small></div>
        </div>
      </div>
    </section>
  </div>

  <section class="card mb-18">
    <div class="card-header"><div><h3>QRIS pembayaran</h3><p>Opsional. Gambar ditampilkan di halaman pembayaran kasir.</p></div><?= icon('phone') ?></div>
    <div class="card-body">
      <div class="form-grid">
        <div class="form-group"><label class="form-label" for="qrisUpload">Unggah gambar QRIS</label><input class="form-control" id="qrisUpload" name="qris_upload" type="file" accept="image/jpeg,image/png,image/webp"><small class="form-hint">JPG/PNG/WEBP, maksimal 2 MB.</small></div>
        <div class="form-group"><label class="form-label">Gambar saat ini</label><?php if (($settings['qris_image'] ?? '') !== ''): ?><div class="flex gap-10" style="align-items:center"><img src="<?= e(image_url((string)$settings['qris_image'])) ?>" alt="QRIS" style="width:96px;height:96px;object-fit:contain;border-radius:8px;background:#fff"><label class="checkbox-line"><input type="checkbox" name="hapus_qris" value="1"> Hapus gambar</label></div><?php else: ?><p class="muted" style="font-size:12px">Belum ada gambar QRIS.</p><?php endif; ?></div>
      </div>
    </div>
  </section>

  <div class="page-actions" style="justify-content:flex-end"><button class="btn btn-primary" type="submit"><?= icon('check') ?> Simpan pengaturan</button></div>
</form>
<script>
(function(){
  const pairs = [
    ['namaCafe', 'previewNama'],
    ['alamatCafe', 'previewAlamat'],
    ['teleponCafe', 'previewKontak'],
    ['zonaWaktu', 'previewZona']
  ];
  function sync(){
    pairs.forEach(([sourceId, targetId]) => {
      const source = document.getElementById(sourceId);
      const target = document.getElementById(targetId);
      if (!source || !target) return;
      const value = (source.value || '').trim();
      target.textContent = value || (targetId === 'previewKontak' ? 'Telepon belum diisi' : '-');
    });
  }
  pairs.forEach(([sourceId]) => {
    const source = document.getElementById(sourceId);
    source?.addEventListener('input', sync);
    source?.addEventListener('change', sync);
  });
  sync();

  const logoInput = document.getElementById('logoUpload');
  logoInput?.addEventListener('change', () => {
    const file = logoInput.files?.[0];
    const preview = document.getElementById('logoPreview');
    const placeholder = document.getElementById('logoPlaceholder');
    if (!file || !preview) return;
    preview.src = URL.createObjectURL(file);
    preview.hidden = false;
    if (placeholder) placeholder.hidden = true;
  });
}());
</script>
<?php require __DIR__ . '/../layout/footer.php'; ?>
