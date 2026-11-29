<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';

$uploaded = null;
$inTransaction = false;
try {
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

    $uploaded = upload_image($_FILES['foto_menu'] ?? [], '../../public/assets/images/makanan');

    mysqli_begin_transaction($koneksi);
    $inTransaction = true;
    $stmt = $koneksi->prepare('INSERT INTO menu (nama_menu, foto_menu, deskripsi, harga, id_kategori, id_toko, is_available) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('sssiiii', $nama, $uploaded, $deskripsi, $harga, $kategori, $toko, $isAvailable);
    $stmt->execute();
    $idMenu = $koneksi->insert_id;

    sync_relation_ids($koneksi, 'menu_rasa', 'id_menu', 'id_rasa', $idMenu, $rasa);
    mysqli_commit($koneksi);
    $inTransaction = false;
    header('Location: ' . app_url('admin/menu/menu.php?success=tambah'));
} catch (Throwable $error) {
    if ($inTransaction) {
        mysqli_rollback($koneksi);
    }
    remove_local_upload('../../public/assets/images/makanan', $uploaded);
    admin_error($error, 'Menu gagal disimpan.');
}
