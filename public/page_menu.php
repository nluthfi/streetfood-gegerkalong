<?php
require_once '../app/config/security.php';
start_secure_session();
require_once '../app/config/database.php';

$id_toko = isset($_GET['id_toko']) ? (int) $_GET['id_toko'] : 0;
if (!$id_toko) {
    header('Location: index.php');
    exit;
}

// Ambil data toko
$stmt = $koneksi->prepare('SELECT * FROM toko WHERE id_toko = ?');
$stmt->bind_param('i', $id_toko);
$stmt->execute();
$toko = $stmt->get_result()->fetch_assoc();
if (!$toko) {
    header('Location: index.php');
    exit;
}

$hours_label = format_operating_hours($toko['jam_buka'] ?? null, $toko['jam_tutup'] ?? null);
$is_paused = (int) ($toko['is_paused'] ?? 0) === 1;
$is_buka = is_store_open($toko['jam_buka'] ?? null, $toko['jam_tutup'] ?? null, null, $is_paused);
$closed_reason = store_closed_reason($toko['jam_buka'] ?? null, $toko['jam_tutup'] ?? null, $is_paused);

// Ambil data mitra
$mitras = [];
$stmtMitra = $koneksi->prepare(
    'SELECT m.* FROM toko_mitra tm
     JOIN mitra m ON m.id_mitra = tm.id_mitra
     WHERE tm.id_toko = ?
     ORDER BY m.nama_mitra ASC'
);
$stmtMitra->bind_param('i', $id_toko);
$stmtMitra->execute();
$r = $stmtMitra->get_result();
while ($row = $r->fetch_assoc()) {
    $mitras[] = $row;
}

// Ambil data metode bayar
$bayars = [];
$stmtBayar = $koneksi->prepare(
    'SELECT b.* FROM metode_toko mt
     JOIN bayar b ON b.id_metode = mt.id_metode
     WHERE mt.id_toko = ?
     ORDER BY b.metode_pembayaran ASC'
);
$stmtBayar->bind_param('i', $id_toko);
$stmtBayar->execute();
$r = $stmtBayar->get_result();
while ($row = $r->fetch_assoc()) {
    $bayars[] = $row;
}

// Initial filter values from query string (synced live by JS)
$search_menu = isset($_GET['search_menu']) ? trim((string) $_GET['search_menu']) : '';
$allowedRasa = fetch_rasa_keys($koneksi);
$filter_rasa = strtolower(trim((string) ($_GET['rasa'] ?? '')));
if (!in_array($filter_rasa, $allowedRasa, true)) {
    $filter_rasa = '';
}
$filter_kat = isset($_GET['kategori']) ? max(0, (int) $_GET['kategori']) : 0;
$filter_terlaris = ($_GET['terlaris'] ?? '') === '1';
$filter_tersedia = ($_GET['tersedia'] ?? '') === '1';
$allowedSort = ['terlaris', 'harga_asc', 'harga_desc', 'nama_az'];
$sort_menu = trim((string) ($_GET['sort'] ?? ''));
if (!in_array($sort_menu, $allowedSort, true)) {
    $sort_menu = '';
}

// Ambil seluruh menu toko agar pencarian, filter rasa, dan pengurutan berjalan instan
$menu_sql = "SELECT m.*, k.kategori_makanan,
        GROUP_CONCAT(DISTINCT r.nama_rasa ORDER BY r.nama_rasa SEPARATOR ',') AS rasa,
        GROUP_CONCAT(DISTINCT LOWER(TRIM(r.nama_rasa)) ORDER BY r.nama_rasa SEPARATOR ',') AS rasa_keys
    FROM menu m
    LEFT JOIN kategori k ON k.id_kategori = m.id_kategori
    LEFT JOIN menu_rasa mr ON mr.id_menu = m.id_menu
    LEFT JOIN rasa r ON r.id_rasa = mr.id_rasa
    WHERE m.id_toko = ?
    GROUP BY m.id_menu
    ORDER BY m.id_kategori ASC, m.is_available DESC, m.id_menu ASC";

$stmt_m = $koneksi->prepare($menu_sql);
$stmt_m->bind_param('i', $id_toko);
$stmt_m->execute();
$menus = $stmt_m->get_result()->fetch_all(MYSQLI_ASSOC);

$storeRasaMap = [];
foreach ($menus as $menuRow) {
    foreach (explode(',', (string) ($menuRow['rasa_keys'] ?? '')) as $rKey) {
        $rKey = trim($rKey);
        if ($rKey !== '') {
            $storeRasaMap[$rKey] = true;
        }
    }
}
$storeRasa = array_values(array_filter(
    $allowedRasa,
    static fn(string $r): bool => isset($storeRasaMap[$r]) || $r === $filter_rasa
));

// Ambil jumlah porsi terjual per menu (non-dibatalkan) untuk badge & filter Terlaris
$soldStmt = $koneksi->prepare(
    "SELECT dp.id_menu, COALESCE(SUM(dp.jumlah), 0) AS qty_sold
     FROM detail_pesanan dp
     JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
     WHERE p.id_toko = ? AND p.status <> 'dibatalkan'
     GROUP BY dp.id_menu
     HAVING qty_sold > 0
     ORDER BY qty_sold DESC, dp.id_menu ASC"
);
$soldStmt->bind_param('i', $id_toko);
$soldStmt->execute();
$soldByMenu = [];
$topBestsellerIds = [];
foreach ($soldStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $sRow) {
    $soldMenuId = (int) $sRow['id_menu'];
    $soldByMenu[$soldMenuId] = (int) $sRow['qty_sold'];
    if (count($topBestsellerIds) < 3) {
        $topBestsellerIds[$soldMenuId] = true;
    }
}

// Kelompokkan menu berdasarkan kategori
$grouped = [];
foreach ($menus as $menu) {
    $katId = (int) ($menu['id_kategori'] ?? 0);
    $katName = $menu['kategori_makanan'] ?: 'Lainnya';
    if (!isset($grouped[$katId])) {
        $grouped[$katId] = [
            'id' => $katId,
            'name' => $katName,
            'items' => [],
        ];
    }
    $grouped[$katId]['items'][] = $menu;
}

// Daftar kategori yang tampil di sticky nav
$kat_list = array_values(array_map(
    static fn(array $group): array => ['id_kategori' => $group['id'], 'kategori_makanan' => $group['name']],
    $grouped
));

