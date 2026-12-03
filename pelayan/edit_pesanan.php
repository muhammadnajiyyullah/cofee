<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
wajib_role(['pelayan']);
set_flash('info', 'Perubahan pesanan dilakukan di kasir. Pelayan mengantar dan mengelola status meja.');
redirect('pelayan/antar.php');
