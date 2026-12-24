<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';
require_once __DIR__ . '/_filters.php';

$storeScopeId = current_user_store_id();
$filters = build_order_filters($storeScopeId, $_GET);
$statusFilter = $filters['status'];
$tokoFilter = $filters['toko'];
$effectiveStoreId = $filters['effectiveStoreId'];
$mitraFilter = $filters['mitra'];
$bayarFilter = $filters['bayar'];
$keyword = $filters['q'];
$dateFrom = $filters['dari'];
$dateTo = $filters['sampai'];
$sortOptions = order_sort_options();
$sortFilter = $filters['sort'];
$catatanFilter = !empty($filters['catatan']);
$orderSql = $filters['orderSql'];
$whereSql = $filters['whereSql'];
$params = $filters['params'];
$types = $filters['types'];
$activeQuery = $filters['activeQuery'];

$page = max(1, (int) ($_GET['page'] ?? 1));
$perPage = 25;
$offset = ($page - 1) * $perPage;

$statusCounts = [
    'all' => 0,
    'aktif' => 0,
    'baru' => 0,
    'diproses' => 0,
    'dikirim' => 0,
    'selesai' => 0,
    'dibatalkan' => 0,
];
$overdueBaruCount = 0;
if ($effectiveStoreId !== null) {
    $countStatusStmt = $koneksi->prepare(
        "SELECT status, COUNT(*) AS cnt,
                COALESCE(SUM(CASE WHEN status = 'baru' AND tanggal_pesanan <= DATE_SUB(NOW(), INTERVAL 15 MINUTE) THEN 1 ELSE 0 END), 0) AS overdue_cnt
         FROM pesanan WHERE id_toko = ? GROUP BY status"
    );
    $countStatusStmt->bind_param('i', $effectiveStoreId);
    $countStatusStmt->execute();
    $countResult = $countStatusStmt->get_result();
} else {
    $countResult = $koneksi->query(
        "SELECT status, COUNT(*) AS cnt,
                COALESCE(SUM(CASE WHEN status = 'baru' AND tanggal_pesanan <= DATE_SUB(NOW(), INTERVAL 15 MINUTE) THEN 1 ELSE 0 END), 0) AS overdue_cnt
         FROM pesanan GROUP BY status"
    );
}
while ($row = $countResult->fetch_assoc()) {
    if (isset($statusCounts[$row['status']])) {
        $statusCounts[$row['status']] = (int) $row['cnt'];
        $statusCounts['all'] += (int) $row['cnt'];
        $overdueBaruCount += (int) ($row['overdue_cnt'] ?? 0);
    }
}
$statusCounts['aktif'] = $statusCounts['baru'] + $statusCounts['diproses'] + $statusCounts['dikirim'];

$summarySql = "SELECT
                   COUNT(*) AS total,
                   COALESCE(SUM(CASE WHEN p.status = 'selesai' THEN 1 ELSE 0 END), 0) AS selesai_count,
                   COALESCE(SUM(CASE WHEN p.status <> 'dibatalkan' THEN 1 ELSE 0 END), 0) AS non_cancelled_count,
                   COALESCE(SUM(CASE WHEN p.status = 'dibatalkan' THEN 1 ELSE 0 END), 0) AS cancelled_count,
                   COALESCE(SUM(CASE WHEN p.status <> 'dibatalkan' THEN p.total ELSE 0 END), 0) AS revenue,
                   COALESCE(SUM(CASE WHEN p.status = 'dibatalkan' THEN p.total ELSE 0 END), 0) AS cancelled_revenue,
                   COALESCE(SUM(CASE WHEN TRIM(COALESCE(p.catatan, '')) <> '' THEN 1 ELSE 0 END), 0) AS noted_count
               FROM pesanan p
               JOIN toko t ON t.id_toko = p.id_toko
               $whereSql";
$summaryStmt = $koneksi->prepare($summarySql);
if ($params) {
    $summaryStmt->bind_param($types, ...$params);
}
$summaryStmt->execute();
$summaryRow = $summaryStmt->get_result()->fetch_assoc() ?: [];
$totalRows = (int) ($summaryRow['total'] ?? 0);
$selesaiCount = (int) ($summaryRow['selesai_count'] ?? 0);
$nonCancelledCount = (int) ($summaryRow['non_cancelled_count'] ?? 0);
$cancelledCount = (int) ($summaryRow['cancelled_count'] ?? 0);
$filteredRevenue = (int) ($summaryRow['revenue'] ?? 0);
$cancelledRevenue = (int) ($summaryRow['cancelled_revenue'] ?? 0);
$notedCount = (int) ($summaryRow['noted_count'] ?? 0);
$avgOrderValue = $nonCancelledCount > 0 ? (int) round($filteredRevenue / $nonCancelledCount) : 0;
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$buildPageHref = static function (int $targetPage) use ($activeQuery): string {
    $args = $activeQuery;
    if ($targetPage >= 2) {
        $args['page'] = $targetPage;
    }
    return 'pesanan.php' . ($args ? '?' . http_build_query($args) : '');
};

admin_clamp_page_redirect($page, $totalPages, $buildPageHref);

$sql = "SELECT p.*, t.nama_toko, m.nama_mitra, b.metode_pembayaran
        FROM pesanan p
        JOIN toko t ON t.id_toko = p.id_toko
        LEFT JOIN mitra m ON m.id_mitra = p.id_mitra
        LEFT JOIN bayar b ON b.id_metode = p.id_metode
        $whereSql
        ORDER BY $orderSql
        LIMIT ? OFFSET ?";
$stmt = $koneksi->prepare($sql);
$listTypes = $types . 'ii';
$listParams = [...$params, $perPage, $offset];
$stmt->bind_param($listTypes, ...$listParams);
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$allMitra = $koneksi->query('SELECT id_mitra, nama_mitra FROM mitra ORDER BY nama_mitra ASC')->fetch_all(MYSQLI_ASSOC);
$allBayar = $koneksi->query('SELECT id_metode, metode_pembayaran FROM bayar ORDER BY metode_pembayaran ASC')->fetch_all(MYSQLI_ASSOC);
$allToko = $storeScopeId === null
    ? $koneksi->query('SELECT id_toko, nama_toko FROM toko ORDER BY nama_toko ASC')->fetch_all(MYSQLI_ASSOC)
    : [];

$orderIds = array_map(static fn(array $o): int => (int) $o['id_pesanan'], $orders);
$detailsByOrder = fetch_order_details_map($koneksi, $orderIds);

