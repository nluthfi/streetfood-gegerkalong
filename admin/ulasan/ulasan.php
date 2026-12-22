<?php
require_once '../../app/config/security.php';
require_admin(['admin', 'toko']);
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';

$storeScopeId = current_user_store_id();

$rawRating = trim((string) ($_GET['rating'] ?? ''));
$allowedRatings = ['low', 'high', '5', '4', '3', '2', '1'];
$ratingFilter = in_array($rawRating, $allowedRatings, true) ? $rawRating : '';

if ($storeScopeId !== null) {
    $tokoFilter = $storeScopeId;
} else {
    $tokoFilter = filter_input(INPUT_GET, 'toko', FILTER_VALIDATE_INT);
    if ($tokoFilter === false || $tokoFilter === null || $tokoFilter < 1) {
        $tokoFilter = 0;
    }
}

$sortOptions = [
    'newest' => ['label' => 'Terbaru', 'sql' => 'r.tanggal_review DESC, r.id_review DESC'],
    'oldest' => ['label' => 'Terlama', 'sql' => 'r.tanggal_review ASC, r.id_review ASC'],
    'rating_desc' => ['label' => 'Rating Tertinggi', 'sql' => 'r.rating DESC, r.tanggal_review DESC, r.id_review DESC'],
    'rating_asc' => ['label' => 'Rating Terendah', 'sql' => 'r.rating ASC, r.tanggal_review DESC, r.id_review DESC'],
];
$sortFilter = trim((string) ($_GET['sort'] ?? 'newest'));
if (!isset($sortOptions[$sortFilter])) {
    $sortFilter = 'newest';
}

$keyword = trim((string) ($_GET['q'] ?? ''));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$successMessages = [
    'hapus' => 'Ulasan berhasil dihapus dan rating toko telah diperbarui.',
];
$errorMessages = [
    'notfound' => 'Ulasan tidak ditemukan atau sudah dihapus.',
];

// Store dropdown options (super-admin only)
$stores = $storeScopeId === null
    ? $koneksi->query('SELECT id_toko, nama_toko FROM toko ORDER BY nama_toko ASC')->fetch_all(MYSQLI_ASSOC)
    : [];

// Rating distribution, 30-day trend, and per-store summary
$ratingCounts = [0 => 0, 5 => 0, 4 => 0, 3 => 0, 2 => 0, 1 => 0];
$avgRating = null;
$recent30Start = date('Y-m-d H:i:s', strtotime('-30 days'));
$prev30Start = date('Y-m-d H:i:s', strtotime('-60 days'));

