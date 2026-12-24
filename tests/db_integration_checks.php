<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/security.php';
require_once __DIR__ . '/../admin/pesanan/_filters.php';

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
    $bayarRow = $db->query('SELECT id_metode FROM bayar ORDER BY id_metode ASC LIMIT 1')->fetch_assoc();
    db_check_true(is_array($bayarRow), 'seed database contains at least 1 payment method');
    $metodeId = (int) $bayarRow['id_metode'];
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

    // 3b. Menu availability toggle & checkout exclusion
    $availCheck = $db->prepare('SELECT id_menu FROM menu WHERE id_menu = ? AND id_toko = ? AND is_available = 1');
    $toggleMenu = $db->prepare('UPDATE menu SET is_available = ? WHERE id_menu = ?');
    $zero = 0;
    $one = 1;
    $toggleMenu->bind_param('ii', $zero, $menuId);
    $toggleMenu->execute();
    $availCheck->bind_param('ii', $menuId, $storeId);
    $availCheck->execute();
    db_check_true($availCheck->get_result()->num_rows === 0, 'sold-out menu is excluded when filtering is_available = 1');
    $toggleMenu->bind_param('ii', $one, $menuId);
    $toggleMenu->execute();
    $availCheck->bind_param('ii', $menuId, $storeId);
    $availCheck->execute();
    db_check_true($availCheck->get_result()->num_rows === 1, 'restored menu reappears when is_available = 1');

    // 4. Transactional order creation with delivery partner, payment method, address, and courier token
    $qty = 3;
    $expectedTotal = $menuPrice * $qty;
    $orderStmt = $db->prepare(
        'INSERT INTO pesanan (id_toko, id_mitra, id_metode, nama_pemesan, no_telepon, alamat_pengiriman, catatan, total, status, delivery_token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $customer = 'Integration Test';
    $phone = '081234567890';
    $address = 'Jl. Gegerkalong Girang No. 99';
    $notes = 'Tes integrasi';
    $statusBaru = 'baru';
    $deliveryToken = generate_delivery_token();
    $orderStmt->bind_param('iiissssiss', $storeId, $mitraId, $metodeId, $customer, $phone, $address, $notes, $expectedTotal, $statusBaru, $deliveryToken);
    $orderStmt->execute();
    $orderId = (int) $db->insert_id;
    db_check_true($orderId > 0, 'order insert returns generated id_pesanan');

    $detailStmt = $db->prepare(
        'INSERT INTO detail_pesanan (id_pesanan, id_menu, nama_menu, harga_satuan, jumlah, subtotal) VALUES (?, ?, ?, ?, ?, ?)'
    );
    $detailStmt->bind_param('iisiii', $orderId, $menuId, $menuRow['nama_menu'], $menuPrice, $qty, $expectedTotal);
    $detailStmt->execute();

    $lookupStmt = $db->prepare(
        'SELECT p.id_pesanan, p.total, p.status, p.id_mitra, p.id_metode, p.alamat_pengiriman, p.delivery_token, t.nama_toko, m.nama_mitra, b.metode_pembayaran
         FROM pesanan p
         JOIN toko t ON t.id_toko = p.id_toko
         LEFT JOIN mitra m ON m.id_mitra = p.id_mitra
         LEFT JOIN bayar b ON b.id_metode = p.id_metode
         WHERE p.id_pesanan = ?'
    );
    $lookupStmt->bind_param('i', $orderId);
    $lookupStmt->execute();
    $lookedUp = $lookupStmt->get_result()->fetch_assoc();
    db_check_true(
        is_array($lookedUp)
            && (int) $lookedUp['total'] === $expectedTotal
            && $lookedUp['status'] === 'baru'
            && (int) $lookedUp['id_mitra'] === $mitraId
            && (int) $lookedUp['id_metode'] === $metodeId
            && $lookedUp['alamat_pengiriman'] === $address
            && $lookedUp['delivery_token'] === $deliveryToken
            && !empty($lookedUp['nama_mitra'])
            && !empty($lookedUp['metode_pembayaran']),
        'order lookup returns expected total, delivery address, courier token, partner, payment method, and status'
    );

    $publicBundle = fetch_public_order_with_details($db, $orderId, $storeId);
    db_check_true(
        is_array($publicBundle)
            && (int) ($publicBundle['order']['id_pesanan'] ?? 0) === $orderId
            && count($publicBundle['details'] ?? []) === 1
            && (int) ($publicBundle['details'][0]['jumlah'] ?? 0) === $qty
            && fetch_public_order_with_details($db, $orderId, $storeId + 999999) === null
            && fetch_public_order_with_details($db, 99999999) === null,
        'fetch_public_order_with_details loads matching order and details and rejects mismatched or missing orders'
    );

    $nextStatus = 'dikirim';
    $updateStmt = $db->prepare('UPDATE pesanan SET status = ?, status_updated_at = NOW() WHERE id_pesanan = ?');
    $updateStmt->bind_param('si', $nextStatus, $orderId);
    $updateStmt->execute();
    db_check_true($db->affected_rows === 1, 'order status transition to dikirim updates row');

    $cancelReason = 'Bahan baku habis saat uji integrasi';
    $cancelUpdate = $db->prepare("UPDATE pesanan SET status = 'dibatalkan', alasan_batal = ?, status_updated_at = NOW() WHERE id_pesanan = ?");
    $cancelUpdate->bind_param('si', $cancelReason, $orderId);
    $cancelUpdate->execute();
    $cancelCheck = $db->prepare('SELECT status, alasan_batal, status_updated_at FROM pesanan WHERE id_pesanan = ?');
    $cancelCheck->bind_param('i', $orderId);
    $cancelCheck->execute();
    $cancelRow = $cancelCheck->get_result()->fetch_assoc();
    db_check_true(
        is_array($cancelRow)
            && $cancelRow['status'] === 'dibatalkan'
            && $cancelRow['alasan_batal'] === $cancelReason
            && !empty($cancelRow['status_updated_at']),
        'pesanan.alasan_batal and status_updated_at persist cleanly'
    );
    $restoreStatus = $db->prepare("UPDATE pesanan SET status = 'dikirim', alasan_batal = NULL WHERE id_pesanan = ?");
    $restoreStatus->bind_param('i', $orderId);
    $restoreStatus->execute();

    // 4b. Store pause flag round-trip and top-selling menu aggregation (excluding dibatalkan)
    $pauseStmt = $db->prepare('UPDATE toko SET is_paused = ? WHERE id_toko = ?');
    $pauseStmt->bind_param('ii', $one, $storeId);
    $pauseStmt->execute();
    $pauseRead = $db->prepare('SELECT is_paused FROM toko WHERE id_toko = ?');
    $pauseRead->bind_param('i', $storeId);
    $pauseRead->execute();
    db_check_true((int) $pauseRead->get_result()->fetch_assoc()['is_paused'] === 1, 'toko.is_paused persists pause flag');
    $pauseStmt->bind_param('ii', $zero, $storeId);
    $pauseStmt->execute();

    $cancelQty = 99;
    $cancelTotal = $menuPrice * $cancelQty;
    $statusCancel = 'dibatalkan';
    $nullAddr = null;
    $nullToken = null;
    $orderStmt->bind_param('iiissssiss', $storeId, $mitraId, $metodeId, $customer, $phone, $nullAddr, $notes, $cancelTotal, $statusCancel, $nullToken);
    $orderStmt->execute();
    $cancelledOrderId = (int) $db->insert_id;
    $detailStmt->bind_param('iisiii', $cancelledOrderId, $menuId, $menuRow['nama_menu'], $menuPrice, $cancelQty, $cancelTotal);
    $detailStmt->execute();

    $aggStmt = $db->prepare(
        "SELECT COALESCE(SUM(dp.jumlah), 0) AS qty_sold
         FROM detail_pesanan dp
         JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
         WHERE p.status <> 'dibatalkan' AND dp.id_pesanan IN (?, ?)"
    );
    $aggStmt->bind_param('ii', $orderId, $cancelledOrderId);
    $aggStmt->execute();
    db_check_true(
        (int) $aggStmt->get_result()->fetch_assoc()['qty_sold'] === $qty,
        'top-selling menu aggregation excludes dibatalkan orders'
    );

    $activeItems = fetch_order_item_summary($db, build_order_filters($storeId, ['q' => $customer]));
    $activeQtySum = array_sum(array_map(static fn(array $r): int => (int) $r['qty_sold'], $activeItems));
    db_check_true(
        $activeQtySum === $qty,
        'fetch_order_item_summary excludes dibatalkan orders by default'
    );
    $menuSearchFilters = build_order_filters($storeId, ['q' => (string) $menuRow['nama_menu']]);
    $menuSearchStmt = $db->prepare(
        "SELECT p.id_pesanan FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko {$menuSearchFilters['whereSql']}"
    );
    $menuSearchStmt->bind_param($menuSearchFilters['types'], ...$menuSearchFilters['params']);
    $menuSearchStmt->execute();
    $menuSearchIds = array_column($menuSearchStmt->get_result()->fetch_all(MYSQLI_ASSOC), 'id_pesanan');
    db_check_true(
        in_array($orderId, array_map('intval', $menuSearchIds), true),
        'build_order_filters matches orders by ordered detail_pesanan.nama_menu'
    );
    $cancelledItems = fetch_order_item_summary($db, build_order_filters($storeId, ['status' => 'dibatalkan', 'q' => $customer]));
    $cancelledQtySum = array_sum(array_map(static fn(array $r): int => (int) $r['qty_sold'], $cancelledItems));
    db_check_true(
        $cancelledQtySum === $cancelQty,
        'fetch_order_item_summary includes dibatalkan orders when explicitly filtered'
    );

    // 4b. Courier delivery performance summary & mitra filter (excludes cancelled orders, computes avg minutes)
    $mitraCreate = $db->prepare('INSERT INTO mitra (nama_mitra, logo) VALUES (?, ?)');
    $testMitraName = 'KurirUji_' . bin2hex(random_bytes(3));
    $emptyLogo = '';
    $mitraCreate->bind_param('ss', $testMitraName, $emptyLogo);
    $mitraCreate->execute();
    $testMitraId = (int) $db->insert_id;

    $delivCustomer = 'KurirPelanggan_' . bin2hex(random_bytes(3));
    $delivInsert = $db->prepare(
        "INSERT INTO pesanan (id_toko, id_mitra, nama_pemesan, no_telepon, catatan, total, status, tanggal_pesanan, status_updated_at)
         VALUES (?, ?, ?, '081234567890', 'Antar uji', ?, ?, NOW() - INTERVAL 45 MINUTE, NOW())"
    );
    $delivStatusDone = 'selesai';
    $delivInsert->bind_param('iisis', $storeId, $testMitraId, $delivCustomer, $expectedTotal, $delivStatusDone);
    $delivInsert->execute();

    $delivStatusCancel = 'dibatalkan';
    $delivInsert->bind_param('iisis', $storeId, $testMitraId, $delivCustomer, $expectedTotal, $delivStatusCancel);
    $delivInsert->execute();

    $mitraRows = fetch_mitra_delivery_summary($db, build_order_filters($storeId, ['mitra' => (string) $testMitraId]));
    db_check_true(
        count($mitraRows) === 1
            && (int) $mitraRows[0]['id_mitra'] === $testMitraId
            && (int) $mitraRows[0]['total_deliveries'] === 1
            && (int) $mitraRows[0]['completed_deliveries'] === 1
            && (int) $mitraRows[0]['avg_minutes'] === 45,
        'fetch_mitra_delivery_summary excludes cancelled orders and computes completion duration in minutes'
    );

    $directRows = fetch_mitra_delivery_summary($db, build_order_filters($storeId, ['mitra' => 'direct']));
    db_check_true(count($directRows) === 0, 'fetch_mitra_delivery_summary returns empty for mitra=direct');

    $bayarNoneFilter = build_order_filters($storeId, ['bayar' => 'none', 'q' => $delivCustomer]);
    db_check_true(
        str_contains($bayarNoneFilter['whereSql'], 'p.id_metode IS NULL') && ($bayarNoneFilter['activeQuery']['bayar'] ?? '') === 'none',
        'build_order_filters handles bayar=none filter'
    );
    $paymentSummary = fetch_order_payment_summary($db, $bayarNoneFilter);
    db_check_true(
        count($paymentSummary) === 1
            && (int) $paymentSummary[0]['id_metode'] === 0
            && (int) $paymentSummary[0]['order_count'] === 1
            && (int) $paymentSummary[0]['revenue'] === $expectedTotal,
        'fetch_order_payment_summary aggregates non-cancelled orders per payment method'
    );
    $channelSummary = fetch_order_channel_summary($db, $bayarNoneFilter);
    db_check_true(
        count($channelSummary) === 1
            && $channelSummary[0]['channel_key'] === 'courier'
            && (int) $channelSummary[0]['order_count'] === 1,
        'fetch_order_channel_summary separates courier and direct pickup orders'
    );

    $courierFilter = build_order_filters($storeId, ['mitra' => 'courier', 'q' => $delivCustomer]);
    db_check_true(
        str_contains($courierFilter['whereSql'], 'p.id_mitra IS NOT NULL') && ($courierFilter['activeQuery']['mitra'] ?? '') === 'courier',
        'build_order_filters handles mitra=courier filter'
    );
    $courierSummary = fetch_order_channel_summary($db, $courierFilter);
    db_check_true(
        count($courierSummary) === 1 && $courierSummary[0]['channel_key'] === 'courier',
        'mitra=courier filter includes courier-delivered orders'
    );

    // 5. Multi-role users & store-owner account creation round-trip
    $userRow = $db->query("SELECT id_user, role, is_active FROM users WHERE role = 'admin' ORDER BY id_user ASC LIMIT 1")->fetch_assoc();
    db_check_true(is_array($userRow) && (int) $userRow['is_active'] === 1, 'seed database contains active admin user');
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

    $ownerName = 'owner_test_' . bin2hex(random_bytes(3));
    $ownerRole = 'toko';
    $ownerStmt = $db->prepare('INSERT INTO users (username, password, role, id_toko, is_active) VALUES (?, ?, ?, ?, 1)');
    $ownerStmt->bind_param('sssi', $ownerName, $newHash, $ownerRole, $storeId);
    $ownerStmt->execute();
    $ownerId = (int) $db->insert_id;
    db_check_true($ownerId > 0, 'store-owner account inserts with id_toko FK');

    $fetchOwner = $db->prepare('SELECT role, id_toko, is_active FROM users WHERE id_user = ?');
    $fetchOwner->bind_param('i', $ownerId);
    $fetchOwner->execute();
    $ownerRow = $fetchOwner->get_result()->fetch_assoc();
    db_check_true(
        is_array($ownerRow) && $ownerRow['role'] === 'toko' && (int) $ownerRow['id_toko'] === $storeId && (int) $ownerRow['is_active'] === 1,
        'store-owner account preserves role, id_toko, and active flag'
    );

    // 6. Verify store operational notice column (catatan_toko), WIB timezone sync, and migration status table
    $noticeText = 'Promo E2E 2026';
    $noticeStmt = $db->prepare('UPDATE toko SET catatan_toko = ? WHERE id_toko = ?');
    $noticeStmt->bind_param('si', $noticeText, $storeId);
    $noticeStmt->execute();
    $readNotice = $db->prepare('SELECT catatan_toko FROM toko WHERE id_toko = ?');
    $readNotice->bind_param('i', $storeId);
    $readNotice->execute();
    db_check_true(
        ($readNotice->get_result()->fetch_assoc()['catatan_toko'] ?? null) === $noticeText,
        'toko.catatan_toko persists operational notice inside transaction'
    );

    (static function (): void {
        require __DIR__ . '/../app/config/database.php';
        $tzRow = $koneksi->query("SELECT @@session.time_zone AS tz")->fetch_assoc();
        db_check_true(($tzRow['tz'] ?? '') === '+07:00', 'app/config/database.php synchronizes session time_zone to +07:00 (WIB)');
        $koneksi->close();
    })();
    $migCheck = $db->query("SHOW TABLES LIKE 'schema_migrations'")->fetch_row();
    db_check_true($migCheck !== null, 'schema_migrations table is initialized');

    // 7. Verify store performance summary helper aggregates active orders inside transaction
    require_once __DIR__ . '/../admin/pesanan/_filters.php';
    $storeSummary = fetch_store_performance_summary($db, build_order_filters($storeId, []));
    $foundSummary = array_values(array_filter($storeSummary, static fn(array $r): bool => (int) $r['id_toko'] === $storeId));
    db_check_true(
        count($foundSummary) === 1
            && array_key_exists('jam_buka', $foundSummary[0])
            && array_key_exists('jam_tutup', $foundSummary[0])
            && (int) $foundSummary[0]['total_orders'] >= 1
            && (int) $foundSummary[0]['total_revenue'] >= $expectedTotal,
        'fetch_store_performance_summary aggregates non-cancelled orders, revenue, and hours per store'
    );

    // 8. Verify composite status/date indexes exist on pesanan
    $indexRows = $db->query('SHOW INDEX FROM pesanan')->fetch_all(MYSQLI_ASSOC);
    $indexNames = array_unique(array_column($indexRows, 'Key_name'));
    db_check_true(
        in_array('idx_pesanan_toko_status', $indexNames, true)
            && in_array('idx_pesanan_status_tanggal', $indexNames, true)
            && in_array('idx_pesanan_tanggal', $indexNames, true),
        'pesanan table has composite status and date indexes'
    );

    // 9. Verify sync_store_rating() updates toko.rating accurately on insert and delete
    $tmpStoreIns = $db->prepare(
        "INSERT INTO toko (nama_toko, foto_outlet, lokasi, status_halal, no_telepon, rating)
         VALUES ('Toko Rating Uji', '', 'Jl. Gegerkalong', 'tersertifikasi', '081234567890', NULL)"
    );
    $tmpStoreIns->execute();
    $tmpStoreId = (int) $db->insert_id;

    $revIns = $db->prepare('INSERT INTO review (id_toko, nama_pengulas, rating, komentar) VALUES (?, ?, ?, ?)');
    $revAuthor = 'Penguji';
    $revText = 'Enak';
    $r5 = 5;
    $r4 = 4;
    $revIns->bind_param('isis', $tmpStoreId, $revAuthor, $r5, $revText);
    $revIns->execute();
    $revIns->bind_param('isis', $tmpStoreId, $revAuthor, $r4, $revText);
    $revIns->execute();
    sync_store_rating($db, $tmpStoreId);

    $ratingRead = $db->prepare('SELECT rating FROM toko WHERE id_toko = ?');
    $ratingRead->bind_param('i', $tmpStoreId);
    $ratingRead->execute();
    $ratingVal = $ratingRead->get_result()->fetch_assoc()['rating'] ?? null;
    db_check_true((string) $ratingVal === '4.50', 'sync_store_rating computes rounded average rating');

    $delTmpRevs = $db->prepare('DELETE FROM review WHERE id_toko = ?');
    $delTmpRevs->bind_param('i', $tmpStoreId);
    $delTmpRevs->execute();
    sync_store_rating($db, $tmpStoreId);
    $ratingRead->execute();
    $clearedRating = $ratingRead->get_result()->fetch_assoc()['rating'] ?? null;
    db_check_true($clearedRating === null, 'sync_store_rating resets rating to NULL when no reviews remain');

    // 10. Verify all non-empty mitra & bayar logos exist in public/assets/images/logo/
    foreach (['mitra', 'bayar'] as $logoTable) {
        $logoRows = $db->query("SELECT logo FROM {$logoTable}")->fetch_all(MYSQLI_ASSOC);
        foreach ($logoRows as $lr) {
            $logoFile = (string) ($lr['logo'] ?? '');
            if ($logoFile !== '' && !preg_match('/^https?:\/\//i', $logoFile)) {
                db_check_true(
                    is_file(__DIR__ . '/../public/assets/images/logo/' . $logoFile),
                    "{$logoTable} logo file exists on disk: {$logoFile}"
                );
            }
        }
    }

    // 11. Verify fetch_rasa_keys() and detail_pesanan order-history lock check
    $rasaKeys = fetch_rasa_keys($db);
    db_check_true(
        in_array('pedas', $rasaKeys, true) && in_array('manis', $rasaKeys, true) && $rasaKeys[0] === 'pedas',
        'fetch_rasa_keys returns normalized flavor keys in canonical order'
    );
    $ordHistCheck = $db->prepare('SELECT 1 FROM detail_pesanan WHERE id_menu = ? LIMIT 1');
    $ordHistCheck->bind_param('i', $menuId);
    $ordHistCheck->execute();
    db_check_true(
        $ordHistCheck->get_result()->num_rows === 1,
        'detail_pesanan order-history check detects ordered menu item'
    );

    $detailsMap = fetch_order_details_map($db, [$orderId, $orderId, 0, -5]);
    db_check_true(
        count($detailsMap) === 1
            && isset($detailsMap[$orderId][0])
            && (int) $detailsMap[$orderId][0]['jumlah'] === $qty,
        'fetch_order_details_map deduplicates IDs and fetches ordered item details'
    );

    // 12. Verify bulk_status FOR UPDATE token lock pattern executes cleanly in transaction
    $bulkLockStmt = $db->prepare(
        "SELECT id_pesanan FROM pesanan WHERE id_pesanan IN (?) AND status = 'diproses' AND id_mitra IS NOT NULL AND (delivery_token IS NULL OR delivery_token = '') FOR UPDATE"
    );
    $bulkLockStmt->bind_param('i', $orderId);
    $bulkLockStmt->execute();
    db_check_true(
        is_array($bulkLockStmt->get_result()->fetch_all(MYSQLI_ASSOC)),
        'bulk_status FOR UPDATE token lookup executes cleanly inside transaction'
    );

    // 13. Verify has_duplicate_master_name checks case-insensitively with exclusion ID and rejects unknown tables
    $katRow = $db->query('SELECT id_kategori, kategori_makanan FROM kategori ORDER BY id_kategori ASC LIMIT 1')->fetch_assoc();
    db_check_true(is_array($katRow), 'seed database contains at least 1 category');
    $katId = (int) $katRow['id_kategori'];
    $katName = (string) $katRow['kategori_makanan'];
    db_check_true(
        has_duplicate_master_name($db, 'kategori', '  ' . strtoupper($katName) . '  ') === true
            && has_duplicate_master_name($db, 'kategori', strtoupper($katName), $katId) === false
            && has_duplicate_master_name($db, 'kategori', 'KategoriUnik_' . bin2hex(random_bytes(3))) === false,
        'has_duplicate_master_name detects case-insensitive duplicates and honors excludeId'
    );
    db_check_invalid(
        static fn(): bool => has_duplicate_master_name($db, 'users', 'admin1'),
        'has_duplicate_master_name rejects non-allowlisted tables'
    );

    // 14. Verify fetch_customer_retention_summary merges 08/+62 phones, picks latest name, and excludes cancelled orders
    $retPrefix = '0899' . substr((string) random_int(1000000, 9999999), 0, 7);
    $retPhoneA = $retPrefix;
    $retPhoneB = '+62 ' . substr($retPrefix, 1, 3) . '-' . substr($retPrefix, 4);
    $retPhoneSingle = '0888' . substr((string) random_int(1000000, 9999999), 0, 7);
    $retIns = $db->prepare(
        "INSERT INTO pesanan (id_toko, nama_pemesan, no_telepon, total, status, tanggal_pesanan)
         VALUES (?, ?, ?, ?, ?, ?)"
    );
    $retStoreId = $storeId;
    $retName1 = 'Retensi Awal';
    $retAmt1 = 15000;
    $retDone = 'selesai';
    $retTs1 = '2026-12-01 10:00:00';
    $retIns->bind_param('ississ', $retStoreId, $retName1, $retPhoneA, $retAmt1, $retDone, $retTs1);
    $retIns->execute();

    $retName2 = 'Retensi Terbaru';
    $retAmt2 = 25000;
    $retTs2 = '2026-12-05 14:00:00';
    $retIns->bind_param('ississ', $retStoreId, $retName2, $retPhoneB, $retAmt2, $retDone, $retTs2);
    $retIns->execute();

    $retNameCancel = 'Retensi Batal';
    $retAmtCancel = 99000;
    $retCancel = 'dibatalkan';
    $retTs3 = '2026-12-06 16:00:00';
    $retIns->bind_param('ississ', $retStoreId, $retNameCancel, $retPhoneA, $retAmtCancel, $retCancel, $retTs3);
    $retIns->execute();

    $retNameOther = 'Pelanggan Tunggal';
    $retAmtOther = 12000;
    $retIns->bind_param('ississ', $retStoreId, $retNameOther, $retPhoneSingle, $retAmtOther, $retDone, $retTs2);
    $retIns->execute();

    $retSummary = fetch_customer_retention_summary($db, build_order_filters($retStoreId, ['q' => 'Retensi']), 5);
    db_check_true(
        (int) $retSummary['unique_customers'] === 1
            && (int) $retSummary['repeat_customers'] === 1
            && (int) $retSummary['repeat_orders'] === 2
            && (int) $retSummary['total_orders'] === 2
            && count($retSummary['customers']) === 1
            && ($retSummary['customers'][0]['customer_name'] ?? '') === 'Retensi Terbaru'
            && (int) ($retSummary['customers'][0]['order_count'] ?? 0) === 2
            && (int) ($retSummary['customers'][0]['total_spent'] ?? 0) === 40000,
        'fetch_customer_retention_summary consolidates 08/+62 phone variants, picks latest name, and excludes cancelled orders'
    );

    // 15. Verify normalized phone search in build_order_filters matches 08-formatted orders when searched with +62 format
    $normPhoneFilters = build_order_filters($retStoreId, ['q' => $retPhoneB]);
    $normPhoneStmt = $db->prepare(
        "SELECT p.id_pesanan FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko {$normPhoneFilters['whereSql']}"
    );
    $normPhoneStmt->bind_param($normPhoneFilters['types'], ...$normPhoneFilters['params']);
    $normPhoneStmt->execute();
    $normMatchedRows = $normPhoneStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    db_check_true(
        count($normMatchedRows) === 3,
        'build_order_filters matches all 08 and +62 phone variants in SQL'
    );

    // 16. Verify order_sort_options, build_order_filters sort=oldest ordering, and order_return_query_from_post return_sort
    $sortOpts = order_sort_options();
    $oldestFilters = build_order_filters($retStoreId, ['sort' => 'oldest', 'q' => 'Retensi']);
    $invalidSortFilters = build_order_filters($retStoreId, ['sort' => 'invalid_sort']);
    $returnWithSort = order_return_query_from_post(['return_sort' => 'oldest', 'return_status' => 'baru'], null);
    $returnInvalidSort = order_return_query_from_post(['return_sort' => 'bad'], null);
    $oldestStmt = $db->prepare(
        "SELECT p.id_pesanan, p.tanggal_pesanan FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko {$oldestFilters['whereSql']} ORDER BY {$oldestFilters['orderSql']}"
    );
    $oldestStmt->bind_param($oldestFilters['types'], ...$oldestFilters['params']);
    $oldestStmt->execute();
    $oldestRows = $oldestStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    db_check_true(
        isset($sortOpts['oldest'])
            && ($oldestFilters['sort'] ?? '') === 'oldest'
            && ($oldestFilters['activeQuery']['sort'] ?? '') === 'oldest'
            && ($invalidSortFilters['sort'] ?? null) === ''
            && ($returnWithSort['sort'] ?? '') === 'oldest'
            && !isset($returnInvalidSort['sort'])
            && count($oldestRows) >= 2
            && (string) $oldestRows[0]['tanggal_pesanan'] <= (string) $oldestRows[1]['tanggal_pesanan'],
        'order_sort_options and build_order_filters sort=oldest order oldest orders first and preserve return_sort'
    );

    // 17. Verify fetch_order_cancel_reasons aggregates non-empty cancelled reasons only
    $cancelReason1 = 'Stok menu habis';
    $cancelReason2 = 'Permintaan pembeli';
    $insCancel = $db->prepare(
        "INSERT INTO pesanan (id_toko, nama_pemesan, no_telepon, total, status, alasan_batal, tanggal_pesanan) VALUES (?, ?, '081211122233', 18000, ?, ?, ?)"
    );
    $cStatus = 'dibatalkan';
    $cDoneStatus = 'selesai';
    $cBlank = '   ';
    $cName = 'Uji Batal';
    $insCancel->bind_param('issss', $retStoreId, $cName, $cStatus, $cancelReason1, $retTs3);
    $insCancel->execute();
    $insCancel->bind_param('issss', $retStoreId, $cName, $cStatus, $cancelReason1, $retTs3);
    $insCancel->execute();
    $insCancel->bind_param('issss', $retStoreId, $cName, $cStatus, $cancelReason2, $retTs3);
    $insCancel->execute();
    $insCancel->bind_param('issss', $retStoreId, $cName, $cStatus, $cBlank, $retTs3);
    $insCancel->execute();
    $insCancel->bind_param('issss', $retStoreId, $cName, $cDoneStatus, $cancelReason2, $retTs3);
    $insCancel->execute();

    $reasonSummary = fetch_order_cancel_reasons($db, build_order_filters($retStoreId, []));
    db_check_true(
        count($reasonSummary) === 2
            && ($reasonSummary[0]['reason'] ?? '') === $cancelReason1
            && (int) ($reasonSummary[0]['cancel_count'] ?? 0) === 2
            && ($reasonSummary[1]['reason'] ?? '') === $cancelReason2
            && (int) ($reasonSummary[1]['cancel_count'] ?? 0) === 1,
        'fetch_order_cancel_reasons ranks non-empty cancellation reasons and ignores non-cancelled or blank rows'
    );

    // 18. Verify build_order_filters keyword search matches p.catatan and p.alasan_batal in SQL
    $insNote = $db->prepare(
        "INSERT INTO pesanan (id_toko, nama_pemesan, no_telepon, catatan, total, status, tanggal_pesanan) VALUES (?, 'Pemesan Catatan', '081299988877', ?, 20000, 'baru', ?)"
    );
    $uniqueNote = 'TanpaSeledriKacang-DBCheck';
    $insNote->bind_param('iss', $retStoreId, $uniqueNote, $retTs3);
    $insNote->execute();

    $noteSearch = build_order_filters($retStoreId, ['q' => 'TanpaSeledriKacang']);
    $noteStmt = $db->prepare("SELECT p.id_pesanan FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko {$noteSearch['whereSql']}");
    $noteStmt->bind_param($noteSearch['types'], ...$noteSearch['params']);
    $noteStmt->execute();
    $noteRows = $noteStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $reasonSearch = build_order_filters($retStoreId, ['status' => 'dibatalkan', 'q' => $cancelReason1]);
    $reasonStmt = $db->prepare("SELECT p.id_pesanan FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko {$reasonSearch['whereSql']}");
    $reasonStmt->bind_param($reasonSearch['types'], ...$reasonSearch['params']);
    $reasonStmt->execute();
    $reasonRows = $reasonStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    db_check_true(
        count($noteRows) === 1 && count($reasonRows) === 2,
        'build_order_filters searches customer notes and cancellation reasons accurately in SQL'
    );

    // 19. Verify metrics-only fetch_customer_retention_summary($limit = 0) and catatan=1 SQL filter
    $retMetricsOnly = fetch_customer_retention_summary($db, build_order_filters($retStoreId, ['q' => 'Retensi']), 0);
    db_check_true(
        (int) ($retMetricsOnly['unique_customers'] ?? 0) === 1
            && (int) ($retMetricsOnly['repeat_customers'] ?? 0) === 1
            && (int) ($retMetricsOnly['total_orders'] ?? 0) === 2
            && ($retMetricsOnly['customers'] ?? null) === [],
        'fetch_customer_retention_summary with limit=0 returns aggregate metrics without fetching customer rows'
    );

    $catatanOnlyFilter = build_order_filters($retStoreId, ['catatan' => '1', 'q' => 'Pemesan Catatan']);
    $catatanStmt = $db->prepare("SELECT p.id_pesanan FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko {$catatanOnlyFilter['whereSql']}");
    $catatanStmt->bind_param($catatanOnlyFilter['types'], ...$catatanOnlyFilter['params']);
    $catatanStmt->execute();
    $catatanRows = $catatanStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $noNoteFilter = build_order_filters($retStoreId, ['catatan' => '1', 'q' => 'Retensi']);
    $noNoteStmt = $db->prepare("SELECT p.id_pesanan FROM pesanan p JOIN toko t ON t.id_toko = p.id_toko {$noNoteFilter['whereSql']}");
    $noNoteStmt->bind_param($noNoteFilter['types'], ...$noNoteFilter['params']);
    $noNoteStmt->execute();
    $noNoteRows = $noNoteStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    db_check_true(
        count($catatanRows) === 1 && count($noNoteRows) === 0,
        'build_order_filters with catatan=1 returns only orders with non-blank customer notes'
    );

    // 20. Verify toko_setup_incomplete_sql matches store missing menus/payments/owners
    require_once __DIR__ . '/../admin/toko/_filters.php';
    $db->query("INSERT INTO toko (nama_toko, foto_outlet, lokasi, jam_buka, jam_tutup, status_halal, no_telepon) VALUES ('Toko Setup Check', '', 'Jl. Gegerkalong', '08:00:00', '20:00:00', 'tersertifikasi', '081234567890')");
    $setupStoreId = (int) $db->insert_id;
    $setupCheckStmt = $db->prepare('SELECT t.id_toko FROM toko t WHERE t.id_toko = ? AND ' . toko_setup_incomplete_sql());
    $setupCheckStmt->bind_param('i', $setupStoreId);
    $setupCheckStmt->execute();
    db_check_true(
        $setupCheckStmt->get_result()->num_rows === 1,
        'toko_setup_incomplete_sql matches a store missing menus, payment methods, or active owners'
    );

    // 21. Verify menu rasa EXISTS and missing-photo SQL predicates
    $db->query("INSERT INTO menu (id_toko, id_kategori, nama_menu, foto_menu, deskripsi, harga, is_available) VALUES ($setupStoreId, $katId, 'Menu Tanpa Foto', '', 'Uji filter foto dan rasa', 11000, 1)");
    $noPhotoMenuId = (int) $db->insert_id;
    $rasaRow = $db->query('SELECT id_rasa FROM rasa ORDER BY id_rasa ASC LIMIT 1')->fetch_assoc();
    $testRasaId = (int) ($rasaRow['id_rasa'] ?? 0);
    if ($testRasaId > 0) {
        $insMenuRasa = $db->prepare('INSERT INTO menu_rasa (id_menu, id_rasa) VALUES (?, ?)');
        $insMenuRasa->bind_param('ii', $noPhotoMenuId, $testRasaId);
        $insMenuRasa->execute();
    }
    $menuTriStmt = $db->prepare(
        "SELECT m.id_menu FROM menu m WHERE m.id_toko = ? AND TRIM(COALESCE(m.foto_menu, '')) = ''"
        . ($testRasaId > 0 ? ' AND EXISTS (SELECT 1 FROM menu_rasa mr WHERE mr.id_menu = m.id_menu AND mr.id_rasa = ?)' : '')
    );
    if ($testRasaId > 0) {
        $menuTriStmt->bind_param('ii', $setupStoreId, $testRasaId);
    } else {
        $menuTriStmt->bind_param('i', $setupStoreId);
    }
    $menuTriStmt->execute();
    db_check_true(
        $menuTriStmt->get_result()->num_rows === 1,
        'menu missing-photo and rasa EXISTS predicates match tagged menu without photo'
    );

    // 22. Verify toko mitra/bayar EXISTS/NOT EXISTS filter predicates and no_photo_menu dashboard count
    $noMitraStmt = $db->prepare('SELECT t.id_toko FROM toko t WHERE t.id_toko = ? AND NOT EXISTS (SELECT 1 FROM toko_mitra tm WHERE tm.id_toko = t.id_toko)');
    $noMitraStmt->bind_param('i', $setupStoreId);
    $noMitraStmt->execute();
    $noMitraCount = $noMitraStmt->get_result()->num_rows;
    $noBayarStmt = $db->prepare('SELECT t.id_toko FROM toko t WHERE t.id_toko = ? AND NOT EXISTS (SELECT 1 FROM metode_toko mt WHERE mt.id_toko = t.id_toko)');
    $noBayarStmt->bind_param('i', $setupStoreId);
    $noBayarStmt->execute();
    $noBayarCount = $noBayarStmt->get_result()->num_rows;
    db_check_true(
        $noMitraCount === 1 && $noBayarCount === 1,
        'toko NOT EXISTS mitra/bayar predicates match store without delivery or payment links'
    );

    sync_relation_ids($db, 'toko_mitra', 'id_toko', 'id_mitra', $setupStoreId, [$mitraId], true);
    sync_relation_ids($db, 'metode_toko', 'id_toko', 'id_metode', $setupStoreId, [$metodeId], true);
    $hasMitraStmt = $db->prepare('SELECT t.id_toko FROM toko t WHERE t.id_toko = ? AND EXISTS (SELECT 1 FROM toko_mitra tm WHERE tm.id_toko = t.id_toko AND tm.id_mitra = ?)');
    $hasMitraStmt->bind_param('ii', $setupStoreId, $mitraId);
    $hasMitraStmt->execute();
    $hasMitraCount = $hasMitraStmt->get_result()->num_rows;
    $hasBayarStmt = $db->prepare('SELECT t.id_toko FROM toko t WHERE t.id_toko = ? AND EXISTS (SELECT 1 FROM metode_toko mt WHERE mt.id_toko = t.id_toko AND mt.id_metode = ?)');
    $hasBayarStmt->bind_param('ii', $setupStoreId, $metodeId);
    $hasBayarStmt->execute();
    $hasBayarCount = $hasBayarStmt->get_result()->num_rows;
    $noPhotoDashStmt = $db->prepare("SELECT COUNT(*) AS cnt FROM menu WHERE id_toko = ? AND TRIM(COALESCE(foto_menu, '')) = ''");
    $noPhotoDashStmt->bind_param('i', $setupStoreId);
    $noPhotoDashStmt->execute();
    $noPhotoDashCount = (int) $noPhotoDashStmt->get_result()->fetch_assoc()['cnt'];
    db_check_true(
        $hasMitraCount === 1
            && $hasBayarCount === 1
            && $noPhotoDashCount === 1,
        'toko EXISTS mitra/bayar predicates and dashboard no_photo_menu count match linked store and photo-less menu'
    );

    // 23. Verify toko search matches phone variants (08/62), notice, and owner username
    $updNoticeStmt = $db->prepare("UPDATE toko SET no_telepon = '0812-8899-7766', catatan_toko = 'Ambil pintu samping' WHERE id_toko = ?");
    $updNoticeStmt->bind_param('i', $setupStoreId);
    $updNoticeStmt->execute();
    $normTokoPhoneSql = normalized_phone_sql('t.no_telepon');
    $searchTokoStmt = $db->prepare(
        "SELECT t.id_toko FROM toko t WHERE t.id_toko = ? AND (t.catatan_toko LIKE ? OR {$normTokoPhoneSql} LIKE ?)"
    );
    $noticeLike = '%pintu samping%';
    $phone62Like = '%6281288997766%';
    $searchTokoStmt->bind_param('iss', $setupStoreId, $noticeLike, $phone62Like);
    $searchTokoStmt->execute();
    db_check_true(
        $searchTokoStmt->get_result()->num_rows === 1,
        'toko search matches store notice and normalized +62/08 phone variants'
    );
} finally {
    if ($inTransaction) {
        $db->rollback();
        $inTransaction = false;
    }
    $db->close();
}

echo "All DB integration checks passed.\n";
