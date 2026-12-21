<?php
$currentScript = $_SERVER['SCRIPT_NAME'] ?? '';
$isSuperAdmin = is_super_admin();
$userStoreId = current_user_store_id();

$pendingNavOrders = 0;
$sidebarDb = $GLOBALS['koneksi'] ?? null;
if ($sidebarDb instanceof mysqli) {
    if ($userStoreId !== null) {
        $navCntStmt = $sidebarDb->prepare("SELECT COUNT(*) AS cnt FROM pesanan WHERE id_toko = ? AND status = 'baru'");
        $navCntStmt->bind_param('i', $userStoreId);
        $navCntStmt->execute();
        $pendingNavOrders = (int) ($navCntStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    } else {
        $navCntRes = $sidebarDb->query("SELECT COUNT(*) AS cnt FROM pesanan WHERE status = 'baru'");
        if ($navCntRes) {
            $pendingNavOrders = (int) ($navCntRes->fetch_assoc()['cnt'] ?? 0);
        }
    }
}

if ($isSuperAdmin) {
    $navItems = [
        ['url' => 'admin/dashboard.php', 'match' => '/admin/dashboard.php', 'icon' => 'fa-house', 'label' => 'Dashboard'],
        ['url' => 'admin/kategori/kategori.php', 'match' => '/admin/kategori/', 'icon' => 'fa-grip', 'label' => 'Kategori'],
        ['url' => 'admin/mitra/mitra.php', 'match' => '/admin/mitra/', 'icon' => 'fa-building-columns', 'label' => 'Mitra'],
        ['url' => 'admin/bayar/bayar.php', 'match' => '/admin/bayar/', 'icon' => 'fa-money-bill-wave', 'label' => 'Metode Pembayaran'],
        ['url' => 'admin/pesanan/pesanan.php', 'match' => '/admin/pesanan/', 'icon' => 'fa-receipt', 'label' => 'Pesanan'],
        ['url' => 'admin/ulasan/ulasan.php', 'match' => '/admin/ulasan/', 'icon' => 'fa-star', 'label' => 'Ulasan'],
        ['url' => 'admin/toko/toko.php', 'match' => '/admin/toko/', 'icon' => 'fa-store', 'label' => 'Toko'],
        ['url' => 'admin/menu/menu.php', 'match' => '/admin/menu/', 'icon' => 'fa-clipboard-list', 'label' => 'Menu'],
        ['url' => 'admin/auth/users.php', 'match' => '/admin/auth/users.php', 'icon' => 'fa-users-gear', 'label' => 'Kelola Akun'],
        ['url' => 'admin/auth/ubah_password.php', 'match' => '/admin/auth/ubah_password.php', 'icon' => 'fa-key', 'label' => 'Ubah Password'],
    ];
} else {
    $navItems = [
        ['url' => 'admin/dashboard.php', 'match' => '/admin/dashboard.php', 'icon' => 'fa-house', 'label' => 'Dashboard'],
        ['url' => 'admin/toko/edit_toko.php?id=' . (int) $userStoreId, 'match' => '/admin/toko/', 'icon' => 'fa-store', 'label' => 'Toko Saya'],
        ['url' => 'admin/menu/menu.php', 'match' => '/admin/menu/', 'icon' => 'fa-clipboard-list', 'label' => 'Menu'],
        ['url' => 'admin/pesanan/pesanan.php', 'match' => '/admin/pesanan/', 'icon' => 'fa-receipt', 'label' => 'Pesanan'],
        ['url' => 'admin/ulasan/ulasan.php', 'match' => '/admin/ulasan/', 'icon' => 'fa-star', 'label' => 'Ulasan'],
        ['url' => 'admin/auth/ubah_password.php', 'match' => '/admin/auth/ubah_password.php', 'icon' => 'fa-key', 'label' => 'Ubah Password'],
    ];
}
?>
<header class="admin-topbar">
    <a class="admin-brand" href="<?= app_url('admin/dashboard.php') ?>">
        <span class="admin-brand-icon">🍜</span>
        <span class="admin-brand-text">STREET FOOD<small><?= e($_SESSION['username'] ?? 'GEGERKALONG') ?> · <?= $isSuperAdmin ? 'Admin' : 'Pemilik Toko' ?></small></span>
    </a>

    <nav class="admin-nav" aria-label="Navigasi admin">
        <?php foreach ($navItems as $item):
            $isActive = str_contains($currentScript, $item['match']);
            $showPendingBadge = $item['match'] === '/admin/pesanan/' && $pendingNavOrders > 0;
            $navAriaLabel = $item['label'] . ($showPendingBadge ? ' (' . number_format($pendingNavOrders) . ' pesanan baru)' : '');
        ?>
        <a class="nav-link<?= $isActive ? ' active' : '' ?>" href="<?= app_url($item['url']) ?>" title="<?= e($item['label']) ?>" aria-label="<?= e($navAriaLabel) ?>"<?= $isActive ? ' aria-current="page"' : '' ?>>
            <span class="icon">
                <i class="fa-solid <?= e($item['icon']) ?>" aria-hidden="true"></i>
            </span>
            <span class="description"><?= e($item['label']) ?></span>
            <?php if ($showPendingBadge): ?>
            <span class="sidebar-nav-badge" aria-hidden="true"><?= number_format($pendingNavOrders) ?></span>
            <?php endif; ?>
        </a>
        <?php endforeach; ?>

        <?php $storefrontNavLabel = $isSuperAdmin ? 'Etalase Publik' : 'Lihat Etalase'; ?>
        <a class="nav-link" href="<?= app_url($isSuperAdmin ? 'public/index.php' : ('public/page_menu.php?id_toko=' . (int) $userStoreId)) ?>" target="_blank" rel="noopener" title="<?= e($storefrontNavLabel) ?>" aria-label="<?= e($storefrontNavLabel) ?>">
            <span class="icon">
                <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
            </span>
            <span class="description"><?= e($storefrontNavLabel) ?></span>
        </a>

        <form action="<?= app_url('admin/auth/logout.php') ?>" method="POST" class="admin-logout-form">
            <?= csrf_field() ?>
            <button type="submit" class="admin-logout" title="Logout" aria-label="Logout">
                <i class="fa-solid fa-arrow-right-from-bracket" aria-hidden="true"></i>
                <span>Logout</span>
            </button>
        </form>
    </nav>
</header>
