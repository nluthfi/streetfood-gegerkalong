<?php
require '../../app/config/security.php';
require_admin(['admin']);
verify_csrf();
require '../../app/config/database.php';

try {
    $id = post_int('id_kategori');
    $kategori = post_text('kategori_makanan', 100);

    $check = $koneksi->prepare('SELECT 1 FROM kategori WHERE id_kategori = ? LIMIT 1');
    $check->bind_param('i', $id);
    $check->execute();
    if ($check->get_result()->num_rows === 0) {
        header('Location: ' . app_url('admin/kategori/kategori.php?error=notfound'));
        exit;
    }
    if (has_duplicate_master_name($koneksi, 'kategori', $kategori, $id)) {
        header('Location: ' . app_url('admin/kategori/edit_kategori.php?id=' . $id . '&error=duplicate'));
        exit;
    }

    $stmt = $koneksi->prepare('UPDATE kategori SET kategori_makanan = ? WHERE id_kategori = ?');
    $stmt->bind_param('si', $kategori, $id);
    $stmt->execute();
    header('Location: ' . app_url('admin/kategori/kategori.php?success=edit'));
} catch (Throwable $error) {
    admin_error($error, 'Kategori gagal diperbarui.');
}