<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';

try {
    $id = post_int('id');
    if (!can_access_store($id)) {
        http_response_code(403);
        exit('Akses ditolak.');
    }

    $stmt = $koneksi->prepare('SELECT id_toko FROM toko WHERE id_toko = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    if (!$stmt->get_result()->fetch_assoc()) {
        $notFoundTarget = current_user_store_id() !== null
            ? app_url('admin/dashboard.php?error=notfound')
            : app_url('admin/toko/toko.php?error=notfound');
        header('Location: ' . $notFoundTarget);
        exit;
    }

    try {
        $jamBuka = validate_time(post_text('jam_buka', 8));
        $jamTutup = validate_time(post_text('jam_tutup', 8));
        $hasNotice = array_key_exists('catatan_toko', $_POST);
        $catatanToko = null;
        if ($hasNotice) {
            $rawNotice = post_text('catatan_toko', 255, false);
            $catatanToko = $rawNotice !== '' ? $rawNotice : null;
        }
    } catch (InvalidArgumentException) {
        header('Location: ' . app_url('admin/dashboard.php?error=store_hours'));
        exit;
    }

    if ($hasNotice) {
        $upd = $koneksi->prepare('UPDATE toko SET jam_buka = ?, jam_tutup = ?, catatan_toko = ? WHERE id_toko = ?');
        $upd->bind_param('sssi', $jamBuka, $jamTutup, $catatanToko, $id);
    } else {
        $upd = $koneksi->prepare('UPDATE toko SET jam_buka = ?, jam_tutup = ? WHERE id_toko = ?');
        $upd->bind_param('ssi', $jamBuka, $jamTutup, $id);
    }
    $upd->execute();

    header('Location: ' . app_url('admin/dashboard.php?success=store_hours'));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Jam operasional toko gagal diperbarui.');
}
