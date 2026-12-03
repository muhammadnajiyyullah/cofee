<?php
declare(strict_types=1);

require_once __DIR__ . '/config/auth.php';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'logout') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        http_response_code(419);
        exit('Sesi formulir kedaluwarsa. Muat ulang halaman lalu coba lagi.');
    }
    auth_logout(db());
}

// Sinkronkan profil session dengan data user terbaru (nama/role/aktif).
sync_user_session(db());

if (current_user()) {
    redirect('dashboard.php');
}

// Login otomatis dari perangkat yang pernah dicentang "Ingat perangkat ini".
auth_attempt_remember(db());
if (current_user()) {
    redirect('dashboard.php');
}

$pdo = db();
$step = !empty($_SESSION['otp_email']) ? 'verify' : 'email';
$email = (string)($_SESSION['otp_email'] ?? '');
$error = '';
$notice = '';
$devCode = (string)($_SESSION['otp_dev_code'] ?? '');
$smtpReady = mail_is_configured();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!verify_csrf($_POST['csrf_token'] ?? null)) {
        $error = 'Sesi formulir tidak valid. Muat ulang halaman lalu coba lagi.';
    } else {
        $action = (string)($_POST['action'] ?? 'request');

        if ($action === 'cancel') {
            unset($_SESSION['otp_email'], $_SESSION['otp_remember'], $_SESSION['otp_sent_at'], $_SESSION['otp_requested_at'], $_SESSION['otp_dev_code']);
            $step = 'email';
            $email = '';
        } elseif ($action === 'verify') {
            $code = trim((string)($_POST['code'] ?? ''));
            try {
                $user = auth_verify_otp($pdo, $code);
                $remember = (bool)($_SESSION['otp_remember'] ?? false);
                auth_login_user($pdo, $user, $remember);
                redirect('dashboard.php');
            } catch (Throwable $exception) {
                $error = pesan_exception($exception, 'Kode OTP tidak dapat diverifikasi.');
                $step = 'verify';
                $email = (string)($_SESSION['otp_email'] ?? $email);
            }
        } else {
            // Permintaan kode baru atau kirim ulang.
            $email = trim((string)($_POST['email'] ?? $email));
            $remember = isset($_POST['remember']) || !empty($_SESSION['otp_remember']);
            try {
                $result = auth_request_otp($pdo, $email, $remember);
                $_SESSION['otp_dev_code'] = $result['dev_code'] ?? '';
                $devCode = (string)($_SESSION['otp_dev_code'] ?? '');
                $step = 'verify';
                $notice = $result['sent']
                    ? 'Kode 6 digit telah dikirim ke ' . $result['email'] . '.'
                    : 'SMTP belum diatur, jadi kode ditampilkan di layar untuk mode pengembangan.';
            } catch (Throwable $exception) {
                $error = pesan_exception($exception, 'Kode tidak dapat dikirim. Coba lagi.');
                $step = 'email';
            }
        }
    }
}

$step = $step === 'verify' && !empty($_SESSION['otp_email']) ? 'verify' : 'email';
$email = $step === 'verify' ? (string)$_SESSION['otp_email'] : $email;
$pageTitle = 'Masuk Workspace';
?><!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <meta name="theme-color" content="#202a25">
  <title>Masuk · <?= e(cafe_nama()) ?></title>
  <link rel="icon" href="<?= e(url('assets/img/favicon.svg')) ?>" type="image/svg+xml">
  <link rel="apple-touch-icon" href="<?= e(url('assets/img/apple-touch-icon.png')) ?>">
  <link rel="manifest" href="<?= e(url('manifest.php')) ?>">
  <meta name="apple-mobile-web-app-capable" content="yes">
  <meta name="apple-mobile-web-app-title" content="<?= e(cafe_nama()) ?>">
  <link rel="stylesheet" href="<?= e(url('assets/css/style.css')) ?>">
