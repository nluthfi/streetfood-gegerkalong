<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';
include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">
            <div class="form-title">
                <h2>Tambah Kategori</h2>
                <p>Tambahkan kategori makanan baru</p>
            </div>

            <?php render_admin_alerts([], ['duplicate' => 'Nama kategori tersebut sudah ada.']); ?>

            <form action="proses_tambah.php" method="POST">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label for="kategori_makanan" class="form-label">Nama Kategori</label>
                    <input type="text" id="kategori_makanan" name="kategori_makanan" class="form-control"
                        maxlength="100" placeholder="Masukkan kategori makanan" required>
                </div>
                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Simpan
                    </button>

                    <a href="kategori.php" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>