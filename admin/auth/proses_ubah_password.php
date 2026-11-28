<?php
require '../../app/config/security.php';
require_admin();
verify_csrf();
require '../../app/config/database.php';

$redirectError = static function (string $code): never {
    header('Location: ' . app_url('admin/auth/ubah_password.php?error=' . $code));
    exit;
};

$window = 15 * 60;
if (is_rate_limited('password_change', 5, $window)) {
    $redirectError('rate');
}

$userId = (int) ($_SESSION['id_user'] ?? 0);
if ($userId < 1) {
    $redirectError('notfound');
}

$stmt = $koneksi->prepare('SELECT id_user, password FROM users WHERE id_user = ? LIMIT 1');
$stmt->bind_param('i', $userId);
$stmt->execute();
$user = $stmt->get_result()->fetch_assoc();
if (!$user) {
    $redirectError('notfound');
}

$currentPassword = (string) ($_POST['current_password'] ?? '');
$newPassword = (string) ($_POST['new_password'] ?? '');
$confirmPassword = (string) ($_POST['confirm_password'] ?? '');

$validationError = validate_password_change($currentPassword, $newPassword, $confirmPassword, (string) $user['password']);
if ($validationError !== null) {
    if ($validationError === 'current') {
        record_rate_attempt('password_change', $window);
    }
    $redirectError($validationError);
}

$newHash = password_hash($newPassword, PASSWORD_DEFAULT);
$updateStmt = $koneksi->prepare('UPDATE users SET password = ? WHERE id_user = ?');
$updateStmt->bind_param('si', $newHash, $userId);
$updateStmt->execute();

clear_rate_limit('password_change');
session_regenerate_id(true);

header('Location: ' . app_url('admin/auth/ubah_password.php?success=updated'));
exit;
