<?php
declare(strict_types=1);

/**
 * Migrasi ringan untuk MySQL. Aplikasi tidak memerlukan proses install
 * tambahan: kolom/tabel baru akan disiapkan otomatis saat database sudah
 * terhubung namun skemanya masih versi lama.
 */
const SCHEMA_VERSION = 5;

function ensure_schema(?PDO $pdo): void
{
    static $checked = false;
    if ($checked || !$pdo instanceof PDO) {
        return;
    }
    $checked = true;

    // Tabel pengaturan dipakai juga untuk menyimpan versi skema agar
    // pemeriksaan migrasi tidak membebani setiap request.
    try {
        $pdo->exec("CREATE TABLE IF NOT EXISTS pengaturan (
            kunci VARCHAR(60) PRIMARY KEY,
            nilai TEXT NULL,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB");
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Gagal menyiapkan tabel pengaturan: ' . $exception->getMessage());
    }

    try {
        $version = $pdo->query("SELECT nilai FROM pengaturan WHERE kunci = 'schema_version' LIMIT 1")->fetchColumn();
        if ((int)$version >= SCHEMA_VERSION) {
            return;
        }
    } catch (Throwable $exception) {
        // Tabel belum ada / belum bisa dibaca: lanjutkan migrasi.
    }

    $migrations = [
        'users' => [
            'email' => 'ALTER TABLE users ADD COLUMN email VARCHAR(190) NULL AFTER nama',
            'last_login' => 'ALTER TABLE users ADD COLUMN last_login DATETIME NULL AFTER is_active',
            'foto' => 'ALTER TABLE users ADD COLUMN foto VARCHAR(255) NULL AFTER last_login',
            'telepon' => 'ALTER TABLE users ADD COLUMN telepon VARCHAR(30) NULL AFTER foto',
            'bio' => 'ALTER TABLE users ADD COLUMN bio VARCHAR(255) NULL AFTER telepon',
        ],
        'pesanan' => [
            'nama_pelanggan' => 'ALTER TABLE pesanan ADD COLUMN nama_pelanggan VARCHAR(80) NULL AFTER pelayan_id',
            'status_bayar' => "ALTER TABLE pesanan ADD COLUMN status_bayar VARCHAR(20) NOT NULL DEFAULT 'belum' AFTER status",
            'subtotal' => 'ALTER TABLE pesanan ADD COLUMN subtotal DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER status_bayar',
            'diskon_persen' => 'ALTER TABLE pesanan ADD COLUMN diskon_persen DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER subtotal',
            'diskon_nominal' => 'ALTER TABLE pesanan ADD COLUMN diskon_nominal DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER diskon_persen',
            'pajak_persen' => 'ALTER TABLE pesanan ADD COLUMN pajak_persen DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER diskon_nominal',
            'pajak_nominal' => 'ALTER TABLE pesanan ADD COLUMN pajak_nominal DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER pajak_persen',
            'service_persen' => 'ALTER TABLE pesanan ADD COLUMN service_persen DECIMAL(5,2) NOT NULL DEFAULT 0 AFTER pajak_nominal',
            'service_nominal' => 'ALTER TABLE pesanan ADD COLUMN service_nominal DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER service_persen',
        ],
        'pembayaran' => [
            'shift_id' => 'ALTER TABLE pembayaran ADD COLUMN shift_id INT NULL AFTER kasir_id',
            'refund_nominal' => 'ALTER TABLE pembayaran ADD COLUMN refund_nominal DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER kembalian',
            'refunded_at' => 'ALTER TABLE pembayaran ADD COLUMN refunded_at DATETIME NULL AFTER refund_nominal',
            'refund_by' => 'ALTER TABLE pembayaran ADD COLUMN refund_by INT NULL AFTER refunded_at',
            'refund_alasan' => 'ALTER TABLE pembayaran ADD COLUMN refund_alasan VARCHAR(255) NULL AFTER refund_by',
        ],
        'meja' => [
            'updated_at' => 'ALTER TABLE meja ADD COLUMN updated_at DATETIME NULL AFTER status',
        ],
    ];

    foreach ($migrations as $table => $columns) {
        try {
            $statement = $pdo->query("SHOW COLUMNS FROM `{$table}`");
            $existing = array_column($statement->fetchAll(), 'Field');
        } catch (Throwable $exception) {
            error_log('[KOPI NUSA] Gagal membaca struktur ' . $table . ': ' . $exception->getMessage());
            continue;
        }
        foreach ($columns as $column => $sql) {
            if (in_array($column, $existing, true)) {
                continue;
            }
            try {
                $pdo->exec($sql);
                error_log('[KOPI NUSA] Migrasi diterapkan: ' . $sql);
            } catch (Throwable $exception) {
                error_log('[KOPI NUSA] Migrasi gagal (' . $sql . '): ' . $exception->getMessage());
            }
        }
    }

    // Tabel pendukung login OTP & "ingat perangkat ini".
    $tables = [
        "CREATE TABLE IF NOT EXISTS login_otp (
            id INT AUTO_INCREMENT PRIMARY KEY,
            email VARCHAR(190) NOT NULL,
            code_hash VARCHAR(255) NOT NULL,
            attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
            consumed_at DATETIME NULL,
            expires_at DATETIME NOT NULL,
            ip VARCHAR(45) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            INDEX idx_otp_email (email),
            INDEX idx_otp_ip (ip, created_at),
            INDEX idx_otp_expires (expires_at)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS remember_tokens (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NOT NULL,
            selector CHAR(18) NOT NULL,
            token_hash CHAR(64) NOT NULL,
            expires_at DATETIME NOT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at DATETIME NULL,
            UNIQUE KEY uniq_selector (selector),
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
            INDEX idx_remember_expires (expires_at)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS shift_kasir (
            id INT AUTO_INCREMENT PRIMARY KEY,
            kasir_id INT NOT NULL,
            mulai DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            selesai DATETIME NULL,
            saldo_awal DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_tunai DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_qris DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_transfer DECIMAL(12,2) NOT NULL DEFAULT 0,
            total_refund DECIMAL(12,2) NOT NULL DEFAULT 0,
            saldo_akhir_sistem DECIMAL(12,2) NOT NULL DEFAULT 0,
            saldo_akhir_fisik DECIMAL(12,2) NOT NULL DEFAULT 0,
            selisih DECIMAL(12,2) NOT NULL DEFAULT 0,
            catatan VARCHAR(255) NULL,
            status ENUM('buka','tutup') NOT NULL DEFAULT 'buka',
            FOREIGN KEY (kasir_id) REFERENCES users(id),
            INDEX idx_shift_kasir (kasir_id, status),
            INDEX idx_shift_mulai (mulai)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS log_aktivitas (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_id INT NULL,
            modul VARCHAR(30) NOT NULL,
            aksi VARCHAR(60) NOT NULL,
            referensi VARCHAR(80) NULL,
            keterangan VARCHAR(255) NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
            INDEX idx_log_aktivitas_created (created_at),
            INDEX idx_log_aktivitas_modul (modul, created_at)
        ) ENGINE=InnoDB",
        "CREATE TABLE IF NOT EXISTS nomor_urut (
            prefix VARCHAR(40) PRIMARY KEY,
            nilai INT NOT NULL DEFAULT 0,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
        ) ENGINE=InnoDB",
    ];
    foreach ($tables as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $exception) {
            error_log('[KOPI NUSA] Gagal menyiapkan tabel pendukung: ' . $exception->getMessage());
        }
    }

    // Index tambahan untuk instalasi lama.
    $indexes = [
        "ALTER TABLE pembayaran ADD INDEX idx_payment_shift (shift_id)",
        "ALTER TABLE pembayaran ADD INDEX idx_payment_refund (refunded_at)",
    ];
    foreach ($indexes as $sql) {
        try {
            $pdo->exec($sql);
        } catch (Throwable $exception) {
            // Index sudah ada.
        }
    }

    // Role Owner ikut dikenali pada instalasi lama yang ENUM-nya belum memuat owner.
    try {
        $roleColumn = $pdo->query("SHOW COLUMNS FROM users LIKE 'role'")->fetch();
        if ($roleColumn && stripos((string)$roleColumn['Type'], "'owner'") === false) {
            $pdo->exec("ALTER TABLE users MODIFY role ENUM('owner','admin','kasir','pelayan','dapur','umkm') NOT NULL");
        }
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Migrasi role owner gagal: ' . $exception->getMessage());
    }

    // Kolom lama dibuat longgar: login tidak lagi memakai username/password.
    try {
        $usernameColumn = $pdo->query("SHOW COLUMNS FROM users LIKE 'username'")->fetch();
        if ($usernameColumn && strtoupper((string)$usernameColumn['Null']) === 'NO') {
            $pdo->exec('ALTER TABLE users MODIFY username VARCHAR(50) NULL');
        }
    } catch (Throwable $exception) {
        // Abaikan bila kolom memang tidak ada pada instalasi baru.
    }
    try {
        $passwordColumn = $pdo->query("SHOW COLUMNS FROM users LIKE 'password'")->fetch();
        if ($passwordColumn && strtoupper((string)$passwordColumn['Null']) === 'NO') {
            $pdo->exec('ALTER TABLE users MODIFY password VARCHAR(255) NULL');
        }
    } catch (Throwable $exception) {
        // Abaikan bila kolom memang tidak ada pada instalasi baru.
    }

    // Akun lama tanpa email diberi email sementara agar tidak terkunci.
    try {
        $missingEmail = $pdo->query("SELECT 1 FROM users WHERE email IS NULL OR email = '' LIMIT 1")->fetchColumn();
        if ($missingEmail) {
            $pdo->exec("UPDATE users SET email = CONCAT(COALESCE(NULLIF(username, ''), CONCAT('user', id)), '@kopinusa.local') WHERE email IS NULL OR email = ''");
        }
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Backfill email gagal: ' . $exception->getMessage());
    }

    try {
        $emailIndex = $pdo->query("SHOW INDEX FROM users WHERE Key_name = 'uniq_users_email'")->fetch();
        if (!$emailIndex) {
            $pdo->exec('ALTER TABLE users ADD UNIQUE KEY uniq_users_email (email)');
        }
    } catch (Throwable $exception) {
        // Index sudah ada.
    }

    // Samakan data lama dengan alur baru: bayar di kasir -> dapur -> antar -> selesai.
    try {
        if ($pdo->query("SELECT 1 FROM pesanan WHERE status IN ('Lunas', 'Menunggu Bayar') AND status_bayar <> 'lunas' LIMIT 1")->fetchColumn()) {
            $pdo->exec("UPDATE pesanan SET status_bayar = 'lunas' WHERE status IN ('Lunas', 'Menunggu Bayar') AND status_bayar <> 'lunas'");
        }
        if ($pdo->query("SELECT 1 FROM pesanan WHERE status = 'Menunggu Bayar' LIMIT 1")->fetchColumn()) {
            $pdo->exec("UPDATE pesanan SET status = 'Siap Saji' WHERE status = 'Menunggu Bayar'");
        }
        if ($pdo->query("SELECT 1 FROM pesanan WHERE status = 'Lunas' LIMIT 1")->fetchColumn()) {
            $pdo->exec("UPDATE pesanan SET status = 'Selesai' WHERE status = 'Lunas'");
        }
        if ($pdo->query("SELECT 1 FROM detail_pesanan WHERE status_item = 'Lunas' LIMIT 1")->fetchColumn()) {
            $pdo->exec("UPDATE detail_pesanan SET status_item = 'Siap Saji' WHERE status_item = 'Lunas'");
        }
        $pdo->exec('UPDATE pesanan SET subtotal = total WHERE subtotal = 0 AND total > 0');

        // Pesanan lama yang sudah dibatalkan tidak boleh lagi dihitung sebagai omzet.
        $pdo->exec("UPDATE pesanan SET status_bayar = 'refund' WHERE status = 'Dibatalkan' AND status_bayar = 'lunas'");
        $pdo->exec("UPDATE pembayaran pay JOIN pesanan p ON p.id = pay.pesanan_id
                    SET pay.refund_nominal = pay.jumlah_bayar,
                        pay.refunded_at = COALESCE(pay.refunded_at, NOW())
                    WHERE p.status = 'Dibatalkan' AND pay.refund_nominal = 0");
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Migrasi status lama gagal: ' . $exception->getMessage());
    }

    // Pastikan selalu ada Owner yang dapat mengendalikan aplikasi.
    try {
        $owner = $pdo->query("SELECT id FROM users WHERE role = 'owner' LIMIT 1")->fetchColumn();
        if (!$owner) {
            $ownerEmail = strtolower(trim((string)(getenv('OWNER_EMAIL') ?: 'owner@kopinusa.id')));
            $statement = $pdo->prepare('SELECT id FROM users WHERE LOWER(email) = ? LIMIT 1');
            $statement->execute([$ownerEmail]);
            $existing = $statement->fetchColumn();
            if ($existing) {
                $pdo->prepare("UPDATE users SET role = 'owner', is_active = 1 WHERE id = ?")->execute([(int)$existing]);
            } else {
                $pdo->prepare("INSERT INTO users (nama, email, role, is_active) VALUES (?, ?, 'owner', 1)")
                    ->execute(['Owner', $ownerEmail]);
                error_log('[KOPI NUSA] Akun Owner awal dibuat: ' . $ownerEmail);
            }
        }
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Penyiapan akun Owner gagal: ' . $exception->getMessage());
    }

    // Nilai awal pengaturan cafe. INSERT IGNORE tidak menimpa nilai yang sudah diubah Owner.
    try {
        $defaults = [
            'nama_cafe' => 'KOPI NUSA',
            'alamat' => 'Jl. Rasa Nusantara No. 08',
            'telepon' => '',
            'footer_struk' => 'Terima kasih sudah singgah. Setiap tegukan punya cerita.',
            'pajak_persen' => '0',
            'service_persen' => '0',
            'diskon_maks_persen' => '100',
            'stok_minimum' => '8',
            'qris_image' => '',
            'logo_cafe' => '',
            'zona_waktu' => 'Asia/Jakarta',
        ];
        $insert = $pdo->prepare('INSERT IGNORE INTO pengaturan (kunci, nilai) VALUES (?, ?)');
        foreach ($defaults as $key => $value) {
            $insert->execute([$key, $value]);
        }
        $pdo->prepare('INSERT INTO pengaturan (kunci, nilai) VALUES (?, ?)
                       ON DUPLICATE KEY UPDATE nilai = VALUES(nilai)')
            ->execute(['schema_version', (string)SCHEMA_VERSION]);
    } catch (Throwable $exception) {
        error_log('[KOPI NUSA] Penyiapan pengaturan gagal: ' . $exception->getMessage());
    }
}
