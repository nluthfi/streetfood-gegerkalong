<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';
require_once __DIR__ . '/_filters.php';

$storeScopeId = current_user_store_id();
$activeMenuFilters = menu_return_params($_GET, $storeScopeId);
$page = (int) ($activeMenuFilters['page'] ?? 1);
$perPage = 50;
$offset = ($page - 1) * $perPage;
$keyword = (string) ($activeMenuFilters['q'] ?? '');
$tokoFilter = $storeScopeId ?? (int) ($activeMenuFilters['toko'] ?? 0);
$kategoriFilter = (int) ($activeMenuFilters['kategori'] ?? 0);
$rasaFilter = (int) ($activeMenuFilters['rasa'] ?? 0);
$statusFilter = (string) ($activeMenuFilters['status'] ?? '');
$fotoFilter = (string) ($activeMenuFilters['foto'] ?? '');
$menuSortOptions = menu_sort_options();
$sortFilter = (string) ($activeMenuFilters['sort'] ?? '');

$stores = $storeScopeId === null
    ? $koneksi->query('SELECT id_toko, nama_toko FROM toko ORDER BY nama_toko ASC')->fetch_all(MYSQLI_ASSOC)
    : [];
$categories = $koneksi->query('SELECT id_kategori, kategori_makanan FROM kategori ORDER BY kategori_makanan ASC')->fetch_all(MYSQLI_ASSOC);
$rasas = $koneksi->query('SELECT id_rasa, nama_rasa FROM rasa ORDER BY nama_rasa ASC')->fetch_all(MYSQLI_ASSOC);

$where = [];
$params = [];
$types = '';

if ($tokoFilter > 0) {
    $where[] = 'm.id_toko = ?';
    $params[] = $tokoFilter;
    $types .= 'i';
}
if ($kategoriFilter > 0) {
    $where[] = 'm.id_kategori = ?';
    $params[] = $kategoriFilter;
    $types .= 'i';
}
if ($rasaFilter > 0) {
    $where[] = 'EXISTS (SELECT 1 FROM menu_rasa mr WHERE mr.id_menu = m.id_menu AND mr.id_rasa = ?)';
    $params[] = $rasaFilter;
    $types .= 'i';
}
if ($statusFilter === 'tersedia') {
    $where[] = 'm.is_available = 1';
} elseif ($statusFilter === 'habis') {
    $where[] = 'm.is_available = 0';
}
if ($fotoFilter === 'kosong') {
    $where[] = "TRIM(COALESCE(m.foto_menu, '')) = ''";
}
if ($keyword !== '') {
    $like = "%{$keyword}%";
    $where[] = '(m.nama_menu LIKE ? OR m.deskripsi LIKE ? OR t.nama_toko LIKE ?)';
    $params[] = $like;
    $params[] = $like;
    $params[] = $like;
    $types .= 'sss';
}

$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';
$orderSql = $menuSortOptions[$sortFilter]['sql'];

if (($_GET['export'] ?? '') === 'csv') {
    $exportSql = "SELECT m.id_menu, m.nama_menu, m.harga, m.is_available, m.deskripsi,
                         k.kategori_makanan, t.nama_toko,
                         (SELECT COALESCE(SUM(dp.jumlah), 0)
                          FROM detail_pesanan dp
                          JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
                          WHERE dp.id_menu = m.id_menu AND p.status <> 'dibatalkan') AS qty_sold
                  FROM menu m
                  LEFT JOIN kategori k ON k.id_kategori = m.id_kategori
                  LEFT JOIN toko t ON t.id_toko = m.id_toko
                  $whereSql
                  ORDER BY $orderSql";
    $exportStmt = $koneksi->prepare($exportSql);
    if ($params) {
        $exportStmt->bind_param($types, ...$params);
    }
    $exportStmt->execute();
    $exportRows = $exportStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $rows = array_map(static fn(array $mRow): array => [
        '#' . (int) $mRow['id_menu'],
        (string) $mRow['nama_menu'],
        (string) ($mRow['nama_toko'] ?? '-'),
        (string) ($mRow['kategori_makanan'] ?? '-'),
        (string) (int) $mRow['harga'],
        (int) ($mRow['is_available'] ?? 1) === 1 ? 'Tersedia' : 'Habis',
        (string) (int) ($mRow['qty_sold'] ?? 0),
        (string) ($mRow['deskripsi'] ?? ''),
    ], $exportRows);
    output_csv_download(
        'daftar-menu-' . date('Ymd-His') . '.csv',
        ['ID Menu', 'Nama Menu', 'Toko', 'Kategori', 'Harga', 'Ketersediaan', 'Terjual', 'Deskripsi'],
        $rows
    );
}