if ($tokoFilter > 0) {
    $distStmt = $koneksi->prepare('SELECT rating, COUNT(*) AS cnt FROM review WHERE id_toko = ? GROUP BY rating');
    $distStmt->bind_param('i', $tokoFilter);
    $distStmt->execute();
    $distRows = $distStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $trendStmt = $koneksi->prepare(
        'SELECT
            ROUND(AVG(rating), 2) AS avg_rating,
            COALESCE(SUM(CASE WHEN rating >= 4 THEN 1 ELSE 0 END), 0) AS positive_count,
            COALESCE(SUM(CASE WHEN tanggal_review >= ? THEN 1 ELSE 0 END), 0) AS count_30d,
            ROUND(AVG(CASE WHEN tanggal_review >= ? THEN rating END), 2) AS avg_30d,
            ROUND(AVG(CASE WHEN tanggal_review >= ? AND tanggal_review < ? THEN rating END), 2) AS avg_prev_30d
         FROM review WHERE id_toko = ?'
    );
    $trendStmt->bind_param('ssssi', $recent30Start, $recent30Start, $prev30Start, $recent30Start, $tokoFilter);
    $trendStmt->execute();
    $trendRow = $trendStmt->get_result()->fetch_assoc() ?: [];
} else {
    $distRows = $koneksi->query('SELECT rating, COUNT(*) AS cnt FROM review GROUP BY rating')->fetch_all(MYSQLI_ASSOC);
    $trendStmt = $koneksi->prepare(
        'SELECT
            ROUND(AVG(rating), 2) AS avg_rating,
            COALESCE(SUM(CASE WHEN rating >= 4 THEN 1 ELSE 0 END), 0) AS positive_count,
            COALESCE(SUM(CASE WHEN tanggal_review >= ? THEN 1 ELSE 0 END), 0) AS count_30d,
            ROUND(AVG(CASE WHEN tanggal_review >= ? THEN rating END), 2) AS avg_30d,
            ROUND(AVG(CASE WHEN tanggal_review >= ? AND tanggal_review < ? THEN rating END), 2) AS avg_prev_30d
         FROM review'
    );
    $trendStmt->bind_param('ssss', $recent30Start, $recent30Start, $prev30Start, $recent30Start);
    $trendStmt->execute();
    $trendRow = $trendStmt->get_result()->fetch_assoc() ?: [];
}
$avgRating = $trendRow['avg_rating'] ?? null;
$positiveCount = (int) ($trendRow['positive_count'] ?? 0);
$count30d = (int) ($trendRow['count_30d'] ?? 0);
$avg30d = isset($trendRow['avg_30d']) && $trendRow['avg_30d'] !== null ? (float) $trendRow['avg_30d'] : null;
$avgPrev30d = isset($trendRow['avg_prev_30d']) && $trendRow['avg_prev_30d'] !== null ? (float) $trendRow['avg_prev_30d'] : null;
$trendDelta = ($avg30d !== null && $avgPrev30d !== null) ? round($avg30d - $avgPrev30d, 2) : null;

