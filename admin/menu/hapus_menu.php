<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

try {
    $id = post_int('id');
    $stmt = $koneksi->prepare('SELECT id_toko, foto_menu FROM menu WHERE id_menu = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $data = $stmt->get_result()->fetch_assoc();
    if (!$data) {
        header('Location: ' . menu_return_target($_POST, current_user_store_id(), ['error' => 'notfound']));
        exit;
    }
    if (!can_access_store((int) $data['id_toko'])) {
        http_response_code(403);
        exit('Akses ditolak.');
    }

    $storeScopeId = current_user_store_id();
    $usedStmt = $koneksi->prepare('SELECT 1 FROM detail_pesanan WHERE id_menu = ? LIMIT 1');
    $usedStmt->bind_param('i', $id);
    $usedStmt->execute();
    if ($usedStmt->get_result()->num_rows > 0) {
        header('Location: ' . menu_return_target($_POST, $storeScopeId, ['error' => 'used']));
        exit;
    }

    $stmt = $koneksi->prepare('DELETE FROM menu WHERE id_menu = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    remove_local_upload('../../public/assets/images/makanan', $data['foto_menu']);
    header('Location: ' . menu_return_target($_POST, $storeScopeId, ['success' => 'hapus']));
} catch (Throwable $error) {
    admin_error($error, 'Menu gagal dihapus.');
}