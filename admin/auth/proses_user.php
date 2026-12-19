<?php
require '../../app/config/security.php';
require_admin(['admin']);
verify_csrf();
require '../../app/config/database.php';

$action = trim((string) ($_POST['action'] ?? ''));

$redirectUsers = static function (array $flash): never {
    $query = $flash;
    $returnRole = trim((string) ($_POST['return_role'] ?? ''));
    if (in_array($returnRole, ['admin', 'toko'], true)) {
        $query['role'] = $returnRole;
    }
    $returnStatus = trim((string) ($_POST['return_status'] ?? ''));
    if (in_array($returnStatus, ['aktif', 'nonaktif'], true)) {
        $query['status'] = $returnStatus;
    }
    $returnToko = filter_input(INPUT_POST, 'return_toko', FILTER_VALIDATE_INT);
    if ($returnToko !== false && $returnToko !== null && $returnToko > 0) {
        $query['toko'] = $returnToko;
    }
    $returnQ = mb_substr(trim((string) ($_POST['return_q'] ?? '')), 0, 100);
    if ($returnQ !== '') {
        $query['q'] = $returnQ;
    }
    header('Location: users.php?' . http_build_query($query));
    exit;
};

$hasOtherActiveAdmin = static function (int $excludeUserId) use ($koneksi): bool {
    $cntStmt = $koneksi->prepare("SELECT COUNT(*) AS cnt FROM users WHERE role = 'admin' AND is_active = 1 AND id_user <> ?");
    $cntStmt->bind_param('i', $excludeUserId);
    $cntStmt->execute();
    return (int) ($cntStmt->get_result()->fetch_assoc()['cnt'] ?? 0) >= 1;
};

$resolveRoleAndStore = static function () use ($koneksi, $redirectUsers): array {
    $role = trim((string) ($_POST['role'] ?? ''));
    if (!in_array($role, ['admin', 'toko'], true)) {
        $redirectUsers(['error' => 'role']);
    }
    $rawToko = filter_input(INPUT_POST, 'id_toko', FILTER_VALIDATE_INT);
    $storeId = ($role === 'toko' && $rawToko && $rawToko > 0) ? (int) $rawToko : null;
    if ($role === 'toko') {
        if ($storeId === null) {
            $redirectUsers(['error' => 'toko']);
        }
        try {
            assert_existing_ids($koneksi, 'toko', 'id_toko', [$storeId], 'Toko');
        } catch (InvalidArgumentException) {
            $redirectUsers(['error' => 'toko']);
        }
    }

    return [$role, $storeId];
};

if ($action === 'create') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    [$role, $storeId] = $resolveRoleAndStore();

    $validationError = validate_new_user_input($username, $password, $role, $storeId);
    if ($validationError !== null) {
        $redirectUsers(['error' => $validationError]);
    }

    $dupStmt = $koneksi->prepare('SELECT id_user FROM users WHERE username = ? LIMIT 1');
    $dupStmt->bind_param('s', $username);
    $dupStmt->execute();
    if ($dupStmt->get_result()->fetch_assoc()) {
        $redirectUsers(['error' => 'duplicate']);
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $ins = $koneksi->prepare('INSERT INTO users (username, password, role, id_toko, is_active) VALUES (?, ?, ?, ?, 1)');
    $ins->bind_param('sssi', $username, $hash, $role, $storeId);
    $ins->execute();

    $redirectUsers(['success' => 'created']);
}

if ($action === 'toggle') {
    try {
        $targetId = post_int('id_user');
    } catch (InvalidArgumentException) {
        $redirectUsers(['error' => 'notfound']);
    }

    if ($targetId === (int) ($_SESSION['id_user'] ?? 0)) {
        $redirectUsers(['error' => 'self']);
    }

    $stmt = $koneksi->prepare('SELECT id_user, role, is_active FROM users WHERE id_user = ? LIMIT 1');
    $stmt->bind_param('i', $targetId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    if (!$user) {
        $redirectUsers(['error' => 'notfound']);
    }

    $nextActive = (int) $user['is_active'] === 1 ? 0 : 1;
    if ($user['role'] === 'admin' && $nextActive === 0 && !$hasOtherActiveAdmin($targetId)) {
        $redirectUsers(['error' => 'last_admin']);
    }

    $upd = $koneksi->prepare('UPDATE users SET is_active = ? WHERE id_user = ?');
    $upd->bind_param('ii', $nextActive, $targetId);
    $upd->execute();

    $redirectUsers(['success' => 'toggled']);
}

if ($action === 'update_access') {
    try {
        $targetId = post_int('id_user');
    } catch (InvalidArgumentException) {
        $redirectUsers(['error' => 'notfound']);
    }

    if ($targetId === (int) ($_SESSION['id_user'] ?? 0)) {
        $redirectUsers(['error' => 'self_role']);
    }

    $stmt = $koneksi->prepare('SELECT id_user, role, is_active FROM users WHERE id_user = ? LIMIT 1');
    $stmt->bind_param('i', $targetId);
    $stmt->execute();
    $user = $stmt->get_result()->fetch_assoc();
    if (!$user) {
        $redirectUsers(['error' => 'notfound']);
    }

    [$role, $storeId] = $resolveRoleAndStore();
    if ($user['role'] === 'admin' && (int) $user['is_active'] === 1 && $role !== 'admin' && !$hasOtherActiveAdmin($targetId)) {
        $redirectUsers(['error' => 'last_admin']);
    }

    $upd = $koneksi->prepare('UPDATE users SET role = ?, id_toko = ? WHERE id_user = ?');
    $upd->bind_param('sii', $role, $storeId, $targetId);
    $upd->execute();

    $redirectUsers(['success' => 'access_updated']);
}

if ($action === 'reset_password') {
    try {
        $targetId = post_int('id_user');
    } catch (InvalidArgumentException) {
        $redirectUsers(['error' => 'notfound']);
    }

    if ($targetId === (int) ($_SESSION['id_user'] ?? 0)) {
        $redirectUsers(['error' => 'self_reset']);
    }

    $newPassword = (string) ($_POST['new_password'] ?? '');
    if (validate_password_rules($newPassword) !== null) {
        $redirectUsers(['error' => 'password']);
    }

    $stmt = $koneksi->prepare('SELECT id_user FROM users WHERE id_user = ? LIMIT 1');
    $stmt->bind_param('i', $targetId);
    $stmt->execute();
    if (!$stmt->get_result()->fetch_assoc()) {
        $redirectUsers(['error' => 'notfound']);
    }

    $hash = password_hash($newPassword, PASSWORD_DEFAULT);
    $upd = $koneksi->prepare('UPDATE users SET password = ? WHERE id_user = ?');
    $upd->bind_param('si', $hash, $targetId);
    $upd->execute();

    $redirectUsers(['success' => 'reset']);
}

$redirectUsers(['error' => 'notfound']);
