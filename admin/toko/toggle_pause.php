<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';

try {
    $id = post_int('id');
    $stmt = $koneksi->prepare('SELECT id_toko, is_paused FROM toko WHERE id_toko = ? LIMIT 1');
    $stmt->bind_param('i', $id);
    $stmt->execute();
    $toko = $stmt->get_result()->fetch_assoc();
    if (!$toko) {
        header('Location: ' . app_url('admin/toko/toko.php?error=notfound'));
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

    $returnTo = post_text('return_to', 20, false);
    if ($returnTo === 'dashboard' || current_user_store_id() !== null) {
        header('Location: ' . app_url('admin/dashboard.php?success=store_status'));
        exit;
    }

    $query = ['success' => 'pause'];
    $returnHalal = post_text('return_halal', 40, false);
    $returnStatus = post_text('return_status', 20, false);
    $returnQ = post_text('return_q', 100, false);
    $returnPage = filter_input(INPUT_POST, 'return_page', FILTER_VALIDATE_INT);

    if (in_array($returnHalal, ['tersertifikasi', 'belum tersertifikasi', 'non halal'], true)) {
        $query['halal'] = $returnHalal;
    }
    if (in_array($returnStatus, ['aktif', 'tutup'], true)) {
        $query['status'] = $returnStatus;
    }
    if ($returnQ !== '') {
        $query['q'] = $returnQ;
    }
    if ($returnPage && $returnPage >= 2) {
        $query['page'] = $returnPage;
    }

    header('Location: ' . app_url('admin/toko/toko.php?' . http_build_query($query)));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Status operasional toko gagal diperbarui.');
}
