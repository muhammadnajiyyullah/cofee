<?php
declare(strict_types=1);

/**
 * Pengirim email sederhana untuk OTP login.
 *
 * Konfigurasi dibaca dari environment variable atau file
 * config/mail.local.php (tidak ikut dibagikan). Untuk Gmail gunakan
 * App Password, bukan password akun biasa.
 */
function mail_config(): array
{
    $local = [];
    $localFile = __DIR__ . '/mail.local.php';
    if (is_file($localFile)) {
        $loaded = require $localFile;
        if (is_array($loaded)) {
            $local = $loaded;
        }
    }

    $defaults = [
        'host' => getenv('SMTP_HOST') ?: 'smtp.gmail.com',
        'port' => (int)(getenv('SMTP_PORT') ?: 587),
        'secure' => getenv('SMTP_SECURE') ?: 'tls',
        'username' => getenv('SMTP_USER') ?: '',
        'password' => getenv('SMTP_PASS') ?: '',
        'from_email' => getenv('SMTP_FROM') ?: '',
        'from_name' => getenv('SMTP_FROM_NAME') ?: (function_exists('cafe_nama') ? cafe_nama() : 'KOPI NUSA'),
        'verify' => getenv('SMTP_VERIFY') === '0' ? false : true,
        'timeout' => (int)(getenv('SMTP_TIMEOUT') ?: 15),
    ];

    $config = array_merge($defaults, $local);
    if ($config['from_email'] === '') {
        $config['from_email'] = $config['username'] !== '' ? $config['username'] : 'no-reply@kopinusa.id';
    }
    return $config;
}

function mail_is_configured(): bool
{
    $config = mail_config();
    return $config['username'] !== '' && $config['password'] !== '';
}

/**
 * OTP ditampilkan di layar hanya ketika SMTP belum diatur. Ini supaya
 * aplikasi tetap dapat dipakai di lokal tanpa membocorkan kode di server
 * yang sudah dikonfigurasi.
 */
function otp_dev_expose(): bool
{
    return !mail_is_configured();
}

function smtp_read($socket): string
{
    $response = '';
    while (($line = fgets($socket, 515)) !== false) {
        $response .= $line;
        if (strlen($line) < 4 || $line[3] !== '-') {
            break;
        }
    }
    return $response;
}

function smtp_expect($socket, array $codes): string
{
    $response = smtp_read($socket);
    $code = (int)substr(ltrim($response), 0, 3);
    if (!in_array($code, $codes, true)) {
        throw new RuntimeException('SMTP menolak perintah (' . trim($response) . ').');
    }
    return $response;
}

function smtp_command($socket, string $command, array $codes): string
{
    fwrite($socket, $command . "\r\n");
    return smtp_expect($socket, $codes);
}

/**
 * Kirim email HTML lewat SMTP (STARTTLS/SSL). Mengembalikan false bila
 * SMTP belum dikonfigurasi atau pengiriman gagal.
 */
