<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';
require_once __DIR__ . '/_filters.php';

$activeTokoFilters = toko_return_params($_GET);
$halalFilter = (string) ($activeTokoFilters['halal'] ?? '');
$statusFilter = (string) ($activeTokoFilters['status'] ?? '');
$mitraFilter = (string) ($activeTokoFilters['mitra'] ?? '');
$bayarFilter = (string) ($activeTokoFilters['bayar'] ?? '');
$tokoSortOptions = toko_sort_options();
$sortFilter = (string) ($activeTokoFilters['sort'] ?? '');
$keyword = (string) ($activeTokoFilters['q'] ?? '');
$page = (int) ($activeTokoFilters['page'] ?? 1);
$perPage = 25;
$offset = ($page - 1) * $perPage;

$where = [];
$params = [];
$types = '';
if ($halalFilter !== '') {
    $where[] = 't.status_halal = ?';
    $params[] = $halalFilter;
    $types .= 's';
}
if ($statusFilter === 'aktif') {
    $where[] = 't.is_paused = 0';
} elseif ($statusFilter === 'tutup') {
    $where[] = 't.is_paused = 1';
} elseif ($statusFilter === 'setup') {
    $where[] = toko_setup_incomplete_sql();
}
if ($mitraFilter === 'none') {
    $where[] = 'NOT EXISTS (SELECT 1 FROM toko_mitra tm WHERE tm.id_toko = t.id_toko)';
} elseif ($mitraFilter !== '') {
    $where[] = 'EXISTS (SELECT 1 FROM toko_mitra tm WHERE tm.id_toko = t.id_toko AND tm.id_mitra = ?)';
    $params[] = (int) $mitraFilter;
    $types .= 'i';
}
if ($bayarFilter === 'none') {
    $where[] = 'NOT EXISTS (SELECT 1 FROM metode_toko mt WHERE mt.id_toko = t.id_toko)';
} elseif ($bayarFilter !== '') {
    $where[] = 'EXISTS (SELECT 1 FROM metode_toko mt WHERE mt.id_toko = t.id_toko AND mt.id_metode = ?)';
    $params[] = (int) $bayarFilter;
    $types .= 'i';
}
if ($keyword !== '') {
    $like = "%{$keyword}%";
    $clauses = [
        't.nama_toko LIKE ?',
        't.lokasi LIKE ?',
        't.no_telepon LIKE ?',
        't.catatan_toko LIKE ?',
        "EXISTS (SELECT 1 FROM users uq WHERE uq.role = 'toko' AND uq.id_toko = t.id_toko AND uq.username LIKE ?)",
    ];
    array_push($params, $like, $like, $like, $like, $like);
    $types .= 'sssss';
    $keywordDigits = normalize_phone_digits($keyword);
    if (strlen($keywordDigits) >= 6 && preg_match('/^[0-9+\s().-]+$/', $keyword) === 1) {
        $normPhoneSql = normalized_phone_sql('t.no_telepon');
        foreach (phone_variants($keywordDigits) as $variant) {
            $clauses[] = "{$normPhoneSql} LIKE ?";
            $params[] = "%{$variant}%";
            $types .= 's';
        }
    }
    $where[] = '(' . implode(' OR ', $clauses) . ')';
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$orderSql = $tokoSortOptions[$sortFilter]['sql'];
$halalMeta = [
    'tersertifikasi' => ['label' => 'Tersertifikasi', 'badge' => 'bg-success'],
    'belum tersertifikasi' => ['label' => 'Belum Tersertifikasi', 'badge' => 'bg-warning text-dark'],
    'non halal' => ['label' => 'Non Halal', 'badge' => 'bg-danger'],
];

$loadStoreMeta = static function (array $storeRows) use ($koneksi): array {
    $meta = [
        'menuCounts' => [],
        'menuHabisCounts' => [],
        'orderCounts' => [],
        'orderBaruCounts' => [],
        'reviewCounts' => [],
        'mitraByToko' => [],
        'metodeByToko' => [],
        'ownerByToko' => [],
    ];
    if ($storeRows === []) {
        return $meta;
    }

    $allIds = array_map(static fn(array $t): int => (int) $t['id_toko'], $storeRows);
    foreach (array_chunk($allIds, 500) as $tokoIds) {
        $placeholders = implode(',', array_fill(0, count($tokoIds), '?'));
        $idTypes = str_repeat('i', count($tokoIds));

        $menuCountStmt = $koneksi->prepare(
            "SELECT id_toko, COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN is_available = 0 THEN 1 ELSE 0 END), 0) AS habis_cnt
             FROM menu WHERE id_toko IN ($placeholders) GROUP BY id_toko"
        );
        $menuCountStmt->bind_param($idTypes, ...$tokoIds);
        $menuCountStmt->execute();
        foreach ($menuCountStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $meta['menuCounts'][(int) $row['id_toko']] = (int) $row['cnt'];
            $meta['menuHabisCounts'][(int) $row['id_toko']] = (int) $row['habis_cnt'];
        }

        $orderCountStmt = $koneksi->prepare(
            "SELECT id_toko, COUNT(*) AS cnt, COALESCE(SUM(CASE WHEN status = 'baru' THEN 1 ELSE 0 END), 0) AS baru_cnt
             FROM pesanan WHERE id_toko IN ($placeholders) GROUP BY id_toko"
        );
        $orderCountStmt->bind_param($idTypes, ...$tokoIds);
        $orderCountStmt->execute();
        foreach ($orderCountStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $meta['orderCounts'][(int) $row['id_toko']] = (int) $row['cnt'];
            $meta['orderBaruCounts'][(int) $row['id_toko']] = (int) $row['baru_cnt'];
        }

        $reviewCountStmt = $koneksi->prepare("SELECT id_toko, COUNT(*) AS cnt FROM review WHERE id_toko IN ($placeholders) GROUP BY id_toko");
        $reviewCountStmt->bind_param($idTypes, ...$tokoIds);
        $reviewCountStmt->execute();
        foreach ($reviewCountStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $meta['reviewCounts'][(int) $row['id_toko']] = (int) $row['cnt'];
        }

        $mitraStmt = $koneksi->prepare(
            "SELECT tm.id_toko, m.nama_mitra
             FROM toko_mitra tm
             JOIN mitra m ON tm.id_mitra = m.id_mitra
             WHERE tm.id_toko IN ($placeholders)
             ORDER BY m.nama_mitra ASC"
        );
        $mitraStmt->bind_param($idTypes, ...$tokoIds);
        $mitraStmt->execute();
        foreach ($mitraStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $meta['mitraByToko'][(int) $row['id_toko']][] = $row['nama_mitra'];
        }

        $metodeStmt = $koneksi->prepare(
            "SELECT mt.id_toko, mp.metode_pembayaran
             FROM metode_toko mt
             JOIN bayar mp ON mt.id_metode = mp.id_metode
             WHERE mt.id_toko IN ($placeholders)
             ORDER BY mp.metode_pembayaran ASC"
        );
        $metodeStmt->bind_param($idTypes, ...$tokoIds);
        $metodeStmt->execute();
        foreach ($metodeStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $meta['metodeByToko'][(int) $row['id_toko']][] = $row['metode_pembayaran'];
        }

        $ownerStmt = $koneksi->prepare(
            "SELECT id_toko, username, is_active
             FROM users
             WHERE role = 'toko' AND id_toko IN ($placeholders)
             ORDER BY is_active DESC, id_user ASC"
        );
        $ownerStmt->bind_param($idTypes, ...$tokoIds);
        $ownerStmt->execute();
        foreach ($ownerStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $meta['ownerByToko'][(int) $row['id_toko']][] = $row;
        }
    }

    return $meta;
};

if (($_GET['export'] ?? '') === 'csv') {
    $exportStmt = $koneksi->prepare("SELECT t.* FROM toko t $whereSql ORDER BY $orderSql");
    if ($params) {
        $exportStmt->bind_param($types, ...$params);
    }
    $exportStmt->execute();
    $exportToko = $exportStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $exportMeta = $loadStoreMeta($exportToko);

    $rows = array_map(static function (array $tRow) use ($exportMeta, $halalMeta): array {
        $tid = (int) $tRow['id_toko'];
        $owners = $exportMeta['ownerByToko'][$tid] ?? [];
        $ownerText = $owners === []
            ? '-'
            : implode(', ', array_map(
                static fn(array $o): string => (string) $o['username'] . ((int) ($o['is_active'] ?? 0) === 1 ? '' : ' (nonaktif)'),
                $owners
            ));
        $mitraText = implode(', ', $exportMeta['mitraByToko'][$tid] ?? []) ?: '-';
        $metodeText = implode(', ', $exportMeta['metodeByToko'][$tid] ?? []) ?: '-';
        return [
            '#' . $tid,
            (string) $tRow['nama_toko'],
            store_operational_badge($tRow['jam_buka'] ?? null, $tRow['jam_tutup'] ?? null, (int) ($tRow['is_paused'] ?? 0) === 1)['label'],
            format_operating_hours($tRow['jam_buka'] ?? null, $tRow['jam_tutup'] ?? null) ?: '-',
            (string) ($halalMeta[$tRow['status_halal']]['label'] ?? $tRow['status_halal']),
            !empty($tRow['rating']) ? number_format((float) $tRow['rating'], 1) : '-',
            (string) ($exportMeta['menuCounts'][$tid] ?? 0),
            (string) ($exportMeta['menuHabisCounts'][$tid] ?? 0),
            (string) ($exportMeta['orderCounts'][$tid] ?? 0),
            (string) ($exportMeta['orderBaruCounts'][$tid] ?? 0),
            (string) ($exportMeta['reviewCounts'][$tid] ?? 0),
            $mitraText,
            $metodeText,
            $ownerText,
            (string) ($tRow['no_telepon'] ?? ''),
            (string) ($tRow['lokasi'] ?? ''),
            (string) ($tRow['catatan_toko'] ?? ''),
        ];
    }, $exportToko);
    output_csv_download(
        'daftar-toko-' . date('Ymd-His') . '.csv',
        ['ID Toko', 'Nama Toko', 'Operasional', 'Jam Operasional', 'Status Halal', 'Rating', 'Menu', 'Menu Habis', 'Pesanan', 'Pesanan Baru', 'Ulasan', 'Mitra', 'Metode Pembayaran', 'Akun Pemilik', 'Telepon', 'Lokasi', 'Info Toko'],
        $rows
    );
}

$countStmt = $koneksi->prepare("SELECT COUNT(*) AS total FROM toko t $whereSql");
if ($params) {
    $countStmt->bind_param($types, ...$params);
}
$countStmt->execute();
$totalRows = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$buildPageHref = static function (int $targetPage) use ($activeTokoFilters): string {
    $args = $activeTokoFilters;
    if ($targetPage >= 2) {
        $args['page'] = $targetPage;
    } else {
        unset($args['page']);
    }
    return 'toko.php' . ($args ? '?' . http_build_query($args) : '');
};

admin_clamp_page_redirect($page, $totalPages, $buildPageHref);

$stmt = $koneksi->prepare("SELECT t.* FROM toko t $whereSql ORDER BY $orderSql LIMIT ? OFFSET ?");
$listTypes = $types . 'ii';
$listParams = [...$params, $perPage, $offset];
$stmt->bind_param($listTypes, ...$listParams);
$stmt->execute();
$toko = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$setupIncompleteSql = toko_setup_incomplete_sql();
$storeStatusStats = $koneksi->query(
    "SELECT COUNT(*) AS total_cnt,
            COALESCE(SUM(CASE WHEN t.is_paused = 1 THEN 1 ELSE 0 END), 0) AS paused_cnt,
            COALESCE(SUM(CASE WHEN {$setupIncompleteSql} THEN 1 ELSE 0 END), 0) AS setup_cnt
     FROM toko t"
)->fetch_assoc() ?: [];
$totalAllToko = (int) ($storeStatusStats['total_cnt'] ?? 0);
$pausedAllToko = (int) ($storeStatusStats['paused_cnt'] ?? 0);
$setupAllToko = (int) ($storeStatusStats['setup_cnt'] ?? 0);
$activeAllToko = max(0, $totalAllToko - $pausedAllToko);

$storeMeta = $loadStoreMeta($toko);
$menuCounts = $storeMeta['menuCounts'];
$menuHabisCounts = $storeMeta['menuHabisCounts'];
$orderCounts = $storeMeta['orderCounts'];
$orderBaruCounts = $storeMeta['orderBaruCounts'];
$reviewCounts = $storeMeta['reviewCounts'];
$mitraByToko = $storeMeta['mitraByToko'];
$metodeByToko = $storeMeta['metodeByToko'];
$ownerByToko = $storeMeta['ownerByToko'];

$allMitra = $koneksi->query('SELECT id_mitra, nama_mitra FROM mitra ORDER BY nama_mitra ASC')->fetch_all(MYSQLI_ASSOC);
$allBayar = $koneksi->query('SELECT id_metode, metode_pembayaran FROM bayar ORDER BY metode_pembayaran ASC')->fetch_all(MYSQLI_ASSOC);

$exportTokoArgs = $activeTokoFilters;
unset($exportTokoArgs['page']);
$exportTokoHref = 'toko.php?' . http_build_query(array_merge($exportTokoArgs, ['export' => 'csv']));
$tokoStatusTabs = [
    '' => ['label' => 'Semua', 'count' => $totalAllToko],
    'aktif' => ['label' => 'Aktif', 'count' => $activeAllToko],
    'tutup' => ['label' => 'Tutup Sementara', 'count' => $pausedAllToko],
    'setup' => ['label' => 'Perlu Setup', 'count' => $setupAllToko],
];
$tokoTabBaseArgs = $activeTokoFilters;
unset($tokoTabBaseArgs['status'], $tokoTabBaseArgs['page']);

$successMessages = [
    'tambah' => 'Data toko berhasil ditambahkan.',
    'edit' => 'Data toko berhasil diperbarui.',
    'hapus' => 'Data toko berhasil dihapus.',
    'pause' => 'Status operasional toko berhasil diperbarui.',
];
$errorMessages = [
    'used' => 'Toko tidak dapat dihapus karena masih memiliki menu, ulasan, riwayat pesanan, atau akun pemilik toko.',
    'notfound' => 'Data toko tidak ditemukan.',
];

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="mb-4">
        <h2 class="fw-bold">STREET FOOD</h2>
    </div>

    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <div class="table-container">
        <div class="table-header">
            <div>
                <h4>Data Toko</h4>
                <p>Menampilkan <?= number_format(count($toko)) ?> dari <?= number_format($totalRows) ?> toko<?= $totalAllToko !== $totalRows ? ' (' . number_format($totalAllToko) . ' total)' : '' ?> · <?= number_format($activeAllToko) ?> aktif, <?= number_format($pausedAllToko) ?> tutup sementara</p>
            </div>

            <div class="d-flex gap-2 flex-wrap">
                <a href="<?= e($exportTokoHref) ?>" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Ekspor CSV
                </a>
                <a href="tambah_toko.php" class="btn btn-primary">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i> Tambah Data
                </a>
            </div>
        </div>

        <div class="status-filter-tabs" role="navigation" aria-label="Filter status operasional toko">
            <?php foreach ($tokoStatusTabs as $tabKey => $tabMeta):
                $tabArgs = $tokoTabBaseArgs;
                if ($tabKey !== '') {
                    $tabArgs['status'] = $tabKey;
                }
                $tabHref = 'toko.php' . ($tabArgs ? '?' . http_build_query($tabArgs) : '');
            ?>
            <a href="<?= e($tabHref) ?>" class="status-tab<?= $statusFilter === $tabKey ? ' active' : '' ?>"<?= $statusFilter === $tabKey ? ' aria-current="page"' : '' ?>>
                <span><?= e($tabMeta['label']) ?></span>
                <span class="status-tab-count"><?= number_format($tabMeta['count']) ?></span>
            </a>
            <?php endforeach; ?>
        </div>

        <form method="GET" class="d-flex gap-2 mb-3 flex-wrap">
            <select name="halal" class="form-select" style="max-width: 210px;" aria-label="Filter status halal">
                <option value="">Semua Status Halal</option>
                <?php foreach ($halalMeta as $key => $meta): ?>
                <option value="<?= e($key) ?>"<?= $halalFilter === $key ? ' selected' : '' ?>>
                    <?= e($meta['label']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select name="status" class="form-select" style="max-width: 195px;" aria-label="Filter status operasional">
                <option value="">Semua Operasional</option>
                <option value="aktif"<?= $statusFilter === 'aktif' ? ' selected' : '' ?>>Aktif (<?= number_format($activeAllToko) ?>)</option>
                <option value="tutup"<?= $statusFilter === 'tutup' ? ' selected' : '' ?>>Tutup Sementara (<?= number_format($pausedAllToko) ?>)</option>
                <option value="setup"<?= $statusFilter === 'setup' ? ' selected' : '' ?>>Perlu Setup (<?= number_format($setupAllToko) ?>)</option>
            </select>
            <select name="mitra" class="form-select" style="max-width: 185px;" aria-label="Filter berdasarkan mitra">
                <option value="">Semua Mitra</option>
                <option value="none"<?= $mitraFilter === 'none' ? ' selected' : '' ?>>Tanpa Mitra</option>
                <?php foreach ($allMitra as $mOpt):
                    $midOpt = (string) (int) $mOpt['id_mitra'];
                ?>
                <option value="<?= e($midOpt) ?>"<?= $mitraFilter === $midOpt ? ' selected' : '' ?>>
                    <?= e($mOpt['nama_mitra']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select name="bayar" class="form-select" style="max-width: 205px;" aria-label="Filter berdasarkan metode pembayaran">
                <option value="">Semua Pembayaran</option>
                <option value="none"<?= $bayarFilter === 'none' ? ' selected' : '' ?>>Belum Ada Bayar</option>
                <?php foreach ($allBayar as $bOpt):
                    $bidOpt = (string) (int) $bOpt['id_metode'];
                ?>
                <option value="<?= e($bidOpt) ?>"<?= $bayarFilter === $bidOpt ? ' selected' : '' ?>>
                    <?= e($bOpt['metode_pembayaran']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select name="sort" class="form-select" style="max-width: 215px;" aria-label="Urutkan toko">
                <?php foreach ($tokoSortOptions as $sortKey => $sortMeta): ?>
                <option value="<?= e($sortKey) ?>"<?= $sortFilter === $sortKey ? ' selected' : '' ?>>
                    Urut: <?= e($sortMeta['label']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <input class="form-control flex-grow-1" style="min-width: 210px;" type="search" name="q" maxlength="100" value="<?= e($keyword) ?>" placeholder="Cari nama toko, lokasi, telepon, info, atau pemilik...">
            <button type="submit" class="btn btn-outline-secondary">Filter</button>
            <?php if ($halalFilter !== '' || $statusFilter !== '' || $mitraFilter !== '' || $bayarFilter !== '' || $sortFilter !== '' || $keyword !== ''): ?>
            <a href="toko.php" class="btn btn-outline-secondary">Reset</a>
            <?php endif; ?>
        </form>

        <div class="table-responsive">
            <div class="table-scroll">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Nama Toko</th>
                            <th>Jam Operasional</th>
                            <th>Status Halal</th>
                            <th>Menu &amp; Pesanan</th>
                            <th>Detail</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($toko as $idx => $row):
                            $tid = (int) $row['id_toko'];
                            $hoursLabel = format_operating_hours($row['jam_buka'] ?? null, $row['jam_tutup'] ?? null) ?: '-';
                            $halalInfo = $halalMeta[$row['status_halal']] ?? ['label' => (string) $row['status_halal'], 'badge' => 'bg-secondary'];
                            $menuCount = $menuCounts[$tid] ?? 0;
                            $menuHabisCount = $menuHabisCounts[$tid] ?? 0;
                            $orderCount = $orderCounts[$tid] ?? 0;
                            $orderBaruCount = $orderBaruCounts[$tid] ?? 0;
                            $reviewCount = $reviewCounts[$tid] ?? 0;
                        ?>
                        <tr>
                            <td><?= $offset + $idx + 1 ?></td>
                            <td>
                                <a href="<?= e(app_url('public/page_menu.php?id_toko=' . $tid)) ?>" target="_blank" rel="noopener" class="review-store-link">
                                    <?= e($row['nama_toko']) ?>
                                </a>
                                <?php if (!empty($row['rating'])): ?>
                                <a href="<?= e(app_url('admin/ulasan/ulasan.php?toko=' . $tid)) ?>" class="rating-badge ms-1 text-decoration-none" title="Lihat ulasan toko ini">
                                    <i class="fa-solid fa-star" aria-hidden="true"></i>
                                    <span><?= e(number_format((float) $row['rating'], 1)) ?></span>
                                </a>
                                <?php endif; ?>
                                <?php $storeNoticePreview = trim((string) ($row['catatan_toko'] ?? '')); ?>
                                <?php if ($storeNoticePreview !== ''):
                                    $shortNotice = mb_strlen($storeNoticePreview, 'UTF-8') > 60
                                        ? mb_substr($storeNoticePreview, 0, 57, 'UTF-8') . '…'
                                        : $storeNoticePreview;
                                ?>
                                <br><small class="order-note-preview" title="<?= e($storeNoticePreview) ?>"><i class="fa-solid fa-bullhorn" aria-hidden="true"></i> <?= e($shortNotice) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div><?= e($hoursLabel) ?></div>
                                <form action="toggle_pause.php" method="POST" class="mt-1">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= $tid ?>">
                                    <?php render_toko_return_fields($activeTokoFilters); ?>
                                    <?php
                                    $isPaused = (int) ($row['is_paused'] ?? 0) === 1;
                                    $rowStatusBadge = store_operational_badge($row['jam_buka'] ?? null, $row['jam_tutup'] ?? null, $isPaused);
                                    ?>
                                    <button type="submit"
                                        class="order-status-badge <?= e($rowStatusBadge['class']) ?> border-0"
                                        style="cursor:pointer"
                                        title="Klik untuk tutup sementara atau aktifkan kembali"
                                        aria-label="Ubah status operasional <?= e($row['nama_toko']) ?> (saat ini <?= e($rowStatusBadge['label']) ?>)">
                                        <?= e($rowStatusBadge['label']) ?>
                                    </button>
                                </form>
                            </td>
                            <td>
                                <span class="badge <?= e($halalInfo['badge']) ?>"><?= e($halalInfo['label']) ?></span>
                            </td>
                            <td>
                                <div class="d-flex gap-1 flex-wrap">
                                    <?php if ($menuCount === 0): ?>
                                    <a href="<?= e(app_url('admin/menu/tambah_menu.php?toko=' . $tid)) ?>" class="usage-pill usage-pill-warn" title="Tambahkan menu pertama toko ini">
                                        Belum ada menu
                                    </a>
                                    <?php else: ?>
                                    <a href="<?= e(app_url('admin/menu/menu.php?toko=' . $tid)) ?>" class="usage-pill" title="Lihat menu toko ini">
                                        <?= number_format($menuCount) ?> menu
                                    </a>
                                    <?php endif; ?>
                                    <?php if ($menuHabisCount > 0): ?>
                                    <a href="<?= e(app_url('admin/menu/menu.php?' . http_build_query(['toko' => $tid, 'status' => 'habis']))) ?>" class="usage-pill usage-pill-warn" title="Lihat menu habis toko ini">
                                        <?= $menuHabisCount === $menuCount ? 'Semua habis' : number_format($menuHabisCount) . ' habis' ?>
                                    </a>
                                    <?php endif; ?>
                                    <?php if (empty($metodeByToko[$tid])): ?>
                                    <a href="<?= e('edit_toko.php?' . http_build_query(array_merge(['id' => $tid], $activeTokoFilters)) . '#metodeSection') ?>" class="usage-pill usage-pill-warn" title="Atur metode pembayaran toko ini">
                                        Belum ada bayar
                                    </a>
                                    <?php endif; ?>
                                    <a href="<?= e(app_url('admin/pesanan/pesanan.php?toko=' . $tid)) ?>" class="usage-pill" title="Lihat pesanan toko ini">
                                        <?= number_format($orderCount) ?> pesanan
                                    </a>
                                    <?php if ($orderBaruCount > 0): ?>
                                    <a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['toko' => $tid, 'status' => 'baru']))) ?>" class="usage-pill usage-pill-warn" title="Lihat pesanan baru toko ini">
                                        <?= number_format($orderBaruCount) ?> baru
                                    </a>
                                    <?php endif; ?>
                                    <a href="<?= e(app_url('admin/ulasan/ulasan.php?toko=' . $tid)) ?>" class="usage-pill" title="Lihat ulasan toko ini">
                                        <?= number_format($reviewCount) ?> ulasan
                                    </a>
                                    <?php
                                    $owners = $ownerByToko[$tid] ?? [];
                                    $activeOwners = array_values(array_filter(
                                        $owners,
                                        static fn(array $o): bool => (int) ($o['is_active'] ?? 0) === 1
                                    ));
                                    if ($owners === []) {
                                        $ownerLabel = 'Buat akun';
                                        $ownerPillClass = 'usage-pill usage-pill-warn';
                                        $ownerTitle = 'Buat akun pemilik toko ini';
                                    } elseif ($activeOwners !== []) {
                                        $ownerLabel = count($activeOwners) === 1
                                            ? 'Akun: ' . $activeOwners[0]['username']
                                            : count($activeOwners) . ' akun aktif';
                                        $ownerPillClass = 'usage-pill';
                                        $ownerTitle = 'Kelola akun pemilik toko ini';
                                    } else {
                                        $ownerLabel = count($owners) === 1
                                            ? 'Akun: ' . $owners[0]['username'] . ' (nonaktif)'
                                            : count($owners) . ' akun (nonaktif)';
                                        $ownerPillClass = 'usage-pill usage-pill-warn';
                                        $ownerTitle = 'Semua akun pemilik toko ini sedang nonaktif';
                                    }
                                    ?>
                                    <a href="<?= e(app_url('admin/auth/users.php?toko=' . $tid)) ?>" class="<?= e($ownerPillClass) ?>" title="<?= e($ownerTitle) ?>">
                                        <?= e($ownerLabel) ?>
                                    </a>
                                </div>
                            </td>
                            <td>
                                <button type="button" class="btn btn-detail" data-bs-toggle="modal" data-bs-target="#detail<?= $tid ?>">
                                    <i class="fa-solid fa-circle-info" aria-hidden="true"></i> Detail
                                </button>
                            </td>
                            <td>
                                <a href="<?= e('edit_toko.php?' . http_build_query(array_merge(['id' => $tid], $activeTokoFilters))) ?>" class="btn-action edit" aria-label="Edit <?= e($row['nama_toko']) ?>">
                                    <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                </a>
                                <form action="hapus_toko.php" method="POST" style="display:inline"
                                    onsubmit="return confirm('Yakin ingin menghapus data ini?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= $tid ?>">
                                    <?php render_toko_return_fields($activeTokoFilters); ?>
                                    <button type="submit" class="btn-action delete" aria-label="Hapus <?= e($row['nama_toko']) ?>">
                                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (!$toko): ?>
                        <tr>
                            <td colspan="7" class="text-center">Tidak ada toko yang sesuai filter.</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php render_admin_pagination($page, $totalPages, $buildPageHref, 'Navigasi halaman toko'); ?>
    </div>
</main>

<?php foreach ($toko as $row):
    $tid = (int) $row['id_toko'];
    $mitras = $mitraByToko[$tid] ?? [];
    $metodes = $metodeByToko[$tid] ?? [];
    $halalInfo = $halalMeta[$row['status_halal']] ?? ['label' => (string) $row['status_halal'], 'badge' => 'bg-secondary'];
    $modalHoursLabel = format_operating_hours($row['jam_buka'] ?? null, $row['jam_tutup'] ?? null, true) ?: '-';
    $modalStatusBadge = store_operational_badge(
        $row['jam_buka'] ?? null,
        $row['jam_tutup'] ?? null,
        (int) ($row['is_paused'] ?? 0) === 1
    );
?>
<div class="modal fade" id="detail<?= $tid ?>" tabindex="-1" aria-labelledby="tokoTitle<?= $tid ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="tokoTitle<?= $tid ?>">Detail Toko</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>

            <div class="modal-body">
                <div class="detail-item">
                    <span class="detail-label">Nama Toko</span>
                    <span class="detail-value"><?= e($row['nama_toko']) ?></span>
                </div>

                <?php if (!empty($row['foto_outlet'])): ?>
                <div class="detail-item text-center mb-3">
                    <img src="<?= e(asset_url($row['foto_outlet'], 'pict')) ?>" alt="<?= e($row['nama_toko']) ?>"
                        loading="lazy"
                        onerror="this.style.display='none'"
                        style="width:100%;max-height:220px;object-fit:cover;border-radius:16px;">
                </div>
                <?php endif; ?>

                <div class="detail-item">
                    <span class="detail-label">Lokasi</span>
                    <?php $tokoModalMapsUrl = google_maps_search_url($row['lokasi'] ?? null); ?>
                    <span class="detail-value d-inline-flex align-items-center gap-2 flex-wrap">
                        <span><?= e($row['lokasi'] ?: '-') ?></span>
                        <?php if ($tokoModalMapsUrl !== null): ?>
                        <a href="<?= e($tokoModalMapsUrl) ?>" target="_blank" rel="noopener" class="courier-map-link">
                            <i class="fa-solid fa-location-dot" aria-hidden="true"></i> Maps
                        </a>
                        <?php endif; ?>
                    </span>
                </div>

                <?php if (!empty($row['catatan_toko'])): ?>
                <div class="detail-item">
                    <span class="detail-label">Info Toko</span>
                    <span class="detail-value"><?= e($row['catatan_toko']) ?></span>
                </div>
                <?php endif; ?>

                <div class="detail-item">
                    <span class="detail-label">Nomor Telepon</span>
                    <?php
                    $storePhone = trim((string) ($row['no_telepon'] ?? ''));
                    $storeTelUrl = tel_url($storePhone);
                    $storeWaUrl = whatsapp_url(
                        $storePhone,
                        "Halo *{$row['nama_toko']}*, kami dari tim admin Street Food Gegerkalong."
                    );
                    ?>
                    <span class="detail-value d-inline-flex align-items-center gap-2 flex-wrap">
                        <?php if ($storeTelUrl !== null): ?>
                        <a href="<?= e($storeTelUrl) ?>" class="review-store-link"><?= e($storePhone) ?></a>
                        <?php else: ?>
                        <span><?= e($storePhone !== '' && $storePhone !== '0' ? $storePhone : '-') ?></span>
                        <?php endif; ?>
                        <?php if ($storeWaUrl !== null): ?>
                        <a href="<?= e($storeWaUrl) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-whatsapp">
                            <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat WA
                        </a>
                        <?php endif; ?>
                    </span>
                </div>

                <div class="detail-item">
                    <span class="detail-label">Mitra</span>
                    <div class="d-flex gap-2 flex-wrap">
                        <?php if ($mitras): ?>
                            <?php foreach ($mitras as $mName): ?>
                            <span class="custom-badge"><?= e($mName) ?></span>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <span class="text-muted">-</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="detail-item">
                    <span class="detail-label">Metode Pembayaran</span>
                    <div class="d-flex gap-2 flex-wrap">
                        <?php if ($metodes): ?>
                            <?php foreach ($metodes as $mpName): ?>
                            <span class="custom-badge"><?= e($mpName) ?></span>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <span class="text-muted">-</span>
                        <?php endif; ?>
                    </div>
                </div>

                <div class="detail-item">
                    <span class="detail-label">Status Operasional</span>
                    <span class="order-status-badge <?= e($modalStatusBadge['class']) ?>"><?= e($modalStatusBadge['label']) ?></span>
                </div>

                <div class="detail-item">
                    <span class="detail-label">Jam Operasional</span>
                    <span class="detail-value"><?= e($modalHoursLabel) ?></span>
                </div>

                <div class="detail-item">
                    <span class="detail-label">Status Halal</span>
                    <span class="badge <?= e($halalInfo['badge']) ?>"><?= e($halalInfo['label']) ?></span>
                </div>

                <div class="d-flex gap-2 flex-wrap mt-3">
                    <a href="<?= e('edit_toko.php?' . http_build_query(array_merge(['id' => $tid], $activeTokoFilters))) ?>" class="btn btn-sm btn-outline-primary">
                        <i class="fa-solid fa-pen" aria-hidden="true"></i> Edit Toko
                    </a>
                    <a href="<?= e(app_url('admin/menu/menu.php?toko=' . $tid)) ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Menu
                    </a>
                    <a href="<?= e(app_url('admin/pesanan/pesanan.php?toko=' . $tid)) ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="fa-solid fa-receipt" aria-hidden="true"></i> Pesanan
                    </a>
                    <a href="<?= e(app_url('public/page_menu.php?id_toko=' . $tid)) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-light">
                        <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> Lihat Etalase
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?php include '../../app/views/layout/footer.php'; ?>
