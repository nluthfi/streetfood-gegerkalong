<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';
require_once '../../app/views/layout/media.php';
require_once __DIR__ . '/_filters.php';

$storeScopeId = current_user_store_id();
$returnFilters = menu_return_params($_GET, $storeScopeId);
$notFoundHref = 'menu.php?' . http_build_query(array_merge(['error' => 'notfound'], $returnFilters));

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    header('Location: ' . $notFoundHref);
    exit;
}

$stmt = $koneksi->prepare('SELECT * FROM menu WHERE id_menu = ?');
$stmt->bind_param('i', $id);
$stmt->execute();
$menu = $stmt->get_result()->fetch_assoc();
if (!$menu) {
    header('Location: ' . $notFoundHref);
    exit;
}

if (!can_access_store((int) $menu['id_toko'])) {
    header('Location: ' . app_url('admin/dashboard.php?error=forbidden'));
    exit;
}
$backHref = 'menu.php' . ($returnFilters ? '?' . http_build_query($returnFilters) : '');

$kategori = mysqli_query($koneksi, 'SELECT * FROM kategori ORDER BY kategori_makanan ASC');
if ($storeScopeId !== null) {
    $tokoStmt = $koneksi->prepare('SELECT id_toko, nama_toko FROM toko WHERE id_toko = ? LIMIT 1');
    $tokoStmt->bind_param('i', $storeScopeId);
    $tokoStmt->execute();
    $toko = $tokoStmt->get_result();
} else {
    $toko = mysqli_query($koneksi, 'SELECT * FROM toko ORDER BY nama_toko ASC');
}
$all_rasa = mysqli_query($koneksi, 'SELECT * FROM rasa ORDER BY nama_rasa ASC');

$rasa_menu = [];
$stmt = $koneksi->prepare('SELECT id_rasa FROM menu_rasa WHERE id_menu = ?');
$stmt->bind_param('i', $id);
$stmt->execute();
$q = $stmt->get_result();
while ($r = mysqli_fetch_assoc($q)) {
    $rasa_menu[] = (int) $r['id_rasa'];
}

$ordStmt = $koneksi->prepare('SELECT 1 FROM detail_pesanan WHERE id_menu = ? LIMIT 1');
$ordStmt->bind_param('i', $id);
$ordStmt->execute();
$hasOrderHistory = $ordStmt->get_result()->num_rows > 0;

