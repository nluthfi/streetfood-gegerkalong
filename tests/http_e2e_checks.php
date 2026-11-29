<?php

declare(strict_types=1);

function e2e_true(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

function pick_free_port(): int
{
    $sock = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
    if ($sock === false) {
        throw new RuntimeException("Unable to allocate port: {$errstr}");
    }
    $name = stream_socket_get_name($sock, false);
    fclose($sock);
    $parts = explode(':', (string) $name);
    return (int) end($parts);
}

function http_request(string $url, ?array $postFields, string $cookieJar): array
{
    $cmd = ['curl', '-sS', '-i', '-b', $cookieJar, '-c', $cookieJar];
    if ($postFields !== null) {
        $cmd[] = '-X';
        $cmd[] = 'POST';
        $cmd[] = '-d';
        $cmd[] = http_build_query($postFields);
    }
    $cmd[] = $url;

    $proc = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($proc)) {
        throw new RuntimeException('Failed to execute curl.');
    }
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    if ($code !== 0) {
        throw new RuntimeException("curl exited with {$code}: {$stderr}");
    }

    $parts = preg_split("/\r\n\r\n/", (string) $stdout, 2);
    $rawHeaders = $parts[0] ?? '';
    $body = $parts[1] ?? '';

    $status = 0;
    if (preg_match('/^HTTP\/\S+\s+(\d{3})/m', $rawHeaders, $m)) {
        $status = (int) $m[1];
    }
    $location = '';
    if (preg_match('/^Location:\s*(.+)$/mi', $rawHeaders, $m)) {
        $location = trim($m[1]);
    }

    return [
        'status' => $status,
        'headers' => $rawHeaders,
        'location' => $location,
        'body' => $body,
    ];
}

function extract_csrf(string $html, string $context): string
{
    if (!preg_match('/name="csrf_token"\s+value="([a-f0-9]+)"/i', $html, $m)) {
        fwrite(STDERR, "FAIL: missing CSRF token on {$context}\n");
        exit(1);
    }
    return $m[1];
}

$host = getenv('DB_HOST') ?: 'localhost';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD') ?: '';
$dbName = getenv('DB_NAME') ?: 'db_streetfood';

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
$db = new mysqli($host, $user, $pass, $dbName);
$db->set_charset('utf8mb4');

$rootDir = realpath(__DIR__ . '/..');
$tmpDir = sys_get_temp_dir() . '/sf_e2e_' . bin2hex(random_bytes(4));
mkdir($tmpDir, 0700, true);

$port = pick_free_port();
$baseUrl = "http://127.0.0.1:{$port}";
$serverProc = null;
$createdOrderId = 0;
$adminUserId = 0;
$ownerUserId = 0;
$toggledMenuId = 0;
$originalAvailability = 1;
$testedStoreId = 0;
$origStoreState = null;

