<?php
require_once '../../app/config/app.php';
require_admin(['admin']);
include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
include '../../app/config/database.php';
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">

            <!-- Title -->
            <div class="form-title">
                <h2>Tambah Mitra</h2>
                <p>
                    Tambahkan mitra Street Food
                </p>
            </div>

            <!-- Form -->
            <form action="proses_tambah.php" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <!-- Input -->
                <div class="mb-3">
                    <label class="form-label">
                        Nama Mitra
                    </label>

                    <input type="text"
                        name="nama_mitra"
                        class="form-control"
                        placeholder="Masukkan nama mitra"
                        required>
                </div>

                <div class="mb-3">
                    <label class="form-label">
                        Logo Mitra
                    </label>

                    <input type="file"
                        name="logo"
                        class="form-control"
                        accept="image/*"
                        required>
                </div>

                <!-- Button -->
                <div class="form-action">
                    <button type="submit"
                            class="form-button primary">
                        <i class="fa-solid fa-floppy-disk"></i>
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