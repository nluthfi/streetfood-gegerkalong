<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';

try {
    $id = post_int('id');
    $stmt = $koneksi->prepare('SELECT id_toko, is_available FROM menu WHERE id_menu = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $menu = $stmt->get_result()->fetch_assoc();
    if (!$menu) {
        header('Location: ' . app_url('admin/menu/menu.php?error=notfound'));
        exit;
    }
    if (!can_access_store((int) $menu['id_toko'])) {
        http_response_code(403);
        exit('Akses ditolak.');
    }

    $nextAvailable = (int) ($menu['is_available'] ?? 1) === 1 ? 0 : 1;
    $upd = $koneksi->prepare('UPDATE menu SET is_available = ? WHERE id_menu = ?');
    $upd->bind_param('ii', $nextAvailable, $id);
    $upd->execute();

    $query = ['success' => 'availability'];
    $returnToko = filter_input(INPUT_POST, 'return_toko', FILTER_VALIDATE_INT);
    $returnKategori = filter_input(INPUT_POST, 'return_kategori', FILTER_VALIDATE_INT);
    $returnStatus = post_text('return_status', 20, false);
    $returnQ = post_text('return_q', 100, false);
    $returnPage = filter_input(INPUT_POST, 'return_page', FILTER_VALIDATE_INT);

    if (current_user_store_id() === null && $returnToko && $returnToko > 0) {
        $query['toko'] = $returnToko;
    }
    if ($returnKategori && $returnKategori > 0) {
        $query['kategori'] = $returnKategori;
    }
    if (in_array($returnStatus, ['tersedia', 'habis'], true)) {
        $query['status'] = $returnStatus;
    }
    if ($returnQ !== '') {
        $query['q'] = $returnQ;
    }
    if ($returnPage && $returnPage >= 2) {
        $query['page'] = $returnPage;
    }

    header('Location: ' . app_url('admin/menu/menu.php?' . http_build_query($query)));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Status menu gagal diperbarui.');
}
