<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

try {
    $id = post_int('id');
    $returnTo = trim((string) ($_POST['return_to'] ?? ''));
    $stmt = $koneksi->prepare('SELECT id_toko, is_available FROM menu WHERE id_menu = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $menu = $stmt->get_result()->fetch_assoc();
    if (!$menu) {
        $notFoundTarget = $returnTo === 'dashboard'
            ? '../dashboard.php?error=notfound'
            : menu_return_target($_POST, current_user_store_id(), ['error' => 'notfound']);
        header('Location: ' . $notFoundTarget);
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

    if ($returnTo === 'dashboard') {
        header('Location: ../dashboard.php?success=menu_availability');
        exit;
    }

    header('Location: ' . menu_return_target($_POST, current_user_store_id(), ['success' => 'availability']));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Status menu gagal diperbarui.');
}
