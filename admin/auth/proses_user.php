<?php
require '../../app/config/security.php';
require_admin(['admin']);
verify_csrf();
require '../../app/config/database.php';

$action = post_text('action', 20);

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
    $returnQ = post_text('return_q', 100, false);
    if ($returnQ !== '') {
        $query['q'] = $returnQ;
    }
    header('Location: users.php?' . http_build_query($query));
    exit;
};

if ($action === 'create') {
    $username = trim((string) ($_POST['username'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $role = trim((string) ($_POST['role'] ?? ''));
    $rawToko = filter_input(INPUT_POST, 'id_toko', FILTER_VALIDATE_INT);
    $storeId = ($role === 'toko' && $rawToko && $rawToko > 0) ? (int) $rawToko : null;

    $validationError = validate_new_user_input($username, $password, $role, $storeId);
    if ($validationError !== null) {
        header('Location: users.php?error=' . $validationError);
        exit;
    }

    try {
        if ($role === 'toko') {
            assert_existing_ids($koneksi, 'toko', 'id_toko', [$storeId], 'Toko');
        }
    } catch (InvalidArgumentException) {
        header('Location: users.php?error=toko');
        exit;
    }

    $dupStmt = $koneksi->prepare('SELECT id_user FROM users WHERE username = ? LIMIT 1');
    $dupStmt->bind_param('s', $username);
    $dupStmt->execute();
    if ($dupStmt->get_result()->fetch_assoc()) {
        header('Location: users.php?error=duplicate');
        exit;
    }

    $hash = password_hash($password, PASSWORD_DEFAULT);
    $ins = $koneksi->prepare('INSERT INTO users (username, password, role, id_toko, is_active) VALUES (?, ?, ?, ?, 1)');
    $ins->bind_param('sssi', $username, $hash, $role, $storeId);
    $ins->execute();

    header('Location: users.php?success=created');
    exit;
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
    if ($user['role'] === 'admin' && $nextActive === 0) {
        $cntStmt = $koneksi->prepare("SELECT COUNT(*) AS cnt FROM users WHERE role = 'admin' AND is_active = 1 AND id_user <> ?");
        $cntStmt->bind_param('i', $targetId);
        $cntStmt->execute();
        if ((int) ($cntStmt->get_result()->fetch_assoc()['cnt'] ?? 0) < 1) {
            $redirectUsers(['error' => 'last_admin']);
        }
    }

    $upd = $koneksi->prepare('UPDATE users SET is_active = ? WHERE id_user = ?');
    $upd->bind_param('ii', $nextActive, $targetId);
    $upd->execute();

    $redirectUsers(['success' => 'toggled']);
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