$countSql = "SELECT COUNT(*) AS total
             FROM menu m
             LEFT JOIN toko t ON t.id_toko = m.id_toko
             $whereSql";
$countStmt = $koneksi->prepare($countSql);
if ($params) {
    $countStmt->bind_param($types, ...$params);
}
$countStmt->execute();
$totalRows = (int) ($countStmt->get_result()->fetch_assoc()['total'] ?? 0);
$totalPages = max(1, (int) ceil($totalRows / $perPage));

$buildPageHref = static function (int $targetPage) use ($activeMenuFilters): string {
    $args = $activeMenuFilters;
    if ($targetPage >= 2) {
        $args['page'] = $targetPage;
    } else {
        unset($args['page']);
    }
    return 'menu.php' . ($args ? '?' . http_build_query($args) : '');
};

admin_clamp_page_redirect($page, $totalPages, $buildPageHref);

$listSql = "SELECT m.id_menu, m.id_toko, m.id_kategori, m.nama_menu, m.foto_menu, m.deskripsi, m.harga, m.is_available,
                   k.kategori_makanan, t.nama_toko
            FROM menu m
            LEFT JOIN kategori k ON k.id_kategori = m.id_kategori
            LEFT JOIN toko t ON t.id_toko = m.id_toko
            $whereSql
            ORDER BY $orderSql
            LIMIT ? OFFSET ?";
$stmt = $koneksi->prepare($listSql);
$listTypes = $types . 'ii';
$listParams = [...$params, $perPage, $offset];
$stmt->bind_param($listTypes, ...$listParams);
$stmt->execute();
$menus = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$rasaByMenu = [];
$soldByMenu = [];
if ($menus) {
    $menuIds = array_map(static fn(array $m): int => (int) $m['id_menu'], $menus);
    $placeholders = implode(',', array_fill(0, count($menuIds), '?'));
    $rasaTypes = str_repeat('i', count($menuIds));
    $rasaStmt = $koneksi->prepare(
        "SELECT mr.id_menu, r.nama_rasa
         FROM menu_rasa mr
         JOIN rasa r ON r.id_rasa = mr.id_rasa
         WHERE mr.id_menu IN ($placeholders)
         ORDER BY r.nama_rasa ASC"
    );
    $rasaStmt->bind_param($rasaTypes, ...$menuIds);
    $rasaStmt->execute();
    foreach ($rasaStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $rRow) {
        $rasaByMenu[(int) $rRow['id_menu']][] = $rRow['nama_rasa'];
    }

    $soldStmt = $koneksi->prepare(
        "SELECT dp.id_menu, COALESCE(SUM(dp.jumlah), 0) AS qty_sold
         FROM detail_pesanan dp
         JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
         WHERE dp.id_menu IN ($placeholders) AND p.status <> 'dibatalkan'
         GROUP BY dp.id_menu"
    );
    $soldStmt->bind_param($rasaTypes, ...$menuIds);
    $soldStmt->execute();
    foreach ($soldStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $sRow) {
        $soldByMenu[(int) $sRow['id_menu']] = (int) $sRow['qty_sold'];
    }
}

