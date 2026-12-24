<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
include '../../app/config/database.php';
include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
include '../../app/views/layout/alerts.php';
include '../../app/views/layout/media.php';
require_once __DIR__ . '/../pesanan/_filters.php';

$result = $koneksi->query(
    'SELECT m.id_mitra, m.nama_mitra, m.logo, COUNT(tm.id_toko) AS jumlah_toko
     FROM mitra m
     LEFT JOIN toko_mitra tm ON tm.id_mitra = m.id_mitra
     GROUP BY m.id_mitra, m.nama_mitra, m.logo
     ORDER BY m.nama_mitra ASC, m.id_mitra ASC'
);
$mitras = $result ? $result->fetch_all(MYSQLI_ASSOC) : [];
$mitraPerfById = [];
foreach (fetch_mitra_delivery_summary($koneksi, build_order_filters(null, [])) as $perfRow) {
    $mitraPerfById[(int) $perfRow['id_mitra']] = $perfRow;
}
$storesWithoutMitra = (int) ($koneksi->query(
    'SELECT COUNT(*) AS cnt FROM toko t WHERE NOT EXISTS (SELECT 1 FROM toko_mitra tm WHERE tm.id_toko = t.id_toko)'
)->fetch_assoc()['cnt'] ?? 0);

$successMessages = [
    'tambah' => 'Data mitra berhasil ditambahkan.',
    'edit' => 'Data mitra berhasil diperbarui.',
    'hapus' => 'Data mitra berhasil dihapus.',
];
$errorMessages = [
    'used' => 'Mitra tidak dapat dihapus karena masih digunakan oleh toko atau riwayat pesanan.',
    'notfound' => 'Data mitra tidak ditemukan.',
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
                <h4>Data Mitra</h4>
                <p>Mitra Street Food yang tersedia (<?= number_format(count($mitras)) ?> mitra)</p>
            </div>

            <div class="d-flex gap-2 flex-wrap align-items-center">
                <?php if ($storesWithoutMitra > 0): ?>
                <a href="<?= e(app_url('admin/toko/toko.php?mitra=none')) ?>" class="usage-pill usage-pill-warn text-decoration-none">
                    <i class="fa-solid fa-motorcycle" aria-hidden="true"></i>
                    <span><?= number_format($storesWithoutMitra) ?> toko tanpa mitra</span>
                </a>
                <?php endif; ?>
                <a href="<?= e(app_url('admin/pesanan/export_csv.php?mode=mitra')) ?>" class="btn btn-outline-success">
                    <i class="fa-solid fa-file-csv" aria-hidden="true"></i> Rekap Antar CSV
                </a>
                <a href="tambah_mitra.php" class="btn btn-primary">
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
                            <th>Logo</th>
                            <th>Nama Mitra</th>
                            <th>Digunakan</th>
                            <th>Antar (Selesai / Total)</th>
                            <th>Rata-rata Selesai</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>

                    <tbody>
                        <?php foreach ($mitras as $index => $row):
                            $idMitra = (int) $row['id_mitra'];
                            $jumlahToko = (int) $row['jumlah_toko'];
                            $perf = $mitraPerfById[$idMitra] ?? null;
                            $completedDeliv = (int) ($perf['completed_deliveries'] ?? 0);
                            $totalDeliv = (int) ($perf['total_deliveries'] ?? 0);
                        ?>
                        <tr>
                            <td><?= $index + 1 ?></td>
                            <td>
                                <?php render_logo_thumbnail($row['logo'] ?? '', 'Logo ' . $row['nama_mitra'], 'fa-building-columns'); ?>
                            </td>
                            <td><?= e($row['nama_mitra']) ?></td>
                            <td>
                                <?php if ($jumlahToko > 0): ?>
                                <a href="<?= e(app_url('admin/toko/toko.php?' . http_build_query(['mitra' => $idMitra]))) ?>" class="usage-pill" title="Lihat toko yang bermitra ini"><?= number_format($jumlahToko) ?> toko</a>
                                <?php else: ?>
                                <span class="usage-pill">0 toko</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($totalDeliv > 0): ?>
                                <a href="<?= e(app_url('admin/pesanan/pesanan.php?' . http_build_query(['mitra' => $idMitra]))) ?>" class="review-store-link">
                                    <?= number_format($completedDeliv) ?> / <?= number_format($totalDeliv) ?> antar
                                </a>
                                <?php else: ?>
                                <span class="text-muted">0 antar</span>
                                <?php endif; ?>
                            </td>
                            <td><?= e(format_duration_minutes($perf['avg_minutes'] ?? null)) ?></td>
                            <td>
                                <div class="d-flex gap-1">
                                    <a href="edit_mitra.php?id=<?= $idMitra ?>" class="btn-action edit" aria-label="Edit mitra <?= e($row['nama_mitra']) ?>">
                                        <i class="fa-solid fa-pen-to-square" aria-hidden="true"></i>
                                    </a>
                                    <form action="hapus_mitra.php" method="POST" style="display:inline" onsubmit="return confirm('Yakin ingin menghapus data ini?')">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="id" value="<?= $idMitra ?>">
                                        <button type="submit" class="btn-action delete" aria-label="Hapus mitra <?= e($row['nama_mitra']) ?>">
                                            <i class="fa-solid fa-trash" aria-hidden="true"></i>
                                        </button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                        <?php endforeach; ?>
                        <?php if (!$mitras): ?>
                        <tr>
                            <td colspan="7" class="text-center">Belum ada data mitra.</td>
                        </tr>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>