$orderStatusMeta = admin_order_status_meta();
$statusLabels = [
    '' => 'Semua',
    'aktif' => 'Aktif',
];
foreach ($orderStatusMeta as $sKey => $sMeta) {
    $statusLabels[$sKey] = $sMeta['label'];
}
$successMessages = [
    'status' => 'Status pesanan berhasil diperbarui.',
    'bulk_status' => 'Status pesanan terpilih berhasil diperbarui.',
];
$errorMessages = [
    'courier_required' => 'Pilih mitra pengiriman terlebih dahulu sebelum mengubah status menjadi Dikirim.',
    'status_conflict' => 'Status pesanan sudah berubah sebelum aksi diproses. Periksa status terbaru di daftar.',
    'noselection' => 'Pilih minimal satu pesanan terlebih dahulu.',
    'bulk_noop' => 'Tidak ada pesanan terpilih yang memenuhi syarat perubahan status tersebut.',
    'notfound' => 'Pesanan tidak ditemukan.',
];

$exportHref = 'export_csv.php' . ($activeQuery ? '?' . http_build_query($activeQuery) : '');
$exportItemsHref = 'export_csv.php?' . http_build_query(array_merge($activeQuery, ['mode' => 'items']));
$exportCustomersHref = 'export_csv.php?' . http_build_query(array_merge($activeQuery, ['mode' => 'customers']));
$exportStoresHref = 'export_csv.php?' . http_build_query(array_merge($activeQuery, ['mode' => 'stores']));
$todayYmd = date('Y-m-d');
$datePresets = [
    ['label' => 'Hari Ini', 'dari' => $todayYmd, 'sampai' => $todayYmd],
    ['label' => '7 Hari', 'dari' => date('Y-m-d', strtotime('-6 days')), 'sampai' => $todayYmd],
    ['label' => 'Bulan Ini', 'dari' => date('Y-m-01'), 'sampai' => $todayYmd],
];
$itemSummary = fetch_order_item_summary($koneksi, $filters);
$totalItemsSold = array_sum(array_map(static fn(array $r): int => (int) $r['qty_sold'], $itemSummary));
$topFilteredItems = array_slice($itemSummary, 0, 5);
$paymentSummary = fetch_order_payment_summary($koneksi, $filters);
$channelSummary = fetch_order_channel_summary($koneksi, $filters);
$customerSummary = fetch_customer_retention_summary($koneksi, $filters, 0);
$uniqueFilteredCustomers = (int) ($customerSummary['unique_customers'] ?? 0);
$repeatFilteredCustomers = (int) ($customerSummary['repeat_customers'] ?? 0);
$cancelReasons = $cancelledCount > 0 ? fetch_order_cancel_reasons($koneksi, $filters) : [];
$pageTitle = ($statusCounts['baru'] > 0 ? '(' . (int) $statusCounts['baru'] . ' Baru) ' : '') . 'Pesanan – Street Food';

$renderOrderReturnFields = static function () use (
    $statusFilter,
    $storeScopeId,
    $tokoFilter,
    $mitraFilter,
    $bayarFilter,
    $keyword,
    $dateFrom,
    $dateTo,
    $sortFilter,
    $catatanFilter,
    $page
): void {
    echo '<input type="hidden" name="return_status" value="' . e($statusFilter) . '">' . "\n";
    if ($storeScopeId === null && $tokoFilter > 0) {
        echo '<input type="hidden" name="return_toko" value="' . $tokoFilter . '">' . "\n";
    }
    if ($mitraFilter !== '') {
        echo '<input type="hidden" name="return_mitra" value="' . e($mitraFilter) . '">' . "\n";
    }
    if ($bayarFilter !== '') {
        echo '<input type="hidden" name="return_bayar" value="' . e($bayarFilter) . '">' . "\n";
    }
    echo '<input type="hidden" name="return_q" value="' . e($keyword) . '">' . "\n";
    echo '<input type="hidden" name="return_dari" value="' . e($dateFrom) . '">' . "\n";
    echo '<input type="hidden" name="return_sampai" value="' . e($dateTo) . '">' . "\n";
    if ($sortFilter !== '') {
        echo '<input type="hidden" name="return_sort" value="' . e($sortFilter) . '">' . "\n";
    }
    if ($catatanFilter) {
        echo '<input type="hidden" name="return_catatan" value="1">' . "\n";
    }
    echo '<input type="hidden" name="return_page" value="' . $page . '">' . "\n";
};

