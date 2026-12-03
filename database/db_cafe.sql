-- KOPI NUSA / Sistem Informasi Pemesanan Cafe
-- Alur: pesan & bayar di kasir -> dapur memasak -> pelayan mengantar -> selesai.
-- Login memakai Gmail + OTP. Tidak ada akun demo.
--
-- Cara pakai:
--   1. Import file ini melalui phpMyAdmin (database db_cafe).
--   2. Atur SMTP Gmail pada environment atau config/mail.local.php.
--   3. Masuk dengan email Owner di bawah, lalu tambahkan akun lain dari
--      menu "Kelola Akses" (khusus Owner).
--
-- Email Owner awal dapat diganti lewat environment OWNER_EMAIL sebelum
-- aplikasi pertama kali dibuka, atau langsung dari halaman owner/user.php.

CREATE DATABASE IF NOT EXISTS db_cafe
  DEFAULT CHARACTER SET utf8mb4
  COLLATE utf8mb4_general_ci;
USE db_cafe;

CREATE TABLE IF NOT EXISTS users (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nama VARCHAR(100) NOT NULL,
  email VARCHAR(190) NULL,
  username VARCHAR(50) NULL,
  password VARCHAR(255) NULL,
  role ENUM('owner','admin','kasir','pelayan','dapur','umkm') NOT NULL,
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  last_login DATETIME NULL,
  foto VARCHAR(255) NULL,
  telepon VARCHAR(30) NULL,
  bio VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY uniq_users_email (email),
  INDEX idx_users_role (role)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS kategori (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nama VARCHAR(50) NOT NULL UNIQUE
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS meja (
  id INT AUTO_INCREMENT PRIMARY KEY,
  nomor VARCHAR(10) NOT NULL UNIQUE,
  kapasitas TINYINT UNSIGNED NOT NULL DEFAULT 4,
  status ENUM('tersedia','terisi') NOT NULL DEFAULT 'tersedia',
  updated_at DATETIME NULL
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS mitra_umkm (
  id INT AUTO_INCREMENT PRIMARY KEY,
  user_id INT NULL,
  nama_usaha VARCHAR(100) NOT NULL,
  pemilik VARCHAR(100) NULL,
  kontak VARCHAR(30) NULL,
  komisi_persen DECIMAL(5,2) NOT NULL DEFAULT 10,
  status ENUM('pending','aktif','nonaktif') NOT NULL DEFAULT 'pending',
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_mitra_status (status)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS menu (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kode VARCHAR(20) NULL,
  nama VARCHAR(100) NOT NULL,
  kategori_id INT NULL,
  harga DECIMAL(12,2) NOT NULL DEFAULT 0,
  stok INT NOT NULL DEFAULT 0,
  foto VARCHAR(255) NULL,
  tipe ENUM('cafe','umkm') NOT NULL DEFAULT 'cafe',
  mitra_id INT NULL,
  deskripsi VARCHAR(255) NULL,
  is_tersedia TINYINT(1) NOT NULL DEFAULT 1,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (kategori_id) REFERENCES kategori(id) ON DELETE SET NULL,
  FOREIGN KEY (mitra_id) REFERENCES mitra_umkm(id) ON DELETE SET NULL,
  INDEX idx_menu_tipe (tipe),
  INDEX idx_menu_tersedia (is_tersedia)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pesanan (
  id INT AUTO_INCREMENT PRIMARY KEY,
  kode_pesanan VARCHAR(30) NOT NULL UNIQUE,
  meja_id INT NULL,
  tipe_pesanan ENUM('dine_in','takeaway') NOT NULL DEFAULT 'dine_in',
  pelayan_id INT NOT NULL,
  nama_pelanggan VARCHAR(80) NULL,
  status VARCHAR(20) NOT NULL DEFAULT 'Baru',
  status_bayar VARCHAR(20) NOT NULL DEFAULT 'belum',
  subtotal DECIMAL(12,2) NOT NULL DEFAULT 0,
  diskon_persen DECIMAL(5,2) NOT NULL DEFAULT 0,
  diskon_nominal DECIMAL(12,2) NOT NULL DEFAULT 0,
  pajak_persen DECIMAL(5,2) NOT NULL DEFAULT 0,
  pajak_nominal DECIMAL(12,2) NOT NULL DEFAULT 0,
  service_persen DECIMAL(5,2) NOT NULL DEFAULT 0,
  service_nominal DECIMAL(12,2) NOT NULL DEFAULT 0,
  total DECIMAL(12,2) NOT NULL DEFAULT 0,
  catatan TEXT NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  FOREIGN KEY (meja_id) REFERENCES meja(id) ON DELETE SET NULL,
  FOREIGN KEY (pelayan_id) REFERENCES users(id),
  INDEX idx_pesanan_status (status),
  INDEX idx_pesanan_status_bayar (status_bayar),
  INDEX idx_pesanan_pelanggan (nama_pelanggan),
  INDEX idx_pesanan_tanggal (created_at)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS detail_pesanan (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pesanan_id INT NOT NULL,
  menu_id INT NOT NULL,
  qty INT NOT NULL DEFAULT 1,
  harga_satuan DECIMAL(12,2) NOT NULL,
  subtotal DECIMAL(12,2) NOT NULL,
  catatan_item VARCHAR(255) NULL,
  status_item VARCHAR(20) NOT NULL DEFAULT 'Baru',
  FOREIGN KEY (pesanan_id) REFERENCES pesanan(id) ON DELETE CASCADE,
  FOREIGN KEY (menu_id) REFERENCES menu(id),
  INDEX idx_detail_pesanan (pesanan_id)
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS pembayaran (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pesanan_id INT NOT NULL,
  kasir_id INT NOT NULL,
  shift_id INT NULL,
  nomor_struk VARCHAR(30) NOT NULL UNIQUE,
  metode ENUM('tunai','qris','transfer') NOT NULL DEFAULT 'tunai',
  jumlah_bayar DECIMAL(12,2) NOT NULL,
  kembalian DECIMAL(12,2) NOT NULL DEFAULT 0,
  refund_nominal DECIMAL(12,2) NOT NULL DEFAULT 0,
  refunded_at DATETIME NULL,
  refund_by INT NULL,
  refund_alasan VARCHAR(255) NULL,
  waktu_bayar DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (pesanan_id) REFERENCES pesanan(id),
  FOREIGN KEY (kasir_id) REFERENCES users(id),
  FOREIGN KEY (refund_by) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_payment_order (pesanan_id),
  INDEX idx_payment_time (waktu_bayar),
  INDEX idx_payment_shift (shift_id),
  INDEX idx_payment_refund (refunded_at)
) ENGINE=InnoDB;

-- Shift kasir: modal awal, total pembayaran per metode, dan rekonsiliasi kas.
CREATE TABLE IF NOT EXISTS shift_kasir (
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
) ENGINE=InnoDB;

-- Pengaturan cafe yang dapat diubah Owner (identitas, pajak, service, QRIS).
CREATE TABLE IF NOT EXISTS pengaturan (
  kunci VARCHAR(60) PRIMARY KEY,
  nilai TEXT NULL,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

-- Audit trail tindakan di luar perubahan status pesanan.
CREATE TABLE IF NOT EXISTS log_aktivitas (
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
) ENGINE=InnoDB;

-- Penomoran berurutan (disiapkan untuk pemakaian modul berikutnya).
CREATE TABLE IF NOT EXISTS nomor_urut (
  prefix VARCHAR(40) PRIMARY KEY,
  nilai INT NOT NULL DEFAULT 0,
  updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB;

CREATE TABLE IF NOT EXISTS log_pesanan (
  id INT AUTO_INCREMENT PRIMARY KEY,
  pesanan_id INT NULL,
  user_id INT NULL,
  aksi VARCHAR(50) NOT NULL,
  status_lama VARCHAR(20) NULL,
  status_baru VARCHAR(20) NULL,
  keterangan VARCHAR(255) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  FOREIGN KEY (pesanan_id) REFERENCES pesanan(id) ON DELETE SET NULL,
  FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL,
  INDEX idx_log_created (created_at)
) ENGINE=InnoDB;

-- OTP login: hanya hash kode yang disimpan, berlaku 10 menit.
CREATE TABLE IF NOT EXISTS login_otp (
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
) ENGINE=InnoDB;

-- Token "ingat perangkat ini": selector + hash validator, berlaku 30 hari.
CREATE TABLE IF NOT EXISTS remember_tokens (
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
) ENGINE=InnoDB;

-- Akun Owner awal. Ganti email ini melalui halaman Kelola Akses setelah
-- berhasil masuk, atau set OWNER_EMAIL sebelum membuka aplikasi.
INSERT IGNORE INTO users (nama, email, role, is_active)
VALUES ('Owner', 'owner@kopinusa.id', 'owner', 1);

INSERT IGNORE INTO kategori (id, nama) VALUES
  (1, 'Minuman'),
  (2, 'Makanan'),
  (3, 'Produk UMKM');

-- Semua meja tersedia saat instalasi baru.
INSERT IGNORE INTO meja (id, nomor, kapasitas, status) VALUES
  (1, '01', 4, 'tersedia'), (2, '02', 4, 'tersedia'), (3, '03', 6, 'tersedia'),
  (4, '04', 4, 'tersedia'), (5, '05', 4, 'tersedia'), (6, '06', 4, 'tersedia'),
  (7, '07', 4, 'tersedia'), (8, '08', 4, 'tersedia'), (9, '09', 6, 'tersedia'),
  (10, '10', 4, 'tersedia');

INSERT IGNORE INTO mitra_umkm (id, user_id, nama_usaha, pemilik, kontak, komisi_persen, status) VALUES
  (1, NULL, 'Rasa Rumahan', 'Nadia Putri', '0812 3456 7890', 10.00, 'aktif'),
  (2, NULL, 'Bumi Snack', 'Fajar Nugroho', '0813 9087 6543', 12.00, 'aktif'),
  (3, NULL, 'Sari Buah', 'Lina Wulandari', '0857 4432 1109', 10.00, 'pending');

INSERT IGNORE INTO menu (id, kode, nama, kategori_id, harga, stok, foto, tipe, mitra_id, deskripsi, is_tersedia) VALUES
  (1, 'MKN-001', 'Cappuccino', 1, 28000, 24, 'assets/img/menu/cappuccino.svg', 'cafe', NULL, 'Espresso, steamed milk, dan busa lembut.', 1),
  (2, 'MKN-002', 'Matcha Latte', 1, 32000, 18, 'assets/img/menu/matcha-latte.svg', 'cafe', NULL, 'Matcha premium dengan susu oat yang gurih.', 1),
  (3, 'MKN-003', 'Cold Brew Tonic', 1, 30000, 15, 'assets/img/menu/cold-brew.svg', 'cafe', NULL, 'Cold brew-blackcurrant dengan rasa segar.', 1),
  (4, 'MKN-004', 'Butter Croissant', 2, 22000, 12, 'assets/img/menu/croissant.svg', 'cafe', NULL, 'Croissant buttery, renyah di luar dan lembut di dalam.', 1),
  (5, 'MKN-005', 'Nasi Goreng Kampung', 2, 32000, 9, 'assets/img/menu/nasi-goreng.svg', 'cafe', NULL, 'Nasi goreng smoky dengan telur dan garnish.', 1),
  (6, 'UMKM-001', 'Cookies Cokelat', 3, 18000, 20, 'assets/img/menu/cookies.svg', 'umkm', 1, 'Homemade cookies dengan filling cokelat Belgia.', 1),
  (7, 'UMKM-002', 'Keripik Pisang', 3, 15000, 7, 'assets/img/menu/keripik-pisang.svg', 'umkm', 2, 'Keripik pisang renyah dengan bumbu yang pas.', 1),
  (8, 'UMKM-003', 'Es Citrus Lumut', 3, 16000, 16, 'assets/img/menu/es-citrus.svg', 'umkm', 3, 'Es markis lumpur-orange yang menyegarkan.', 1);

-- Nilai awal pengaturan cafe. Dapat diubah Owner dari menu Pengaturan.
INSERT IGNORE INTO pengaturan (kunci, nilai) VALUES
  ('nama_cafe', 'KOPI NUSA'),
  ('alamat', 'Jl. Rasa Nusantara No. 08'),
  ('telepon', ''),
  ('footer_struk', 'Terima kasih sudah singgah. Setiap tegukan punya cerita.'),
  ('pajak_persen', '0'),
  ('service_persen', '0'),
  ('diskon_maks_persen', '100'),
  ('stok_minimum', '8'),
  ('qris_image', ''),
  ('logo_cafe', ''),
  ('zona_waktu', 'Asia/Jakarta'),
  ('schema_version', '5');
