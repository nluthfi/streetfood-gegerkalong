<?php
require_once '../app/config/app.php';
require_admin();

include '../app/views/layout/header.php';
include '../app/views/layout/sidebar.php';
include '../app/views/layout/alerts.php';
include '../app/config/database.php';

$storeScopeId = current_user_store_id();
$storeName = '';
$storePaused = false;
$storeIsOpen = null;

if ($storeScopeId !== null) {
    $storeStmt = $koneksi->prepare('SELECT nama_toko, jam_buka, jam_tutup, is_paused FROM toko WHERE id_toko = ? LIMIT 1');
    $storeStmt->bind_param('i', $storeScopeId);
    $storeStmt->execute();
    $storeRow = $storeStmt->get_result()->fetch_assoc() ?: [];
    $storeName = (string) ($storeRow['nama_toko'] ?? 'Toko Saya');
    $storePaused = (int) ($storeRow['is_paused'] ?? 0) === 1;
    $storeIsOpen = is_store_open($storeRow['jam_buka'] ?? null, $storeRow['jam_tutup'] ?? null, null, $storePaused);

    $statsStmt = $koneksi->prepare("
        SELECT
            0 AS total_mitra,
            1 AS total_toko,
            (SELECT COUNT(*) FROM menu WHERE id_toko = ?) AS total_menu,
            0 AS total_pembayaran,
            (SELECT COUNT(*) FROM review WHERE id_toko = ?) AS total_ulasan
    ");
    $statsStmt->bind_param('ii', $storeScopeId, $storeScopeId);
    $statsStmt->execute();
    $stats = $statsStmt->get_result()->fetch_assoc();

    $orderStmt = $koneksi->prepare("
        SELECT
            COUNT(*) AS total_pesanan,
            COALESCE(SUM(CASE WHEN status = 'baru' THEN 1 ELSE 0 END), 0) AS pesanan_baru,
            COALESCE(SUM(CASE WHEN status IN ('baru', 'diproses', 'dikirim') THEN 1 ELSE 0 END), 0) AS pesanan_aktif,
            COALESCE(SUM(CASE WHEN status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS total_pendapatan
        FROM pesanan
        WHERE id_toko = ?
    ");
    $orderStmt->bind_param('i', $storeScopeId);
    $orderStmt->execute();
    $orderStats = $orderStmt->get_result()->fetch_assoc();

    $recentStmt = $koneksi->prepare("
        SELECT p.id_pesanan, p.nama_pemesan, p.no_telepon, p.total, p.status, p.tanggal_pesanan, t.nama_toko
        FROM pesanan p
        JOIN toko t ON t.id_toko = p.id_toko
        WHERE p.id_toko = ?
        ORDER BY p.tanggal_pesanan DESC, p.id_pesanan DESC
        LIMIT 8
    ");
    $recentStmt->bind_param('i', $storeScopeId);
    $recentStmt->execute();
    $recentOrders = $recentStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $topMenuStmt = $koneksi->prepare("
        SELECT dp.id_menu, dp.nama_menu, t.nama_toko,
               SUM(dp.jumlah) AS qty_sold,
               SUM(dp.subtotal) AS revenue
        FROM detail_pesanan dp
        JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
        JOIN toko t ON t.id_toko = p.id_toko
        WHERE p.status <> 'dibatalkan' AND p.id_toko = ?
        GROUP BY dp.id_menu, dp.nama_menu, t.nama_toko
        ORDER BY qty_sold DESC, revenue DESC
        LIMIT 5
    ");
    $topMenuStmt->bind_param('i', $storeScopeId);
    $topMenuStmt->execute();
    $topMenus = $topMenuStmt->get_result()->fetch_all(MYSQLI_ASSOC);
} else {
    $stats = $koneksi->query("
        SELECT
            (SELECT COUNT(*) FROM mitra) AS total_mitra,
            (SELECT COUNT(*) FROM toko) AS total_toko,
            (SELECT COUNT(*) FROM menu) AS total_menu,
            (SELECT COUNT(*) FROM bayar) AS total_pembayaran,
            (SELECT COUNT(*) FROM review) AS total_ulasan
    ")->fetch_assoc();

    $orderStats = $koneksi->query("
        SELECT
            COUNT(*) AS total_pesanan,
            COALESCE(SUM(CASE WHEN status = 'baru' THEN 1 ELSE 0 END), 0) AS pesanan_baru,
            COALESCE(SUM(CASE WHEN status IN ('baru', 'diproses', 'dikirim') THEN 1 ELSE 0 END), 0) AS pesanan_aktif,
            COALESCE(SUM(CASE WHEN status <> 'dibatalkan' THEN total ELSE 0 END), 0) AS total_pendapatan
        FROM pesanan
    ")->fetch_assoc();

    $recentOrders = $koneksi->query("
        SELECT p.id_pesanan, p.nama_pemesan, p.no_telepon, p.total, p.status, p.tanggal_pesanan, t.nama_toko
        FROM pesanan p
        JOIN toko t ON t.id_toko = p.id_toko
        ORDER BY p.tanggal_pesanan DESC, p.id_pesanan DESC
        LIMIT 8
    ")->fetch_all(MYSQLI_ASSOC);

    $topMenus = $koneksi->query("
        SELECT dp.id_menu, dp.nama_menu, t.nama_toko,
               SUM(dp.jumlah) AS qty_sold,
               SUM(dp.subtotal) AS revenue
        FROM detail_pesanan dp
        JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
        JOIN toko t ON t.id_toko = p.id_toko
        WHERE p.status <> 'dibatalkan'
        GROUP BY dp.id_menu, dp.nama_menu, t.nama_toko
        ORDER BY qty_sold DESC, revenue DESC
        LIMIT 5
    ")->fetch_all(MYSQLI_ASSOC);
}

$statusMeta = [
    'baru' => ['label' => 'Baru', 'class' => 'order-status-baru'],
    'diproses' => ['label' => 'Diproses', 'class' => 'order-status-diproses'],
    'dikirim' => ['label' => 'Dikirim', 'class' => 'order-status-diproses'],
    'selesai' => ['label' => 'Selesai', 'class' => 'order-status-selesai'],
    'dibatalkan' => ['label' => 'Dibatalkan', 'class' => 'order-status-dibatalkan'],
];
$successMessages = [
    'store_status' => 'Status operasional toko berhasil diperbarui.',
];
$errorMessages = [
    'forbidden' => 'Anda tidak memiliki akses ke halaman tersebut.',
];
?>

<main class="main-content dashboard-page">
    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <section class="dashboard-hero">
        <div class="dashboard-hero-inner">
            <div>
                <h1><?= $storeScopeId !== null ? e($storeName) : 'Dashboard Admin' ?></h1>
                <p><?= $storeScopeId !== null ? 'Kelola menu, profil toko, dan pesanan masuk untuk toko Anda' : 'Kelola data Street Food Gegerkalong, pesanan masuk, dan katalog kuliner' ?></p>
                <?php if ($storeScopeId !== null): ?>
                <div class="mt-2">
                    <?php if ($storePaused): ?>
                    <span class="order-status-badge order-status-dibatalkan">Tutup Sementara (Tidak Menerima Pesanan)</span>
                    <?php elseif ($storeIsOpen === true): ?>
                    <span class="order-status-badge order-status-selesai">Toko Sedang Buka</span>
                    <?php elseif ($storeIsOpen === false): ?>
                    <span class="order-status-badge order-status-baru">Tutup (Di Luar Jam Operasional)</span>
                    <?php endif; ?>
                </div>
                <?php endif; ?>
            </div>
            <div class="dashboard-quick-actions">
                <a href="<?= app_url('admin/pesanan/pesanan.php') ?>" class="btn btn-primary">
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

    <div class="dashboard-stats">
        <article class="dashboard-card<?= (int) $orderStats['pesanan_baru'] > 0 ? ' dashboard-card-highlight' : '' ?>">
            <div>
                <h6>Pesanan Baru</h6>
                <h3><?= number_format((int) $orderStats['pesanan_baru']) ?></h3>
                <span class="dashboard-card-sub"><?= number_format((int) $orderStats['pesanan_aktif']) ?> pesanan aktif</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-bell" aria-hidden="true"></i>
            </div>
        </article>

        <article class="dashboard-card">
            <div>
                <h6>Total Pesanan</h6>
                <h3><?= number_format((int) $orderStats['total_pesanan']) ?></h3>
                <span class="dashboard-card-sub">Semua status pesanan</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-receipt" aria-hidden="true"></i>
            </div>
        </article>

        <article class="dashboard-card">
            <div>
                <h6>Total Pendapatan</h6>
                <h3>Rp <?= number_format((int) $orderStats['total_pendapatan'], 0, ',', '.') ?></h3>
                <span class="dashboard-card-sub">Tidak termasuk dibatalkan</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-sack-dollar" aria-hidden="true"></i>
            </div>
        </article>

        <?php if ($storeScopeId === null): ?>
        <a href="<?= app_url('admin/ulasan/ulasan.php') ?>" class="dashboard-card dashboard-card-link">
            <div>
                <h6>Total Ulasan</h6>
                <h3><?= number_format((int) $stats['total_ulasan']) ?></h3>
                <span class="dashboard-card-sub">Kelola ulasan pelanggan</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-star" aria-hidden="true"></i>
            </div>
        </a>

        <article class="dashboard-card">
            <div>
                <h6>Total Toko</h6>
                <h3><?= number_format((int) $stats['total_toko']) ?></h3>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-store" aria-hidden="true"></i>
            </div>
        </article>
        <?php else: ?>
        <article class="dashboard-card">
            <div>
                <h6>Total Ulasan</h6>
                <h3><?= number_format((int) $stats['total_ulasan']) ?></h3>
                <span class="dashboard-card-sub">Ulasan pelanggan toko</span>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-star" aria-hidden="true"></i>
            </div>
        </article>
        <?php endif; ?>

        <article class="dashboard-card">
            <div>
                <h6>Total Menu</h6>
                <h3><?= number_format((int) $stats['total_menu']) ?></h3>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-utensils" aria-hidden="true"></i>
            </div>
        </article>

        <?php if ($storeScopeId === null): ?>
        <article class="dashboard-card">
            <div>
                <h6>Total Mitra</h6>
                <h3><?= number_format((int) $stats['total_mitra']) ?></h3>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-building-columns" aria-hidden="true"></i>
            </div>
        </article>

        <article class="dashboard-card">
            <div>
                <h6>Pembayaran</h6>
                <h3><?= number_format((int) $stats['total_pembayaran']) ?></h3>
            </div>
            <div class="card-icon">
                <i class="fa-solid fa-money-bill-wave" aria-hidden="true"></i>
            </div>
        </article>
        <?php endif; ?>
    </div>

    <section class="table-container mt-4">
        <div class="table-header">
            <div>
                <h4>Pesanan Terbaru</h4>
                <p>8 pesanan terakhir dari pelanggan</p>
            </div>
            <a href="<?= app_url('admin/pesanan/pesanan.php') ?>" class="btn btn-primary">
                Lihat Semua Pesanan
            </a>
        </div>

        <div class="table-responsive">
            <table class="custom-table">
                <thead>
                    <tr>
                        <th>ID</th>
                        <th>Toko</th>
                        <th>Pemesan</th>
                        <th>Total</th>
                        <th>Status</th>
                        <th>Waktu</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($recentOrders as $order):
                        $meta = $statusMeta[$order['status']] ?? ['label' => $order['status'], 'class' => 'order-status-baru'];
                    ?>
                    <tr>
                        <td>#<?= (int) $order['id_pesanan'] ?></td>
                        <td><?= e($order['nama_toko']) ?></td>
                        <td>
                            <?= e($order['nama_pemesan']) ?><br>
                            <small class="text-muted"><?= e($order['no_telepon']) ?></small>
                        </td>
                        <td>Rp <?= number_format((int) $order['total'], 0, ',', '.') ?></td>
                        <td>
                            <span class="order-status-badge <?= e($meta['class']) ?>">
                                <?= e($meta['label']) ?>
                            </span>
                        </td>
                        <td><?= e(date('d/m/Y H:i', strtotime($order['tanggal_pesanan']))) ?></td>
                    </tr>
                    <?php endforeach; ?>
                    <?php if (!$recentOrders): ?>
                    <tr>
                        <td colspan="6" class="text-center">Belum ada pesanan masuk.</td>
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
            <a href="<?= app_url('admin/menu/menu.php') ?>" class="btn btn-outline-secondary">
                Kelola Menu
            </a>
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
                    <?php foreach ($topMenus as $rank => $top): ?>
                    <tr>
                        <td>#<?= $rank + 1 ?></td>
                        <td><?= e($top['nama_menu']) ?></td>
                        <?php if ($storeScopeId === null): ?>
                        <td><?= e($top['nama_toko']) ?></td>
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
</main>

<?php include '../app/views/layout/footer.php'; ?>
