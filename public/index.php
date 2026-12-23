<?php
require_once '../app/config/app.php';
require_once '../app/config/security.php';
start_secure_session();
require_once '../app/config/database.php';

// ambil semua data toko
$koneksi->query('SET SESSION group_concat_max_len = 1000000');
$all_toko_sql = "SELECT t.*, COALESCE((SELECT GROUP_CONCAT(CONCAT(m.nama_menu, ' ', COALESCE(m.deskripsi,'')) SEPARATOR ' ' ) FROM menu m WHERE m.id_toko = t.id_toko), '') AS menu_search_text FROM toko t ORDER BY t.id_toko ASC";
$result = $koneksi->query($all_toko_sql);
$rows = [];
$all_toko_ids = [];
while ($row = $result->fetch_assoc()) {
    $rows[] = $row;
    $all_toko_ids[] = $row['id_toko'];
}

// ambil mitra, pembayaran, harga termurah, kategori rasa, kategori menu
$mitra_map = [];
$bayar_map = [];
$harga_map = [];
$rasa_map = [];
$kategori_map = [];
$review_count_map = [];
$order_count_map = [];
if ($all_toko_ids) {
    $ids_str = implode(',', array_map('intval', $all_toko_ids));
    $r_mitra = $koneksi->query(
        "SELECT tm.id_toko, mi.id_mitra, mi.nama_mitra, mi.logo 
         FROM toko_mitra tm 
         JOIN mitra mi ON mi.id_mitra = tm.id_mitra 
         WHERE tm.id_toko IN ($ids_str)"
    );

    while ($rm = $r_mitra->fetch_assoc()) {
        $mitra_map[$rm['id_toko']][] = $rm;
    }

    // ambil metode pembayaran per toko
    $r_bayar = $koneksi->query(
        "SELECT mt.id_toko, b.id_metode, b.metode_pembayaran, b.logo 
         FROM metode_toko mt 
         JOIN bayar b ON b.id_metode = mt.id_metode 
         WHERE mt.id_toko IN ($ids_str)"
    );
         
    while ($rb = $r_bayar->fetch_assoc()) {
        $bayar_map[$rb['id_toko']][] = $rb;
    }

    // ambil harga termurah per toko (utamakan menu yang tersedia) dan ketersediaan menu
    $menu_avail_map = [];
    $r_harga = $koneksi->query(
        "SELECT id_toko,
                COALESCE(MIN(CASE WHEN is_available = 1 THEN harga END), MIN(harga)) AS min_harga,
                SUM(CASE WHEN is_available = 1 THEN 1 ELSE 0 END) AS avail_count,
                COUNT(*) AS menu_count
         FROM menu 
         WHERE id_toko IN ($ids_str) GROUP BY id_toko"
    );

    while ($rh = $r_harga->fetch_assoc()) {
        $harga_map[$rh['id_toko']] = $rh['min_harga'];
        $menu_avail_map[$rh['id_toko']] = [
            'avail' => (int) ($rh['avail_count'] ?? 0),
            'total' => (int) ($rh['menu_count'] ?? 0),
        ];
    }
    
    // ambil rasa per toko
    $r_rasa = $koneksi->query("SELECT DISTINCT
        m.id_toko,
        LOWER(TRIM(r.nama_rasa)) AS nama_rasa
        FROM menu m
        JOIN menu_rasa mr ON m.id_menu = mr.id_menu
        JOIN rasa r ON mr.id_rasa = r.id_rasa
        WHERE m.id_toko IN ($ids_str)
    ");

    while ($rr = $r_rasa->fetch_assoc()) {
        $rasa_map[$rr['id_toko']][] = $rr['nama_rasa'];
    }

    // ambil kategori menu per toko
    $r_kat = $koneksi->query(
        "SELECT DISTINCT id_toko, id_kategori
         FROM menu
         WHERE id_toko IN ($ids_str) AND id_kategori IS NOT NULL"
    );
    while ($rk = $r_kat->fetch_assoc()) {
        $kategori_map[$rk['id_toko']][] = (int) $rk['id_kategori'];
    }

    // ambil jumlah ulasan per toko
    $r_rev = $koneksi->query(
        "SELECT id_toko, COUNT(*) AS cnt
         FROM review
         WHERE id_toko IN ($ids_str)
         GROUP BY id_toko"
    );
    while ($rrv = $r_rev->fetch_assoc()) {
        $review_count_map[(int) $rrv['id_toko']] = (int) $rrv['cnt'];
    }

    // ambil jumlah pesanan non-dibatalkan per toko
    $r_ord = $koneksi->query(
        "SELECT id_toko, COUNT(*) AS cnt
         FROM pesanan
         WHERE id_toko IN ($ids_str) AND status <> 'dibatalkan'
         GROUP BY id_toko"
    );
    while ($ror = $r_ord->fetch_assoc()) {
        $order_count_map[(int) $ror['id_toko']] = (int) $ror['cnt'];
    }
}

// Data mitra, pembayaran, dan kategori buat filter
$all_mitra = $koneksi->query(
    "SELECT * FROM mitra 
    ORDER BY nama_mitra"
);
$all_bayar  = $koneksi->query("SELECT * FROM bayar ORDER BY metode_pembayaran");
$all_kategori = $koneksi->query("SELECT id_kategori, kategori_makanan FROM kategori ORDER BY kategori_makanan ASC");
$all_rasa_keys = fetch_rasa_keys($koneksi);
$homeDescription = 'Direktori ' . count($rows) . ' UMKM kuliner Street Food Gegerkalong: cek jam buka, status halal, rating, metode pembayaran, dan pesan langsung.';
?>

<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Street Food – Daftar Toko</title>
    <meta name="description" content="<?= e($homeDescription) ?>">
    <meta property="og:type" content="website">
    <meta property="og:title" content="Street Food – Daftar Toko Gegerkalong">
    <meta property="og:description" content="<?= e($homeDescription) ?>">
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
        <div class="search-box">
            <i class="fas fa-search" aria-hidden="true"></i>
            <input type="text" id="searchInput" class="has-clear" placeholder="Cari toko atau menu..." aria-label="Cari toko atau menu">
            <button type="button" id="searchClear" class="search-clear" aria-label="Hapus pencarian">
                <i class="fas fa-times" aria-hidden="true"></i>
            </button>
        </div>
        <div class="topbar-right">
            <button class="btn-filter" id="btnFilter" type="button" aria-expanded="false" aria-controls="filterPanel" onclick="openFilter()">
                <i class="fas fa-sliders-h" aria-hidden="true"></i>
                <span>Filter</span>
                <span class="filter-dot" id="filterDot" aria-hidden="true"></span>
            </button>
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
            <?php $isAdminSignedIn = !empty($_SESSION['login']); ?>
            <a class="btn-login" href="<?= app_url($isAdminSignedIn ? 'admin/dashboard.php' : 'admin/auth/login.php') ?>">
                <i class="fa-solid <?= $isAdminSignedIn ? 'fa-gauge' : 'fa-circle-user' ?>" aria-hidden="true"></i>
                <span><?= $isAdminSignedIn ? 'Dashboard' : 'Login' ?></span>
            </a>
        </div>
    </header>

    <!-- FILTER CHIPS BAR -->
    <div class="filter-chips-bar" id="filterChipsBar">
        <button type="button" class="fchip active" id="chip-all" onclick="toggleChip('all')">Semua</button>
        <button type="button" class="fchip" id="chip-buka" onclick="toggleChip('buka')"><i class="fas fa-clock" aria-hidden="true"></i>Buka
            Sekarang</button>
        <button type="button" class="fchip" id="chip-halal" onclick="toggleChip('halal')"><i class="fas fa-leaf" aria-hidden="true"></i>Halal</button>
        <button type="button" class="fchip" id="chip-rating" onclick="toggleChip('rating')"><i class="fas fa-star" aria-hidden="true"></i>Rating
            Tinggi</button>
        <button type="button" class="fchip" id="chip-favorit" onclick="toggleChip('favorit')"><i class="fas fa-heart" aria-hidden="true"></i>Favorit
            <span class="fchip-count" id="favCountBadge">0</span></button>
        <button type="button" class="fchip" id="chip-tersedia" onclick="toggleChip('tersedia')"><i class="fas fa-check-circle" aria-hidden="true"></i>Menu Tersedia</button>
        <button type="button" class="fchip" id="chip-info" onclick="toggleChip('info')"><i class="fas fa-bullhorn" aria-hidden="true"></i>Info / Promo</button>
        <?php if ($all_rasa_keys): ?>
        <div style="width:1px;background:var(--border);margin:6px 4px 16px;flex-shrink:0"></div>
        <?php foreach ($all_rasa_keys as $rKey):
            $rDomId = 'chip-rasa-' . preg_replace('/[^a-z0-9_-]/', '-', $rKey);
        ?>
        <button type="button" class="fchip" id="<?= e($rDomId) ?>" data-rasa-chip="<?= e($rKey) ?>" onclick="toggleRasaChip(<?= e(json_encode($rKey, JSON_UNESCAPED_UNICODE)) ?>)"><?= e(ucfirst($rKey)) ?></button>
        <?php endforeach; ?>
        <?php endif; ?>
    </div>

    <main>
    <!-- Informasi -->
    <div class="hero">
        <h1>🍜 Street Food Gegerkalong</h1>
        <p>Temukan berbagai pilihan kuliner street food favoritmu</p>
        <div class="hero-stats">
            <div class="hero-stat">
                <div class="num" id="statTotal"><?= count($rows) ?></div>
                <div class="lbl">Total Toko</div>
            </div>
            <div class="hero-stat">
                <div class="num" id="statBuka">–</div>
                <div class="lbl">Toko Buka</div>
            </div>
            <div class="hero-stat">
                <div class="num" id="statHalal">
                    <?= count(array_filter($rows, fn($r) => $r['status_halal'] === 'tersertifikasi')) ?></div>
                <div class="lbl">Halal Tersertifikasi</div>
            </div>
        </div>
    </div>

    <!-- CONTENT -->
    <div class="content-wrap">
        <div class="results-bar">
            <div class="results-count">Menampilkan <span id="countVisible"><?= count($rows) ?></span> dari <?= count($rows) ?> toko</div>
            <div class="results-bar-actions">
                <button type="button" class="btn-reset-sm" id="btnQuickReset" onclick="resetFilter()" hidden>
                    <i class="fas fa-rotate-left" aria-hidden="true"></i>
                    <span>Reset Filter</span>
                </button>
                <select class="sort-select" id="sortSelect" aria-label="Urutkan toko" onchange="applyFilters()">
                    <option value="">Urutkan</option>
                    <option value="buka_dulu">Buka Sekarang Dulu</option>
                    <option value="pesanan_desc">Paling Ramai Dipesan</option>
                    <option value="rating_desc">Rating Tertinggi</option>
                    <option value="ulasan_desc">Ulasan Terbanyak</option>
                    <option value="rating_asc">Rating Terendah</option>
                    <option value="nama_az">Nama A–Z</option>
                    <option value="nama_za">Nama Z–A</option>
                    <option value="harga_asc">Harga Terendah</option>
                </select>
            </div>
        </div>

        <!-- Daftar Toko -->
        <div class="stores-grid" id="storesGrid">
            <?php foreach ($rows as $idx => $row):
                $foto = public_asset_url($row['foto_outlet'] ?? '', 'pict');
                $mitras = $mitra_map[$row['id_toko']] ?? [];
                $hoursLabel = format_operating_hours($row['jam_buka'] ?? null, $row['jam_tutup'] ?? null);
                $rating = $row['rating'] ? number_format($row['rating'], 1) : null;
                $reviewCount = (int) ($review_count_map[(int) $row['id_toko']] ?? 0);
                $orderCount = (int) ($order_count_map[(int) $row['id_toko']] ?? 0);
                $min_harga = isset($harga_map[$row['id_toko']]) ? $harga_map[$row['id_toko']] : 0;
                $menuAvail = $menu_avail_map[$row['id_toko']] ?? ['avail' => 0, 'total' => 0];
            ?>

            <article class="store-card" data-id="<?= (int) $row['id_toko'] ?>"
                data-order="<?= $idx ?>"
                data-title="<?= e(mb_strtolower($row['nama_toko'], 'UTF-8')) ?>"
                data-nama="<?= e(mb_strtolower($row['nama_toko'].' '.($row['lokasi']??'').' '.($row['catatan_toko']??'').' '.($row['menu_search_text']??''), 'UTF-8')) ?>"
                data-halal="<?= e($row['status_halal']??'') ?>"
                data-jam-buka="<?= e($row['jam_buka']??'') ?>"
                data-jam-tutup="<?= e($row['jam_tutup']??'') ?>"
                data-paused="<?= (int) ($row['is_paused'] ?? 0) ?>"
                data-has-avail="<?= $menuAvail['avail'] > 0 ? '1' : '0' ?>"
                data-has-notice="<?= trim((string) ($row['catatan_toko'] ?? '')) !== '' ? '1' : '0' ?>"
                data-rating="<?= (float)$row['rating'] ?>" data-review-count="<?= $reviewCount ?>" data-orders="<?= $orderCount ?>" data-min-harga="<?= (int) $min_harga ?>"
                data-kategori-ids="<?= e(implode(',', $kategori_map[$row['id_toko']] ?? [])) ?>"
                data-mitra-ids="<?= e(implode(',', array_column($mitras,'id_mitra'))) ?>"
                data-bayar-ids="<?= e(implode(',', array_column($bayar_map[$row['id_toko']] ?? [], 'id_metode'))) ?>"
                data-rasa="<?= e(implode(',', $rasa_map[$row['id_toko']] ?? [])) ?>">
                <button type="button" class="store-fav-btn" data-fav-id="<?= (int) $row['id_toko'] ?>"
                    aria-label="Simpan <?= e($row['nama_toko']) ?> ke favorit" aria-pressed="false"
                    onclick="toggleFavoriteStore(<?= (int) $row['id_toko'] ?>)">
                    <i class="fa-regular fa-heart" aria-hidden="true"></i>
                </button>
                <a class="store-card-link" href="page_menu.php?id_toko=<?= (int) $row['id_toko'] ?>">
                
                <!-- Foto Toko -->
                <div class="card-img">
                    <?php if ($foto): ?>
                    <img src="<?= htmlspecialchars($foto) ?>" alt="<?= htmlspecialchars($row['nama_toko']) ?>"
                        loading="lazy" onerror="this.hidden=true;const fb=this.parentElement.querySelector('.card-img-fallback');if(fb)fb.hidden=false">
                    <i class="fas fa-store card-img-fallback" hidden aria-hidden="true"></i>
                    <?php else: ?>
                    <i class="fas fa-store" aria-hidden="true"></i>
                    <?php endif; ?>
                    <!-- Status jam diisi JS secara realtime -->
                    <span class="card-status" data-jam-buka="<?= htmlspecialchars($row['jam_buka']??'') ?>"
                        data-jam-tutup="<?= htmlspecialchars($row['jam_tutup']??'') ?>"
                        data-paused="<?= (int) ($row['is_paused'] ?? 0) ?>"></span>
                    <?php if ($row['status_halal'] === 'tersertifikasi'): ?>
                    <span class="halal-badge"><i class="fas fa-leaf"></i> Halal</span>
                    <?php endif; ?>
                </div>

                <!-- Informasi Toko -->
                <div class="card-body">
                    <div class="store-name">
                        <span class="store-name-text"><?= htmlspecialchars($row['nama_toko']) ?></span>
                        <?php if ($rating): ?>
                        <span class="rating"><i class="fas fa-star"></i> <?= $rating ?><?= $reviewCount > 0 ? ' <small>(' . $reviewCount . ')</small>' : '' ?></span>
                        <?php endif; ?>
                    </div>
                    <?php if ($row['lokasi']): ?>
                    <div class="card-address"><i
                            class="fas fa-map-marker-alt"></i><span><?= htmlspecialchars($row['lokasi']) ?></span></div>
                    <?php endif; ?>
                    <?php if ($hoursLabel !== ''): ?>
                    <div class="card-hours"><i class="fas fa-clock"></i><span><?= e($hoursLabel) ?></span></div>
                    <?php endif; ?>
                    <?php if ((int) $min_harga > 0 || $orderCount > 0): ?>
                    <div class="card-price">
                        <?php if ((int) $min_harga > 0): ?>
                        <span><i class="fas fa-tag" aria-hidden="true"></i> Mulai Rp <?= number_format((int) $min_harga, 0, ',', '.') ?></span>
                        <?php endif; ?>
                        <?php if ($orderCount > 0): ?>
                        <span><?= (int) $min_harga > 0 ? '· ' : '' ?><i class="fas fa-bag-shopping" aria-hidden="true"></i> <?= number_format($orderCount) ?>× dipesan</span>
                        <?php endif; ?>
                    </div>
                    <?php endif; ?>
                    <?php $storeNotice = trim((string) ($row['catatan_toko'] ?? '')); ?>
                    <?php if ($storeNotice !== ''): ?>
                    <div class="card-notice"><i class="fas fa-bullhorn" aria-hidden="true"></i><span><?= e($storeNotice) ?></span></div>
                    <?php endif; ?>
                    <?php if ($menuAvail['total'] === 0): ?>
                    <div class="card-soldout-note"><i class="fas fa-utensils" aria-hidden="true"></i><span>Belum ada menu</span></div>
                    <?php elseif ($menuAvail['avail'] === 0): ?>
                    <div class="card-soldout-note"><i class="fas fa-circle-exclamation" aria-hidden="true"></i><span>Semua menu sedang habis</span></div>
                    <?php endif; ?>
                    <?php if ($mitras): ?>
                    <div class="mitra-row">
                        <?php foreach ($mitras as $m): ?>
                        <span class="mitra-badge">
                            <?= public_badge_icon_html($m['logo'] ?? null, 'fa-motorcycle') ?>
                            <?= htmlspecialchars($m['nama_mitra']) ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    <?php $bayars = $bayar_map[$row['id_toko']] ?? []; ?>
                    <?php if ($bayars): ?>
                    <div class="mitra-row card-bayar-row">
                        <?php foreach ($bayars as $b): ?>
                        <span class="bayar-badge">
                            <?= public_badge_icon_html($b['logo'] ?? null, 'fa-wallet') ?>
                            <?= e($b['metode_pembayaran']) ?>
                        </span>
                        <?php endforeach; ?>
                    </div>
                    <?php endif; ?>
                    <div class="store-cart-pill" data-cart-store="<?= (int) $row['id_toko'] ?>" hidden></div>
                </div>
                </a>
            </article>
            <?php endforeach; ?>
        </div>

        <div class="empty-state hidden" id="emptyState">
            <i class="fas fa-store-slash" aria-hidden="true"></i>
            <h3>Tidak ada toko ditemukan</h3>
            <p>Coba ubah filter atau kata kunci pencarian</p>
            <button type="button" class="btn-reset-inline" onclick="resetFilter()">
                <i class="fas fa-rotate-left" aria-hidden="true"></i>
                <span>Reset Filter</span>
            </button>
        </div>
    </div>
    </main>

    <!-- FILTER PANEL -->
    <div class="overlay" id="overlay" onclick="closeFilter()"></div>
    <div class="filter-panel" id="filterPanel" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Filter daftar toko" inert>
        <div class="filter-header">
            <h3><i class="fas fa-sliders-h" style="margin-right:8px;color:var(--accent)" aria-hidden="true"></i>Filter</h3>
            <div class="filter-header-right">
                <button type="button" class="filter-reset" onclick="resetFilter()"><i class="fas fa-rotate-left" aria-hidden="true"></i> Reset</button>
                <button type="button" class="close-btn" aria-label="Tutup filter" onclick="closeFilter()"><i class="fas fa-times" aria-hidden="true"></i></button>
            </div>
        </div>
        <div class="filter-body">

            <!-- HARGA -->
            <div class="filter-section">
                <h4>Harga Menu (mulai dari)</h4>
                <div class="chip-group" id="hargaChips">
                    <button type="button" class="chip-opt active" data-harga="0" onclick="setHarga(this,0)">Semua</button>
                    <button type="button" class="chip-opt" data-harga="1" onclick="setHarga(this,1)">&lt; Rp 5.000</button>
                    <button type="button" class="chip-opt" data-harga="5000" onclick="setHarga(this,5000)">Rp 5.000–10.000</button>
                    <button type="button" class="chip-opt" data-harga="10000" onclick="setHarga(this,10000)">Rp 10.000–15.000</button>
                    <button type="button" class="chip-opt" data-harga="15000" onclick="setHarga(this,15000)">Rp 15.000–20.000</button>
                    <button type="button" class="chip-opt" data-harga="20000" onclick="setHarga(this,20000)">&gt; Rp 20.000</button>
                </div>
            </div>

            <!-- JAM OPERASIONAL -->
            <div class="filter-section">
                <h4>Jam Operasional</h4>
                <div class="chip-group" id="jamChips">
                    <button type="button" class="chip-opt active" data-jam="" onclick="setJam(this,'')">Semua</button>
                    <button type="button" class="chip-opt" data-jam="now" onclick="setJam(this,'now')">Buka Sekarang</button>
                    <button type="button" class="chip-opt" data-jam="07-10" onclick="setJam(this,'07-10')">07:00–10:00</button>
                    <button type="button" class="chip-opt" data-jam="10-14" onclick="setJam(this,'10-14')">10:00–14:00</button>
                    <button type="button" class="chip-opt" data-jam="14-17" onclick="setJam(this,'14-17')">14:00–17:00</button>
                    <button type="button" class="chip-opt" data-jam="17-21" onclick="setJam(this,'17-21')">17:00–21:00</button>
                    <button type="button" class="chip-opt" data-jam="21-24" onclick="setJam(this,'21-24')">21:00–24:00</button>
                </div>
            </div>

            <!-- STATUS HALAL -->
            <div class="filter-section">
                <h4>Status Halal</h4>
                <div class="chip-group" id="halalChips">
                    <button type="button" class="chip-opt active" data-halal="" onclick="setHalal(this,'')">Semua</button>
                    <button type="button" class="chip-opt" data-halal="tersertifikasi"
                        onclick="setHalal(this,'tersertifikasi')">Tersertifikasi</button>
                    <button type="button" class="chip-opt" data-halal="belum tersertifikasi"
                        onclick="setHalal(this,'belum tersertifikasi')">Belum Sertifikasi</button>
                    <button type="button" class="chip-opt" data-halal="non halal" onclick="setHalal(this,'non halal')">Non
                        Halal</button>
                </div>
            </div>

            <!-- KATEGORI MAKANAN -->
            <?php if ($all_kategori && $all_kategori->num_rows > 0): ?>
            <div class="filter-section">
                <h4>Kategori Makanan</h4>
                <div class="chip-group" id="kategoriChips">
                    <?php while ($kat = $all_kategori->fetch_assoc()): ?>
                    <button type="button" class="chip-opt cb-kategori" data-val="<?= (int) $kat['id_kategori'] ?>"
                        onclick="toggleKategori(this)"><?= e($kat['kategori_makanan']) ?></button>
                    <?php endwhile; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- KATEGORI RASA -->
            <?php if ($all_rasa_keys): ?>
            <div class="filter-section">
                <h4>Kategori Rasa</h4>
                <div class="chip-group" id="rasaChips">
                    <?php foreach ($all_rasa_keys as $rKey): ?>
                    <button type="button" class="chip-opt cb-rasa" data-val="<?= e($rKey) ?>" onclick="toggleRasaPanel(this)"><?= e(ucfirst($rKey)) ?></button>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <!-- MITRA -->
            <div class="filter-section">
                <h4>Platform Mitra</h4>
                <div class="checkbox-group">
                    <?php $all_mitra->data_seek(0); while ($m = $all_mitra->fetch_assoc()): ?>
                    <label class="checkbox-item">
                        <input type="checkbox" class="cb-mitra" value="<?= (int) $m['id_mitra'] ?>">
                        <?= e($m['nama_mitra']) ?>
                    </label>
                    <?php endwhile; ?>
                </div>
            </div>

            <!-- METODE BAYAR -->
            <div class="filter-section">
                <h4>Metode Pembayaran</h4>
                <div class="chip-group" id="bayarChips">
                    <?php $all_bayar->data_seek(0); while ($b = $all_bayar->fetch_assoc()): ?>
                    <button type="button" class="chip-opt cb-bayar" data-val="<?= (int) $b['id_metode'] ?>"
                        onclick="toggleBayar(this)"><?= e($b['metode_pembayaran']) ?></button>
                    <?php endwhile; ?>
                </div>
            </div>

        </div>
        <div class="filter-footer">
            <button type="button" class="btn-cancel" onclick="closeFilter()">Batal</button>
            <button type="button" class="btn-apply" onclick="applyFilters();closeFilter()">Terapkan</button>
        </div>
    </div>

    <script src="assets/js/receipt.js?v=<?= asset_version() ?>"></script>
    <script>
    const FAV_STORES_KEY = 'streetfood_favorite_stores';
    // simpan state filter
    const state = {
        search: '',
        harga: 0,
        jam: '',
        halal: '',
        kategori: [],
        mitra: [],
        bayar: [],
        rasa: [],
        quickBuka: false,
        quickHalal: false,
        quickRating: false,
        quickFavorit: false,
        quickTersedia: false,
        quickInfo: false,
        sort: '',
    };

    function loadFavoriteStores() {
        try {
            const parsed = JSON.parse(localStorage.getItem(FAV_STORES_KEY) || '[]');
            if (Array.isArray(parsed)) {
                return new Set(parsed.map(String).filter(id => /^\d+$/.test(id)));
            }
        } catch (_) {}
        return new Set();
    }

    let favoriteStores = loadFavoriteStores();

    function saveFavoriteStores() {
        try {
            localStorage.setItem(FAV_STORES_KEY, JSON.stringify([...favoriteStores]));
        } catch (_) {}
    }

    function syncFavoriteUI() {
        document.querySelectorAll('.store-fav-btn[data-fav-id]').forEach(btn => {
            const isFav = favoriteStores.has(String(btn.dataset.favId || ''));
            btn.classList.toggle('active', isFav);
            btn.setAttribute('aria-pressed', isFav ? 'true' : 'false');
            const icon = btn.querySelector('i');
            if (icon) {
                icon.className = isFav ? 'fa-solid fa-heart' : 'fa-regular fa-heart';
            }
        });
        const badge = document.getElementById('favCountBadge');
        if (badge) badge.textContent = String(favoriteStores.size);
    }

    function toggleFavoriteStore(id) {
        const key = String(id);
        if (!/^\d+$/.test(key)) return;
        if (favoriteStores.has(key)) favoriteStores.delete(key);
        else favoriteStores.add(key);
        saveFavoriteStores();
        syncFavoriteUI();
        if (state.quickFavorit) applyFilters();
    }

    // ambil card toko
    const allCards = () => document.querySelectorAll('.store-card');

    // REALTIME JAM BUKA/TUTUP
    function timeToMin(str) {
        if (!str) return null;
        const [h, m] = str.split(':').map(Number);
        return h * 60 + m;
    }

    function nowMin() {
        const parts = new Intl.DateTimeFormat('en-GB', {
            timeZone: 'Asia/Jakarta',
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
            hourCycle: 'h23'
        }).formatToParts(new Date());
        const h = Number(parts.find(p => p.type === 'hour').value) % 24;
        const m = Number(parts.find(p => p.type === 'minute').value);
        return h * 60 + m;
    }

    function isTokoOpen(bukaSec, tutupSec, isPaused = false) {
        if (isPaused) return false;
        if (!bukaSec || !tutupSec) return null; // unknown
        const bMins = timeToMin(bukaSec.substring(0, 5));
        const tMins = timeToMin(tutupSec.substring(0, 5));
        const now = nowMin();
        if (bMins === tMins) return true;
        if (tMins < bMins) {
            return now >= bMins || now <= tMins;
        }
        return now >= bMins && now <= tMins;
    }

    let lastOpenSignature = null;
    function updateAllStatus() {
        let bukaCount = 0;
        const openIds = [];
        document.querySelectorAll('.card-status').forEach((el, idx) => {
            const buka = el.dataset.jamBuka;
            const tutup = el.dataset.jamTutup;
            const paused = el.dataset.paused === '1';
            const open = isTokoOpen(buka, tutup, paused);
            if (paused) {
                el.textContent = '● Tutup Sementara';
                el.className = 'card-status status-tutup';
            } else if (open === null) {
                el.textContent = '';
                el.className = 'card-status';
            } else if (open) {
                el.textContent = '● Buka';
                el.className = 'card-status status-buka';
                bukaCount++;
                const card = typeof el.closest === 'function' ? el.closest('.store-card') : null;
                openIds.push((card && card.dataset && card.dataset.id) || String(idx));
            } else {
                el.textContent = '● Tutup';
                el.className = 'card-status status-tutup';
            }
        });
        const el = document.getElementById('statBuka');
        if (el) el.textContent = bukaCount;
        const openSignature = openIds.join(',');
        const stateChanged = lastOpenSignature !== null && openSignature !== lastOpenSignature;
        lastOpenSignature = openSignature;
        if (stateChanged && (state.quickBuka || state.jam === 'now' || state.sort === 'buka_dulu')) {
            applyFilters(false);
        }
    }

    // Update every 30s when tab is visible
    updateAllStatus();
    setInterval(() => {
        if (!document.hidden) updateAllStatus();
    }, 30000);
    if (typeof document.addEventListener === 'function') {
        document.addEventListener('visibilitychange', () => {
            if (!document.hidden) updateAllStatus();
        });
    }

    // fungsi filter
    const pendingPanel = { harga: 0, jam: '', halal: '' };

    function syncFilterAriaPressed() {
        document.querySelectorAll('.fchip, .chip-opt').forEach(btn => {
            btn.setAttribute('aria-pressed', btn.classList.contains('active') ? 'true' : 'false');
        });
    }

    function setHarga(btn, val) {
        document.querySelectorAll('#hargaChips .chip-opt').forEach(b => b.classList.remove('active'));
        if (btn) btn.classList.add('active');
        pendingPanel.harga = val;
        syncFilterAriaPressed();
    }

    function setJam(btn, val) {
        document.querySelectorAll('#jamChips .chip-opt').forEach(b => b.classList.remove('active'));
        if (btn) btn.classList.add('active');
        pendingPanel.jam = val;
        syncFilterAriaPressed();
    }

    function setHalal(btn, val) {
        document.querySelectorAll('#halalChips .chip-opt').forEach(b => b.classList.remove('active'));
        if (btn) btn.classList.add('active');
        pendingPanel.halal = val;
        syncFilterAriaPressed();
    }

    function toggleKategori(btn) {
        btn.classList.toggle('active');
        syncFilterAriaPressed();
    }

    function toggleBayar(btn) {
        btn.classList.toggle('active');
        syncFilterAriaPressed();
    }

    function toggleRasaPanel(btn) {
        btn.classList.toggle('active');
        syncFilterAriaPressed();
    }

    function toggleRasaChip(val) {
        // toggle quick chip
        const chipEl = [...document.querySelectorAll('.fchip[data-rasa-chip]')].find(el => el.dataset.rasaChip === val)
            || document.getElementById('chip-rasa-' + val);
        if (chipEl) chipEl.classList.toggle('active');
        // sync panel
        const panelBtn = [...document.querySelectorAll('.cb-rasa')].find(b => b.dataset.val === val);
        if (panelBtn) panelBtn.classList.toggle('active', chipEl ? chipEl.classList.contains('active') : false);
        updateAllChip();
        applyFilters();
    }

    function syncRasaChipsBar() {
        const chipsByVal = new Map(
            [...document.querySelectorAll('.fchip[data-rasa-chip]')].map(el => [el.dataset.rasaChip, el])
        );
        document.querySelectorAll('.cb-rasa').forEach(panelBtn => {
            const val = panelBtn.dataset.val || '';
            const chipEl = chipsByVal.get(val) || document.getElementById('chip-rasa-' + val);
            if (chipEl) chipEl.classList.toggle('active', panelBtn.classList.contains('active'));
        });
        updateAllChip();
    }

    function updateAllChip() {
        const anyRasa = [...document.querySelectorAll('.cb-rasa.active')].length > 0;
        const anyQuick = state.quickBuka || state.quickHalal || state.quickRating || state.quickFavorit || state.quickTersedia || state.quickInfo;
        document.getElementById('chip-all').classList.toggle('active', !anyQuick && !anyRasa);
    }

    function toggleChip(id) {
        if (id === 'all') {
            state.quickBuka = false;
            state.quickHalal = false;
            state.quickRating = false;
            state.quickFavorit = false;
            state.quickTersedia = false;
            state.quickInfo = false;
            document.getElementById('chip-all').classList.add('active');
            document.getElementById('chip-buka').classList.remove('active');
            document.getElementById('chip-halal').classList.remove('active');
            document.getElementById('chip-rating').classList.remove('active');
            document.getElementById('chip-favorit')?.classList.remove('active');
            document.getElementById('chip-tersedia')?.classList.remove('active');
            document.getElementById('chip-info')?.classList.remove('active');
            // clear rasa
            document.querySelectorAll('.cb-rasa').forEach(b => b.classList.remove('active'));
            document.querySelectorAll('.fchip[data-rasa-chip]').forEach(el => el.classList.remove('active'));
        } else if (id === 'buka') {
            state.quickBuka = !state.quickBuka;
            document.getElementById('chip-buka').classList.toggle('active', state.quickBuka);
            updateAllChip();
        } else if (id === 'halal') {
            state.quickHalal = !state.quickHalal;
            document.getElementById('chip-halal').classList.toggle('active', state.quickHalal);
            updateAllChip();
        } else if (id === 'rating') {
            state.quickRating = !state.quickRating;
            document.getElementById('chip-rating').classList.toggle('active', state.quickRating);
            updateAllChip();
        } else if (id === 'favorit') {
            state.quickFavorit = !state.quickFavorit;
            document.getElementById('chip-favorit')?.classList.toggle('active', state.quickFavorit);
            updateAllChip();
        } else if (id === 'tersedia') {
            state.quickTersedia = !state.quickTersedia;
            document.getElementById('chip-tersedia')?.classList.toggle('active', state.quickTersedia);
            updateAllChip();
        } else if (id === 'info') {
            state.quickInfo = !state.quickInfo;
            document.getElementById('chip-info')?.classList.toggle('active', state.quickInfo);
            updateAllChip();
        }
        applyFilters();
    }

    function syncStoreUrl() {
        const params = new URLSearchParams();
        if (state.search.trim()) params.set('q', state.search.trim());
        if (state.quickBuka) params.set('buka', '1');
        if (state.quickHalal) params.set('halal_quick', '1');
        if (state.quickRating) params.set('rating', '1');
        if (state.quickFavorit) params.set('fav', '1');
        if (state.quickTersedia) params.set('tersedia', '1');
        if (state.quickInfo) params.set('info', '1');
        if (state.harga > 0) params.set('harga', String(state.harga));
        if (state.jam) params.set('jam', state.jam);
        if (state.halal) params.set('halal', state.halal);
        if (state.kategori.length) params.set('kat', state.kategori.join(','));
        if (state.rasa.length) params.set('rasa', state.rasa.join(','));
        if (state.mitra.length) params.set('mitra', state.mitra.join(','));
        if (state.bayar.length) params.set('bayar', state.bayar.join(','));
        if (state.sort) params.set('sort', state.sort);

        const qs = params.toString();
        const nextUrl = window.location.pathname + (qs ? '?' + qs : '');
        window.history.replaceState(null, '', nextUrl);
    }

    function hydrateFromUrl() {
        const params = new URLSearchParams(window.location.search);

        const q = params.get('q') || '';
        const searchEl = document.getElementById('searchInput');
        if (searchEl && q) searchEl.value = q;

        const sort = params.get('sort') || '';
        const sortEl = document.getElementById('sortSelect');
        if (sortEl && [...sortEl.options].some(o => o.value === sort)) {
            sortEl.value = sort;
        }

        state.quickBuka = params.get('buka') === '1';
        state.quickHalal = params.get('halal_quick') === '1';
        state.quickRating = params.get('rating') === '1';
        state.quickFavorit = params.get('fav') === '1';
        state.quickTersedia = params.get('tersedia') === '1';
        state.quickInfo = params.get('info') === '1';
        document.getElementById('chip-buka')?.classList.toggle('active', state.quickBuka);
        document.getElementById('chip-halal')?.classList.toggle('active', state.quickHalal);
        document.getElementById('chip-rating')?.classList.toggle('active', state.quickRating);
        document.getElementById('chip-favorit')?.classList.toggle('active', state.quickFavorit);
        document.getElementById('chip-tersedia')?.classList.toggle('active', state.quickTersedia);
        document.getElementById('chip-info')?.classList.toggle('active', state.quickInfo);

        const findChipByDataset = (selector, attr, val) =>
            [...document.querySelectorAll(selector)].find(el => (el.dataset && el.dataset[attr]) === val);

        const hargaVal = parseInt(params.get('harga') || '0', 10) || 0;
        const hargaBtn = findChipByDataset('#hargaChips .chip-opt', 'harga', String(hargaVal));
        if (hargaBtn) setHarga(hargaBtn, hargaVal);

        const jamVal = params.get('jam') || '';
        const jamBtn = findChipByDataset('#jamChips .chip-opt', 'jam', jamVal);
        if (jamBtn) setJam(jamBtn, jamVal);

        const halalVal = params.get('halal') || '';
        const halalBtn = findChipByDataset('#halalChips .chip-opt', 'halal', halalVal);
        if (halalBtn) setHalal(halalBtn, halalVal);

        const katSet = new Set((params.get('kat') || '').split(',').filter(Boolean));
        document.querySelectorAll('.cb-kategori').forEach(b => {
            b.classList.toggle('active', katSet.has(b.dataset.val));
        });

        const rasaSet = new Set((params.get('rasa') || '').split(',').filter(Boolean));
        document.querySelectorAll('.cb-rasa').forEach(b => {
            b.classList.toggle('active', rasaSet.has(b.dataset.val));
        });
        syncRasaChipsBar();

        const mitraSet = new Set((params.get('mitra') || '').split(',').filter(Boolean));
        document.querySelectorAll('.cb-mitra').forEach(cb => {
            cb.checked = mitraSet.has(cb.value);
        });

        const bayarSet = new Set((params.get('bayar') || '').split(',').filter(Boolean));
        document.querySelectorAll('.cb-bayar').forEach(b => {
            b.classList.toggle('active', bayarSet.has(b.dataset.val));
        });
    }

    // ── MAIN FILTER + SORT ────────────────────────────────────────
    function applyFilters(syncUrl = true) {
        const rawSearch = document.getElementById('searchInput').value;
        state.search = rawSearch.trim().toLowerCase();
        state.sort = document.getElementById('sortSelect').value;

        state.harga = pendingPanel.harga;
        state.jam = pendingPanel.jam;
        state.halal = pendingPanel.halal;

        // collect filter selections
        state.kategori = [...document.querySelectorAll('.cb-kategori.active')].map(b => b.dataset.val);
        state.bayar = [...document.querySelectorAll('.cb-bayar.active')].map(b => b.dataset.val);
        state.mitra = [...document.querySelectorAll('.cb-mitra:checked')].map(b => b.value);
        state.rasa = [...document.querySelectorAll('.cb-rasa.active')].map(b => b.dataset.val);
        syncRasaChipsBar();

        const cards = [...allCards()];
        let visible = [];

        cards.forEach(card => {
            let show = true;
            const nama = card.dataset.nama || '';
            const halal = card.dataset.halal || '';
            const jamBuka = card.dataset.jamBuka || '';
            const jamTutup = card.dataset.jamTutup || '';
            const isPaused = card.dataset.paused === '1';
            const rating = parseFloat(card.dataset.rating) || 0;
            const minHarga = parseInt(card.dataset.minHarga, 10) || 0;
            const kategoriIds = card.dataset.kategoriIds ? card.dataset.kategoriIds.split(',').filter(Boolean) : [];
            const mitraIds = card.dataset.mitraIds ? card.dataset.mitraIds.split(',').filter(Boolean) : [];
            const bayarIds = card.dataset.bayarIds ? card.dataset.bayarIds.split(',').filter(Boolean) : [];
            const rasaList = card.dataset.rasa ? card.dataset.rasa.split(',').filter(Boolean) : [];

            // Search
            if (state.search && !nama.includes(state.search)) show = false;

            // Quick: buka sekarang
            if (show && state.quickBuka) {
                if (!isTokoOpen(jamBuka, jamTutup, isPaused)) show = false;
            }
            // Quick: halal
            if (show && state.quickHalal && halal !== 'tersertifikasi') show = false;
            // Quick: rating
            if (show && state.quickRating && rating < 4) show = false;
            // Quick: favorit
            if (show && state.quickFavorit && !favoriteStores.has(String(card.dataset.id || ''))) show = false;
            // Quick: menu tersedia
            if (show && state.quickTersedia && card.dataset.hasAvail !== '1') show = false;
            // Quick: info / promo
            if (show && state.quickInfo && card.dataset.hasNotice !== '1') show = false;

            // Panel jam filter
            if (show && state.jam) {
                if (state.jam === 'now') {
                    if (!isTokoOpen(jamBuka, jamTutup, isPaused)) show = false;
                } else {
                    const ranges = {
                        '07-10': [7 * 60, 10 * 60],
                        '10-14': [10 * 60, 14 * 60],
                        '14-17': [14 * 60, 17 * 60],
                        '17-21': [17 * 60, 21 * 60],
                        '21-24': [21 * 60, 24 * 60]
                    };
                    const r = ranges[state.jam];
                    if (r) {
                        const bMin = timeToMin(jamBuka.substring(0, 5));
                        const tMin = timeToMin(jamTutup.substring(0, 5));
                        if (bMin === null || tMin === null) {
                            show = false;
                        } else if (bMin === tMin) {
                            // 24-hour store overlaps every time window
                        } else if (tMin < bMin) {
                            // overnight store (e.g. 18:00 - 02:00) overlaps [bMin, 1440] or [0, tMin]
                            if (bMin > r[1] && tMin < r[0]) show = false;
                        } else if (tMin < r[0] || bMin > r[1]) {
                            show = false;
                        }
                    }
                }
            }

            // Panel halal
            if (show && state.halal && halal !== state.halal) show = false;

            // Panel harga
            if (show && state.harga > 0) {
                if (state.harga === 1) {
                    if (minHarga <= 0 || minHarga >= 5000) show = false;
                } else if (state.harga === 5000) {
                    if (minHarga < 5000 || minHarga >= 10000) show = false;
                } else if (state.harga === 10000) {
                    if (minHarga < 10000 || minHarga >= 15000) show = false;
                } else if (state.harga === 15000) {
                    if (minHarga < 15000 || minHarga >= 20000) show = false;
                } else if (state.harga === 20000) {
                    if (minHarga < 20000) show = false;
                }
            }

            // Kategori makanan
            if (show && state.kategori.length > 0) {
                if (!state.kategori.some(id => kategoriIds.includes(id))) show = false;
            }

            // Mitra
            if (show && state.mitra.length > 0) {
                if (!state.mitra.some(id => mitraIds.includes(id))) show = false;
            }

            // Bayar
            if (show && state.bayar.length > 0) {
                if (!state.bayar.some(id => bayarIds.includes(id))) show = false;
            }

            // Rasa
            if (show && state.rasa.length > 0) {
                if (!state.rasa.some(r => rasaList.includes(r))) show = false;
            }

            if (show) visible.push(card);
            else card.classList.add('hidden');
        });

        // Sort visible (restore original order when sort is cleared)
        const grid = document.getElementById('storesGrid');
        const numRating = el => parseFloat(el.dataset.rating) || 0;
        const numReviews = el => parseInt(el.dataset.reviewCount, 10) || 0;
        const numOrders = el => parseInt(el.dataset.orders, 10) || 0;
        const numOrder = el => parseInt(el.dataset.order, 10) || 0;
        visible.sort((a, b) => {
            if (state.sort === 'buka_dulu') {
                const oa = isTokoOpen(a.dataset.jamBuka || '', a.dataset.jamTutup || '', a.dataset.paused === '1') === true ? 1 : 0;
                const ob = isTokoOpen(b.dataset.jamBuka || '', b.dataset.jamTutup || '', b.dataset.paused === '1') === true ? 1 : 0;
                if (ob !== oa) return ob - oa;
                const aa = a.dataset.hasAvail === '0' ? 0 : 1;
                const ab = b.dataset.hasAvail === '0' ? 0 : 1;
                if (ab !== aa) return ab - aa;
                return (numRating(b) - numRating(a)) || (numReviews(b) - numReviews(a)) || (numOrder(a) - numOrder(b));
            }
            if (state.sort === 'pesanan_desc') {
                return (numOrders(b) - numOrders(a)) || (numRating(b) - numRating(a)) || (numReviews(b) - numReviews(a)) || (numOrder(a) - numOrder(b));
            }
            if (state.sort === 'ulasan_desc') {
                return (numReviews(b) - numReviews(a)) || (numRating(b) - numRating(a)) || (numOrder(a) - numOrder(b));
            }
            if (state.sort === 'rating_desc') {
                return (numRating(b) - numRating(a)) || (numReviews(b) - numReviews(a)) || (numOrder(a) - numOrder(b));
            }
            if (state.sort === 'rating_asc') {
                const ra = numRating(a);
                const rb = numRating(b);
                return ((ra > 0 ? ra : Number.MAX_SAFE_INTEGER) - (rb > 0 ? rb : Number.MAX_SAFE_INTEGER)) || (numReviews(b) - numReviews(a)) || (numOrder(a) - numOrder(b));
            }
            if (state.sort === 'nama_az') {
                return (a.dataset.title || a.dataset.nama).localeCompare(b.dataset.title || b.dataset.nama, 'id') || (numOrder(a) - numOrder(b));
            }
            if (state.sort === 'nama_za') {
                return (b.dataset.title || b.dataset.nama).localeCompare(a.dataset.title || a.dataset.nama, 'id') || (numOrder(a) - numOrder(b));
            }
            if (state.sort === 'harga_asc') {
                const pa = parseInt(a.dataset.minHarga, 10) || 0;
                const pb = parseInt(b.dataset.minHarga, 10) || 0;
                return ((pa > 0 ? pa : Number.MAX_SAFE_INTEGER) - (pb > 0 ? pb : Number.MAX_SAFE_INTEGER)) || (numOrder(a) - numOrder(b));
            }
            return numOrder(a) - numOrder(b);
        });
        visible.forEach(c => {
            c.classList.remove('hidden');
            grid.appendChild(c);
        });

        // Update count, clear button, and empty state
        document.getElementById('countVisible').textContent = visible.length;
        const empty = document.getElementById('emptyState');
        empty.classList.toggle('hidden', visible.length > 0);
        document.getElementById('searchClear')?.classList.toggle('show', rawSearch.trim() !== '');

        // Filter dot & quick reset button
        const activePanelCount =
            (state.harga > 0 ? 1 : 0) +
            (state.jam ? 1 : 0) +
            (state.halal ? 1 : 0) +
            (state.kategori.length > 0 ? 1 : 0) +
            (state.mitra.length > 0 ? 1 : 0) +
            (state.bayar.length > 0 ? 1 : 0) +
            (state.rasa.length > 0 ? 1 : 0);
        const hasPanelFilter = activePanelCount > 0;
        const hasAnyFilter = Boolean(
            state.search || state.sort || state.quickBuka || state.quickHalal || state.quickRating || state.quickFavorit || state.quickTersedia || state.quickInfo || hasPanelFilter
        );
        const filterDot = document.getElementById('filterDot');
        if (filterDot) {
            filterDot.textContent = hasPanelFilter ? String(activePanelCount) : '';
            filterDot.classList.toggle('show', hasPanelFilter);
        }
        document.getElementById('btnFilter')?.classList.toggle('active', hasPanelFilter);
        const quickReset = document.getElementById('btnQuickReset');
        if (quickReset) quickReset.hidden = !hasAnyFilter;
        syncFilterAriaPressed();

        if (syncUrl) syncStoreUrl();
    }

    function syncFilterPanelToState() {
        pendingPanel.harga = state.harga;
        pendingPanel.jam = state.jam;
        pendingPanel.halal = state.halal;
        document.querySelectorAll('#hargaChips .chip-opt').forEach(b => {
            b.classList.toggle('active', String((b.dataset && b.dataset.harga) ?? '') === String(state.harga));
        });
        document.querySelectorAll('#jamChips .chip-opt').forEach(b => {
            b.classList.toggle('active', String((b.dataset && b.dataset.jam) ?? '') === state.jam);
        });
        document.querySelectorAll('#halalChips .chip-opt').forEach(b => {
            b.classList.toggle('active', String((b.dataset && b.dataset.halal) ?? '') === state.halal);
        });
        document.querySelectorAll('.cb-kategori').forEach(b => b.classList.toggle('active', state.kategori.includes(b.dataset.val)));
        document.querySelectorAll('.cb-mitra').forEach(cb => { cb.checked = state.mitra.includes(cb.value); });
        document.querySelectorAll('.cb-bayar').forEach(b => b.classList.toggle('active', state.bayar.includes(b.dataset.val)));
        document.querySelectorAll('.cb-rasa').forEach(b => b.classList.toggle('active', state.rasa.includes(b.dataset.val)));
        syncFilterAriaPressed();
    }

    // buka/tutup panel filter
    function openFilter() {
        document.getElementById('overlay')?.classList.add('show');
        const panel = document.getElementById('filterPanel');
        if (panel) panel.inert = false;
        panel?.classList.add('show');
        panel?.setAttribute('aria-hidden', 'false');
        document.getElementById('btnFilter')?.setAttribute('aria-expanded', 'true');
        if (document.body) document.body.style.overflow = 'hidden';
        const closeBtn = panel && typeof panel.querySelector === 'function' ? panel.querySelector('.close-btn') : null;
        if (closeBtn && typeof closeBtn.focus === 'function') closeBtn.focus();
    }

    function closeFilter() {
        const panel = document.getElementById('filterPanel');
        const wasOpen = Boolean(panel && panel.classList.contains('show'));
        document.getElementById('overlay')?.classList.remove('show');
        panel?.classList.remove('show');
        panel?.setAttribute('aria-hidden', 'true');
        if (panel) panel.inert = true;
        syncFilterPanelToState();
        const btn = document.getElementById('btnFilter');
        btn?.setAttribute('aria-expanded', 'false');
        if (document.body) document.body.style.overflow = '';
        if (wasOpen && btn && typeof btn.focus === 'function') btn.focus();
    }

    function resetFilter() {
        const activeEl = document.activeElement;
        const fromEmpty = Boolean(activeEl && typeof activeEl.closest === 'function' && activeEl.closest('#emptyState'));
        clearTimeout(searchTimer);
        state.search = '';
        state.harga = 0;
        state.jam = '';
        state.halal = '';
        pendingPanel.harga = 0;
        pendingPanel.jam = '';
        pendingPanel.halal = '';
        state.kategori = [];
        state.mitra = [];
        state.bayar = [];
        state.rasa = [];
        state.quickBuka = false;
        state.quickHalal = false;
        state.quickRating = false;
        state.quickFavorit = false;
        state.quickTersedia = false;
        state.quickInfo = false;
        state.sort = '';
        const searchEl = document.getElementById('searchInput');
        if (searchEl) searchEl.value = '';
        const sortEl = document.getElementById('sortSelect');
        if (sortEl) sortEl.value = '';
        document.querySelectorAll('#hargaChips .chip-opt').forEach((b, i) => b.classList.toggle('active', i === 0));
        document.querySelectorAll('#jamChips .chip-opt').forEach((b, i) => b.classList.toggle('active', i === 0));
        document.querySelectorAll('#halalChips .chip-opt').forEach((b, i) => b.classList.toggle('active', i === 0));
        document.querySelectorAll('.cb-kategori').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.cb-mitra').forEach(b => b.checked = false);
        document.querySelectorAll('.cb-bayar').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.cb-rasa').forEach(b => b.classList.remove('active'));
        document.querySelectorAll('.fchip').forEach(b => b.classList.remove('active'));
        document.getElementById('chip-all')?.classList.add('active');
        applyFilters(true);
        if (fromEmpty && searchEl && typeof searchEl.focus === 'function') searchEl.focus();
    }

    // delay search & clear button
    let searchTimer;
    const searchInputEl = document.getElementById('searchInput');
    const searchClearEl = document.getElementById('searchClear');
    const clearSearchInput = () => {
        clearTimeout(searchTimer);
        searchInputEl.value = '';
        applyFilters(true);
    };
    searchInputEl.addEventListener('input', () => {
        searchClearEl?.classList.toggle('show', searchInputEl.value.trim() !== '');
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => applyFilters(true), 220);
    });
    searchInputEl.addEventListener('keydown', (e) => {
        if (e.key === 'Escape' && searchInputEl.value !== '') {
            e.preventDefault();
            clearSearchInput();
        }
    });
    searchClearEl?.addEventListener('click', () => {
        clearSearchInput();
        searchInputEl.focus();
    });

    function syncStoreCartBadges() {
        document.querySelectorAll('.store-cart-pill[data-cart-store]').forEach(el => {
            const storeId = el.dataset.cartStore || '';
            let totalQty = 0;
            let totalAmount = 0;
            try {
                const parsed = JSON.parse(localStorage.getItem('streetfood_cart_toko_' + storeId) || '{}');
                if (parsed && typeof parsed === 'object' && !Array.isArray(parsed)) {
                    Object.values(parsed).forEach(item => {
                        const qty = parseInt(item && item.qty, 10) || 0;
                        const harga = parseInt(item && item.harga, 10) || 0;
                        if (qty > 0) {
                            const capped = Math.min(99, qty);
                            totalQty += capped;
                            if (harga > 0) totalAmount += harga * capped;
                        }
                    });
                }
            } catch (_) {}
            el.hidden = totalQty === 0;
            el.textContent = totalQty > 0
                ? totalQty + ' item di keranjang' + (totalAmount > 0 ? ' · Rp ' + totalAmount.toLocaleString('id-ID') : '')
                : '';
        });
    }

    if (typeof window !== 'undefined' && typeof window.streetfoodBindStorefrontShortcuts === 'function') {
        window.streetfoodBindStorefrontShortcuts({
            dialogId: 'filterPanel',
            onEscape: closeFilter,
            searchInputId: 'searchInput',
        });
    }

    function syncFavoritesFromStorage() {
        favoriteStores = loadFavoriteStores();
        syncFavoriteUI();
        if (state.quickFavorit) applyFilters(false);
    }

    if (typeof window.addEventListener === 'function') {
        window.addEventListener('pageshow', () => {
            updateAllStatus();
            syncStoreCartBadges();
            syncFavoritesFromStorage();
            const restoredSearch = searchInputEl ? searchInputEl.value.trim().toLowerCase() : '';
            const sortSelectEl = document.getElementById('sortSelect');
            const restoredSort = sortSelectEl ? sortSelectEl.value : '';
            if (searchClearEl) searchClearEl.classList.toggle('show', Boolean(searchInputEl && searchInputEl.value.trim() !== ''));
            if (
                restoredSearch !== state.search ||
                restoredSort !== state.sort ||
                state.quickBuka ||
                state.jam === 'now' ||
                state.sort === 'buka_dulu'
            ) {
                applyFilters(false);
            }
        });
        window.addEventListener('storage', (e) => {
            if (!e || !e.key || e.key.startsWith('streetfood_cart_toko_')) {
                syncStoreCartBadges();
            }
            if (!e || !e.key || e.key === FAV_STORES_KEY) {
                syncFavoritesFromStorage();
            }
        });
    }

    syncFavoriteUI();
    syncStoreCartBadges();
    hydrateFromUrl();
    applyFilters(false);
    </script>
</body>

</html>