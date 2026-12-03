# KOPI NUSA — Sistem Informasi Pemesanan Cafe

Aplikasi web pemesanan cafe yang terintegrasi dengan penjualan produk UMKM. Antarmuka dibangun dengan PHP, MySQL, JavaScript, dan CSS lokal yang responsif (tanpa CDN). Login memakai **Gmail + kode OTP** yang dikirim ke email, dengan opsi **ingat perangkat ini** selama 30 hari.

## Alur Operasional

```text
Kasir (pesan + bayar) → Dapur (masak) → Pelayan (antar) → Selesai
                                  ↘ Meja kembali tersedia
```

1. **Kasir** memilih menu dan meja, mencatat nama pelanggan, lalu menerima pembayaran di kasir. Pesanan langsung tercatat **lunas** dan struk dapat dicetak.
2. **Dapur** menerima antrian, mengubah status `Baru → Diproses → Siap Saji`.
3. **Pelayan** mengantar pesanan `Siap Saji → Diantar → Selesai`, serta mengelola status meja kosong/terisi.
4. Setelah pesanan selesai atau dibatalkan, meja otomatis kembali **tersedia**.

Produk UMKM adalah barang jadi sehingga tidak melewati dapur: pesanan yang seluruhnya berisi produk UMKM langsung berstatus `Siap Saji`.

### Status pesanan

`Baru → Diproses → Siap Saji → Diantar → Selesai`

Status `Dibatalkan` tersedia untuk kasir/Owner. Pembatalan mengembalikan stok menu, melepas meja, dan mencatat **refund penuh** pada pembayaran terakhir (`pembayaran.refund_nominal`, `refunded_at`, `refund_by`, `refund_alasan`). Status bayar pesanan berubah menjadi `refund`, sehingga laporan dan rekap shift memakai nilai **neto** (total − refund).

Pembayaran dipisahkan dari status dapur melalui `pesanan.status_bayar` (`belum`/`lunas`/`refund`) dan tabel `pembayaran`. Omzet dan jumlah transaksi dihitung dari pembayaran yang benar-benar diterima dikurangi refund, bukan dari status pesanan.

### Pajak, service, dan diskon

Subtotal dihitung dari harga item. Diskon manual kasir dibatasi oleh `diskon_maks_persen`, lalu **service** dihitung dari subtotal setelah diskon, dan **pajak** dihitung setelah service. Semua nominal disimpan per pesanan (`subtotal`, `diskon_*`, `service_*`, `pajak_*`, `total`) sehingga struk lama tidak berubah ketika pengaturan cafe diubah. Perhitungan memakai satu helper bersama `hitung_biaya()` agar layar kasir, checkout, dan struk konsisten.

### Shift kasir

Kasir sebaiknya membuka shift di **Shift Kasir** dengan modal awal, lalu menutupnya saat selesai. Semua pembayaran otomatis masuk ke shift yang sedang terbuka; bila kasir lupa membuka shift, transaksi pertama membuat shift otomatis dengan saldo awal 0 agar tidak ada pembayaran yang hilang. Saat menutup shift, kasir memasukkan uang fisik dan sistem menghitung selisih terhadap kas sistem (saldo awal + tunai − refund tunai).

## Peran dan Hak Akses

| Peran | Tanggung jawab utama |
| --- | --- |
| **Owner** | Kendali penuh: seluruh modul, kelola akun Gmail, menu, mitra UMKM, pesanan, pembayaran, laporan, log, pengaturan cafe, dan shift |
| Admin | Kelola menu, meja & kategori, mitra UMKM, laporan, dan log aktivitas (tidak dapat mengelola akun/Owner) |
| Kasir | Buka/tutup shift, buat pesanan, terima pembayaran, cetak struk, pelunasan, batalkan pesanan, riwayat transaksi |
| Pelayan | Antar pesanan, ubah status antar/selesai, kelola status meja (auto-refresh 15 detik) |
| Dapur | Terima antrian dan ubah status masak |
| Mitra UMKM | Melihat produk titipan, penjualan, dan komisi cafe miliknya sendiri (berdasarkan akun yang ditautkan) |

