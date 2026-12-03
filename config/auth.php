<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';
require_once __DIR__ . '/mailer.php';
require_once __DIR__ . '/data.php';

const OTP_TTL_SECONDS = 600;       // Kode berlaku 10 menit.
const OTP_COOLDOWN_SECONDS = 60;   // Jeda minimal antar permintaan.
const OTP_MAX_PER_WINDOW = 5;      // Maksimal permintaan per 15 menit.
const OTP_MAX_PER_IP_WINDOW = 12;  // Maksimal permintaan per IP per 15 menit.
const OTP_MAX_ATTEMPTS = 5;        // Salah kode maksimal sebelum kode hangus.
const REMEMBER_DAYS = 30;          // "Ingat perangkat ini" berlaku 30 hari.
const REMEMBER_COOKIE = 'kopinusa_device';

function auth_normalize_email(string $email): string
{
    return strtolower(trim($email));
}

function auth_valid_email(string $email): bool
{
    return $email !== '' && strlen($email) <= 190 && filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
}

function auth_find_user(?PDO $pdo, string $email): ?array
{
    if (!$pdo) {
        return null;
    }
    try {
        $statement = $pdo->prepare('SELECT id, nama, email, role, is_active, foto FROM users WHERE LOWER(email) = ? LIMIT 1');
        $statement->execute([auth_normalize_email($email)]);
        $row = $statement->fetch();
        return $row ?: null;
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Pencarian akun gagal: ' . $exception->getMessage());
        return null;
    }
}

/**
 * Buat kode OTP baru dan kirim ke Gmail pengguna.
 *
 * @return array{email:string,dev_code:?string,sent:bool}
 */
function auth_request_otp(?PDO $pdo, string $email, bool $remember): array
{
    if (!$pdo) {
        throw new RuntimeException('Database belum tersedia. Periksa koneksi MySQL terlebih dahulu.');
    }
    if (!database_ready($pdo)) {
        throw new RuntimeException('Database belum siap. Impor database/db_cafe.sql terlebih dahulu.');
    }

    $email = auth_normalize_email($email);
    if (!auth_valid_email($email)) {
        throw new RuntimeException('Masukkan alamat Gmail yang valid.');
    }

    // Batasi permintaan OTP per alamat IP agar satu jaringan tidak dapat
    // membanjiri pengiriman email atau menebak akun secara masif.
    $ip = substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
    if ($ip !== '') {
        $ipWindow = db_one('SELECT COUNT(*) AS total FROM login_otp WHERE ip = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$ip]);
        if ((int)($ipWindow['total'] ?? 0) >= OTP_MAX_PER_IP_WINDOW) {
            throw new RuntimeException('Terlalu banyak permintaan kode dari jaringan ini. Coba lagi beberapa menit lagi.');
        }
    }

    $user = auth_find_user($pdo, $email);
    if (!$user || (int)$user['is_active'] !== 1) {
        // Pesan sengaja dibuat umum agar tidak membocorkan email mana yang
        // terdaftar sebagai pengguna aktif.
        throw new RuntimeException('Jika email tersebut terdaftar dan aktif, kode OTP akan dikirim. Periksa kembali alamat email Anda.');
    }

    $latest = db_one('SELECT created_at FROM login_otp WHERE email = ? ORDER BY id DESC LIMIT 1', [$email]);
    if ($latest && time() - (int)strtotime((string)$latest['created_at']) < OTP_COOLDOWN_SECONDS) {
        $wait = OTP_COOLDOWN_SECONDS - (time() - (int)strtotime((string)$latest['created_at']));
        throw new RuntimeException('Tunggu ' . max(1, $wait) . ' detik sebelum meminta kode baru.');
    }

    $window = db_one('SELECT COUNT(*) AS total FROM login_otp WHERE email = ? AND created_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)', [$email]);
    if ((int)($window['total'] ?? 0) >= OTP_MAX_PER_WINDOW) {
        throw new RuntimeException('Terlalu banyak permintaan kode. Coba lagi beberapa menit lagi.');
    }

    $code = str_pad((string)random_int(0, 999999), 6, '0', STR_PAD_LEFT);
    $statement = $pdo->prepare('INSERT INTO login_otp (email, code_hash, expires_at, ip) VALUES (?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)');
    $statement->execute([
        $email,
        password_hash($code, PASSWORD_DEFAULT),
        OTP_TTL_SECONDS,
        substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45) ?: null,
    ]);

    $sent = send_otp_email($email, (string)$user['nama'], $code);
    if (!$sent && mail_is_configured()) {
        // Jangan tinggalkan kode yatim bila SMTP sudah diatur tetapi gagal.
        $pdo->prepare('DELETE FROM login_otp WHERE id = ?')->execute([(int)$pdo->lastInsertId()]);
        throw new RuntimeException('Kode gagal dikirim ke email. Periksa konfigurasi SMTP lalu coba lagi.');
    }

    $_SESSION['otp_email'] = $email;
    $_SESSION['otp_remember'] = $remember;
    $_SESSION['otp_sent_at'] = time();
    $_SESSION['otp_requested_at'] = time();

    return [
        'email' => $email,
        'dev_code' => (!$sent && otp_dev_expose()) ? $code : null,
        'sent' => $sent,
    ];
}

