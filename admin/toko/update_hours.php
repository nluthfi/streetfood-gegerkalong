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
        header('Location: ' . app_url('admin/toko/toko.php?error=notfound'));
        exit;
    }

    $jamBuka = validate_time(post_text('jam_buka', 8));
    $jamTutup = validate_time(post_text('jam_tutup', 8));

    $upd = $koneksi->prepare('UPDATE toko SET jam_buka = ?, jam_tutup = ? WHERE id_toko = ?');
    $upd->bind_param('ssi', $jamBuka, $jamTutup, $id);
    $upd->execute();

    header('Location: ' . app_url('admin/dashboard.php?success=store_hours'));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Jam operasional toko gagal diperbarui.');
}