$renderOrderUpdateForm = static function (array $orderRow, bool $includeQuickBtn = true) use ($allMitra, $renderOrderReturnFields): void {
    $oid = (int) $orderRow['id_pesanan'];
    $currentStatus = (string) ($orderRow['status'] ?? 'baru');
    $currentMitraId = (int) ($orderRow['id_mitra'] ?? 0);
    ?>
    <form action="update_status.php" method="POST" class="d-flex flex-column gap-1">
        <?= csrf_field() ?>
        <input type="hidden" name="id" value="<?= $oid ?>">
        <?php $renderOrderReturnFields(); ?>
        <?php if ($includeQuickBtn) {
            render_order_quick_status_button($orderRow, false, 'align-self-start');
        } ?>
        <div class="d-flex gap-1">
            <select name="status" class="form-select form-select-sm" data-status-select aria-label="Status pesanan #<?= $oid ?>">
                <option value="baru" <?= $currentStatus === 'baru' ? 'selected' : '' ?>>Baru</option>
                <option value="diproses" <?= $currentStatus === 'diproses' ? 'selected' : '' ?>>Diproses</option>
                <option value="dikirim" <?= $currentStatus === 'dikirim' ? 'selected' : '' ?>>Dikirim</option>
                <option value="selesai" <?= $currentStatus === 'selesai' ? 'selected' : '' ?>>Selesai</option>
                <option value="dibatalkan" <?= $currentStatus === 'dibatalkan' ? 'selected' : '' ?>>Dibatalkan</option>
            </select>
            <button type="submit" class="btn btn-sm btn-primary">Simpan</button>
        </div>
        <input type="text" name="alasan_batal" maxlength="255"
            list="cancelReasonPresets"
            value="<?= e($orderRow['alasan_batal'] ?? '') ?>"
            placeholder="Alasan batal (opsional)"
            aria-label="Alasan pembatalan pesanan #<?= $oid ?>"
            class="form-control form-control-sm admin-cancel-reason-input"
            data-cancel-reason
            <?= $currentStatus === 'dibatalkan' ? '' : 'hidden disabled' ?>>
        <select name="id_mitra" class="form-select form-select-sm" aria-label="Mitra pengiriman pesanan #<?= $oid ?>">
            <option value="">Ambil Langsung</option>
            <?php foreach ($allMitra as $m): ?>
            <option value="<?= (int) $m['id_mitra'] ?>" <?= $currentMitraId === (int) $m['id_mitra'] ? 'selected' : '' ?>>
                <?= e($m['nama_mitra']) ?>
            </option>
            <?php endforeach; ?>
        </select>
    </form>
    <?php
};

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>
<main class="main-content">
    <div class="mb-4"><h2 class="fw-bold">STREET FOOD</h2></div>

    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <div class="table-container">
        <div class="table-header">
            <div>
                <h4>Pesanan</h4>
                <div class="d-flex align-items-center gap-2 flex-wrap">
                    <p class="mb-0">Menampilkan <?= number_format(count($orders)) ?> dari <?= number_format($totalRows) ?> pesanan</p>
                    <?php if ($overdueBaruCount > 0):
                        $isOverdueActive = $statusFilter === 'baru' && $sortFilter === 'oldest';
                        $overdueArgs = $activeQuery;
                        if ($isOverdueActive) {
                            unset($overdueArgs['status'], $overdueArgs['sort']);
                        } else {
                            $overdueArgs['status'] = 'baru';
                            $overdueArgs['sort'] = 'oldest';
                        }
                        $overdueHref = 'pesanan.php' . ($overdueArgs ? '?' . http_build_query($overdueArgs) : '');
                    ?>
                    <a href="<?= e($overdueHref) ?>" class="usage-pill usage-pill-warn text-decoration-none<?= $isOverdueActive ? ' is-active-preset' : '' ?>"<?= $isOverdueActive ? ' aria-current="true"' : '' ?> title="<?= $isOverdueActive ? 'Hapus filter antrean menunggu' : 'Filter pesanan baru yang menunggu konfirmasi 15 menit atau lebih' ?>">
                        <i class="fa-solid fa-clock" aria-hidden="true"></i>
                        <span><?= number_format($overdueBaruCount) ?> menunggu ≥ 15 mnt</span>
                    </a>
                    <?php endif; ?>
                </div>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <button type="button" id="printOrdersSummaryBtn" class="btn btn-outline-light">
                    <i class="fa-solid fa-print" aria-hidden="true"></i> Cetak Rekap
                </button>
                <?php if ($storeScopeId === null): ?>
                <a href="<?= e($exportStoresHref) ?>" class="btn btn-outline-secondary">
                    <i class="fa-solid fa-store" aria-hidden="true"></i> Rekap Toko CSV
                </a>
                <?php endif; ?>
                <a href="<?= e($exportItemsHref) ?>" class="btn btn-outline-secondary">
                    <i class="fa-solid fa-list-ol" aria-hidden="true"></i> Rekap Menu CSV
                </a>
                <a href="<?= e($exportCustomersHref) ?>" class="btn btn-outline-secondary">
                    <i class="fa-solid fa-users" aria-hidden="true"></i> Rekap Pelanggan CSV
                </a>
                <a href="<?= e($exportHref) ?>" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Ekspor CSV
                </a>
            </div>
        </div>

        <?php
        $printPeriod = ($dateFrom !== '' || $dateTo !== '')
            ? (($dateFrom !== '' ? $dateFrom : 'Awal') . ' s/d ' . ($dateTo !== '' ? $dateTo : 'Sekarang'))
            : 'Semua Tanggal';
        $printStatusText = $statusFilter !== '' ? ($statusLabels[$statusFilter] ?? $statusFilter) : 'Semua Status';
        $printScopeTitle = 'Street Food Gegerkalong';
        if ($effectiveStoreId !== null) {
            if (!empty($orders[0]['nama_toko'])) {
                $printScopeTitle = (string) $orders[0]['nama_toko'];
            } else {
                foreach ($allToko as $tOpt) {
                    if ((int) $tOpt['id_toko'] === $effectiveStoreId) {
                        $printScopeTitle = (string) $tOpt['nama_toko'];
                        break;
                    }
                }
                if ($printScopeTitle === 'Street Food Gegerkalong') {
                    $scopeNameStmt = $koneksi->prepare('SELECT nama_toko FROM toko WHERE id_toko = ? LIMIT 1');
                    $scopeNameStmt->bind_param('i', $effectiveStoreId);
                    $scopeNameStmt->execute();
                    $scopeNameRow = $scopeNameStmt->get_result()->fetch_assoc();
                    if (!empty($scopeNameRow['nama_toko'])) {
                        $printScopeTitle = (string) $scopeNameRow['nama_toko'];
                    }
                }
            }
        }
        $printMetaParts = [
            'Periode: ' . $printPeriod,
            'Status: ' . $printStatusText,
        ];
        if ($mitraFilter === 'direct') {
            $printMetaParts[] = 'Pengiriman: Ambil Langsung';
        } elseif ($mitraFilter === 'courier') {
            $printMetaParts[] = 'Pengiriman: Mitra Kurir';
        } elseif ($mitraFilter !== '') {
            foreach ($allMitra as $mOpt) {
                if ((int) $mOpt['id_mitra'] === (int) $mitraFilter) {
                    $printMetaParts[] = 'Kurir: ' . (string) $mOpt['nama_mitra'];
                    break;
                }
            }
        }
        if ($bayarFilter === 'none') {
            $printMetaParts[] = 'Pembayaran: Tanpa Metode';
        } elseif ($bayarFilter !== '') {
            foreach ($allBayar as $bOpt) {
                if ((int) $bOpt['id_metode'] === (int) $bayarFilter) {
                    $printMetaParts[] = 'Pembayaran: ' . (string) $bOpt['metode_pembayaran'];
                    break;
                }
            }
        }
        if ($keyword !== '') {
            $printMetaParts[] = 'Kata kunci: ' . $keyword;
        }
        if ($sortFilter !== '') {
            $printMetaParts[] = 'Urutan: ' . ($sortOptions[$sortFilter]['label'] ?? $sortFilter);
        }
        if ($catatanFilter) {
            $printMetaParts[] = 'Filter: Ada Catatan';
        }
        $printMetaParts[] = 'Dicetak: ' . date('d M Y, H:i') . ' WIB';
        ?>
        <div class="orders-print-header" aria-hidden="true">
            <strong>Rekap Kasir &amp; Pesanan – <?= e($printScopeTitle) ?></strong>
            <span><?= e(implode(' · ', $printMetaParts)) ?></span>
        </div>

        <div class="track-auto-refresh admin-auto-refresh mb-3" id="ordersAutoRefreshBar" role="status">
            <span>
                <i class="fa-solid fa-rotate" aria-hidden="true"></i>
                <span id="ordersAutoRefreshText">Memperbarui daftar pesanan otomatis dalam 30 dtk</span>
            </span>
            <button type="button" id="toggleOrdersRefreshBtn" class="track-auto-refresh-btn" aria-pressed="false">Jeda</button>
        </div>

        <div class="order-summary-strip" aria-label="Ringkasan penjualan sesuai filter">
            <div class="order-summary-item">
                <span>Total Pesanan</span>
                <strong><?= number_format($totalRows) ?><?php if ($cancelledCount > 0 && $statusFilter !== 'dibatalkan'): ?> <small class="text-muted fw-normal">(<?= number_format($cancelledCount) ?> batal)</small><?php endif; ?></strong>
            </div>
            <div class="order-summary-item">
                <span>Pesanan Selesai</span>
                <strong><?= number_format($selesaiCount) ?></strong>
            </div>
            <div class="order-summary-item">
                <span>Item Terjual<?= $statusFilter === 'dibatalkan' ? ' (Dibatalkan)' : '' ?></span>
                <strong><?= number_format($totalItemsSold) ?> porsi</strong>
            </div>
            <div class="order-summary-item">
                <?php if ($statusFilter === 'dibatalkan'): ?>
                <span>Nilai Dibatalkan</span>
                <strong>Rp <?= number_format($cancelledRevenue, 0, ',', '.') ?></strong>
                <?php else: ?>
                <span>Omzet (Non-Dibatalkan)</span>
                <strong>Rp <?= number_format($filteredRevenue, 0, ',', '.') ?><?php if ($avgOrderValue > 0): ?> <small class="text-muted fw-normal">· rata-rata Rp <?= number_format($avgOrderValue, 0, ',', '.') ?></small><?php endif; ?></strong>
                <?php endif; ?>
            </div>
            <div class="order-summary-item">
                <span>Pelanggan</span>
                <strong><?= number_format($uniqueFilteredCustomers) ?> unik<?php if ($repeatFilteredCustomers > 0): ?> · <?= number_format($repeatFilteredCustomers) ?> berulang<?php endif; ?></strong>
            </div>
        </div>

        <?php if ($cancelReasons): ?>
        <div class="order-items-summary" aria-label="Alasan pembatalan terbanyak">
            <span class="order-items-summary-label">Alasan batal terbanyak:</span>
            <?php
            foreach ($cancelReasons as $cr):
                $reasonText = (string) $cr['reason'];
                $isReasonActive = $statusFilter === 'dibatalkan'
                    && $keyword !== ''
                    && mb_strtolower($keyword, 'UTF-8') === mb_strtolower($reasonText, 'UTF-8');
                $reasonArgs = $activeQuery;
                $reasonArgs['status'] = 'dibatalkan';
                if ($isReasonActive) {
                    unset($reasonArgs['q']);
                } else {
                    $reasonArgs['q'] = $reasonText;
                }
                $reasonHref = 'pesanan.php?' . http_build_query($reasonArgs);
            ?>
            <a href="<?= e($reasonHref) ?>" class="usage-pill usage-pill-warn text-decoration-none<?= $isReasonActive ? ' is-active-preset' : '' ?>"<?= $isReasonActive ? ' aria-current="true"' : '' ?> title="<?= $isReasonActive ? 'Hapus filter alasan batal ini' : 'Filter pesanan dibatalkan dengan alasan ini' ?>">
                <?= e($reasonText) ?> × <?= number_format((int) $cr['cancel_count']) ?>
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($topFilteredItems): ?>
        <div class="order-items-summary" aria-label="Menu terlaris pada filter aktif">
            <span class="order-items-summary-label">Menu teratas:</span>
            <?php foreach ($topFilteredItems as $item):
                $menuQueryVal = (string) $item['nama_menu'];
                $isMenuActive = $keyword !== '' && mb_strtolower($keyword, 'UTF-8') === mb_strtolower($menuQueryVal, 'UTF-8');
                $menuArgs = $activeQuery;
                if ($isMenuActive) {
                    unset($menuArgs['q']);
                } else {
                    $menuArgs['q'] = $menuQueryVal;
                }
                $menuHref = 'pesanan.php' . ($menuArgs ? '?' . http_build_query($menuArgs) : '');
            ?>
            <a href="<?= e($menuHref) ?>" class="usage-pill text-decoration-none<?= $isMenuActive ? ' is-active-preset' : '' ?>"<?= $isMenuActive ? ' aria-current="true"' : '' ?>>
                <?= e($item['nama_menu']) ?> × <?= number_format((int) $item['qty_sold']) ?>
                (Rp <?= number_format((int) $item['revenue'], 0, ',', '.') ?>)
            </a>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <?php if ($paymentSummary || $channelSummary): ?>
        <div class="order-items-summary" aria-label="Ringkasan pembayaran dan saluran pengiriman">
            <?php if ($paymentSummary): ?>
            <span class="order-items-summary-label">Pembayaran:</span>
            <?php foreach ($paymentSummary as $payRow):
                $payVal = (int) $payRow['id_metode'] > 0 ? (string) (int) $payRow['id_metode'] : 'none';
                $isPayActive = $bayarFilter === $payVal;
                $payArgs = $activeQuery;
                if ($isPayActive) {
                    unset($payArgs['bayar']);
                } else {
                    $payArgs['bayar'] = $payVal;
                }
                $payHref = 'pesanan.php' . ($payArgs ? '?' . http_build_query($payArgs) : '');
            ?>
            <a href="<?= e($payHref) ?>" class="usage-pill text-decoration-none<?= $isPayActive ? ' is-active-preset' : '' ?>"<?= $isPayActive ? ' aria-current="true"' : '' ?>>
                <?= e($payRow['label']) ?> · <?= number_format((int) $payRow['order_count']) ?>
                (Rp <?= number_format((int) $payRow['revenue'], 0, ',', '.') ?>)
            </a>
            <?php endforeach; ?>
            <?php endif; ?>
            <?php if ($channelSummary): ?>
            <span class="order-items-summary-label ms-1">Pengiriman:</span>
            <?php foreach ($channelSummary as $chRow):
                $chVal = $chRow['channel_key'] === 'direct' ? 'direct' : 'courier';
                $isChActive = $mitraFilter === $chVal;
                $chArgs = $activeQuery;
                if ($isChActive) {
                    unset($chArgs['mitra']);
                } else {
                    $chArgs['mitra'] = $chVal;
                }
                $chHref = 'pesanan.php' . ($chArgs ? '?' . http_build_query($chArgs) : '');
            ?>
            <a href="<?= e($chHref) ?>" class="usage-pill text-decoration-none<?= $isChActive ? ' is-active-preset' : '' ?>"<?= $isChActive ? ' aria-current="true"' : '' ?>>
                <?= e($chRow['label']) ?> · <?= number_format((int) $chRow['order_count']) ?>
                (Rp <?= number_format((int) $chRow['revenue'], 0, ',', '.') ?>)
            </a>
            <?php endforeach; ?>
            <?php endif; ?>
        </div>
        <?php endif; ?>

        <div class="status-filter-tabs" role="navigation" aria-label="Filter status pesanan">
            <?php foreach ($statusLabels as $key => $label):
                $countKey = $key === '' ? 'all' : $key;
                $queryArgs = $activeQuery;
                if ($key !== '') {
                    $queryArgs['status'] = $key;
                } else {
                    unset($queryArgs['status']);
                }
                $tabHref = 'pesanan.php' . ($queryArgs ? '?' . http_build_query($queryArgs) : '');
            ?>
            <a href="<?= e($tabHref) ?>" class="status-tab<?= $statusFilter === $key ? ' active' : '' ?>"<?= $statusFilter === $key ? ' aria-current="page"' : '' ?>>
                <span><?= e($label) ?></span>
                <span class="status-tab-count"><?= number_format($statusCounts[$countKey]) ?></span>
            </a>
            <?php endforeach; ?>
        </div>

        <form id="ordersFilterForm" method="GET" class="d-flex gap-2 mb-3 flex-wrap align-items-end">
            <?php if ($statusFilter !== ''): ?>
            <input type="hidden" name="status" value="<?= e($statusFilter) ?>">
            <?php endif; ?>
            <?php if ($catatanFilter): ?>
            <input type="hidden" name="catatan" value="1">
            <?php endif; ?>
            <?php if ($storeScopeId === null): ?>
            <div>
                <label for="filterToko" class="form-label small text-muted mb-1">Toko</label>
                <select id="filterToko" name="toko" class="form-select" style="max-width: 220px;" aria-label="Filter berdasarkan toko">
                    <option value="0">Semua Toko</option>
                    <?php foreach ($allToko as $t): ?>
                    <option value="<?= (int) $t['id_toko'] ?>"<?= $tokoFilter === (int) $t['id_toko'] ? ' selected' : '' ?>>
                        <?= e($t['nama_toko']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div>
                <label for="filterMitra" class="form-label small text-muted mb-1">Pengiriman</label>
                <select id="filterMitra" name="mitra" class="form-select" style="max-width: 190px;" aria-label="Filter berdasarkan mitra pengiriman">
                    <option value="">Semua Pengiriman</option>
                    <option value="direct"<?= $mitraFilter === 'direct' ? ' selected' : '' ?>>Ambil Langsung</option>
                    <option value="courier"<?= $mitraFilter === 'courier' ? ' selected' : '' ?>>Semua Mitra Kurir</option>
                    <?php foreach ($allMitra as $m): ?>
                    <option value="<?= (int) $m['id_mitra'] ?>"<?= $mitraFilter === (string) (int) $m['id_mitra'] ? ' selected' : '' ?>>
                        <?= e($m['nama_mitra']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div>
                <label for="filterBayar" class="form-label small text-muted mb-1">Pembayaran</label>
                <select id="filterBayar" name="bayar" class="form-select" style="max-width: 190px;" aria-label="Filter berdasarkan metode pembayaran">
                    <option value="">Semua Pembayaran</option>
                    <option value="none"<?= $bayarFilter === 'none' ? ' selected' : '' ?>>Tanpa Metode</option>
                    <?php foreach ($allBayar as $b): ?>
                    <option value="<?= (int) $b['id_metode'] ?>"<?= $bayarFilter === (string) (int) $b['id_metode'] ? ' selected' : '' ?>>
                        <?= e($b['metode_pembayaran']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="flex-grow-1" style="min-width: 210px;">
                <input class="form-control" type="search" name="q" maxlength="100" value="<?= e($keyword) ?>" placeholder="<?= $storeScopeId === null ? 'Cari ID (#12), pemesan, telepon, menu, catatan, atau toko...' : 'Cari ID (#12), pemesan, telepon, menu, atau catatan...' ?>" aria-label="Kata kunci pesanan">
            </div>
            <div>
                <label for="filterDari" class="form-label small text-muted mb-1">Dari</label>
                <input id="filterDari" class="form-control" type="date" name="dari" value="<?= e($dateFrom) ?>">
            </div>
            <div>
                <label for="filterSampai" class="form-label small text-muted mb-1">Sampai</label>
                <input id="filterSampai" class="form-control" type="date" name="sampai" value="<?= e($dateTo) ?>">
            </div>
            <div>
                <label for="filterSort" class="form-label small text-muted mb-1">Urutan</label>
                <select id="filterSort" name="sort" class="form-select" style="max-width: 210px;" aria-label="Urutkan pesanan">
                    <?php foreach ($sortOptions as $sKey => $sMeta): ?>
                    <option value="<?= e($sKey) ?>"<?= $sortFilter === $sKey ? ' selected' : '' ?>>
                        <?= e($sMeta['label']) ?>
                    </option>
                    <?php endforeach; ?>
                </select>
            </div>
            <button type="submit" class="btn btn-outline-secondary">Filter</button>
            <?php if ($activeQuery): ?>
            <a href="pesanan.php" class="btn btn-outline-secondary">Reset</a>
            <?php endif; ?>
        </form>

        <div class="date-preset-links mb-3" role="navigation" aria-label="Preset rentang tanggal pesanan">
            <span class="order-items-summary-label">Rentang cepat:</span>
            <?php foreach ($datePresets as $preset):
                $isActivePreset = $dateFrom === $preset['dari'] && $dateTo === $preset['sampai'];
                $presetArgs = $activeQuery;
                if ($isActivePreset) {
                    unset($presetArgs['dari'], $presetArgs['sampai']);
                } else {
                    $presetArgs['dari'] = $preset['dari'];
                    $presetArgs['sampai'] = $preset['sampai'];
                }
                $presetHref = 'pesanan.php' . ($presetArgs ? '?' . http_build_query($presetArgs) : '');
            ?>
            <a href="<?= e($presetHref) ?>" class="usage-pill text-decoration-none<?= $isActivePreset ? ' is-active-preset' : '' ?>"<?= $isActivePreset ? ' aria-current="true"' : '' ?>>
                <?= e($preset['label']) ?>
            </a>
            <?php endforeach; ?>
            <?php if ($notedCount > 0 || $catatanFilter):
                $noteArgs = $activeQuery;
                if ($catatanFilter) {
                    unset($noteArgs['catatan']);
                } else {
                    $noteArgs['catatan'] = '1';
                }
                $noteHref = 'pesanan.php' . ($noteArgs ? '?' . http_build_query($noteArgs) : '');
            ?>
            <a href="<?= e($noteHref) ?>" class="usage-pill text-decoration-none<?= $catatanFilter ? ' is-active-preset' : '' ?>"<?= $catatanFilter ? ' aria-current="true"' : '' ?> title="<?= $catatanFilter ? 'Tampilkan semua pesanan' : 'Filter hanya pesanan yang memiliki catatan pelanggan' ?>">
                <i class="fa-regular fa-note-sticky" aria-hidden="true"></i>
                <span>Ada Catatan (<?= number_format($notedCount) ?>)</span>
            </a>
            <?php endif; ?>
        </div>

        <?php
        $hasActionableOrders = false;
        $hasNewOrders = false;
        $hasDispatchableOrders = false;
        foreach ($orders as $orderRow) {
            $rowStatus = (string) ($orderRow['status'] ?? '');
            if (!in_array($rowStatus, ['selesai', 'dibatalkan'], true)) {
                $hasActionableOrders = true;
            }
            if ($rowStatus === 'baru') {
                $hasNewOrders = true;
            } elseif ($rowStatus === 'diproses' && !empty($orderRow['id_mitra'])) {
                $hasDispatchableOrders = true;
            }
        }
        $showBulkOrders = $hasActionableOrders && !in_array($statusFilter, ['selesai', 'dibatalkan'], true);
        ?>
        <?php if ($showBulkOrders): ?>
        <form id="bulkOrderForm" action="bulk_status.php" method="POST" class="bulk-menu-bar mb-3">
            <?= csrf_field() ?>
            <?php $renderOrderReturnFields(); ?>
            <span class="bulk-menu-count" id="bulkSelectedOrderCount">0 pesanan dipilih</span>
            <div class="d-flex gap-2 flex-wrap">
                <?php if ($hasNewOrders && !in_array($statusFilter, ['diproses', 'dikirim'], true)): ?>
                <button type="submit" name="bulk_status" value="diproses" class="btn btn-sm btn-outline-warning" data-bulk-order-btn disabled>
                    <i class="fa-solid fa-fire-burner" aria-hidden="true"></i> Tandai Diproses
                </button>
                <?php endif; ?>
                <?php if ($hasDispatchableOrders && !in_array($statusFilter, ['baru', 'dikirim'], true) && $mitraFilter !== 'direct'): ?>
                <button type="submit" name="bulk_status" value="dikirim" class="btn btn-sm btn-outline-info" data-bulk-order-btn disabled>
                    <i class="fa-solid fa-motorcycle" aria-hidden="true"></i> Tandai Dikirim
                </button>
                <?php endif; ?>
                <button type="submit" name="bulk_status" value="selesai" class="btn btn-sm btn-outline-success" data-bulk-order-btn disabled>
                    <i class="fa-solid fa-circle-check" aria-hidden="true"></i> Tandai Selesai
                </button>
            </div>
        </form>
        <?php endif; ?>

        <div class="table-responsive">
            <div class="table-scroll">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <?php if ($showBulkOrders): ?>
                            <th class="order-bulk-col" style="width: 38px;">
                                <input type="checkbox" id="selectAllOrders" class="form-check-input" aria-label="Pilih semua pesanan di halaman ini">
                            </th>
                            <?php endif; ?>
                            <th>ID</th>
                            <?php if ($storeScopeId === null): ?>
                            <th>Toko</th>
                            <?php endif; ?>
                            <th>Pemesan</th>
                            <th>Item</th>
                            <th>Total</th>
                            <th>Status</th>
                            <th>Waktu</th>
                            <th>Detail</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php $customerWaByOrder = []; ?>
                    <?php foreach ($orders as $order):
                        $oid = (int) $order['id_pesanan'];
                        $details = $detailsByOrder[$oid] ?? [];
                        $itemCount = array_sum(array_map(static fn(array $d): int => (int) $d['jumlah'], $details));
                        $customerWaUrl = whatsapp_url(
                            $order['no_telepon'] ?? null,
                            format_order_whatsapp_message($order, $details, false)
                        );
                        $customerWaByOrder[$oid] = $customerWaUrl;
                    ?>
                        <tr>
                            <?php if ($showBulkOrders): ?>
                            <td class="order-bulk-col">
                                <?php $orderBulkStatus = (string) ($order['status'] ?? ''); ?>
                                <?php if (!in_array($orderBulkStatus, ['selesai', 'dibatalkan'], true)): ?>
                                <input type="checkbox" name="ids[]" value="<?= $oid ?>" form="bulkOrderForm"
                                    class="form-check-input order-bulk-checkbox"
                                    data-status="<?= e($orderBulkStatus) ?>"
                                    data-has-mitra="<?= !empty($order['id_mitra']) ? '1' : '0' ?>"
                                    aria-label="Pilih pesanan #<?= $oid ?>">
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td>#<?= $oid ?></td>
                            <?php if ($storeScopeId === null): ?>
                            <td>
                                <a href="<?= e('pesanan.php?' . http_build_query(array_merge($activeQuery, ['toko' => (int) $order['id_toko']]))) ?>" class="review-store-link" title="Filter pesanan toko ini"><?= e($order['nama_toko']) ?></a>
                            </td>
                            <?php endif; ?>
                            <td><?php render_order_customer_summary($order, $customerWaUrl); ?></td>
                            <td>
                                <div><?= number_format($itemCount) ?> item</div>
                                <?php $itemPreview = format_order_items_preview($details); ?>
                                <?php if ($itemPreview !== ''): ?>
                                <small class="text-muted order-items-preview"><?= e($itemPreview) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div>Rp <?= number_format((int) $order['total'], 0, ',', '.') ?></div>
                                <?php
                                $payText = trim((string) ($order['metode_pembayaran'] ?? ''));
                                $courierText = !empty($order['nama_mitra']) ? (string) $order['nama_mitra'] : 'Ambil Langsung';
                                $metaLine = $payText !== '' ? ($payText . ' · ' . $courierText) : $courierText;
                                ?>
                                <small class="text-muted"><?= e($metaLine) ?></small>
                                <?php render_order_courier_quick_links($order, true); ?>
                            </td>
                            <td>
                                <div class="d-flex flex-column gap-2">
                                    <div class="d-flex align-items-center gap-2 flex-wrap">
                                        <?php $rowStatusMeta = $orderStatusMeta[$order['status']] ?? ['label' => $order['status'], 'class' => 'order-status-baru']; ?>
                                        <span class="order-status-badge <?= e($rowStatusMeta['class']) ?>">
                                            <?= e($rowStatusMeta['label']) ?>
                                        </span>
                                        <?= order_wait_badge_html($order) ?>
                                    </div>
                                    <?php if ($order['status'] === 'dibatalkan' && !empty($order['alasan_batal'])): ?>
                                    <small class="order-cancel-note"><?= e($order['alasan_batal']) ?></small>
                                    <?php endif; ?>
                                    <?php $renderOrderUpdateForm($order, true); ?>
                                </div>
                            </td>
                            <td>
                                <div><?= e(date('d/m/Y H:i', strtotime($order['tanggal_pesanan']))) ?></div>
                                <?php if (!empty($order['status_updated_at'])): ?>
                                <small class="text-muted">Update: <?= e(date('d/m H:i', strtotime((string) $order['status_updated_at']))) ?></small>
                                <?php endif; ?>
                            </td>
                            <td>
                                <button type="button" class="btn btn-detail" data-bs-toggle="modal" data-bs-target="#order<?= $oid ?>">
                                    <i class="fa-solid fa-circle-info" aria-hidden="true"></i> Detail
                                </button>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$orders): ?>
                        <tr><td colspan="<?= 7 + ($showBulkOrders ? 1 : 0) + ($storeScopeId === null ? 1 : 0) ?>" class="text-center">Belum ada pesanan yang sesuai filter.</td></tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php render_admin_pagination($page, $totalPages, $buildPageHref, 'Navigasi halaman pesanan'); ?>
    </div>
    <datalist id="cancelReasonPresets">
        <option value="Stok menu habis">
        <option value="Toko sedang tutup / antrean penuh">
        <option value="Pembeli tidak dapat dihubungi">
        <option value="Permintaan pembeli">
    </datalist>
</main>

<?php foreach ($orders as $order):
    $oid = (int) $order['id_pesanan'];
    $details = $detailsByOrder[$oid] ?? [];
?>
<div class="modal fade" id="order<?= $oid ?>" tabindex="-1" aria-labelledby="orderTitle<?= $oid ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header">
                <h5 class="modal-title" id="orderTitle<?= $oid ?>">Pesanan #<?= $oid ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between align-items-center mb-2">
                    <strong><?= e($order['nama_toko']) ?></strong>
                    <?php $modalStatusMeta = $orderStatusMeta[$order['status']] ?? ['label' => $order['status'], 'class' => 'order-status-baru']; ?>
                    <span class="order-status-badge <?= e($modalStatusMeta['class']) ?>">
                        <?= e($modalStatusMeta['label']) ?>
                    </span>
                </div>
                <?php
                $customerTelUrl = tel_url($order['no_telepon'] ?? null);
                ?>
                <p class="mb-1">
                    <strong><?= e($order['nama_pemesan']) ?></strong> ·
                    <?php if ($customerTelUrl !== null): ?>
                    <a href="<?= e($customerTelUrl) ?>" class="review-store-link"><?= e($order['no_telepon']) ?></a>
                    <?php else: ?>
                    <?= e($order['no_telepon']) ?>
                    <?php endif; ?>
                </p>
                <p class="text-muted small mb-1"><?= e(date('d M Y, H:i', strtotime($order['tanggal_pesanan']))) ?> WIB</p>
                <?php if (!empty($order['status_updated_at'])): ?>
                <p class="text-muted small mb-3">Status diperbarui: <?= e(date('d M Y, H:i', strtotime($order['status_updated_at']))) ?> WIB</p>
                <?php else: ?>
                <div class="mb-3"></div>
                <?php endif; ?>
                <?php if ($order['status'] === 'dibatalkan' && !empty($order['alasan_batal'])): ?>
                <div class="admin-alert-error mb-3" role="note">
                    <i class="fa-solid fa-ban" aria-hidden="true"></i>
                    <span><strong>Alasan Pembatalan:</strong> <?= e($order['alasan_batal']) ?></span>
                </div>
                <?php endif; ?>
                <?php foreach ($details as $d): ?>
                <div class="d-flex justify-content-between border-bottom py-2">
                    <div>
                        <div><?= e($d['nama_menu']) ?> × <?= (int) $d['jumlah'] ?></div>
                        <small class="text-muted">@ Rp <?= number_format((int) $d['harga_satuan'], 0, ',', '.') ?></small>
                    </div>
                    <strong>Rp <?= number_format((int) $d['subtotal'], 0, ',', '.') ?></strong>
                </div>
                <?php endforeach; ?>
                <div class="d-flex justify-content-between pt-3 fw-bold">
                    <span>Total</span>
                    <span>Rp <?= number_format((int) $order['total'], 0, ',', '.') ?></span>
                </div>
                <p class="mt-3 mb-1"><strong>Pembayaran:</strong> <?= e($order['metode_pembayaran'] ?: '-') ?></p>
                <p class="mb-1"><strong>Mitra Pengiriman:</strong> <?= e($order['nama_mitra'] ?: 'Ambil Langsung / Pesan di Tempat') ?></p>
                <?php if (!empty($order['alamat_pengiriman'])):
                    $orderMapsUrl = google_maps_search_url($order['alamat_pengiriman']);
                ?>
                <p class="mb-1">
                    <strong>Alamat Pengantaran:</strong> <?= e($order['alamat_pengiriman']) ?>
                    <button type="button" class="btn-copy-code ms-1" data-copy-text="<?= e($order['alamat_pengiriman']) ?>">Salin</button>
                    <?php if ($orderMapsUrl !== null): ?>
                    <a href="<?= e($orderMapsUrl) ?>" target="_blank" rel="noopener" class="courier-map-link ms-1">
                        <i class="fa-solid fa-location-dot" aria-hidden="true"></i> Maps
                    </a>
                    <?php endif; ?>
                </p>
                <?php endif; ?>
                <p class="mb-0"><strong>Catatan:</strong> <?= e($order['catatan'] ?: '-') ?></p>
                <?php $customerWaUrl = $customerWaByOrder[$oid] ?? null; ?>
                <div class="d-flex gap-2 flex-wrap mt-3 order-modal-actions">
                    <?php if (in_array($order['status'], ['baru', 'diproses', 'dikirim'], true)): ?>
                    <form action="update_status.php" method="POST" style="display:inline">
                        <?= csrf_field() ?>
                        <input type="hidden" name="id" value="<?= $oid ?>">
                        <?php $renderOrderReturnFields(); ?>
                        <?php render_order_quick_status_button($order); ?>
                    </form>
                    <?php endif; ?>
                    <?php if ($customerWaUrl !== null): ?>
                    <a href="<?= e($customerWaUrl) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-whatsapp">
                        <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat Pelanggan (WA)
                    </a>
                    <?php endif; ?>
                    <button type="button" class="btn btn-sm btn-outline-light btn-print-order">
                        <i class="fa-solid fa-print" aria-hidden="true"></i> Cetak Struk
                    </button>
                </div>
                <div class="order-modal-update-box mt-3">
                    <div class="small fw-semibold mb-2">Perbarui Status &amp; Kurir</div>
                    <?php $renderOrderUpdateForm($order, false); ?>
                </div>
                <?php if (!empty($order['id_mitra']) && !empty($order['delivery_token']) && $order['status'] !== 'dibatalkan'):
                    $courierPath = app_url('public/kurir.php?token=' . urlencode((string) $order['delivery_token']));
                    $courierWaText = format_courier_dispatch_whatsapp($order, $courierPath);
                ?>
                <div class="courier-copy-box mt-3">
                    <label class="form-label small fw-semibold mb-1" for="courierLink<?= $oid ?>">Tautan Konfirmasi Kurir</label>
                    <div class="d-flex gap-2 flex-wrap">
                        <input id="courierLink<?= $oid ?>" type="text" class="form-control form-control-sm courier-link-input"
                            value="<?= e($courierPath) ?>" data-courier-path="<?= e($courierPath) ?>" readonly>
                        <button type="button" class="btn btn-sm btn-outline-warning btn-copy-courier" data-target="courierLink<?= $oid ?>">
                            <i class="fa-regular fa-copy" aria-hidden="true"></i> Salin
                        </button>
                        <a href="<?= e($courierPath) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-light">
                            Buka
                        </a>
                        <a href="<?= e(whatsapp_share_url($courierWaText)) ?>" target="_blank" rel="noopener"
                            class="btn btn-sm btn-whatsapp btn-wa-courier"
                            data-courier-path="<?= e($courierPath) ?>">
                            <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Kirim ke Kurir
                        </a>
                    </div>
                </div>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<script src="<?= e(app_url('public/assets/js/receipt.js?v=' . asset_version())) ?>"></script>
<script>
(() => {
    const statusSyncByForm = new Map();
    document.querySelectorAll('[data-status-select]').forEach((select) => {
        const form = typeof select.closest === 'function' ? select.closest('form') : null;
        const reasonInput = form && typeof form.querySelector === 'function' ? form.querySelector('[data-cancel-reason]') : null;
        const mitraSelect = form && typeof form.querySelector === 'function' ? form.querySelector('select[name="id_mitra"]') : null;
        const syncFormFields = () => {
            if (reasonInput) {
                const isCancelled = select.value === 'dibatalkan';
                reasonInput.hidden = !isCancelled;
                reasonInput.disabled = !isCancelled;
            }
            if (mitraSelect && typeof mitraSelect.setCustomValidity === 'function') {
                const missingCourier = select.value === 'dikirim' && mitraSelect.value === '';
                mitraSelect.setCustomValidity(
                    missingCourier ? 'Pilih mitra pengiriman terlebih dahulu sebelum mengubah status menjadi Dikirim.' : ''
                );
            }
        };
        if (form) statusSyncByForm.set(form, syncFormFields);
        select.addEventListener('change', () => {
            syncFormFields();
            if (select.value === 'dibatalkan' && reasonInput && typeof reasonInput.focus === 'function') {
                reasonInput.focus();
            }
        });
        if (mitraSelect) mitraSelect.addEventListener('change', syncFormFields);
        if (form && typeof form.addEventListener === 'function') {
            form.addEventListener('submit', (e) => {
                if (e && e.submitter && e.submitter.name === 'quick_status') {
                    if (mitraSelect && typeof mitraSelect.setCustomValidity === 'function') {
                        mitraSelect.setCustomValidity('');
                    }
                    return;
                }
                syncFormFields();
                if (mitraSelect && select.value === 'dikirim' && mitraSelect.value === '') {
                    e.preventDefault();
                    if (typeof form.reportValidity === 'function') form.reportValidity();
                }
            });
        }
        syncFormFields();
    });

    const inputs = document.querySelectorAll('.courier-link-input[data-courier-path]');
    inputs.forEach((input) => {
        try {
            input.value = new URL(input.dataset.courierPath, window.location.origin).href;
        } catch (_) {}
    });

    document.querySelectorAll('.btn-wa-courier[data-courier-path]').forEach((link) => {
        try {
            const path = link.dataset.courierPath;
            const fullUrl = new URL(path, window.location.origin).href;
            if (link.href && path) {
                link.href = link.href.replace(encodeURIComponent(path), encodeURIComponent(fullUrl));
            }
        } catch (_) {}
    });

    document.querySelectorAll('.btn-print-order').forEach((btn) => {
        btn.addEventListener('click', () => window.print());
    });
    document.getElementById('printOrdersSummaryBtn')?.addEventListener('click', () => window.print());

    let hasBulkSelection = false;
    let renderRefreshState = () => {};

    const selectAllOrders = document.getElementById('selectAllOrders');
    const orderBulkBoxes = Array.from(document.querySelectorAll('.order-bulk-checkbox'));
    const bulkOrderCountEl = document.getElementById('bulkSelectedOrderCount');
    const bulkOrderButtons = Array.from(document.querySelectorAll('[data-bulk-order-btn]'));
    if (selectAllOrders && bulkOrderCountEl) {
        const syncBulkOrders = () => {
            const checkedBoxes = orderBulkBoxes.filter((b) => b.checked);
            const checked = checkedBoxes.length;
            bulkOrderCountEl.textContent = `${checked} pesanan dipilih`;
            const eligibleByAction = {
                diproses: checkedBoxes.some((b) => b.dataset && b.dataset.status === 'baru'),
                dikirim: checkedBoxes.some((b) => b.dataset && b.dataset.status === 'diproses' && b.dataset.hasMitra === '1'),
                selesai: checkedBoxes.some((b) => b.dataset && ['baru', 'diproses', 'dikirim'].includes(b.dataset.status || '')),
            };
            bulkOrderButtons.forEach((btn) => {
                btn.disabled = checked === 0 || !eligibleByAction[btn.value];
            });
            selectAllOrders.checked = orderBulkBoxes.length > 0 && checked === orderBulkBoxes.length;
            selectAllOrders.indeterminate = checked > 0 && checked < orderBulkBoxes.length;
            hasBulkSelection = checked > 0;
            renderRefreshState();
        };
        selectAllOrders.addEventListener('change', () => {
            orderBulkBoxes.forEach((b) => { b.checked = selectAllOrders.checked; });
            syncBulkOrders();
        });
        orderBulkBoxes.forEach((b) => b.addEventListener('change', syncBulkOrders));
        if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
            window.addEventListener('pageshow', syncBulkOrders);
        }
        syncBulkOrders();
    }

    if (typeof window !== 'undefined' && typeof window.streetfoodBindAdminAutoRefresh === 'function') {
        let isTableDirty = false;
        let isModalDirty = false;
        let openModals = 0;

        renderRefreshState = window.streetfoodBindAdminAutoRefresh({
            barId: 'ordersAutoRefreshBar',
            textId: 'ordersAutoRefreshText',
            btnId: 'toggleOrdersRefreshBtn',
            pauseKey: 'streetfood_orders_autorefresh_paused',
            idleLabel: 'Memperbarui daftar pesanan otomatis',
            getPauseReason: () => {
                const isDirty = isTableDirty || isModalDirty;
                if (openModals > 0) return 'Auto-refresh dijeda saat detail terbuka';
                if (hasBulkSelection && !isDirty) return 'Auto-refresh dijeda saat pesanan dipilih';
                if (isDirty) return 'Auto-refresh dijeda karena ada perubahan belum disimpan';
                return '';
            },
            onResume: () => {
                isTableDirty = false;
                isModalDirty = false;
            },
        });

        const markTableDirty = () => {
            isTableDirty = true;
            renderRefreshState();
        };
        const markModalDirty = () => {
            isModalDirty = true;
            renderRefreshState();
        };
        document.querySelectorAll('.custom-table form select, .custom-table form input, #ordersFilterForm select, #ordersFilterForm input').forEach((field) => {
            field.addEventListener('change', markTableDirty);
            field.addEventListener('input', markTableDirty);
        });
        document.querySelectorAll('.order-modal-update-box form select, .order-modal-update-box form input').forEach((field) => {
            field.addEventListener('change', markModalDirty);
            field.addEventListener('input', markModalDirty);
        });

        document.addEventListener('show.bs.modal', () => {
            openModals++;
            renderRefreshState();
        });
        document.addEventListener('hidden.bs.modal', (e) => {
            openModals = Math.max(0, openModals - 1);
            const modalEl = e && e.target ? e.target : null;
            const modalForm = modalEl && typeof modalEl.querySelector === 'function'
                ? modalEl.querySelector('.order-modal-update-box form')
                : null;
            if (modalForm) {
                if (typeof modalForm.reset === 'function') modalForm.reset();
                const syncFn = statusSyncByForm.get(modalForm);
                if (syncFn) syncFn();
            }
            isModalDirty = false;
            renderRefreshState();
        });

        renderRefreshState();
    }
})();
</script>

<?php include '../../app/views/layout/footer.php'; ?>
