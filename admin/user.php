<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';

// Pengelolaan akun adalah kendali Owner. Admin tidak boleh mengubah akun
// apa pun, termasuk akun Owner. Halaman ini dipertahankan sebagai pengalihan
// agar tautan lama tidak berakhir di halaman kosong.
wajib_owner();
redirect('owner/user.php');
