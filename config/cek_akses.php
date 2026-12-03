<?php
declare(strict_types=1);

require_once __DIR__ . '/app.php';
require_once __DIR__ . '/data.php';

function wajib_login(): void
{
    // Segarkan nama/email/role di session agar perubahan dari Owner
    // langsung tercermin di dashboard tanpa perlu logout.
    sync_user_session(db());
    if (!current_user()) {
        redirect('index.php');
    }
}

/**
 * Batasi halaman berdasarkan role.
 *
 * Owner adalah pemegang kendali penuh: otomatis lolos semua pemeriksaan
 * role sehingga dapat melihat dan mengendalikan seluruh modul, termasuk
 * modul yang khusus disiapkan untuk admin, kasir, dapur, dan pelayan.
 */
function wajib_role(array|string $roles): void
{
    wajib_login();
    $role = (string)(current_user()['role'] ?? '');
    if ($role === 'owner') {
        return;
    }
    if (!in_array($role, (array)$roles, true)) {
        http_response_code(403);
        $user = current_user();
        render_access_denied($user['name'] ?? 'Pengguna');
    }
}

/**
 * Khusus Owner. Dipakai untuk pengelolaan akun dan akses.
 */
function wajib_owner(): void
{
    wajib_login();
    if ((string)(current_user()['role'] ?? '') !== 'owner') {
        http_response_code(403);
        $user = current_user();
        render_access_denied($user['name'] ?? 'Pengguna');
    }
}

function render_access_denied(string $name = 'Pengguna'): never
{
    $user = current_user() ?: ['name' => $name, 'role' => ''];
    $active = '';
    $pageTitle = 'Akses Ditolak';
    require __DIR__ . '/../layout/header.php';
    echo '<section class="access-denied"><div class="access-denied-icon">' . icon('lock', 'icon-xl') . '</div><span class="eyebrow">403 &middot; ROLE restricted</span><h1>Akses tidak tersedia</h1><p>Halo, ' . e($user['name']) . '. Halaman ini hanya dapat diakses oleh role yang berwenang. Hubungi Owner bila Anda membutuhkan akses.</p><a class="btn btn-primary" href="' . e(url('dashboard.php')) . '">Kembali ke dashboard ' . icon('arrow-right') . '</a></section>';
    require __DIR__ . '/../layout/footer.php';
    exit;
}
