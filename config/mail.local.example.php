<?php
declare(strict_types=1);

/**
 * Salin file ini menjadi config/mail.local.php lalu isi nilainya.
 * Gunakan App Password Gmail, bukan password akun biasa.
 * File mail.local.php tidak boleh dibagikan atau di-commit.
 */
return [
    'host' => 'smtp.gmail.com',
    'port' => 587,
    'secure' => 'tls',           // 'tls' (port 587) atau 'ssl' (port 465)
    'username' => 'alamat@gmail.com',
    'password' => 'app-password-16-karakter',
    'from_email' => 'alamat@gmail.com',
    'from_name' => 'KOPI NUSA',
    'verify' => true,
    'timeout' => 15,
];
