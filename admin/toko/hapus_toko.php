<?php
require '../../app/config/security.php';
require_admin(['admin']);
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

$inTransaction = false;
try {
    $id = post_int('id');
    $stmt = $koneksi->prepare('SELECT foto_outlet FROM toko WHERE id_toko = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $toko = $stmt->get_result()->fetch_assoc();
    if (!$toko) {
        header('Location: ' . toko_return_target($_POST, ['error' => 'notfound']));
        exit;
    }

    foreach (['menu' => 'id_toko', 'review' => 'id_toko', 'pesanan' => 'id_toko', 'users' => 'id_toko'] as $table => $column) {
        $stmt = $koneksi->prepare("SELECT 1 FROM `$table` WHERE `$column` = ? LIMIT 1");
        $stmt->bind_param('i', $id);
        $stmt->execute();
        if ($stmt->get_result()->num_rows > 0) {
            header('Location: ' . toko_return_target($_POST, ['error' => 'used']));
            exit;
        }
    }

    mysqli_begin_transaction($koneksi);
    $inTransaction = true;
    $stmt = $koneksi->prepare('DELETE FROM toko_mitra WHERE id_toko = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt = $koneksi->prepare('DELETE FROM metode_toko WHERE id_toko = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $stmt = $koneksi->prepare('DELETE FROM toko WHERE id_toko = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    mysqli_commit($koneksi);
    $inTransaction = false;

    remove_local_upload('../../public/assets/images/pict', $toko['foto_outlet']);
    header('Location: ' . toko_return_target($_POST, ['success' => 'hapus']));
} catch (Throwable $error) {
    if ($inTransaction) {
        mysqli_rollback($koneksi);
    }
    admin_error($error, 'Toko gagal dihapus.');
}