// Reviews summary & list
$revSummaryStmt = $koneksi->prepare(
    'SELECT COUNT(*) AS total_reviews, ROUND(AVG(rating), 1) AS avg_rating FROM review WHERE id_toko = ?'
);
$revSummaryStmt->bind_param('i', $id_toko);
$revSummaryStmt->execute();
$revSummary = $revSummaryStmt->get_result()->fetch_assoc();
$totalReviews = (int) ($revSummary['total_reviews'] ?? 0);
$starDist = [5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
if ($totalReviews > 0) {
    $starDistStmt = $koneksi->prepare('SELECT rating, COUNT(*) AS cnt FROM review WHERE id_toko = ? GROUP BY rating');
    $starDistStmt->bind_param('i', $id_toko);
    $starDistStmt->execute();
    foreach ($starDistStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $sdRow) {
        $sdRating = (int) ($sdRow['rating'] ?? 0);
        if (isset($starDist[$sdRating])) {
            $starDist[$sdRating] = (int) $sdRow['cnt'];
        }
    }
}

$showAllReviews = ($_GET['reviews'] ?? '') === 'all';
$reviewLimit = $showAllReviews ? 500 : 100;

$reviews = [];
$stmtRev = $koneksi->prepare(
    'SELECT * FROM review
     WHERE id_toko = ?
     ORDER BY tanggal_review DESC, id_review DESC
     LIMIT ?'
);
$stmtRev->bind_param('ii', $id_toko, $reviewLimit);
$stmtRev->execute();
$r = $stmtRev->get_result();
if ($r) {
    while ($row = $r->fetch_assoc()) {
        $reviews[] = $row;
    }
}

$storeOrderStmt = $koneksi->prepare("SELECT COUNT(*) AS cnt FROM pesanan WHERE id_toko = ? AND status <> 'dibatalkan'");
$storeOrderStmt->bind_param('i', $id_toko);
$storeOrderStmt->execute();
$storeOrderCount = (int) ($storeOrderStmt->get_result()->fetch_assoc()['cnt'] ?? 0);

$reviewSuccess = ($_GET['review'] ?? '') === 'success';
$reviewErrorMessages = [
    'rate' => 'Terlalu banyak ulasan dalam waktu singkat. Silakan tunggu beberapa menit.',
    'invalid' => 'Pastikan nama, rating (1-5), dan komentar terisi dengan benar.',
];
$reviewError = $reviewErrorMessages[(string) ($_GET['review_error'] ?? '')] ?? '';
$rating_text = $toko['rating'] ? number_format((float) $toko['rating'], 1) : '–';
$totalMenuCount = count($menus);
$availableMenuCount = count(array_filter($menus, static fn(array $m): bool => (int) ($m['is_available'] ?? 1) === 1));
$metaParts = [];
if (!empty($toko['lokasi'])) {
    $metaParts[] = trim((string) $toko['lokasi']);
}
if ($hours_label !== '') {
    $metaParts[] = 'Buka ' . $hours_label;
}
if ($toko['rating']) {
    $metaParts[] = 'Rating ' . $rating_text . ($totalReviews > 0 ? ' (' . number_format($totalReviews) . ' ulasan)' : '');
}
$metaParts[] = $totalMenuCount > 0 ? number_format($availableMenuCount) . ' menu tersedia' : 'Profil & ulasan toko';
$storeMetaTitle = $toko['nama_toko'] . ' – Street Food Gegerkalong';
$storeMetaDescription = implode(' · ', $metaParts);
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= e($toko['nama_toko']) ?> – Menu</title>
    <meta name="description" content="<?= e($storeMetaDescription) ?>">
    <meta property="og:type" content="website">
    <meta property="og:title" content="<?= e($storeMetaTitle) ?>">
    <meta property="og:description" content="<?= e($storeMetaDescription) ?>">
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= asset_version() ?>">
</head>

<body>

    <!-- TOPBAR -->
    <header class="topbar">
        <a href="index.php" class="logo">
            <div class="logo-icon">🍜</div>
            <div class="logo-text">STREET FOOD<small>Gegerkalong</small></div>
        </a>
        <a href="index.php" class="back-btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> Kembali</a>
        <div class="search-box">
            <i class="fas fa-search" aria-hidden="true"></i>
            <input type="text" id="searchMenuInput" class="has-clear" placeholder="Cari menu atau deskripsi..."
                value="<?= e($search_menu) ?>" aria-label="Cari menu">
            <button type="button" id="searchMenuClear" class="search-clear<?= $search_menu !== '' ? ' show' : '' ?>"
                aria-label="Hapus pencarian menu">
                <i class="fas fa-times" aria-hidden="true"></i>
            </button>
        </div>
        <div class="topbar-right">
            <?php $sessionOrderCount = session_recent_order_count(); ?>
            <form action="cek_pesanan.php" method="GET" class="quick-order-form" role="search" aria-label="Cek pesanan cepat">
                <input type="text" name="id" inputmode="numeric" maxlength="15" pattern="\s*#?[1-9]\d*\s*" title="Masukkan ID pesanan berupa angka positif (contoh: 12 atau #12)" placeholder="#ID Pesanan" aria-label="Kode pesanan" class="quick-order-input">
                <button type="submit" class="btn-nav-link" title="Cek Status Pesanan">
                    <i class="fas fa-receipt" aria-hidden="true"></i>
                    <span>Cek Pesanan</span>
                    <?php if ($sessionOrderCount > 0): ?>
                    <span class="nav-order-badge" aria-label="<?= $sessionOrderCount ?> pesanan di sesi ini"><?= $sessionOrderCount ?></span>
                    <?php endif; ?>
                </button>
            </form>
            <?php if (!empty($_SESSION['login'])): ?>
            <a class="btn-login" href="<?= app_url('admin/dashboard.php') ?>">
                <i class="fa-solid fa-gauge" aria-hidden="true"></i>
                <span>Dashboard</span>
            </a>
            <?php endif; ?>
        </div>
    </header>

    <main class="content">
        <!-- HERO BANNER -->
        <div class="store-hero">
            <?php $heroFoto = public_asset_url($toko['foto_outlet'] ?? '', 'pict'); ?>
            <div class="hero-banner-placeholder" id="heroBannerFallback"<?= $heroFoto ? ' hidden' : '' ?>>🍜</div>
            <?php if ($heroFoto): ?>
            <img src="<?= e($heroFoto) ?>" class="hero-banner"
                alt="<?= e($toko['nama_toko']) ?>"
                onerror="this.hidden=true;document.getElementById('heroBannerFallback').hidden=false">
            <?php endif; ?>
            <div class="hero-overlay"></div>
            <div class="hero-info">
                <div class="hero-name">
                    <h1 class="hero-name-title"><?= e($toko['nama_toko']) ?></h1>
                    <?php if ($is_paused): ?>
                    <span class="status-pill status-tutup">● Tutup Sementara</span>
                    <?php elseif ($is_buka !== null): ?>
                    <span class="status-pill <?= $is_buka ? 'status-buka' : 'status-tutup' ?>">
                        <?= $is_buka ? '● Buka' : '● Tutup' ?>
                    </span>
                    <?php endif; ?>
                    <?php if ($toko['status_halal'] === 'tersertifikasi'): ?>
                    <span class="halal-tag"><i class="fas fa-leaf" aria-hidden="true"></i> Halal</span>
                    <?php endif; ?>
                    <button type="button" class="hero-fav-btn" id="storeFavBtn" aria-pressed="false" onclick="toggleStoreFavorite()">
                        <i class="fa-regular fa-heart" aria-hidden="true"></i>
                        <span>Favorit</span>
                    </button>
                    <button type="button" class="hero-fav-btn" id="shareStoreBtn" data-store-name="<?= e($toko['nama_toko']) ?>" onclick="shareStore()">
                        <i class="fas fa-share-nodes" aria-hidden="true"></i>
                        <span>Bagikan</span>
                    </button>
                </div>
                <div class="hero-meta">
                    <?php if ($toko['rating']): ?>
                    <a href="#reviewsSection" class="meta-item rating-item" style="text-decoration:none" title="Lihat ulasan pelanggan"><i class="fas fa-star" aria-hidden="true"></i> <?= e($rating_text) ?><?= $totalReviews > 0 ? ' (' . number_format($totalReviews) . ' ulasan)' : '' ?></a>
                    <?php endif; ?>
                    <?php if ($storeOrderCount > 0): ?>
                    <div class="meta-item"><i class="fas fa-bag-shopping" style="color:var(--accent)" aria-hidden="true"></i> <?= number_format($storeOrderCount) ?>× dipesan</div>
                    <?php endif; ?>
                    <?php if ($toko['lokasi']):
                        $storeMapsUrl = google_maps_search_url($toko['lokasi']);
                    ?>
                    <div class="meta-item">
                        <i class="fas fa-map-marker-alt" style="color:var(--accent2)" aria-hidden="true"></i>
                        <span><?= e($toko['lokasi']) ?></span>
                        <button type="button" id="copyStoreAddressBtn" class="btn-copy-code" data-copy-text="<?= e($toko['lokasi']) ?>">Salin</button>
                        <?php if ($storeMapsUrl !== null): ?>
                        <a href="<?= e($storeMapsUrl) ?>" target="_blank" rel="noopener" class="courier-map-link">
                            <i class="fas fa-location-dot" aria-hidden="true"></i> Maps
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php if ($hours_label !== ''): ?>
                    <div class="meta-item"><i class="fas fa-clock" style="color:var(--blue)" aria-hidden="true"></i> <?= e($hours_label) ?></div>
                    <?php endif; ?>
                    <?php
                    $storeTelHref = tel_url($toko['no_telepon'] ?? null);
                    $storeWaChatUrl = whatsapp_url(
                        $toko['no_telepon'] ?? null,
                        "Halo *{$toko['nama_toko']}*, saya ingin bertanya tentang menu di Street Food Gegerkalong."
                    );
                    if ($storeTelHref !== null || $storeWaChatUrl !== null):
                    ?>
                    <div class="meta-item">
                        <i class="fas fa-phone" style="color:var(--green)" aria-hidden="true"></i>
                        <?php if ($storeTelHref !== null): ?>
                        <a href="<?= e($storeTelHref) ?>" class="hero-tel-link"><?= e($toko['no_telepon']) ?></a>
                        <?php else: ?>
                        <span><?= e($toko['no_telepon']) ?></span>
                        <?php endif; ?>
                        <?php if ($storeWaChatUrl !== null): ?>
                        <a href="<?= e($storeWaChatUrl) ?>" target="_blank" rel="noopener" class="hero-wa-link">
                            <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat WA
                        </a>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                </div>
                <div class="hero-badges">
                    <?php foreach ($mitras as $m): ?>
                    <span class="mitra-badge">
                        <?= public_badge_icon_html($m['logo'] ?? null, 'fa-motorcycle') ?>
                        <?= e($m['nama_mitra']) ?>
                    </span>
                    <?php endforeach; ?>
                    <?php foreach ($bayars as $b): ?>
                    <span class="bayar-badge">
                        <?= public_badge_icon_html($b['logo'] ?? null, 'fa-wallet') ?>
                        <?= e($b['metode_pembayaran']) ?>
                    </span>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>

        <?php if ($closed_reason !== null): ?>
        <div class="store-closed-banner" role="status">
            <i class="fas fa-clock" aria-hidden="true"></i>
            <span><?= e($closed_reason) ?> Anda masih dapat melihat daftar menu.</span>
        </div>
        <?php elseif ($totalMenuCount > 0 && $availableMenuCount === 0): ?>
        <div class="store-closed-banner" role="status">
            <i class="fas fa-circle-exclamation" aria-hidden="true"></i>
            <span>Semua menu toko ini sedang habis saat ini.</span>
        </div>
        <?php endif; ?>

        <?php $storeNotice = trim((string) ($toko['catatan_toko'] ?? '')); ?>
        <?php if ($storeNotice !== ''): ?>
        <div class="store-notice-banner" role="note">
            <i class="fas fa-bullhorn" aria-hidden="true"></i>
            <span><?= e($storeNotice) ?></span>
        </div>
        <?php endif; ?>

        <!-- STICKY KATEGORI NAV -->
        <?php if ($kat_list): ?>
        <nav class="kat-nav" id="katNav" aria-label="Kategori menu">
            <button type="button" class="kat-nav-item <?= $filter_kat === 0 ? 'active' : '' ?>" data-kat="0"
                onclick="selectKategori(0)">Semua <span class="kat-cart-badge" hidden>0</span></button>
            <?php foreach ($kat_list as $k): ?>
            <button type="button" class="kat-nav-item <?= $filter_kat === (int) $k['id_kategori'] ? 'active' : '' ?>"
                data-kat="<?= (int) $k['id_kategori'] ?>"
                onclick="selectKategori(<?= (int) $k['id_kategori'] ?>)"><?= e($k['kategori_makanan']) ?> <span class="kat-cart-badge" hidden>0</span></button>
            <?php endforeach; ?>
        </nav>
        <?php endif; ?>

        <!-- MENU SECTION -->
        <div class="menu-section">
            <div class="menu-filter-bar">
                <button type="button" class="rasa-chip <?= $filter_rasa === '' ? 'active' : '' ?>"
                    data-rasa="" onclick="selectRasa('')">Semua Rasa</button>
                <?php foreach ($storeRasa as $r): ?>
                <button type="button" class="rasa-chip <?= $filter_rasa === $r ? 'active' : '' ?>"
                    data-rasa="<?= e($r) ?>" onclick="selectRasa(<?= e(json_encode($r, JSON_UNESCAPED_UNICODE)) ?>)"><?= e(ucfirst($r)) ?></button>
                <?php endforeach; ?>
                <?php if ($topBestsellerIds): ?>
                <button type="button" class="rasa-chip rasa-chip-bestseller <?= $filter_terlaris ? 'active' : '' ?>"
                    id="chipTerlaris" onclick="toggleTerlaris()">
                    <i class="fas fa-fire" aria-hidden="true"></i> Terlaris
                </button>
                <?php endif; ?>
                <?php if ($totalMenuCount > 0): ?>
                <button type="button" class="rasa-chip rasa-chip-available <?= $filter_tersedia ? 'active' : '' ?>"
                    id="chipTersedia" onclick="toggleTersedia()">
                    <i class="fas fa-check-circle" aria-hidden="true"></i> Tersedia Saja (<?= number_format($availableMenuCount) ?>)
                </button>
                <?php endif; ?>

                <select class="sort-wrap" id="menuSortSelect" aria-label="Urutkan menu" onchange="selectSort(this.value)">
                    <option value="" <?= $sort_menu === '' ? 'selected' : '' ?>>Urutkan</option>
                    <option value="terlaris" <?= $sort_menu === 'terlaris' ? 'selected' : '' ?>>Terlaris</option>
                    <option value="harga_asc" <?= $sort_menu === 'harga_asc' ? 'selected' : '' ?>>Harga Terendah</option>
                    <option value="harga_desc" <?= $sort_menu === 'harga_desc' ? 'selected' : '' ?>>Harga Tertinggi</option>
                    <option value="nama_az" <?= $sort_menu === 'nama_az' ? 'selected' : '' ?>>Nama A-Z</option>
                </select>
            </div>

            <?php if ($totalMenuCount > 0): ?>
            <div class="menu-result-meta">
                <span>Menampilkan <strong id="visibleMenuCount"><?= $totalMenuCount ?></strong> dari <?= $totalMenuCount ?> menu</span>
                <button type="button" class="btn-reset-sm" id="btnMenuQuickReset" onclick="resetMenuFilters()" hidden>
                    <i class="fas fa-rotate-left" aria-hidden="true"></i>
                    <span>Reset Filter</span>
                </button>
            </div>
            <?php endif; ?>

            <!-- MENU LIST -->
            <?php if ($totalMenuCount === 0): ?>
            <div class="empty-menu">
                <i class="fas fa-utensils" aria-hidden="true"></i>
                <h3>Belum ada menu tersedia</h3>
                <p>Toko ini belum menambahkan daftar menu.</p>
            </div>
            <?php else: ?>
            <div class="menu-list" id="menuFlatList" hidden></div>

            <div id="menuGroupedList">
                <?php
                $orderIdx = 0;
                foreach ($grouped as $group):
                    $kat_id = (int) $group['id'];
                    $kat_name = $group['name'];
                    $kat_menus = $group['items'];
                ?>
                <div class="kategori-section" id="kat-<?= $kat_id ?>" data-kat-id="<?= $kat_id ?>">
                    <div class="kategori-title">
                        <span><?= e($kat_name) ?></span>
                        <span class="kat-count" style="font-size:12px;font-weight:500;color:var(--text-muted)">(<?= count($kat_menus) ?> item)</span>
                    </div>
                    <div class="menu-list" id="kat-list-<?= $kat_id ?>">
                        <?php foreach ($kat_menus as $menu):
                            $fotoMenu = public_asset_url($menu['foto_menu'] ?? '', 'makanan');
                            $searchHaystack = mb_strtolower(trim($menu['nama_menu'] . ' ' . ($menu['deskripsi'] ?? '')), 'UTF-8');
                            $rasaItems = array_values(array_filter(array_map('trim', explode(',', (string) ($menu['rasa'] ?? '')))));
                            $isAvailable = (int) ($menu['is_available'] ?? 1) === 1;
                            $soldQty = $soldByMenu[(int) $menu['id_menu']] ?? 0;
                            $isBestseller = isset($topBestsellerIds[(int) $menu['id_menu']]);
                        ?>
                        <div class="menu-item<?= $isAvailable ? '' : ' menu-item-unavailable' ?>"
                            data-id="<?= (int) $menu['id_menu'] ?>"
                            data-nama="<?= e($menu['nama_menu']) ?>"
                            data-title="<?= e(mb_strtolower($menu['nama_menu'], 'UTF-8')) ?>"
                            data-search="<?= e($searchHaystack) ?>"
                            data-rasa="<?= e((string) ($menu['rasa_keys'] ?? '')) ?>"
                            data-kat-id="<?= $kat_id ?>"
                            data-harga="<?= (int) $menu['harga'] ?>"
                            data-foto="<?= e($fotoMenu) ?>"
                            data-available="<?= $isAvailable ? '1' : '0' ?>"
                            data-terlaris="<?= $isBestseller ? '1' : '0' ?>"
                            data-sold="<?= $soldQty ?>"
                            data-order="<?= $orderIdx++ ?>">
                            <div class="menu-item-img">
                                <?php if ($fotoMenu): ?>
                                <img src="<?= e($fotoMenu) ?>"
                                    alt="<?= e($menu['nama_menu']) ?>" loading="lazy"
                                    onerror="this.parentElement.innerHTML='<i class=\'fas fa-utensils\' aria-hidden=\'true\'></i>'">
                                <?php else: ?><i class="fas fa-utensils" aria-hidden="true"></i><?php endif; ?>
                            </div>
                            <div class="menu-item-body">
                                <h4>
                                    <?= e($menu['nama_menu']) ?>
                                    <?php if ($isBestseller): ?>
                                    <span class="menu-bestseller-badge"><i class="fas fa-fire" aria-hidden="true"></i> Terlaris</span>
                                    <?php endif; ?>
                                    <?php if ($soldQty > 0): ?>
                                    <span class="menu-sold-badge"><?= number_format($soldQty) ?> terjual</span>
                                    <?php endif; ?>
                                    <?php if (!$isAvailable): ?>
                                    <span class="menu-soldout-badge">Habis</span>
                                    <?php endif; ?>
                                </h4>
                                <?php if (!empty($menu['deskripsi'])): ?>
                                <p class="desc"><?= e(trim($menu['deskripsi'])) ?></p>
                                <?php endif; ?>
                                <div class="menu-item-footer">
                                    <span class="menu-price">Rp <?= number_format((int) $menu['harga'], 0, ',', '.') ?></span>
                                    <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap">
                                        <?php if ($rasaItems): ?>
                                        <div class="menu-rasa-group">
                                            <?php foreach ($rasaItems as $rasaLabel):
                                                $rasaKey = strtolower($rasaLabel);
                                                $rasaClass = (in_array($rasaKey, $allowedRasa, true) && preg_match('/^[a-z0-9-]+$/', $rasaKey) === 1)
                                                    ? ' rasa-' . $rasaKey
                                                    : '';
                                            ?>
                                            <span class="rasa-tag<?= $rasaClass ?>"><?= e(ucfirst($rasaLabel)) ?></span>
                                            <?php endforeach; ?>
                                        </div>
                                        <?php endif; ?>
                                        <div class="qty-control" id="qty-<?= (int) $menu['id_menu'] ?>">
                                            <?php if ($isAvailable): ?>
                                            <button type="button" class="btn-add" aria-label="Tambah <?= e($menu['nama_menu']) ?>" onclick="addToCart(<?= (int) $menu['id_menu'] ?>)">
                                                <i class="fas fa-plus" aria-hidden="true"></i> Tambah
                                            </button>
                                            <?php else: ?>
                                            <span class="menu-soldout-btn" aria-label="Menu habis">Habis</span>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                        <?php endforeach; ?>
                    </div>
                </div>
                <?php endforeach; ?>
            </div>

            <div class="empty-menu" id="emptyMenu" hidden>
                <i class="fas fa-utensils" aria-hidden="true"></i>
                <h3>Menu tidak ditemukan</h3>
                <p>Coba ubah filter rasa, kategori, atau kata kunci pencarian</p>
                <button type="button" class="btn-reset-inline" onclick="resetMenuFilters()">
                    <i class="fas fa-rotate-left" aria-hidden="true"></i>
                    <span>Reset Filter</span>
                </button>
            </div>
            <?php endif; ?>
        </div>

        <!-- REVIEW FORM -->
        <div class="reviews-section" id="reviews">
            <div class="reviews-header">Tulis Ulasan</div>
            <?php if ($reviewSuccess): ?>
            <div class="review-alert" role="status">
                <i class="fas fa-check-circle" aria-hidden="true"></i>
                <span>Ulasan Anda berhasil dikirim. Terima kasih!</span>
            </div>
            <?php endif; ?>
            <?php if ($reviewError !== ''): ?>
            <div class="review-alert review-alert-error" role="alert">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                <span><?= e($reviewError) ?></span>
            </div>
            <?php endif; ?>
            <form id="reviewForm" action="submit_review.php" method="POST" class="review-form">
                <?= csrf_field() ?>
                <input type="hidden" name="id_toko" value="<?= (int) $id_toko ?>">
                <div class="filter-section">
                    <label for="nama_pengulas">Nama</label>
                    <input id="nama_pengulas" name="nama_pengulas" type="text" maxlength="100" placeholder="Nama Anda..." required>
                </div>
                <fieldset class="star-picker-fieldset">
                    <legend>Rating</legend>
                    <div class="star-picker-row">
                        <div class="star-picker" role="radiogroup" aria-label="Pilih rating bintang">
                            <?php for ($s = 5; $s >= 1; $s--): ?>
                            <input type="radio" id="star-<?= $s ?>" name="rating" value="<?= $s ?>" <?= $s === 5 ? 'required' : '' ?>>
                            <label for="star-<?= $s ?>" title="<?= $s ?> bintang" aria-label="<?= $s ?> bintang">★</label>
                            <?php endfor; ?>
                        </div>
                        <span class="star-picker-hint" id="starPickerHint">Pilih jumlah bintang</span>
                    </div>
                </fieldset>
                <div class="filter-section">
                    <label for="komentar">Komentar</label>
                    <textarea id="komentar" name="komentar" maxlength="1000" placeholder="Bagikan pengalaman Anda di toko ini..." required></textarea>
                </div>
                <button type="submit" id="reviewSubmitBtn" class="btn-checkout">Kirim Ulasan</button>
            </form>
        </div>

        <!-- REVIEWS -->
        <div class="reviews-section" id="reviewsSection">
            <div class="reviews-header">
                <span>Ulasan Pelanggan</span>
                <div class="reviews-header-actions">
                    <?php if ($totalReviews > 0): ?>
                    <span class="review-summary-pill">
                        <i class="fas fa-star" aria-hidden="true"></i>
                        <span><?= e(number_format((float) $revSummary['avg_rating'], 1)) ?> (<?= number_format($totalReviews) ?> ulasan)</span>
                    </span>
                    <?php endif; ?>
                    <a href="#reviews" class="review-write-link">
                        <i class="fas fa-pen" aria-hidden="true"></i>
                        <span>Tulis Ulasan</span>
                    </a>
                </div>
            </div>
            <?php if (empty($reviews)): ?>
            <div class="no-review"><i class="far fa-comment-dots" aria-hidden="true"
                    style="font-size:32px;opacity:.4;display:block;margin-bottom:8px"></i> Belum ada ulasan</div>
            <?php else: ?>
            <?php if ($totalReviews > 0): ?>
            <div class="review-dist-bar review-dist-public" aria-label="Distribusi rating ulasan">
                <?php for ($star = 5; $star >= 1; $star--):
                    $starCountItem = $starDist[$star];
                    $starPct = (int) round(($starCountItem / $totalReviews) * 100);
                ?>
                <button type="button" class="review-dist-item" data-star-filter="<?= $star ?>" aria-pressed="false"<?= $starCountItem === 0 ? ' disabled' : '' ?> onclick="filterReviewsByStar(<?= $star ?>)">
                    <span class="review-dist-label"><?= $star ?>★</span>
                    <span class="review-dist-track"><span class="review-dist-fill" style="width: <?= $starPct ?>%"></span></span>
                    <span class="review-dist-pct"><?= $starPct ?>% (<?= number_format($starCountItem) ?>)</span>
                </button>
                <?php endfor; ?>
            </div>
            <?php endif; ?>
            <div class="reviews-controls">
                <select id="reviewRatingFilter" class="review-filter-select" aria-label="Filter rating ulasan" onchange="applyReviewFilterAndSort()">
                    <option value="0">Semua Rating</option>
                    <option value="high">Positif (≥ 4★)</option>
                    <option value="low">Kritis (≤ 3★)</option>
                    <?php for ($star = 5; $star >= 1; $star--): ?>
                    <option value="<?= $star ?>"><?= $star ?> ★</option>
                    <?php endfor; ?>
                </select>
                <select id="reviewSortSelect" class="review-filter-select" aria-label="Urutkan ulasan" onchange="applyReviewFilterAndSort()">
                    <option value="newest">Terbaru</option>
                    <option value="rating_desc">Rating Tertinggi</option>
                    <option value="rating_asc">Rating Terendah</option>
                </select>
                <button type="button" class="btn-reset-sm" id="btnReviewQuickReset" onclick="resetReviewFilters()" hidden>
                    <i class="fas fa-rotate-left" aria-hidden="true"></i>
                    <span>Reset</span>
                </button>
            </div>
            <div id="reviewsList">
            <?php foreach ($reviews as $idx => $rv):
                $starCount = max(0, min(5, (int) ($rv['rating'] ?? 0)));
            ?>
            <div class="review-card<?= (!$showAllReviews && $idx >= 5) ? ' is-hidden-review' : '' ?>" data-rating="<?= $starCount ?>" data-order="<?= $idx ?>">
                <div class="review-top">
                    <div class="review-avatar"><?= e(mb_strtoupper(mb_substr((string) $rv['nama_pengulas'], 0, 1, 'UTF-8'), 'UTF-8')) ?></div>
                    <div>
                        <div class="review-name"><?= e($rv['nama_pengulas']) ?></div>
                        <div class="review-stars" aria-label="Rating <?= $starCount ?> dari 5">
                            <?= str_repeat('★', $starCount) ?><?= str_repeat('☆', 5 - $starCount) ?></div>
                    </div>
                    <div class="review-date"><?= e(date('d M Y', strtotime($rv['tanggal_review']))) ?></div>
                </div>
                <div class="review-text"><?= nl2br(e($rv['komentar'])) ?></div>
            </div>
            <?php endforeach; ?>
            </div>
            <div class="no-review" id="emptyFilteredReviews" hidden>
                <i class="far fa-comment-dots" aria-hidden="true" style="font-size:28px;opacity:.4;display:block;margin-bottom:8px"></i>
                <div>Tidak ada ulasan dengan rating tersebut</div>
                <button type="button" class="btn-reset-inline" style="margin-top:12px" onclick="resetReviewFilters()">
                    <i class="fas fa-rotate-left" aria-hidden="true"></i>
                    <span>Tampilkan Semua</span>
                </button>
            </div>
            <?php if (count($reviews) > 5): ?>
            <button type="button" class="btn-more-reviews" id="toggleReviewsBtn" aria-expanded="<?= $showAllReviews ? 'true' : 'false' ?>" onclick="toggleMoreReviews()"<?= $showAllReviews ? ' data-expanded="1" data-default-expanded="1"' : '' ?>>
                <?= $showAllReviews ? 'Sembunyikan ulasan' : 'Lihat ' . (count($reviews) - 5) . ' ulasan lainnya' ?>
            </button>
            <?php endif; ?>
            <?php if (!$showAllReviews && $totalReviews > count($reviews)):
                $allReviewsArgs = ['id_toko' => $id_toko, 'reviews' => 'all'];
                if ($search_menu !== '') $allReviewsArgs['search_menu'] = $search_menu;
                if ($filter_rasa !== '') $allReviewsArgs['rasa'] = $filter_rasa;
                if ($filter_kat > 0) $allReviewsArgs['kategori'] = $filter_kat;
                if ($filter_terlaris) $allReviewsArgs['terlaris'] = '1';
                if ($filter_tersedia) $allReviewsArgs['tersedia'] = '1';
                if ($sort_menu !== '') $allReviewsArgs['sort'] = $sort_menu;
            ?>
            <div class="reviews-older-note">
                Menampilkan <?= number_format(count($reviews)) ?> ulasan terbaru dari <?= number_format($totalReviews) ?> ulasan ·
                <a href="<?= e('page_menu.php?' . http_build_query($allReviewsArgs) . '#reviewsSection') ?>" id="loadAllReviewsLink">Muat semua ulasan</a>
            </div>
            <?php endif; ?>
            <?php endif; ?>
        </div>
    </main>

    <!-- FLOATING CART -->
    <div class="cart-float" id="cartFloat" role="button" tabindex="-1" aria-hidden="true" aria-label="Buka keranjang" aria-expanded="false" aria-controls="cartDrawer"
        onclick="openCart()" onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openCart();}">
        <div class="cart-float-left">
            <div class="cart-count-badge" id="cartCount">0</div>
            <div class="cart-float-label">
                Lihat Keranjang
                <small id="cartItems">0 item</small>
            </div>
        </div>
        <div class="cart-float-total" id="cartTotal">Rp 0</div>
    </div>

    <!-- CART DRAWER -->
    <div class="cart-overlay" id="cartOverlay" onclick="closeCart()"></div>
    <div class="cart-drawer" id="cartDrawer" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Keranjang belanja" inert>
        <div class="cart-drawer-handle"></div>
        <div class="cart-drawer-header">
            <h3>🛒 Keranjang</h3>
            <div class="cart-drawer-actions">
                <button type="button" class="cart-clear-btn" id="cartClearBtn" onclick="clearCart()" hidden>Kosongkan</button>
                <button type="button" class="cart-close" aria-label="Tutup keranjang" onclick="closeCart()"><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
        </div>
        <div class="cart-sync-notice" id="cartSyncNotice" role="status" hidden></div>
        <?php if ($closed_reason !== null): ?>
        <div class="cart-sync-notice" role="status"><?= e($closed_reason) ?></div>
        <?php endif; ?>
        <div class="cart-items" id="cartItemsList"></div>
        <div class="cart-footer">
            <div class="cart-summary">
                <span>Total Pesanan</span>
                <span class="total" id="cartTotalDrawer">Rp 0</span>
            </div>
            <button class="btn-checkout" id="checkoutButton" type="button" onclick="goCheckout()"<?= $closed_reason !== null ? ' disabled' : '' ?>>
                <i class="fas fa-receipt" aria-hidden="true"></i> <?= $closed_reason !== null ? 'Toko Sedang Tutup' : 'Checkout' ?>
            </button>
        </div>
    </div>

    <script src="assets/js/receipt.js?v=<?= asset_version() ?>"></script>
    <script>
    const STORE_ID = <?= (int) $id_toko ?>;
    const STORE_CAN_ORDER = <?= $closed_reason === null ? 'true' : 'false' ?>;
    const menuState = {
        search: <?= json_encode($search_menu, JSON_UNESCAPED_UNICODE) ?>,
        rasa: <?= json_encode($filter_rasa, JSON_UNESCAPED_UNICODE) ?>,
        kat: <?= (int) $filter_kat ?>,
        terlaris: <?= $filter_terlaris ? 'true' : 'false' ?>,
        tersedia: <?= $filter_tersedia ? 'true' : 'false' ?>,
        sort: <?= json_encode($sort_menu, JSON_UNESCAPED_UNICODE) ?>,
    };

    const FAV_STORES_KEY = (typeof window !== 'undefined' && window.streetfoodFavoriteStoresKey) || 'streetfood_favorite_stores';
    const loadFavoriteStores = () =>
        typeof window.streetfoodReadFavoriteStores === 'function' ? window.streetfoodReadFavoriteStores() : new Set();

    function syncStoreFavoriteBtn() {
        const btn = document.getElementById('storeFavBtn');
        if (!btn) return;
        const isFav = loadFavoriteStores().has(String(STORE_ID));
        btn.classList.toggle('active', isFav);
        btn.setAttribute('aria-pressed', isFav ? 'true' : 'false');
        const icon = btn.querySelector('i');
        if (icon) icon.className = isFav ? 'fa-solid fa-heart' : 'fa-regular fa-heart';
    }

    function toggleStoreFavorite() {
        const favs = loadFavoriteStores();
        const key = String(STORE_ID);
        if (favs.has(key)) favs.delete(key);
        else favs.add(key);
        if (typeof window.streetfoodWriteFavoriteStores === 'function') {
            window.streetfoodWriteFavoriteStores(favs);
        }
        syncStoreFavoriteBtn();
    }

    let shareLabelOrig = '';
    let shareResetTimer = null;
    async function shareStore() {
        const btn = document.getElementById('shareStoreBtn');
        const url = window.location.origin + window.location.pathname + '?id_toko=' + STORE_ID;
        const title = (btn && btn.dataset && btn.dataset.storeName) || document.title || 'Street Food Gegerkalong';
        let copied = false;
        if (navigator.share) {
            try {
                await navigator.share({ title, url });
                return;
            } catch (err) {
                if (err && err.name === 'AbortError') return;
            }
        }
        try {
            if (typeof window.streetfoodCopyText === 'function') {
                copied = await window.streetfoodCopyText(url);
            }
        } catch (_) {}
        if (copied && btn) {
            const label = btn.querySelector('span');
            if (label) {
                if (!shareResetTimer) shareLabelOrig = label.textContent;
                else clearTimeout(shareResetTimer);
                label.textContent = 'Tersalin!';
                shareResetTimer = setTimeout(() => {
                    label.textContent = shareLabelOrig;
                    shareResetTimer = null;
                }, 1600);
            }
        }
    }

    const CART_KEY = 'streetfood_cart_toko_' + STORE_ID;
    function loadCartFromStorage() {
        const next = {};
        try {
            const parsed = JSON.parse(localStorage.getItem(CART_KEY) || '{}');
            if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                Object.entries(parsed).forEach(([id, item]) => {
                    const qty = parseInt(item?.qty, 10);
                    const harga = parseInt(item?.harga, 10);
                    if (/^\d+$/.test(id) && item && qty > 0 && Number.isFinite(harga) && harga >= 0) {
                        next[id] = {
                            nama: String(item.nama || ''),
                            harga,
                            foto: String(item.foto || ''),
                            qty: Math.min(qty, 99)
                        };
                    }
                });
            }
        } catch (_) {}
        return next;
    }
    let cart = loadCartFromStorage();

    function fmt(n) {
        return 'Rp ' + n.toLocaleString('id-ID');
    }

    function cartTotal() {
        return Object.values(cart).reduce((s, i) => s + i.harga * i.qty, 0);
    }

    function cartCount() {
        return Object.values(cart).reduce((s, i) => s + i.qty, 0);
    }

    function updateCartFloat() {
        const count = cartCount();
        const total = cartTotal();
        document.getElementById('cartCount').textContent = count;
        document.getElementById('cartItems').textContent = count + ' item';
        document.getElementById('cartTotal').textContent = fmt(total);
        document.getElementById('cartTotalDrawer').textContent = fmt(total);
        const clearBtn = document.getElementById('cartClearBtn');
        if (clearBtn) clearBtn.hidden = count === 0;
        const checkoutBtn = document.getElementById('checkoutButton');
        if (checkoutBtn) {
            checkoutBtn.disabled = count === 0 || !STORE_CAN_ORDER;
            if (STORE_CAN_ORDER) {
                checkoutBtn.innerHTML = '<i class="fas fa-receipt" aria-hidden="true"></i> ' + (count > 0 ? 'Checkout · ' + fmt(total) : 'Checkout');
            }
        }
        const el = document.getElementById('cartFloat');
        el.classList.toggle('visible', count > 0);
        el.tabIndex = count > 0 ? 0 : -1;
        el.setAttribute('aria-hidden', count > 0 ? 'false' : 'true');
        syncCategoryCartCounts(count);
    }

    function syncCategoryCartCounts(totalCount = cartCount()) {
        const countsByKat = {};
        menuItems.forEach(el => {
            const item = cart[el.dataset.id];
            if (item && item.qty > 0) {
                const katId = el.dataset.katId || '0';
                countsByKat[katId] = (countsByKat[katId] || 0) + item.qty;
            }
        });
        document.querySelectorAll('.kat-nav-item').forEach(btn => {
            const badge = btn.querySelector('.kat-cart-badge');
            if (!badge) return;
            const kId = btn.dataset.kat || '0';
            const qty = kId === '0' ? totalCount : (countsByKat[kId] || 0);
            badge.hidden = qty === 0;
            badge.textContent = qty > 0 ? String(qty) : '0';
        });
    }

    function escapeHtml(value) {
        return String(value).replace(/[&<>'"]/g, char => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', "'": '&#39;', '"': '&quot;'
        }[char]));
    }

    function renderQtyControl(id) {
        const el = document.querySelector('.menu-item[data-id="' + id + '"]');
        const qtyEl = document.getElementById('qty-' + id);
        if (!qtyEl || !el || el.dataset.available !== '1') return;
        const activeEl = document.activeElement;
        const inQtyEl = Boolean(activeEl && typeof activeEl.closest === 'function' && activeEl.closest('#qty-' + id));
        const restoreSelector = activeEl && activeEl.classList && activeEl.classList.contains('btn-qty-minus')
            ? '.btn-qty-minus'
            : '.btn-qty-plus';
        const item = cart[id];
        const itemLabel = escapeHtml((item && item.nama) || el.dataset.nama || 'menu');
        el.classList.toggle('in-cart', Boolean(item && item.qty > 0));
        if (!item || item.qty === 0) {
            qtyEl.innerHTML = '<button type="button" class="btn-add" aria-label="Tambah ' + itemLabel + '" onclick="addToCart(' + id +
                ')"><i class="fas fa-plus" aria-hidden="true"></i> Tambah</button>';
            if (inQtyEl && typeof qtyEl.querySelector === 'function') {
                const addBtn = qtyEl.querySelector('.btn-add');
                if (addBtn && typeof addBtn.focus === 'function') addBtn.focus();
            }
        } else {
            qtyEl.innerHTML =
                '<div style="display:flex;align-items:center;gap:6px">' +
                '<button type="button" class="btn-qty btn-qty-minus" aria-label="Kurangi jumlah ' + itemLabel + '" onclick="changeQty(' + id +
                ',-1)"><i class="fas fa-minus" aria-hidden="true" style="font-size:11px"></i></button>' +
                '<span class="qty-num">' + item.qty + '</span>' +
                '<button type="button" class="btn-qty btn-qty-plus" aria-label="Tambah jumlah ' + itemLabel + '" onclick="changeQty(' + id +
                ',1)"><i class="fas fa-plus" aria-hidden="true" style="font-size:11px"></i></button>' +
                '</div>';
            if (inQtyEl && typeof qtyEl.querySelector === 'function') {
                const nextBtn = qtyEl.querySelector(restoreSelector);
                if (nextBtn && typeof nextBtn.focus === 'function') nextBtn.focus();
            }
        }
    }

    function resetCartSyncNotice() {
        const notice = document.getElementById('cartSyncNotice');
        if (notice) notice.hidden = true;
    }

    let cartBounceTimer = null;
    function addToCart(id) {
        const el = document.querySelector('.menu-item[data-id="' + id + '"]');
        if (!el || el.dataset.available !== '1') return;
        const wasEmpty = Object.keys(cart).length === 0;
        const nama = el.dataset.nama;
        const harga = parseInt(el.dataset.harga, 10);
        const foto = el.dataset.foto;
        if (!cart[id]) {
            cart[id] = { nama, harga, foto, qty: 0 };
        }
        if (cart[id].qty < 99) {
            cart[id].qty++;
        }
        if (wasEmpty) resetCartSyncNotice();
        renderQtyControl(id);
        persistCart();
        updateCartFloat();
        renderCartDrawer();
        const btn = document.getElementById('cartFloat');
        clearTimeout(cartBounceTimer);
        btn.style.transform = 'translateX(-50%) translateY(0) scale(1.04)';
        cartBounceTimer = setTimeout(() => { btn.style.transform = ''; }, 180);
    }

    function changeQty(id, delta) {
        if (!cart[id]) return;
        cart[id].qty = Math.min(99, cart[id].qty + delta);
        if (cart[id].qty <= 0) delete cart[id];
        if (Object.keys(cart).length === 0) {
            resetCartSyncNotice();
            clearCartHash();
        }
        renderQtyControl(id);
        persistCart();
        updateCartFloat();
        renderCartDrawer();
    }

    function clearCartHash() {
        if (typeof window === 'undefined' || !window.location || window.location.hash !== '#cart') return;
        if (window.history && typeof window.history.replaceState === 'function') {
            window.history.replaceState(null, '', (window.location.pathname || '') + (window.location.search || ''));
        } else {
            window.location.hash = '';
        }
    }

    function clearCart() {
        const drawer = document.getElementById('cartDrawer');
        const activeEl = document.activeElement;
        const wasFocusedInDrawer = Boolean(
            drawer && drawer.classList.contains('show') && activeEl &&
            (activeEl.id === 'cartClearBtn' || (typeof activeEl.closest === 'function' && activeEl.closest('#cartDrawer')))
        );
        const ids = Object.keys(cart);
        cart = {};
        persistCart();
        ids.forEach(id => renderQtyControl(id));
        resetCartSyncNotice();
        clearCartHash();
        updateCartFloat();
        renderCartDrawer();
        if (wasFocusedInDrawer && typeof drawer.querySelector === 'function') {
            const closeBtn = drawer.querySelector('.cart-close');
            if (closeBtn && typeof closeBtn.focus === 'function') closeBtn.focus();
        }
    }

    function persistCart() {
        try { localStorage.setItem(CART_KEY, JSON.stringify(cart)); } catch (_) {}
    }

    function goCheckout() {
        if (!STORE_CAN_ORDER || !Object.keys(cart).length) return;
        const payload = encodeURIComponent(JSON.stringify(Object.fromEntries(
            Object.entries(cart).map(([id, item]) => [id, { qty: item.qty }])
        )));
        window.location.href = 'checkout.php?id_toko=' + STORE_ID + '&cart=' + payload;
    }

    function renderCartDrawer() {
        const list = document.getElementById('cartItemsList');
        const drawer = document.getElementById('cartDrawer');
        const drawerOpen = Boolean(drawer && drawer.classList.contains('show'));
        const activeEl = document.activeElement;
        let focusRestore = null;
        if (drawerOpen && activeEl && typeof activeEl.closest === 'function') {
            const itemEl = activeEl.closest('.cart-item[data-cart-id]');
            if (itemEl && itemEl.dataset && itemEl.dataset.cartId) {
                const selector = activeEl.classList && activeEl.classList.contains('btn-qty-minus') ? '.btn-qty-minus' : '.btn-qty-plus';
                const currentItems = typeof list.querySelectorAll === 'function'
                    ? [...list.querySelectorAll('.cart-item[data-cart-id]')]
                    : [];
                focusRestore = {
                    id: itemEl.dataset.cartId,
                    selector,
                    index: Math.max(0, currentItems.indexOf(itemEl)),
                };
            }
        }
        const items = Object.entries(cart);
        if (items.length === 0) {
            list.innerHTML =
                '<div style="text-align:center;padding:40px;color:var(--text-muted)"><i class="fas fa-shopping-cart" aria-hidden="true" style="font-size:36px;opacity:.3;display:block;margin-bottom:12px"></i><p>Keranjang masih kosong</p></div>';
            if (focusRestore && drawer && typeof drawer.querySelector === 'function') {
                const closeBtn = drawer.querySelector('.cart-close');
                if (closeBtn && typeof closeBtn.focus === 'function') closeBtn.focus();
            }
            return;
        }
        list.innerHTML = items.map(([id, item]) => {
            const safeName = escapeHtml(item.nama || 'menu');
            return '<div class="cart-item" data-cart-id="' + id + '">' +
            '<div class="cart-item-img">' +
            (item.foto
                ? '<img src="' + escapeHtml(item.foto) + '" alt="" onerror="this.parentElement.innerHTML=\'<i class=\\\'fas fa-utensils\\\' aria-hidden=\\\'true\\\'></i>\'">'
                : '<i class="fas fa-utensils" aria-hidden="true"></i>') +
            '</div>' +
            '<div class="cart-item-info">' +
            '<h5>' + safeName + '</h5>' +
            '<div class="price">' + fmt(item.harga) + '</div>' +
            '<div class="cart-item-sub">Subtotal: ' + fmt(item.harga * item.qty) + '</div>' +
            '</div>' +
            '<div class="cart-item-qty">' +
            '<button type="button" class="btn-qty btn-qty-minus" aria-label="Kurangi jumlah ' + safeName + '" onclick="changeQty(' + id +
            ',-1)"><i class="fas fa-minus" aria-hidden="true" style="font-size:11px"></i></button>' +
            '<span class="qty-num">' + item.qty + '</span>' +
            '<button type="button" class="btn-qty btn-qty-plus" aria-label="Tambah jumlah ' + safeName + '" onclick="changeQty(' + id +
            ',1)"><i class="fas fa-plus" aria-hidden="true" style="font-size:11px"></i></button>' +
            '</div>' +
            '</div>';
        }).join('');
        if (focusRestore && typeof list.querySelector === 'function') {
            let target = list.querySelector('.cart-item[data-cart-id="' + focusRestore.id + '"] ' + focusRestore.selector);
            if (!target && typeof list.querySelectorAll === 'function') {
                const remaining = [...list.querySelectorAll('.cart-item[data-cart-id]')];
                if (remaining.length > 0) {
                    const fallbackRow = remaining[Math.min(focusRestore.index, remaining.length - 1)];
                    target = (fallbackRow && typeof fallbackRow.querySelector === 'function')
                        ? (fallbackRow.querySelector(focusRestore.selector) || fallbackRow.querySelector('.btn-qty-minus, .btn-qty-plus'))
                        : null;
                }
            }
            if (!target && drawer && typeof drawer.querySelector === 'function') {
                target = drawer.querySelector('.cart-close');
            }
            if (target && typeof target.focus === 'function') target.focus();
        }
    }

    function openCart() {
        renderCartDrawer();
        document.getElementById('cartOverlay')?.classList.add('show');
        const drawer = document.getElementById('cartDrawer');
        if (drawer) drawer.inert = false;
        drawer?.classList.add('show');
        drawer?.setAttribute('aria-hidden', 'false');
        document.getElementById('cartFloat')?.setAttribute('aria-expanded', 'true');
        if (document.body) document.body.style.overflow = 'hidden';
        const closeBtn = drawer && typeof drawer.querySelector === 'function' ? drawer.querySelector('.cart-close') : null;
        if (closeBtn && typeof closeBtn.focus === 'function') closeBtn.focus();
    }

    function closeCart() {
        const drawer = document.getElementById('cartDrawer');
        const wasOpen = Boolean(drawer && drawer.classList.contains('show'));
        document.getElementById('cartOverlay')?.classList.remove('show');
        drawer?.classList.remove('show');
        drawer?.setAttribute('aria-hidden', 'true');
        if (drawer) drawer.inert = true;
        const trigger = document.getElementById('cartFloat');
        trigger?.setAttribute('aria-expanded', 'false');
        if (document.body) document.body.style.overflow = '';
        clearCartHash();
        if (wasOpen) {
            const fallback = trigger && trigger.tabIndex !== -1
                ? trigger
                : (typeof document.querySelector === 'function' ? document.querySelector('.back-btn') : null);
            if (fallback && typeof fallback.focus === 'function') fallback.focus();
        }
    }

    // Instant menu search, rasa filter, category filter, and sort
    const menuItems = [...document.querySelectorAll('.menu-item')];

    function syncMenuUrl() {
        const params = new URLSearchParams();
        params.set('id_toko', String(STORE_ID));
        const trimmedSearch = menuState.search.trim();
        if (trimmedSearch) params.set('search_menu', trimmedSearch);
        if (menuState.rasa) params.set('rasa', menuState.rasa);
        if (menuState.kat > 0) params.set('kategori', String(menuState.kat));
        if (menuState.terlaris) params.set('terlaris', '1');
        if (menuState.tersedia) params.set('tersedia', '1');
        if (menuState.sort) params.set('sort', menuState.sort);
        if (new URLSearchParams(window.location.search).get('reviews') === 'all') params.set('reviews', 'all');
        const allRevLink = document.getElementById('loadAllReviewsLink');
        if (allRevLink) {
            const revParams = new URLSearchParams(params);
            revParams.set('reviews', 'all');
            allRevLink.href = 'page_menu.php?' + revParams.toString() + '#reviewsSection';
        }
        const hash = window.location.hash && window.location.hash !== '#cart' ? window.location.hash : '';
        const newUrl = window.location.pathname + '?' + params.toString() + hash;
        window.history.replaceState(null, '', newUrl);
    }

    function applyMenuFilters(syncUrl = true) {
        const q = menuState.search.trim().toLowerCase();
        const clearBtn = document.getElementById('searchMenuClear');
        if (clearBtn) clearBtn.classList.toggle('show', q !== '');
        if (!menuItems.length) {
            if (syncUrl) syncMenuUrl();
            return;
        }
        const flatList = document.getElementById('menuFlatList');
        const groupedList = document.getElementById('menuGroupedList');
        const emptyEl = document.getElementById('emptyMenu');
        const countEl = document.getElementById('visibleMenuCount');
        const katNav = document.getElementById('katNav');

        const matching = [];
        const visibleByKat = {};

        menuItems.forEach(item => {
            const haystack = item.dataset.search || '';
            const rasaList = item.dataset.rasa ? item.dataset.rasa.split(',') : [];
            const katId = parseInt(item.dataset.katId || '0', 10);

            let ok = true;
            if (q && !haystack.includes(q)) ok = false;
            if (ok && menuState.rasa && !rasaList.includes(menuState.rasa)) ok = false;
            if (ok && menuState.terlaris && item.dataset.terlaris !== '1') ok = false;
            if (ok && menuState.tersedia && item.dataset.available !== '1') ok = false;
            if (ok && menuState.kat > 0 && katId !== menuState.kat) ok = false;

            item.hidden = !ok;
            if (ok) {
                matching.push(item);
                visibleByKat[katId] = (visibleByKat[katId] || 0) + 1;
            }
        });

        if (menuState.sort !== '') {
            const isAvail = el => (el.dataset.available === '1' ? 1 : 0);
            const numOrder = el => parseInt(el.dataset.order, 10) || 0;
            const sorted = [...matching].sort((a, b) => {
                if (menuState.sort === 'terlaris') {
                    const soldDiff = (parseInt(b.dataset.sold || '0', 10) || 0) - (parseInt(a.dataset.sold || '0', 10) || 0);
                    if (soldDiff !== 0) return soldDiff;
                    return (isAvail(b) - isAvail(a)) || (numOrder(a) - numOrder(b));
                }
                if (menuState.sort === 'harga_asc') {
                    return ((parseInt(a.dataset.harga, 10) || 0) - (parseInt(b.dataset.harga, 10) || 0))
                        || (isAvail(b) - isAvail(a))
                        || (numOrder(a) - numOrder(b));
                }
                if (menuState.sort === 'harga_desc') {
                    return ((parseInt(b.dataset.harga, 10) || 0) - (parseInt(a.dataset.harga, 10) || 0))
                        || (isAvail(b) - isAvail(a))
                        || (numOrder(a) - numOrder(b));
                }
                if (menuState.sort === 'nama_az') {
                    return (a.dataset.title || '').localeCompare(b.dataset.title || '', 'id')
                        || (isAvail(b) - isAvail(a))
                        || (numOrder(a) - numOrder(b));
                }
                return numOrder(a) - numOrder(b);
            });

            sorted.forEach(item => flatList.appendChild(item));
            groupedList.hidden = true;
            flatList.hidden = matching.length === 0;
        } else {
            const byOrder = [...menuItems].sort((a, b) =>
                parseInt(a.dataset.order, 10) - parseInt(b.dataset.order, 10)
            );
            byOrder.forEach(item => {
                const target = document.getElementById('kat-list-' + item.dataset.katId);
                if (target) target.appendChild(item);
            });

            flatList.hidden = true;
            groupedList.hidden = matching.length === 0;

            document.querySelectorAll('.kategori-section').forEach(section => {
                const katId = parseInt(section.dataset.katId || '0', 10);
                const visibleInSection = visibleByKat[katId] || 0;
                section.hidden = visibleInSection === 0;
                const countLabel = section.querySelector('.kat-count');
                if (countLabel) countLabel.textContent = '(' + visibleInSection + ' item)';
            });
        }

        if (katNav) {
            katNav.hidden = matching.length === 0 && menuState.kat === 0;
            document.querySelectorAll('.kat-nav-item').forEach(btn => {
                const kId = parseInt(btn.dataset.kat || '0', 10);
                const isActiveKat = kId === menuState.kat;
                btn.classList.toggle('active', isActiveKat);
                if (isActiveKat) btn.setAttribute('aria-current', 'true');
                else if (typeof btn.removeAttribute === 'function') btn.removeAttribute('aria-current');
                if (kId > 0) {
                    const hasMatchingWithoutKatFilter = menuItems.some(item => {
                        const haystack = item.dataset.search || '';
                        const rasaList = item.dataset.rasa ? item.dataset.rasa.split(',') : [];
                        const itemKat = parseInt(item.dataset.katId || '0', 10);
                        return itemKat === kId &&
                            (!q || haystack.includes(q)) &&
                            (!menuState.rasa || rasaList.includes(menuState.rasa)) &&
                            (!menuState.terlaris || item.dataset.terlaris === '1') &&
                            (!menuState.tersedia || item.dataset.available === '1');
                    });
                    btn.hidden = !hasMatchingWithoutKatFilter && kId !== menuState.kat;
                }
            });
        }

        document.querySelectorAll('.rasa-chip[data-rasa]').forEach(btn => {
            btn.classList.toggle('active', (btn.dataset.rasa || '') === menuState.rasa);
        });
        document.getElementById('chipTerlaris')?.classList.toggle('active', menuState.terlaris);
        document.getElementById('chipTersedia')?.classList.toggle('active', menuState.tersedia);
        document.querySelectorAll('.rasa-chip').forEach(btn => {
            btn.setAttribute('aria-pressed', btn.classList.contains('active') ? 'true' : 'false');
        });

        if (countEl) countEl.textContent = String(matching.length);
        if (emptyEl) emptyEl.hidden = matching.length > 0;
        const hasAnyFilter = Boolean(
            q !== '' || menuState.rasa !== '' || menuState.kat > 0 ||
            menuState.terlaris || menuState.tersedia || menuState.sort !== ''
        );
        const quickReset = document.getElementById('btnMenuQuickReset');
        if (quickReset) quickReset.hidden = !hasAnyFilter;

        if (syncUrl) syncMenuUrl();
    }

    function selectRasa(rasa) {
        menuState.rasa = menuState.rasa === rasa && rasa !== '' ? '' : rasa;
        applyMenuFilters();
    }

    function toggleTerlaris() {
        menuState.terlaris = !menuState.terlaris;
        applyMenuFilters();
    }

    function toggleTersedia() {
        menuState.tersedia = !menuState.tersedia;
        applyMenuFilters();
    }

    function selectKategori(katId) {
        menuState.kat = katId;
        applyMenuFilters();
        if (katId > 0 && menuState.sort === '') {
            const el = document.getElementById('kat-' + katId);
            if (el && !el.hidden) {
                el.scrollIntoView({ behavior: 'smooth', block: 'start' });
            }
        }
    }

    function selectSort(sortVal) {
        menuState.sort = sortVal;
        applyMenuFilters();
    }

    function resetMenuFilters() {
        const activeEl = document.activeElement;
        const fromEmpty = Boolean(activeEl && typeof activeEl.closest === 'function' && activeEl.closest('#emptyMenu'));
        menuState.search = '';
        menuState.rasa = '';
        menuState.kat = 0;
        menuState.terlaris = false;
        menuState.tersedia = false;
        menuState.sort = '';
        const input = document.getElementById('searchMenuInput');
        if (input) input.value = '';
        const sortSelect = document.getElementById('menuSortSelect');
        if (sortSelect) sortSelect.value = '';
        applyMenuFilters();
        if (fromEmpty && input && typeof input.focus === 'function') input.focus();
    }

    const searchInput = document.getElementById('searchMenuInput');
    const searchClear = document.getElementById('searchMenuClear');
    if (searchInput) {
        searchInput.addEventListener('input', function() {
            menuState.search = this.value;
            applyMenuFilters();
        });
        searchInput.addEventListener('keydown', function(e) {
            if (e.key === 'Escape' && this.value !== '') {
                e.preventDefault();
                this.value = '';
                menuState.search = '';
                applyMenuFilters();
            }
        });
    }
    if (searchClear) {
        searchClear.addEventListener('click', function() {
            if (searchInput) {
                searchInput.value = '';
                searchInput.focus();
            }
            menuState.search = '';
            applyMenuFilters();
        });
    }

    // Interactive star picker hint
    const ratingLabels = {
        1: '1 - Buruk',
        2: '2 - Kurang',
        3: '3 - Cukup',
        4: '4 - Bagus',
        5: '5 - Sangat bagus'
    };
    const starHint = document.getElementById('starPickerHint');
    const starRadios = [...document.querySelectorAll('.star-picker input[name="rating"]')];
    const syncStarPickerHint = () => {
        if (!starHint) return;
        const checked = starRadios.find(r => r.checked);
        starHint.textContent = checked ? (ratingLabels[checked.value] || 'Pilih jumlah bintang') : 'Pilih jumlah bintang';
    };
    starRadios.forEach(radio => {
        radio.addEventListener('change', syncStarPickerHint);
    });

    const reviewForm = document.getElementById('reviewForm');
    const reviewSubmitBtn = document.getElementById('reviewSubmitBtn');
    const reviewNameInput = document.getElementById('nama_pengulas');
    const reviewCommentInput = document.getElementById('komentar');
    const syncReviewTextValidity = (input, message) =>
        typeof window.streetfoodSyncNonBlankValidity === 'function'
            ? window.streetfoodSyncNonBlankValidity(input, message)
            : true;
    if (reviewNameInput) {
        reviewNameInput.addEventListener('input', () => syncReviewTextValidity(reviewNameInput, 'Nama pengulas tidak boleh hanya spasi.'));
        syncReviewTextValidity(reviewNameInput, 'Nama pengulas tidak boleh hanya spasi.');
    }
    if (reviewCommentInput) {
        reviewCommentInput.addEventListener('input', () => syncReviewTextValidity(reviewCommentInput, 'Komentar tidak boleh hanya spasi.'));
        syncReviewTextValidity(reviewCommentInput, 'Komentar tidak boleh hanya spasi.');
    }
    if (typeof window !== 'undefined' && typeof window.streetfoodBindSubmitGuard === 'function') {
        window.streetfoodBindSubmitGuard(reviewForm, reviewSubmitBtn, {
            pendingText: 'Mengirim...',
            beforeSubmit: () => {
                const nameOk = syncReviewTextValidity(reviewNameInput, 'Nama pengulas tidak boleh hanya spasi.');
                const commentOk = syncReviewTextValidity(reviewCommentInput, 'Komentar tidak boleh hanya spasi.');
                if (!nameOk || !commentOk) {
                    if (typeof reviewForm.reportValidity === 'function') reviewForm.reportValidity();
                    return false;
                }
                return true;
            },
        });
    }

    // Filter, sort, and expand customer reviews
    function applyReviewFilterAndSort() {
        const list = document.getElementById('reviewsList');
        if (!list) return;
        const cards = [...document.querySelectorAll('#reviewsList .review-card')];
        const ratingRaw = document.getElementById('reviewRatingFilter')?.value || '0';
        const ratingVal = /^\d+$/.test(ratingRaw) ? parseInt(ratingRaw, 10) : 0;
        const sortVal = document.getElementById('reviewSortSelect')?.value || 'newest';
        const btn = document.getElementById('toggleReviewsBtn');
        const emptyEl = document.getElementById('emptyFilteredReviews');
        const isExpanded = btn?.dataset.expanded === '1';

        const matching = [];
        cards.forEach(card => {
            const cardRating = parseInt(card.dataset.rating || '0', 10) || 0;
            let ok = true;
            if (ratingRaw === 'high') ok = cardRating >= 4;
            else if (ratingRaw === 'low') ok = cardRating > 0 && cardRating <= 3;
            else if (ratingVal > 0) ok = cardRating === ratingVal;
            card.hidden = !ok;
            card.classList.toggle('is-hidden-review', !ok);
            if (ok) matching.push(card);
        });

        matching.sort((a, b) => {
            const ra = parseInt(a.dataset.rating || '0', 10) || 0;
            const rb = parseInt(b.dataset.rating || '0', 10) || 0;
            const oa = parseInt(a.dataset.order || '0', 10) || 0;
            const ob = parseInt(b.dataset.order || '0', 10) || 0;
            if (sortVal === 'rating_desc' && rb !== ra) return rb - ra;
            if (sortVal === 'rating_asc' && ra !== rb) return ra - rb;
            return oa - ob;
        });

        matching.forEach((card, idx) => {
            list.appendChild(card);
            card.classList.toggle('is-hidden-review', !isExpanded && idx >= 5);
        });

        if (emptyEl) emptyEl.hidden = matching.length > 0;
        const reviewQuickReset = document.getElementById('btnReviewQuickReset');
        if (reviewQuickReset) reviewQuickReset.hidden = ratingRaw === '0' && sortVal === 'newest';
        document.querySelectorAll('.review-dist-item[data-star-filter]').forEach(starBtn => {
            const active = (starBtn.dataset.starFilter || '') === ratingRaw;
            starBtn.classList.toggle('active', active);
            starBtn.setAttribute('aria-pressed', active ? 'true' : 'false');
        });
        if (btn) {
            btn.hidden = matching.length <= 5;
            if (typeof btn.setAttribute === 'function') {
                btn.setAttribute('aria-expanded', isExpanded ? 'true' : 'false');
            }
            if (matching.length > 5) {
                btn.textContent = isExpanded
                    ? 'Sembunyikan ulasan'
                    : 'Lihat ' + (matching.length - 5) + ' ulasan lainnya';
            }
        }
    }

    function filterReviewsByStar(star) {
        const select = document.getElementById('reviewRatingFilter');
        if (!select) return;
        const nextVal = String(star);
        select.value = select.value === nextVal ? '0' : nextVal;
        applyReviewFilterAndSort();
    }

    function resetReviewFilters() {
        const activeEl = document.activeElement;
        const fromEmpty = Boolean(activeEl && typeof activeEl.closest === 'function' && activeEl.closest('#emptyFilteredReviews'));
        const ratingEl = document.getElementById('reviewRatingFilter');
        const sortEl = document.getElementById('reviewSortSelect');
        const btn = document.getElementById('toggleReviewsBtn');
        if (ratingEl) ratingEl.value = '0';
        if (sortEl) sortEl.value = 'newest';
        if (btn) btn.dataset.expanded = btn.dataset.defaultExpanded === '1' ? '1' : '0';
        applyReviewFilterAndSort();
        if (fromEmpty && ratingEl && typeof ratingEl.focus === 'function') ratingEl.focus();
    }

    function toggleMoreReviews() {
        const btn = document.getElementById('toggleReviewsBtn');
        if (!btn) return;
        btn.dataset.expanded = btn.dataset.expanded === '1' ? '0' : '1';
        applyReviewFilterAndSort();
    }

    function reconcileCartWithLiveMenu() {
        const liveMap = new Map();
        menuItems.forEach(el => {
            if (el.dataset.id && el.dataset.available === '1') {
                liveMap.set(el.dataset.id, {
                    nama: String(el.dataset.nama || ''),
                    harga: parseInt(el.dataset.harga || '0', 10) || 0,
                    foto: String(el.dataset.foto || '')
                });
            }
        });

        let removed = 0;
        let updated = 0;
        let hydrated = false;
        const nextCart = {};
        Object.entries(cart).forEach(([id, item]) => {
            const live = liveMap.get(id);
            if (!live) {
                removed++;
                return;
            }
            if (item.harga !== live.harga || item.nama !== live.nama) {
                updated++;
            } else if (item.foto !== live.foto) {
                hydrated = true;
            }
            nextCart[id] = { nama: live.nama, harga: live.harga, foto: live.foto, qty: item.qty };
        });

        if (removed > 0 || updated > 0 || hydrated) {
            cart = nextCart;
            persistCart();
        }
        if (removed > 0 || updated > 0) {
            const notice = document.getElementById('cartSyncNotice');
            if (notice) {
                const parts = [];
                if (updated > 0) parts.push(updated + ' menu diperbarui harga/namanya');
                if (removed > 0) parts.push(removed + ' menu sudah tidak tersedia');
                notice.textContent = 'Keranjang disinkronkan dengan data toko terbaru (' + parts.join(', ') + ').';
                notice.hidden = false;
            }
        }
        return removed > 0 || updated > 0;
    }

    if (typeof window !== 'undefined' && typeof window.streetfoodBindStorefrontShortcuts === 'function') {
        window.streetfoodBindStorefrontShortcuts({
            dialogId: 'cartDrawer',
            onEscape: closeCart,
            searchInputId: 'searchMenuInput',
        });
    }

    const reviewerInput = document.getElementById('nama_pengulas');
    if (reviewerInput && !reviewerInput.value) {
        const savedProfile = typeof window !== 'undefined' && typeof window.streetfoodReadCustomerProfile === 'function'
            ? window.streetfoodReadCustomerProfile()
            : null;
        if (savedProfile && savedProfile.nama) {
            reviewerInput.value = savedProfile.nama;
        }
    }

    if (typeof window.addEventListener === 'function') {
        const syncCartFromExternalChange = () => {
            const prevIds = Object.keys(cart);
            cart = loadCartFromStorage();
            const hadSync = reconcileCartWithLiveMenu();
            if (!hadSync) {
                resetCartSyncNotice();
                if (!Object.keys(cart).length) {
                    closeCart();
                }
            }
            new Set([...prevIds, ...Object.keys(cart)]).forEach(id => renderQtyControl(id));
            updateCartFloat();
            renderCartDrawer();
        };
        window.addEventListener('pageshow', () => {
            syncCartFromExternalChange();
            syncStoreFavoriteBtn();
            syncStarPickerHint();
            const sortSelectEl = document.getElementById('menuSortSelect');
            if (searchInput) menuState.search = searchInput.value;
            if (sortSelectEl) menuState.sort = sortSelectEl.value;
            applyMenuFilters(false);
            syncReviewTextValidity(reviewNameInput, 'Nama pengulas tidak boleh hanya spasi.');
            syncReviewTextValidity(reviewCommentInput, 'Komentar tidak boleh hanya spasi.');
            applyReviewFilterAndSort();
        });
        window.addEventListener('storage', (e) => {
            if (!e || !e.key || e.key === FAV_STORES_KEY) {
                syncStoreFavoriteBtn();
            }
            if (!e || !e.key || e.key === CART_KEY) {
                syncCartFromExternalChange();
            }
        });
    }

    syncStoreFavoriteBtn();
    syncStarPickerHint();
    applyReviewFilterAndSort();
    const cartHadSyncNotice = reconcileCartWithLiveMenu();
    updateCartFloat();
    Object.keys(cart).forEach(id => renderQtyControl(id));
    applyMenuFilters(false);
    if (typeof window !== 'undefined' && window.location && window.location.hash === '#cart') {
        if (Object.keys(cart).length > 0 || cartHadSyncNotice) {
            openCart();
        } else {
            clearCartHash();
        }
    }
    </script>
</body>

</html>
