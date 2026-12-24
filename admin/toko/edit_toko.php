<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once '../../app/views/layout/media.php';
require_once '../../app/views/layout/alerts.php';
require_once __DIR__ . '/_filters.php';

$storeScopeId = current_user_store_id();
$returnFilters = $storeScopeId === null ? toko_return_params($_GET) : [];
$backHref = $storeScopeId !== null
    ? app_url('admin/dashboard.php')
    : ('toko.php' . ($returnFilters ? '?' . http_build_query($returnFilters) : ''));
$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
if (!$id || $id < 1) {
    $fallback = $storeScopeId !== null
        ? app_url('admin/dashboard.php?error=forbidden')
        : app_url('admin/toko/toko.php?' . http_build_query(array_merge(['error' => 'notfound'], $returnFilters)));
    header('Location: ' . $fallback);
    exit;
}

if (!can_access_store((int) $id)) {
    header('Location: ' . app_url('admin/dashboard.php?error=forbidden'));
    exit;
}

$stmt = $koneksi->prepare('SELECT * FROM toko WHERE id_toko = ?');
$stmt->bind_param('i', $id);
$stmt->execute();
$toko = $stmt->get_result()->fetch_assoc();
if (!$toko) {
    $notFoundUrl = $storeScopeId !== null
        ? app_url('admin/dashboard.php?error=notfound')
        : app_url('admin/toko/toko.php?' . http_build_query(array_merge(['error' => 'notfound'], $returnFilters)));
    header('Location: ' . $notFoundUrl);
    exit;
}

$mitra = mysqli_query($koneksi, 'SELECT * FROM mitra ORDER BY nama_mitra ASC');
$metode = mysqli_query($koneksi, 'SELECT * FROM bayar ORDER BY metode_pembayaran ASC');

$mitra_selected = [];
$stmt = $koneksi->prepare('SELECT id_mitra FROM toko_mitra WHERE id_toko = ?');
$stmt->bind_param('i', $id);
$stmt->execute();
$q1 = $stmt->get_result();
while ($r = mysqli_fetch_assoc($q1)) {
    $mitra_selected[] = (int) $r['id_mitra'];
}

$metode_selected = [];
$stmt = $koneksi->prepare('SELECT id_metode FROM metode_toko WHERE id_toko = ?');
$stmt->bind_param('i', $id);
$stmt->execute();
$q2 = $stmt->get_result();
while ($r = mysqli_fetch_assoc($q2)) {
    $metode_selected[] = (int) $r['id_metode'];
}

$jamBuka = $toko['jam_buka'] ? substr((string) $toko['jam_buka'], 0, 5) : '';
$jamTutup = $toko['jam_tutup'] ? substr((string) $toko['jam_tutup'], 0, 5) : '';
$editStatusBadge = store_operational_badge(
    $toko['jam_buka'] ?? null,
    $toko['jam_tutup'] ?? null,
    (int) ($toko['is_paused'] ?? 0) === 1
);
$storeRating = !empty($toko['rating']) ? (float) $toko['rating'] : null;

