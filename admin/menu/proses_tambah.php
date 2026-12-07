<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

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

    $uploadDir = '../../public/assets/images/makanan';
    $copyFrom = filter_input(INPUT_POST, 'copy_from', FILTER_VALIDATE_INT);
    $uploaded = optional_upload_image('foto_menu', $uploadDir);

    if ($uploaded === null) {
        if ($copyFrom && $copyFrom > 0) {
            $srcStmt = $koneksi->prepare('SELECT id_toko, foto_menu FROM menu WHERE id_menu = ? LIMIT 1');
            $srcStmt->bind_param('i', $copyFrom);
            $srcStmt->execute();
            $srcRow = $srcStmt->get_result()->fetch_assoc();
            if (!$srcRow) {
                throw new InvalidArgumentException('Menu sumber salinan tidak ditemukan.');
            }
            if (!can_access_store((int) $srcRow['id_toko'])) {
                http_response_code(403);
                exit('Akses ditolak.');
            }
            $srcFoto = trim((string) ($srcRow['foto_menu'] ?? ''));
            if ($srcFoto === '' || preg_match('/^https?:\/\//i', $srcFoto)) {
                $uploaded = $srcFoto;
            } else {
                $srcPath = $uploadDir . DIRECTORY_SEPARATOR . basename($srcFoto);
                $ext = strtolower(pathinfo($srcPath, PATHINFO_EXTENSION));
                if (is_file($srcPath) && in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
                    $newFilename = bin2hex(random_bytes(16)) . '.' . $ext;
                    $uploaded = copy($srcPath, $uploadDir . DIRECTORY_SEPARATOR . $newFilename) ? $newFilename : '';
                } else {
                    $uploaded = '';
                }
            }
        } else {
            $uploaded = upload_image($_FILES['foto_menu'] ?? [], $uploadDir);
        }
    }

    mysqli_begin_transaction($koneksi);
    $inTransaction = true;
    $stmt = $koneksi->prepare('INSERT INTO menu (nama_menu, foto_menu, deskripsi, harga, id_kategori, id_toko, is_available) VALUES (?, ?, ?, ?, ?, ?, ?)');
    $stmt->bind_param('sssiiii', $nama, $uploaded, $deskripsi, $harga, $kategori, $toko, $isAvailable);
    $stmt->execute();
    $idMenu = $koneksi->insert_id;

    sync_relation_ids($koneksi, 'menu_rasa', 'id_menu', 'id_rasa', $idMenu, $rasa);
    mysqli_commit($koneksi);
    $inTransaction = false;
    header('Location: ' . menu_return_target($_POST, current_user_store_id(), ['success' => 'tambah']));
} catch (Throwable $error) {
    if ($inTransaction) {
        mysqli_rollback($koneksi);
    }
    remove_local_upload('../../public/assets/images/makanan', $uploaded);
    admin_error($error, 'Menu gagal disimpan.');
}