Owner otomatis memiliki akses ke semua halaman role lain, tetapi halaman **Kelola Akses** hanya dapat dibuka oleh Owner. Admin diarahkan ke halaman tersebut dan ditolak bila mencoba mengaksesnya.

Setiap crew (semua role, termasuk Owner) memiliki halaman **Profil Saya** yang dapat diakses dari sidebar/topbar. Di sana crew dapat melihat identitas, statistik pribadi, dan riwayat aktivitasnya, serta mengubah **nama sendiri**, nomor telepon, catatan singkat, dan foto profil. Email dan role tetap hanya dapat diubah Owner melalui **Kelola Akses**. Nama yang diubah crew langsung disinkronkan ke session, sidebar, topbar, dapur, pelayan, dan struk.

## Login Gmail + OTP

1. Pengguna memasukkan alamat Gmail yang sudah terdaftar dan aktif.
2. Sistem mengirim kode OTP 6 digit ke email tersebut.
3. Pengguna memasukkan kode untuk masuk. Kode berlaku **10 menit**, hanya dapat dipakai sekali, dengan jeda 60 detik antar permintaan dan maksimal 5 percobaan.

Opsi **Ingat perangkat ini** menyimpan cookie aman selama 30 hari sehingga perangkat tersebut dapat masuk otomatis tanpa OTP. Token dirotasi setiap kali dipakai dan dicabut saat logout atau saat email akun diubah.

Tidak ada akun demo. Semua akun harus didaftarkan Owner melalui menu **Kelola Akses**.

### Konfigurasi SMTP Gmail

Gunakan **App Password** Gmail (bukan password akun biasa). Aktifkan Verifikasi 2 Langkah pada akun Google, lalu buat App Password.

Konfigurasi dapat diberikan lewat environment variable:

```text
SMTP_HOST=smtp.gmail.com
SMTP_PORT=587
SMTP_SECURE=tls
SMTP_USER=alamat@gmail.com
SMTP_PASS=app-password-16-karakter
SMTP_FROM=alamat@gmail.com
SMTP_FROM_NAME=KOPI NUSA
SMTP_VERIFY=1
SMTP_TIMEOUT=15
```

Atau salin `config/mail.local.example.php` menjadi `config/mail.local.php` dan isi nilainya. File `mail.local.php` tidak ikut dibagikan. Bila `SMTP_FROM_NAME` dikosongkan, nama pengirim dan identitas email OTP mengikuti `nama_cafe` dari Pengaturan Cafe.

Bila SMTP belum dikonfigurasi, aplikasi berjalan dalam **mode pengembangan**: kode OTP ditampilkan di layar login agar alur tetap dapat diuji di lokal. Kode tidak ditampilkan bila SMTP sudah diatur.

## Keamanan

- **Header keamanan** dikirim untuk setiap respons: `Content-Security-Policy`, `Strict-Transport-Security` (saat HTTPS), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy`, `Cross-Origin-Opener-Policy`, dan `Permissions-Policy`. Berkas `.htaccess` di root menambahkan `Options -Indexes` serta menolak akses langsung ke dotfile, `.sql`, `.zip`, `.docx`, `.md`, `.bak`, `.log`, dan sejenisnya. Pastikan `mod_headers` Apache aktif.
- **Cookie sesi** memakai `HttpOnly`, `SameSite=Lax`, dan `Secure` otomatis saat diakses lewat HTTPS. Sesi menganggur lebih dari **12 jam** otomatis berakhir.
- **Logout** hanya diproses melalui `POST` bertoken CSRF. Tautan `GET` tidak lagi memutus sesi.
- **Struk** (`kasir/struk.php`) hanya dapat dibuka oleh Kasir, Admin, dan Owner. Pelayan tidak lagi memiliki tautan struk.
- **Unggah foto menu, QRIS, dan logo cafe** hanya menerima gambar raster `jpg/jpeg/png/webp` yang divalidasi ekstensi, MIME asli (`finfo`), dan ukuran gambar (`getimagesize`). SVG ditolak untuk mencegah XSS.
- **Ekspor CSV** menetralkan sel yang diawali `=`, `+`, `-`, atau `@` agar tidak menjadi formula berbahaya saat dibuka di spreadsheet.
- **OTP** dibatasi per email dan per alamat IP, dan pesan untuk email tak terdaftar dibuat generik agar tidak dapat dipakai menebak akun.
- **Privasi UMKM**: dashboard dan halaman produk mitra hanya menampilkan data mitra yang tertaut melalui `mitra_umkm.user_id`; pencocokan berdasarkan nama dihapus.

## Menjalankan di Laragon

1. Salin folder project ini ke `C:\laragon\www\umkm`.
2. Jalankan Laragon dan klik **Start All**.
3. Buka `http://localhost/phpmyadmin`.
4. Buat database `db_cafe`, lalu import `database/db_cafe.sql`.
5. Buka `http://localhost/umkm`.
6. Masuk dengan akun Owner awal, lalu tambahkan akun lain dari menu **Kelola Akses**.