</head>
<body data-base="<?= e(app_base_url()) ?>" data-csrf="<?= e(csrf_token()) ?>">
<main class="auth-page">
  <div class="auth-shell">
    <section class="auth-visual">
      <div class="auth-brand">
        <span class="brand-mark <?= cafe_logo() !== '' ? 'has-logo' : '' ?>"><span class="brand-mark-dot"></span><?= cafe_logo_html('brand-logo') ?: icon('coffee') ?></span>
        <span class="brand-copy"><strong><?= cafe_brand_html() ?></strong><small>CAFE · COFFEE · COMMUNITY</small></span>
      </div>
      <div class="auth-cup-art" aria-hidden="true">
        <svg viewBox="0 0 140 140" fill="none"><circle cx="70" cy="70" r="59" stroke="#f3e6b8" stroke-opacity=".3"/><circle cx="70" cy="70" r="43" stroke="#f3e6b8" stroke-opacity=".2" stroke-dasharray="3 7"/><path d="M41 64h58v29c0 15-10 25-25 25h-8c-15 0-25-10-25-25V64Z" fill="#f3e6b8" fill-opacity=".14" stroke="#f3e6b8" stroke-width="2"/><path d="M99 75h8c12 0 16 15 6 22-4 3-8 4-14 4" stroke="#f3e6b8" stroke-width="5" stroke-linecap="round"/><path d="M55 46c-5-8 5-10 0-18M70 46c-5-8 5-10 0-18M85 46c-5-8 5-10 0-18" stroke="#f3e6b8" stroke-width="2.5" stroke-linecap="round" stroke-opacity=".7"/></svg>
      </div>
      <div class="auth-copy">
        <span class="eyebrow">Operational workspace · 01</span>
        <h1>Satu alur,<br>semua<sub>terukur</sub>.</h1>
        <p>Pesan dan bayar di kasir, dapur menyiapkan, pelayan mengantar. Satu alur yang rapi dari meja sampai struk.</p>
        <div class="flex gap-9 mt-18"><span class="demo-tag"><?= icon('lock') ?> Login OTP Gmail</span><span class="demo-tag"><?= icon('phone') ?> Ingat perangkat</span></div>
      </div>
      <div class="auth-metrics">
        <div class="auth-metric"><strong>1</strong><span>akun Gmail</span></div>
        <div class="auth-metric"><strong>6</strong><span>digit OTP</span></div>
        <div class="auth-metric"><strong>24/7</strong><span>catatan otomatis</span></div>
      </div>
    </section>

    <section class="auth-form-side">
      <?php if ($step === 'verify'): ?>
        <div class="auth-form-head">
          <span class="eyebrow">Verifikasi · Langkah 2 dari 2</span>
          <h2>Cek email Anda</h2>
          <p>Masukkan 6 digit kode yang dikirim ke <strong><?= e($email) ?></strong>.</p>
        </div>
        <?php if ($error): ?><div class="flash flash-danger mb-14"><?= icon('alert') ?><span><?= e($error) ?></span></div><?php endif; ?>
        <?php if ($notice): ?><div class="flash flash-info mb-14"><?= icon('spark') ?><span><?= e($notice) ?></span></div><?php endif; ?>
        <?php if ($devCode !== ''): ?>
          <div class="otp-dev-card">
            <span class="eyebrow">Mode pengembangan</span>
            <p>SMTP Gmail belum diatur. Gunakan kode berikut untuk masuk:</p>
            <strong class="otp-dev-code"><?= e($devCode) ?></strong>
            <small>Atur <code>SMTP_USER</code> dan <code>SMTP_PASS</code> agar kode dikirim ke Gmail.</small>
          </div>
        <?php endif; ?>
        <form class="auth-form" method="post" autocomplete="off">
          <?= csrf_input() ?>
          <input type="hidden" name="action" value="verify">
          <div class="auth-field">
            <label class="form-label" for="code">Kode OTP</label>
            <div class="auth-control">
              <span class="auth-field-icon"><?= icon('lock') ?></span>
              <input class="form-control otp-input" id="code" name="code" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="000000" autocomplete="one-time-code" autofocus required>
            </div>
            <small class="form-hint">Kode berlaku 10 menit dan hanya dapat dipakai sekali.</small>
          </div>
          <button class="btn btn-primary auth-submit" type="submit">Masuk ke dashboard <?= icon('arrow-right') ?></button>
        </form>
        <div class="auth-helper-row">
          <form method="post" class="contents">
            <?= csrf_input() ?>
            <input type="hidden" name="action" value="request">
            <input type="hidden" name="email" value="<?= e($email) ?>">
            <input type="hidden" name="remember" value="<?= !empty($_SESSION['otp_remember']) ? '1' : '' ?>">
            <button class="btn btn-ghost btn-sm" type="submit"><?= icon('refresh') ?> Kirim ulang kode</button>
          </form>
          <form method="post" class="contents">
            <?= csrf_input() ?>
            <input type="hidden" name="action" value="cancel">
            <button class="btn btn-ghost btn-sm" type="submit">Ganti email</button>
          </form>
        </div>
      <?php else: ?>
        <div class="auth-form-head">
          <span class="eyebrow">Selamat datang · Langkah 1 dari 2</span>
          <h2>Masuk dengan Gmail</h2>
          <p>Masukkan Gmail yang terdaftar. Kami akan mengirim kode OTP 6 digit ke email tersebut.</p>
        </div>
        <?php if ($error): ?><div class="flash flash-danger mb-14"><?= icon('alert') ?><span><?= e($error) ?></span></div><?php endif; ?>
        <?php if (!$smtpReady): ?><div class="flash flash-info mb-14"><?= icon('spark') ?><span>SMTP belum diatur. Untuk pengembangan, kode OTP akan tampil di layar setelah email dikirim.</span></div><?php endif; ?>
        <form class="auth-form" method="post" autocomplete="on">
          <?= csrf_input() ?>
          <input type="hidden" name="action" value="request">
          <div class="auth-field">
            <label class="form-label" for="email">Alamat Gmail</label>
            <div class="auth-control">
              <span class="auth-field-icon"><?= icon('user') ?></span>
              <input class="form-control" id="email" name="email" type="email" value="<?= e($email) ?>" placeholder="nama@gmail.com" autocomplete="email" required>
            </div>
          </div>
          <div class="flex items-center justify-between"><label class="checkbox-line"><input type="checkbox" name="remember" checked> Ingat perangkat ini</label><span class="muted" style="font-size:10px">30 hari</span></div>
          <button class="btn btn-primary auth-submit" type="submit">Kirim kode OTP <?= icon('arrow-right') ?></button>
        </form>
        <p class="auth-note">Belum punya akses? Hubungi <strong>Owner</strong> agar Gmail Anda didaftarkan sebagai pengguna. Tidak ada akun demo pada aplikasi ini.</p>
      <?php endif; ?>
    </section>
  </div>
</main>
<script src="<?= e(url('assets/js/app.js')) ?>"></script>
</body>
</html>
