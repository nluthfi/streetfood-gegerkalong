<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once '../../app/views/layout/media.php';

$storeScopeId = current_user_store_id();
$preselectedToko = filter_input(INPUT_GET, 'toko', FILTER_VALIDATE_INT);
if ($preselectedToko === false || $preselectedToko === null || $preselectedToko < 1) {
    $preselectedToko = 0;
}
if ($storeScopeId !== null) {
    $preselectedToko = $storeScopeId;
}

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

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">
            <div class="form-title">
                <h2>Tambah Menu</h2>
                <p>Tambahkan menu street food baru</p>
            </div>

            <form action="proses_tambah.php" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>

                <div class="mb-3">
                    <label for="nama_menu" class="form-label">Nama Menu</label>
                    <input type="text" id="nama_menu" name="nama_menu" class="form-control"
                        maxlength="255" placeholder="Masukkan nama menu" required>
                </div>

                <?php render_image_upload_field('foto_menu', 'Pilih Foto Menu', 'Preview Foto Menu', null, 'makanan', 'Preview Foto Menu', 'fa-utensils', true, false); ?>

                <div class="mb-3">
                    <label for="deskripsi" class="form-label">Deskripsi</label>
                    <textarea id="deskripsi" name="deskripsi" class="form-control" rows="3"
                        maxlength="5000" placeholder="Jelaskan komposisi atau keunggulan menu" required></textarea>
                </div>

                <div class="mb-3">
                    <label for="harga" class="form-label">Harga (Rp)</label>
                    <input type="number" id="harga" name="harga" class="form-control"
                        min="100" max="10000000" placeholder="Contoh: 15000" required>
                </div>

                <div class="mb-3">
                    <label class="form-label">Rasa</label>
                    <div class="checkbox-container">
                        <?php while ($r = mysqli_fetch_assoc($all_rasa)): ?>
                        <label class="checkbox-card">
                            <input type="checkbox" name="rasa[]" value="<?= (int) $r['id_rasa'] ?>">
                            <span><?= e(ucfirst($r['nama_rasa'])) ?></span>
                        </label>
                        <?php endwhile; ?>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="id_kategori" class="form-label">Kategori</label>
                    <select id="id_kategori" name="id_kategori" class="form-select" required>
                        <option value="">-- Pilih Kategori --</option>
                        <?php while ($k = mysqli_fetch_assoc($kategori)): ?>
                        <option value="<?= (int) $k['id_kategori'] ?>">
                            <?= e($k['kategori_makanan']) ?>
                        </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div class="mb-3">
                    <label for="id_toko" class="form-label">Toko</label>
                    <select id="id_toko" name="id_toko" class="form-select" required>
                        <?php if ($storeScopeId === null): ?>
                        <option value="">-- Pilih Toko --</option>
                        <?php endif; ?>
                        <?php while ($t = mysqli_fetch_assoc($toko)):
                            $tid = (int) $t['id_toko'];
                        ?>
                        <option value="<?= $tid ?>"<?= $preselectedToko === $tid ? ' selected' : '' ?>>
                            <?= e($t['nama_toko']) ?>
                        </option>
                        <?php endwhile; ?>
                    </select>
                </div>

                <div class="mb-4">
                    <label class="checkbox-card">
                        <input type="checkbox" name="is_available" value="1" checked>
                        <span>Menu tersedia untuk dipesan</span>
                    </label>
                </div>

                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Simpan
                    </button>

                    <a href="menu.php" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>