Konfigurasi koneksi bawaan mengikuti Laragon:

```text
host: 127.0.0.1
user: root
password: (kosong)
database: db_cafe
```

Dapat diubah melalui environment variable `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASS`, dan `DB_NAME`, atau pada `config/koneksi.php`.

### Akun Owner awal

Seed database membuat satu akun Owner:

```text
Email: owner@kopinusa.id
```

Tidak ada password: masuklah dengan OTP yang dikirim ke email tersebut. Ganti email Owner melalui menu **Kelola Akses** setelah berhasil masuk. Sebelum aplikasi pertama kali dibuka, email Owner juga dapat ditentukan lewat environment variable `OWNER_EMAIL`; aplikasi akan membuatkan akun Owner bila belum ada.

Untuk instalasi lama, `config/schema.php` menambahkan kolom/tabel yang dibutuhkan, memigrasikan status pesanan lama, dan membuat akun Owner bila belum ada (default `owner@kopinusa.id`).

## Fitur

- Login Gmail + OTP dengan pembatasan percobaan per email dan per IP, cooldown, serta "ingat perangkat ini".
- Profil crew untuk semua role: foto profil, data diri, statistik pribadi, riwayat aktivitas, dan ubah nama sendiri (email/role tetap dikelola Owner).
- Dashboard per role: omzet neto, antrian, grafik 7 hari, menu terlaris, stok menipis, rekap UMKM, dan status meja.
- Kasir: katalog menu, pencarian, kategori, keranjang, catatan item, nama pelanggan, pemilihan meja/takeaway, diskon, service, pajak, pembayaran tunai/QRIS/transfer, kembalian, dan struk thermal 80 mm.
- Validasi stok saat checkout: jumlah per menu diagregasi, stok dicek ulang di dalam transaksi, dan hanya dipotong sekali per pesanan.
- Shift kasir: buka/tutup shift, ringkasan tunai/QRIS/transfer/refund, kas sistem vs kas fisik, selisih, dan riwayat shift.
- Dapur: antrian real-time dengan Fetch API.
- Pelayan: daftar antar pesanan dan pengelolaan status meja, auto-refresh 15 detik lewat `api/get_pelayanan.php`.
- Pembayaran susulan untuk pesanan yang masih `belum` dibayar, otomatis masuk shift aktif.
- CRUD menu, produk UMKM (termasuk edit produk dan penautan akun mitra), mitra, meja, kategori, dan akun Gmail (khusus Owner).
- Pengaturan cafe oleh Owner: identitas, alamat, telepon, footer struk, pajak, service, batas diskon, ambang stok, zona waktu, dan gambar QRIS.
- Refund otomatis saat pembatalan pesanan lunas, dengan laporan omzet neto dan kolom refund pada tabel/CSV.
- Laporan penjualan dengan filter tanggal, rekap komisi, cetak, dan ekspor CSV.
- Log aktivitas gabungan: perubahan status pesanan, menu, mitra, akun, meja, kategori, pengaturan, dan shift.
- PWA ringan: favicon SVG, ikon 192/512, manifest dinamis `manifest.php` yang mengikuti nama cafe, dan service worker yang hanya meng-cache aset statis.
- Migrasi ringan otomatis (skema v5) untuk database lama, termasuk kolom profil `users.foto`, `users.telepon`, `users.bio`, dan pengaturan `logo_cafe`.

### Pengaturan cafe

