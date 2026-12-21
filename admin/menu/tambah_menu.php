<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once '../../app/views/layout/media.php';
require_once __DIR__ . '/_filters.php';

$storeScopeId = current_user_store_id();
$returnFilters = menu_return_params($_GET, $storeScopeId);
$backMenuHref = 'menu.php' . ($returnFilters ? '?' . http_build_query($returnFilters) : '');
$preselectedToko = $returnFilters['toko'] ?? 0;
if ($storeScopeId !== null) {
    $preselectedToko = $storeScopeId;
}

$copyId = filter_input(INPUT_GET, 'copy', FILTER_VALIDATE_INT);
$copyMenu = null;
$prefillNama = '';
$prefillFoto = '';
$prefillDeskripsi = '';
$prefillHarga = '';
$prefillKategori = (int) ($returnFilters['kategori'] ?? 0);
$prefillAvailable = true;
$prefillRasa = [];

if ($copyId && $copyId > 0) {
    $copyStmt = $koneksi->prepare('SELECT * FROM menu WHERE id_menu = ? LIMIT 1');
    $copyStmt->bind_param('i', $copyId);
    $copyStmt->execute();
    $copyMenu = $copyStmt->get_result()->fetch_assoc();
    if (!$copyMenu) {
        header('Location: menu.php?' . http_build_query(array_merge(['error' => 'notfound'], $returnFilters)));
        exit;
    }
    if (!can_access_store((int) $copyMenu['id_toko'])) {
        header('Location: ' . app_url('admin/dashboard.php?error=forbidden'));
        exit;
    }

    $baseName = trim((string) ($copyMenu['nama_menu'] ?? ''));
    $prefillNama = mb_substr($baseName . ' (Salinan)', 0, 255, 'UTF-8');
    $prefillFoto = (string) ($copyMenu['foto_menu'] ?? '');
    $prefillDeskripsi = trim((string) ($copyMenu['deskripsi'] ?? ''));
    $prefillHarga = (int) ($copyMenu['harga'] ?? 0);
    $prefillKategori = (int) ($copyMenu['id_kategori'] ?? 0);
    $prefillAvailable = (int) ($copyMenu['is_available'] ?? 1) === 1;
    if ($storeScopeId === null) {
        $preselectedToko = (int) ($copyMenu['id_toko'] ?? 0);
    }

    $rasaStmt = $koneksi->prepare('SELECT id_rasa FROM menu_rasa WHERE id_menu = ?');
    $rasaStmt->bind_param('i', $copyId);
    $rasaStmt->execute();
    foreach ($rasaStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $rr) {
        $prefillRasa[] = (int) $rr['id_rasa'];
    }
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
                <h2><?= $copyMenu ? 'Duplikat Menu' : 'Tambah Menu' ?></h2>
                <p><?= $copyMenu ? 'Menyalin detail dari menu yang dipilih (unggah foto baru jika ingin mengganti)' : 'Tambahkan menu street food baru' ?></p>
            </div>

            <form action="proses_tambah.php" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <?php render_menu_return_fields($returnFilters); ?>
                <?php if ($copyMenu): ?>
                <input type="hidden" name="copy_from" value="<?= (int) $copyMenu['id_menu'] ?>">
                <?php endif; ?>

                <div class="mb-3">
                    <label for="nama_menu" class="form-label">Nama Menu</label>
                    <input type="text" id="nama_menu" name="nama_menu" class="form-control"
                        maxlength="255" value="<?= e($prefillNama) ?>" placeholder="Masukkan nama menu" required>
                </div>

                <?php
                if ($copyMenu) {
                    render_image_upload_field('foto_menu', 'Ganti Foto Menu (opsional)', 'Foto Menu Salinan', $prefillFoto, 'makanan', $prefillNama, 'fa-utensils', false, false);
                } else {
                    render_image_upload_field('foto_menu', 'Pilih Foto Menu', 'Preview Foto Menu', null, 'makanan', 'Preview Foto Menu', 'fa-utensils', true, false);
                }
                ?>

                <div class="mb-3">
                    <label for="deskripsi" class="form-label">Deskripsi</label>
                    <textarea id="deskripsi" name="deskripsi" class="form-control" rows="3"
                        maxlength="5000" placeholder="Jelaskan komposisi atau keunggulan menu" required><?= e($prefillDeskripsi) ?></textarea>
                </div>

                <div class="mb-3">
                    <label for="harga" class="form-label">Harga (Rp)</label>
                    <input type="number" id="harga" name="harga" class="form-control"
                        min="100" max="10000000" value="<?= $prefillHarga !== '' ? (int) $prefillHarga : '' ?>" placeholder="Contoh: 15000" required>
                </div>

                <div class="mb-3">
                    <span id="rasaGroupLabel" class="form-label d-block">Rasa</span>
                    <div class="checkbox-container" role="group" aria-labelledby="rasaGroupLabel">
                        <?php while ($r = mysqli_fetch_assoc($all_rasa)): ?>
                        <label class="checkbox-card">
                            <input type="checkbox" name="rasa[]" value="<?= (int) $r['id_rasa'] ?>"
                                <?= in_array((int) $r['id_rasa'], $prefillRasa, true) ? 'checked' : '' ?>>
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
                        <option value="<?= (int) $k['id_kategori'] ?>"
                            <?= $prefillKategori === (int) $k['id_kategori'] ? 'selected' : '' ?>>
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
                        <input type="checkbox" name="is_available" value="1" <?= $prefillAvailable ? 'checked' : '' ?>>
                        <span>Menu tersedia untuk dipesan</span>
                    </label>
                </div>

                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Simpan
                    </button>

                    <a href="<?= e($backMenuHref) ?>" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>