if ($tokoFilter > 0) {
    $availStmt = $koneksi->prepare(
        "SELECT COUNT(*) AS all_cnt,
                COALESCE(SUM(CASE WHEN is_available = 1 THEN 1 ELSE 0 END), 0) AS tersedia_cnt,
                COALESCE(SUM(CASE WHEN is_available = 0 THEN 1 ELSE 0 END), 0) AS habis_cnt,
                COALESCE(SUM(CASE WHEN TRIM(COALESCE(foto_menu, '')) = '' THEN 1 ELSE 0 END), 0) AS no_photo_cnt
         FROM menu
         WHERE id_toko = ?"
    );
    $availStmt->bind_param('i', $tokoFilter);
    $availStmt->execute();
    $availRow = $availStmt->get_result()->fetch_assoc() ?: [];
} else {
    $availRow = $koneksi->query(
        "SELECT COUNT(*) AS all_cnt,
                COALESCE(SUM(CASE WHEN is_available = 1 THEN 1 ELSE 0 END), 0) AS tersedia_cnt,
                COALESCE(SUM(CASE WHEN is_available = 0 THEN 1 ELSE 0 END), 0) AS habis_cnt,
                COALESCE(SUM(CASE WHEN TRIM(COALESCE(foto_menu, '')) = '' THEN 1 ELSE 0 END), 0) AS no_photo_cnt
         FROM menu"
    )->fetch_assoc() ?: [];
}
$noPhotoCount = (int) ($availRow['no_photo_cnt'] ?? 0);
$menuStatusTabs = [
    '' => ['label' => 'Semua', 'count' => (int) ($availRow['all_cnt'] ?? 0)],
    'tersedia' => ['label' => 'Tersedia', 'count' => (int) ($availRow['tersedia_cnt'] ?? 0)],
    'habis' => ['label' => 'Habis', 'count' => (int) ($availRow['habis_cnt'] ?? 0)],
];
$menuTabBaseArgs = $activeMenuFilters;
unset($menuTabBaseArgs['status'], $menuTabBaseArgs['page']);

$successMessages = [
    'tambah' => 'Data menu berhasil ditambahkan.',
    'edit' => 'Data menu berhasil diperbarui.',
    'hapus' => 'Data menu berhasil dihapus.',
    'availability' => 'Status ketersediaan menu berhasil diperbarui.',
    'bulk_availability' => 'Status ketersediaan menu terpilih berhasil diperbarui.',
];
$errorMessages = [
    'used' => 'Menu tidak dapat dihapus karena tercatat dalam riwayat pesanan.',
    'notfound' => 'Data menu tidak ditemukan.',
    'noselection' => 'Pilih minimal satu menu terlebih dahulu.',
    'bulk_noop' => 'Tidak ada menu terpilih yang mengalami perubahan status.',
];

