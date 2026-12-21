<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';
require_once '../../app/views/layout/media.php';
include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">
            <div class="form-title">
                <h2>Tambah Mitra</h2>
                <p>Tambahkan mitra Street Food</p>
            </div>

            <?php render_admin_alerts([], ['duplicate' => 'Nama mitra tersebut sudah ada.']); ?>

            <form action="proses_tambah.php" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label for="nama_mitra" class="form-label">Nama Mitra</label>
                    <input type="text"
                        id="nama_mitra"
                        name="nama_mitra"
                        class="form-control"
                        maxlength="255"
                        placeholder="Masukkan nama mitra"
                        required>
                </div>

                <?php render_image_upload_field('logo', 'Logo Mitra', 'Preview Logo Mitra', null, 'logo', 'Preview Logo Mitra', 'fa-building-columns', true, true); ?>

                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Simpan
                    </button>

                    <a href="mitra.php" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>