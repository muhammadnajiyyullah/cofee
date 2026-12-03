<?php
declare(strict_types=1);

require_once __DIR__ . '/../config/cek_akses.php';
wajib_role(['pelayan']);
redirect('pelayan/antar.php');