$addMenuHref = 'tambah_menu.php' . ($activeMenuFilters ? '?' . http_build_query($activeMenuFilters) : '');
$exportMenuArgs = $activeMenuFilters;
unset($exportMenuArgs['page']);
$exportMenuHref = 'menu.php?' . http_build_query(array_merge($exportMenuArgs, ['export' => 'csv']));

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>
<main class="main-content">
    <div class="mb-4"><h2 class="fw-bold">STREET FOOD</h2></div>

    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <div class="table-container">
        <div class="table-header">
            <div>
                <h4>Data Menu</h4>
                <p>Menampilkan <?= number_format(count($menus)) ?> dari <?= number_format($totalRows) ?> menu (<?= $perPage ?> per halaman)</p>
            </div>
            <div class="d-flex gap-2 flex-wrap">
                <a class="btn btn-outline-success" href="<?= e($exportMenuHref) ?>">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Ekspor CSV
                </a>
                <a class="btn btn-primary" href="<?= e($addMenuHref) ?>">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i> Tambah Data
                </a>
            </div>
        </div>

        <div class="status-filter-tabs" role="navigation" aria-label="Filter ketersediaan menu">
            <?php foreach ($menuStatusTabs as $tabKey => $tabMeta):
                $tabArgs = $menuTabBaseArgs;
                if ($tabKey !== '') {
                    $tabArgs['status'] = $tabKey;
                }
                $tabHref = 'menu.php' . ($tabArgs ? '?' . http_build_query($tabArgs) : '');
            ?>
            <a href="<?= e($tabHref) ?>" class="status-tab<?= $statusFilter === $tabKey ? ' active' : '' ?>"<?= $statusFilter === $tabKey ? ' aria-current="page"' : '' ?>>
                <span><?= e($tabMeta['label']) ?></span>
                <span class="status-tab-count"><?= number_format($tabMeta['count']) ?></span>
            </a>
            <?php endforeach; ?>
        </div>

        <form method="GET" class="d-flex gap-2 mb-3 flex-wrap">
            <?php if ($fotoFilter === 'kosong'): ?>
            <input type="hidden" name="foto" value="kosong">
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
            <select name="kategori" class="form-select" style="max-width: 210px;" aria-label="Filter berdasarkan kategori">
                <option value="0">Semua Kategori</option>
                <?php foreach ($categories as $cat):
                    $cid = (int) $cat['id_kategori'];
                ?>
                <option value="<?= $cid ?>"<?= $kategoriFilter === $cid ? ' selected' : '' ?>>
                    <?= e($cat['kategori_makanan']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select name="rasa" class="form-select" style="max-width: 170px;" aria-label="Filter berdasarkan rasa">
                <option value="0">Semua Rasa</option>
                <?php foreach ($rasas as $rasaOpt):
                    $rid = (int) $rasaOpt['id_rasa'];
                ?>
                <option value="<?= $rid ?>"<?= $rasaFilter === $rid ? ' selected' : '' ?>>
                    <?= e(ucfirst((string) $rasaOpt['nama_rasa'])) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <select name="status" class="form-select" style="max-width: 180px;" aria-label="Filter ketersediaan menu">
                <option value="">Semua Status</option>
                <option value="tersedia"<?= $statusFilter === 'tersedia' ? ' selected' : '' ?>>Tersedia</option>
                <option value="habis"<?= $statusFilter === 'habis' ? ' selected' : '' ?>>Habis</option>
            </select>
            <select name="sort" class="form-select" style="max-width: 190px;" aria-label="Urutkan menu">
                <?php foreach ($menuSortOptions as $sortKey => $sortMeta): ?>
                <option value="<?= e($sortKey) ?>"<?= $sortFilter === $sortKey ? ' selected' : '' ?>>
                    Urut: <?= e($sortMeta['label']) ?>
                </option>
                <?php endforeach; ?>
            </select>
            <input class="form-control flex-grow-1" style="min-width: 200px;" type="search" name="q" maxlength="100" value="<?= e($keyword) ?>" placeholder="<?= $storeScopeId === null ? 'Cari nama menu, deskripsi, atau toko...' : 'Cari nama menu atau deskripsi...' ?>">
            <button type="submit" class="btn btn-outline-secondary">Filter</button>
            <?php if (($storeScopeId === null && $tokoFilter > 0) || $kategoriFilter > 0 || $rasaFilter > 0 || $statusFilter !== '' || $fotoFilter !== '' || $sortFilter !== '' || $keyword !== ''): ?>
            <a href="menu.php" class="btn btn-outline-secondary">Reset</a>
            <?php endif; ?>
        </form>

        <?php if ($noPhotoCount > 0 || $fotoFilter === 'kosong'):
            $noPhotoArgs = $activeMenuFilters;
            unset($noPhotoArgs['page']);
            if ($fotoFilter === 'kosong') {
                unset($noPhotoArgs['foto']);
            } else {
                $noPhotoArgs['foto'] = 'kosong';
            }
            $noPhotoHref = 'menu.php' . ($noPhotoArgs ? '?' . http_build_query($noPhotoArgs) : '');
        ?>
        <div class="date-preset-links mb-3" role="navigation" aria-label="Triase kelengkapan foto menu">
            <span class="order-items-summary-label">Kelengkapan:</span>
            <a href="<?= e($noPhotoHref) ?>" class="usage-pill usage-pill-warn text-decoration-none<?= $fotoFilter === 'kosong' ? ' is-active-preset' : '' ?>"<?= $fotoFilter === 'kosong' ? ' aria-current="true"' : '' ?> title="<?= $fotoFilter === 'kosong' ? 'Tampilkan semua menu' : 'Filter menu yang belum memiliki foto' ?>">
                <i class="fa-regular fa-image" aria-hidden="true"></i>
                <span>Belum Ada Foto (<?= number_format($noPhotoCount) ?>)</span>
            </a>
        </div>
        <?php endif; ?>

        <?php
        $hasAvailableMenus = false;
        $hasUnavailableMenus = false;
        foreach ($menus as $menuRow) {
            if ((int) ($menuRow['is_available'] ?? 1) === 1) {
                $hasAvailableMenus = true;
            } else {
                $hasUnavailableMenus = true;
            }
        }
        $showBulkMenus = $menus !== [];
        ?>
        <?php if ($showBulkMenus): ?>
        <form id="bulkMenuForm" action="bulk_availability.php" method="POST" class="bulk-menu-bar mb-3">
            <?= csrf_field() ?>
            <?php render_menu_return_fields($activeMenuFilters); ?>
            <span class="bulk-menu-count" id="bulkSelectedCount">0 menu dipilih</span>
            <div class="d-flex gap-2 flex-wrap">
                <?php if ($hasUnavailableMenus && $statusFilter !== 'tersedia'): ?>
                <button type="submit" name="availability" value="1" class="btn btn-sm btn-outline-success" data-bulk-btn disabled>
                    <i class="fa-solid fa-check" aria-hidden="true"></i> Tandai Tersedia
                </button>
                <?php endif; ?>
                <?php if ($hasAvailableMenus && $statusFilter !== 'habis'): ?>
                <button type="submit" name="availability" value="0" class="btn btn-sm btn-outline-warning" data-bulk-btn disabled>
                    <i class="fa-solid fa-ban" aria-hidden="true"></i> Tandai Habis
                </button>
                <?php endif; ?>
            </div>
        </form>
        <?php endif; ?>

        <div class="table-responsive">
            <div class="table-scroll">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <?php if ($showBulkMenus): ?>
                            <th style="width: 38px;">
                                <input type="checkbox" id="selectAllMenus" class="form-check-input" aria-label="Pilih semua menu di halaman ini">
                            </th>
                            <?php endif; ?>
                            <th>No</th>
                            <th>Nama Menu</th>
                            <th>Kategori</th>
                            <th>Harga</th>
                            <?php if ($storeScopeId === null): ?>
                            <th>Toko</th>
                            <?php endif; ?>
                            <th>Status</th>
                            <th>Detail</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                    <?php foreach ($menus as $i => $row):
                        $mid = (int) $row['id_menu'];
                        $isAvailable = (int) ($row['is_available'] ?? 1) === 1;
                    ?>
                        <tr>
                            <?php if ($showBulkMenus): ?>
                            <td>
                                <input type="checkbox" name="ids[]" value="<?= $mid ?>" form="bulkMenuForm"
                                    class="form-check-input menu-bulk-checkbox"
                                    data-available="<?= $isAvailable ? '1' : '0' ?>"
                                    aria-label="Pilih <?= e($row['nama_menu']) ?>">
                            </td>
                            <?php endif; ?>
                            <td><?= $offset + $i + 1 ?></td>
                            <td>
                                <div><?= e($row['nama_menu']) ?></div>
                                <?php
                                $rowSold = $soldByMenu[$mid] ?? 0;
                                $rowRasas = $rasaByMenu[$mid] ?? [];
                                $rowHasPhoto = trim((string) ($row['foto_menu'] ?? '')) !== '';
                                $metaNotes = [];
                                if ($rowSold > 0) {
                                    $metaNotes[] = number_format($rowSold) . ' terjual';
                                }
                                if ($rowRasas) {
                                    $metaNotes[] = implode(', ', array_map('ucfirst', $rowRasas));
                                }
                                ?>
                                <?php if ($metaNotes): ?>
                                <small class="text-muted"><?= e(implode(' · ', $metaNotes)) ?></small>
                                <?php endif; ?>
                                <?php if (!$rowHasPhoto): ?>
                                <div class="mt-1">
                                    <a href="<?= e('edit_menu.php?' . http_build_query(array_merge(['id' => $mid], $activeMenuFilters))) ?>" class="usage-pill usage-pill-warn text-decoration-none" title="Unggah foto untuk menu ini">Belum ada foto</a>
                                </div>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if (!empty($row['id_kategori']) && !empty($row['kategori_makanan'])):
                                    $katFilterArgs = $activeMenuFilters;
                                    unset($katFilterArgs['page']);
                                    $katFilterArgs['kategori'] = (int) $row['id_kategori'];
                                ?>
                                <a href="<?= e('menu.php?' . http_build_query($katFilterArgs)) ?>" class="custom-badge text-decoration-none" title="Filter kategori <?= e($row['kategori_makanan']) ?>"><?= e($row['kategori_makanan']) ?></a>
                                <?php else: ?>
                                <span class="custom-badge"><?= e($row['kategori_makanan'] ?: '-') ?></span>
                                <?php endif; ?>
                            </td>
                            <td>Rp <?= number_format((int) $row['harga'], 0, ',', '.') ?></td>
                            <?php if ($storeScopeId === null): ?>
                            <td>
                                <?php if (!empty($row['id_toko'])): ?>
                                <a href="<?= e(app_url('public/page_menu.php?id_toko=' . (int) $row['id_toko'])) ?>" target="_blank" rel="noopener" class="review-store-link">
                                    <?= e($row['nama_toko']) ?>
                                </a>
                                <?php else: ?>
                                <span>-</span>
                                <?php endif; ?>
                            </td>
                            <?php endif; ?>
                            <td>
                                <form action="toggle_availability.php" method="POST" style="display:inline">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= $mid ?>">
                                    <?php render_menu_return_fields($activeMenuFilters); ?>
                                    <button type="submit"
                                        class="order-status-badge <?= $isAvailable ? 'order-status-selesai' : 'order-status-dibatalkan' ?> border-0"
                                        style="cursor:pointer"
                                        title="Klik untuk ubah ketersediaan"
                                        aria-label="Ubah status <?= e($row['nama_menu']) ?> (saat ini <?= $isAvailable ? 'Tersedia' : 'Habis' ?>)">
                                        <?= $isAvailable ? 'Tersedia' : 'Habis' ?>
                                    </button>
                                </form>
                            </td>
                            <td>
                                <button type="button" class="btn btn-detail" data-bs-toggle="modal" data-bs-target="#detail<?= $mid ?>">
                                    <i class="fa-solid fa-circle-info" aria-hidden="true"></i> Detail
                                </button>
                            </td>
                            <td>
                                <a href="<?= e('edit_menu.php?' . http_build_query(array_merge(['id' => $mid], $activeMenuFilters))) ?>" class="btn-action edit" aria-label="Edit <?= e($row['nama_menu']) ?>">
                                    <i class="fa-solid fa-pen" aria-hidden="true"></i>
                                </a>
                                <a href="<?= e('tambah_menu.php?' . http_build_query(array_merge(['copy' => $mid], $activeMenuFilters))) ?>" class="btn-action copy" title="Duplikat menu" aria-label="Duplikat <?= e($row['nama_menu']) ?>">
                                    <i class="fa-regular fa-copy" aria-hidden="true"></i>
                                </a>
                                <form action="hapus_menu.php" method="POST" style="display:inline" onsubmit="return confirm('Yakin ingin menghapus data ini?')">
                                    <?= csrf_field() ?>
                                    <input type="hidden" name="id" value="<?= $mid ?>">
                                    <?php render_menu_return_fields($activeMenuFilters); ?>
                                    <button type="submit" class="btn-action delete" aria-label="Hapus <?= e($row['nama_menu']) ?>">
                                        <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                    </button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if (!$menus): ?>
                        <tr>
                            <td colspan="<?= ($showBulkMenus ? 1 : 0) + ($storeScopeId === null ? 8 : 7) ?>" class="text-center">Tidak ada menu ditemukan.</td>
                        </tr>
                    <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php render_admin_pagination($page, $totalPages, $buildPageHref, 'Navigasi halaman menu'); ?>
    </div>
</main>

<?php foreach ($menus as $row):
    $mid = (int) $row['id_menu'];
    $rasas = $rasaByMenu[$mid] ?? [];
?>
<div class="modal fade" id="detail<?= $mid ?>" tabindex="-1" aria-labelledby="menuTitle<?= $mid ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="menuTitle<?= $mid ?>">Detail Menu</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <div class="modal-body">
                <?php if (!empty($row['foto_menu'])): ?>
                <div class="text-center mb-3">
                    <img src="<?= e(asset_url($row['foto_menu'], 'makanan')) ?>" width="140" height="140"
                        style="object-fit:cover;border-radius:12px"
                        alt="<?= e($row['nama_menu']) ?>" loading="lazy"
                        onerror="this.style.display='none'">
                </div>
                <?php endif; ?>
                <div class="detail-item">
                    <span class="detail-label">Nama Menu</span>
                    <span class="detail-value"><?= e($row['nama_menu']) ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Deskripsi</span>
                    <span class="detail-value"><?= e(trim((string) $row['deskripsi']) ?: '-') ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Harga</span>
                    <span class="detail-value">Rp <?= number_format((int) $row['harga'], 0, ',', '.') ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Kategori</span>
                    <span class="detail-value"><?= e($row['kategori_makanan'] ?: '-') ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Toko</span>
                    <span class="detail-value"><?= e($row['nama_toko'] ?: '-') ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Ketersediaan</span>
                    <span class="detail-value"><?= (int) ($row['is_available'] ?? 1) === 1 ? 'Tersedia' : 'Habis' ?></span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Terjual</span>
                    <span class="detail-value"><?= number_format($soldByMenu[$mid] ?? 0) ?> porsi</span>
                </div>
                <div class="detail-item">
                    <span class="detail-label">Rasa</span>
                    <div class="d-flex gap-2 flex-wrap">
                        <?php if ($rasas): ?>
                            <?php foreach ($rasas as $rasaName): ?>
                            <span class="custom-badge"><?= e(ucfirst($rasaName)) ?></span>
                            <?php endforeach; ?>
                        <?php else: ?>
                            <span class="text-muted">-</span>
                        <?php endif; ?>
                    </div>
                </div>
                <div class="d-flex gap-2 flex-wrap mt-3">
                    <a href="<?= e('edit_menu.php?' . http_build_query(array_merge(['id' => $mid], $activeMenuFilters))) ?>" class="btn btn-sm btn-outline-primary">
                        <i class="fa-solid fa-pen" aria-hidden="true"></i> Edit Menu
                    </a>
                    <a href="<?= e('tambah_menu.php?' . http_build_query(array_merge(['copy' => $mid], $activeMenuFilters))) ?>" class="btn btn-sm btn-outline-secondary">
                        <i class="fa-regular fa-copy" aria-hidden="true"></i> Duplikat
                    </a>
                    <?php if (!empty($row['id_toko'])): ?>
                    <a href="<?= e(app_url('public/page_menu.php?id_toko=' . (int) $row['id_toko'])) ?>" target="_blank" rel="noopener" class="btn btn-sm btn-outline-light">
                        <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> Lihat Etalase
                    </a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>
</div>
<?php endforeach; ?>

<script>
(() => {
    const selectAll = document.getElementById('selectAllMenus');
    const boxes = Array.from(document.querySelectorAll('.menu-bulk-checkbox'));
    const countEl = document.getElementById('bulkSelectedCount');
    const buttons = Array.from(document.querySelectorAll('[data-bulk-btn]'));
    if (!selectAll || !countEl) return;

    const sync = () => {
        const checkedBoxes = boxes.filter((b) => b.checked);
        const checked = checkedBoxes.length;
        countEl.textContent = `${checked} menu dipilih`;
        const canEnableAvail = checkedBoxes.some((b) => b.dataset && b.dataset.available === '0');
        const canDisableAvail = checkedBoxes.some((b) => b.dataset && b.dataset.available === '1');
        buttons.forEach((btn) => {
            if (btn.value === '1') btn.disabled = !canEnableAvail;
            else if (btn.value === '0') btn.disabled = !canDisableAvail;
            else btn.disabled = checked === 0;
        });
        selectAll.checked = boxes.length > 0 && checked === boxes.length;
        selectAll.indeterminate = checked > 0 && checked < boxes.length;
    };

    selectAll.addEventListener('change', () => {
        boxes.forEach((b) => { b.checked = selectAll.checked; });
        sync();
    });
    boxes.forEach((b) => b.addEventListener('change', sync));
    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        window.addEventListener('pageshow', sync);
    }
    sync();
})();
</script>

<?php include '../../app/views/layout/footer.php'; ?>
