<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/security.php';

function db_check_true(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

function db_check_invalid(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (InvalidArgumentException) {
        return;
    }

    fwrite(STDERR, "FAIL (expected InvalidArgumentException): {$label}\n");
    exit(1);
}

$host = getenv('DB_HOST') ?: 'localhost';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD') ?: '';
$dbName = getenv('DB_NAME') ?: 'db_streetfood';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($host, $user, $pass, $dbName);
$db->set_charset('utf8mb4');

$db->begin_transaction();
$inTransaction = true;

try {
    // 1. Pick a store with at least one menu and another store's menu for cross-store isolation checks
    $menuRow = $db->query(
        'SELECT m1.id_toko, m1.id_menu, m1.nama_menu, m1.harga, m2.id_menu AS other_menu_id
         FROM menu m1
         JOIN menu m2 ON m2.id_toko <> m1.id_toko
         LIMIT 1'
    )->fetch_assoc();
    db_check_true(is_array($menuRow), 'seed database contains menus across at least 2 stores');

    $storeId = (int) $menuRow['id_toko'];
    $menuId = (int) $menuRow['id_menu'];
    $menuPrice = (int) $menuRow['harga'];
    $otherMenuId = (int) $menuRow['other_menu_id'];

    // 2. Relation existence checks (assert_existing_ids & sync_relation_ids)
    assert_existing_ids($db, 'toko', 'id_toko', [$storeId], 'Toko');
    db_check_invalid(
        static fn() => assert_existing_ids($db, 'toko', 'id_toko', [9999999], 'Toko'),
        'assert_existing_ids rejects missing toko ID'
    );

    $mitraRow = $db->query('SELECT id_mitra FROM mitra ORDER BY id_mitra ASC LIMIT 1')->fetch_assoc();
    db_check_true(is_array($mitraRow), 'seed database contains at least 1 mitra');
    $mitraId = (int) $mitraRow['id_mitra'];
    sync_relation_ids($db, 'toko_mitra', 'id_toko', 'id_mitra', $storeId, [$mitraId], true);
    $relCheck = $db->prepare('SELECT COUNT(*) AS cnt FROM toko_mitra WHERE id_toko = ?');
    $relCheck->bind_param('i', $storeId);
    $relCheck->execute();
    db_check_true((int) $relCheck->get_result()->fetch_assoc()['cnt'] === 1, 'sync_relation_ids replaces toko_mitra cleanly');

    // 3. Cross-store menu rejection in checkout/order lookup
    $cartQty = parse_cart_payload(json_encode([$menuId => ['qty' => 2], $otherMenuId => ['qty' => 1]], JSON_THROW_ON_ERROR));
    $ids = array_keys($cartQty);
    $ph = implode(',', array_fill(0, count($ids), '?'));
    $stmt = $db->prepare("SELECT id_menu, nama_menu, harga FROM menu WHERE id_menu IN ($ph) AND id_toko = ?");
    $bind = [...$ids, $storeId];
    $stmt->bind_param(str_repeat('i', count($ids)) . 'i', ...$bind);
    $stmt->execute();
    $matched = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    db_check_true(count($matched) < count($ids), 'cross-store menu IDs are excluded when scoped by id_toko');

    // 4. Transactional order creation, server-side total, lookup & status update
    $qty = 3;
    $expectedTotal = $menuPrice * $qty;
    $orderStmt = $db->prepare(
        'INSERT INTO pesanan (id_toko, nama_pemesan, no_telepon, catatan, total, status) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $customer = 'Integration Test';
    $phone = '081234567890';
    $notes = 'Tes integrasi';
    $statusBaru = 'baru';
    $orderStmt->bind_param('isssis', $storeId, $customer, $phone, $notes, $expectedTotal, $statusBaru);
    $orderStmt->execute();
    $orderId = (int) $db->insert_id;
    db_check_true($orderId > 0, 'order insert returns generated id_pesanan');

    $detailStmt = $db->prepare(
        'INSERT INTO detail_pesanan (id_pesanan, id_menu, nama_menu, harga_satuan, jumlah, subtotal) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $detailStmt->bind_param('iisiii', $orderId, $menuId, $menuRow['nama_menu'], $menuPrice, $qty, $expectedTotal);
    $detailStmt->execute();

    $lookupStmt = $db->prepare(
        'SELECT p.id_pesanan, p.total, p.status, t.nama_toko FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko WHERE p.id_pesanan = ?'
    );
    $lookupStmt->bind_param('i', $orderId);
    $lookupStmt->execute();
    $lookedUp = $lookupStmt->get_result()->fetch_assoc();
    db_check_true(
        is_array($lookedUp) && (int) $lookedUp['total'] === $expectedTotal && $lookedUp['status'] === 'baru',
        'order lookup returns expected total and initial status'
    );

    $nextStatus = 'diproses';
    $updateStmt = $db->prepare('UPDATE pesanan SET status = ? WHERE id_pesanan = ?');
    $updateStmt->bind_param('si', $nextStatus, $orderId);
    $updateStmt->execute();
    db_check_true($db->affected_rows === 1, 'order status transition updates row');

    // 5. Admin password hash update round-trip
    $userRow = $db->query('SELECT id_user FROM users ORDER BY id_user ASC LIMIT 1')->fetch_assoc();
    db_check_true(is_array($userRow), 'seed database contains at least 1 admin user');
    $uid = (int) $userRow['id_user'];
    $newHash = password_hash('temporaryPass99', PASSWORD_DEFAULT);
    $pwStmt = $db->prepare('UPDATE users SET password = ? WHERE id_user = ?');
    $pwStmt->bind_param('si', $newHash, $uid);
    $pwStmt->execute();
    $checkPw = $db->prepare('SELECT password FROM users WHERE id_user = ?');
    $checkPw->bind_param('i', $uid);
    $checkPw->execute();
    $stored = (string) ($checkPw->get_result()->fetch_assoc()['password'] ?? '');
    db_check_true(password_verify('temporaryPass99', $stored), 'updated admin password hash verifies');
} finally {
    if ($inTransaction) {
        $db->rollback();
        $inTransaction = false;
    }
    $db->close();
}

echo "All DB integration checks passed.\n";
