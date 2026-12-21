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
                <h2>Tambah Metode Pembayaran</h2>
                <p>Tambahkan metode pembayaran yang tersedia</p>
            </div>

            <?php render_admin_alerts([], ['duplicate' => 'Metode pembayaran tersebut sudah ada.']); ?>

            <form action="proses_tambah.php" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label for="metode_pembayaran" class="form-label">Metode Pembayaran</label>
                    <input type="text"
                        id="metode_pembayaran"
                        name="metode_pembayaran"
                        class="form-control"
                        maxlength="255"
                        placeholder="Masukkan jenis metode pembayaran"
                        required>
                </div>

                <?php render_image_upload_field('logo', 'Logo', 'Preview Logo', null, 'logo', 'Preview Logo', 'fa-money-bill-wave', true, true); ?>

                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Simpan
                    </button>

                    <a href="bayar.php" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>