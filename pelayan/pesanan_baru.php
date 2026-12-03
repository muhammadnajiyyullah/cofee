<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
wajib_role(['pelayan']);
set_flash('info', 'Pesanan baru dibuat dan dibayar di kasir. Pelayan cukup mengantar pesanan yang sudah siap.');
redirect('pelayan/antar.php');
