<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

$uploaded = null;
$inTransaction = false;
try {
    $id = post_int('id_menu');
    $nama = post_text('nama_menu', 255);
    $deskripsi = post_text('deskripsi', 5000);
    $harga = validate_price(post_int('harga'));
    $kategori = post_int('id_kategori');
    $toko = current_user_store_id() ?? post_int('id_toko');
    $rasa = post_int_list('rasa');
    $isAvailable = isset($_POST['is_available']) ? 1 : 0;

    assert_existing_ids($koneksi, 'kategori', 'id_kategori', [$kategori], 'Kategori');
    assert_existing_ids($koneksi, 'toko', 'id_toko', [$toko], 'Toko');
    assert_existing_ids($koneksi, 'rasa', 'id_rasa', $rasa, 'Rasa');

    $stmt = $koneksi->prepare('SELECT id_toko, foto_menu FROM menu WHERE id_menu = ?');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $old = $stmt->get_result()->fetch_assoc();
    if (!$old) {
        header('Location: ' . menu_return_target($_POST, current_user_store_id(), ['error' => 'notfound']));
        exit;
    }
    if (!can_access_store((int) $old['id_toko'])) {
        http_response_code(403);
        exit('Akses ditolak.');
    }

    if ($toko !== (int) $old['id_toko']) {
        $ordCheck = $koneksi->prepare('SELECT 1 FROM detail_pesanan WHERE id_menu = ? LIMIT 1');
        $ordCheck->bind_param('i', $id);
        $ordCheck->execute();
        if ($ordCheck->get_result()->num_rows > 0) {
            $errQuery = array_merge(
                ['id' => $id, 'error' => 'store_locked'],
                menu_return_params($_POST, current_user_store_id(), 'return_')
            );
            header('Location: edit_menu.php?' . http_build_query($errQuery));
            exit;
        }
    }

    $uploaded = optional_upload_image('foto_menu', '../../public/assets/images/makanan');

    mysqli_begin_transaction($koneksi);
    $inTransaction = true;
    if ($uploaded) {
        $stmt = $koneksi->prepare('UPDATE menu SET nama_menu = ?, foto_menu = ?, deskripsi = ?, harga = ?, id_kategori = ?, id_toko = ?, is_available = ? WHERE id_menu = ?');
        $stmt->bind_param('sssiiiii', $nama, $uploaded, $deskripsi, $harga, $kategori, $toko, $isAvailable, $id);
    } else {
        $stmt = $koneksi->prepare('UPDATE menu SET nama_menu = ?, deskripsi = ?, harga = ?, id_kategori = ?, id_toko = ?, is_available = ? WHERE id_menu = ?');
        $stmt->bind_param('ssiiiii', $nama, $deskripsi, $harga, $kategori, $toko, $isAvailable, $id);
    }
    $stmt->execute();

    sync_relation_ids($koneksi, 'menu_rasa', 'id_menu', 'id_rasa', $id, $rasa, true);
    mysqli_commit($koneksi);
    $inTransaction = false;

    if ($uploaded) {
        remove_local_upload('../../public/assets/images/makanan', $old['foto_menu']);
    }
    header('Location: ' . menu_return_target($_POST, current_user_store_id(), ['success' => 'edit']));
} catch (Throwable $error) {
    if ($inTransaction) {
        mysqli_rollback($koneksi);
    }
    remove_local_upload('../../public/assets/images/makanan', $uploaded);
    admin_error($error, 'Menu gagal diperbarui.');
}