$menuStatStmt = $koneksi->prepare(
    "SELECT COUNT(*) AS total_cnt,
            COALESCE(SUM(CASE WHEN is_available = 0 THEN 1 ELSE 0 END), 0) AS habis_cnt,
            COALESCE(SUM(CASE WHEN TRIM(COALESCE(foto_menu, '')) = '' THEN 1 ELSE 0 END), 0) AS no_photo_cnt
     FROM menu WHERE id_toko = ?"
);
$menuStatStmt->bind_param('i', $id);
$menuStatStmt->execute();
$menuStats = $menuStatStmt->get_result()->fetch_assoc() ?: [];
$editMenuCount = (int) ($menuStats['total_cnt'] ?? 0);
$editMenuHabisCount = (int) ($menuStats['habis_cnt'] ?? 0);
$editNoPhotoCount = (int) ($menuStats['no_photo_cnt'] ?? 0);

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">
            <div class="form-title">
                <h2><?= $storeScopeId !== null ? 'Profil Toko Saya' : 'Edit Toko' ?></h2>
                <p>Ubah data street food beserta mitra dan metode pembayaran</p>
                <?php
                $storeTid = (int) $toko['id_toko'];
                $storeScopeParam = $storeScopeId === null ? ('?toko=' . $storeTid) : '';
                ?>
                <div class="d-flex gap-2 flex-wrap align-items-center mt-2">
                    <span class="order-status-badge <?= e($editStatusBadge['class']) ?>"><?= e($editStatusBadge['label']) ?></span>
                    <?php if ($storeRating !== null): ?>
                    <a href="<?= e(app_url('admin/ulasan/ulasan.php' . $storeScopeParam)) ?>" class="rating-badge text-decoration-none" title="Lihat ulasan toko ini">
                        <i class="fa-solid fa-star" aria-hidden="true"></i>
                        <span><?= e(number_format($storeRating, 1)) ?></span>
                    </a>
                    <?php endif; ?>
                    <a href="<?= e(app_url('admin/menu/menu.php' . $storeScopeParam)) ?>" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-clipboard-list" aria-hidden="true"></i> <?= number_format($editMenuCount) ?> Menu
                    </a>
                    <a href="<?= e(app_url('admin/pesanan/pesanan.php' . $storeScopeParam)) ?>" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-receipt" aria-hidden="true"></i> Pesanan
                    </a>
                    <a href="<?= e(app_url('admin/ulasan/ulasan.php' . $storeScopeParam)) ?>" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-star" aria-hidden="true"></i> Ulasan
                    </a>
                    <?php if ($storeScopeId === null): ?>
                    <a href="<?= e(app_url('admin/auth/users.php?toko=' . $storeTid)) ?>" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-users-gear" aria-hidden="true"></i> Akun Pemilik
                    </a>
                    <?php endif; ?>
                    <a href="<?= e(app_url('public/page_menu.php?id_toko=' . $storeTid)) ?>" target="_blank" rel="noopener" class="usage-pill text-decoration-none">
                        <i class="fa-solid fa-arrow-up-right-from-square" aria-hidden="true"></i> Lihat Etalase
                    </a>
                    <?php if ($editMenuCount === 0): ?>
                    <a href="<?= e(app_url('admin/menu/tambah_menu.php' . $storeScopeParam)) ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> Belum ada menu
                    </a>
                    <?php elseif ($editMenuHabisCount > 0):
                        $habisHref = 'admin/menu/menu.php?' . http_build_query($storeScopeId === null ? ['toko' => $storeTid, 'status' => 'habis'] : ['status' => 'habis']);
                    ?>
                    <a href="<?= e(app_url($habisHref)) ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i> <?= $editMenuHabisCount === $editMenuCount ? 'Semua menu habis' : number_format($editMenuHabisCount) . ' menu habis' ?>
                    </a>
                    <?php endif; ?>
                    <?php if ($editNoPhotoCount > 0):
                        $noPhotoHref = 'admin/menu/menu.php?' . http_build_query($storeScopeId === null ? ['toko' => $storeTid, 'foto' => 'kosong'] : ['foto' => 'kosong']);
                    ?>
                    <a href="<?= e(app_url($noPhotoHref)) ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-regular fa-image" aria-hidden="true"></i> <?= number_format($editNoPhotoCount) ?> belum ada foto
                    </a>
                    <?php endif; ?>
                    <?php if ($metode_selected === []): ?>
                    <a href="#metodeSection" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-credit-card" aria-hidden="true"></i> Belum ada metode bayar
                    </a>
                    <?php endif; ?>
                    <?php if ($mitra_selected === []): ?>
                    <a href="#mitraSection" class="usage-pill text-decoration-none" title="Pilih mitra pengiriman jika toko melayani antar">
                        <i class="fa-solid fa-motorcycle" aria-hidden="true"></i> Belum ada mitra
                    </a>
                    <?php endif; ?>
                </div>
            </div>

            <?php render_admin_alerts(['edit' => 'Data toko berhasil diperbarui.']); ?>

            <form method="POST" action="proses_edit.php" enctype="multipart/form-data">
                <?= csrf_field() ?>
                <input type="hidden" name="id_toko" value="<?= (int) $toko['id_toko'] ?>">
                <?php render_toko_return_fields($returnFilters); ?>

                <div class="mb-3">
                    <label for="nama_toko" class="form-label">Nama Toko</label>
                    <input type="text" id="nama_toko" name="nama_toko" class="form-control"
                        maxlength="255" value="<?= e($toko['nama_toko']) ?>" required>
                </div>

                <?php render_image_upload_field('foto_outlet', 'Ganti Foto Outlet (opsional)', 'Foto Outlet Saat Ini', $toko['foto_outlet'] ?? '', 'pict', (string) $toko['nama_toko'], 'fa-store', false, false); ?>

                <div class="mb-3">
                    <label for="no_telepon" class="form-label">Nomor Telepon</label>
                    <input type="tel" id="no_telepon" name="no_telepon" class="form-control"
                        maxlength="30" <?= phone_input_attrs() ?>
                        value="<?= e($toko['no_telepon'] ?? '') ?>" required>
                </div>

                <div class="mb-3">
                    <div class="d-flex justify-content-between align-items-center mb-1">
                        <label for="lokasi" class="form-label mb-0">Lokasi</label>
                        <?php $editTokoMapsUrl = google_maps_search_url($toko['lokasi'] ?? null); ?>
                        <?php if ($editTokoMapsUrl !== null): ?>
                        <a href="<?= e($editTokoMapsUrl) ?>" target="_blank" rel="noopener" class="courier-map-link">
                            <i class="fa-solid fa-location-dot" aria-hidden="true"></i> Buka di Maps
                        </a>
                        <?php endif; ?>
                    </div>
                    <textarea id="lokasi" name="lokasi" class="form-control" rows="3"
                        maxlength="500" required><?= e($toko['lokasi'] ?? '') ?></textarea>
                </div>

                <div class="row">
                    <div class="col-md-6 mb-3">
                        <label for="jam_buka" class="form-label">Jam Buka</label>
                        <input type="time" id="jam_buka" name="jam_buka" class="form-control"
                            value="<?= e($jamBuka) ?>" required>
                    </div>

                    <div class="col-md-6 mb-3">
                        <label for="jam_tutup" class="form-label">Jam Tutup</label>
                        <input type="time" id="jam_tutup" name="jam_tutup" class="form-control"
                            value="<?= e($jamTutup) ?>" required>
                    </div>
                </div>

                <div class="mb-4">
                    <label class="checkbox-card">
                        <input type="checkbox" name="is_paused" value="1" <?= (int) ($toko['is_paused'] ?? 0) === 1 ? 'checked' : '' ?>>
                        <span>Tutup toko sementara (tolak pesanan baru)</span>
                    </label>
                </div>

                <div class="mb-4">
                    <label for="catatan_toko" class="form-label">Info Operasional Toko <small class="text-muted">(opsional)</small></label>
                    <input type="text" id="catatan_toko" name="catatan_toko" class="form-control"
                        maxlength="255" value="<?= e($toko['catatan_toko'] ?? '') ?>"
                        placeholder="Contoh: Antrean ±15 menit, promo hari ini, atau info ambil langsung">
                </div>

                <div class="mb-4">
                    <label for="status_halal" class="form-label">Status Halal</label>
                    <select id="status_halal" name="status_halal" class="form-select" required>
                        <option value="tersertifikasi" <?= $toko['status_halal'] === 'tersertifikasi' ? 'selected' : '' ?>>
                            Tersertifikasi
                        </option>
                        <option value="belum tersertifikasi" <?= $toko['status_halal'] === 'belum tersertifikasi' ? 'selected' : '' ?>>
                            Belum Tersertifikasi
                        </option>
                        <option value="non halal" <?= $toko['status_halal'] === 'non halal' ? 'selected' : '' ?>>
                            Non Halal
                        </option>
                    </select>
                </div>

                <div class="mb-4" id="mitraSection">
                    <span id="mitraGroupLabel" class="section-title">Pilih Mitra :</span>
                    <div class="checkbox-container" role="group" aria-labelledby="mitraGroupLabel">
                        <?php while ($m = mysqli_fetch_assoc($mitra)): ?>
                        <label class="checkbox-card">
                            <input type="checkbox" name="mitra[]" value="<?= (int) $m['id_mitra'] ?>"
                                <?= in_array((int) $m['id_mitra'], $mitra_selected, true) ? 'checked' : '' ?>>
                            <span><?= e($m['nama_mitra']) ?></span>
                        </label>
                        <?php endwhile; ?>
                    </div>
                </div>

                <div class="mb-4" id="metodeSection">
                    <span id="metodeGroupLabel" class="section-title">Pilih Metode Pembayaran :</span>
                    <div class="checkbox-container" role="group" aria-labelledby="metodeGroupLabel">
                        <?php while ($b = mysqli_fetch_assoc($metode)): ?>
                        <label class="checkbox-card">
                            <input type="checkbox" name="metode[]" value="<?= (int) $b['id_metode'] ?>"
                                <?= in_array((int) $b['id_metode'], $metode_selected, true) ? 'checked' : '' ?>>
                            <span><?= e($b['metode_pembayaran']) ?></span>
                        </label>
                        <?php endwhile; ?>
                    </div>
                </div>

                <div class="form-action">
                    <button type="submit" name="update" class="form-button primary">
                        <i class="fa-solid fa-floppy-disk" aria-hidden="true"></i>
                        Update
                    </button>

                    <a href="<?= e(app_url('public/page_menu.php?id_toko=' . (int) $toko['id_toko'])) ?>" target="_blank" rel="noopener" class="form-button secondary text-decoration-none">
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
