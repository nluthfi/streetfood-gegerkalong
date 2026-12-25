<?php
require_once '../app/config/app.php';
require_once '../app/config/security.php';
require_admin();

include '../app/views/layout/alerts.php';
include '../app/config/database.php';
require_once __DIR__ . '/pesanan/_filters.php';
require_once __DIR__ . '/toko/_filters.php';

$storeScopeId = current_user_store_id();
$storeName = '';
$storePaused = false;
$storeIsOpen = null;
$storeJamBuka = '';
$storeJamTutup = '';
$storeNotice = '';
$storeRating = null;

$todayYmd = date('Y-m-d');
$weekStartYmd = date('Y-m-d', strtotime('-6 days'));
$monthStartYmd = date('Y-m-01');
$todayStart = $todayYmd . ' 00:00:00';
$weekStart = $weekStartYmd . ' 00:00:00';
$monthStart = $monthStartYmd . ' 00:00:00';
$prevMonthStart = date('Y-m-01 00:00:00', strtotime('first day of last month'));

if ($storeScopeId !== null) {
    $storeStmt = $koneksi->prepare('SELECT nama_toko, jam_buka, jam_tutup, is_paused, catatan_toko, rating FROM toko WHERE id_toko = ? LIMIT 1');
    $storeStmt->bind_param('i', $storeScopeId);
    $storeStmt->execute();
    $storeRow = $storeStmt->get_result()->fetch_assoc() ?: [];
    $storeName = (string) ($storeRow['nama_toko'] ?? 'Toko Saya');
    $storePaused = (int) ($storeRow['is_paused'] ?? 0) === 1;
    $storeJamBuka = !empty($storeRow['jam_buka']) ? substr((string) $storeRow['jam_buka'], 0, 5) : '';
    $storeJamTutup = !empty($storeRow['jam_tutup']) ? substr((string) $storeRow['jam_tutup'], 0, 5) : '';
    $storeNotice = trim((string) ($storeRow['catatan_toko'] ?? ''));
    $storeRating = !empty($storeRow['rating']) ? (float) $storeRow['rating'] : null;
    $storeIsOpen = is_store_open($storeRow['jam_buka'] ?? null, $storeRow['jam_tutup'] ?? null, null, $storePaused);

    $statsStmt = $koneksi->prepare("
        SELECT
            0 AS total_mitra,
            1 AS total_toko,
            (SELECT COUNT(*) FROM menu WHERE id_toko = ?) AS total_menu,
            (SELECT COUNT(*) FROM menu WHERE id_toko = ? AND is_available = 0) AS menu_habis,
            (SELECT COUNT(*) FROM menu WHERE id_toko = ? AND TRIM(COALESCE(foto_menu, '')) = '') AS no_photo_menu,
            (SELECT COUNT(*) FROM metode_toko WHERE id_toko = ?) AS total_metode,
            0 AS total_pembayaran,
            (SELECT COUNT(*) FROM review WHERE id_toko = ?) AS total_ulasan,
            (SELECT COUNT(*) FROM review WHERE id_toko = ? AND rating <= 3) AS low_reviews
    ");
    $statsStmt->bind_param('iiiiii', $storeScopeId, $storeScopeId, $storeScopeId, $storeScopeId, $storeScopeId, $storeScopeId);
    $statsStmt->execute();
    $stats = $statsStmt->get_result()->fetch_assoc();
} else {
    $setupIncompleteSql = toko_setup_incomplete_sql();
    $stats = $koneksi->query("
        SELECT
            (SELECT COUNT(*) FROM mitra) AS total_mitra,
            (SELECT COUNT(*) FROM toko) AS total_toko,
            (SELECT COUNT(*) FROM toko WHERE is_paused = 1) AS paused_toko,
            (SELECT COUNT(*) FROM toko t WHERE {$setupIncompleteSql}) AS setup_toko,
            (SELECT COUNT(*) FROM menu) AS total_menu,
            (SELECT COUNT(*) FROM menu WHERE is_available = 0) AS menu_habis,
            (SELECT COUNT(*) FROM menu WHERE TRIM(COALESCE(foto_menu, '')) = '') AS no_photo_menu,
            (SELECT COUNT(*) FROM bayar) AS total_pembayaran,
            (SELECT COUNT(*) FROM review) AS total_ulasan,
            (SELECT COUNT(*) FROM review WHERE rating <= 3) AS low_reviews
    ")->fetch_assoc();
}

$scopeWhere = $storeScopeId !== null ? 'WHERE id_toko = ?' : '';
$scopeJoinWhere = $storeScopeId !== null ? 'WHERE p.id_toko = ?' : '';

$orderStmt = $koneksi->prepare("
    SELECT
        COUNT(*) AS total_pesanan,
        COALESCE(SUM(CASE WHEN status = 'baru' THEN 1 ELSE 0 END), 0) AS pesanan_baru,
        COALESCE(SUM(CASE WHEN status = 'baru' AND tanggal_pesanan <= DATE_SUB(NOW(), INTERVAL 15 MINUTE) THEN 1 ELSE 0 END), 0) AS overdue_baru,
        COALESCE(SUM(CASE WHEN status IN ('baru', 'diproses', 'dikirim') THEN 1 ELSE 0 END), 0) AS pesanan_aktif,
        COALESCE(SUM(CASE WHEN status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS total_pendapatan,
        COALESCE(SUM(CASE WHEN tanggal_pesanan >= ? AND status <> 'dibatalkan' THEN 1 ELSE 0 END), 0) AS today_orders,
        COALESCE(SUM(CASE WHEN tanggal_pesanan >= ? AND status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS today_revenue,
        COALESCE(SUM(CASE WHEN tanggal_pesanan >= ? AND status <> 'dibatalkan' THEN 1 ELSE 0 END), 0) AS week_orders,
        COALESCE(SUM(CASE WHEN tanggal_pesanan >= ? AND status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS week_revenue,
        COALESCE(SUM(CASE WHEN tanggal_pesanan >= ? AND status <> 'dibatalkan' THEN 1 ELSE 0 END), 0) AS month_orders,
        COALESCE(SUM(CASE WHEN tanggal_pesanan >= ? AND status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS month_revenue,
        COALESCE(SUM(CASE WHEN tanggal_pesanan >= ? AND tanggal_pesanan < ? AND status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS prev_month_revenue
    FROM pesanan
    {$scopeWhere}
");
if ($storeScopeId !== null) {
    $orderStmt->bind_param('ssssssssi', $todayStart, $todayStart, $weekStart, $weekStart, $monthStart, $monthStart, $prevMonthStart, $monthStart, $storeScopeId);
} else {
    $orderStmt->bind_param('ssssssss', $todayStart, $todayStart, $weekStart, $weekStart, $monthStart, $monthStart, $prevMonthStart, $monthStart);
}
$orderStmt->execute();
$orderStats = $orderStmt->get_result()->fetch_assoc();
$monthRev = (int) ($orderStats['month_revenue'] ?? 0);
$prevMonthRev = (int) ($orderStats['prev_month_revenue'] ?? 0);
$monthOrders = (int) ($orderStats['month_orders'] ?? 0);
$monthAvg = $monthOrders > 0 ? (int) round($monthRev / $monthOrders) : 0;
$monthDeltaPct = $prevMonthRev > 0 ? (int) round((($monthRev - $prevMonthRev) / $prevMonthRev) * 100) : null;

$dailyStmt = $koneksi->prepare("
    SELECT DATE(tanggal_pesanan) AS hari,
           COUNT(*) AS total_orders,
           COALESCE(SUM(CASE WHEN status <> 'dibatalkan' THEN 1 ELSE 0 END), 0) AS active_orders,
           COALESCE(SUM(CASE WHEN status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS revenue
    FROM pesanan
    WHERE tanggal_pesanan >= ?" . ($storeScopeId !== null ? ' AND id_toko = ?' : '') . "
    GROUP BY DATE(tanggal_pesanan)
    ORDER BY hari DESC
");
if ($storeScopeId !== null) {
    $dailyStmt->bind_param('si', $weekStart, $storeScopeId);
} else {
    $dailyStmt->bind_param('s', $weekStart);
}
$dailyStmt->execute();
$dailyByDate = [];
foreach ($dailyStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $dRow) {
    $dailyByDate[(string) $dRow['hari']] = $dRow;
}

$dailySummary = [];
$maxDailyRevenue = 0;
for ($i = 0; $i < 7; $i++) {
    $ymd = date('Y-m-d', strtotime("-{$i} days"));
    $row = $dailyByDate[$ymd] ?? null;
    $rev = (int) ($row['revenue'] ?? 0);
    if ($rev > $maxDailyRevenue) {
        $maxDailyRevenue = $rev;
    }
    $dailySummary[] = [
        'ymd' => $ymd,
        'label' => $i === 0 ? 'Hari Ini (' . date('d/m', strtotime($ymd)) . ')' : date('D, d/m/Y', strtotime($ymd)),
        'total_orders' => (int) ($row['total_orders'] ?? 0),
        'active_orders' => (int) ($row['active_orders'] ?? 0),
        'revenue' => $rev,
    ];
}

$recentStmt = $koneksi->prepare("
    SELECT p.id_pesanan, p.id_toko, p.id_mitra, p.delivery_token, p.nama_pemesan, p.no_telepon,
           p.alamat_pengiriman, p.catatan, p.alasan_batal, p.total, p.status, p.tanggal_pesanan, p.status_updated_at,
           t.nama_toko, m.nama_mitra, b.metode_pembayaran
    FROM pesanan p
    JOIN toko t ON t.id_toko = p.id_toko
    LEFT JOIN mitra m ON m.id_mitra = p.id_mitra
    LEFT JOIN bayar b ON b.id_metode = p.id_metode
    {$scopeJoinWhere}
    ORDER BY p.tanggal_pesanan DESC, p.id_pesanan DESC
    LIMIT 8
");
if ($storeScopeId !== null) {
    $recentStmt->bind_param('i', $storeScopeId);
}
$recentStmt->execute();
$recentOrders = $recentStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$recentDetailsByOrder = fetch_order_details_map(
    $koneksi,
    array_map(static fn(array $o): int => (int) $o['id_pesanan'], $recentOrders)
);

$topMenuStmt = $koneksi->prepare("
    SELECT dp.id_menu, dp.nama_menu, t.id_toko, t.nama_toko, m.is_available,
           SUM(dp.jumlah) AS qty_sold,
           SUM(dp.subtotal) AS revenue
    FROM detail_pesanan dp
    JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
    JOIN toko t ON t.id_toko = p.id_toko
    LEFT JOIN menu m ON m.id_menu = dp.id_menu
    WHERE p.status <> 'dibatalkan'" . ($storeScopeId !== null ? ' AND p.id_toko = ?' : '') . "
    GROUP BY dp.id_menu, dp.nama_menu, t.id_toko, t.nama_toko, m.is_available
    ORDER BY qty_sold DESC, revenue DESC
    LIMIT 5
");
if ($storeScopeId !== null) {
    $topMenuStmt->bind_param('i', $storeScopeId);
}
$topMenuStmt->execute();
$topMenus = $topMenuStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$allOrderFilters = build_order_filters($storeScopeId, []);
$mitraPerformance = fetch_mitra_delivery_summary($koneksi, $allOrderFilters);
$customerRetention = fetch_customer_retention_summary($koneksi, $allOrderFilters, 5);
$monthFilters = build_order_filters($storeScopeId, ['dari' => $monthStartYmd, 'sampai' => $todayYmd]);
$monthPaymentSummary = fetch_order_payment_summary($koneksi, $monthFilters);
$monthChannelSummary = fetch_order_channel_summary($koneksi, $monthFilters);
$storePerformance = $storeScopeId === null ? array_slice(fetch_store_performance_summary($koneksi, $monthFilters), 0, 10) : [];

$peakStart = date('Y-m-d', strtotime('-29 days')) . ' 00:00:00';
$peakStmt = $koneksi->prepare("
    SELECT HOUR(tanggal_pesanan) AS order_hour,
           COUNT(*) AS order_count,
           COALESCE(SUM(total), 0) AS revenue
    FROM pesanan
    WHERE status <> 'dibatalkan' AND tanggal_pesanan >= ?" . ($storeScopeId !== null ? ' AND id_toko = ?' : '') . "
    GROUP BY HOUR(tanggal_pesanan)
    ORDER BY order_count DESC, revenue DESC, order_hour ASC
    LIMIT 6
");
if ($storeScopeId !== null) {
    $peakStmt->bind_param('si', $peakStart, $storeScopeId);
} else {
    $peakStmt->bind_param('s', $peakStart);
}
$peakStmt->execute();
$peakHours = $peakStmt->get_result()->fetch_all(MYSQLI_ASSOC);
$maxPeakOrders = 0;
foreach ($peakHours as $ph) {
    if ((int) $ph['order_count'] > $maxPeakOrders) {
        $maxPeakOrders = (int) $ph['order_count'];
    }
}
$totalMenuCount = (int) ($stats['total_menu'] ?? 0);
$menuHabisCount = (int) ($stats['menu_habis'] ?? 0);
$noPhotoMenuCount = (int) ($stats['no_photo_menu'] ?? 0);
$totalMetodeCount = (int) ($stats['total_metode'] ?? 0);
$lowReviewsCount = (int) ($stats['low_reviews'] ?? 0);

$reviewWhere = $storeScopeId !== null ? 'WHERE r.id_toko = ?' : '';
$recentReviewStmt = $koneksi->prepare("
    SELECT r.id_review, r.id_toko, r.nama_pengulas, r.rating, r.komentar, r.tanggal_review, t.nama_toko
    FROM review r
    JOIN toko t ON t.id_toko = r.id_toko
    {$reviewWhere}
    ORDER BY r.tanggal_review DESC, r.id_review DESC
    LIMIT 5
");
if ($storeScopeId !== null) {
    $recentReviewStmt->bind_param('i', $storeScopeId);
}
$recentReviewStmt->execute();
$recentReviews = $recentReviewStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$statusMeta = admin_order_status_meta();
$successMessages = [
    'store_status' => 'Status operasional toko berhasil diperbarui.',
    'store_hours' => 'Jam operasional dan info toko berhasil diperbarui.',
    'order_status' => 'Status pesanan berhasil diperbarui.',
    'menu_availability' => 'Status ketersediaan menu berhasil diperbarui.',
];
$errorMessages = [
    'forbidden' => 'Anda tidak memiliki akses ke halaman tersebut.',
    'courier_required' => 'Pilih mitra pengiriman di halaman Pesanan sebelum mengubah status menjadi Dikirim.',
    'status_conflict' => 'Status pesanan sudah berubah sebelum aksi diproses. Periksa status terbaru di bawah ini.',
    'store_hours' => 'Format jam operasional atau info toko tidak valid.',
    'notfound' => 'Data toko, menu, atau pesanan tidak ditemukan.',
];
$pendingOrdersCount = (int) ($orderStats['pesanan_baru'] ?? 0);
$overdueBaruCount = (int) ($orderStats['overdue_baru'] ?? 0);
$overdueOrdersHref = app_url('admin/pesanan/pesanan.php?status=baru&sort=oldest');
$pageTitle = ($pendingOrdersCount > 0 ? "({$pendingOrdersCount} Baru) " : '') . 'Dashboard – Street Food';

include '../app/views/layout/header.php';
include '../app/views/layout/sidebar.php';
?>

<main class="main-content dashboard-page">
    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <section class="dashboard-hero">
        <div class="dashboard-hero-inner">
            <div>
                <h1><?= $storeScopeId !== null ? e($storeName) : 'Dashboard Admin' ?></h1>
                <p><?= $storeScopeId !== null ? 'Kelola menu, profil toko, dan pesanan masuk untuk toko Anda' : 'Kelola data Street Food Gegerkalong, pesanan masuk, dan katalog kuliner' ?></p>
                <?php if ($storeScopeId !== null): ?>
                <div class="mt-2 d-flex align-items-center gap-2 flex-wrap">
                    <?php if ($storePaused): ?>
                    <span class="order-status-badge order-status-dibatalkan">Tutup Sementara (Tidak Menerima Pesanan)</span>
                    <?php elseif ($storeIsOpen === true): ?>
                    <span class="order-status-badge order-status-selesai">Toko Sedang Buka</span>
                    <?php elseif ($storeIsOpen === false): ?>
                    <span class="order-status-badge order-status-baru">Tutup (Di Luar Jam Operasional)</span>
                    <?php endif; ?>
                    <?php $hoursLabel = format_operating_hours($storeJamBuka, $storeJamTutup, true); ?>
                    <?php if ($hoursLabel !== ''): ?>
                    <span class="usage-pill">
                        <i class="fa-regular fa-clock" aria-hidden="true"></i>
                        <?= e($hoursLabel) ?>
                    </span>
                    <?php endif; ?>
                    <?php if ($storeRating !== null): ?>
                    <a href="<?= app_url('admin/ulasan/ulasan.php') ?>" class="rating-badge text-decoration-none" title="Lihat ulasan toko" aria-label="Rating toko <?= e(number_format($storeRating, 1)) ?> dari 5">
                        <i class="fa-solid fa-star" aria-hidden="true"></i>
                        <span><?= e(number_format($storeRating, 1)) ?></span>
                    </a>
                    <?php endif; ?>
                    <?php if ($totalMenuCount === 0): ?>
                    <a href="<?= app_url('admin/menu/tambah_menu.php') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                        <span>Belum ada menu</span>
                    </a>
                    <?php elseif ($menuHabisCount > 0): ?>
                    <a href="<?= app_url('admin/menu/menu.php?status=habis') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                        <span><?= $menuHabisCount === $totalMenuCount ? 'Semua menu habis' : number_format($menuHabisCount) . ' menu habis' ?></span>
                    </a>
                    <?php endif; ?>
                    <?php if ($totalMetodeCount === 0): ?>
                    <a href="<?= app_url('admin/toko/edit_toko.php?id=' . (int) $storeScopeId . '#metodeSection') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-credit-card" aria-hidden="true"></i>
                        <span>Belum ada metode bayar</span>
                    </a>
                    <?php endif; ?>
                    <?php if ($lowReviewsCount > 0): ?>
                    <a href="<?= app_url('admin/ulasan/ulasan.php?rating=low') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-star-half-stroke" aria-hidden="true"></i>
                        <span><?= number_format($lowReviewsCount) ?> ulasan ≤ 3★</span>
                    </a>
                    <?php endif; ?>
                </div>
                <form action="<?= app_url('admin/toko/update_hours.php') ?>" method="POST" class="dashboard-hours-form mt-3">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $storeScopeId ?>">
                    <label for="quickJamBuka" class="dashboard-hours-label">Ubah Jam:</label>
                    <input id="quickJamBuka" type="time" name="jam_buka" class="form-control form-control-sm" value="<?= e($storeJamBuka) ?>" aria-label="Jam buka toko" required>
                    <span class="dashboard-hours-sep">–</span>
                    <input id="quickJamTutup" type="time" name="jam_tutup" class="form-control form-control-sm" value="<?= e($storeJamTutup) ?>" aria-label="Jam tutup toko" required>
                    <input id="quickCatatanToko" type="text" name="catatan_toko" maxlength="255" class="form-control form-control-sm dashboard-notice-input" value="<?= e($storeNotice) ?>" placeholder="Info singkat toko (opsional: antrean/promo)..." aria-label="Info operasional toko">
                    <button type="submit" class="btn btn-sm btn-outline-warning">Simpan Jam &amp; Info</button>
                </form>
                <?php elseif ((int) ($stats['paused_toko'] ?? 0) > 0 || (int) ($stats['setup_toko'] ?? 0) > 0): ?>
                <div class="mt-2 d-flex align-items-center gap-2 flex-wrap">
                    <?php if ((int) ($stats['paused_toko'] ?? 0) > 0): ?>
                    <a href="<?= app_url('admin/toko/toko.php?status=tutup') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-pause" aria-hidden="true"></i>
                        <span><?= number_format((int) $stats['paused_toko']) ?> toko tutup sementara</span>
                    </a>
                    <?php endif; ?>
                    <?php if ((int) ($stats['setup_toko'] ?? 0) > 0): ?>
                    <a href="<?= app_url('admin/toko/toko.php?status=setup') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-wrench" aria-hidden="true"></i>
                        <span><?= number_format((int) $stats['setup_toko']) ?> toko perlu setup</span>
                    </a>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="dashboard-quick-actions">
                <a href="<?= app_url((int) $orderStats['pesanan_baru'] > 0 ? 'admin/pesanan/pesanan.php?status=baru' : 'admin/pesanan/pesanan.php') ?>" class="btn btn-primary">
                    <i class="fa-solid fa-receipt" aria-hidden="true"></i>
                    Kelola Pesanan<?= (int) $orderStats['pesanan_baru'] > 0 ? ' (' . (int) $orderStats['pesanan_baru'] . ' Baru)' : '' ?>
                </a>
                <?php if ($storeScopeId !== null): ?>
                <form action="<?= app_url('admin/toko/toggle_pause.php') ?>" method="POST" style="display:inline">
                    <?= csrf_field() ?>
                    <input type="hidden" name="id" value="<?= (int) $storeScopeId ?>">
                    <input type="hidden" name="return_to" value="dashboard">
                    <button type="submit" class="btn-hero-secondary">
                        <i class="fa-solid <?= $storePaused ? 'fa-play' : 'fa-pause' ?>" aria-hidden="true"></i>
                        <?= $storePaused ? 'Buka Toko Kembali' : 'Tutup Toko Sementara' ?>
                    </button>
                </form>
                <a href="<?= app_url('admin/toko/edit_toko.php?id=' . (int) $storeScopeId) ?>" class="btn-hero-secondary">
                    <i class="fa-solid fa-store" aria-hidden="true"></i>
                    Edit Toko Saya
                </a>
                <a href="<?= app_url('public/page_menu.php?id_toko=' . (int) $storeScopeId) ?>" target="_blank" rel="noopener" class="btn-hero-secondary">
                    <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                    Lihat Toko
                </a>
                <?php else: ?>
                <a href="<?= app_url('admin/toko/tambah_toko.php') ?>" class="btn-hero-secondary">
                    <i class="fa-solid fa-store" aria-hidden="true"></i>
                    Tambah Toko
                </a>
                <?php endif; ?>
                <a href="<?= app_url('admin/menu/tambah_menu.php') ?>" class="btn-hero-secondary">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i>
                    Tambah Menu
                </a>
            </div>
        </div>
    </section>

    <div class="track-auto-refresh admin-auto-refresh mt-3 mb-3" id="dashboardAutoRefreshBar" role="status">
        <span>
            <i class="fa-solid fa-rotate" aria-hidden="true"></i>
            <span id="dashboardAutoRefreshText">Memperbarui ringkasan &amp; pesanan otomatis dalam 30 dtk</span>
        </span>
        <button type="button" id="toggleDashboardRefreshBtn" class="track-auto-refresh-btn" aria-pressed="false">Jeda</button>
    </div>

    <div class="dashboard-stats">
        <a href="<?= e($overdueBaruCount > 0 ? $overdueOrdersHref : app_url('admin/pesanan/pesanan.php?status=baru')) ?>" class="dashboard-card dashboard-card-link<?= (int) $orderStats['pesanan_baru'] > 0 ? ' dashboard-card-highlight' : '' ?>">
            <div>
                <h6>Pesanan Baru</h6>
                <h3><?= number_format((int) $orderStats['pesanan_baru']) ?></h3>
                <span class="dashboard-card-sub">
                    <?= number_format((int) $orderStats['pesanan_aktif']) ?> pesanan aktif
                    <?php if ($overdueBaruCount > 0): ?>
                    · <strong class="text-warning"><?= number_format($overdueBaruCount) ?> ≥ 15 mnt</strong>
                    <?php endif; ?>
                </span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-bell" aria-hidden="true"></i>
            </div>
        </a>

        <a href="<?= app_url('admin/pesanan/pesanan.php') ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Total Pesanan</h6>
                <h3><?= number_format((int) $orderStats['total_pesanan']) ?></h3>
                <span class="dashboard-card-sub">Semua status pesanan</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-receipt" aria-hidden="true"></i>
            </div>
        </a>

        <a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['dari' => $todayYmd, 'sampai' => $todayYmd]))) ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Omzet Hari Ini</h6>
                <h3>Rp <?= number_format((int) $orderStats['today_revenue'], 0, ',', '.') ?></h3>
                <span class="dashboard-card-sub"><?= number_format((int) $orderStats['today_orders']) ?> pesanan aktif/selesai</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-calendar-day" aria-hidden="true"></i>
            </div>
        </a>

        <a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['dari' => $weekStartYmd, 'sampai' => $todayYmd]))) ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Omzet 7 Hari</h6>
                <h3>Rp <?= number_format((int) $orderStats['week_revenue'], 0, ',', '.') ?></h3>
                <span class="dashboard-card-sub"><?= number_format((int) $orderStats['week_orders']) ?> pesanan (Rp <?= number_format((int) $orderStats['total_pendapatan'], 0, ',', '.') ?> total)</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-sack-dollar" aria-hidden="true"></i>
            </div>
        </a>

        <a href="<?= app_url('admin/pesanan/pesanan.php?' . http_build_query(['dari' => $monthStartYmd, 'sampai' => $todayYmd])) ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Omzet Bulan Ini</h6>
                <h3>Rp <?= number_format($monthRev, 0, ',', '.') ?></h3>
                <span class="dashboard-card-sub">
                    <?= number_format($monthOrders) ?> pesanan · rata-rata Rp <?= number_format($monthAvg, 0, ',', '.') ?>
                    <?php if ($monthDeltaPct !== null): ?>
                    <span class="delta-pill <?= $monthDeltaPct > 0 ? 'delta-up' : ($monthDeltaPct < 0 ? 'delta-down' : 'delta-flat') ?>">
                        <?= ($monthDeltaPct > 0 ? '+' : '') . $monthDeltaPct ?>% vs bln lalu
                    </span>
                    <?php endif; ?>
                </span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-chart-line" aria-hidden="true"></i>
            </div>
        </a>

        <a href="<?= app_url($lowReviewsCount > 0 ? 'admin/ulasan/ulasan.php?rating=low' : 'admin/ulasan/ulasan.php') ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Total Ulasan</h6>
                <h3><?= number_format((int) $stats['total_ulasan']) ?></h3>
                <span class="dashboard-card-sub">
                    <?= $lowReviewsCount > 0 ? number_format($lowReviewsCount) . ' ulasan ≤ 3★ · perlu perhatian' : ($storeScopeId === null ? 'Kelola ulasan pelanggan' : 'Lihat ulasan toko') ?>
                </span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-star" aria-hidden="true"></i>
            </div>
        </a>

        <?php if ($storeScopeId === null):
            $pausedTokoCount = (int) ($stats['paused_toko'] ?? 0);
            $setupTokoCount = (int) ($stats['setup_toko'] ?? 0);
            $tokoCardHref = $pausedTokoCount > 0
                ? 'admin/toko/toko.php?status=tutup'
                : ($setupTokoCount > 0 ? 'admin/toko/toko.php?status=setup' : 'admin/toko/toko.php');
            $tokoCardParts = [];
            if ($pausedTokoCount > 0) {
                $tokoCardParts[] = number_format($pausedTokoCount) . ' tutup sementara';
            }
            if ($setupTokoCount > 0) {
                $tokoCardParts[] = number_format($setupTokoCount) . ' perlu setup';
            }
            $tokoCardSub = $tokoCardParts ? implode(' · ', $tokoCardParts) : 'Semua toko aktif & siap';
        ?>
        <a href="<?= app_url($tokoCardHref) ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Total Toko</h6>
                <h3><?= number_format((int) $stats['total_toko']) ?></h3>
                <span class="dashboard-card-sub"><?= e($tokoCardSub) ?></span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-store" aria-hidden="true"></i>
            </div>
        </a>
        <?php endif; ?>

        <?php
        $menuCardSub = $totalMenuCount === 0
            ? 'Belum ada menu ditambahkan'
            : ($menuHabisCount === $totalMenuCount
                ? 'Semua menu sedang habis'
                : ($menuHabisCount > 0 ? number_format($menuHabisCount) . ' menu habis · cek daftar' : 'Semua menu tersedia'));
        ?>
        <a href="<?= app_url($menuHabisCount > 0 ? 'admin/menu/menu.php?status=habis' : 'admin/menu/menu.php') ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Total Menu</h6>
                <h3><?= number_format($totalMenuCount) ?></h3>
                <span class="dashboard-card-sub"><?= e($menuCardSub) ?></span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-utensils" aria-hidden="true"></i>
            </div>
        </a>

        <?php if ($storeScopeId === null): ?>
        <a href="<?= app_url('admin/mitra/mitra.php') ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Total Mitra</h6>
                <h3><?= number_format((int) $stats['total_mitra']) ?></h3>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-building-columns" aria-hidden="true"></i>
            </div>
        </a>

        <a href="<?= app_url('admin/bayar/bayar.php') ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Pembayaran</h6>
                <h3><?= number_format((int) $stats['total_pembayaran']) ?></h3>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i>
            </div>
        </a>
        <?php endif; ?>
    </div>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Ringkasan Omzet 7 Hari Terakhir</h4>
                <p>Omzet harian (non-dibatalkan) untuk pemantauan performa mingguan</p>
            </div>
            <a href="<?= app_url('admin/pesanan/pesanan.php?' . http_build_query(['dari' => $weekStartYmd, 'sampai' => $todayYmd])) ?>" class="btn btn-outline-secondary">
                Filter 7 Hari
            </a>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Tanggal</th>
                        <th>Pesanan</th>
                        <th>Omzet</th>
                        <th style="min-width:140px">Proporsi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($dailySummary as $day):
                        $pct = $maxDailyRevenue > 0 ? (int) round(($day['revenue'] / $maxDailyRevenue) * 100) : 0;
                        $dayHref = app_url('admin/pesanan/pesanan.php?' . http_build_query(['dari' => $day['ymd'], 'sampai' => $day['ymd']]));
                    ?>
                    <tr>
                        <td>
                            <a href="<?= e($dayHref) ?>" class="review-store-link"><?= e($day['label']) ?></a>
                        </td>
                        <td><?= number_format($day['active_orders']) ?> pesanan</td>
                        <td><strong>Rp <?= number_format($day['revenue'], 0, ',', '.') ?></strong></td>
                        <td>
                            <div class="revenue-bar-track" aria-hidden="true">
                                <div class="revenue-bar-fill" style="width: <?= $pct ?>%"></div>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Pesanan Terbaru</h4>
                <p>8 pesanan terakhir dari pelanggan</p>
            </div>
            <div class="d-flex gap-2 flex-wrap align-items-center">
                <?php if ($overdueBaruCount > 0): ?>
                <a href="<?= e($overdueOrdersHref) ?>" class="usage-pill usage-pill-warn text-decoration-none" title="Filter pesanan baru yang menunggu konfirmasi 15 menit atau lebih">
                    <i class="fa-solid fa-clock" aria-hidden="true"></i>
                    <span><?= number_format($overdueBaruCount) ?> menunggu ≥ 15 mnt</span>
                </a>
                <?php endif; ?>
                <?php if ((int) $orderStats['pesanan_aktif'] > 0): ?>
                <a href="<?= app_url('admin/pesanan/pesanan.php?status=aktif') ?>" class="btn btn-outline-warning">
                    Pesanan Aktif (<?= number_format((int) $orderStats['pesanan_aktif']) ?>)
                </a>
                <?php endif; ?>
                <a href="<?= app_url('admin/pesanan/pesanan.php') ?>" class="btn btn-primary">
                    Lihat Semua Pesanan
                </a>
            </div>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <?php if ($storeScopeId === null): ?>
                        <th>Toko</th>
                        <?php endif; ?>
                        <th>Pemesan</th>
                        <th>Total</th>
                        <th>Status</th>
                        <th>Waktu</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentOrders as $order):
                        $oid = (int) $order['id_pesanan'];
                        $meta = $statusMeta[$order['status']] ?? ['label' => $order['status'], 'class' => 'order-status-baru'];
                        $orderHref = app_url('admin/pesanan/pesanan.php?' . http_build_query(['q' => '#' . $oid]));
                        $recentDetails = $recentDetailsByOrder[$oid] ?? [];
                        $recentItemCount = array_sum(array_map(static fn(array $d): int => (int) $d['jumlah'], $recentDetails));
                        $recentItemPreview = format_order_items_preview($recentDetails);
                        $recentWaUrl = whatsapp_url(
                            $order['no_telepon'] ?? null,
                            format_order_whatsapp_message($order, $recentDetails, false)
                        );
                        $recentPayText = trim((string) ($order['metode_pembayaran'] ?? ''));
                        $recentCourierText = !empty($order['nama_mitra']) ? (string) $order['nama_mitra'] : 'Ambil Langsung';
                        $recentMetaLine = $recentPayText !== '' ? ($recentPayText . ' · ' . $recentCourierText) : $recentCourierText;
                        $recentWaitBadge = order_wait_badge_html($order);
                    ?>
                    <tr>
                        <td><a href="<?= e($orderHref) ?>" class="review-store-link">#<?= $oid ?></a></td>
                        <?php if ($storeScopeId === null): ?>
                        <td><a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['toko' => (int) $order['id_toko']]))) ?>" class="review-store-link"><?= e($order['nama_toko']) ?></a></td>
                        <?php endif; ?>
                        <td><?php render_order_customer_summary($order, $recentWaUrl); ?></td>
                        <td>
                            <div>Rp <?= number_format((int) $order['total'], 0, ',', '.') ?></div>
                            <small class="text-muted"><?= e($recentMetaLine) ?></small>
                            <?php if ($recentItemPreview !== ''): ?>
                            <br><small class="order-items-preview"><?= number_format($recentItemCount) ?> item: <?= e($recentItemPreview) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="order-status-badge <?= e($meta['class']) ?>">
                                <?= e($meta['label']) ?>
                            </span>
                            <?php if ($order['status'] === 'dibatalkan' && !empty($order['alasan_batal'])): ?>
                            <div class="mt-1"><small class="order-cancel-note"><?= e($order['alasan_batal']) ?></small></div>
                            <?php endif; ?>
                            <?php if ($recentWaitBadge !== ''): ?>
                            <div class="mt-1"><?= $recentWaitBadge ?></div>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div><?= e(date('d/m/Y H:i', strtotime($order['tanggal_pesanan']))) ?></div>
                            <?php if (!empty($order['status_updated_at'])): ?>
                            <small class="text-muted">Update: <?= e(date('d/m H:i', strtotime((string) $order['status_updated_at']))) ?></small>
                            <?php endif; ?>
                        </td>
                        <td>
                            <div class="d-flex gap-1 flex-wrap align-items-center">
                                <?php if (admin_order_next_quick_action($order, true) !== null): ?>
                                <form action="<?= app_url('admin/pesanan/update_status.php') ?>" method="POST" class="d-inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= (int) $order['id_pesanan'] ?>">
                                    <input type="hidden" name="return_to" value="dashboard">
                                    <?php render_order_quick_status_button($order, true); ?>
                                </form>
                                <?php endif; ?>
                                <?php render_order_courier_quick_links($order); ?>
                                <a href="<?= e($orderHref) ?>" class="btn btn-sm btn-outline-secondary">Detail</a>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$recentOrders): ?>
                    <tr>
                        <td colspan="<?= $storeScopeId === null ? 7 : 6 ?>" class="text-center">Belum ada pesanan masuk.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Menu Terlaris</h4>
                <p>5 menu paling banyak dipesan (tidak termasuk pesanan dibatalkan)</p>
            </div>
            <div class="d-flex gap-2 flex-wrap align-items-center">
                <?php if ($menuHabisCount > 0): ?>
                <a href="<?= app_url('admin/menu/menu.php?status=habis') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <span><?= number_format($menuHabisCount) ?> menu habis</span>
                </a>
                <?php endif; ?>
                <?php if ($noPhotoMenuCount > 0): ?>
                <a href="<?= app_url('admin/menu/menu.php?foto=kosong') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                    <i class="fa-regular fa-image" aria-hidden="true"></i>
                    <span><?= number_format($noPhotoMenuCount) ?> belum ada foto</span>
                </a>
                <?php endif; ?>
                <a href="<?= app_url('admin/pesanan/export_csv.php?mode=items') ?>" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Rekap Menu CSV
                </a>
                <a href="<?= app_url('admin/menu/menu.php') ?>" class="btn btn-outline-secondary">
                    Kelola Menu
                </a>
            </div>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Peringkat</th>
                        <th>Nama Menu</th>
                        <?php if ($storeScopeId === null): ?>
                        <th>Toko</th>
                        <?php endif; ?>
                        <th>Terjual</th>
                        <th>Total Penjualan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($topMenus as $rank => $top):
                        $topMenuId = (int) ($top['id_menu'] ?? 0);
                        $topSoldOut = $top['is_available'] !== null && (int) $top['is_available'] === 0;
                    ?>
                    <tr>
                        <td>#<?= $rank + 1 ?></td>
                        <td>
                            <?php if ($topMenuId > 0): ?>
                            <a href="<?= e(app_url('admin/menu/edit_menu.php?id=' . $topMenuId)) ?>" class="review-store-link"><?= e($top['nama_menu']) ?></a>
                            <?php else: ?>
                            <?= e($top['nama_menu']) ?>
                            <?php endif; ?>
                            <?php if ($topSoldOut): ?>
                            <span class="order-status-badge order-status-dibatalkan ms-1">Habis</span>
                            <?php if ($topMenuId > 0): ?>
                            <form action="<?= app_url('admin/menu/toggle_availability.php') ?>" method="POST" class="d-inline ms-1">
                                <?= csrf_field() ?>
                                <input type="hidden" name="id" value="<?= $topMenuId ?>">
                                <input type="hidden" name="return_to" value="dashboard">
                                <button type="submit" class="btn btn-sm btn-outline-success py-0 px-2" title="Aktifkan kembali menu ini">Restok</button>
                            </form>
                            <?php endif; ?>
                            <?php endif; ?>
                        </td>
                        <?php if ($storeScopeId === null): ?>
                        <td><a href="<?= e(app_url('admin/menu/menu.php?' . http_build_query(['toko' => (int) $top['id_toko']]))) ?>" class="review-store-link"><?= e($top['nama_toko']) ?></a></td>
                        <?php endif; ?>
                        <td><span class="usage-pill"><?= number_format((int) $top['qty_sold']) ?> porsi</span></td>
                        <td>Rp <?= number_format((int) $top['revenue'], 0, ',', '.') ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$topMenus): ?>
                    <tr>
                        <td colspan="<?= $storeScopeId === null ? 5 : 4 ?>" class="text-center">Belum ada data penjualan menu.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Retensi &amp; Pelanggan Loyal</h4>
                <p>Ringkasan pelanggan berulang dan 5 pemesan teratas (non-dibatalkan)</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="<?= e(app_url('admin/pesanan/export_csv.php?mode=customers')) ?>" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Rekap Pelanggan CSV
                </a>
                <a href="<?= app_url('admin/pesanan/pesanan.php') ?>" class="btn btn-outline-secondary">
                    Lihat Pesanan
                </a>
            </div>
        </div>

        <?php
        $uniqueCustCount = (int) ($customerRetention['unique_customers'] ?? 0);
        $repeatCustCount = (int) ($customerRetention['repeat_customers'] ?? 0);
        $repeatOrdCount = (int) ($customerRetention['repeat_orders'] ?? 0);
        $totalRetOrdCount = (int) ($customerRetention['total_orders'] ?? 0);
        $repeatCustPct = $uniqueCustCount > 0 ? (int) round(($repeatCustCount / $uniqueCustCount) * 100) : 0;
        $repeatOrdPct = $totalRetOrdCount > 0 ? (int) round(($repeatOrdCount / $totalRetOrdCount) * 100) : 0;
        ?>
        <div class="order-summary-strip mb-3" aria-label="Ringkasan retensi pelanggan">
            <div class="order-summary-item">
                <span>Pelanggan Unik</span>
                <strong><?= number_format($uniqueCustCount) ?></strong>
            </div>
            <div class="order-summary-item">
                <span>Pelanggan Berulang (≥ 2×)</span>
                <strong><?= number_format($repeatCustCount) ?> (<?= $repeatCustPct ?>%)</strong>
            </div>
            <div class="order-summary-item">
                <span>Kontribusi Pesanan Berulang</span>
                <strong><?= number_format($repeatOrdCount) ?> / <?= number_format($totalRetOrdCount) ?> (<?= $repeatOrdPct ?>%)</strong>
            </div>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Pelanggan</th>
                        <th>Kontak</th>
                        <th>Pesanan</th>
                        <?php if ($storeScopeId === null): ?>
                        <th>Toko</th>
                        <?php endif; ?>
                        <th>Total Belanja</th>
                        <th>Pesanan Terakhir</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($customerRetention['customers'] as $cust):
                        $custPhone = (string) ($cust['latest_phone'] ?? '');
                        $custName = (string) ($cust['customer_name'] ?? 'Pelanggan');
                        $custFilterHref = app_url('admin/pesanan/pesanan.php?' . http_build_query(['q' => $custPhone]));
                        $custWaHref = whatsapp_url(
                            $custPhone,
                            "Halo *{$custName}*, terima kasih sudah berlangganan di " . ($storeScopeId !== null ? $storeName : 'Street Food Gegerkalong') . '!'
                        );
                    ?>
                    <tr>
                        <td>
                            <a href="<?= e($custFilterHref) ?>" class="review-store-link"><?= e($custName) ?></a>
                        </td>
                        <td>
                            <span><?= e($custPhone) ?></span>
                            <?php if ($custWaHref !== null): ?>
                            <a href="<?= e($custWaHref) ?>" target="_blank" rel="noopener" class="hero-wa-link ms-1">
                                <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> WA
                            </a>
                            <?php endif; ?>
                        </td>
                        <td><span class="usage-pill"><?= number_format((int) $cust['order_count']) ?>× pesan</span></td>
                        <?php if ($storeScopeId === null): ?>
                        <td><?= number_format((int) $cust['store_count']) ?> toko</td>
                        <?php endif; ?>
                        <td><strong>Rp <?= number_format((int) $cust['total_spent'], 0, ',', '.') ?></strong></td>
                        <td><?= e(date('d/m/Y H:i', strtotime((string) $cust['last_order_at']))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (empty($customerRetention['customers'])): ?>
                    <tr>
                        <td colspan="<?= $storeScopeId === null ? 6 : 5 ?>" class="text-center">Belum ada data pelanggan untuk dianalisis.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Performa Mitra Pengiriman</h4>
                <p>Jumlah pengantaran aktif/selesai dan estimasi rata-rata waktu selesai (non-dibatalkan)</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="<?= e(app_url('admin/pesanan/export_csv.php?mode=mitra')) ?>" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Rekap Mitra CSV
                </a>
                <?php if ($storeScopeId === null): ?>
                <a href="<?= app_url('admin/mitra/mitra.php') ?>" class="btn btn-outline-secondary">
                    Kelola Mitra
                </a>
                <?php else: ?>
                <a href="<?= app_url('admin/pesanan/pesanan.php') ?>" class="btn btn-outline-secondary">
                    Lihat Pesanan
                </a>
                <?php endif; ?>
            </div>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Mitra</th>
                        <th>Total Antar</th>
                        <th>Sedang Dikirim</th>
                        <th>Selesai</th>
                        <th>Estimasi Selesai</th>
                        <th>Total Nilai</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($mitraPerformance as $mPerf): ?>
                    <tr>
                        <td>
                            <a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['mitra' => (int) $mPerf['id_mitra']]))) ?>" class="review-store-link">
                                <?= e($mPerf['nama_mitra']) ?>
                            </a>
                        </td>
                        <td><span class="usage-pill"><?= number_format((int) $mPerf['total_deliveries']) ?> antar</span></td>
                        <td><?= number_format((int) $mPerf['active_deliveries']) ?></td>
                        <td><?= number_format((int) $mPerf['completed_deliveries']) ?></td>
                        <td><?= e(format_duration_minutes($mPerf['avg_minutes'])) ?></td>
                        <td>Rp <?= number_format((int) $mPerf['total_revenue'], 0, ',', '.') ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$mitraPerformance): ?>
                    <tr>
                        <td colspan="6" class="text-center">Belum ada pesanan yang menggunakan mitra pengiriman.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Pembayaran &amp; Saluran Pesanan (Bulan Ini)</h4>
                <p>Distribusi metode pembayaran dan pengiriman bulan berjalan (non-dibatalkan)</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a href="<?= e(app_url('admin/pesanan/export_csv.php?' . http_build_query(['mode' => 'bayar', 'dari' => $monthStartYmd, 'sampai' => $todayYmd]))) ?>" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Rekap Bayar CSV
                </a>
                <a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['dari' => $monthStartYmd, 'sampai' => $todayYmd]))) ?>" class="btn btn-outline-secondary">
                    Lihat Detail Bulan Ini
                </a>
            </div>
        </div>

        <div class="dashboard-breakdown-grid">
            <div>
                <h6 class="breakdown-subtitle">Metode Pembayaran</h6>
                <div class="table-responsive">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>Metode</th>
                                <th>Pesanan</th>
                                <th>Omzet</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($monthPaymentSummary as $payRow):
                                $payKey = (int) $payRow['id_metode'] > 0 ? (string) (int) $payRow['id_metode'] : 'none';
                                $payHref = app_url('admin/pesanan/pesanan.php?' . http_build_query(['dari' => $monthStartYmd, 'sampai' => $todayYmd, 'bayar' => $payKey]));
                            ?>
                            <tr>
                                <td><a href="<?= e($payHref) ?>" class="review-store-link"><?= e($payRow['label']) ?></a></td>
                                <td><span class="usage-pill"><?= number_format((int) $payRow['order_count']) ?> pesanan</span></td>
                                <td><strong>Rp <?= number_format((int) $payRow['revenue'], 0, ',', '.') ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$monthPaymentSummary): ?>
                            <tr>
                                <td colspan="3" class="text-center">Belum ada transaksi bulan ini.</td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div>
                <h6 class="breakdown-subtitle">Saluran Pengiriman</h6>
                <div class="table-responsive">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>Saluran</th>
                                <th>Pesanan</th>
                                <th>Omzet</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($monthChannelSummary as $chRow):
                                $chQuery = [
                                    'dari' => $monthStartYmd,
                                    'sampai' => $todayYmd,
                                    'mitra' => $chRow['channel_key'] === 'direct' ? 'direct' : 'courier',
                                ];
                                $chHref = app_url('admin/pesanan/pesanan.php?' . http_build_query($chQuery));
                            ?>
                            <tr>
                                <td><a href="<?= e($chHref) ?>" class="review-store-link"><?= e($chRow['label']) ?></a></td>
                                <td><span class="usage-pill"><?= number_format((int) $chRow['order_count']) ?> pesanan</span></td>
                                <td><strong>Rp <?= number_format((int) $chRow['revenue'], 0, ',', '.') ?></strong></td>
                            </tr>
                            <?php endforeach; ?>
                            <?php if (!$monthChannelSummary): ?>
                            <tr>
                                <td colspan="3" class="text-center">Belum ada transaksi bulan ini.</td>
                            </tr>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </section>

    <?php if ($storeScopeId === null): ?>
    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Performa Toko (Bulan Ini)</h4>
                <p>Peringkat toko berdasarkan omzet dan pesanan bulan berjalan (non-dibatalkan)</p>
            </div>
            <a href="<?= e(app_url('admin/pesanan/export_csv.php?' . http_build_query(['mode' => 'stores', 'dari' => $monthStartYmd, 'sampai' => $todayYmd]))) ?>" class="btn btn-outline-success">
                <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Rekap Toko CSV
            </a>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Peringkat</th>
                        <th>Nama Toko</th>
                        <th>Operasional</th>
                        <th>Pesanan</th>
                        <th>Selesai</th>
                        <th>Omzet</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($storePerformance as $rank => $sp):
                        $spHref = app_url('admin/pesanan/pesanan.php?' . http_build_query([
                            'toko' => (int) $sp['id_toko'],
                            'dari' => $monthStartYmd,
                            'sampai' => $todayYmd,
                        ]));
                        $spBadge = store_operational_badge(
                            $sp['jam_buka'] ?? null,
                            $sp['jam_tutup'] ?? null,
                            (int) ($sp['is_paused'] ?? 0) === 1
                        );
                    ?>
                    <tr>
                        <td>#<?= $rank + 1 ?></td>
                        <td>
                            <a href="<?= e($spHref) ?>" class="review-store-link"><?= e($sp['nama_toko']) ?></a>
                            <?php if (!empty($sp['rating'])): ?>
                            <a href="<?= e(app_url('admin/ulasan/ulasan.php?' . http_build_query(['toko' => (int) $sp['id_toko']]))) ?>" class="rating-badge ms-1 text-decoration-none" title="Lihat ulasan toko ini">
                                <i class="fa-solid fa-star" aria-hidden="true"></i>
                                <span><?= e(number_format((float) $sp['rating'], 1)) ?></span>
                            </a>
                            <?php endif; ?>
                        </td>
                        <td>
                            <span class="order-status-badge <?= e($spBadge['class']) ?>">
                                <?= e($spBadge['label']) ?>
                            </span>
                        </td>
                        <td><span class="usage-pill"><?= number_format((int) $sp['total_orders']) ?> pesanan</span></td>
                        <td><?= number_format((int) $sp['completed_orders']) ?></td>
                        <td><strong>Rp <?= number_format((int) $sp['total_revenue'], 0, ',', '.') ?></strong></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$storePerformance): ?>
                    <tr>
                        <td colspan="6" class="text-center">Belum ada transaksi toko bulan ini.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Jam Ramai Pesanan (30 Hari Terakhir)</h4>
                <p>6 jam tersibuk berdasarkan jumlah pesanan non-dibatalkan untuk persiapan stok &amp; antrean</p>
            </div>
            <?php if ($peakHours):
                $topHour = (int) $peakHours[0]['order_hour'];
                $topHourEnd = ($topHour + 1) % 24;
            ?>
            <span class="usage-pill">
                Puncak: <?= sprintf('%02d:00–%02d:00 WIB', $topHour, $topHourEnd) ?>
            </span>
            <?php endif; ?>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Rentang Jam</th>
                        <th>Pesanan</th>
                        <th>Omzet</th>
                        <th style="min-width:140px">Kepadatan</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($peakHours as $ph):
                        $hr = (int) $ph['order_hour'];
                        $hrNext = ($hr + 1) % 24;
                        $cnt = (int) $ph['order_count'];
                        $pct = $maxPeakOrders > 0 ? (int) round(($cnt / $maxPeakOrders) * 100) : 0;
                    ?>
                    <tr>
                        <td><strong><?= sprintf('%02d:00 – %02d:00 WIB', $hr, $hrNext) ?></strong></td>
                        <td><span class="usage-pill"><?= number_format($cnt) ?> pesanan</span></td>
                        <td>Rp <?= number_format((int) $ph['revenue'], 0, ',', '.') ?></td>
                        <td>
                            <div class="revenue-bar-track" aria-hidden="true">
                                <div class="revenue-bar-fill" style="width: <?= $pct ?>%"></div>
                            </div>
                        </td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$peakHours): ?>
                    <tr>
                        <td colspan="4" class="text-center">Belum ada pesanan dalam 30 hari terakhir.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Ulasan Terbaru</h4>
                <p>5 ulasan pelanggan terakhir<?= $storeScopeId !== null ? ' untuk toko Anda' : '' ?></p>
            </div>
            <div class="d-flex gap-2 flex-wrap align-items-center">
                <?php if ($lowReviewsCount > 0): ?>
                <a href="<?= app_url('admin/ulasan/ulasan.php?rating=low') ?>" class="usage-pill usage-pill-warn text-decoration-none">
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <span><?= number_format($lowReviewsCount) ?> perlu perhatian (≤ 3★)</span>
                </a>
                <?php endif; ?>
                <a href="<?= app_url('admin/ulasan/ulasan.php') ?>" class="btn btn-outline-secondary">
                    Lihat Semua Ulasan
                </a>
            </div>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Pengulas</th>
                        <?php if ($storeScopeId === null): ?>
                        <th>Toko</th>
                        <?php endif; ?>
                        <th>Rating</th>
                        <th>Komentar</th>
                        <th>Waktu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentReviews as $rev):
                        $revStars = max(1, min(5, (int) ($rev['rating'] ?? 5)));
                        $revComment = trim((string) ($rev['komentar'] ?? ''));
                        $revShort = mb_strlen($revComment, 'UTF-8') > 90
                            ? mb_substr($revComment, 0, 87, 'UTF-8') . '…'
                            : $revComment;
                        $revLinkArgs = [
                            'rating' => $revStars,
                            'q' => (string) ($rev['nama_pengulas'] ?? ''),
                        ];
                        if ($storeScopeId === null && !empty($rev['id_toko'])) {
                            $revLinkArgs['toko'] = (int) $rev['id_toko'];
                        }
                        $revDetailHref = app_url('admin/ulasan/ulasan.php?' . http_build_query($revLinkArgs));
                    ?>
                    <tr>
                        <td><?= e($rev['nama_pengulas']) ?></td>
                        <?php if ($storeScopeId === null): ?>
                        <td>
                            <a href="<?= e(app_url('admin/ulasan/ulasan.php?' . http_build_query(['toko' => (int) $rev['id_toko']]))) ?>" class="review-store-link">
                                <?= e($rev['nama_toko']) ?>
                            </a>
                        </td>
                        <?php endif; ?>
                        <td>
                            <a href="<?= e($revDetailHref) ?>" class="rating-badge text-decoration-none" title="Lihat ulasan ini" aria-label="Rating <?= $revStars ?> dari 5">
                                <span class="rating-stars" aria-hidden="true"><?= str_repeat('★', $revStars) . str_repeat('☆', 5 - $revStars) ?></span>
                                <span><?= $revStars ?>/5</span>
                            </a>
                        </td>
                        <td><div class="review-comment-preview"><?= e($revShort) ?></div></td>
                        <td><?= e(date('d/m/Y H:i', strtotime((string) $rev['tanggal_review']))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$recentReviews): ?>
                    <tr>
                        <td colspan="<?= $storeScopeId === null ? 5 : 4 ?>" class="text-center">Belum ada ulasan pelanggan.</td>
                    </tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>
</main>

<script src="<?= e(app_url('public/assets/js/receipt.js?v=' . asset_version())) ?>"></script>
<script>
(() => {
    let isDirty = false;
    const renderRefreshState = typeof window !== 'undefined' && typeof window.streetfoodBindAdminAutoRefresh === 'function'
        ? window.streetfoodBindAdminAutoRefresh({
            barId: 'dashboardAutoRefreshBar',
            textId: 'dashboardAutoRefreshText',
            btnId: 'toggleDashboardRefreshBtn',
            pauseKey: 'streetfood_dashboard_autorefresh_paused',
            idleLabel: 'Memperbarui ringkasan & pesanan otomatis',
            getPauseReason: () => (isDirty ? 'Auto-refresh dijeda karena perubahan jam/info toko belum disimpan' : ''),
            onResume: () => { isDirty = false; },
        })
        : () => {};

    document.querySelectorAll('.dashboard-hours-form input').forEach((field) => {
        const markDirty = () => {
            isDirty = true;
            renderRefreshState();
        };
        field.addEventListener('change', markDirty);
        field.addEventListener('input', markDirty);
    });
})();
</script>

<?php include '../app/views/layout/footer.php'; ?>
