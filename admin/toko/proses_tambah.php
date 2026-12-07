<?php
require '../../app/config/security.php';
require_admin(['admin']);
verify_csrf();
require '../../app/config/database.php';

$uploaded = null;
$inTransaction = false;
try {
    $nama = post_text('nama_toko', 255);
    $lokasi = post_text('lokasi', 500);
    $jamBuka = validate_time(post_text('jam_buka', 8));
    $jamTutup = validate_time(post_text('jam_tutup', 8));
    $rawNotice = post_text('catatan_toko', 255, false);
    $catatanToko = $rawNotice !== '' ? $rawNotice : null;
    $status = validate_halal(post_text('status_halal', 40));
    $telepon = validate_phone(post_text('no_telepon', 30));
    $mitra = post_int_list('mitra');
    $metode = post_int_list('metode');
    assert_existing_ids($koneksi, 'mitra', 'id_mitra', $mitra, 'Mitra');
    assert_existing_ids($koneksi, 'bayar', 'id_metode', $metode, 'Metode pembayaran');
    $uploaded = upload_image($_FILES['foto_outlet'] ?? [], '../../public/assets/images/pict');

    mysqli_begin_transaction($koneksi);
    $inTransaction = true;
    $stmt = $koneksi->prepare('INSERT INTO toko (nama_toko, foto_outlet, lokasi, jam_buka, jam_tutup, catatan_toko, status_halal, no_telepon, rating) VALUES (?, ?, ?, ?, ?, ?, ?, ?, NULL)');
    $stmt->bind_param('ssssssss', $nama, $uploaded, $lokasi, $jamBuka, $jamTutup, $catatanToko, $status, $telepon);
    $stmt->execute();
    $idToko = $koneksi->insert_id;

    sync_relation_ids($koneksi, 'toko_mitra', 'id_toko', 'id_mitra', $idToko, $mitra);
    sync_relation_ids($koneksi, 'metode_toko', 'id_toko', 'id_metode', $idToko, $metode);
    mysqli_commit($koneksi);
    $inTransaction = false;
    header('Location: ' . app_url('admin/toko/toko.php?success=tambah'));
} catch (Throwable $error) {
    if ($inTransaction) {
        mysqli_rollback($koneksi);
    }
    remove_local_upload('../../public/assets/images/pict', $uploaded);
    admin_error($error, 'Toko gagal disimpan.');
}