function send_mail(string $to, string $subject, string $html, string $text = ''): bool
{
    $config = mail_config();
    if (!mail_is_configured()) {
        error_log('[KOPI NUSA] SMTP belum dikonfigurasi. Email ke ' . $to . ' tidak dikirim.');
        return false;
    }

    $host = (string)$config['host'];
    $port = (int)$config['port'];
    $secure = strtolower((string)$config['secure']);
    $fromEmail = (string)$config['from_email'];
    $fromName = (string)$config['from_name'];

    $context = stream_context_create([
        'ssl' => [
            'verify_peer' => (bool)$config['verify'],
            'verify_peer_name' => (bool)$config['verify'],
            'allow_self_signed' => !(bool)$config['verify'],
        ],
    ]);

    $prefix = $secure === 'ssl' ? 'ssl://' : 'tcp://';
    $socket = @stream_socket_client(
        $prefix . $host . ':' . $port,
        $errno,
        $errstr,
        (int)$config['timeout'],
        STREAM_CLIENT_CONNECT,
        $context
    );
    if (!$socket) {
        error_log('[KOPI NUSA] Koneksi SMTP gagal: ' . $errstr . ' (' . $errno . ')');
        return false;
    }
    stream_set_timeout($socket, (int)$config['timeout']);

    try {
        smtp_expect($socket, [220]);
        $hostname = 'localhost';
        smtp_command($socket, 'EHLO ' . $hostname, [250]);

        if ($secure === 'tls') {
            smtp_command($socket, 'STARTTLS', [220]);
            if (!stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Negosiasi TLS gagal.');
            }
            smtp_command($socket, 'EHLO ' . $hostname, [250]);
        }

        smtp_command($socket, 'AUTH LOGIN', [334]);
        smtp_command($socket, base64_encode((string)$config['username']), [334]);
        smtp_command($socket, base64_encode((string)$config['password']), [235]);
        smtp_command($socket, 'MAIL FROM:<' . $fromEmail . '>', [250]);
        smtp_command($socket, 'RCPT TO:<' . $to . '>', [250, 251]);
        smtp_command($socket, 'DATA', [354]);

        $encodedFrom = '=?UTF-8?B?' . base64_encode($fromName) . '?=';
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject) . '?=';
        $boundary = 'kn-' . bin2hex(random_bytes(8));
        $plainText = $text !== '' ? $text : trim(strip_tags(str_replace(['<br>', '</p>'], "\n", $html)));

        $headers = [
            'Date: ' . date(DATE_RFC2822),
            'From: ' . $encodedFrom . ' <' . $fromEmail . '>',
            'To: <' . $to . '>',
            'Subject: ' . $encodedSubject,
            'Message-ID: <' . bin2hex(random_bytes(10)) . '@' . $host . '>',
            'MIME-Version: 1.0',
            'Content-Type: multipart/alternative; boundary="' . $boundary . '"',
        ];

        $body = implode("\r\n", $headers) . "\r\n\r\n";
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($plainText), 76, "\r\n");
        $body .= '--' . $boundary . "\r\n";
        $body .= "Content-Type: text/html; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n";
        $body .= chunk_split(base64_encode($html), 76, "\r\n");
        $body .= '--' . $boundary . "--\r\n";

        // Dot-stuffing: baris yang diawali titik harus di-escape.
        $body = preg_replace('/^\./m', '..', $body) ?? $body;
        fwrite($socket, $body . "\r\n.\r\n");
        smtp_expect($socket, [250]);
        smtp_command($socket, 'QUIT', [221]);
        fclose($socket);
        return true;
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Pengiriman email gagal: ' . $exception->getMessage());
        @fclose($socket);
        return false;
    }
}

function send_otp_email(string $to, string $name, string $code): bool
{
    $cafe = function_exists('cafe_nama') ? cafe_nama() : 'KOPI NUSA';
    $safeCafe = htmlspecialchars($cafe, ENT_QUOTES, 'UTF-8');
    $safeName = htmlspecialchars($name !== '' ? $name : 'Tim ' . $cafe, ENT_QUOTES, 'UTF-8');
    $safeCode = htmlspecialchars($code, ENT_QUOTES, 'UTF-8');
    $html = '<!doctype html><html lang="id"><body style="margin:0;padding:28px;background:#eef1ec;font-family:Arial,Helvetica,sans-serif;color:#202a25">'
        . '<div style="max-width:480px;margin:0 auto;background:#ffffff;border-radius:18px;overflow:hidden;border:1px solid #dfe5df">'
        . '<div style="background:#202a25;padding:24px 28px;color:#f3e6b8">'
        . '<div style="font-size:20px;font-weight:800;letter-spacing:.04em">' . $safeCafe . '</div>'
        . '<div style="font-size:10px;letter-spacing:.16em;color:#98a89b;margin-top:4px">SECURE ACCESS &middot; OTP</div>'
        . '</div>'
        . '<div style="padding:28px">'
        . '<p style="margin:0 0 10px;font-size:14px">Halo <strong>' . $safeName . '</strong>,</p>'
        . '<p style="margin:0 0 20px;font-size:13px;line-height:1.6;color:#5c6a61">Gunakan kode berikut untuk masuk ke workspace ' . $safeCafe . '. Kode berlaku 10 menit dan hanya dapat dipakai satu kali.</p>'
        . '<div style="text-align:center;padding:18px;border-radius:14px;background:#f6f2e4;border:1px dashed #d9c98f;margin-bottom:20px">'
        . '<div style="font-size:34px;font-weight:800;letter-spacing:.35em;color:#202a25">' . $safeCode . '</div>'
        . '</div>'
        . '<p style="margin:0;font-size:11px;line-height:1.6;color:#87948a">Jika Anda tidak merasa meminta kode ini, abaikan email ini. Jangan pernah membagikan kode OTP kepada siapa pun.</p>'
        . '</div></div></body></html>';
    $text = "Halo {$name},\n\nKode OTP {$cafe} Anda: {$code}\nKode berlaku 10 menit dan hanya dapat dipakai satu kali.\n\nJika Anda tidak meminta kode ini, abaikan email ini.";
    return send_mail($to, 'Kode OTP ' . $cafe, $html, $text);
}
