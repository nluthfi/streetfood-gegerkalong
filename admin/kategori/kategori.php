<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
require_once '../../app/config/database.php';

$result = $koneksi->query(
    'SELECT k.id_kategori, k.kategori_makanan,
            COUNT(m.id_menu) AS jumlah_menu,
            COALESCE(SUM(CASE WHEN m.is_available = 1 THEN 1 ELSE 0 END), 0) AS jumlah_tersedia
     FROM kategori k
     LEFT JOIN menu m ON m.id_kategori = k.id_kategori
     GROUP BY k.id_kategori, k.kategori_makanan
     ORDER BY k.id_kategori ASC'
);
$categories = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
$soldOutCatCount = 0;
$emptyCatCount = 0;
foreach ($categories as $catRow) {
    $catMenuCnt = (int) ($catRow['jumlah_menu'] ?? 0);
    $catAvailCnt = (int) ($catRow['jumlah_tersedia'] ?? 0);
    if ($catMenuCnt === 0) {
        $emptyCatCount++;
    } elseif ($catAvailCnt === 0) {
        $soldOutCatCount++;
    }
}

$salesByCat = [];
$salesRes = $koneksi->query(
    "SELECT m.id_kategori,
            COALESCE(SUM(dp.jumlah), 0) AS qty_sold,
            COALESCE(SUM(dp.subtotal), 0) AS revenue
     FROM detail_pesanan dp
     JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
     JOIN menu m ON m.id_menu = dp.id_menu
     WHERE p.status <> 'dibatalkan' AND m.id_kategori IS NOT NULL
     GROUP BY m.id_kategori"
);
if ($salesRes) {
    foreach ($salesRes->fetch_all(MYSQLI_ASSOC) as $sRow) {
        $salesByCat[(int) $sRow['id_kategori']] = [
            'qty_sold' => (int) ($sRow['qty_sold'] ?? 0),
            'revenue' => (int) ($sRow['revenue'] ?? 0),
        ];
    }
}

if (($_GET['export'] ?? '') === 'csv') {
    $rows = array_map(static function (array $row) use ($salesByCat): array {
        $catId = (int) $row['id_kategori'];
        $sales = $salesByCat[$catId] ?? ['qty_sold' => 0, 'revenue' => 0];
        return [
            '#' . $catId,
            (string) $row['kategori_makanan'],
            (string) (int) $row['jumlah_menu'],
            (string) (int) $row['jumlah_tersedia'],
            (string) $sales['qty_sold'],
            (string) $sales['revenue'],
        ];
    }, $categories);
    output_csv_download(
        'rekap-kategori-' . date('Ymd-His') . '.csv',
        ['ID Kategori', 'Kategori Makanan', 'Total Menu', 'Menu Tersedia', 'Terjual (Porsi)', 'Total Penjualan (Rp)'],
        $rows
    );
}

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
include '../../app/views/layout/alerts.php';

$successMessages = [
    'tambah' => 'Data kategori berhasil ditambahkan.',
    'edit' => 'Data kategori berhasil diperbarui.',
    'hapus' => 'Data kategori berhasil dihapus.',
];
$errorMessages = [
    'used' => 'Kategori tidak dapat dihapus karena masih digunakan oleh menu.',
    'notfound' => 'Data kategori tidak ditemukan.',
];
?>

<main class="main-content">
    <div class="mb-4">
        <h2 class="fw-bold">STREET FOOD</h2>
    </div>

    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <div class="table-container">
        <div class="table-header">
            <div>
                <h4>Data Kategori</h4>
                <p>Kategori makanan yang tersedia (<?= number_format(count($categories)) ?> kategori)</p>
            </div>

            <div class="d-flex gap-2 flex-wrap align-items-center">
                <?php if ($soldOutCatCount > 0): ?>
                <a href="<?= e(app_url('admin/menu/menu.php?status=habis')) ?>" class="usage-pill usage-pill-warn text-decoration-none">
                    <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>
                    <span><?= number_format($soldOutCatCount) ?> kategori semua menu habis</span>
                </a>
                <?php endif; ?>
                <?php if ($emptyCatCount > 0): ?>
                <span class="usage-pill">
                    <i class="fa-regular fa-folder-open" aria-hidden="true"></i>
                    <span><?= number_format($emptyCatCount) ?> kategori kosong</span>
                </span>
                <?php endif; ?>
                <a href="kategori.php?export=csv" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Rekap Kategori CSV
                </a>
                <a href="tambah_kategori.php" class="btn btn-primary">
                    <i class="fa-solid fa-plus" aria-hidden="true"></i>
                    Tambah Data
                </a>
            </div>
        </div>

        <div class="table-responsive">
            <div class="table-scroll">
                <table class="custom-table">
                    <thead>
                        <tr>
                            <th>No</th>
                            <th>Kategori Makanan</th>
                            <th>Menu (Tersedia / Total)</th>
                            <th>Terjual &amp; Omzet</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($categories as $index => $row):
                            $idKategori = (int) $row['id_kategori'];
                            $jumlahMenu = (int) $row['jumlah_menu'];
                            $jumlahTersedia = (int) $row['jumlah_tersedia'];
                            $catSales = $salesByCat[$idKategori] ?? ['qty_sold' => 0, 'revenue' => 0];
                        ?>
                        <tr>
                            <td><?= $index + 1 ?></td>
                            <td><?= e($row['kategori_makanan']) ?></td>
                            <td>
                                <?php if ($jumlahMenu > 0): ?>
                                <a href="<?= e(app_url('admin/menu/menu.php?kategori=' . $idKategori)) ?>" class="usage-pill<?= $jumlahTersedia === 0 ? ' usage-pill-warn' : '' ?> text-decoration-none" title="<?= e($jumlahTersedia === 0 ? 'Semua menu di kategori ini sedang habis' : 'Lihat menu di kategori ini') ?>">
                                    <?= number_format($jumlahTersedia) ?> / <?= number_format($jumlahMenu) ?> menu
                                </a>
                                <?php else: ?>
                                <span class="usage-pill">0 menu</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($catSales['qty_sold'] > 0): ?>
                                <a href="<?= e(app_url('admin/menu/menu.php?' . http_build_query(['kategori' => $idKategori, 'sort' => 'terlaris']))) ?>" class="review-store-link" title="Lihat menu terlaris di kategori ini">
                                    <?= number_format($catSales['qty_sold']) ?> porsi · Rp <?= number_format($catSales['revenue'], 0, ',', '.') ?>
                                </a>
                                <?php else: ?>
                                <span class="text-muted">0 porsi</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="d-flex gap-1">
                                    <a href="edit_kategori.php?id=<?= $idKategori ?>" class="btn-action edit" aria-label="Edit kategori <?= e($row['kategori_makanan']) ?>">
                                        <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                                    </a>
                                    <form action="hapus_kategori.php" method="POST" style="display:inline" onsubmit="return confirm('Yakin ingin menghapus data ini?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $idKategori ?>">
                                        <button type="submit" class="btn-action delete" aria-label="Hapus kategori <?= e($row['kategori_makanan']) ?>">
                                            <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (!$categories): ?>
                        <tr>
                            <td colspan="5" class="text-center">Belum ada data kategori.</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>