try {
    $env = array_merge($_ENV, [
        'DB_HOST' => $host,
        'DB_USER' => $user,
        'DB_PASSWORD' => $pass,
        'DB_NAME' => $dbName,
    ]);
    $serverCmd = ['php', '-S', "127.0.0.1:{$port}", '-t', $rootDir];
    $serverProc = proc_open(
        $serverCmd,
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $serverPipes,
        $rootDir,
        $env
    );
    e2e_true(is_resource($serverProc), 'built-in PHP server started');

    $ready = false;
    for ($i = 0; $i < 30; $i++) {
        $probe = @file_get_contents($baseUrl . '/public/health.php');
        if ($probe !== false) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    e2e_true($ready, 'built-in PHP server responded on /public/health.php');

    // Locate an available menu with its store and optional payment/mitra mappings
    $menuRow = $db->query(
        'SELECT m.id_menu, m.id_toko, m.nama_menu, m.harga, m.is_available,
                t.jam_buka, t.jam_tutup, t.is_paused
         FROM menu m
         JOIN toko t ON t.id_toko = m.id_toko
         WHERE m.is_available = 1
         ORDER BY m.id_menu ASC
         LIMIT 1'
    )->fetch_assoc();
    e2e_true(is_array($menuRow), 'seed DB contains at least 1 available menu');
    $storeId = (int) $menuRow['id_toko'];
    $menuId = (int) $menuRow['id_menu'];
    $toggledMenuId = $menuId;
    $originalAvailability = (int) $menuRow['is_available'];
    $testedStoreId = $storeId;
    $origStoreState = [
        'jam_buka' => $menuRow['jam_buka'],
        'jam_tutup' => $menuRow['jam_tutup'],
        'is_paused' => (int) ($menuRow['is_paused'] ?? 0),
    ];
    // Ensure deterministic open hours regardless of CI/cron execution time
    $openStoreStmt = $db->prepare("UPDATE toko SET jam_buka = '00:00:00', jam_tutup = '23:59:00', is_paused = 0 WHERE id_toko = ?");
    $openStoreStmt->bind_param('i', $storeId);
    $openStoreStmt->execute();

    $metodeRow = $db->query("SELECT id_metode FROM metode_toko WHERE id_toko = {$storeId} LIMIT 1")->fetch_assoc();
    $mitraRow = $db->query("SELECT id_mitra FROM toko_mitra WHERE id_toko = {$storeId} LIMIT 1")->fetch_assoc();

    // Seed isolated E2E admin and store-owner accounts
    $suffix = bin2hex(random_bytes(4));
    $adminUsername = 'e2e_admin_' . $suffix;
    $ownerUsername = 'e2e_toko_' . $suffix;
    $initialPass = 'e2eSecret123';
    $hash = password_hash($initialPass, PASSWORD_DEFAULT);

    $insUser = $db->prepare('INSERT INTO users (username, password, role, id_toko, is_active) VALUES (?, ?, ?, ?, 1)');
    $roleAdmin = 'admin';
    $nullToko = null;
    $insUser->bind_param('sssi', $adminUsername, $hash, $roleAdmin, $nullToko);
    $insUser->execute();
    $adminUserId = (int) $db->insert_id;

    $roleToko = 'toko';
    $insUser->bind_param('sssi', $ownerUsername, $hash, $roleToko, $storeId);
    $insUser->execute();
    $ownerUserId = (int) $db->insert_id;

    $customerJar = $tmpDir . '/customer.cookies';
    $anonJar = $tmpDir . '/anon.cookies';
    $adminJar = $tmpDir . '/admin.cookies';
    $ownerJar = $tmpDir . '/owner.cookies';

    // 1. Customer checkout -> process_order -> order_success -> cek_pesanan
    $cartPayload = json_encode([$menuId => ['qty' => 2]], JSON_THROW_ON_ERROR);
    $checkoutRes = http_request(
        $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
        null,
        $customerJar
    );
    e2e_true($checkoutRes['status'] === 200, 'customer checkout GET returns 200');
    $checkoutCsrf = extract_csrf($checkoutRes['body'], 'checkout.php');

    $orderRes = http_request(
        $baseUrl . '/public/process_order.php',
        [
            'csrf_token' => $checkoutCsrf,
            'id_toko' => (string) $storeId,
            'cart' => $cartPayload,
            'nama' => 'Pelanggan E2E',
            'telepon' => '081234567890',
            'id_metode' => $metodeRow ? (string) $metodeRow['id_metode'] : '',
            'id_mitra' => $mitraRow ? (string) $mitraRow['id_mitra'] : '',
            'catatan' => 'Tes E2E otomatis',
        ],
        $customerJar
    );
    e2e_true(
        $orderRes['status'] === 302 && preg_match('/order_success\.php\?id=(\d+)&toko=' . $storeId . '/', $orderRes['location'], $om),
        'process_order redirects to order_success.php with order id'
    );
    $createdOrderId = (int) $om[1];

    $receiptRes = http_request($baseUrl . '/public/' . $orderRes['location'], null, $customerJar);
    e2e_true($receiptRes['status'] === 200 && str_contains($receiptRes['body'], 'Pelanggan E2E'), 'customer session views order_success receipt');

    $idorRes = http_request($baseUrl . '/public/' . $orderRes['location'], null, $anonJar);
    e2e_true($idorRes['status'] === 302 && str_contains($idorRes['location'], 'cek_pesanan.php?id=' . $createdOrderId), 'different session redirected from order_success to cek_pesanan');

    $trackGet = http_request($baseUrl . '/public/cek_pesanan.php', null, $anonJar);
    $trackCsrf = extract_csrf($trackGet['body'], 'cek_pesanan.php');
    $trackPost = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        ['csrf_token' => $trackCsrf, 'id_pesanan' => '#' . $createdOrderId, 'no_telepon' => '081234567890'],
        $anonJar
    );
    e2e_true($trackPost['status'] === 200 && str_contains($trackPost['body'], 'Menunggu Konfirmasi'), 'cek_pesanan shows initial Menunggu Konfirmasi status');

    // 2. Admin login + menu availability toggle blocks checkout then restores
    $adminLoginPage = http_request($baseUrl . '/admin/auth/login.php', null, $adminJar);
    $adminLoginCsrf = extract_csrf($adminLoginPage['body'], 'admin login');
    $adminLoginPost = http_request(
        $baseUrl . '/admin/auth/proses_login.php',
        ['csrf_token' => $adminLoginCsrf, 'username' => $adminUsername, 'password' => $initialPass],
        $adminJar
    );
    e2e_true($adminLoginPost['status'] === 302 && str_contains($adminLoginPost['location'], 'admin/dashboard.php'), 'admin login succeeds');

    $menuList = http_request($baseUrl . '/admin/menu/menu.php?toko=' . $storeId, null, $adminJar);
    $menuCsrf = extract_csrf($menuList['body'], 'admin/menu/menu.php');
    $toggleOff = http_request(
        $baseUrl . '/admin/menu/toggle_availability.php',
        ['csrf_token' => $menuCsrf, 'id' => (string) $menuId],
        $adminJar
    );
    e2e_true($toggleOff['status'] === 302 && str_contains($toggleOff['location'], 'success=availability'), 'admin toggles menu to sold out');

    $blockedCheckout = http_request(
        $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
        null,
        $customerJar
    );
    e2e_true($blockedCheckout['status'] === 400 && str_contains($blockedCheckout['body'], 'tidak tersedia'), 'checkout blocks sold-out menu');

    $toggleOn = http_request(
        $baseUrl . '/admin/menu/toggle_availability.php',
        ['csrf_token' => $menuCsrf, 'id' => (string) $menuId],
        $adminJar
    );
    e2e_true($toggleOn['status'] === 302 && str_contains($toggleOn['location'], 'success=availability'), 'admin restores menu availability');

    // 3. Store owner login + RBAC guard + order status update to dikirim + CSV export
    $ownerLoginPage = http_request($baseUrl . '/admin/auth/login.php', null, $ownerJar);
    $ownerLoginCsrf = extract_csrf($ownerLoginPage['body'], 'owner login');
    $ownerLoginPost = http_request(
        $baseUrl . '/admin/auth/proses_login.php',
        ['csrf_token' => $ownerLoginCsrf, 'username' => $ownerUsername, 'password' => $initialPass],
        $ownerJar
    );
    e2e_true($ownerLoginPost['status'] === 302 && str_contains($ownerLoginPost['location'], 'admin/dashboard.php'), 'store owner login succeeds');

    $forbiddenUsers = http_request($baseUrl . '/admin/auth/users.php', null, $ownerJar);
    e2e_true($forbiddenUsers['status'] === 302 && str_contains($forbiddenUsers['location'], 'error=forbidden'), 'store owner blocked from admin/auth/users.php');

    // 3b. Store owner dashboard analytics, menu availability filter, and store pause enforcement
    $ownerDash = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar);
    e2e_true(
        $ownerDash['status'] === 200
            && str_contains($ownerDash['body'], 'Menu Terlaris')
            && str_contains($ownerDash['body'], 'Tutup Toko Sementara'),
        'store owner dashboard shows top-selling menu analytics and pause button'
    );
    $dashCsrf = extract_csrf($ownerDash['body'], 'admin/dashboard.php');

    $pauseRes = http_request(
        $baseUrl . '/admin/toko/toggle_pause.php',
        ['csrf_token' => $dashCsrf, 'id' => (string) $storeId, 'return_to' => 'dashboard'],
        $ownerJar
    );
    e2e_true($pauseRes['status'] === 302 && str_contains($pauseRes['location'], 'success=store_status'), 'store owner pauses store');

    $pausedStorePage = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $customerJar);
    e2e_true($pausedStorePage['status'] === 200 && str_contains($pausedStorePage['body'], 'Tutup Sementara'), 'storefront displays Tutup Sementara when paused');

    $pausedCheckout = http_request(
        $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
        null,
        $customerJar
    );
    e2e_true($pausedCheckout['status'] === 400 && str_contains($pausedCheckout['body'], 'tutup sementara'), 'checkout rejects paused store');

    $pausedOrderPost = http_request(
        $baseUrl . '/public/process_order.php',
        [
            'csrf_token' => $checkoutCsrf,
            'id_toko' => (string) $storeId,
            'cart' => $cartPayload,
            'nama' => 'Pelanggan E2E',
            'telepon' => '081234567890',
        ],
        $customerJar
    );
    e2e_true($pausedOrderPost['status'] === 400 && str_contains($pausedOrderPost['body'], 'tutup sementara'), 'process_order rejects paused store');

    $unpauseRes = http_request(
        $baseUrl . '/admin/toko/toggle_pause.php',
        ['csrf_token' => $dashCsrf, 'id' => (string) $storeId, 'return_to' => 'dashboard'],
        $ownerJar
    );
    e2e_true($unpauseRes['status'] === 302 && str_contains($unpauseRes['location'], 'success=store_status'), 'store owner reopens paused store');

    // Verify closed operating hours also reject checkout with next opening time
    $tz = new DateTimeZone('Asia/Jakarta');
    $nowJakarta = new DateTimeImmutable('now', $tz);
    $closedStart = $nowJakarta->modify('+2 hours')->format('H:i:00');
    $closedEnd = $nowJakarta->modify('+3 hours')->format('H:i:00');
    $closeHoursStmt = $db->prepare('UPDATE toko SET jam_buka = ?, jam_tutup = ? WHERE id_toko = ?');
    $closeHoursStmt->bind_param('ssi', $closedStart, $closedEnd, $storeId);
    $closeHoursStmt->execute();
    $closedHoursCheckout = http_request(
        $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
        null,
        $customerJar
    );
    e2e_true(
        $closedHoursCheckout['status'] === 400 && str_contains($closedHoursCheckout['body'], 'Buka kembali pukul ' . substr($closedStart, 0, 5)),
        'checkout rejects orders outside operating hours with next opening time'
    );
    $openStoreStmt->execute();

    $availFilterRes = http_request($baseUrl . '/admin/menu/menu.php?status=tersedia', null, $ownerJar);
    e2e_true($availFilterRes['status'] === 200, 'admin/menu/menu.php availability filter returns 200');

    $ownerOrders = http_request($baseUrl . '/admin/pesanan/pesanan.php', null, $ownerJar);
    e2e_true($ownerOrders['status'] === 200 && str_contains($ownerOrders['body'], '#' . $createdOrderId), 'store owner sees own store order');
    $orderCsrf = extract_csrf($ownerOrders['body'], 'admin/pesanan/pesanan.php');

    $updateStatus = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => $orderCsrf,
            'id' => (string) $createdOrderId,
            'status' => 'dikirim',
            'id_mitra' => $mitraRow ? (string) $mitraRow['id_mitra'] : '',
        ],
        $ownerJar
    );
    e2e_true($updateStatus['status'] === 302 && str_contains($updateStatus['location'], 'success=status'), 'store owner updates order status to dikirim');

    $trackUpdated = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        ['csrf_token' => $trackCsrf, 'id_pesanan' => '#' . $createdOrderId, 'no_telepon' => '081234567890'],
        $anonJar
    );
    e2e_true($trackUpdated['status'] === 200 && str_contains($trackUpdated['body'], 'Dalam Pengiriman'), 'cek_pesanan reflects updated dikirim status');

    $csvRes = http_request(
        $baseUrl . '/admin/pesanan/export_csv.php?status=dikirim&q=' . rawurlencode('#' . $createdOrderId),
        null,
        $ownerJar
    );
    e2e_true(
        $csvRes['status'] === 200
            && str_contains(strtolower($csvRes['headers']), 'text/csv')
            && str_contains($csvRes['body'], '#' . $createdOrderId),
        'store owner CSV export returns matching order row'
    );

    // 4. Admin password reset + live is_active = 0 eviction of active session
    $usersPage = http_request($baseUrl . '/admin/auth/users.php', null, $adminJar);
    e2e_true($usersPage['status'] === 200, 'admin loads users.php');
    $usersCsrf = extract_csrf($usersPage['body'], 'admin/auth/users.php');

    $resetRes = http_request(
        $baseUrl . '/admin/auth/proses_user.php',
        [
            'csrf_token' => $usersCsrf,
            'action' => 'reset_password',
            'id_user' => (string) $ownerUserId,
            'new_password' => 'resetPass999',
        ],
        $adminJar
    );
    e2e_true($resetRes['status'] === 302 && str_contains($resetRes['location'], 'success=reset'), 'admin resets store owner password');

    $ownerJar2 = $tmpDir . '/owner2.cookies';
    $owner2Login = http_request($baseUrl . '/admin/auth/login.php', null, $ownerJar2);
    $owner2Csrf = extract_csrf($owner2Login['body'], 'owner2 login');
    $owner2Post = http_request(
        $baseUrl . '/admin/auth/proses_login.php',
        ['csrf_token' => $owner2Csrf, 'username' => $ownerUsername, 'password' => 'resetPass999'],
        $ownerJar2
    );
    e2e_true($owner2Post['status'] === 302 && str_contains($owner2Post['location'], 'admin/dashboard.php'), 'store owner logs in with reset password');

    $deactivateRes = http_request(
        $baseUrl . '/admin/auth/proses_user.php',
        ['csrf_token' => $usersCsrf, 'action' => 'toggle', 'id_user' => (string) $ownerUserId],
        $adminJar
    );
    e2e_true($deactivateRes['status'] === 302 && str_contains($deactivateRes['location'], 'success=toggled'), 'admin deactivates store owner');

    $evictedRes = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar2);
    e2e_true($evictedRes['status'] === 302 && str_contains($evictedRes['location'], 'error=inactive'), 'deactivated store owner active session is immediately evicted');

    echo "All HTTP E2E checks passed.\n";
} finally {
    if (is_resource($serverProc)) {
        proc_terminate($serverProc);
        proc_close($serverProc);
    }
    if ($toggledMenuId > 0) {
        $restore = $db->prepare('UPDATE menu SET is_available = ? WHERE id_menu = ?');
        $restore->bind_param('ii', $originalAvailability, $toggledMenuId);
        $restore->execute();
    }
    if ($testedStoreId > 0 && is_array($origStoreState)) {
        $restoreStore = $db->prepare('UPDATE toko SET jam_buka = ?, jam_tutup = ?, is_paused = ? WHERE id_toko = ?');
        $restoreStore->bind_param(
            'ssii',
            $origStoreState['jam_buka'],
            $origStoreState['jam_tutup'],
            $origStoreState['is_paused'],
            $testedStoreId
        );
        $restoreStore->execute();
    }
    if ($createdOrderId > 0) {
        $delOrder = $db->prepare('DELETE FROM pesanan WHERE id_pesanan = ?');
        $delOrder->bind_param('i', $createdOrderId);
        $delOrder->execute();
    }
    foreach ([$ownerUserId, $adminUserId] as $uid) {
        if ($uid > 0) {
            $delUser = $db->prepare('DELETE FROM users WHERE id_user = ?');
            $delUser->bind_param('i', $uid);
            $delUser->execute();
        }
    }
    $db->close();

    foreach (glob($tmpDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tmpDir);
}