Nilai pengaturan dapat diubah dari **Owner → Pengaturan**. Semua nilai disimpan di tabel `pengaturan`:

```text
nama_cafe, alamat, telepon, footer_struk,
pajak_persen, service_persen, diskon_maks_persen,
stok_minimum, qris_image, logo_cafe, zona_waktu
```

Setelah disimpan, perubahan langsung dipakai tanpa import SQL atau restart:

- `nama_cafe`: sidebar brand, judul halaman halaman login & dashboard, `apple-mobile-web-app-title`, manifest PWA (`manifest.php`), dan identitas email OTP.
- `logo_cafe`: foto/logo cafe berbentuk `<img>` di sidebar, halaman login, pratinjau pengaturan, header struk, dan ikon tambahan pada manifest PWA.
- `alamat` & `telepon`: pratinjau identitas di halaman pengaturan dan header struk.
- `footer_struk`: catatan kaki struk baru (struk lama tidak diubah).
- `pajak_persen`, `service_persen`, `diskon_maks_persen`: perhitungan pesanan baru; riwayat transaksi lama tetap memakai nominal yang tersimpan.
- `stok_minimum`: ambang peringatan stok menipis di dashboard.
- `zona_waktu`: zona waktu PHP pada setiap request, bukan hanya saat menyimpan.
- `qris_image`: pratinjau QRIS muncul otomatis di **Pesan & Bayar** dan **Proses Pembayaran** saat metode QRIS dipilih. Gambar lama dihapus saat diganti atau dicentang **Hapus gambar**.

Halaman pengaturan menampilkan pratinjau identitas yang ikut berubah saat Anda mengetik, termasuk pratinjau logo saat berkas dipilih. Nama cafe wajib diisi; pajak/service/diskon dibatasi 0–100%. Unggahan QRIS dan logo hanya menerima JPG/PNG/WEBP maksimal 2 MB dengan validasi MIME asli. Jika tabel `pengaturan` belum ada pada database lama, migrasi akan membuatnya beserta nilai awal.

## Struktur Penting

```text
umkm/
├─ index.php                 login Gmail + OTP
├─ dashboard.php             dashboard sesuai role
├─ profil.php                profil crew & ubah nama/data diri sendiri
├─ manifest.php              manifest PWA dinamis (nama cafe dari pengaturan)
├─ manifest.webmanifest      manifest statis cadangan
├─ sw.js                     service worker (cache aset statis)
├─ config/
│  ├─ koneksi.php            koneksi PDO
│  ├─ app.php                helper, session, header keamanan, ikon, format rupiah, navigasi
│  ├─ auth.php               OTP, session login, token perangkat
│  ├─ mailer.php             pengiriman email SMTP
│  ├─ cek_akses.php          login dan pembatasan role/Owner
│  ├─ data.php               query aplikasi, pengaturan, shift, laporan
│  └─ schema.php             migrasi ringan, pengaturan awal & provisioning Owner
├─ layout/                   header, sidebar, footer
├─ owner/user.php            kelola akun Gmail (khusus Owner)
├─ owner/pengaturan.php      identitas cafe, pajak/service, QRIS
├─ admin/                    menu, meja & kategori, UMKM, laporan, log
├─ kasir/                    pesan & bayar, shift, pesanan hari ini, pelunasan, struk, transaksi
├─ dapur/                    antrian dapur
├─ pelayan/                  antar pesanan, status meja
├─ umkm/                     dashboard produk mitra
├─ api/                      endpoint AJAX (pesanan, status, pembayaran, polling pelayanan)
├─ assets/                   CSS, JavaScript, gambar menu, ikon PWA
├─ database/db_cafe.sql      import database (skema v4 + data awal)
├─ tests/smoke.php           pemeriksaan koneksi, skema, dan helper inti
└─ storage/                  berkas internal (tidak diakses publik)
```

## Menjalankan pada Jaringan Lokal

1. Aktifkan Apache Laragon dan izinkan akses jaringan lokal.
2. Jalankan `ipconfig` untuk mengetahui alamat IP server.
3. Pastikan port 80 diizinkan Windows Firewall untuk jaringan privat.
4. Dari tablet/laptop lain, buka `http://192.168.x.x/umkm`.

