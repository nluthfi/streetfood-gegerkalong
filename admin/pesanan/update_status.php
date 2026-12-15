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

    $check = $koneksi->prepare('SELECT id_pesanan, id_toko, id_mitra, delivery_token, status, alasan_batal FROM pesanan WHERE id_pesanan = ? LIMIT 1');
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

    $returnTo = trim((string) ($_POST['return_to'] ?? ''));
    $returnQuery = order_return_query_from_post($_POST, current_user_store_id());
    $redirectResult = static function (string $key, string $value) use ($returnTo, $returnQuery): never {
        if ($returnTo === 'dashboard') {
            header('Location: ../dashboard.php?' . http_build_query([$key => $value]));
            exit;
        }
        header('Location: pesanan.php?' . http_build_query(array_merge([$key => $value], $returnQuery)));
        exit;
    };

    $existingStatus = (string) ($existing['status'] ?? '');
    if ($quickStatus !== '') {
        $allowedSources = match ($quickStatus) {
            'diproses' => ['baru'],
            'dikirim' => ['diproses'],
            'selesai' => ['diproses', 'dikirim'],
            default => [],
        };
        if (!in_array($existingStatus, $allowedSources, true)) {
            $redirectResult('error', 'status_conflict');
        }
    }

    $hasMitraField = array_key_exists('id_mitra', $_POST);
    if ($hasMitraField) {
        $rawMitra = trim((string) ($_POST['id_mitra'] ?? ''));
        $idMitra = $rawMitra !== '' ? post_int('id_mitra') : null;
        if ($idMitra !== null) {
            assert_existing_ids($koneksi, 'mitra', 'id_mitra', [$idMitra], 'Mitra');
        }
    } else {
        $idMitra = $existing['id_mitra'] !== null ? (int) $existing['id_mitra'] : null;
    }

    if ($status === 'dikirim' && $idMitra === null) {
        $redirectResult('error', 'courier_required');
    }

    // Rotate token whenever courier changes or is newly assigned; clear when switched to self-pickup
    if ($idMitra === null) {
        $nextToken = null;
    } elseif ((int) ($existing['id_mitra'] ?? 0) !== $idMitra || empty($existing['delivery_token'])) {
        $nextToken = generate_delivery_token();
    } else {
        $nextToken = (string) $existing['delivery_token'];
    }

    if ($status !== 'dibatalkan') {
        $alasanBatal = null;
    } elseif (array_key_exists('alasan_batal', $_POST)) {
        $rawReason = post_text('alasan_batal', 255, false);
        $alasanBatal = $rawReason !== '' ? $rawReason : null;
    } else {
        $alasanBatal = $existing['alasan_batal'] !== null ? (string) $existing['alasan_batal'] : null;
    }
    $statusChanged = ($existingStatus !== $status) ? 1 : 0;

    $whereSql = $quickStatus !== '' ? 'WHERE id_pesanan = ? AND status = ?' : 'WHERE id_pesanan = ?';
    $stmt = $koneksi->prepare(
        "UPDATE pesanan
         SET status = ?, id_mitra = ?, delivery_token = ?, alasan_batal = ?,
             status_updated_at = IF(?, NOW(), status_updated_at)
         {$whereSql}"
    );
    if ($quickStatus !== '') {
        $stmt->bind_param('sissiis', $status, $idMitra, $nextToken, $alasanBatal, $statusChanged, $id, $existingStatus);
    } else {
        $stmt->bind_param('sissii', $status, $idMitra, $nextToken, $alasanBatal, $statusChanged, $id);
    }
    $stmt->execute();
    if ($quickStatus !== '' && $stmt->affected_rows !== 1) {
        $redirectResult('error', 'status_conflict');
    }

    $redirectResult('success', $returnTo === 'dashboard' ? 'order_status' : 'status');
} catch (Throwable $e) {
    admin_error($e, 'Status pesanan gagal diperbarui.');
}