$storeRatingSummary = [];
$exportMode = trim((string) ($_GET['export'] ?? ''));
if ($exportMode === 'stores' && $storeScopeId !== null) {
    http_response_code(403);
    exit('Akses ditolak.');
}
if ($storeScopeId === null && ($tokoFilter === 0 || $exportMode === 'stores')) {
    $storeSummaryStmt = $koneksi->prepare(
        'SELECT t.id_toko, t.nama_toko,
                COUNT(r.id_review) AS review_count,
                ROUND(AVG(r.rating), 2) AS avg_rating,
                COALESCE(SUM(CASE WHEN r.rating >= 4 THEN 1 ELSE 0 END), 0) AS positive_count,
                COALESCE(SUM(CASE WHEN r.rating <= 3 THEN 1 ELSE 0 END), 0) AS low_count,
                COALESCE(SUM(CASE WHEN r.tanggal_review >= ? THEN 1 ELSE 0 END), 0) AS recent_count
         FROM toko t
         JOIN review r ON r.id_toko = t.id_toko
         GROUP BY t.id_toko, t.nama_toko
         ORDER BY avg_rating DESC, review_count DESC, t.nama_toko ASC'
    );
    $storeSummaryStmt->bind_param('s', $recent30Start);
    $storeSummaryStmt->execute();
    $storeRatingSummary = $storeSummaryStmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

if ($exportMode === 'stores') {
    $rows = array_map(static function (array $sr): array {
        $sCount = (int) $sr['review_count'];
        $sPosPct = $sCount > 0 ? (int) round(((int) $sr['positive_count'] / $sCount) * 100) : 0;
        return [
            '#' . (int) $sr['id_toko'],
            (string) $sr['nama_toko'],
            number_format((float) $sr['avg_rating'], 2, '.', ''),
            $sPosPct . '%',
            (string) $sCount,
            (string) (int) $sr['low_count'],
            (string) (int) $sr['recent_count'],
        ];
    }, $storeRatingSummary);
    output_csv_download(
        'ringkasan-rating-toko-' . date('Ymd-His') . '.csv',
        ['ID Toko', 'Nama Toko', 'Rata-Rata Rating', 'Kepuasan >= 4 (%)', 'Total Ulasan', 'Ulasan <= 3 Bintang', '30 Hari Terakhir'],
        $rows
    );
}

foreach ($distRows as $row) {
    $rVal = (int) $row['rating'];
    $cnt = (int) $row['cnt'];
    if (isset($ratingCounts[$rVal])) {
        $ratingCounts[$rVal] = $cnt;
        $ratingCounts[0] += $cnt;
    }
}

// Build filtered review query
$where = [];
$params = [];
$types = '';

if ($ratingFilter === 'low') {
    $where[] = 'r.rating <= 3';
} elseif ($ratingFilter === 'high') {
    $where[] = 'r.rating >= 4';
} elseif ($ratingFilter !== '') {
    $where[] = 'r.rating = ?';
    $params[] = (int) $ratingFilter;
    $types .= 'i';
}
if ($tokoFilter > 0) {
    $where[] = 'r.id_toko = ?';
    $params[] = $tokoFilter;
    $types .= 'i';
}
if ($keyword !== '') {
    $like = "%{$keyword}%";
    $where[] = '(r.nama_pengulas LIKE ? OR r.komentar LIKE ? OR t.nama_toko LIKE ?)';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$buildReviewHref = static function (array $overrides = []) use ($ratingFilter, $tokoFilter, $keyword, $sortFilter, $storeScopeId): string {
    $args = [];
    $rating = (string) ($overrides['rating'] ?? $ratingFilter);
    $toko = $storeScopeId !== null ? 0 : ($overrides['toko'] ?? $tokoFilter);
    $q = $overrides['q'] ?? $keyword;
    $sort = $overrides['sort'] ?? $sortFilter;
    $targetPage = $overrides['page'] ?? 1;

    if ($rating !== '') {
        $args['rating'] = $rating;
    }
    if ($toko > 0) {
        $args['toko'] = $toko;
    }
    if ($q !== '') {
        $args['q'] = $q;
    }
    if ($sort !== '' && $sort !== 'newest') {
        $args['sort'] = $sort;
    }
    if ($targetPage > 1) {
        $args['page'] = $targetPage;
    }
    if (!empty($overrides['export'])) {
        $args['export'] = (string) $overrides['export'];
    }
    return 'ulasan.php' . ($args ? '?' . http_build_query($args) : '');
};

$orderSql = $sortOptions[$sortFilter]['sql'];

if (($_GET['export'] ?? '') === 'csv') {
    $exportSql = "SELECT r.id_review, r.tanggal_review, t.nama_toko, r.nama_pengulas, r.rating, r.komentar
                  FROM review r
                  JOIN toko t ON t.id_toko = r.id_toko
                  $whereSql
                  ORDER BY $orderSql";
    $exportStmt = $koneksi->prepare($exportSql);
    if ($params) {
        $exportStmt->bind_param($types, ...$params);
    }
    $exportStmt->execute();
    $exportRows = $exportStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $rows = array_map(static fn(array $rev): array => [
        '#' . (int) $rev['id_review'],
        (string) $rev['tanggal_review'],
        (string) $rev['nama_toko'],
        (string) $rev['nama_pengulas'],
        (string) (int) $rev['rating'],
        (string) $rev['komentar'],
    ], $exportRows);
    output_csv_download(
        'laporan-ulasan-' . date('Ymd-His') . '.csv',
        ['ID Ulasan', 'Tanggal', 'Toko', 'Pengulas', 'Rating', 'Komentar'],
        $rows
    );
}

$countSql = "SELECT COUNT(*) AS total
             FROM review r
             JOIN toko t ON t.id_toko = r.id_toko
             $whereSql";
$countStmt = $koneksi->prepare($countSql);
if ($params) {
    $countStmt->bind_param($types, ...$params);
}
$countStmt->execute();
$totalRows = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$totalPages = max(1, (int) ceil($totalRows / $perPage));
admin_clamp_page_redirect($page, $totalPages, static fn(int $p): string => $buildReviewHref(['page' => $p]));

$listSql = "SELECT r.id_review, r.id_toko, r.nama_pengulas, r.rating, r.komentar, r.tanggal_review, t.nama_toko
            FROM review r
            JOIN toko t ON t.id_toko = r.id_toko
            $whereSql
            ORDER BY $orderSql
            LIMIT ? OFFSET ?";
$listStmt = $koneksi->prepare($listSql);
$listTypes = $types . 'ii';
$listParams = [...$params, $perPage, $offset];
$listStmt->bind_param($listTypes, ...$listParams);
$listStmt->execute();
$reviews = $listStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$hasActiveFilters = $ratingFilter !== '' || ($storeScopeId === null && $tokoFilter > 0) || $keyword !== '' || $sortFilter !== 'newest';

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>
<main class="main-content">
    <div class="mb-4"><h2 class="fw-bold">STREET FOOD</h2></div>

    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <div class="table-container">
        <div class="table-header">
            <div>
                <h4><?= $storeScopeId === null ? 'Moderasi Ulasan Pelanggan' : 'Ulasan Pelanggan Toko' ?></h4>
                <p>
                    Menampilkan <?= number_format(count($reviews)) ?> dari <?= number_format($totalRows) ?> ulasan
                    <?php if ($avgRating !== null): ?>
                        · Rata-rata <?= e(number_format((float) $avgRating, 2)) ?> / 5.00
                    <?php endif; ?>
                </p>
            </div>
            <a href="<?= e($buildReviewHref(['page' => 1, 'export' => 'csv'])) ?>" class="btn btn-outline-success">
                <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Ekspor CSV
            </a>
        </div>

        <?php
        $totalAllReviews = $ratingCounts[0];
        $positivePct = $totalAllReviews > 0 ? (int) round(($positiveCount / $totalAllReviews) * 100) : null;
        ?>
        <div class="order-summary-strip" aria-label="Ringkasan analitik ulasan">
            <div class="order-summary-item">
                <span>Total Ulasan</span>
                <strong><?= number_format($totalAllReviews) ?></strong>
            </div>
            <div class="order-summary-item">
                <span>Rata-Rata Rating</span>
                <strong><?= $avgRating !== null ? e(number_format((float) $avgRating, 2)) . ' / 5' : '-' ?></strong>
            </div>
            <div class="order-summary-item">
                <span>Tren 30 Hari Terakhir</span>
                <strong>
                    <?php if ($avg30d !== null): ?>
                        <?= e(number_format($avg30d, 2)) ?> ★ (<?= number_format($count30d) ?>)
                        <?php if ($trendDelta !== null): ?>
                        <small class="review-trend-delta <?= $trendDelta >= 0 ? 'is-up' : 'is-down' ?>">
                            <?= ($trendDelta >= 0 ? '+' : '') . e(number_format($trendDelta, 2)) ?>
                        </small>
                        <?php endif; ?>
                    <?php else: ?>
                        Belum ada
                    <?php endif; ?>
                </strong>
            </div>
            <div class="order-summary-item">
                <span>Kepuasan (≥ 4★)</span>
                <strong><?= $positivePct !== null ? $positivePct . '% (' . number_format($positiveCount) . ')' : '-' ?></strong>
            </div>
        </div>

        <?php if ($totalAllReviews > 0): ?>
        <div class="review-dist-bar" aria-label="Distribusi persentase rating">
            <?php for ($star = 5; $star >= 1; $star--):
                $starCount = $ratingCounts[$star];
                $pct = (int) round(($starCount / $totalAllReviews) * 100);
                $isStarActive = $ratingFilter === (string) $star;
                $starHref = $buildReviewHref(['rating' => $isStarActive ? '' : $star, 'page' => 1]);
            ?>
            <?php if ($starCount === 0): ?>
            <span class="review-dist-item is-empty" aria-disabled="true">
                <span class="review-dist-label"><?= $star ?>★</span>
                <span class="review-dist-track"><span class="review-dist-fill" style="width: 0%"></span></span>
                <span class="review-dist-pct">0%</span>
            </span>
            <?php else: ?>
            <a href="<?= e($starHref) ?>" class="review-dist-item<?= $isStarActive ? ' active' : '' ?>"<?= $isStarActive ? ' aria-current="true"' : '' ?>>
                <span class="review-dist-label"><?= $star ?>★</span>
                <span class="review-dist-track"><span class="review-dist-fill" style="width: <?= $pct ?>%"></span></span>
                <span class="review-dist-pct"><?= $pct ?>%</span>
            </a>
            <?php endif; ?>
            <?php endfor; ?>
        </div>
        <?php endif; ?>

        <?php
        $lowRatingCount = $ratingCounts[1] + $ratingCounts[2] + $ratingCounts[3];
        $highRatingCount = $ratingCounts[4] + $ratingCounts[5];
        ?>
        <div class="status-filter-tabs" role="navigation" aria-label="Filter rating ulasan">
            <a href="<?= e($buildReviewHref(['rating' => '', 'page' => 1])) ?>" class="status-tab<?= $ratingFilter === '' ? ' active' : '' ?>"<?= $ratingFilter === '' ? ' aria-current="page"' : '' ?>>
                <span>Semua</span>
                <span class="status-tab-count"><?= number_format($ratingCounts[0]) ?></span>
            </a>
            <a href="<?= e($buildReviewHref(['rating' => 'low', 'page' => 1])) ?>" class="status-tab<?= $ratingFilter === 'low' ? ' active' : '' ?>"<?= $ratingFilter === 'low' ? ' aria-current="page"' : '' ?>>
                <span>Perlu Perhatian (≤ 3★)</span>
                <span class="status-tab-count"><?= number_format($lowRatingCount) ?></span>
            </a>
            <a href="<?= e($buildReviewHref(['rating' => 'high', 'page' => 1])) ?>" class="status-tab<?= $ratingFilter === 'high' ? ' active' : '' ?>"<?= $ratingFilter === 'high' ? ' aria-current="page"' : '' ?>>
                <span>Positif (≥ 4★)</span>
                <span class="status-tab-count"><?= number_format($highRatingCount) ?></span>
            </a>
            <?php for ($star = 5; $star >= 1; $star--):
                $starKey = (string) $star;
            ?>
            <a href="<?= e($buildReviewHref(['rating' => $starKey, 'page' => 1])) ?>" class="status-tab<?= $ratingFilter === $starKey ? ' active' : '' ?>"<?= $ratingFilter === $starKey ? ' aria-current="page"' : '' ?>>
                <span><?= $star ?> ★</span>
                <span class="status-tab-count"><?= number_format($ratingCounts[$star]) ?></span>
            </a>
            <?php endfor; ?>
        </div>

        <form method="GET" class="d-flex gap-2 mb-3 flex-wrap">
            <?php if ($ratingFilter !== ''): ?>
            <input type="hidden" name="rating" value="<?= e($ratingFilter) ?>">
            <?php endif; ?>
            <?php if ($storeScopeId === null): ?>
            <select name="toko" class="form-select" style="max-width: 240px;" aria-label="Filter berdasarkan toko">
                <option value="0">Semua Toko</option>
                <?php foreach ($stores as $store):
                    $sid = (int) $store['id_toko'];
                ?>
                <option value="<?= $sid ?>"<?= $tokoFilter === $sid ? ' selected' : '' ?>>
                    <?= e($store['nama_toko']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <?php endif; ?>
            <select name="sort" class="form-select" style="max-width: 190px;" aria-label="Urutkan ulasan">
                <?php foreach ($sortOptions as $sortKey => $sortMeta): ?>
                <option value="<?= e($sortKey) ?>"<?= $sortFilter === $sortKey ? ' selected' : '' ?>>
                    <?= e($sortMeta['label']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <input class="form-control flex-grow-1" style="min-width: 220px;" type="search" name="q" maxlength="100" value="<?= e($keyword) ?>" placeholder="<?= $storeScopeId === null ? 'Cari nama pengulas, komentar, atau toko...' : 'Cari nama pengulas atau komentar...' ?>">
            <button type="submit" class="btn btn-outline-secondary">Filter</button>
            <?php if ($hasActiveFilters): ?>
            <a href="ulasan.php" class="btn btn-outline-secondary">Reset</a>
            <?php endif; ?>
        </form>

        <div class="table-responsive">
            <div class="table-scroll">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <th>No</th>
                            <?php if ($storeScopeId === null): ?>
                            <th>Toko</th>
                            <?php endif; ?>
                            <th>Pengulas</th>
                            <th>Rating</th>
                            <th>Komentar</th>
                            <th>Waktu</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($reviews as $idx => $rev):
                        $rid = (int) $rev['id_review'];
                        $stars = max(1, min(5, (int) $rev['rating']));
                    ?>
                        <tr>
                            <td><?= $offset + $idx + 1 ?></td>
                            <?php if ($storeScopeId === null): ?>
                            <td>
                                <a href="<?= e(app_url('public/page_menu.php?id_toko=' . (int) $rev['id_toko'])) ?>" target="_blank" rel="noopener" class="review-store-link">
                                    <?= e($rev['nama_toko']) ?>
                                </a>
                            </td>
                            <?php endif; ?>
                            <td><?= e($rev['nama_pengulas']) ?></td>
                            <td>
                                <span class="rating-badge" aria-label="Rating <?= $stars ?> dari 5">
                                    <span class="rating-stars" aria-hidden="true"><?= str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) ?></span>
                                    <span><?= $stars ?>/5</span>
                                </span>
                            </td>
                            <td>
                                <div class="review-comment-preview"><?= nl2br(e($rev['komentar'])) ?></div>
                            </td>
                            <td><?= e(date('d/m/Y H:i', strtotime($rev['tanggal_review']))) ?></td>
                            <td>
                                <div class="d-flex gap-1">
                                    <button type="button" class="btn btn-detail" data-bs-toggle="modal" data-bs-target="#reviewModal<?= $rid ?>">
                                        <i class="fa-solid fa-eye" aria-hidden="true"></i> Lihat
                                    </button>
                                    <?php if ($storeScopeId === null): ?>
                                    <form action="hapus_ulasan.php" method="POST" style="display:inline" onsubmit="return confirm('Yakin ingin menghapus ulasan ini? Rating toko akan dihitung ulang.')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $rid ?>">
                                        <input type="hidden" name="return_rating" value="<?= e($ratingFilter) ?>">
                                        <input type="hidden" name="return_toko" value="<?= $tokoFilter ?>">
                                        <input type="hidden" name="return_q" value="<?= e($keyword) ?>">
                                        <input type="hidden" name="return_sort" value="<?= e($sortFilter) ?>">
                                        <input type="hidden" name="return_page" value="<?= $page ?>">
                                        <button type="submit" class="btn-action delete" aria-label="Hapus ulasan dari <?= e($rev['nama_pengulas']) ?>">
                                            <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$reviews): ?>
                        <tr>
                            <td colspan="<?= $storeScopeId === null ? 7 : 6 ?>" class="text-center">Belum ada ulasan yang sesuai filter.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php render_admin_pagination($page, $totalPages, static fn(int $p): string => $buildReviewHref(['page' => $p]), 'Navigasi halaman ulasan'); ?>
    </div>

    <?php if ($storeRatingSummary): ?>
    <section class="table-container mt-4" aria-label="Ringkasan rating per toko">
        <div class="table-header">
            <div>
                <h4>Ringkasan Rating per Toko</h4>
                <p>Perbandingan rata-rata rating, kepuasan ≥4★, ulasan perlu perhatian (≤3★), dan 30 hari terakhir</p>
            </div>
            <a href="ulasan.php?export=stores" class="btn btn-outline-success">
                <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Ekspor Ringkasan CSV
            </a>
        </div>
        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>Toko</th>
                        <th>Rata-Rata</th>
                        <th>Kepuasan ≥ 4★</th>
                        <th>Perlu Perhatian (≤ 3★)</th>
                        <th>Total Ulasan</th>
                        <th>30 Hari Terakhir</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($storeRatingSummary as $sr):
                        $sCount = (int) $sr['review_count'];
                        $sPosPct = $sCount > 0 ? (int) round(((int) $sr['positive_count'] / $sCount) * 100) : 0;
                        $sLowCount = (int) ($sr['low_count'] ?? 0);
                    ?>
                    <tr>
                        <td>
                            <a href="<?= e($buildReviewHref(['toko' => (int) $sr['id_toko'], 'page' => 1])) ?>" class="review-store-link">
                                <?= e($sr['nama_toko']) ?>
                            </a>
                        </td>
                        <td>
                            <span class="rating-badge">
                                <i class="fa-solid fa-star" aria-hidden="true"></i>
                                <span><?= e(number_format((float) $sr['avg_rating'], 2)) ?></span>
                            </span>
                        </td>
                        <td><?= $sPosPct ?>%</td>
                        <td>
                            <?php if ($sLowCount > 0): ?>
                            <a href="<?= e($buildReviewHref(['toko' => (int) $sr['id_toko'], 'rating' => 'low', 'page' => 1])) ?>" class="usage-pill usage-pill-warn text-decoration-none">
                                <?= number_format($sLowCount) ?> ulasan
                            </a>
                            <?php else: ?>
                            <span class="text-muted">0</span>
                            <?php endif; ?>
                        </td>
                        <td><span class="usage-pill"><?= number_format($sCount) ?> ulasan</span></td>
                        <td><?= number_format((int) $sr['recent_count']) ?> ulasan</td>
                    </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    </section>
    <?php endif; ?>
</main>

<?php foreach ($reviews as $rev):
    $rid = (int) $rev['id_review'];
    $stars = max(1, min(5, (int) $rev['rating']));
?>
<div class="modal fade" id="reviewModal<?= $rid ?>" tabindex="-1" aria-labelledby="reviewTitle<?= $rid ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header">
                <h5 class="modal-title fw-bold" id="reviewTitle<?= $rid ?>">Detail Ulasan #<?= $rid ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <div class="detail-item">
                    <span class="detail-label">Toko</span>
                    <span class="detail-value"><?= e($rev['nama_toko']) ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Pengulas</span>
                    <span class="detail-value"><?= e($rev['nama_pengulas']) ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Rating</span>
                    <span class="detail-value">
                        <span class="rating-badge">
                            <span class="rating-stars" aria-hidden="true"><?= str_repeat('★', $stars) . str_repeat('☆', 5 - $stars) ?></span>
                            <span><?= $stars ?>/5</span>
                        </span>
                    </span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Waktu</span>
                    <span class="detail-value"><?= e(date('d M Y, H:i', strtotime($rev['tanggal_review']))) ?></span>
                </div>
                <div class="mt-3">
                    <span class="detail-label d-block mb-1">Komentar</span>
                    <p class="mb-0"><?= nl2br(e($rev['komentar'])) ?></p>
                </div>
                <div class="d-flex gap-2 flex-wrap mt-3">
                    <?php if ($storeScopeId === null): ?>
                    <a href="<?= e($buildReviewHref(['toko' => (int) $rev['id_toko'], 'page' => 1])) ?>" class="btn btn-sm btn-outline-secondary">
                        Filter Toko Ini
                    </a>
                    <a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['toko' => (int) $rev['id_toko']]))) ?>" class="btn btn-sm btn-outline-primary">
                        Pesanan Toko
                    </a>
                    <?php else: ?>
                    <a href="<?= e(app_url('admin/pesanan/pesanan.php')) ?>" class="btn btn-sm btn-outline-primary">
                        Pesanan Toko
                    </a>
                    <?php endif; ?>
                    <a href="<?= e(app_url('public/page_menu.php?id_toko=' . (int) $rev['id_toko'])) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-secondary">
                        Buka Etalase
                    </a>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<?php include '../../app/views/layout/footer.php'; ?>
