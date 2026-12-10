<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

try {
    $storeScopeId = current_user_store_id();
    $targetStatus = trim((string) ($_POST['bulk_status'] ?? ''));
    if (!in_array($targetStatus, ['diproses', 'dikirim', 'selesai'], true)) {
        throw new InvalidArgumentException('Status massal tidak valid.');
    }

    $returnQuery = order_return_query_from_post($_POST, $storeScopeId);
    $ids = post_int_list('ids');
    if ($ids === []) {
        header('Location: pesanan.php?' . http_build_query(array_merge(['error' => 'noselection'], $returnQuery)));
        exit;
    }
    if (count($ids) > 100) {
        throw new InvalidArgumentException('Maksimal 100 pesanan per aksi massal.');
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $idTypes = str_repeat('i', count($ids));

    if ($storeScopeId !== null) {
        $ownStmt = $koneksi->prepare("SELECT COUNT(*) AS cnt FROM pesanan WHERE id_pesanan IN ($placeholders) AND id_toko = ?");
        $ownBind = [...$ids, $storeScopeId];
        $ownStmt->bind_param($idTypes . 'i', ...$ownBind);
        $ownStmt->execute();
        $ownedCount = (int) ($ownStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        if ($ownedCount !== count($ids)) {
            http_response_code(403);
            exit('Akses ditolak.');
        }
    }

    $eligibleSql = match ($targetStatus) {
        'diproses' => "status = 'baru'",
        'dikirim' => "status = 'diproses' AND id_mitra IS NOT NULL",
        default => "status IN ('baru', 'diproses', 'dikirim')",
    };

    $sql = "UPDATE pesanan SET status = ?, status_updated_at = NOW() WHERE id_pesanan IN ($placeholders) AND {$eligibleSql}";
    $bindTypes = 's' . $idTypes;
    $bindValues = [$targetStatus, ...$ids];
    if ($storeScopeId !== null) {
        $sql .= ' AND id_toko = ?';
        $bindTypes .= 'i';
        $bindValues[] = $storeScopeId;
    }

    $upd = $koneksi->prepare($sql);
    $upd->bind_param($bindTypes, ...$bindValues);
    $upd->execute();

    $resultFlag = $upd->affected_rows > 0 ? ['success' => 'bulk_status'] : ['error' => 'bulk_noop'];
    header('Location: pesanan.php?' . http_build_query(array_merge($resultFlag, $returnQuery)));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Status pesanan gagal diperbarui secara massal.');
}
