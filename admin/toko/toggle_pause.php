<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

try {
    $id = post_int('id');
    $returnTo = post_text('return_to', 20, false);
    $stmt = $koneksi->prepare('SELECT id_toko, is_paused FROM toko WHERE id_toko = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $toko = $stmt->get_result()->fetch_assoc();
    if (!$toko) {
        $notFoundTarget = ($returnTo === 'dashboard' || current_user_store_id() !== null)
            ? app_url('admin/dashboard.php?error=notfound')
            : toko_return_target($_POST, ['error' => 'notfound']);
        header('Location: ' . $notFoundTarget);
        exit;
    }
    if (!can_access_store((int) $toko['id_toko'])) {
        http_response_code(403);
        exit('Akses ditolak.');
    }

    $nextPaused = (int) ($toko['is_paused'] ?? 0) === 1 ? 0 : 1;
    $upd = $koneksi->prepare('UPDATE toko SET is_paused = ? WHERE id_toko = ?');
    $upd->bind_param('ii', $nextPaused, $id);
    $upd->execute();

    if ($returnTo === 'dashboard' || current_user_store_id() !== null) {
        header('Location: ' . app_url('admin/dashboard.php?success=store_status'));
        exit;
    }

    header('Location: ' . toko_return_target($_POST, ['success' => 'pause']));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Status operasional toko gagal diperbarui.');
}
