<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

$uploaded = null;
$inTransaction = false;
try {
    $id = post_int('id_toko');
    if (!can_access_store($id)) {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    $nama = post_text('nama_toko', 255);
    $telepon = validate_phone(post_text('no_telepon', 30));
    $lokasi = post_text('lokasi', 500);
    $jamBuka = validate_time(post_text('jam_buka', 8));
    $jamTutup = validate_time(post_text('jam_tutup', 8));
    $isPaused = isset($_POST['is_paused']) ? 1 : 0;
    $rawNotice = post_text('catatan_toko', 255, false);
    $catatanToko = $rawNotice !== '' ? $rawNotice : null;
    $status = validate_halal(post_text('status_halal', 40));
    $mitra = post_int_list('mitra');
    $metode = post_int_list('metode');
    assert_existing_ids($koneksi, 'mitra', 'id_mitra', $mitra, 'Mitra');
    assert_existing_ids($koneksi, 'bayar', 'id_metode', $metode, 'Metode pembayaran');

    $stmt = $koneksi->prepare('SELECT foto_outlet FROM toko WHERE id_toko = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $old = $stmt->get_result()->fetch_assoc();
    if (!$old) {
        $notFoundTarget = current_user_store_id() !== null
            ? app_url('admin/dashboard.php?error=notfound')
            : toko_return_target($_POST, ['error' => 'notfound']);
        header('Location: ' . $notFoundTarget);
        exit;
    }
    $uploaded = optional_upload_image('foto_outlet', '../../public/assets/images/pict');

    mysqli_begin_transaction($koneksi);
    $inTransaction = true;
    if ($uploaded) {
        $stmt = $koneksi->prepare('UPDATE toko SET nama_toko = ?, no_telepon = ?, lokasi = ?, jam_buka = ?, jam_tutup = ?, is_paused = ?, catatan_toko = ?, status_halal = ?, foto_outlet = ? WHERE id_toko = ?');
        $stmt->bind_param('sssssisssi', $nama, $telepon, $lokasi, $jamBuka, $jamTutup, $isPaused, $catatanToko, $status, $uploaded, $id);
    } else {
        $stmt = $koneksi->prepare('UPDATE toko SET nama_toko = ?, no_telepon = ?, lokasi = ?, jam_buka = ?, jam_tutup = ?, is_paused = ?, catatan_toko = ?, status_halal = ? WHERE id_toko = ?');
        $stmt->bind_param('sssssissi', $nama, $telepon, $lokasi, $jamBuka, $jamTutup, $isPaused, $catatanToko, $status, $id);
    }
    $stmt->execute();

    sync_relation_ids($koneksi, 'toko_mitra', 'id_toko', 'id_mitra', $id, $mitra, true);
    sync_relation_ids($koneksi, 'metode_toko', 'id_toko', 'id_metode', $id, $metode, true);
    mysqli_commit($koneksi);
    $inTransaction = false;

    if ($uploaded) {
        remove_local_upload('../../public/assets/images/pict', $old['foto_outlet']);
    }
    $redirect = current_user_store_id() !== null
        ? app_url('admin/toko/edit_toko.php?id=' . $id . '&success=edit')
        : toko_return_target($_POST, ['success' => 'edit']);
    header('Location: ' . $redirect);
} catch (Throwable $error) {
    if ($inTransaction) {
        mysqli_rollback($koneksi);
    }
    remove_local_upload('../../public/assets/images/pict', $uploaded);
    admin_error($error, 'Toko gagal diperbarui.');
}