## Checklist Pengujian

- Login Owner dengan OTP; pastikan kode salah, kedaluwarsa, dan permintaan berulang ditolak sesuai aturan.
- Centang **Ingat perangkat ini**, tutup browser, lalu buka kembali: sesi harus pulih tanpa OTP.
- Logout lewat tombol sidebar (POST) harus mencabut token perangkat; membuka `index.php?logout=1` tidak boleh memutus sesi.
- Owner menambah akun kasir/pelayan/dapur; akun nonaktif tidak bisa login.
- Admin tidak dapat membuka halaman Kelola Akses.
- Kasir membuat pesanan, membayar, dan mendapat struk; stok berkurang dan meja menjadi terisi.
- Pelayan membuka tautan struk secara langsung harus ditolak; Admin/Owner/Kasir tetap bisa membuka.
- Unggah foto menu dengan berkas SVG harus ditolak; PNG/JPG valid harus tersimpan.
- Dapur mengubah `Baru → Diproses → Siap Saji`.
- Pelayan mengubah `Siap Saji → Diantar → Selesai`; meja kembali tersedia.
- Pesanan yang seluruhnya produk UMKM langsung `Siap Saji` dan komisi masuk laporan.
- Pembatalan mengembalikan stok, melepas meja, dan mencatat refund penuh; omzet neto berkurang.
- Pelunasan pesanan `belum` tercatat di tabel pembayaran dan menambah omzet.
- Harga menu berubah tidak mengubah harga pada detail transaksi lama.
- Checkout dengan qty melebihi stok harus ditolak dan stok tidak berubah.
- Buka shift, lakukan pembayaran tunai, lalu tutup shift: kas sistem = saldo awal + tunai − refund tunai, dan selisih dihitung dari kas fisik.
- Ubah pajak/service di Pengaturan, lalu buat pesanan baru: rincian dan struk mengikuti nilai baru tanpa mengubah pesanan lama.
- Ubah nama cafe, alamat, telepon, catatan kaki struk, dan zona waktu di Pengaturan: pratinjau berubah saat mengetik, lalu setelah disimpan cek sidebar, judul halaman/login, manifest PWA, header/footer struk baru, dan tanggal dashboard.
- Unggah QRIS di Pengaturan, lalu pilih metode QRIS di **Pesan & Bayar** dan **Proses Pembayaran**: gambar harus tampil; centang **Hapus gambar** lalu simpan untuk menghapus berkas lama.
- Unggah logo/foto profil cafe di Pengaturan: pratinjau langsung berubah, lalu setelah disimpan logo tampil di sidebar, login, pratinjau identitas, struk, dan manifest PWA; centang **Hapus logo** untuk menghapusnya.
- CRUD meja dan kategori: nomor duplikat ditolak, meja dengan pesanan aktif tidak dapat dihapus, kategori yang dipakai menu tidak dapat dihapus.
- Akun UMKM hanya melihat data mitra yang ditautkan; akun tanpa tautan melihat angka nol, bukan data mitra lain.
- Halaman pelayan memuat ulang otomatis saat ada pesanan siap antar atau perubahan status meja.
- Buka DevTools → Application: manifest dan ikon PWA termuat tanpa error, dan service worker aktif pada HTTPS/localhost.
- Setiap crew membuka **Profil Saya**, mengubah nama sendiri, lalu memastikan nama baru langsung tampil di sidebar/topbar tanpa logout; Owner tetap dapat mengubah nama akun mana pun dari **Kelola Akses**.
- Unggah foto profil JPG/PNG/WEBP maksimal 2 MB (SVG ditolak), lalu hapus foto jika diperlukan.

## Catatan Produksi

Versi ini dirancang untuk localhost/LAN sesuai batasan blueprint. Untuk produksi:

- Wajib mengatur SMTP Gmail dan menghapus akses langsung ke file konfigurasi.
- Gunakan HTTPS agar cookie perangkat dikirim dengan atribut `Secure`.
- Ganti email Owner awal dan batasi akses phpMyAdmin.
- Integrasi payment gateway otomatis, akun pelanggan, dan multi-cabang dapat dikembangkan pada tahap berikutnya.
