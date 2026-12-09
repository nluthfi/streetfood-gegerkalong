<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

try {
    $id = post_int('id');
    $quickStatus = trim((string) ($_POST['quick_status'] ?? ''));
    $status = $quickStatus !== '' ? $quickStatus : post_text('status', 20);
    $allowedStatuses = ['baru', 'diproses', 'dikirim', 'selesai', 'dibatalkan'];
    if (!in_array($status, $allowedStatuses, true)) {
        throw new InvalidArgumentException('Status tidak valid.');
    }

    $check = $koneksi->prepare('SELECT id_pesanan, id_toko, id_mitra, delivery_token, status FROM pesanan WHERE id_pesanan = ? LIMIT 1');
    $check->bind_param('i', $id);
    $check->execute();
    $existing = $check->get_result()->fetch_assoc();
    if (!$existing) {
        throw new InvalidArgumentException('Pesanan tidak ditemukan.');
    }
    if (!can_access_store((int) $existing['id_toko'])) {
        http_response_code(403);
        exit('Akses ditolak.');
    }

    $rawMitra = trim((string) ($_POST['id_mitra'] ?? ''));
    $idMitra = $rawMitra !== '' ? post_int('id_mitra') : null;
    if ($idMitra !== null) {
        assert_existing_ids($koneksi, 'mitra', 'id_mitra', [$idMitra], 'Mitra');
    }

    $returnQuery = order_return_query_from_post($_POST, current_user_store_id());

    if ($status === 'dikirim' && $idMitra === null) {
        header('Location: pesanan.php?' . http_build_query(array_merge(['error' => 'courier_required'], $returnQuery)));
        exit;
    }

    // Rotate token whenever courier changes or is newly assigned; clear when switched to self-pickup
    if ($idMitra === null) {
        $nextToken = null;
    } elseif ((int) ($existing['id_mitra'] ?? 0) !== $idMitra || empty($existing['delivery_token'])) {
        $nextToken = generate_delivery_token();
    } else {
        $nextToken = (string) $existing['delivery_token'];
    }

    $rawReason = post_text('alasan_batal', 255, false);
    $alasanBatal = ($status === 'dibatalkan' && $rawReason !== '') ? $rawReason : null;
    $statusChanged = ((string) ($existing['status'] ?? '') !== $status) ? 1 : 0;

    $stmt = $koneksi->prepare(
        'UPDATE pesanan
         SET status = ?, id_mitra = ?, delivery_token = ?, alasan_batal = ?,
             status_updated_at = IF(?, NOW(), status_updated_at)
         WHERE id_pesanan = ?'
    );
    $stmt->bind_param('sissii', $status, $idMitra, $nextToken, $alasanBatal, $statusChanged, $id);
    $stmt->execute();

    header('Location: pesanan.php?' . http_build_query(array_merge(['success' => 'status'], $returnQuery)));
    exit;
} catch (Throwable $e) {
    admin_error($e, 'Status pesanan gagal diperbarui.');
}
