<?php
require '../../app/config/security.php';
require_admin(['admin']);
verify_csrf();
require '../../app/config/database.php';

try {
    $kategori = post_text('kategori_makanan', 100);
    if (has_duplicate_master_name($koneksi, 'kategori', $kategori)) {
        header('Location: ' . app_url('admin/kategori/tambah_kategori.php?error=duplicate'));
        exit;
    }
    $stmt = $koneksi->prepare('INSERT INTO kategori (kategori_makanan) VALUES (?)');
    $stmt->bind_param('s', $kategori);
    $stmt->execute();
    header('Location: ' . app_url('admin/kategori/kategori.php?success=tambah'));
} catch (Throwable $error) {
    admin_error($error, 'Kategori gagal disimpan.');
}