$soldStmt = $koneksi->prepare(
    "SELECT COALESCE(SUM(dp.jumlah), 0) AS qty_sold
     FROM detail_pesanan dp
     JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
     WHERE dp.id_menu = ? AND p.status <> 'dibatalkan'"
);
$soldStmt->bind_param('i', $id);
$soldStmt->execute();
$soldCount = (int) ($soldStmt->get_result()->fetch_assoc()['qty_sold'] ?? 0);

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">
            <div class="form-title">
                <h2>Edit Menu</h2>
                <p>Ubah data menu street food</p>
                <?php
                $menuAvailable = (int) ($menu['is_available'] ?? 1) === 1;
                $menuStoreId = (int) $menu['id_toko'];
                $storeOrderParam = $storeScopeId === null ? ('?toko=' . $menuStoreId) : '';
                ?>
                <div class="d-flex gap-2 flex-wrap align-items-center mt-2">
                    <span class="order-status-badge <?= $menuAvailable ? 'order-status-selesai' : 'order-status-dibatalkan' ?>">
                        <?= $menuAvailable ? 'Tersedia' : 'Habis' ?>
                    </span>
                    <?php if ($soldCount > 0): ?>
                    <span class="usage-pill"><?= number_format($soldCount) ?> terjual</span>
                    <?php endif; ?>
                    <a href="<?= e($backHref) ?>" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> Daftar Menu
                    </a>
                    <a href="<?= e(app_url('admin/pesanan/pesanan.php' . $storeOrderParam)) ?>" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-receipt" aria-hidden="true"></i> Pesanan
                    </a>
                    <a href="<?= e(app_url('public/page_menu.php?id_toko=' . $menuStoreId)) ?>" target="_blank" rel="noopener" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> Lihat Etalase
                    </a>
                </div>
            </div>

            <?php render_admin_alerts([], [
                'store_locked' => 'Toko tidak dapat diubah karena menu ini sudah tercatat dalam riwayat pesanan.',
            ]); ?>

            <form action="proses_edit.php" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="id_menu" value="<?= (int) $menu['id_menu'] ?>">
                <?php render_menu_return_fields($returnFilters); ?>

                <div class="mb-3">
                    <label for="nama_menu" class="form-label">Nama Menu</label>
                    <input type="text" id="nama_menu" name="nama_menu"
                        maxlength="255" value="<?= e($menu['nama_menu']) ?>"
                        class="form-control" required>
                </div>

                <?php render_image_upload_field('foto_menu', 'Ganti Foto Menu (opsional)', 'Foto Menu Saat Ini', $menu['foto_menu'] ?? '', 'makanan', (string) $menu['nama_menu'], 'fa-utensils', false, false); ?>

                <div class="mb-3">
                    <label for="deskripsi" class="form-label">Deskripsi</label>
                    <textarea id="deskripsi" name="deskripsi" class="form-control"
                        maxlength="5000" rows="3" required><?= e(trim((string) ($menu['deskripsi'] ?? ''))) ?></textarea>
                </div>

                <div class="mb-3">
                    <label for="harga" class="form-label">Harga (Rp)</label>
                    <input type="number" id="harga" name="harga"
                        min="100" max="10000000"
                        value="<?= (int) $menu['harga'] ?>"
                        class="form-control" required>
                </div>

                <div class="mb-3">
                    <span id="rasaGroupLabel" class="form-label d-block">Rasa</span>
                    <div class="checkbox-container" role="group" aria-labelledby="rasaGroupLabel">
                        <?php while ($r = mysqli_fetch_assoc($all_rasa)): ?>
                        <label class="checkbox-card">
                            <input type="checkbox" name="rasa[]" value="<?= (int) $r['id_rasa'] ?>"
                                <?= in_array((int) $r['id_rasa'], $rasa_menu, true) ? 'checked' : '' ?>>
                            <span><?= e(ucfirst($r['nama_rasa'])) ?></span>
                        </label>
                        <?php endwhile; ?>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="id_kategori" class="form-label">Kategori</label>
                    <select id="id_kategori" name="id_kategori" class="form-select" required>
                        <?php while ($k = mysqli_fetch_assoc($kategori)): ?>
                        <option value="<?= (int) $k['id_kategori'] ?>"
                            <?= (int) $k['id_kategori'] === (int) $menu['id_kategori'] ? 'selected' : '' ?>>
                            <?= e($k['kategori_makanan']) ?>
                        </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="id_toko" class="form-label">Toko</label>
                    <select id="id_toko"<?= $hasOrderHistory ? '' : ' name="id_toko"' ?> class="form-select"<?= $hasOrderHistory ? ' disabled' : ' required' ?>>
                        <?php while ($t = mysqli_fetch_assoc($toko)): ?>
                        <option value="<?= (int) $t['id_toko'] ?>"
                            <?= (int) $t['id_toko'] === (int) $menu['id_toko'] ? 'selected' : '' ?>>
                            <?= e($t['nama_toko']) ?>
                        </option>
                        <?php endwhile; ?>
                    </select>
                    <?php if ($hasOrderHistory): ?>
                    <input type="hidden" name="id_toko" value="<?= (int) $menu['id_toko'] ?>">
                    <div class="form-text">Toko dikunci karena menu ini sudah memiliki riwayat pesanan.</div>
                    <?php endif; ?>
                </div>

                <div class="mb-4">
                    <label class="checkbox-card">
                        <input type="checkbox" name="is_available" value="1" <?= (int) ($menu['is_available'] ?? 1) === 1 ? 'checked' : '' ?>>
                        <span>Menu tersedia untuk dipesan</span>
                    </label>
                </div>

                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Update
                    </button>

                    <a href="<?= e('tambah_menu.php?' . http_build_query(array_merge(['copy' => (int) $menu['id_menu']], $returnFilters))) ?>" class="form-button secondary text-decoration-none">
                        <i class="fa-regular fa-copy" aria-hidden="true"></i>
                        Duplikat
                    </a>

                    <a href="<?= e(app_url('public/page_menu.php?id_toko=' . (int) $menu['id_toko'])) ?>" target="_blank" rel="noopener" class="form-button secondary text-decoration-none">
                        <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i>
                        Lihat Etalase
                    </a>

                    <a href="<?= e($backHref) ?>" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>
