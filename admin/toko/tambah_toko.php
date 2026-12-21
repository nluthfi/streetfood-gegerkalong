<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
require_once '../../app/config/database.php';
require_once '../../app/views/layout/media.php';

$mitra = mysqli_query($koneksi, 'SELECT * FROM mitra ORDER BY nama_mitra ASC');
$metode = mysqli_query($koneksi, 'SELECT * FROM bayar ORDER BY metode_pembayaran ASC');

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">
            <div class="form-title">
                <h2>Tambah Toko</h2>
                <p>Tambahkan data street food beserta mitra dan metode pembayaran</p>
            </div>

            <form action="proses_tambah.php" method="POST" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <div class="mb-3">
                    <label for="nama_toko" class="form-label">Nama Toko</label>
                    <input type="text" id="nama_toko" name="nama_toko" class="form-control"
                        maxlength="255" placeholder="Masukkan nama toko" required>
                </div>

                <?php render_image_upload_field('foto_outlet', 'Pilih Foto Outlet', 'Preview Foto Outlet', null, 'pict', 'Preview Foto Outlet', 'fa-store', true, false); ?>

                <div class="mb-3">
                    <label for="no_telepon" class="form-label">Nomor Telepon</label>
                    <input type="tel" id="no_telepon" name="no_telepon" class="form-control"
                        maxlength="30" <?= phone_input_attrs() ?>
                        placeholder="Contoh: 081234567890" required>
                </div>

                <div class="mb-3">
                    <label for="lokasi" class="form-label">Lokasi</label>
                    <textarea id="lokasi" name="lokasi" class="form-control" rows="3"
                        maxlength="500" placeholder="Masukkan lokasi toko" required></textarea>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="jam_buka" class="form-label">Jam Buka</label>
                        <input type="time" id="jam_buka" name="jam_buka" class="form-control" required>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label for="jam_tutup" class="form-label">Jam Tutup</label>
                        <input type="time" id="jam_tutup" name="jam_tutup" class="form-control" required>
                    </div>
                </div>

                <div class="mb-4">
                    <label for="catatan_toko" class="form-label">Info Operasional Toko <small class="text-muted">(opsional)</small></label>
                    <input type="text" id="catatan_toko" name="catatan_toko" class="form-control"
                        maxlength="255" placeholder="Contoh: Antrean ±15 menit, promo hari ini, atau info ambil langsung">
                </div>

                <div class="mb-4">
                    <label for="status_halal" class="form-label">Status Halal</label>
                    <select id="status_halal" name="status_halal" class="form-select" required>
                        <option value="">-- Pilih Status --</option>
                        <option value="tersertifikasi">Tersertifikasi</option>
                        <option value="belum tersertifikasi">Belum Tersertifikasi</option>
                        <option value="non halal">Non Halal</option>
                    </select>
                </div>

                <div class="mb-4">
                    <span id="mitraGroupLabel" class="section-title">Pilih Mitra :</span>
                    <div class="checkbox-container" role="group" aria-labelledby="mitraGroupLabel">
                        <?php while ($m = mysqli_fetch_assoc($mitra)): ?>
                        <label class="checkbox-card">
                            <input type="checkbox" name="mitra[]" value="<?= (int) $m['id_mitra'] ?>">
                            <span><?= e($m['nama_mitra']) ?></span>
                        </label>
                        <?php endwhile; ?>
                    </div>
                </div>

                <div class="mb-4">
                    <span id="metodeGroupLabel" class="section-title">Pilih Metode Pembayaran :</span>
                    <div class="checkbox-container" role="group" aria-labelledby="metodeGroupLabel">
                        <?php while ($b = mysqli_fetch_assoc($metode)): ?>
                        <label class="checkbox-card">
                            <input type="checkbox" name="metode[]" value="<?= (int) $b['id_metode'] ?>">
                            <span><?= e($b['metode_pembayaran']) ?></span>
                        </label>
                        <?php endwhile; ?>
                    </div>
                </div>

                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Simpan
                    </button>

                    <a href="toko.php" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<?php include '../../app/views/layout/footer.php'; ?>