/**
 * Verifikasi kode OTP terbaru untuk email pada session.
 */
function auth_verify_otp(?PDO $pdo, string $code): array
{
    if (!$pdo) {
        throw new RuntimeException('Database belum tersedia.');
    }
    $email = auth_normalize_email((string)($_SESSION['otp_email'] ?? ''));
    if (!auth_valid_email($email)) {
        throw new RuntimeException('Sesi kode sudah berakhir. Masukkan Gmail Anda kembali.');
    }
    $code = trim($code);
    if (!preg_match('/^\d{6}$/', $code)) {
        throw new RuntimeException('Kode OTP terdiri dari 6 angka.');
    }

    $statement = $pdo->prepare('SELECT * FROM login_otp WHERE email = ? AND consumed_at IS NULL ORDER BY id DESC LIMIT 1');
    $statement->execute([$email]);
    $otp = $statement->fetch();
    if (!$otp) {
        throw new RuntimeException('Kode tidak ditemukan. Minta kode baru.');
    }
    if ((int)$otp['attempts'] >= OTP_MAX_ATTEMPTS) {
        throw new RuntimeException('Kode sudah hangus karena terlalu banyak percobaan. Minta kode baru.');
    }
    if (strtotime((string)$otp['expires_at']) < time()) {
        throw new RuntimeException('Kode sudah kedaluwarsa. Minta kode baru.');
    }
    if (!password_verify($code, (string)$otp['code_hash'])) {
        $pdo->prepare('UPDATE login_otp SET attempts = attempts + 1 WHERE id = ?')->execute([(int)$otp['id']]);
        $remaining = OTP_MAX_ATTEMPTS - ((int)$otp['attempts'] + 1);
        throw new RuntimeException($remaining > 0
            ? 'Kode OTP salah. Sisa percobaan: ' . $remaining . '.'
            : 'Kode OTP salah. Kode kini hangus, minta kode baru.');
    }

    $pdo->prepare('UPDATE login_otp SET consumed_at = NOW() WHERE id = ?')->execute([(int)$otp['id']]);
    $user = auth_find_user($pdo, $email);
    if (!$user || (int)$user['is_active'] !== 1) {
        throw new RuntimeException('Akun tidak aktif. Hubungi Owner.');
    }

    return $user;
}

function auth_login_user(?PDO $pdo, array $user, bool $remember): void
{
    session_regenerate_id(true);
    unset($_SESSION['csrf_token']);
    $_SESSION['user'] = [
        'id' => (int)$user['id'],
        'name' => (string)$user['nama'],
        'email' => (string)$user['email'],
        'role' => (string)$user['role'],
        'foto' => (string)($user['foto'] ?? ''),
        'device' => $remember,
    ];
    unset($_SESSION['otp_email'], $_SESSION['otp_remember'], $_SESSION['otp_sent_at'], $_SESSION['otp_requested_at'], $_SESSION['otp_dev_code']);

    if ($pdo) {
        try {
            $pdo->prepare('UPDATE users SET last_login = NOW() WHERE id = ?')->execute([(int)$user['id']]);
        } catch (Throwable $exception) {
            error_log('[KOPI NUSA] Update last_login gagal: ' . $exception->getMessage());
        }
    }

    if ($remember) {
        auth_issue_remember($pdo, (int)$user['id']);
    } else {
        auth_revoke_remember($pdo);
    }
}

