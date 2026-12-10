<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

try {
    $storeScopeId = current_user_store_id();
    $availabilityRaw = trim((string) ($_POST['availability'] ?? ''));
    if (!in_array($availabilityRaw, ['0', '1'], true)) {
        throw new InvalidArgumentException('Status ketersediaan tidak valid.');
    }
    $nextAvailable = (int) $availabilityRaw;

    $ids = post_int_list('ids');
    if ($ids === []) {
        header('Location: ' . menu_return_target($_POST, $storeScopeId, ['error' => 'noselection']));
        exit;
    }
    if (count($ids) > 100) {
        throw new InvalidArgumentException('Maksimal 100 menu per aksi massal.');
    }

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $idTypes = str_repeat('i', count($ids));

    if ($storeScopeId !== null) {
        $ownStmt = $koneksi->prepare("SELECT COUNT(*) AS cnt FROM menu WHERE id_menu IN ($placeholders) AND id_toko = ?");
        $ownBind = [...$ids, $storeScopeId];
        $ownStmt->bind_param($idTypes . 'i', ...$ownBind);
        $ownStmt->execute();
        $ownedCount = (int) ($ownStmt->get_result()->fetch_assoc()['cnt'] ?? 0);
        if ($ownedCount !== count($ids)) {
            http_response_code(403);
            exit('Akses ditolak.');
        }

        $upd = $koneksi->prepare("UPDATE menu SET is_available = ? WHERE id_menu IN ($placeholders) AND id_toko = ?");
        $updBind = [$nextAvailable, ...$ids, $storeScopeId];
        $upd->bind_param('i' . $idTypes . 'i', ...$updBind);
    } else {
        $upd = $koneksi->prepare("UPDATE menu SET is_available = ? WHERE id_menu IN ($placeholders)");
        $updBind = [$nextAvailable, ...$ids];
        $upd->bind_param('i' . $idTypes, ...$updBind);
    }
    $upd->execute();

    $resultFlag = $upd->affected_rows > 0 ? ['success' => 'bulk_availability'] : ['error' => 'bulk_noop'];
    header('Location: ' . menu_return_target($_POST, $storeScopeId, $resultFlag));
    exit;
} catch (Throwable $error) {
    admin_error($error, 'Status ketersediaan menu gagal diperbarui secara massal.');
}