function auth_cookie_options(int $expires): array
{
    $https = (!empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off')
        || (int)($_SERVER['SERVER_PORT'] ?? 0) === 443;
    return [
        'expires' => $expires,
        'path' => app_base_url(),
        'domain' => '',
        'secure' => $https,
        'httponly' => true,
        'samesite' => 'Lax',
    ];
}

function auth_issue_remember(?PDO $pdo, int $userId): void
{
    if (!$pdo || $userId < 1) {
        return;
    }
    $selector = bin2hex(random_bytes(9));
    $validator = bin2hex(random_bytes(32));
    $expires = time() + (REMEMBER_DAYS * 86400);
    try {
        $pdo->prepare('DELETE FROM remember_tokens WHERE user_id = ? AND expires_at < NOW()')->execute([$userId]);
        $statement = $pdo->prepare('INSERT INTO remember_tokens (user_id, selector, token_hash, expires_at) VALUES (?, ?, ?, FROM_UNIXTIME(?))');
        $statement->execute([$userId, $selector, hash('sha256', $validator), $expires]);
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Gagal menyimpan token perangkat: ' . $exception->getMessage());
        return;
    }
    setcookie(REMEMBER_COOKIE, $selector . ':' . $validator, auth_cookie_options($expires));
}

function auth_revoke_remember(?PDO $pdo): void
{
    $raw = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if ($raw !== '' && str_contains($raw, ':')) {
        [$selector] = explode(':', $raw, 2);
        if ($pdo && preg_match('/^[a-f0-9]{18}$/', $selector)) {
            try {
                $pdo->prepare('DELETE FROM remember_tokens WHERE selector = ?')->execute([$selector]);
            } catch (Throwable $exception) {
                error_log('[KOPI NUSA] Gagal menghapus token perangkat: ' . $exception->getMessage());
            }
        }
    }
    if (isset($_COOKIE[REMEMBER_COOKIE])) {
        setcookie(REMEMBER_COOKIE, '', auth_cookie_options(time() - 3600));
        unset($_COOKIE[REMEMBER_COOKIE]);
    }
}

/**
 * Login otomatis dari perangkat yang sudah diingat.
 */
function auth_attempt_remember(?PDO $pdo): bool
{
    if (current_user() || !$pdo) {
        return false;
    }
    $raw = (string)($_COOKIE[REMEMBER_COOKIE] ?? '');
    if ($raw === '' || !str_contains($raw, ':')) {
        return false;
    }
    [$selector, $validator] = explode(':', $raw, 2);
    if (!preg_match('/^[a-f0-9]{18}$/', $selector) || !preg_match('/^[a-f0-9]{64}$/', $validator)) {
        auth_revoke_remember($pdo);
        return false;
    }

    try {
        $statement = $pdo->prepare('SELECT r.*, u.id AS uid, u.nama, u.email, u.role, u.is_active, u.foto
                                    FROM remember_tokens r
                                    JOIN users u ON u.id = r.user_id
                                    WHERE r.selector = ? LIMIT 1');
        $statement->execute([$selector]);
        $row = $statement->fetch();
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Pembacaan token perangkat gagal: ' . $exception->getMessage());
        return false;
    }

    if (!$row || (int)$row['is_active'] !== 1 || strtotime((string)$row['expires_at']) < time()
        || !hash_equals((string)$row['token_hash'], hash('sha256', $validator))) {
        auth_revoke_remember($pdo);
        return false;
    }

    // Rotasi token setiap kali dipakai agar token lama tidak dapat dipakai ulang.
    try {
        $pdo->prepare('DELETE FROM remember_tokens WHERE id = ?')->execute([(int)$row['id']]);
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Rotasi token gagal: ' . $exception->getMessage());
    }

    auth_login_user($pdo, [
        'id' => (int)$row['uid'],
        'nama' => (string)$row['nama'],
        'email' => (string)$row['email'],
        'role' => (string)$row['role'],
        'foto' => (string)($row['foto'] ?? ''),
    ], true);

    return true;
}

function auth_logout(?PDO $pdo): never
{
    auth_revoke_remember($pdo);
    logout_paksa();
}
