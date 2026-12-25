<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/security.php';

function e2e_true(bool $condition, string $label): void
{
    if (!$condition) {
        throw new RuntimeException("FAIL: {$label}");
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
        throw new RuntimeException("FAIL: missing CSRF token on {$context}");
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
$createdMenuId = 0;
$createdReviewIds = [];
$adminUserId = 0;
$ownerUserId = 0;
$emptyOwnerUserId = 0;
$emptyStoreId = 0;
$toggledMenuId = 0;
$originalAvailability = 1;
$testedStoreId = 0;
$origStoreState = null;
$exitCode = 0;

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

    // Locate an available menu with its store (preferring one with delivery partners) and an out-of-store menu
    $menuRow = $db->query(
        'SELECT m.id_menu, m.id_toko, m.nama_menu, m.harga, m.is_available,
                t.nama_toko, t.lokasi, t.no_telepon, t.jam_buka, t.jam_tutup, t.is_paused, t.catatan_toko
         FROM menu m
         JOIN toko t ON t.id_toko = m.id_toko
         LEFT JOIN toko_mitra tm ON tm.id_toko = t.id_toko
         WHERE m.is_available = 1
         ORDER BY (tm.id_mitra IS NOT NULL) DESC, m.id_menu ASC
         LIMIT 1'
    )->fetch_assoc();
    e2e_true(is_array($menuRow), 'seed DB contains at least 1 available menu');
    $storeId = (int) $menuRow['id_toko'];
    $storeName = (string) $menuRow['nama_toko'];
    $menuId = (int) $menuRow['id_menu'];
    $otherMenuRow = $db->query("SELECT id_menu FROM menu WHERE id_toko <> {$storeId} LIMIT 1")->fetch_assoc();
    $otherStoreMenuId = $otherMenuRow ? (int) $otherMenuRow['id_menu'] : 0;
    $toggledMenuId = $menuId;
    $originalAvailability = (int) $menuRow['is_available'];
    $testedStoreId = $storeId;
    $origStoreState = [
        'jam_buka' => $menuRow['jam_buka'],
        'jam_tutup' => $menuRow['jam_tutup'],
        'is_paused' => (int) ($menuRow['is_paused'] ?? 0),
        'catatan_toko' => $menuRow['catatan_toko'],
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
    $expectedReceiptMapsUrl = google_maps_search_url($menuRow['lokasi'] ?? null);
    $expectedCheckoutTotal = number_format((int) $menuRow['harga'] * 2, 0, ',', '.');
    $expectedCheckoutTelUrl = tel_url($menuRow['no_telepon'] ?? null);
    e2e_true(
        $checkoutRes['status'] === 200
            && str_contains($checkoutRes['body'], 'Ubah Keranjang')
            && str_contains($checkoutRes['body'], 'page_menu.php?id_toko=' . $storeId . '#cart')
            && str_contains($checkoutRes['body'], 'Buat Pesanan · Rp ' . $expectedCheckoutTotal)
            && (!$metodeRow || str_contains($checkoutRes['body'], 'bayar-badge'))
            && (!$mitraRow || (str_contains($checkoutRes['body'], 'Pengiriman tersedia:') && str_contains($checkoutRes['body'], 'mitra-badge')))
            && (empty($menuRow['lokasi']) || str_contains($checkoutRes['body'], 'id="copyCheckoutStoreAddressBtn"'))
            && ($expectedCheckoutTelUrl === null || (str_contains($checkoutRes['body'], e($expectedCheckoutTelUrl)) && str_contains($checkoutRes['body'], 'hero-wa-link')))
            && ($expectedReceiptMapsUrl === null || str_contains($checkoutRes['body'], e($expectedReceiptMapsUrl))),
        'customer checkout GET returns 200 with edit-cart link, formatted submit total, payment & delivery badges, store contact, copy button, and store Maps link'
    );
    $checkoutCsrf = extract_csrf($checkoutRes['body'], 'checkout.php');

    $deliveryAddress = 'Jl. Gegerkalong Girang No. 45';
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
            'alamat_pengiriman' => $mitraRow ? $deliveryAddress : '',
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
    $expectedDeliveryMapsUrl = google_maps_search_url($deliveryAddress);
    $expectedStoreTelUrl = tel_url($menuRow['no_telepon'] ?? null);
    e2e_true(
        $receiptRes['status'] === 200
            && str_contains($receiptRes['body'], 'Pelanggan E2E')
            && str_contains($receiptRes['body'], 'Cek Pesanan')
            && str_contains($receiptRes['body'], 'aria-label="Cek Status Pesanan (1 pesanan di sesi ini)"')
            && str_contains($receiptRes['body'], 'nav-order-badge')
            && str_contains($receiptRes['body'], 'streetfoodRememberRecentOrder')
            && str_contains($receiptRes['body'], 'copyOrderCodeBtn')
            && str_contains($receiptRes['body'], 'printReceiptBtn')
            && str_contains($receiptRes['body'], 'reorderBtn')
            && str_contains($receiptRes['body'], 'id="receiptAutoRefreshBar"')
            && str_contains($receiptRes['body'], 'Waktu Pesan')
            && str_contains($receiptRes['body'], 'Rincian Pesanan (2 porsi)')
            && str_contains($receiptRes['body'], '(@ Rp ' . number_format((int) $menuRow['harga'], 0, ',', '.') . ')')
            && ($expectedStoreTelUrl === null || str_contains($receiptRes['body'], 'Konfirmasi via WhatsApp'))
            && ($expectedStoreTelUrl === null || str_contains($receiptRes['body'], 'href="' . e($expectedStoreTelUrl) . '"'))
            && ($expectedReceiptMapsUrl === null || str_contains($receiptRes['body'], e($expectedReceiptMapsUrl)))
            && (empty($menuRow['lokasi']) || str_contains($receiptRes['body'], 'id="copyStoreAddressBtn"'))
            && (!$mitraRow || (str_contains($receiptRes['body'], $deliveryAddress)
                && str_contains($receiptRes['body'], 'copyDeliveryAddressBtn')
                && str_contains($receiptRes['body'], e((string) $expectedDeliveryMapsUrl)))),
        'customer session views order_success receipt with copy/print controls, store phone & Maps links, and delivery address'
    );

    $idorRes = http_request($baseUrl . '/public/' . $orderRes['location'], null, $anonJar);
    e2e_true($idorRes['status'] === 302 && str_contains($idorRes['location'], 'cek_pesanan.php?id=' . $createdOrderId), 'different session redirected from order_success to cek_pesanan');

    $sameSessionTrack = http_request($baseUrl . '/public/cek_pesanan.php?id=' . $createdOrderId, null, $customerJar);
    e2e_true(
        $sameSessionTrack['status'] === 200
            && str_contains($sameSessionTrack['body'], 'Pelanggan E2E')
            && !preg_match('/id="no_telepon"[^>]*\bautofocus\b/', $sameSessionTrack['body']),
        'customer session loads cek_pesanan?id= without re-entering phone or autofocus jump'
    );

    $storefrontMenuSold = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $anonJar);
    e2e_true(
        $storefrontMenuSold['status'] === 200
            && str_contains($storefrontMenuSold['body'], 'menu-sold-badge')
            && str_contains($storefrontMenuSold['body'], 'terjual'),
        'public/page_menu.php displays sold portion counts on menu cards'
    );

    $catalogWithOrder = http_request($baseUrl . '/public/index.php', null, $customerJar);
    e2e_true(
        $catalogWithOrder['status'] === 200 && str_contains($catalogWithOrder['body'], 'class="nav-order-badge"'),
        'public/index.php topbar shows active session order badge after checkout'
    );
    e2e_true(
        $sameSessionTrack['status'] === 200
            && str_contains($sameSessionTrack['body'], 'Menunggu Konfirmasi')
            && str_contains($sameSessionTrack['body'], 'Pelanggan E2E')
            && str_contains($sameSessionTrack['body'], 'id="trackAutoRefreshBar"')
            && (empty($menuRow['lokasi']) || str_contains($sameSessionTrack['body'], 'id="copyStoreAddressBtn"'))
            && (!$mitraRow || str_contains($sameSessionTrack['body'], 'copyDeliveryAddressBtn')),
        'cek_pesanan auto-loads order tracking with auto-refresh bar and store/delivery address copy for same customer session'
    );

    $anonPrefillTrack = http_request($baseUrl . '/public/cek_pesanan.php?id=' . $createdOrderId, null, $anonJar);
    e2e_true(
        $anonPrefillTrack['status'] === 200
            && !str_contains($anonPrefillTrack['body'], 'Pelanggan E2E')
            && preg_match('/id="no_telepon"[^>]*\bautofocus\b/', $anonPrefillTrack['body']) === 1,
        'cek_pesanan does not expose order details without session ownership or phone match and autofocuses phone input'
    );

    $sessionListTrack = http_request($baseUrl . '/public/cek_pesanan.php', null, $customerJar);
    e2e_true(
        $sessionListTrack['status'] === 200
            && str_contains($sessionListTrack['body'], 'session-orders-box')
            && str_contains($sessionListTrack['body'], 'cek_pesanan.php?id=' . $createdOrderId),
        'cek_pesanan renders clickable session order chips for active checkout session'
    );

    $anonListTrack = http_request($baseUrl . '/public/cek_pesanan.php', null, $anonJar);
    e2e_true(
        $anonListTrack['status'] === 200 && !str_contains($anonListTrack['body'], 'session-orders-box'),
        'cek_pesanan hides session order chips for anonymous sessions'
    );

    $catalogRes = http_request($baseUrl . '/public/index.php', null, $anonJar);
    e2e_true(
        $catalogRes['status'] === 200
            && str_contains($catalogRes['body'], 'Mulai Rp ')
            && str_contains($catalogRes['body'], 'card-img-fallback'),
        'public/index.php renders starting menu price and store card image fallback'
    );

    $storePageRes = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $anonJar);
    e2e_true(
        $storePageRes['status'] === 200
            && str_contains($storePageRes['body'], '<h1 class="hero-name-title">')
            && str_contains($storePageRes['body'], 'hero-wa-link')
            && str_contains($storePageRes['body'], 'Tersedia Saja (')
            && str_contains($storePageRes['body'], 'class="review-write-link"')
            && (!$mitraRow || str_contains($storePageRes['body'], 'assets/images/logo/'))
            && !str_contains($storePageRes['body'], 'admin/dashboard.php'),
        'public/page_menu.php renders WhatsApp contact link, logo badges, available menu count chip, and hides Dashboard link when anonymous'
    );

    $storePageAllRevRes = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId . '&reviews=all', null, $anonJar);
    e2e_true(
        $storePageAllRevRes['status'] === 200 && str_contains($storePageAllRevRes['body'], 'Ulasan Pelanggan'),
        'public/page_menu.php?reviews=all loads reviews cleanly'
    );

    $trackGet = http_request($baseUrl . '/public/cek_pesanan.php', null, $anonJar);
    e2e_true(
        $trackGet['status'] === 200
            && str_contains($trackGet['body'], 'recentOrdersBox')
            && str_contains($trackGet['body'], 'clearRecentOrdersBtn'),
        'cek_pesanan renders local recent orders container'
    );
    $trackCsrf = extract_csrf($trackGet['body'], 'cek_pesanan.php');
    $trackPost = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        ['csrf_token' => $trackCsrf, 'id_pesanan' => '#' . $createdOrderId, 'no_telepon' => '081234567890'],
        $anonJar
    );
    $expectedTrackMapsUrl = google_maps_search_url($menuRow['lokasi'] ?? null);
    $expectedTrackTelUrl = tel_url($menuRow['no_telepon'] ?? null);
    e2e_true(
        $trackPost['status'] === 200
            && str_contains($trackPost['body'], 'Menunggu Konfirmasi')
            && str_contains($trackPost['body'], 'toggleSelfCancelBtn')
            && str_contains($trackPost['body'], 'selfCancelReasonPresets')
            && str_contains($trackPost['body'], 'reorderBtn')
            && str_contains($trackPost['body'], 'id="trackAutoRefreshBar"')
            && str_contains($trackPost['body'], 'Rincian Menu (2 porsi)')
            && str_contains($trackPost['body'], '(@ Rp ' . number_format((int) $menuRow['harga'], 0, ',', '.') . ')')
            && ($expectedTrackMapsUrl === null || str_contains($trackPost['body'], e($expectedTrackMapsUrl)))
            && ($expectedTrackTelUrl === null || str_contains($trackPost['body'], e($expectedTrackTelUrl)))
            && (!$mitraRow || (str_contains($trackPost['body'], $deliveryAddress) && str_contains($trackPost['body'], e((string) $expectedDeliveryMapsUrl)))),
        'cek_pesanan shows initial status, self-cancel option, reorder button, auto-refresh bar, store tel & Maps links, and delivery address'
    );

    $verifiedGetTrack = http_request($baseUrl . '/public/cek_pesanan.php?id=' . $createdOrderId, null, $anonJar);
    e2e_true(
        $verifiedGetTrack['status'] === 200
            && str_contains($verifiedGetTrack['body'], 'Pesanan #' . $createdOrderId)
            && str_contains($verifiedGetTrack['body'], 'Menunggu Konfirmasi')
            && str_contains($verifiedGetTrack['body'], 'cancel-reason-chip')
            && str_contains($verifiedGetTrack['body'], 'href="cek_pesanan.php?id=' . $createdOrderId . '" class="track-btn-secondary"'),
        'phone-verified POST lookup persists order in session and renders GET refresh button'
    );

    // Customer self-cancels unconfirmed 'baru' order, then restore to 'baru' for admin workflow checks
    $selfCancelRes = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        [
            'csrf_token' => $trackCsrf,
            'action' => 'cancel_order',
            'id_pesanan' => '#' . $createdOrderId,
            'no_telepon' => '081234567890',
            'alasan_batal' => 'Salah pilih menu E2E',
        ],
        $anonJar
    );
    e2e_true(
        $selfCancelRes['status'] === 200
            && str_contains($selfCancelRes['body'], 'berhasil dibatalkan')
            && str_contains($selfCancelRes['body'], 'Dibatalkan pelanggan: Salah pilih menu E2E')
            && !str_contains($selfCancelRes['body'], 'id="toggleSelfCancelBtn"'),
        'customer self-cancels baru order with reason'
    );
    $cancelledReceiptRes = http_request(
        $baseUrl . '/public/order_success.php?id=' . $createdOrderId . '&toko=' . $storeId,
        null,
        $anonJar
    );
    e2e_true(
        $cancelledReceiptRes['status'] === 200
            && str_contains($cancelledReceiptRes['body'], 'Pesanan Dibatalkan')
            && !str_contains($cancelledReceiptRes['body'], 'Pesanan Berhasil Dibuat')
            && !str_contains($cancelledReceiptRes['body'], 'Konfirmasi via WhatsApp')
            && ($expectedStoreTelUrl === null || str_contains($cancelledReceiptRes['body'], 'Chat Toko (WA)'))
            && str_contains($cancelledReceiptRes['body'], 'success-icon is-cancelled')
            && str_contains($cancelledReceiptRes['body'], 'status-badge-dibatalkan')
            && str_contains($cancelledReceiptRes['body'], 'Status Diperbarui')
            && str_contains($cancelledReceiptRes['body'], 'Alasan Pembatalan')
            && str_contains($cancelledReceiptRes['body'], 'Dibatalkan pelanggan: Salah pilih menu E2E')
            && str_contains($cancelledReceiptRes['body'], 'receipt.js?v=' . asset_version())
            && str_contains($cancelledReceiptRes['body'], 'style.css?v=' . asset_version()),
        'order_success.php displays status-aware cancellation header, details, update timestamp, and synced asset versions'
    );
    $restoreBaru = $db->prepare("UPDATE pesanan SET status = 'baru', alasan_batal = NULL, status_updated_at = NULL WHERE id_pesanan = ?");
    $restoreBaru->bind_param('i', $createdOrderId);
    $restoreBaru->execute();

    // Concurrent status change before customer self-cancel reloads fresh order status instead of stale baru
    $db->query("UPDATE pesanan SET status = 'diproses' WHERE id_pesanan = " . (int) $createdOrderId);
    $selfCancelConflict = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        [
            'csrf_token' => $trackCsrf,
            'action' => 'cancel_order',
            'id_pesanan' => '#' . $createdOrderId,
            'no_telepon' => '081234567890',
            'alasan_batal' => 'Terlambat',
        ],
        $anonJar
    );
    e2e_true(
        $selfCancelConflict['status'] === 200
            && str_contains($selfCancelConflict['body'], 'statusnya sudah berubah')
            && str_contains($selfCancelConflict['body'], 'Sedang Diproses')
            && !str_contains($selfCancelConflict['body'], 'id="toggleSelfCancelBtn"'),
        'cek_pesanan reloads fresh status when self-cancel conflicts with seller update'
    );
    $restoreBaru->execute();

    // 2. Admin login + menu availability toggle blocks checkout then restores
    $adminLoginPage = http_request($baseUrl . '/admin/auth/login.php', null, $adminJar);
    e2e_true(
        $adminLoginPage['status'] === 200
            && str_contains($adminLoginPage['body'], '<main class="login-container')
            && str_contains($adminLoginPage['body'], '<h1 class="h5')
            && str_contains($adminLoginPage['body'], '>Username</label>')
            && !str_contains($adminLoginPage['body'], 'Username atau Email'),
        'admin/auth/login.php displays clean Username label and semantic main/h1 landmark'
    );
    $adminLoginCsrf = extract_csrf($adminLoginPage['body'], 'admin login');
    $adminLoginPost = http_request(
        $baseUrl . '/admin/auth/proses_login.php',
        ['csrf_token' => $adminLoginCsrf, 'username' => $adminUsername, 'password' => $initialPass],
        $adminJar
    );
    e2e_true($adminLoginPost['status'] === 302 && str_contains($adminLoginPost['location'], 'admin/dashboard.php'), 'admin login succeeds');

    $adminDash = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    e2e_true(
        $adminDash['status'] === 200
            && str_contains($adminDash['body'], 'Omzet Hari Ini')
            && str_contains($adminDash['body'], 'Omzet 7 Hari')
            && str_contains($adminDash['body'], 'Omzet Bulan Ini')
            && str_contains($adminDash['body'], 'Ringkasan Omzet 7 Hari Terakhir')
            && str_contains($adminDash['body'], 'Pengiriman%3A')
            && str_contains($adminDash['body'], 'admin/pesanan/pesanan.php?status=baru')
            && str_contains($adminDash['body'], 'admin/toko/toko.php')
            && str_contains($adminDash['body'], 'admin/menu/menu.php'),
        'admin dashboard displays daily, 7-day, and monthly revenue summary, full WA links, and actionable metric links'
    );

    $adminStoresList = http_request($baseUrl . '/admin/toko/toko.php?status=aktif&sort=baru_desc', null, $adminJar);
    $expectedTokoModalMapsUrl = google_maps_search_url($menuRow['lokasi'] ?? null);
    e2e_true(
        $adminStoresList['status'] === 200
            && str_contains($adminStoresList['body'], 'status-filter-tabs')
            && str_contains($adminStoresList['body'], 'name="return_sort" value="baru_desc"')
            && str_contains($adminStoresList['body'], 'admin/pesanan/pesanan.php?toko=' . $storeId)
            && str_contains($adminStoresList['body'], 'admin/ulasan/ulasan.php?toko=' . $storeId)
            && str_contains($adminStoresList['body'], 'admin/auth/users.php?toko=' . $storeId)
            && str_contains($adminStoresList['body'], 'https://wa.me/')
            && ($expectedTokoModalMapsUrl === null || str_contains($adminStoresList['body'], e($expectedTokoModalMapsUrl))),
        'admin/toko/toko.php renders status tabs, sort retention, quick links, WhatsApp contact, and store Maps link'
    );

    $adminKategoriPage = http_request($baseUrl . '/admin/kategori/kategori.php', null, $adminJar);
    e2e_true(
        $adminKategoriPage['status'] === 200 && str_contains($adminKategoriPage['body'], 'admin/menu/menu.php?kategori='),
        'admin/kategori/kategori.php links category menu count pills to filtered menu list'
    );

    $adminBayarPage = http_request($baseUrl . '/admin/bayar/bayar.php', null, $adminJar);
    e2e_true(
        $adminBayarPage['status'] === 200
            && str_contains($adminBayarPage['body'], 'Pesanan &amp; Omzet')
            && (!$metodeRow || str_contains($adminBayarPage['body'], 'admin/pesanan/pesanan.php?bayar=' . (int) $metodeRow['id_metode'])),
        'admin/bayar/bayar.php renders payment transaction & revenue summary links'
    );

    $adminMitraPage = http_request($baseUrl . '/admin/mitra/mitra.php', null, $adminJar);
    e2e_true(
        $adminMitraPage['status'] === 200 && str_contains($adminMitraPage['body'], 'Rekap Antar CSV'),
        'admin/mitra/mitra.php renders courier performance table and CSV link'
    );

    $adminTrackerPage = http_request($baseUrl . '/public/cek_pesanan.php', null, $adminJar);
    e2e_true(
        $adminTrackerPage['status'] === 200 && str_contains($adminTrackerPage['body'], 'admin/dashboard.php'),
        'public/cek_pesanan.php shows Dashboard shortcut when admin is signed in'
    );
    $anonTrackerPage = http_request($baseUrl . '/public/cek_pesanan.php', null, $anonJar);
    e2e_true(
        $anonTrackerPage['status'] === 200 && !str_contains($anonTrackerPage['body'], 'admin/dashboard.php'),
        'public/cek_pesanan.php hides Dashboard shortcut for anonymous visitors'
    );

    $adminOrdersFiltered = http_request($baseUrl . '/admin/pesanan/pesanan.php?toko=' . $storeId, null, $adminJar);
    e2e_true(
        $adminOrdersFiltered['status'] === 200
            && str_contains($adminOrdersFiltered['body'], '#' . $createdOrderId)
            && str_contains($adminOrdersFiltered['body'], 'Chat WhatsApp Pelanggan E2E')
            && str_contains($adminOrdersFiltered['body'], 'order-modal-update-box'),
        'super-admin orders page filters by toko, renders inline WA link, and includes modal status/courier form'
    );
    $adminCsvFiltered = http_request($baseUrl . '/admin/pesanan/export_csv.php?toko=' . $storeId, null, $adminJar);
    e2e_true(
        $adminCsvFiltered['status'] === 200 && str_contains($adminCsvFiltered['body'], '#' . $createdOrderId),
        'super-admin CSV export respects toko filter'
    );
    $otherStoreRow = $db->query('SELECT id_toko FROM toko WHERE id_toko <> ' . $storeId . ' LIMIT 1')->fetch_assoc();
    if ($otherStoreRow) {
        $otherStoreOrders = http_request($baseUrl . '/admin/pesanan/pesanan.php?toko=' . (int) $otherStoreRow['id_toko'], null, $adminJar);
        e2e_true(
            $otherStoreOrders['status'] === 200 && !str_contains($otherStoreOrders['body'], '#' . $createdOrderId),
            'super-admin orders filter excludes orders from other stores'
        );
    }

    $menuList = http_request($baseUrl . '/admin/menu/menu.php?toko=' . $storeId . '&sort=harga_asc', null, $adminJar);
    e2e_true(
        $menuList['status'] === 200 && str_contains($menuList['body'], 'name="return_sort" value="harga_asc"'),
        'admin/menu/menu.php supports sort=harga_asc and preserves return_sort in forms'
    );
    $menuCsrf = extract_csrf($menuList['body'], 'admin/menu/menu.php');
    $toggleOff = http_request(
        $baseUrl . '/admin/menu/toggle_availability.php',
        ['csrf_token' => $menuCsrf, 'id' => (string) $menuId, 'return_toko' => (string) $storeId, 'return_sort' => 'harga_asc'],
        $adminJar
    );
    e2e_true(
        $toggleOff['status'] === 302
            && str_contains($toggleOff['location'], 'success=availability')
            && str_contains($toggleOff['location'], 'sort=harga_asc'),
        'admin toggles menu to sold out and preserves sort filter'
    );

    $blockedCheckout = http_request(
        $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
        null,
        $customerJar
    );
    e2e_true($blockedCheckout['status'] === 400 && str_contains($blockedCheckout['body'], 'tidak tersedia'), 'checkout blocks sold-out menu');

    $adminDashWithSoldOut = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    e2e_true(
        $adminDashWithSoldOut['status'] === 200
            && str_contains($adminDashWithSoldOut['body'], 'admin/pesanan/pesanan.php?toko=' . $storeId)
            && str_contains($adminDashWithSoldOut['body'], 'admin/menu/menu.php?toko=' . $storeId),
        'super-admin dashboard links store names in recent orders and top menus'
    );

    $toggleOn = http_request(
        $baseUrl . '/admin/menu/toggle_availability.php',
        ['csrf_token' => $menuCsrf, 'id' => (string) $menuId, 'return_to' => 'dashboard'],
        $adminJar
    );
    e2e_true($toggleOn['status'] === 302 && str_contains($toggleOn['location'], 'dashboard.php?success=menu_availability'), 'admin restores menu availability from dashboard');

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
    $hasStoreRating = $db->query('SELECT rating FROM toko WHERE id_toko = ' . $storeId)->fetch_assoc()['rating'] ?? null;
    e2e_true(
        $ownerDash['status'] === 200
            && str_contains($ownerDash['body'], 'Menu Terlaris')
            && str_contains($ownerDash['body'], 'Tutup Toko Sementara')
            && str_contains($ownerDash['body'], 'quickJamBuka')
            && ($hasStoreRating === null || str_contains($ownerDash['body'], 'admin/ulasan/ulasan.php')),
        'store owner dashboard shows top-selling menu analytics, pause button, quick hours form, and review link'
    );
    $dashCsrf = extract_csrf($ownerDash['body'], 'admin/dashboard.php');

    $updateHoursRes = http_request(
        $baseUrl . '/admin/toko/update_hours.php',
        ['csrf_token' => $dashCsrf, 'id' => (string) $storeId, 'jam_buka' => '07:30', 'jam_tutup' => '22:30'],
        $ownerJar
    );
    e2e_true(
        $updateHoursRes['status'] === 302 && str_contains($updateHoursRes['location'], 'success=store_hours'),
        'store owner updates own store operating hours from dashboard'
    );
    if ($otherStoreRow) {
        $crossHoursRes = http_request(
            $baseUrl . '/admin/toko/update_hours.php',
            ['csrf_token' => $dashCsrf, 'id' => (string) $otherStoreRow['id_toko'], 'jam_buka' => '08:00', 'jam_tutup' => '20:00'],
            $ownerJar
        );
        e2e_true($crossHoursRes['status'] === 403, 'update_hours blocks cross-store schedule updates');
    }
    $openStoreStmt->execute();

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
    e2e_true(
        $availFilterRes['status'] === 200
            && str_contains($availFilterRes['body'], 'Filter ketersediaan menu')
            && str_contains($availFilterRes['body'], 'Tersedia')
            && str_contains($availFilterRes['body'], 'Habis'),
        'admin/menu/menu.php renders availability summary tabs'
    );
    $ownerMenuCsrf = extract_csrf($availFilterRes['body'], 'owner admin/menu/menu.php');

    // Admin store operational status filter (aktif / tutup) + toggle_pause return_status preservation
    $adminTokoCsrf = extract_csrf($adminStoresList['body'], 'admin/toko/toko.php');
    $pauseWithFilter = http_request(
        $baseUrl . '/admin/toko/toggle_pause.php',
        [
            'csrf_token' => $adminTokoCsrf,
            'id' => (string) $storeId,
            'return_status' => 'tutup',
            'return_q' => (string) $storeName,
        ],
        $adminJar
    );
    e2e_true(
        $pauseWithFilter['status'] === 302
            && str_contains($pauseWithFilter['location'], 'success=pause')
            && str_contains($pauseWithFilter['location'], 'status=tutup'),
        'admin/toko/toggle_pause.php preserves return_status filter'
    );
    $pausedStoreList = http_request(
        $baseUrl . '/admin/toko/toko.php?status=tutup&q=' . rawurlencode((string) $storeName),
        null,
        $adminJar
    );
    e2e_true(
        $pausedStoreList['status'] === 200
            && str_contains($pausedStoreList['body'], (string) $storeName)
            && str_contains($pausedStoreList['body'], 'tutup sementara'),
        'admin/toko/toko.php filters paused stores and displays status counts'
    );
    $pausedDashCheck = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    e2e_true(
        $pausedDashCheck['status'] === 200
            && str_contains($pausedDashCheck['body'], 'admin/toko/toko.php?status=tutup')
            && str_contains($pausedDashCheck['body'], 'toko tutup sementara')
            && str_contains($pausedDashCheck['body'], 'tutup sementara'),
        'admin/dashboard.php surfaces paused store count in hero and links to filtered toko list'
    );
    $unpauseFromList = http_request(
        $baseUrl . '/admin/toko/toggle_pause.php',
        ['csrf_token' => $adminTokoCsrf, 'id' => (string) $storeId, 'return_status' => 'aktif'],
        $adminJar
    );
    e2e_true(
        $unpauseFromList['status'] === 302 && str_contains($unpauseFromList['location'], 'status=aktif'),
        'admin/toko/toggle_pause.php restores active store while keeping status=aktif'
    );

    // Bulk menu availability toggle + cross-store isolation
    $bulkEmptyRes = http_request(
        $baseUrl . '/admin/menu/bulk_availability.php',
        ['csrf_token' => $ownerMenuCsrf, 'availability' => '0'],
        $ownerJar
    );
    e2e_true($bulkEmptyRes['status'] === 302 && str_contains($bulkEmptyRes['location'], 'error=noselection'), 'bulk_availability requires at least one selected menu');

    if ($otherStoreMenuId > 0) {
        $bulkCrossStoreRes = http_request(
            $baseUrl . '/admin/menu/bulk_availability.php',
            ['csrf_token' => $ownerMenuCsrf, 'availability' => '0', 'ids' => [(string) $otherStoreMenuId]],
            $ownerJar
        );
        e2e_true($bulkCrossStoreRes['status'] === 403, 'bulk_availability blocks cross-store menu updates');
    }

    $bulkOffRes = http_request(
        $baseUrl . '/admin/menu/bulk_availability.php',
        ['csrf_token' => $ownerMenuCsrf, 'availability' => '0', 'ids' => [(string) $menuId]],
        $ownerJar
    );
    e2e_true($bulkOffRes['status'] === 302 && str_contains($bulkOffRes['location'], 'success=bulk_availability'), 'store owner bulk-marks menu sold out');

    $soldOutDash = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar);
    e2e_true(
        $soldOutDash['status'] === 200
            && str_contains($soldOutDash['body'], 'menu habis')
            && str_contains($soldOutDash['body'], 'edit_menu.php?id='),
        'dashboard highlights sold-out menu restock pill and links top-selling menus'
    );

    $bulkOnRes = http_request(
        $baseUrl . '/admin/menu/bulk_availability.php',
        ['csrf_token' => $ownerMenuCsrf, 'availability' => '1', 'ids' => [(string) $menuId]],
        $ownerJar
    );
    e2e_true($bulkOnRes['status'] === 302 && str_contains($bulkOnRes['location'], 'success=bulk_availability'), 'store owner bulk-restores menu availability');

    $bulkMenuNoopRes = http_request(
        $baseUrl . '/admin/menu/bulk_availability.php',
        ['csrf_token' => $ownerMenuCsrf, 'availability' => '1', 'ids' => [(string) $menuId]],
        $ownerJar
    );
    e2e_true($bulkMenuNoopRes['status'] === 302 && str_contains($bulkMenuNoopRes['location'], 'error=bulk_noop'), 'bulk_availability reports error=bulk_noop when menu availability does not change');

    $ownerOrders = http_request($baseUrl . '/admin/pesanan/pesanan.php', null, $ownerJar);
    e2e_true(
        $ownerOrders['status'] === 200
            && str_contains($ownerOrders['body'], '#' . $createdOrderId)
            && str_contains($ownerOrders['body'], 'sidebar-nav-badge')
            && str_contains($ownerOrders['body'], 'printOrdersSummaryBtn')
            && str_contains($ownerOrders['body'], 'orders-print-header')
            && str_contains($ownerOrders['body'], 'order-wait-badge')
            && str_contains($ownerOrders['body'], 'Terima &amp; Proses')
            && str_contains($ownerOrders['body'], 'https://wa.me/6281234567890')
            && str_contains($ownerOrders['body'], 'https://www.google.com/maps/search/?api=1&amp;query=')
            && str_contains($ownerOrders['body'], 'filterBayar')
            && str_contains($ownerOrders['body'], 'Ringkasan pembayaran dan saluran pengiriman'),
        'store owner sees sidebar badge, cashier print recap, delivery Maps link, wait-time badge, quick Proses button, and customer WhatsApp deep-link'
    );
    $adminOrdersCheck = http_request($baseUrl . '/admin/pesanan/pesanan.php', null, $adminJar);
    e2e_true(
        $adminOrdersCheck['status'] === 200
            && str_contains($adminOrdersCheck['body'], 'Ada Catatan ('),
        'admin/pesanan/pesanan.php renders Ada Catatan quick filter pill'
    );
    $notedOrdersRes = http_request($baseUrl . '/admin/pesanan/pesanan.php?catatan=1', null, $ownerJar);
    e2e_true(
        $notedOrdersRes['status'] === 200
            && str_contains($notedOrdersRes['body'], '#' . $createdOrderId),
        'admin/pesanan/pesanan.php?catatan=1 filters orders with customer notes'
    );

    $publicHomeOrders = http_request($baseUrl . '/public/index.php', null, $customerJar);
    e2e_true(
        $publicHomeOrders['status'] === 200
            && str_contains($publicHomeOrders['body'], 'value="pesanan_desc"')
            && str_contains($publicHomeOrders['body'], '× dipesan'),
        'public/index.php renders Paling Ramai sort and store order count indicator'
    );

    if ($metodeRow && $mitraRow) {
        $editBayarPage = http_request($baseUrl . '/admin/bayar/edit_bayar.php?id=' . (int) $metodeRow['id_metode'], null, $adminJar);
        $editMitraPage = http_request($baseUrl . '/admin/mitra/edit_mitra.php?id=' . (int) $mitraRow['id_mitra'], null, $adminJar);
        e2e_true(
            $editBayarPage['status'] === 200
                && str_contains($editBayarPage['body'], 'Ganti Logo (opsional)')
                && $editMitraPage['status'] === 200
                && str_contains($editMitraPage['body'], 'Ganti Logo (opsional)'),
            'edit_bayar.php and edit_mitra.php render image upload fields directly without wrapper'
        );
    }
    e2e_true(
        $adminOrdersCheck['status'] === 200
            && str_contains($adminOrdersCheck['body'], 'pesanan.php?toko=' . $storeId),
        'super-admin pesanan table links store name to store-filtered orders'
    );

    $orderCsrf = extract_csrf($ownerOrders['body'], 'admin/pesanan/pesanan.php');

    // Guard against setting status='dikirim' without a delivery partner
    $missingCourierRes = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => $orderCsrf,
            'id' => (string) $createdOrderId,
            'status' => 'dikirim',
            'id_mitra' => '',
            'return_bayar' => $metodeRow ? (string) $metodeRow['id_metode'] : 'none',
        ],
        $ownerJar
    );
    e2e_true(
        $missingCourierRes['status'] === 302
            && str_contains($missingCourierRes['location'], 'error=courier_required'),
        'update_status rejects dikirim status without courier and redirects with error=courier_required'
    );
    $courierErrPage = http_request($baseUrl . '/admin/pesanan/' . $missingCourierRes['location'], null, $ownerJar);
    e2e_true(
        $courierErrPage['status'] === 200
            && str_contains($courierErrPage['body'], 'Pilih mitra pengiriman terlebih dahulu')
            && str_contains($courierErrPage['body'], 'order-modal-actions'),
        'admin/pesanan/pesanan.php displays courier_required alert and modal quick-action bar'
    );

    // Bulk order status validation + filter retention + cross-store isolation
    $bayarReturnVal = $metodeRow ? (string) $metodeRow['id_metode'] : 'none';
    $bulkEmptyOrders = http_request(
        $baseUrl . '/admin/pesanan/bulk_status.php',
        ['csrf_token' => $orderCsrf, 'bulk_status' => 'diproses', 'return_bayar' => $bayarReturnVal],
        $ownerJar
    );
    e2e_true(
        $bulkEmptyOrders['status'] === 302
            && str_contains($bulkEmptyOrders['location'], 'error=noselection')
            && str_contains($bulkEmptyOrders['location'], 'bayar=' . $bayarReturnVal),
        'bulk_status redirects with error=noselection when no order IDs selected'
    );

    $otherOrderRow = $db->query('SELECT id_pesanan FROM pesanan WHERE id_toko <> ' . $storeId . ' LIMIT 1')->fetch_assoc();
    if ($otherOrderRow) {
        $bulkCrossOrder = http_request(
            $baseUrl . '/admin/pesanan/bulk_status.php',
            ['csrf_token' => $orderCsrf, 'bulk_status' => 'diproses', 'ids' => [(string) $otherOrderRow['id_pesanan']]],
            $ownerJar
        );
        e2e_true($bulkCrossOrder['status'] === 403, 'bulk_status blocks cross-store order updates');
    }

    $bulkProcessRes = http_request(
        $baseUrl . '/admin/pesanan/bulk_status.php',
        [
            'csrf_token' => $orderCsrf,
            'bulk_status' => 'diproses',
            'ids' => [(string) $createdOrderId],
            'return_bayar' => $bayarReturnVal,
        ],
        $ownerJar
    );
    e2e_true(
        $bulkProcessRes['status'] === 302
            && str_contains($bulkProcessRes['location'], 'success=bulk_status')
            && str_contains($bulkProcessRes['location'], 'bayar=' . $bayarReturnVal),
        'bulk_status transitions baru -> diproses and preserves active filters'
    );

    $bulkNoopRes = http_request(
        $baseUrl . '/admin/pesanan/bulk_status.php',
        ['csrf_token' => $orderCsrf, 'bulk_status' => 'diproses', 'ids' => [(string) $createdOrderId]],
        $ownerJar
    );
    e2e_true(
        $bulkNoopRes['status'] === 302 && str_contains($bulkNoopRes['location'], 'error=bulk_noop'),
        'bulk_status reports error=bulk_noop when no selected orders match eligible status'
    );

    $bulkCompleteRes = http_request(
        $baseUrl . '/admin/pesanan/bulk_status.php',
        ['csrf_token' => $orderCsrf, 'bulk_status' => 'selesai', 'ids' => [(string) $createdOrderId]],
        $ownerJar
    );
    e2e_true(
        $bulkCompleteRes['status'] === 302 && str_contains($bulkCompleteRes['location'], 'success=bulk_status'),
        'bulk_status transitions diproses -> selesai'
    );

    // Reopen order to baru via manual status dropdown before testing 1-click Terima & Proses (baru -> diproses)
    $reopenBaruRes = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => $orderCsrf,
            'id' => (string) $createdOrderId,
            'status' => 'baru',
        ],
        $ownerJar
    );
    e2e_true($reopenBaruRes['status'] === 302 && str_contains($reopenBaruRes['location'], 'success=status'), 'manual status update reopens order to baru');

    // Quick 1-click Terima & Proses transitions baru -> diproses and preserves return_bayar
    $quickProcessRes = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => $orderCsrf,
            'id' => (string) $createdOrderId,
            'status' => 'baru',
            'quick_status' => 'diproses',
            'id_mitra' => $mitraRow ? (string) $mitraRow['id_mitra'] : '',
            'return_bayar' => $bayarReturnVal,
        ],
        $ownerJar
    );
    e2e_true(
        $quickProcessRes['status'] === 302
            && str_contains($quickProcessRes['location'], 'success=status')
            && str_contains($quickProcessRes['location'], 'bayar=' . $bayarReturnVal),
        'quick_status=diproses updates order status and preserves bayar filter'
    );

    $ownerDashRes = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar);
    e2e_true(
        $ownerDashRes['status'] === 200
            && str_contains($ownerDashRes['body'], 'Pembayaran &amp; Saluran Pesanan (Bulan Ini)')
            && str_contains($ownerDashRes['body'], 'admin/pesanan/pesanan.php?status=aktif')
            && str_contains($ownerDashRes['body'], 'Pesanan Aktif (')
            && str_contains($ownerDashRes['body'], 'order-items-preview')
            && str_contains($ownerDashRes['body'], e((string) $menuRow['nama_menu']))
            && str_contains($ownerDashRes['body'], 'export_csv.php?mode=mitra')
            && str_contains($ownerDashRes['body'], 'receipt.js')
            && (!$mitraRow || (str_contains($ownerDashRes['body'], 'public/kurir.php?token=') && str_contains($ownerDashRes['body'], 'btn-copy-courier')))
            && str_contains($ownerDashRes['body'], 'name="return_to" value="dashboard"'),
        'admin/dashboard.php renders monthly payment/channel breakdown, active orders queue link, recent order item preview, Rekap Mitra CSV, courier quick-link, and dashboard quick order actions'
    );

    $ownerStorePageRes = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $ownerJar);
    e2e_true(
        $ownerStorePageRes['status'] === 200
            && str_contains($ownerStorePageRes['body'], 'admin/dashboard.php')
            && str_contains($ownerStorePageRes['body'], 'Dashboard'),
        'public/page_menu.php links to Dashboard when admin or store owner is signed in'
    );
    $quickStatusRow = $db->query('SELECT status FROM pesanan WHERE id_pesanan = ' . $createdOrderId)->fetch_assoc();
    e2e_true(($quickStatusRow['status'] ?? '') === 'diproses', 'order status in DB is diproses after quick_status');

    // Reopen order to baru (omitting id_mitra preserves existing courier), then test quick_status=diproses from dashboard
    $dashReopenBaru = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => extract_csrf($ownerDashRes['body'], 'admin/dashboard.php reopen'),
            'id' => (string) $createdOrderId,
            'status' => 'baru',
            'return_to' => 'dashboard',
        ],
        $ownerJar
    );
    e2e_true(
        $dashReopenBaru['status'] === 302 && str_contains($dashReopenBaru['location'], 'dashboard.php?success=order_status'),
        'manual status update from dashboard reopens order to baru'
    );

    // Quick status update from dashboard preserves id_mitra when omitted from POST and redirects to dashboard
    $dashQuickComplete = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => extract_csrf($ownerDashRes['body'], 'admin/dashboard.php'),
            'id' => (string) $createdOrderId,
            'quick_status' => 'diproses',
            'return_to' => 'dashboard',
        ],
        $ownerJar
    );
    e2e_true(
        $dashQuickComplete['status'] === 302
            && str_contains($dashQuickComplete['location'], 'dashboard.php?success=order_status'),
        'dashboard quick order status updates status and redirects back to dashboard'
    );
    $dashUpdatedRow = $db->query('SELECT status, id_mitra FROM pesanan WHERE id_pesanan = ' . $createdOrderId)->fetch_assoc();
    e2e_true(
        ($dashUpdatedRow['status'] ?? '') === 'diproses'
            && (($mitraRow === null && $dashUpdatedRow['id_mitra'] === null)
                || ($mitraRow !== null && (int) $dashUpdatedRow['id_mitra'] === (int) $mitraRow['id_mitra'])),
        'update_status with omitted id_mitra preserves existing courier assignment'
    );

    $activeFilterRes = http_request($baseUrl . '/admin/pesanan/pesanan.php?status=aktif&q=' . rawurlencode('#' . $createdOrderId), null, $ownerJar);
    e2e_true(
        $activeFilterRes['status'] === 200
            && str_contains($activeFilterRes['body'], '#' . $createdOrderId)
            && str_contains($activeFilterRes['body'], 'name="return_status" value="aktif"'),
        'admin/pesanan/pesanan.php?status=aktif lists active orders and preserves return_status=aktif'
    );

    $aktifKeepRes = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => extract_csrf($activeFilterRes['body'], 'pesanan status=aktif'),
            'id' => (string) $createdOrderId,
            'status' => 'diproses',
            'id_mitra' => $mitraRow ? (string) $mitraRow['id_mitra'] : '',
            'return_status' => 'aktif',
        ],
        $ownerJar
    );
    e2e_true(
        $aktifKeepRes['status'] === 302 && str_contains($aktifKeepRes['location'], 'status=aktif'),
        'update_status preserves return_status=aktif in redirect'
    );

    $emptyOwnerRecapRes = http_request(
        $baseUrl . '/admin/pesanan/pesanan.php?status=dibatalkan&q=NONEXISTENT_RECAP_XYZ',
        null,
        $ownerJar
    );
    e2e_true(
        $emptyOwnerRecapRes['status'] === 200
            && str_contains($emptyOwnerRecapRes['body'], 'Rekap Kasir &amp; Pesanan – ' . e($storeName)),
        'store owner empty filtered pesanan print header still resolves store name'
    );

    $ordersAfterProses = http_request($baseUrl . '/admin/pesanan/pesanan.php?q=' . rawurlencode('#' . $createdOrderId), null, $ownerJar);
    e2e_true(
        $ordersAfterProses['status'] === 200
            && (str_contains($ordersAfterProses['body'], 'Kirim Pesanan') || str_contains($ordersAfterProses['body'], 'Tandai Selesai'))
            && str_contains($ordersAfterProses['body'], 'value="dikirim"')
            && str_contains($ordersAfterProses['body'], 'receipt.js')
            && (!$mitraRow || (str_contains($ordersAfterProses['body'], 'order-courier-quick') && str_contains($ordersAfterProses['body'], 'data-courier-path') && str_contains($ordersAfterProses['body'], 'data-copy-text="Jl. Gegerkalong'))),
        'admin/pesanan/pesanan.php renders next one-click progression button, bulk dikirim button, shared copy helper, delivery copy button, and inline courier quick-copy'
    );

    if ($mitraRow) {
        $clearTokStmt = $db->prepare('UPDATE pesanan SET delivery_token = NULL WHERE id_pesanan = ?');
        $clearTokStmt->bind_param('i', $createdOrderId);
        $clearTokStmt->execute();
        $bulkDispatchRes = http_request(
            $baseUrl . '/admin/pesanan/bulk_status.php',
            ['csrf_token' => $orderCsrf, 'bulk_status' => 'dikirim', 'ids' => [(string) $createdOrderId]],
            $ownerJar
        );
        $afterBulkTokStmt = $db->prepare('SELECT status, delivery_token FROM pesanan WHERE id_pesanan = ? LIMIT 1');
        $afterBulkTokStmt->bind_param('i', $createdOrderId);
        $afterBulkTokStmt->execute();
        $afterBulkRow = $afterBulkTokStmt->get_result()->fetch_assoc();
        e2e_true(
            $bulkDispatchRes['status'] === 302
                && str_contains($bulkDispatchRes['location'], 'success=bulk_status')
                && ($afterBulkRow['status'] ?? '') === 'dikirim'
                && preg_match('/^[a-f0-9]{32}$/', (string) ($afterBulkRow['delivery_token'] ?? '')) === 1,
            'bulk_status transitions diproses courier order to dikirim and backfills missing delivery_token'
        );
        $bulkDispatchRepeat = http_request(
            $baseUrl . '/admin/pesanan/bulk_status.php',
            ['csrf_token' => $orderCsrf, 'bulk_status' => 'dikirim', 'ids' => [(string) $createdOrderId]],
            $ownerJar
        );
        e2e_true(
            $bulkDispatchRepeat['status'] === 302 && str_contains($bulkDispatchRepeat['location'], 'error=bulk_noop'),
            'bulk_status rejects dikirim transition when order is no longer diproses'
        );
    } else {
        $bulkDispatchPickup = http_request(
            $baseUrl . '/admin/pesanan/bulk_status.php',
            ['csrf_token' => $orderCsrf, 'bulk_status' => 'dikirim', 'ids' => [(string) $createdOrderId]],
            $ownerJar
        );
        e2e_true(
            $bulkDispatchPickup['status'] === 302 && str_contains($bulkDispatchPickup['location'], 'error=bulk_noop'),
            'bulk_status refuses dikirim transition for pickup order without courier'
        );
    }

    // Menu duplication (tambah_menu.php?copy= + proses_tambah.php copy_from + cross-store guard + filter retention)
    $copyFormRes = http_request($baseUrl . '/admin/menu/tambah_menu.php?copy=' . $menuId . '&status=tersedia', null, $ownerJar);
    e2e_true(
        $copyFormRes['status'] === 200
            && str_contains($copyFormRes['body'], 'Duplikat Menu')
            && str_contains($copyFormRes['body'], '(Salinan)')
            && str_contains($copyFormRes['body'], 'name="copy_from" value="' . $menuId . '"')
            && str_contains($copyFormRes['body'], 'name="return_status" value="tersedia"'),
        'tambah_menu.php?copy= prefills duplicated menu form and retains active menu filters'
    );
    if ($otherStoreMenuId > 0) {
        $crossCopyRes = http_request($baseUrl . '/admin/menu/tambah_menu.php?copy=' . $otherStoreMenuId, null, $ownerJar);
        e2e_true($crossCopyRes['status'] === 302 && str_contains($crossCopyRes['location'], 'error=forbidden'), 'tambah_menu.php?copy= blocks copying another store menu');
    }
    $dupName = 'Salinan E2E ' . $suffix;
    $dupCreateRes = http_request(
        $baseUrl . '/admin/menu/proses_tambah.php',
        [
            'csrf_token' => extract_csrf($copyFormRes['body'], 'tambah_menu copy'),
            'copy_from' => (string) $menuId,
            'nama_menu' => $dupName,
            'deskripsi' => 'Deskripsi salinan E2E',
            'harga' => '19000',
            'id_kategori' => '1',
            'id_toko' => (string) $storeId,
            'is_available' => '1',
            'return_status' => 'tersedia',
        ],
        $ownerJar
    );
    e2e_true(
        $dupCreateRes['status'] === 302
            && str_contains($dupCreateRes['location'], 'success=tambah')
            && str_contains($dupCreateRes['location'], 'status=tersedia'),
        'proses_tambah.php duplicates menu without requiring re-upload and preserves filters'
    );
    $dupMenuStmt = $db->prepare('SELECT id_menu, foto_menu FROM menu WHERE id_toko = ? AND nama_menu = ? LIMIT 1');
    $dupMenuStmt->bind_param('is', $storeId, $dupName);
    $dupMenuStmt->execute();
    $dupMenuRow = $dupMenuStmt->get_result()->fetch_assoc();
    e2e_true(!empty($dupMenuRow['id_menu']), 'duplicated menu row exists in DB');
    $createdMenuId = (int) ($dupMenuRow['id_menu'] ?? 0);

    // Menu sales badge, CSV export, and filter retention on edit/delete
    $filteredMenuRes = http_request(
        $baseUrl . '/admin/menu/menu.php?status=tersedia&q=' . rawurlencode((string) $menuRow['nama_menu']),
        null,
        $ownerJar
    );
    e2e_true(
        $filteredMenuRes['status'] === 200
            && str_contains($filteredMenuRes['body'], 'terjual')
            && str_contains($filteredMenuRes['body'], 'export=csv'),
        'admin/menu/menu.php displays sold quantity and filtered CSV export link'
    );

    $menuCsvRes = http_request(
        $baseUrl . '/admin/menu/menu.php?export=csv&status=tersedia&q=' . rawurlencode((string) $menuRow['nama_menu']),
        null,
        $ownerJar
    );
    e2e_true(
        $menuCsvRes['status'] === 200
            && str_contains(strtolower($menuCsvRes['headers']), 'text/csv')
            && str_contains($menuCsvRes['body'], 'ID Menu')
            && str_contains($menuCsvRes['body'], 'Nama Menu')
            && str_contains($menuCsvRes['body'], 'Ketersediaan')
            && str_contains($menuCsvRes['body'], (string) $menuRow['nama_menu']),
        'admin/menu/menu.php?export=csv returns filtered menu catalog CSV'
    );

    $editDupRes = http_request(
        $baseUrl . '/admin/menu/edit_menu.php?id=' . $createdMenuId . '&status=tersedia&q=' . rawurlencode($dupName),
        null,
        $ownerJar
    );
    e2e_true(
        $editDupRes['status'] === 200
            && str_contains($editDupRes['body'], 'name="return_status" value="tersedia"')
            && str_contains($editDupRes['body'], 'name="return_q"'),
        'edit_menu.php carries active menu filters as hidden return fields'
    );
    $saveDupRes = http_request(
        $baseUrl . '/admin/menu/proses_edit.php',
        [
            'csrf_token' => extract_csrf($editDupRes['body'], 'edit_menu'),
            'id_menu' => (string) $createdMenuId,
            'nama_menu' => $dupName,
            'deskripsi' => 'Deskripsi salinan E2E updated',
            'harga' => '19500',
            'id_kategori' => '1',
            'id_toko' => (string) $storeId,
            'is_available' => '1',
            'return_status' => 'tersedia',
            'return_q' => $dupName,
        ],
        $ownerJar
    );
    e2e_true(
        $saveDupRes['status'] === 302
            && str_contains($saveDupRes['location'], 'success=edit')
            && str_contains($saveDupRes['location'], 'status=tersedia'),
        'proses_edit.php preserves menu filters on redirect'
    );

    $delDupRes = http_request(
        $baseUrl . '/admin/menu/hapus_menu.php',
        [
            'csrf_token' => $ownerMenuCsrf,
            'id' => (string) $createdMenuId,
            'return_status' => 'tersedia',
            'return_q' => $dupName,
        ],
        $ownerJar
    );
    e2e_true(
        $delDupRes['status'] === 302
            && str_contains($delDupRes['location'], 'success=hapus')
            && str_contains($delDupRes['location'], 'status=tersedia'),
        'hapus_menu.php preserves menu filters on redirect'
    );
    $createdMenuId = 0;

    $cancelReason = 'Stok bahan habis E2E';
    $cancelOrder = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => $orderCsrf,
            'id' => (string) $createdOrderId,
            'status' => 'dibatalkan',
            'alasan_batal' => $cancelReason,
            'id_mitra' => $mitraRow ? (string) $mitraRow['id_mitra'] : '',
        ],
        $ownerJar
    );
    e2e_true($cancelOrder['status'] === 302 && str_contains($cancelOrder['location'], 'success=status'), 'store owner cancels order with reason');

    $trackCancelled = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        ['csrf_token' => $trackCsrf, 'id_pesanan' => '#' . $createdOrderId, 'no_telepon' => '081234567890'],
        $anonJar
    );
    e2e_true(
        $trackCancelled['status'] === 200
            && str_contains($trackCancelled['body'], 'Dibatalkan')
            && str_contains($trackCancelled['body'], $cancelReason)
            && str_contains($trackCancelled['body'], 'Status diperbarui:'),
        'cek_pesanan shows cancellation reason and status_updated_at'
    );

    $cancelCsv = http_request(
        $baseUrl . '/admin/pesanan/export_csv.php?status=dibatalkan&q=' . rawurlencode('#' . $createdOrderId),
        null,
        $ownerJar
    );
    e2e_true(
        $cancelCsv['status'] === 200 && str_contains($cancelCsv['body'], $cancelReason),
        'export_csv includes cancellation reason'
    );

    if ($mitraRow) {
        $cancelledTokenRow = $db->query('SELECT delivery_token FROM pesanan WHERE id_pesanan = ' . $createdOrderId)->fetch_assoc();
        $cancelledToken = (string) ($cancelledTokenRow['delivery_token'] ?? '');
        if ($cancelledToken !== '') {
            $kurirCancelled = http_request($baseUrl . '/public/kurir.php?token=' . urlencode($cancelledToken), null, $anonJar);
            e2e_true(
                $kurirCancelled['status'] === 200
                    && str_contains($kurirCancelled['body'], 'Pesanan dibatalkan:')
                    && str_contains($kurirCancelled['body'], $cancelReason)
                    && str_contains($kurirCancelled['body'], 'telah%20dibatalkan'),
                'public/kurir.php displays cancellation reason and cancelled WA message on cancelled orders'
            );
        }
    }

    $fallbackMitra = $mitraRow ?: $db->query('SELECT id_mitra FROM mitra ORDER BY id_mitra ASC LIMIT 1')->fetch_assoc();
    $assignedMitraId = $fallbackMitra ? (string) $fallbackMitra['id_mitra'] : '';
    $updateStatus = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => $orderCsrf,
            'id' => (string) $createdOrderId,
            'status' => 'dikirim',
            'id_mitra' => $assignedMitraId,
        ],
        $ownerJar
    );
    e2e_true($updateStatus['status'] === 302 && str_contains($updateStatus['location'], 'success=status'), 'store owner updates order status to dikirim');

    $dikirimAdminList = http_request(
        $baseUrl . '/admin/pesanan/pesanan.php?status=dikirim&q=' . urlencode('#' . $createdOrderId),
        null,
        $ownerJar
    );
    e2e_true(
        $dikirimAdminList['status'] === 200
            && str_contains($dikirimAdminList['body'], 'order-status-diproses')
            && !str_contains($dikirimAdminList['body'], 'order-status-dikirim'),
        'admin/pesanan/pesanan.php styles dikirim order badges using order-status-diproses'
    );

    $trackUpdated = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        ['csrf_token' => $trackCsrf, 'id_pesanan' => '#' . $createdOrderId, 'no_telepon' => '081234567890'],
        $anonJar
    );
    e2e_true(
        $trackUpdated['status'] === 200
            && str_contains($trackUpdated['body'], 'Dalam Pengiriman')
            && !str_contains($trackUpdated['body'], $cancelReason)
            && !str_contains($trackUpdated['body'], 'id="toggleSelfCancelBtn"'),
        'cek_pesanan reflects updated dikirim status and hides self-cancel'
    );

    $blockedSelfCancel = http_request(
        $baseUrl . '/public/cek_pesanan.php',
        [
            'csrf_token' => $trackCsrf,
            'action' => 'cancel_order',
            'id_pesanan' => '#' . $createdOrderId,
            'no_telepon' => '081234567890',
            'alasan_batal' => 'Terlambat',
        ],
        $anonJar
    );
    e2e_true(
        $blockedSelfCancel['status'] === 200
            && str_contains($blockedSelfCancel['body'], 'tidak dapat dibatalkan')
            && str_contains($blockedSelfCancel['body'], 'Dalam Pengiriman'),
        'cek_pesanan rejects customer self-cancellation once order is no longer baru'
    );

    $menuKeywordOrders = http_request(
        $baseUrl . '/admin/pesanan/pesanan.php?q=' . rawurlencode((string) $menuRow['nama_menu']),
        null,
        $ownerJar
    );
    e2e_true(
        $menuKeywordOrders['status'] === 200 && str_contains($menuKeywordOrders['body'], '#' . $createdOrderId),
        'admin/pesanan/pesanan.php finds order when searching by ordered menu name'
    );

    $csvRes = http_request(
        $baseUrl . '/admin/pesanan/export_csv.php?status=dikirim&q=' . rawurlencode('#' . $createdOrderId),
        null,
        $ownerJar
    );
    e2e_true(
        $csvRes['status'] === 200
            && str_contains(strtolower($csvRes['headers']), 'text/csv')
            && str_contains($csvRes['body'], '#' . $createdOrderId)
            && (!$mitraRow || str_contains($csvRes['body'], $deliveryAddress)),
        'store owner CSV export returns matching order row and delivery address'
    );

    $ownerOrdersSummary = http_request($baseUrl . '/admin/pesanan/pesanan.php?q=' . rawurlencode('#' . $createdOrderId), null, $ownerJar);
    e2e_true(
        $ownerOrdersSummary['status'] === 200
            && str_contains($ownerOrdersSummary['body'], 'Item Terjual')
            && str_contains($ownerOrdersSummary['body'], 'Menu teratas:')
            && str_contains($ownerOrdersSummary['body'], 'mode=items')
            && str_contains($ownerOrdersSummary['body'], 'order-note-preview')
            && str_contains($ownerOrdersSummary['body'], 'Tes E2E otomatis')
            && str_contains($ownerOrdersSummary['body'], 'order-items-preview')
            && str_contains($ownerOrdersSummary['body'], 'tel:081234567890'),
        'admin/pesanan/pesanan.php renders item/note previews, tel link, filtered item summary, and item CSV link'
    );

    $itemsCsvRes = http_request(
        $baseUrl . '/admin/pesanan/export_csv.php?mode=items&q=' . rawurlencode('#' . $createdOrderId),
        null,
        $ownerJar
    );
    e2e_true(
        $itemsCsvRes['status'] === 200
            && str_contains(strtolower($itemsCsvRes['headers']), 'text/csv')
            && str_contains($itemsCsvRes['body'], 'Terjual (Porsi)')
            && str_contains($itemsCsvRes['body'], (string) $menuRow['nama_menu']),
        'export_csv mode=items returns aggregated item sales CSV'
    );

    $custCsvOwnerEarly = http_request(
        $baseUrl . '/admin/pesanan/export_csv.php?mode=customers&q=' . rawurlencode('#' . $createdOrderId),
        null,
        $ownerJar
    );
    e2e_true(
        $custCsvOwnerEarly['status'] === 200
            && str_contains(strtolower($custCsvOwnerEarly['headers']), 'text/csv')
            && str_contains($custCsvOwnerEarly['body'], 'Nama Pelanggan')
            && str_contains($custCsvOwnerEarly['body'], 'Pelanggan E2E'),
        'export_csv mode=customers returns scoped customer retention CSV for store owner'
    );

    $catalogPage = http_request($baseUrl . '/public/index.php', null, $anonJar);
    e2e_true(
        $catalogPage['status'] === 200
            && str_contains($catalogPage['body'], 'chip-favorit')
            && str_contains($catalogPage['body'], 'store-fav-btn')
            && str_contains($catalogPage['body'], 'quick-order-form')
            && str_contains($catalogPage['body'], 'value="buka_dulu"')
            && str_contains($catalogPage['body'], 'value="ulasan_desc"'),
        'public/index.php renders favorite toggle, quick order lookup, and open/review sort options'
    );

    $storeMenuAfterOrder = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $anonJar);
    e2e_true(
        $storeMenuAfterOrder['status'] === 200
            && str_contains($storeMenuAfterOrder['body'], 'storeFavBtn')
            && str_contains($storeMenuAfterOrder['body'], 'shareStoreBtn')
            && str_contains($storeMenuAfterOrder['body'], 'chipTerlaris')
            && str_contains($storeMenuAfterOrder['body'], 'chipTersedia')
            && str_contains($storeMenuAfterOrder['body'], 'quick-order-form')
            && str_contains($storeMenuAfterOrder['body'], 'menu-bestseller-badge')
            && (empty($storeRow['lokasi']) || str_contains($storeMenuAfterOrder['body'], 'https://www.google.com/maps/search/')),
        'public/page_menu.php renders favorite/share buttons, Terlaris/Tersedia filters, quick order lookup, bestseller badge, and Maps link'
    );

    $customerSessionTrack = http_request($baseUrl . '/public/cek_pesanan.php', null, $customerJar);
    e2e_true(
        $customerSessionTrack['status'] === 200
            && str_contains($customerSessionTrack['body'], 'session-chip-status'),
        'cek_pesanan.php renders live status pill on session order chips'
    );

    $prefillTrack = http_request($baseUrl . '/public/cek_pesanan.php?id=' . rawurlencode('#' . $createdOrderId), null, $anonJar);
    e2e_true(
        $prefillTrack['status'] === 200
            && str_contains($prefillTrack['body'], 'value="' . $createdOrderId . '"'),
        'cek_pesanan.php strips # prefix from GET id and prefills order input'
    );

    // Courier lightweight link flow (invalid token -> 404, valid token -> complete order -> terminal lock -> token cleared on pickup)
    $courierInvalid = http_request($baseUrl . '/public/kurir.php?token=invalid', null, $anonJar);
    e2e_true($courierInvalid['status'] === 404, 'kurir.php rejects malformed token with 404');

    if ($assignedMitraId !== '') {
        $ownerOrdersAfter = http_request(
            $baseUrl . '/admin/pesanan/pesanan.php?q=' . rawurlencode('#' . $createdOrderId),
            null,
            $ownerJar
        );
        e2e_true(
            preg_match('/kurir\.php\?token=([a-f0-9]{32})/', $ownerOrdersAfter['body'], $tm) === 1
                && str_contains($ownerOrdersAfter['body'], 'btn-wa-courier')
                && str_contains($ownerOrdersAfter['body'], 'data-courier-path=')
                && str_contains($ownerOrdersAfter['body'], rawurlencode($deliveryAddress)),
            'admin/pesanan/pesanan.php exposes courier confirmation link and WA address dispatch'
        );
        $courierToken = $tm[1];

        $courierGet = http_request($baseUrl . '/public/kurir.php?token=' . $courierToken, null, $anonJar);
        $courierUpperGet = http_request($baseUrl . '/public/kurir.php?token=' . strtoupper($courierToken), null, $anonJar);
        e2e_true(
            $courierGet['status'] === 200
                && $courierUpperGet['status'] === 200
                && str_contains($courierUpperGet['body'], '#' . $createdOrderId)
                && str_contains($courierGet['body'], '#' . $createdOrderId)
                && str_contains($courierGet['body'], '<h1 class="track-store-title">')
                && str_contains($courierGet['body'], 'id="copyOrderCodeBtn"')
                && str_contains($courierGet['body'], 'Pesanan Tiba')
                && str_contains($courierGet['body'], 'Muat Ulang')
                && str_contains($courierGet['body'], 'aria-label="Muat ulang status pengiriman"')
                && str_contains($courierGet['body'], 'courierAutoRefreshBar')
                && str_contains($courierGet['body'], 'data-refresh-url="kurir.php?token=' . $courierToken . '"')
                && (!empty($menuRow['lokasi']) ? str_contains($courierGet['body'], 'copyCourierStoreAddressBtn') : true)
                && str_contains($courierGet['body'], 'https://wa.me/6281234567890')
                && str_contains($courierGet['body'], rawurlencode('sedang dalam perjalanan'))
                && str_contains($courierGet['body'], rawurlencode('Alamat antar'))
                && str_contains($courierGet['body'], 'https://www.google.com/maps/search/')
                && str_contains($courierGet['body'], 'Daftar Item (2 porsi)')
                && str_contains($courierGet['body'], '(@ Rp ' . number_format((int) $menuRow['harga'], 0, ',', '.') . ')')
                && str_contains($courierGet['body'], 'copyCourierAddressBtn'),
            'kurir.php renders order details, item unit prices, completion button, auto-refresh bar, store address copy, refresh link with aria-label, status-aware WhatsApp link, Maps link, and copy address button'
        );
        $courierCsrf = extract_csrf($courierGet['body'], 'kurir.php');

        $courierDone = http_request(
            $baseUrl . '/public/kurir.php',
            ['csrf_token' => $courierCsrf, 'token' => $courierToken, 'next_status' => 'selesai'],
            $anonJar
        );
        e2e_true(
            $courierDone['status'] === 302 && str_contains($courierDone['location'], 'updated=selesai'),
            'kurir.php transitions dikirim order to selesai'
        );

        $courierAfterDone = http_request($baseUrl . '/public/kurir.php?token=' . $courierToken, null, $anonJar);
        e2e_true(
            $courierAfterDone['status'] === 200
                && str_contains($courierAfterDone['body'], 'Selesai Terkirim')
                && !str_contains($courierAfterDone['body'], 'id="courierAutoRefreshBar"'),
            'kurir.php shows terminal completion state and hides auto-refresh bar'
        );

        $courierConflictView = http_request($baseUrl . '/public/kurir.php?token=' . $courierToken . '&updated=conflict', null, $anonJar);
        e2e_true(
            $courierConflictView['status'] === 200 && str_contains($courierConflictView['body'], 'Status pesanan sudah berubah sebelum dikonfirmasi'),
            'kurir.php renders conflict alert when status changes concurrently'
        );

        $courierRepeat = http_request(
            $baseUrl . '/public/kurir.php',
            ['csrf_token' => $courierCsrf, 'token' => $courierToken, 'next_status' => 'selesai'],
            $anonJar
        );
        e2e_true($courierRepeat['status'] === 400, 'kurir.php blocks further status changes on completed order');

        $trackDone = http_request(
            $baseUrl . '/public/cek_pesanan.php',
            ['csrf_token' => $trackCsrf, 'id_pesanan' => '#' . $createdOrderId, 'no_telepon' => '081234567890'],
            $anonJar
        );
        e2e_true(
            $trackDone['status'] === 200
                && str_contains($trackDone['body'], 'Selesai')
                && str_contains($trackDone['body'], 'page_menu.php?id_toko=' . $storeId . '#reviews')
                && str_contains($trackDone['body'], 'Beri Ulasan')
                && !str_contains($trackDone['body'], 'id="trackAutoRefreshBar"'),
            'cek_pesanan reflects Selesai status with Beri Ulasan CTA and no auto-refresh'
        );

        $mitraFilterOrders = http_request(
            $baseUrl . '/admin/pesanan/pesanan.php?mitra=' . rawurlencode($assignedMitraId) . '&q=' . rawurlencode('#' . $createdOrderId),
            null,
            $ownerJar
        );
        e2e_true(
            $mitraFilterOrders['status'] === 200 && str_contains($mitraFilterOrders['body'], '#' . $createdOrderId),
            'admin/pesanan/pesanan.php filters orders by selected mitra'
        );

        $courierChannelOrders = http_request(
            $baseUrl . '/admin/pesanan/pesanan.php?mitra=courier&q=' . rawurlencode('#' . $createdOrderId),
            null,
            $ownerJar
        );
        e2e_true(
            $courierChannelOrders['status'] === 200 && str_contains($courierChannelOrders['body'], '#' . $createdOrderId),
            'admin/pesanan/pesanan.php filters orders by mitra=courier channel'
        );

        $preserveCourierRes = http_request(
            $baseUrl . '/admin/pesanan/update_status.php',
            [
                'csrf_token' => $orderCsrf,
                'id' => (string) $createdOrderId,
                'status' => 'selesai',
                'id_mitra' => $assignedMitraId,
                'return_mitra' => 'courier',
            ],
            $ownerJar
        );
        e2e_true(
            $preserveCourierRes['status'] === 302 && str_contains($preserveCourierRes['location'], 'mitra=courier'),
            'admin/pesanan/update_status.php preserves return_mitra=courier'
        );

        $todayPresetYmd = date('Y-m-d');
        $datePresetActiveRes = http_request(
            $baseUrl . '/admin/pesanan/pesanan.php?' . http_build_query(['dari' => $todayPresetYmd, 'sampai' => $todayPresetYmd]),
            null,
            $ownerJar
        );
        e2e_true(
            $datePresetActiveRes['status'] === 200
                && str_contains($datePresetActiveRes['body'], 'href="pesanan.php" class="usage-pill text-decoration-none is-active-preset" aria-current="true"'),
            'admin/pesanan/pesanan.php renders toggleable active date preset pill'
        );

        if ($mitraRow) {
            $db->query("UPDATE pesanan SET status = 'dibatalkan', alasan_batal = 'Uji Batal E2E' WHERE id_pesanan = " . (int) $createdOrderId);
            $cancelledOrderView = http_request($baseUrl . '/admin/pesanan/pesanan.php?q=' . rawurlencode('#' . $createdOrderId), null, $ownerJar);
            e2e_true(
                $cancelledOrderView['status'] === 200
                    && str_contains($cancelledOrderView['body'], 'Uji Batal E2E')
                    && !str_contains($cancelledOrderView['body'], 'order-courier-quick')
                    && !str_contains($cancelledOrderView['body'], 'courier-copy-box'),
                'admin/pesanan/pesanan.php hides courier dispatch links on cancelled orders'
            );
            $db->query("UPDATE pesanan SET status = 'selesai', alasan_batal = NULL WHERE id_pesanan = " . (int) $createdOrderId);
        }

        $ownerDash = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar);
        e2e_true(
            $ownerDash['status'] === 200
                && str_contains($ownerDash['body'], 'Performa Mitra Pengiriman')
                && str_contains($ownerDash['body'], 'Jam Ramai Pesanan (30 Hari Terakhir)')
                && str_contains($ownerDash['body'], 'Dashboard – Street Food')
                && str_contains($ownerDash['body'], 'public/page_menu.php?id_toko=' . $storeId),
            'admin/dashboard.php renders courier delivery performance, peak order hours, dynamic title, and owner storefront preview link'
        );

        // Store owner sets operational notice via update_hours.php and customers see it on storefront
        $noticeMarker = 'Antrean 10 mnt E2E';
        $saveNoticeRes = http_request(
            $baseUrl . '/admin/toko/update_hours.php',
            [
                'csrf_token' => $dashCsrf,
                'id' => (string) $storeId,
                'jam_buka' => '00:00',
                'jam_tutup' => '23:59',
                'catatan_toko' => $noticeMarker,
            ],
            $ownerJar
        );
        e2e_true(
            $saveNoticeRes['status'] === 302 && str_contains($saveNoticeRes['location'], 'success=store_hours'),
            'store owner updates hours and operational notice via dashboard form'
        );
        $invalidHoursRes = http_request(
            $baseUrl . '/admin/toko/update_hours.php',
            [
                'csrf_token' => $dashCsrf,
                'id' => (string) $storeId,
                'jam_buka' => '99:99',
                'jam_tutup' => '23:59',
            ],
            $ownerJar
        );
        e2e_true(
            $invalidHoursRes['status'] === 302 && str_contains($invalidHoursRes['location'], 'error=store_hours'),
            'update_hours.php redirects validation errors cleanly back to dashboard'
        );
        $invalidHoursDash = http_request($baseUrl . '/admin/dashboard.php?error=store_hours', null, $ownerJar);
        e2e_true(
            $invalidHoursDash['status'] === 200 && str_contains($invalidHoursDash['body'], 'Format jam operasional atau info toko tidak valid'),
            'admin/dashboard.php renders store_hours validation alert'
        );
        $publicNoticeIndex = http_request($baseUrl . '/public/index.php', null, $anonJar);
        $publicNoticeMenu = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $customerJar);
        $publicNoticeCheckout = http_request(
            $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
            null,
            $customerJar
        );
        $courierNoticeRes = $courierToken !== ''
            ? http_request($baseUrl . '/public/kurir.php?token=' . $courierToken, null, $anonJar)
            : null;
        $tokoNoticeSearchRes = http_request(
            $baseUrl . '/admin/toko/toko.php?' . http_build_query(['q' => $noticeMarker]),
            null,
            $adminJar
        );
        e2e_true(
            ($courierNoticeRes === null || ($courierNoticeRes['status'] === 200 && str_contains($courierNoticeRes['body'], 'Info Toko') && str_contains($courierNoticeRes['body'], $noticeMarker)))
                && $tokoNoticeSearchRes['status'] === 200
                && str_contains($tokoNoticeSearchRes['body'], $storeName),
            'kurir.php renders store operational notice and toko.php search matches catatan_toko'
        );
        e2e_true(
            $publicNoticeIndex['status'] === 200
                && str_contains($publicNoticeIndex['body'], 'class="card-notice"')
                && str_contains($publicNoticeIndex['body'], 'id="chip-info"')
                && str_contains($publicNoticeIndex['body'], 'data-has-notice="1"')
                && str_contains($publicNoticeIndex['body'], $noticeMarker)
                && str_contains($publicNoticeIndex['body'], strtolower($noticeMarker))
                && $publicNoticeMenu['status'] === 200
                && str_contains($publicNoticeMenu['body'], 'class="store-notice-banner"')
                && str_contains($publicNoticeMenu['body'], $noticeMarker)
                && str_contains($publicNoticeMenu['body'], 'class="nav-order-badge"')
                && $publicNoticeCheckout['status'] === 200
                && str_contains($publicNoticeCheckout['body'], 'checkout-store-notice')
                && str_contains($publicNoticeCheckout['body'], $noticeMarker),
            'public catalog, menu, and checkout pages display store operational notice, Info/Promo chip, and session order badge'
        );

        $adminDashPage = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
        e2e_true(
            $adminDashPage['status'] === 200
                && str_contains($adminDashPage['body'], 'Performa Toko (Bulan Ini)')
                && str_contains($adminDashPage['body'], 'mode=stores'),
            'super-admin dashboard renders monthly store performance leaderboard and CSV export link'
        );

        $adminStoresCsv = http_request($baseUrl . '/admin/pesanan/export_csv.php?mode=stores', null, $adminJar);
        e2e_true(
            $adminStoresCsv['status'] === 200
                && str_contains(strtolower($adminStoresCsv['headers']), 'text/csv')
                && str_contains($adminStoresCsv['body'], 'Total Penjualan (Rp)'),
            'super-admin export_csv mode=stores returns per-store summary CSV'
        );
        $ownerStoresCsv = http_request($baseUrl . '/admin/pesanan/export_csv.php?mode=stores', null, $ownerJar);
        e2e_true($ownerStoresCsv['status'] === 403, 'store owner is blocked from export_csv mode=stores');

        $adminOrdersPresets = http_request($baseUrl . '/admin/pesanan/pesanan.php', null, $adminJar);
        e2e_true(
            $adminOrdersPresets['status'] === 200
                && str_contains($adminOrdersPresets['body'], 'date-preset-links')
                && str_contains($adminOrdersPresets['body'], 'mode=stores')
                && str_contains($adminOrdersPresets['body'], 'href="tel:')
                && str_contains($adminOrdersPresets['body'], 'id="ordersAutoRefreshBar"')
                && str_contains($adminOrdersPresets['body'], 'id="toggleOrdersRefreshBtn"')
                && str_contains($adminOrdersPresets['body'], 'id="cancelReasonPresets"')
                && str_contains($adminOrdersPresets['body'], 'Pesanan – Street Food'),
            'admin/pesanan/pesanan.php renders quick date presets, store CSV export button, clickable phone links, auto-refresh bar, cancel presets, and dynamic title'
        );

        $adminMitraPage = http_request($baseUrl . '/admin/mitra/mitra.php', null, $adminJar);
        e2e_true(
            $adminMitraPage['status'] === 200
                && str_contains($adminMitraPage['body'], 'Antar (Selesai / Total)')
                && str_contains($adminMitraPage['body'], 'mode=mitra'),
            'admin/mitra/mitra.php renders courier delivery summary columns and mitra CSV link'
        );

        $mitraCsvRes = http_request($baseUrl . '/admin/pesanan/export_csv.php?mode=mitra', null, $adminJar);
        e2e_true(
            $mitraCsvRes['status'] === 200
                && str_contains(strtolower($mitraCsvRes['headers']), 'text/csv')
                && str_contains($mitraCsvRes['body'], 'Nama Mitra')
                && str_contains($mitraCsvRes['body'], 'Total Antar'),
            'export_csv mode=mitra returns courier performance summary CSV'
        );

        // Reassigning order to self-pickup revokes the courier token and switches tracker to 3-step pickup stepper
        $revokeCourier = http_request(
            $baseUrl . '/admin/pesanan/update_status.php',
            [
                'csrf_token' => $orderCsrf,
                'id' => (string) $createdOrderId,
                'status' => 'selesai',
                'id_mitra' => '',
            ],
            $ownerJar
        );
        e2e_true($revokeCourier['status'] === 302 && str_contains($revokeCourier['location'], 'success=status'), 'store owner switches order to pickup');
        $courierRevoked = http_request($baseUrl . '/public/kurir.php?token=' . $courierToken, null, $anonJar);
        e2e_true($courierRevoked['status'] === 404, 'kurir.php revokes token when courier is removed');

        $pickupTrack = http_request($baseUrl . '/public/cek_pesanan.php?id=' . $createdOrderId, null, $anonJar);
        e2e_true(
            $pickupTrack['status'] === 200
                && str_contains($pickupTrack['body'], 'track-stepper-3')
                && !str_contains($pickupTrack['body'], '<span>Dikirim</span>'),
            'cek_pesanan omits delivery step on pickup order tracker'
        );
    }

    // 3c. Public review controls + store-scoped and sorted admin/ulasan checks
    $revLowMarker = 'PengulasRendah_' . $suffix;
    $revHighMarker = 'PengulasTinggi_' . $suffix;
    $insRev = $db->prepare('INSERT INTO review (id_toko, nama_pengulas, rating, komentar) VALUES (?, ?, ?, ?)');
    $rLow = 2;
    $rHigh = 5;
    $cLow = 'Komentar rating rendah E2E';
    $cHigh = 'Komentar rating tinggi E2E';
    $insRev->bind_param('isis', $storeId, $revLowMarker, $rLow, $cLow);
    $insRev->execute();
    $revLowId = (int) $db->insert_id;
    $createdReviewIds[] = $revLowId;

    $insRev->bind_param('isis', $storeId, $revHighMarker, $rHigh, $cHigh);
    $insRev->execute();
    $revHighId = (int) $db->insert_id;
    $createdReviewIds[] = $revHighId;

    $otherRevMarker = 'PengulasTokoLain_' . $suffix;
    if ($otherStoreRow) {
        $otherSid = (int) $otherStoreRow['id_toko'];
        $insRev->bind_param('isis', $otherSid, $otherRevMarker, $rHigh, $cHigh);
        $insRev->execute();
        $createdReviewIds[] = (int) $db->insert_id;
    }

    $storeReviewsPage = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $customerJar);
    e2e_true(
        $storeReviewsPage['status'] === 200
            && str_contains($storeReviewsPage['body'], 'reviewRatingFilter')
            && str_contains($storeReviewsPage['body'], 'reviewSortSelect')
            && str_contains($storeReviewsPage['body'], 'review-dist-bar')
            && str_contains($storeReviewsPage['body'], 'filterReviewsByStar(5)')
            && str_contains($storeReviewsPage['body'], 'resetReviewFilters()')
            && (empty($menuRow['lokasi']) || str_contains($storeReviewsPage['body'], 'copyStoreAddressBtn')),
        'public/page_menu.php renders customer review filter, sort controls, interactive star distribution, review reset, and store address copy'
    );

    $signedInCatalog = http_request($baseUrl . '/public/index.php', null, $adminJar);
    e2e_true(
        $signedInCatalog['status'] === 200 && str_contains($signedInCatalog['body'], 'admin/dashboard.php'),
        'public/index.php links directly to Dashboard when admin session is active'
    );

    $ownerReviewsPage = http_request($baseUrl . '/admin/ulasan/ulasan.php?sort=rating_asc', null, $ownerJar);
    e2e_true(
        $ownerReviewsPage['status'] === 200
            && str_contains($ownerReviewsPage['body'], $revLowMarker)
            && str_contains($ownerReviewsPage['body'], $revHighMarker)
            && str_contains($ownerReviewsPage['body'], 'Pesanan Toko')
            && str_contains($ownerReviewsPage['body'], 'export=csv')
            && !str_contains($ownerReviewsPage['body'], '<th>Toko</th>')
            && (!$otherStoreRow || !str_contains($ownerReviewsPage['body'], $otherRevMarker))
            && !str_contains($ownerReviewsPage['body'], 'hapus_ulasan.php')
            && strpos($ownerReviewsPage['body'], $revLowMarker) < strpos($ownerReviewsPage['body'], $revHighMarker),
        'store owner views own sorted reviews without Toko column or delete controls or other-store reviews'
    );

    $ownerDashReviews = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar);
    e2e_true(
        $ownerDashReviews['status'] === 200
            && str_contains($ownerDashReviews['body'], 'Ulasan Terbaru')
            && str_contains($ownerDashReviews['body'], $revHighMarker)
            && str_contains($ownerDashReviews['body'], 'admin/ulasan/ulasan.php?rating=low')
            && str_contains($ownerDashReviews['body'], 'admin/ulasan/ulasan.php?rating=5&amp;q=')
            && str_contains($ownerDashReviews['body'], 'perlu perhatian')
            && (!$otherStoreRow || !str_contains($ownerDashReviews['body'], $otherRevMarker)),
        'store owner dashboard renders scoped Ulasan Terbaru panel, linked review ratings, and low-rating triage link'
    );

    $ownerLowReviews = http_request($baseUrl . '/admin/ulasan/ulasan.php?rating=low', null, $ownerJar);
    e2e_true(
        $ownerLowReviews['status'] === 200
            && str_contains($ownerLowReviews['body'], $revLowMarker)
            && !str_contains($ownerLowReviews['body'], $revHighMarker),
        'admin/ulasan/ulasan.php?rating=low filters <=3 star reviews'
    );

    $ownerHighReviews = http_request($baseUrl . '/admin/ulasan/ulasan.php?rating=high', null, $ownerJar);
    e2e_true(
        $ownerHighReviews['status'] === 200
            && str_contains($ownerHighReviews['body'], $revHighMarker)
            && !str_contains($ownerHighReviews['body'], $revLowMarker),
        'admin/ulasan/ulasan.php?rating=high filters >=4 star reviews'
    );

    $ownerStar5Reviews = http_request($baseUrl . '/admin/ulasan/ulasan.php?rating=5', null, $ownerJar);
    e2e_true(
        $ownerStar5Reviews['status'] === 200
            && str_contains($ownerStar5Reviews['body'], 'class="review-dist-item active" aria-current="true"')
            && str_contains($ownerStar5Reviews['body'], 'href="ulasan.php" class="review-dist-item active"')
            && (str_contains($ownerStar5Reviews['body'], 'review-dist-item is-empty" aria-disabled="true"')
                || substr_count($ownerStar5Reviews['body'], 'class="review-dist-item') === 5),
        'admin/ulasan/ulasan.php highlights active star bar, links it to reset filter, and mutes empty star bars'
    );

    $adminDashReviews = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    e2e_true(
        $adminDashReviews['status'] === 200
            && str_contains($adminDashReviews['body'], 'Ulasan Terbaru')
            && str_contains($adminDashReviews['body'], $revHighMarker)
            && str_contains($adminDashReviews['body'], 'toko=' . $storeId),
        'super-admin dashboard renders Ulasan Terbaru panel with store-scoped review links'
    );

    // Temporarily mark all menus of tested store sold out and verify catalog badge
    $availIdsRows = $db->query('SELECT id_menu FROM menu WHERE id_toko = ' . $storeId . ' AND is_available = 1')->fetch_all(MYSQLI_ASSOC);
    $availIds = array_map(static fn(array $r): int => (int) $r['id_menu'], $availIdsRows);
    if ($availIds) {
        try {
            $db->query('UPDATE menu SET is_available = 0 WHERE id_toko = ' . $storeId);
            $soldOutCatalog = http_request($baseUrl . '/public/index.php', null, $anonJar);
            e2e_true(
                $soldOutCatalog['status'] === 200 && str_contains($soldOutCatalog['body'], 'Semua menu sedang habis'),
                'public/index.php shows sold-out store indicator when all store menus are unavailable'
            );
            $tokoHabisList = http_request($baseUrl . '/admin/toko/toko.php?q=' . rawurlencode((string) $storeName), null, $adminJar);
            e2e_true(
                $tokoHabisList['status'] === 200 && str_contains($tokoHabisList['body'], 'habis'),
                'admin/toko/toko.php renders sold-out menu warning pill when store has unavailable menus'
            );
        } finally {
            $idCsv = implode(',', $availIds);
            $db->query("UPDATE menu SET is_available = 1 WHERE id_menu IN ({$idCsv})");
        }
    }

    $ownerReviewsCsv = http_request($baseUrl . '/admin/ulasan/ulasan.php?export=csv&sort=rating_asc', null, $ownerJar);
    e2e_true(
        $ownerReviewsCsv['status'] === 200
            && str_contains(strtolower($ownerReviewsCsv['headers']), 'text/csv')
            && str_contains($ownerReviewsCsv['body'], 'ID Ulasan')
            && str_contains($ownerReviewsCsv['body'], $revLowMarker)
            && (!$otherStoreRow || !str_contains($ownerReviewsCsv['body'], $otherRevMarker)),
        'store owner CSV export on admin/ulasan/ulasan.php returns only own store reviews'
    );

    $ownerStoresExportBlocked = http_request($baseUrl . '/admin/ulasan/ulasan.php?export=stores', null, $ownerJar);
    e2e_true(
        $ownerStoresExportBlocked['status'] === 403,
        'store owner is blocked from exporting platform-wide store rating summary CSV'
    );

    $adminStoreSummaryCsv = http_request($baseUrl . '/admin/ulasan/ulasan.php?export=stores', null, $adminJar);
    e2e_true(
        $adminStoreSummaryCsv['status'] === 200
            && str_contains(strtolower($adminStoreSummaryCsv['headers']), 'text/csv')
            && str_contains($adminStoreSummaryCsv['body'], 'Rata-Rata Rating')
            && str_contains($adminStoreSummaryCsv['body'], 'Ulasan <= 3 Bintang')
            && str_contains($adminStoreSummaryCsv['body'], (string) $storeName),
        'super-admin exports per-store rating summary CSV from ulasan.php?export=stores'
    );

    $ownerDelReview = http_request(
        $baseUrl . '/admin/ulasan/hapus_ulasan.php',
        ['csrf_token' => $dashCsrf, 'id' => (string) $revLowId],
        $ownerJar
    );
    e2e_true($ownerDelReview['status'] === 403, 'store owner is blocked from deleting customer reviews');

    $checkoutTelCheck = http_request($baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode(json_encode([$menuId => ['qty' => 1]])), null, $customerJar);
    e2e_true(
        $checkoutTelCheck['status'] === 200 && str_contains($checkoutTelCheck['body'], 'id="telepon" name="telepon" type="tel"'),
        'public/checkout.php renders type="tel" on customer phone input'
    );

    $ratingStoreRes = $db->prepare('SELECT ROUND(AVG(rating), 2) AS avg_r FROM review WHERE id_toko = ?');
    $ratingStoreRes->bind_param('i', $storeId);
    $ratingStoreRes->execute();
    $expectedAvgAfterInsert = $ratingStoreRes->get_result()->fetch_assoc()['avg_r'] ?? null;
    $tokoRatingRow = $db->prepare('SELECT rating FROM toko WHERE id_toko = ?');
    $tokoRatingRow->bind_param('i', $storeId);
    $tokoRatingRow->execute();
    $actualStoreRating = $tokoRatingRow->get_result()->fetch_assoc()['rating'] ?? null;
    e2e_true(
        (string) $actualStoreRating === (string) $expectedAvgAfterInsert,
        'submit_review.php keeps toko.rating synchronized with review average'
    );

    $adminReviewsPage = http_request(
        $baseUrl . '/admin/ulasan/ulasan.php?rating=low&toko=' . $storeId . '&sort=rating_asc&q=' . rawurlencode('E2E'),
        null,
        $adminJar
    );
    e2e_true(
        $adminReviewsPage['status'] === 200
            && str_contains($adminReviewsPage['body'], '<th>Toko</th>')
            && str_contains($adminReviewsPage['body'], $revLowMarker),
        'super-admin filters reviews by low rating, store, keyword, and sort with Toko column visible'
    );
    $adminReviewCsrf = extract_csrf($adminReviewsPage['body'], 'admin/ulasan/ulasan.php');
    $adminDelReview = http_request(
        $baseUrl . '/admin/ulasan/hapus_ulasan.php',
        [
            'csrf_token' => $adminReviewCsrf,
            'id' => (string) $revLowId,
            'return_rating' => 'low',
            'return_toko' => (string) $storeId,
            'return_sort' => 'rating_asc',
            'return_q' => 'E2E',
        ],
        $adminJar
    );
    e2e_true(
        $adminDelReview['status'] === 302
            && str_contains($adminDelReview['location'], 'success=hapus')
            && str_contains($adminDelReview['location'], 'rating=low')
            && str_contains($adminDelReview['location'], 'sort=rating_asc'),
        'super-admin deletes review and preserves rating=low and active sort in redirect'
    );
    $ratingStoreRes->execute();
    $expectedAvgAfterDelete = $ratingStoreRes->get_result()->fetch_assoc()['avg_r'] ?? null;
    $tokoRatingRow->execute();
    $actualRatingAfterDelete = $tokoRatingRow->get_result()->fetch_assoc()['rating'] ?? null;
    e2e_true(
        (string) $actualRatingAfterDelete === (string) $expectedAvgAfterDelete,
        'hapus_ulasan.php recalculates toko.rating after deleting a review'
    );

    // 4. Admin password reset + live is_active = 0 eviction of active session + user filters
    $usersFiltered = http_request(
        $baseUrl . '/admin/auth/users.php?role=toko&status=aktif&toko=' . $storeId . '&q=' . rawurlencode($ownerUsername),
        null,
        $adminJar
    );
    e2e_true(
        $usersFiltered['status'] === 200
            && str_contains($usersFiltered['body'], 'Daftar Akun (1)')
            && str_contains($usersFiltered['body'], '<strong>' . e($ownerUsername) . '</strong>')
            && str_contains($usersFiltered['body'], 'admin/toko/edit_toko.php?id=' . $storeId)
            && !str_contains($usersFiltered['body'], '<strong>' . e($adminUsername) . '</strong>')
            && str_contains($usersFiltered['body'], 'value="' . $storeId . '" selected'),
        'admin/auth/users.php filters accounts by role/status/toko/query, links store names, and preselects store in add form'
    );

    $usersPage = http_request($baseUrl . '/admin/auth/users.php', null, $adminJar);
    e2e_true($usersPage['status'] === 200, 'admin loads users.php');
    $usersCsrf = extract_csrf($usersPage['body'], 'admin/auth/users.php');

    $dupCreateRes = http_request(
        $baseUrl . '/admin/auth/proses_user.php',
        [
            'csrf_token' => $usersCsrf,
            'action' => 'create',
            'username' => $ownerUsername,
            'password' => 'validPass123',
            'role' => 'toko',
            'id_toko' => (string) $storeId,
            'return_role' => 'toko',
            'return_toko' => (string) $storeId,
            'return_q' => $ownerUsername,
        ],
        $adminJar
    );
    e2e_true(
        $dupCreateRes['status'] === 302
            && str_contains($dupCreateRes['location'], 'error=duplicate')
            && str_contains($dupCreateRes['location'], 'role=toko')
            && str_contains($dupCreateRes['location'], 'toko=' . $storeId),
        'admin/auth/proses_user.php preserves filters on create redirect'
    );

    // Deleting a store with an assigned owner account is blocked cleanly while preserving filters
    $editTokoFiltered = http_request(
        $baseUrl . '/admin/toko/edit_toko.php?id=' . $storeId . '&halal=tersertifikasi&q=' . rawurlencode((string) $storeName),
        null,
        $adminJar
    );
    e2e_true(
        $editTokoFiltered['status'] === 200
            && str_contains($editTokoFiltered['body'], 'Lihat Etalase')
            && str_contains($editTokoFiltered['body'], 'name="return_q"')
            && str_contains($editTokoFiltered['body'], 'toko.php?halal=tersertifikasi'),
        'admin/toko/edit_toko.php preserves toko list return filters and renders Lihat Etalase link'
    );

    $deleteUsedStore = http_request(
        $baseUrl . '/admin/toko/hapus_toko.php',
        [
            'csrf_token' => $usersCsrf,
            'id' => (string) $storeId,
            'return_halal' => 'tersertifikasi',
            'return_q' => (string) $storeName,
        ],
        $adminJar
    );
    e2e_true(
        $deleteUsedStore['status'] === 302
            && str_contains($deleteUsedStore['location'], 'error=used')
            && str_contains($deleteUsedStore['location'], 'halal=tersertifikasi'),
        'admin/toko/hapus_toko.php refuses deleting store with linked accounts or records and preserves filters'
    );

    $terminalOrdersPage = http_request($baseUrl . '/admin/pesanan/pesanan.php?status=selesai', null, $adminJar);
    e2e_true(
        $terminalOrdersPage['status'] === 200 && !str_contains($terminalOrdersPage['body'], 'id="bulkOrderForm"'),
        'admin/pesanan/pesanan.php hides bulk status form on terminal selesai tab'
    );

    $ubahPwPage = http_request($baseUrl . '/admin/auth/ubah_password.php', null, $adminJar);
    e2e_true(
        $ubahPwPage['status'] === 200 && str_contains($ubahPwPage['body'], 'name="current_password"'),
        'admin/auth/ubah_password.php renders password update form cleanly'
    );

    $menuCategoryLinksPage = http_request($baseUrl . '/admin/menu/menu.php?toko=' . $storeId, null, $adminJar);
    e2e_true(
        $menuCategoryLinksPage['status'] === 200 && str_contains($menuCategoryLinksPage['body'], 'kategori='),
        'admin/menu/menu.php renders clickable category filter links'
    );

    $editTokoQuickLinksPage = http_request($baseUrl . '/admin/toko/edit_toko.php?id=' . $storeId, null, $adminJar);
    e2e_true(
        $editTokoQuickLinksPage['status'] === 200
            && str_contains($editTokoQuickLinksPage['body'], 'order-status-badge')
            && str_contains($editTokoQuickLinksPage['body'], 'Lihat Etalase')
            && str_contains($editTokoQuickLinksPage['body'], 'public/page_menu.php?id_toko=' . $storeId)
            && str_contains($editTokoQuickLinksPage['body'], 'admin/menu/menu.php?toko=' . $storeId)
            && str_contains($editTokoQuickLinksPage['body'], 'admin/pesanan/pesanan.php?toko=' . $storeId)
            && str_contains($editTokoQuickLinksPage['body'], 'admin/ulasan/ulasan.php?toko=' . $storeId)
            && str_contains($editTokoQuickLinksPage['body'], 'admin/auth/users.php?toko=' . $storeId)
            && str_contains($editTokoQuickLinksPage['body'], 'Etalase Publik'),
        'admin/toko/edit_toko.php renders operational status badge, quick-navigation links, Lihat Etalase, and super-admin sidebar storefront link'
    );

    $ownerDashDetails = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar);
    e2e_true(
        $ownerDashDetails['status'] === 200
            && str_contains($ownerDashDetails['body'], 'Lihat Etalase')
            && str_contains($ownerDashDetails['body'], 'public/page_menu.php?id_toko=' . $storeId)
            && str_contains($ownerDashDetails['body'], 'Update:')
            && str_contains($ownerDashDetails['body'], 'hero-wa-link')
            && str_contains($ownerDashDetails['body'], 'courier-map-link')
            && str_contains($ownerDashDetails['body'], 'mode=bayar')
            && str_contains($ownerDashDetails['body'], 'Rekap Bayar CSV'),
        'store owner dashboard renders sidebar storefront link, status_updated_at timestamps, inline WA/Maps on recent orders, and Rekap Bayar CSV link'
    );

    $emptyMenuSearch = http_request($baseUrl . '/admin/menu/menu.php?q=__tidak_ada_menu_' . $suffix, null, $ownerJar);
    e2e_true(
        $emptyMenuSearch['status'] === 200
            && !str_contains($emptyMenuSearch['body'], 'id="bulkMenuForm"')
            && !str_contains($emptyMenuSearch['body'], '<th>Toko</th>'),
        'admin/menu/menu.php hides bulk form when empty and hides Toko column for store owner'
    );

    $tersediaMenuTab = http_request($baseUrl . '/admin/menu/menu.php?status=tersedia', null, $ownerJar);
    e2e_true(
        $tersediaMenuTab['status'] === 200
            && str_contains($tersediaMenuTab['body'], 'id="bulkMenuForm"')
            && !str_contains($tersediaMenuTab['body'], 'name="availability" value="1"')
            && str_contains($tersediaMenuTab['body'], 'name="availability" value="0"'),
        'admin/menu/menu.php hides redundant Tandai Tersedia bulk button on tersedia tab'
    );

    $ownerOrdersScoped = http_request($baseUrl . '/admin/pesanan/pesanan.php?q=' . rawurlencode('#' . $createdOrderId), null, $ownerJar);
    e2e_true(
        $ownerOrdersScoped['status'] === 200
            && !str_contains($ownerOrdersScoped['body'], '<th>Toko</th>')
            && str_contains($ownerOrdersScoped['body'], 'Update: '),
        'admin/pesanan/pesanan.php hides Toko column for store owner and displays status update time'
    );

    $diprosesOrdersTab = http_request($baseUrl . '/admin/pesanan/pesanan.php?status=diproses', null, $adminJar);
    e2e_true(
        $diprosesOrdersTab['status'] === 200
            && str_contains($diprosesOrdersTab['body'], '<th>Toko</th>')
            && (!str_contains($diprosesOrdersTab['body'], 'id="bulkOrderForm"')
                || !str_contains($diprosesOrdersTab['body'], 'name="bulk_status" value="diproses"')),
        'admin/pesanan/pesanan.php shows Toko column for super-admin and hides Tandai Diproses on diproses tab'
    );

    $pesananTogglePills = http_request($baseUrl . '/admin/pesanan/pesanan.php?mitra=direct', null, $adminJar);
    e2e_true(
        $pesananTogglePills['status'] === 200
            && str_contains($pesananTogglePills['body'], 'is-active-preset')
            && str_contains($pesananTogglePills['body'], 'aria-current="true"')
            && str_contains($pesananTogglePills['body'], 'Menu teratas:')
            && str_contains($pesananTogglePills['body'], 'mitra=direct&amp;q=')
            && !str_contains($pesananTogglePills['body'], 'name="bulk_status" value="dikirim"'),
        'admin/pesanan/pesanan.php renders active toggle summary pills, clickable top-menu filter links, and hides Tandai Dikirim for mitra=direct'
    );

    $bayarPage = http_request($baseUrl . '/admin/bayar/bayar.php', null, $adminJar);
    e2e_true(
        $bayarPage['status'] === 200
            && str_contains($bayarPage['body'], 'mode=bayar')
            && str_contains($bayarPage['body'], 'Rekap Bayar CSV'),
        'admin/bayar/bayar.php renders Rekap Bayar CSV button'
    );

    $bayarCsv = http_request($baseUrl . '/admin/pesanan/export_csv.php?mode=bayar', null, $adminJar);
    e2e_true(
        $bayarCsv['status'] === 200
            && str_contains(strtolower($bayarCsv['headers']), 'text/csv')
            && str_contains($bayarCsv['body'], 'Metode Pembayaran')
            && str_contains($bayarCsv['body'], 'Total Penjualan (Rp)'),
        'admin/pesanan/export_csv.php?mode=bayar exports payment method revenue CSV'
    );

    if ($metodeRow) {
        $delUsedBayar = http_request(
            $baseUrl . '/admin/bayar/hapus_bayar.php',
            ['csrf_token' => $usersCsrf, 'id' => (string) $metodeRow['id_metode']],
            $adminJar
        );
        e2e_true(
            $delUsedBayar['status'] === 302 && str_contains($delUsedBayar['location'], 'error=used'),
            'admin/bayar/hapus_bayar.php blocks deleting payment method referenced by stores or orders'
        );
    }
    if ($mitraRow) {
        $delUsedMitra = http_request(
            $baseUrl . '/admin/mitra/hapus_mitra.php',
            ['csrf_token' => $usersCsrf, 'id' => (string) $mitraRow['id_mitra']],
            $adminJar
        );
        e2e_true(
            $delUsedMitra['status'] === 302 && str_contains($delUsedMitra['location'], 'error=used'),
            'admin/mitra/hapus_mitra.php blocks deleting courier referenced by stores or orders'
        );
    }

    $resetRes = http_request(
        $baseUrl . '/admin/auth/proses_user.php',
        [
            'csrf_token' => $usersCsrf,
            'action' => 'reset_password',
            'id_user' => (string) $ownerUserId,
            'new_password' => 'resetPass999',
            'return_role' => 'toko',
            'return_status' => 'aktif',
            'return_toko' => (string) $storeId,
            'return_q' => $ownerUsername,
        ],
        $adminJar
    );
    e2e_true(
        $resetRes['status'] === 302
            && str_contains($resetRes['location'], 'success=reset')
            && str_contains($resetRes['location'], 'role=toko')
            && str_contains($resetRes['location'], 'toko=' . $storeId),
        'admin resets store owner password while preserving users filters'
    );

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
        [
            'csrf_token' => $usersCsrf,
            'action' => 'toggle',
            'id_user' => (string) $ownerUserId,
            'return_role' => 'toko',
            'return_toko' => (string) $storeId,
            'return_q' => $ownerUsername,
        ],
        $adminJar
    );
    e2e_true(
        $deactivateRes['status'] === 302
            && str_contains($deactivateRes['location'], 'success=toggled')
            && str_contains($deactivateRes['location'], 'role=toko')
            && str_contains($deactivateRes['location'], 'toko=' . $storeId),
        'admin deactivates store owner while preserving users filters'
    );

    $otherActiveOwnersRow = $db->query("SELECT COUNT(*) AS cnt FROM users WHERE role = 'toko' AND id_toko = {$storeId} AND is_active = 1 AND id_user <> {$ownerUserId}")->fetch_assoc();
    if ((int) ($otherActiveOwnersRow['cnt'] ?? 0) === 0) {
        $tokoInactiveOwner = http_request($baseUrl . '/admin/toko/toko.php?q=' . rawurlencode((string) $storeName), null, $adminJar);
        e2e_true(
            $tokoInactiveOwner['status'] === 200 && str_contains($tokoInactiveOwner['body'], '(nonaktif)'),
            'admin/toko/toko.php indicates when store owner accounts are inactive'
        );
    }

    $evictedRes = http_request($baseUrl . '/admin/dashboard.php', null, $ownerJar2);
    e2e_true($evictedRes['status'] === 302 && str_contains($evictedRes['location'], 'error=inactive'), 'deactivated store owner active session is immediately evicted');

    // Repeated login attempts on inactive account count toward login rate limit
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    clear_rate_limit('login_attempts');
    $inactiveJar = $tmpDir . '/inactive_login.cookies';
    $inactiveLoginPage = http_request($baseUrl . '/admin/auth/login.php', null, $inactiveJar);
    $inactiveCsrf = extract_csrf($inactiveLoginPage['body'], 'inactive login');
    for ($ia = 0; $ia < 5; $ia++) {
        $iaRes = http_request(
            $baseUrl . '/admin/auth/proses_login.php',
            ['csrf_token' => $inactiveCsrf, 'username' => $ownerUsername, 'password' => 'resetPass999'],
            $inactiveJar
        );
        e2e_true($iaRes['status'] === 302 && str_contains($iaRes['location'], 'error=inactive'), 'inactive login attempt returns error=inactive before rate limit');
    }
    $iaBlockedRes = http_request(
        $baseUrl . '/admin/auth/proses_login.php',
        ['csrf_token' => $inactiveCsrf, 'username' => $ownerUsername, 'password' => 'resetPass999'],
        $inactiveJar
    );
    e2e_true($iaBlockedRes['status'] === 302 && str_contains($iaBlockedRes['location'], 'error=rate'), 'inactive account logins are rate-limited after 5 attempts');
    clear_rate_limit('login_attempts');

    $indexBadgeRes = http_request($baseUrl . '/public/index.php', null, $customerJar);
    $storeHeroOrderRes = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $customerJar);
    e2e_true(
        $indexBadgeRes['status'] === 200
            && (!$mitraRow || str_contains($indexBadgeRes['body'], 'mitra-badge'))
            && (!$metodeRow || (str_contains($indexBadgeRes['body'], 'card-bayar-row') && str_contains($indexBadgeRes['body'], 'bayar-badge')))
            && $storeHeroOrderRes['status'] === 200
            && str_contains($storeHeroOrderRes['body'], 'dipesan'),
        'public/index.php renders mitra/payment badges and page_menu.php hero renders store order count'
    );

    $adminDashRes = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    e2e_true(
        $adminDashRes['status'] === 200 && str_contains($adminDashRes['body'], 'dashboardAutoRefreshBar'),
        'admin/dashboard.php renders live auto-refresh bar'
    );

    $tokoCsvRes = http_request($baseUrl . '/admin/toko/toko.php?export=csv&q=' . rawurlencode((string) $storeName), null, $adminJar);
    e2e_true(
        $tokoCsvRes['status'] === 200
            && str_contains($tokoCsvRes['headers'], 'text/csv')
            && str_contains($tokoCsvRes['body'], 'ID Toko')
            && str_contains($tokoCsvRes['body'], 'Mitra')
            && str_contains($tokoCsvRes['body'], 'Metode Pembayaran')
            && str_contains($tokoCsvRes['body'], (string) $storeName),
        'super-admin can export filtered toko list with Mitra and Metode Pembayaran columns as CSV'
    );

    // Out-of-range pagination clamp preserves success/error flash query params
    $clampedOrdersRes = http_request($baseUrl . '/admin/pesanan/pesanan.php?status=baru&page=999&success=status', null, $adminJar);
    e2e_true(
        $clampedOrdersRes['status'] === 302
            && str_contains($clampedOrdersRes['location'], 'success=status')
            && str_contains($clampedOrdersRes['location'], 'status=baru'),
        'out-of-range pagination redirect preserves flash alert params'
    );

    // Menu with order history locks store reassignment in edit_menu and proses_edit
    $editOrderedMenuPage = http_request($baseUrl . '/admin/menu/edit_menu.php?id=' . $menuId, null, $adminJar);
    e2e_true(
        $editOrderedMenuPage['status'] === 200
            && str_contains($editOrderedMenuPage['body'], 'Toko dikunci karena menu ini sudah memiliki riwayat pesanan.'),
        'admin/menu/edit_menu.php locks store selection when menu has order history'
    );
    $otherStoreRow = $db->query("SELECT id_toko FROM toko WHERE id_toko <> {$storeId} LIMIT 1")->fetch_assoc();
    if ($otherStoreRow) {
        $otherStoreId = (int) $otherStoreRow['id_toko'];
        $menuEditCsrf = extract_csrf($editOrderedMenuPage['body'], 'edit_menu.php');
        $katRow = $db->query("SELECT id_kategori FROM menu WHERE id_menu = {$menuId}")->fetch_assoc();
        $lockedMoveRes = http_request(
            $baseUrl . '/admin/menu/proses_edit.php',
            [
                'csrf_token' => $menuEditCsrf,
                'id_menu' => (string) $menuId,
                'nama_menu' => (string) $menuRow['nama_menu'],
                'deskripsi' => 'Deskripsi E2E',
                'harga' => (string) (int) $menuRow['harga'],
                'id_kategori' => (string) (int) ($katRow['id_kategori'] ?? 1),
                'id_toko' => (string) $otherStoreId,
                'is_available' => '1',
            ],
            $adminJar
        );
        e2e_true(
            $lockedMoveRes['status'] === 302 && str_contains($lockedMoveRes['location'], 'error=store_locked'),
            'admin/menu/proses_edit.php blocks moving ordered menu to a different store'
        );

        // Super-admin can reassign user role/store and is blocked from changing own role
        $usersRefresh = http_request($baseUrl . '/admin/auth/users.php', null, $adminJar);
        $usersRefreshCsrf = extract_csrf($usersRefresh['body'], 'users.php refresh');
        $reassignStoreRes = http_request(
            $baseUrl . '/admin/auth/proses_user.php',
            [
                'csrf_token' => $usersRefreshCsrf,
                'action' => 'update_access',
                'id_user' => (string) $ownerUserId,
                'role' => 'toko',
                'id_toko' => (string) $otherStoreId,
                'return_q' => $ownerUsername,
            ],
            $adminJar
        );
        e2e_true(
            $reassignStoreRes['status'] === 302 && str_contains($reassignStoreRes['location'], 'success=access_updated'),
            'super-admin can reassign store owner account to another store'
        );
        $selfRoleRes = http_request(
            $baseUrl . '/admin/auth/proses_user.php',
            [
                'csrf_token' => $usersRefreshCsrf,
                'action' => 'update_access',
                'id_user' => (string) $adminUserId,
                'role' => 'toko',
                'id_toko' => (string) $storeId,
            ],
            $adminJar
        );
        e2e_true(
            $selfRoleRes['status'] === 302 && str_contains($selfRoleRes['location'], 'error=self_role'),
            'admin cannot change own role via update_access'
        );
    }

    // Dynamic rasa filter chips render from rasa table on index.php
    $indexRasaRes = http_request($baseUrl . '/public/index.php', null, $anonJar);
    e2e_true(
        $indexRasaRes['status'] === 200
            && str_contains($indexRasaRes['body'], 'data-rasa-chip="pedas"')
            && str_contains($indexRasaRes['body'], 'class="chip-opt cb-rasa" data-val="pedas"'),
        'public/index.php renders flavor filter chips dynamically from database'
    );

    // Quick status conflict guard: cannot advance a terminal/changed order via quick_status
    $adminOrdersPage = http_request($baseUrl . '/admin/pesanan/pesanan.php', null, $adminJar);
    $adminOrdersCsrf = extract_csrf($adminOrdersPage['body'], 'admin pesanan conflict check');
    $quickConflictRes = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => $adminOrdersCsrf,
            'id' => (string) $createdOrderId,
            'quick_status' => 'diproses',
            'return_status' => 'baru',
        ],
        $adminJar
    );
    e2e_true(
        $quickConflictRes['status'] === 302 && str_contains($quickConflictRes['location'], 'error=status_conflict'),
        'update_status.php rejects quick_status=diproses when order is no longer baru'
    );
    $conflictAlertRes = http_request($baseUrl . '/admin/pesanan/pesanan.php?error=status_conflict', null, $adminJar);
    e2e_true(
        $conflictAlertRes['status'] === 200 && str_contains($conflictAlertRes['body'], 'Status pesanan sudah berubah sebelum aksi diproses'),
        'pesanan.php renders status_conflict error alert'
    );

    // tambah_menu.php prefills category from active menu filter
    $addMenuWithKat = http_request($baseUrl . '/admin/menu/tambah_menu.php?kategori=2', null, $adminJar);
    e2e_true(
        $addMenuWithKat['status'] === 200
            && preg_match('/<option\s+value="2"\s+selected>/i', $addMenuWithKat['body']) === 1,
        'tambah_menu.php?kategori=2 preselects active category option'
    );

    // Store 12 page_menu.php no longer emits broken plain-text foto_menu image URLs
    $store12Page = http_request($baseUrl . '/public/page_menu.php?id_toko=12', null, $anonJar);
    e2e_true(
        $store12Page['status'] === 200
            && !str_contains($store12Page['body'], 'assets/images/makanan/Ayam%20Bakar%20Asam%20Pedes%20Manis'),
        'page_menu.php?id_toko=12 renders fallback icons instead of broken non-file foto_menu URLs'
    );
    $storeWithReviewPage = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $storeId, null, $anonJar);
    $publicHomePage = http_request($baseUrl . '/public/index.php', null, $anonJar);
    e2e_true(
        $storeWithReviewPage['status'] === 200
            && str_contains($storeWithReviewPage['body'], 'id="btnReviewQuickReset"')
            && str_contains($storeWithReviewPage['body'], 'pattern="\s*#?[1-9]\d*\s*"')
            && $publicHomePage['status'] === 200
            && str_contains($publicHomePage['body'], 'pattern="\s*#?[1-9]\d*\s*"'),
        'page_menu.php renders quick review filter reset button and public topbars validate quick-order input pattern'
    );

    // Menu detail modal includes Edit Menu, Duplikat, Terjual count, and Lihat Etalase shortcut
    $menuListRes = http_request($baseUrl . '/admin/menu/menu.php', null, $adminJar);
    e2e_true(
        $menuListRes['status'] === 200
            && str_contains($menuListRes['body'], 'Edit Menu')
            && str_contains($menuListRes['body'], 'Duplikat')
            && str_contains($menuListRes['body'], 'Terjual')
            && str_contains($menuListRes['body'], 'Lihat Etalase'),
        'admin/menu/menu.php detail modal exposes Edit Menu, Duplikat, Terjual count, and Lihat Etalase link'
    );

    // Readiness warnings for store with 0 menus and 0 payment methods (toko.php & owner dashboard.php)
    $emptyStoreName = 'Empty Readiness Warung ' . $suffix;
    $insEmptyStore = $db->prepare(
        "INSERT INTO toko (nama_toko, foto_outlet, lokasi, jam_buka, jam_tutup, status_halal, no_telepon, rating) VALUES (?, '', 'Jl. Gegerkalong', '08:00:00', '20:00:00', 'belum tersertifikasi', '081200001111', NULL)"
    );
    $insEmptyStore->bind_param('s', $emptyStoreName);
    $insEmptyStore->execute();
    $emptyStoreId = (int) $db->insert_id;

    $tokoNoOwnerWarn = http_request($baseUrl . '/admin/toko/toko.php?status=setup&q=' . urlencode($emptyStoreName), null, $adminJar);
    $usersEmptyStoreFocus = http_request($baseUrl . '/admin/auth/users.php?toko=' . $emptyStoreId, null, $adminJar);
    $dashSetupRes = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    e2e_true(
        $tokoNoOwnerWarn['status'] === 200
            && str_contains($tokoNoOwnerWarn['body'], 'class="usage-pill usage-pill-warn" title="Buat akun pemilik toko ini"')
            && $usersEmptyStoreFocus['status'] === 200
            && preg_match('/id="username"[^>]*autofocus/', $usersEmptyStoreFocus['body']) === 1
            && str_contains($usersEmptyStoreFocus['body'], 'toko belum ada akun aktif')
            && str_contains($usersEmptyStoreFocus['body'], e($emptyStoreName) . ' (belum ada akun)')
            && $dashSetupRes['status'] === 200
            && str_contains($dashSetupRes['body'], 'toko.php?status=setup')
            && str_contains($dashSetupRes['body'], 'perlu setup'),
        'dashboard and toko.php highlight setup-incomplete stores and users.php autofocuses missing owner creation'
    );

    $emptyOwnerName = 'e2e_empty_' . $suffix;
    $insUser->bind_param('sssi', $emptyOwnerName, $hash, $roleToko, $emptyStoreId);
    $insUser->execute();
    $emptyOwnerUserId = (int) $db->insert_id;

    $tokoWarnRes = http_request($baseUrl . '/admin/toko/toko.php?q=' . urlencode($emptyStoreName), null, $adminJar);
    $editEmptyTokoRes = http_request($baseUrl . '/admin/toko/edit_toko.php?id=' . $emptyStoreId, null, $adminJar);
    e2e_true(
        $tokoWarnRes['status'] === 200
            && str_contains($tokoWarnRes['body'], 'Belum ada menu')
            && str_contains($tokoWarnRes['body'], 'Belum ada bayar')
            && str_contains($tokoWarnRes['body'], 'Status Operasional')
            && str_contains($tokoWarnRes['body'], 'Jam Operasional')
            && str_contains($tokoWarnRes['body'], 'Lihat Etalase')
            && $editEmptyTokoRes['status'] === 200
            && str_contains($editEmptyTokoRes['body'], 'Belum ada metode bayar')
            && str_contains($editEmptyTokoRes['body'], 'Belum ada mitra')
            && str_contains($editEmptyTokoRes['body'], 'id="mitraSection"'),
        'admin/toko/toko.php and edit_toko.php flag stores missing menus/payment/mitra and show status, hours, and quick links'
    );
    $setupTokoList = http_request($baseUrl . '/admin/toko/toko.php?status=setup&q=' . urlencode($emptyStoreName), null, $adminJar);
    $tokoNoBayarList = http_request($baseUrl . '/admin/toko/toko.php?bayar=none&q=' . urlencode($emptyStoreName), null, $adminJar);
    $tokoNoMitraList = http_request($baseUrl . '/admin/toko/toko.php?mitra=none&q=' . urlencode($emptyStoreName), null, $adminJar);
    $bayarMasterRes = http_request($baseUrl . '/admin/bayar/bayar.php', null, $adminJar);
    $mitraMasterRes = http_request($baseUrl . '/admin/mitra/mitra.php', null, $adminJar);
    e2e_true(
        $setupTokoList['status'] === 200
            && str_contains($setupTokoList['body'], 'Perlu Setup')
            && str_contains($setupTokoList['body'], $emptyStoreName)
            && str_contains($setupTokoList['body'], 'name="mitra"')
            && str_contains($setupTokoList['body'], 'name="bayar"')
            && $tokoNoBayarList['status'] === 200
            && str_contains($tokoNoBayarList['body'], $emptyStoreName)
            && $tokoNoMitraList['status'] === 200
            && str_contains($tokoNoMitraList['body'], $emptyStoreName)
            && $bayarMasterRes['status'] === 200
            && str_contains($bayarMasterRes['body'], 'admin/toko/toko.php?bayar=')
            && str_contains($bayarMasterRes['body'], 'admin/toko/toko.php?bayar=none')
            && str_contains($bayarMasterRes['body'], 'toko belum ada bayar')
            && $mitraMasterRes['status'] === 200
            && str_contains($mitraMasterRes['body'], 'admin/toko/toko.php?mitra=')
            && str_contains($mitraMasterRes['body'], 'admin/toko/toko.php?mitra=none')
            && str_contains($mitraMasterRes['body'], 'toko tanpa mitra'),
        'admin/toko/toko.php filters setup/mitra/bayar and bayar.php/mitra.php link store counts and unconfigured alerts to toko.php'
    );

    $tokoOwnerSearchRes = http_request($baseUrl . '/admin/toko/toko.php?' . http_build_query(['q' => $emptyOwnerName]), null, $adminJar);
    e2e_true(
        $tokoOwnerSearchRes['status'] === 200 && str_contains($tokoOwnerSearchRes['body'], $emptyStoreName),
        'admin/toko/toko.php searches stores by owner username'
    );

    $menuTriageRes = http_request($baseUrl . '/admin/menu/menu.php?foto=kosong&toko=' . $storeId, null, $adminJar);
    $menuRasaRow = $db->query('SELECT id_rasa FROM rasa ORDER BY id_rasa ASC LIMIT 1')->fetch_assoc();
    $menuRasaId = (int) ($menuRasaRow['id_rasa'] ?? 0);
    $menuRasaRes = $menuRasaId > 0
        ? http_request($baseUrl . '/admin/menu/menu.php?rasa=' . $menuRasaId, null, $adminJar)
        : ['status' => 200, 'body' => 'name="rasa"'];
    e2e_true(
        $menuTriageRes['status'] === 200
            && str_contains($menuTriageRes['body'], 'name="rasa"')
            && str_contains($menuTriageRes['body'], 'Belum Ada Foto')
            && str_contains($menuTriageRes['body'], 'name="foto" value="kosong"')
            && $menuRasaRes['status'] === 200
            && str_contains($menuRasaRes['body'], 'name="rasa"'),
        'admin/menu/menu.php supports rasa and foto=kosong triage filters'
    );

    // edit_menu.php exposes status badge, sold count, quick nav pills, Duplikat, and Lihat Etalase shortcuts
    $editMenuShortcutRes = http_request($baseUrl . '/admin/menu/edit_menu.php?id=' . $menuId, null, $adminJar);
    e2e_true(
        $editMenuShortcutRes['status'] === 200
            && (str_contains($editMenuShortcutRes['body'], 'Tersedia') || str_contains($editMenuShortcutRes['body'], 'Habis'))
            && str_contains($editMenuShortcutRes['body'], 'terjual')
            && str_contains($editMenuShortcutRes['body'], 'Daftar Menu')
            && str_contains($editMenuShortcutRes['body'], 'tambah_menu.php?copy=' . $menuId)
            && str_contains($editMenuShortcutRes['body'], 'Lihat Etalase'),
        'admin/menu/edit_menu.php includes availability badge, sold count, quick links, Duplikat, and Lihat Etalase shortcuts'
    );

    // dashboard.php Menu Terlaris includes Rekap Menu CSV link, and checkout.php shows Dashboard link when signed in
    $dashMenuCsvRes = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    $signedInCheckoutRes = http_request(
        $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
        null,
        $adminJar
    );
    e2e_true(
        $dashMenuCsvRes['status'] === 200
            && str_contains($dashMenuCsvRes['body'], 'export_csv.php?mode=items')
            && str_contains($dashMenuCsvRes['body'], 'receipt.js')
            && $signedInCheckoutRes['status'] === 200
            && str_contains($signedInCheckoutRes['body'], 'admin/dashboard.php'),
        'admin/dashboard.php renders Rekap Menu CSV link, loads receipt.js, and checkout.php links Dashboard when signed in'
    );

    // cek_pesanan.php renders inline hint container for saved order chips
    $cekHintRes = http_request($baseUrl . '/public/cek_pesanan.php', null, $anonJar);
    e2e_true(
        $cekHintRes['status'] === 200
            && str_contains($cekHintRes['body'], 'id="recentOrdersHint"')
            && str_contains($cekHintRes['body'], 'pattern="\s*#?[1-9]\d*\s*"')
            && str_contains($cekHintRes['body'], 'receipt.js?v=' . asset_version())
            && str_contains($cekHintRes['body'], 'style.css?v=' . asset_version()),
        'public/cek_pesanan.php renders #recentOrdersHint, numeric order ID pattern, and synced asset versions'
    );

    $emptyOwnerJar = $tmpDir . '/empty_owner.cookies';
    $emptyLoginGet = http_request($baseUrl . '/admin/auth/login.php', null, $emptyOwnerJar);
    $emptyLoginCsrf = extract_csrf($emptyLoginGet['body'], 'empty owner login');
    $emptyLoginPost = http_request(
        $baseUrl . '/admin/auth/proses_login.php',
        ['csrf_token' => $emptyLoginCsrf, 'username' => $emptyOwnerName, 'password' => $initialPass],
        $emptyOwnerJar
    );
    e2e_true($emptyLoginPost['status'] === 302, 'empty owner login succeeds');
    $emptyDashRes = http_request($baseUrl . '/admin/dashboard.php', null, $emptyOwnerJar);
    $emptyTokoAdminRowRes = http_request($baseUrl . '/admin/toko/toko.php?q=' . rawurlencode((string) $emptyStoreName), null, $adminJar);
    $anonHomeA11yRes = http_request($baseUrl . '/public/index.php', null, $anonJar);
    $adminTrackA11yRes = http_request($baseUrl . '/public/cek_pesanan.php', null, $adminJar);
    e2e_true(
        $emptyDashRes['status'] === 200
            && str_contains($emptyDashRes['body'], 'Belum ada menu')
            && str_contains($emptyDashRes['body'], 'Belum ada metode bayar')
            && str_contains($emptyDashRes['body'], 'edit_toko.php?id=' . $emptyStoreId . '#metodeSection')
            && str_contains($emptyDashRes['body'], 'Belum ada menu ditambahkan')
            && !str_contains($emptyDashRes['body'], 'Semua menu tersedia')
            && $emptyTokoAdminRowRes['status'] === 200
            && str_contains($emptyTokoAdminRowRes['body'], '#metodeSection')
            && $anonHomeA11yRes['status'] === 200
            && str_contains($anonHomeA11yRes['body'], 'aria-label="Login ke Panel Admin"')
            && $adminTrackA11yRes['status'] === 200
            && str_contains($adminTrackA11yRes['body'], 'aria-label="Buka Dashboard"'),
        'owner dashboard.php and toko.php link missing payment alerts to #metodeSection and public topbars include accessible mobile labels'
    );

    $emptyEditTokoRes = http_request($baseUrl . '/admin/toko/edit_toko.php?id=' . $emptyStoreId, null, $emptyOwnerJar);
    $activeEditTokoRes = http_request($baseUrl . '/admin/toko/edit_toko.php?id=' . $storeId, null, $adminJar);
    e2e_true(
        $emptyEditTokoRes['status'] === 200
            && str_contains($emptyEditTokoRes['body'], '0 Menu')
            && str_contains($emptyEditTokoRes['body'], 'Belum ada menu')
            && str_contains($emptyEditTokoRes['body'], 'Belum ada metode bayar')
            && str_contains($emptyEditTokoRes['body'], 'id="metodeSection"')
            && str_contains($emptyEditTokoRes['body'], 'Buka di Maps')
            && $activeEditTokoRes['status'] === 200
            && preg_match('/\b[1-9]\d*\s+Menu\b/', $activeEditTokoRes['body']) === 1
            && !str_contains($activeEditTokoRes['body'], 'Belum ada menu'),
        'admin/toko/edit_toko.php displays menu counts, readiness warnings, missing payment warning, and Google Maps link'
    );

    $noPhotoTestMenuId = 0;
    try {
        $insNoPhotoMenu = $db->prepare(
            "INSERT INTO menu (id_toko, id_kategori, nama_menu, foto_menu, deskripsi, harga, is_available) VALUES (?, ?, 'Menu Uji Tanpa Foto', '', 'Tes pill tanpa foto dashboard', 9000, 1)"
        );
        $insNoPhotoMenu->bind_param('ii', $emptyStoreId, $katId);
        $insNoPhotoMenu->execute();
        $noPhotoTestMenuId = (int) $db->insert_id;

        $adminNoPhotoDashRes = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
        $ownerNoPhotoDashRes = http_request($baseUrl . '/admin/dashboard.php', null, $emptyOwnerJar);
        $ownerNoPhotoEditTokoRes = http_request($baseUrl . '/admin/toko/edit_toko.php?id=' . $emptyStoreId, null, $emptyOwnerJar);
        e2e_true(
            $adminNoPhotoDashRes['status'] === 200
                && str_contains($adminNoPhotoDashRes['body'], 'admin/menu/menu.php?foto=kosong')
                && str_contains($adminNoPhotoDashRes['body'], 'belum ada foto')
                && $ownerNoPhotoDashRes['status'] === 200
                && str_contains($ownerNoPhotoDashRes['body'], 'admin/menu/menu.php?foto=kosong')
                && str_contains($ownerNoPhotoDashRes['body'], 'belum ada foto')
                && $ownerNoPhotoEditTokoRes['status'] === 200
                && str_contains($ownerNoPhotoEditTokoRes['body'], 'admin/menu/menu.php?foto=kosong')
                && str_contains($ownerNoPhotoEditTokoRes['body'], 'belum ada foto'),
            'admin/dashboard.php and edit_toko.php surface belum-ada-foto triage pill for super-admin and store owner'
        );
    } finally {
        if ($noPhotoTestMenuId > 0) {
            $delNoPhotoMenu = $db->prepare('DELETE FROM menu WHERE id_menu = ?');
            $delNoPhotoMenu->bind_param('i', $noPhotoTestMenuId);
            $delNoPhotoMenu->execute();
        }
    }

    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    for ($rl = 0; $rl < 10; $rl++) {
        record_rate_attempt('order_submit', 600);
    }
    $rateLimitedOrder = http_request(
        $baseUrl . '/public/process_order.php',
        [
            'csrf_token' => $checkoutCsrf,
            'id_toko' => (string) $storeId,
            'cart' => $cartPayload,
            'nama' => 'Pelanggan Limit',
            'telepon' => '081234567890',
        ],
        $customerJar
    );
    e2e_true(
        $rateLimitedOrder['status'] === 429 && str_contains($rateLimitedOrder['body'], 'Terlalu Banyak Pesanan'),
        'process_order.php enforces 429 rate limit after threshold'
    );

    $missingStoreCheckout = http_request(
        $baseUrl . '/public/checkout.php?id_toko=999999&cart=' . rawurlencode($cartPayload),
        null,
        $anonJar
    );
    e2e_true(
        $missingStoreCheckout['status'] === 400
            && str_contains($missingStoreCheckout['body'], 'href="index.php"')
            && !str_contains($missingStoreCheckout['body'], 'id_toko=999999#cart'),
        'checkout.php routes nonexistent store error back to Daftar Toko'
    );

    $pesananQuickCheck = http_request($baseUrl . '/admin/pesanan/pesanan.php?status=baru', null, $adminJar);
    $faviconRes = http_request($baseUrl . '/public/favicon.svg', null, $anonJar);
    e2e_true(
        $pesananQuickCheck['status'] === 200
            && (!str_contains($pesananQuickCheck['body'], 'name="quick_status"')
                || str_contains($pesananQuickCheck['body'], 'formnovalidate'))
            && $faviconRes['status'] === 200
            && str_contains($faviconRes['body'], '<svg')
            && str_contains($publicHomePage['body'], 'favicon.svg')
            && str_contains($dashMenuCsvRes['body'], 'favicon.svg'),
        'admin pesanan quick_status buttons include formnovalidate and public/admin pages link SVG favicon'
    );

    // Completed order receipt displays Beri Ulasan CTA and status-aware cek_pesanan WA CTA
    $db->query("UPDATE pesanan SET status = 'selesai' WHERE id_pesanan = " . (int) $createdOrderId);
    $completedReceiptRes = http_request($baseUrl . '/public/order_success.php?id=' . $createdOrderId . '&toko=' . $storeId, null, $customerJar);
    $completedTrackRes = http_request($baseUrl . '/public/cek_pesanan.php?id=' . $createdOrderId, null, $customerJar);
    e2e_true(
        $completedReceiptRes['status'] === 200
            && str_contains($completedReceiptRes['body'], 'page_menu.php?id_toko=' . $storeId . '#reviews')
            && str_contains($completedReceiptRes['body'], 'class="track-btn-review"')
            && str_contains($completedReceiptRes['body'], 'Beri Ulasan')
            && $completedTrackRes['status'] === 200
            && ($expectedStoreTelUrl === null || (
                str_contains($completedTrackRes['body'], 'Chat Toko (WA)')
                && str_contains(rawurldecode($completedTrackRes['body']), 'status: Selesai')
            )),
        'completed order shows distinct Beri Ulasan CTA on receipt and status-aware Chat Toko (WA) on cek_pesanan'
    );

    // Terminal order status tabs and completed rows omit bulk checkboxes
    $doneOrdersTab = http_request($baseUrl . '/admin/pesanan/pesanan.php?status=selesai&q=' . urlencode('#' . $createdOrderId), null, $adminJar);
    $allOrdersDoneRow = http_request($baseUrl . '/admin/pesanan/pesanan.php?q=' . urlencode('#' . $createdOrderId), null, $adminJar);
    e2e_true(
        $doneOrdersTab['status'] === 200
            && !str_contains($doneOrdersTab['body'], 'name="ids[]"')
            && !str_contains($doneOrdersTab['body'], 'id="bulkOrderForm"')
            && $allOrdersDoneRow['status'] === 200
            && !str_contains($allOrdersDoneRow['body'], 'name="ids[]"')
            && !str_contains($allOrdersDoneRow['body'], 'id="bulkOrderForm"'),
        'admin pesanan omits bulk checkboxes when only terminal orders are shown'
    );

    // Not-found redirects preserve return filters and dashboard renders error=notfound alert
    $missingMenuToggle = http_request(
        $baseUrl . '/admin/menu/toggle_availability.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'id' => '999999',
            'return_status' => 'habis',
            'return_q' => 'mie',
        ],
        $adminJar
    );
    $missingMenuDashToggle = http_request(
        $baseUrl . '/admin/menu/toggle_availability.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'id' => '999999',
            'return_to' => 'dashboard',
        ],
        $adminJar
    );
    $missingEditMenu = http_request($baseUrl . '/admin/menu/edit_menu.php?id=999999&status=habis', null, $adminJar);
    $missingOrderUpdate = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'id' => '999999',
            'status' => 'diproses',
            'return_status' => 'baru',
            'return_q' => 'budi',
        ],
        $adminJar
    );
    $missingOrderDashUpdate = http_request(
        $baseUrl . '/admin/pesanan/update_status.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'id' => '999999',
            'status' => 'diproses',
            'return_to' => 'dashboard',
        ],
        $adminJar
    );
    $missingMenuDelete = http_request(
        $baseUrl . '/admin/menu/hapus_menu.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'id' => '999999',
            'return_status' => 'tersedia',
        ],
        $adminJar
    );
    $missingEditToko = http_request($baseUrl . '/admin/toko/edit_toko.php?id=999999&status=tutup', null, $adminJar);
    $missingTokoDelete = http_request(
        $baseUrl . '/admin/toko/hapus_toko.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'id' => '999999',
            'return_status' => 'tutup',
        ],
        $adminJar
    );
    $missingTokoHours = http_request(
        $baseUrl . '/admin/toko/update_hours.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'id' => '999999',
            'jam_buka' => '08:00',
            'jam_tutup' => '21:00',
        ],
        $adminJar
    );
    $dashNotFound = http_request($baseUrl . '/admin/dashboard.php?error=notfound', null, $adminJar);
    e2e_true(
        $missingMenuToggle['status'] === 302
            && str_contains($missingMenuToggle['location'], 'error=notfound')
            && str_contains($missingMenuToggle['location'], 'status=habis')
            && str_contains($missingMenuToggle['location'], 'q=mie')
            && $missingMenuDashToggle['status'] === 302
            && str_contains($missingMenuDashToggle['location'], 'dashboard.php?error=notfound')
            && $missingEditMenu['status'] === 302
            && str_contains($missingEditMenu['location'], 'error=notfound')
            && str_contains($missingEditMenu['location'], 'status=habis')
            && $missingOrderUpdate['status'] === 302
            && str_contains($missingOrderUpdate['location'], 'error=notfound')
            && str_contains($missingOrderUpdate['location'], 'status=baru')
            && str_contains($missingOrderUpdate['location'], 'q=budi')
            && $missingOrderDashUpdate['status'] === 302
            && str_contains($missingOrderDashUpdate['location'], 'dashboard.php?error=notfound')
            && $missingMenuDelete['status'] === 302
            && str_contains($missingMenuDelete['location'], 'error=notfound')
            && str_contains($missingMenuDelete['location'], 'status=tersedia')
            && $missingEditToko['status'] === 302
            && str_contains($missingEditToko['location'], 'error=notfound')
            && str_contains($missingEditToko['location'], 'status=tutup')
            && $missingTokoDelete['status'] === 302
            && str_contains($missingTokoDelete['location'], 'error=notfound')
            && str_contains($missingTokoDelete['location'], 'status=tutup')
            && $missingTokoHours['status'] === 302
            && str_contains($missingTokoHours['location'], 'toko.php?error=notfound')
            && $dashNotFound['status'] === 200
            && str_contains($dashNotFound['body'], 'Data toko, menu, atau pesanan tidak ditemukan.'),
        'admin notfound redirects preserve return filters across order, menu, and toko actions and dashboard renders notfound alert'
    );

    // proses_user.php handles empty/unknown action and oversized return_q safely without HTTP 500; admin header uses asset_version() for form.css
    $emptyUserAction = http_request(
        $baseUrl . '/admin/auth/proses_user.php',
        [
            'csrf_token' => extract_csrf($pesananQuickCheck['body'], 'pesanan'),
            'action' => '',
            'return_role' => 'toko',
            'return_q' => str_repeat('x', 130),
        ],
        $adminJar
    );
    e2e_true(
        $emptyUserAction['status'] === 302
            && str_contains($emptyUserAction['location'], 'users.php?')
            && str_contains($emptyUserAction['location'], 'error=notfound')
            && str_contains($emptyUserAction['location'], 'role=toko')
            && str_contains($dashNotFound['body'], 'form.css?v=' . asset_version()),
        'proses_user handles empty action and long return_q safely, and admin layout links form.css with asset_version()'
    );

    // Storefront SEO/OG meta tags, <main> landmarks, noindex on transactional views, dialog aria-controls, and auth password visibility toggles
    $homeSeoRes = http_request($baseUrl . '/public/index.php', null, $customerJar);
    $storeSeoRes = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $testedStoreId, null, $customerJar);
    $loginViewRes = http_request($baseUrl . '/admin/auth/login.php', null, $customerJar);
    $changePwViewRes = http_request($baseUrl . '/admin/auth/ubah_password.php', null, $adminJar);
    $checkoutViewRes = http_request($baseUrl . '/public/checkout.php?id_toko=' . $testedStoreId . '&cart=' . urlencode(json_encode([$toggledMenuId => ['qty' => 1]])), null, $customerJar);
    $trackViewRes = http_request($baseUrl . '/public/cek_pesanan.php', null, $customerJar);
    e2e_true(
        $homeSeoRes['status'] === 200
            && str_contains($homeSeoRes['body'], '<meta name="description"')
            && str_contains($homeSeoRes['body'], 'property="og:title"')
            && str_contains($homeSeoRes['body'], '<main>')
            && str_contains($homeSeoRes['body'], 'aria-controls="filterPanel"')
            && $storeSeoRes['status'] === 200
            && str_contains($storeSeoRes['body'], '<meta name="description"')
            && str_contains($storeSeoRes['body'], 'property="og:description"')
            && str_contains($storeSeoRes['body'], '<main class="content">')
            && str_contains($storeSeoRes['body'], 'aria-controls="cartDrawer"')
            && $checkoutViewRes['status'] === 200
            && str_contains($checkoutViewRes['body'], '<meta name="robots" content="noindex,nofollow">')
            && $trackViewRes['status'] === 200
            && str_contains($trackViewRes['body'], '<meta name="robots" content="noindex,nofollow">')
            && $loginViewRes['status'] === 200
            && str_contains($loginViewRes['body'], '<meta name="robots" content="noindex,nofollow">')
            && str_contains($loginViewRes['body'], 'login.css?v=' . asset_version())
            && str_contains($loginViewRes['body'], 'id="username" name="username" maxlength="255" autocomplete="username" placeholder="Masukkan username Anda..." autofocus')
            && str_contains($loginViewRes['body'], 'data-toggle-password="password"')
            && $changePwViewRes['status'] === 200
            && str_contains($changePwViewRes['body'], 'data-toggle-password="current_password"')
            && str_contains($changePwViewRes['body'], 'data-toggle-password="new_password"')
            && str_contains($changePwViewRes['body'], 'data-toggle-password="confirm_password"')
            && !str_contains($pesananQuickCheck['body'], 'data-order-id='),
        'storefront emits SEO/OG meta tags, main landmarks, & dialog ARIA attributes, transactional/auth pages emit noindex & password toggles, and pesanan uses single-source courier WA dispatch'
    );

    // Admin noindex meta, active status-tab aria-current, focus-visible CSS, inert dialogs, and login CSS focus-visible
    $adminOrdersView = http_request($baseUrl . '/admin/pesanan/pesanan.php?status=baru', null, $adminJar);
    $adminMenuView = http_request($baseUrl . '/admin/menu/menu.php?status=tersedia', null, $adminJar);
    $adminTokoView = http_request($baseUrl . '/admin/toko/toko.php?status=aktif', null, $adminJar);
    $adminReviewView = http_request($baseUrl . '/admin/ulasan/ulasan.php?rating=high', null, $adminJar);
    $styleCssRes = http_request($baseUrl . '/public/assets/css/style.css?v=' . asset_version(), null, $customerJar);
    $loginCssRes = http_request($baseUrl . '/public/assets/auth/login.css?v=' . asset_version(), null, $customerJar);
    e2e_true(
        str_contains($dashNotFound['body'], '<meta name="robots" content="noindex,nofollow">')
            && $adminOrdersView['status'] === 200
            && str_contains($adminOrdersView['body'], 'class="status-tab active" aria-current="page"')
            && $adminMenuView['status'] === 200
            && str_contains($adminMenuView['body'], 'class="status-tab active" aria-current="page"')
            && $adminTokoView['status'] === 200
            && str_contains($adminTokoView['body'], 'class="status-tab active" aria-current="page"')
            && $adminReviewView['status'] === 200
            && str_contains($adminReviewView['body'], 'class="status-tab active" aria-current="page"')
            && $styleCssRes['status'] === 200
            && str_contains($styleCssRes['body'], '.store-card-link:focus-visible')
            && str_contains($styleCssRes['body'], '.cart-close:focus-visible')
            && str_contains($styleCssRes['body'], '.btn-checkout:focus-visible')
            && str_contains($homeSeoRes['body'], 'style.css?v=' . asset_version())
            && str_contains($homeSeoRes['body'], 'pattern="\s*#?[1-9]\d*\s*"')
            && str_contains($homeSeoRes['body'], 'id="filterPanel" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Filter daftar toko" inert')
            && str_contains($storeSeoRes['body'], 'pattern="\s*#?[1-9]\d*\s*"')
            && str_contains($storeSeoRes['body'], 'id="cartDrawer" role="dialog" aria-modal="true" aria-hidden="true" aria-label="Keranjang belanja" inert')
            && str_contains($storeSeoRes['body'], 'aria-label="Tambah ')
            && str_contains($trackViewRes['body'], 'pattern="\s*#?[1-9]\d*\s*"')
            && str_contains($adminOrdersView['body'], 'id="toggleOrdersRefreshBtn" class="track-auto-refresh-btn" aria-pressed="false"')
            && str_contains($adminMenuView['body'], 'data-available=')
            && str_contains($loginViewRes['body'], 'id="loginSubmitBtn"')
            && $loginCssRes['status'] === 200
            && str_contains($loginCssRes['body'], '.btn-accent-kustom:focus-visible'),
        'admin pages emit noindex, aria-current, & bulk availability metadata, storefront emits inert dialogs, non-zero order patterns, & item ARIA labels, and auth/storefront CSS include focus-visible rings'
    );

    // Master add forms preserve sidebar DB pending badge, label accessibility, image accept rules, and duplicate guards
    $addKatView = http_request($baseUrl . '/admin/kategori/tambah_kategori.php', null, $adminJar);
    $addBayarView = http_request($baseUrl . '/admin/bayar/tambah_bayar.php', null, $adminJar);
    $addMitraView = http_request($baseUrl . '/admin/mitra/tambah_mitra.php', null, $adminJar);
    $katSeed = $db->query('SELECT kategori_makanan FROM kategori ORDER BY id_kategori ASC LIMIT 1')->fetch_assoc();
    $dupKatRes = http_request($baseUrl . '/admin/kategori/proses_tambah.php', [
        'csrf_token' => extract_csrf($addKatView['body'], 'tambah_kategori.php'),
        'kategori_makanan' => '  ' . strtoupper((string) ($katSeed['kategori_makanan'] ?? 'Makanan')) . '  ',
    ], $adminJar);
    $dupKatView = http_request($baseUrl . '/admin/kategori/tambah_kategori.php?error=duplicate', null, $adminJar);
    e2e_true(
        $addKatView['status'] === 200
            && str_contains($addKatView['body'], 'for="kategori_makanan"')
            && $addBayarView['status'] === 200
            && str_contains($addBayarView['body'], 'accept="image/jpeg,image/png,image/webp"')
            && $addMitraView['status'] === 200
            && str_contains($addMitraView['body'], 'accept="image/jpeg,image/png,image/webp"')
            && $dupKatRes['status'] === 302
            && str_contains($dupKatRes['location'], 'tambah_kategori.php?error=duplicate')
            && $dupKatView['status'] === 200
            && str_contains($dupKatView['body'], 'Nama kategori tersebut sudah ada.'),
        'master add forms enforce image accept filters, accessible labels, and duplicate-name guards'
    );

    // Dashboard retention section & customers CSV export + users username title
    $dashAdminView = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
    $custCsvAdmin = http_request($baseUrl . '/admin/pesanan/export_csv.php?mode=customers', null, $adminJar);
    $ordersPhoneSearch = http_request($baseUrl . '/admin/pesanan/pesanan.php?q=' . rawurlencode('+62 812-3456-7890'), null, $adminJar);
    $usersView = http_request($baseUrl . '/admin/auth/users.php', null, $adminJar);
    e2e_true(
        $dashAdminView['status'] === 200
            && str_contains($dashAdminView['body'], 'Retensi &amp; Pelanggan Loyal')
            && str_contains($dashAdminView['body'], 'export_csv.php?mode=customers')
            && $ordersPhoneSearch['status'] === 200
            && str_contains($ordersPhoneSearch['body'], 'Rekap Pelanggan CSV')
            && str_contains($ordersPhoneSearch['body'], 'unik')
            && str_contains($ordersPhoneSearch['body'], '#' . $createdOrderId)
            && $custCsvAdmin['status'] === 200
            && str_contains(strtolower($custCsvAdmin['headers']), 'text/csv')
            && str_contains($custCsvAdmin['body'], 'Nama Pelanggan')
            && str_contains($custCsvAdmin['body'], 'Pelanggan E2E')
            && $usersView['status'] === 200
            && str_contains($usersView['body'], 'title="3–50 karakter:'),
        'dashboard renders retention summary, pesanan matches normalized phone search and renders customer strip/CSV, and users.php emits username validation title'
    );

    // Overdue pending alert on dashboard & pesanan, oldest-first sort on pesanan & export CSV, store-scoped rasa chips, and checkout receipt.js
    $overdueOrderTs1 = date('Y-m-d H:i:s', time() - 35 * 60);
    $overdueOrderTs2 = date('Y-m-d H:i:s', time() - 20 * 60);
    $insOverdue = $db->prepare(
        "INSERT INTO pesanan (id_toko, nama_pemesan, no_telepon, total, status, tanggal_pesanan) VALUES (?, ?, '081277778888', 15000, 'baru', ?)"
    );
    $overdueName1 = 'Antrean Lama ' . $suffix . ' A';
    $overdueName2 = 'Antrean Lama ' . $suffix . ' B';
    $insOverdue->bind_param('iss', $storeId, $overdueName1, $overdueOrderTs1);
    $insOverdue->execute();
    $overdueId1 = (int) $db->insert_id;
    $insOverdue->bind_param('iss', $storeId, $overdueName2, $overdueOrderTs2);
    $insOverdue->execute();
    $overdueId2 = (int) $db->insert_id;
    try {
        $dashOverdueRes = http_request($baseUrl . '/admin/dashboard.php', null, $adminJar);
        $ordersOldestRes = http_request(
            $baseUrl . '/admin/pesanan/pesanan.php?' . http_build_query(['status' => 'baru', 'sort' => 'oldest', 'q' => 'Antrean Lama ' . $suffix]),
            null,
            $adminJar
        );
        $csvOldestRes = http_request(
            $baseUrl . '/admin/pesanan/export_csv.php?' . http_build_query(['status' => 'baru', 'sort' => 'oldest', 'q' => 'Antrean Lama ' . $suffix]),
            null,
            $adminJar
        );
        $pos1 = strpos($ordersOldestRes['body'], '#' . $overdueId1);
        $pos2 = strpos($ordersOldestRes['body'], '#' . $overdueId2);
        $csvPos1 = strpos($csvOldestRes['body'], '#' . $overdueId1);
        $csvPos2 = strpos($csvOldestRes['body'], '#' . $overdueId2);
        $emptyStoreMenuRes = http_request($baseUrl . '/public/page_menu.php?id_toko=' . $emptyStoreId, null, $anonJar);
        $checkoutAssetRes = http_request(
            $baseUrl . '/public/checkout.php?id_toko=' . $storeId . '&cart=' . rawurlencode($cartPayload),
            null,
            $anonJar
        );
        e2e_true(
            $dashOverdueRes['status'] === 200
                && str_contains($dashOverdueRes['body'], 'menunggu ≥ 15 mnt')
                && str_contains($dashOverdueRes['body'], 'status=baru&amp;sort=oldest'),
            'dashboard.php surfaces overdue pending orders pill linking to oldest-first queue'
        );
        e2e_true(
            $ordersOldestRes['status'] === 200
                && str_contains($ordersOldestRes['body'], 'menunggu ≥ 15 mnt')
                && str_contains($ordersOldestRes['body'], 'is-active-preset')
                && str_contains($ordersOldestRes['body'], 'Hapus filter antrean menunggu')
                && $pos1 !== false && $pos2 !== false && $pos1 < $pos2,
            'pesanan.php surfaces toggleable overdue pending pill and orders FIFO with sort=oldest'
        );
        e2e_true(
            $csvOldestRes['status'] === 200
                && $csvPos1 !== false && $csvPos2 !== false && $csvPos1 < $csvPos2,
            'export_csv.php respects sort=oldest order'
        );
        e2e_true(
            $emptyStoreMenuRes['status'] === 200
                && !str_contains($emptyStoreMenuRes['body'], 'data-rasa="pedas"'),
            'page_menu.php hides unused rasa chips when store has no matching menus'
        );
        e2e_true(
            $checkoutAssetRes['status'] === 200
                && str_contains($checkoutAssetRes['body'], 'receipt.js?v=' . asset_version()),
            'checkout.php loads receipt.js with current asset_version'
        );

        // Order AOV, cancellation metrics/reasons, Menu Tersedia chip, admin search maxlength, and extended focus-visible CSS
        $cancelSummaryOrderId = 0;
        try {
            $insCancelSummary = $db->prepare(
                "INSERT INTO pesanan (id_toko, nama_pemesan, no_telepon, total, status, alasan_batal, tanggal_pesanan) VALUES (?, ?, '081266665555', 27000, 'dibatalkan', 'Stok menu habis', ?)"
            );
            $cancelSummaryName = 'Batal Metrik ' . $suffix;
            $insCancelSummary->bind_param('iss', $storeId, $cancelSummaryName, $overdueOrderTs1);
            $insCancelSummary->execute();
            $cancelSummaryOrderId = (int) $db->insert_id;

            $ordersAovRes = http_request(
                $baseUrl . '/admin/pesanan/pesanan.php?' . http_build_query(['toko' => $storeId]),
                null,
                $adminJar
            );
            $ordersCancelledRes = http_request(
                $baseUrl . '/admin/pesanan/pesanan.php?' . http_build_query(['status' => 'dibatalkan', 'q' => $cancelSummaryName]),
                null,
                $adminJar
            );
            $ordersReasonPillRes = http_request(
                $baseUrl . '/admin/pesanan/pesanan.php?' . http_build_query(['toko' => $storeId, 'status' => 'dibatalkan', 'q' => 'Stok menu habis']),
                null,
                $adminJar
            );
            $kategoriPageRes = http_request($baseUrl . '/admin/kategori/kategori.php', null, $adminJar);
            $kategoriCsvRes = http_request($baseUrl . '/admin/kategori/kategori.php?export=csv', null, $adminJar);
            $receiptLiveRes = $createdOrderId > 0
                ? http_request($baseUrl . '/public/order_success.php?' . http_build_query(['id' => $createdOrderId, 'toko' => $storeId]), null, $customerJar)
                : null;
            $formCssRes = http_request($baseUrl . '/public/assets/css/form.css?v=' . asset_version(), null, $customerJar);

            e2e_true(
                $ordersAovRes['status'] === 200
                    && str_contains($ordersAovRes['body'], 'rata-rata Rp')
                    && str_contains($ordersAovRes['body'], 'batal)')
                    && str_contains($ordersAovRes['body'], 'Alasan batal terbanyak:')
                    && str_contains($ordersAovRes['body'], 'Stok menu habis')
                    && str_contains($ordersAovRes['body'], 'type="search" name="q" maxlength="100"')
                    && $ordersCancelledRes['status'] === 200
                    && str_contains($ordersCancelledRes['body'], 'Nilai Dibatalkan')
                    && str_contains($ordersCancelledRes['body'], 'Rp 27.000')
                    && $ordersReasonPillRes['status'] === 200
                    && str_contains($ordersReasonPillRes['body'], 'is-active-preset')
                    && str_contains($ordersReasonPillRes['body'], $cancelSummaryName)
                    && $kategoriPageRes['status'] === 200
                    && str_contains($kategoriPageRes['body'], 'Rekap Kategori CSV')
                    && str_contains($kategoriPageRes['body'], 'Terjual &amp; Omzet')
                    && str_contains($kategoriPageRes['body'], 'sort=terlaris')
                    && $kategoriCsvRes['status'] === 200
                    && str_starts_with($kategoriCsvRes['body'], "\xEF\xBB\xBF")
                    && str_contains($kategoriCsvRes['body'], '"ID Kategori","Kategori Makanan","Total Menu","Menu Tersedia","Terjual (Porsi)","Total Penjualan (Rp)"')
                    && ($receiptLiveRes === null || ($receiptLiveRes['status'] === 200 && !str_contains($receiptLiveRes['body'], 'id="receiptAutoRefreshBar"')))
                    && str_contains($homeSeoRes['body'], 'id="chip-tersedia"')
                    && str_contains($adminMenuView['body'], 'type="search" name="q" maxlength="100"')
                    && str_contains($adminTokoView['body'], 'type="search" name="q" maxlength="100"')
                    && str_contains($adminReviewView['body'], 'type="search" name="q" maxlength="100"')
                    && str_contains($usersView['body'], 'type="search" name="q" maxlength="100"')
                    && $formCssRes['status'] === 200
                    && str_contains($formCssRes['body'], '.admin-brand:focus-visible')
                    && str_contains($formCssRes['body'], '.admin-nav .nav-link:focus-visible')
                    && str_contains($formCssRes['body'], '.modal-content .btn-close:focus-visible')
                    && str_contains($formCssRes['body'], '.checkbox-card input:focus-visible')
                    && str_contains($formCssRes['body'], '.review-dist-item:focus-visible')
                    && str_contains($formCssRes['body'], '.form-control:focus-visible')
                    && str_contains($styleCssRes['body'], '.status-badge-dikirim')
                    && str_contains($styleCssRes['body'], '.review-write-link:focus-visible')
                    && str_contains($styleCssRes['body'], '.quick-order-input:focus-visible')
                    && str_contains($loginCssRes['body'], '.form-control-kustom:focus-visible')
                    && str_contains($loginCssRes['body'], '.password-toggle-btn:focus-visible'),
                'pesanan renders AOV/cancel pills, kategori exports CSV, receipt hides auto-refresh when terminal, and CSS defines extended focus-visible rings'
            );
        } finally {
            if ($cancelSummaryOrderId > 0) {
                $delCancelSummary = $db->prepare('DELETE FROM pesanan WHERE id_pesanan = ?');
                $delCancelSummary->bind_param('i', $cancelSummaryOrderId);
                $delCancelSummary->execute();
            }
        }
    } finally {
        $delOverdue = $db->prepare('DELETE FROM pesanan WHERE id_pesanan IN (?, ?)');
        $delOverdue->bind_param('ii', $overdueId1, $overdueId2);
        $delOverdue->execute();
    }

    // cek_pesanan.php prunes stale session order IDs when an order no longer exists
    if ($createdOrderId > 0) {
        $delStaleOrder = $db->prepare('DELETE FROM pesanan WHERE id_pesanan = ?');
        $delStaleOrder->bind_param('i', $createdOrderId);
        $delStaleOrder->execute();
        $createdOrderId = 0;

        $prunedTrack = http_request($baseUrl . '/public/cek_pesanan.php', null, $customerJar);
        $prunedHome = http_request($baseUrl . '/public/index.php', null, $customerJar);
        e2e_true(
            $prunedTrack['status'] === 200
                && !str_contains($prunedTrack['body'], 'session-orders-box')
                && $prunedHome['status'] === 200
                && !str_contains($prunedHome['body'], 'class="nav-order-badge"'),
            'cek_pesanan.php prunes deleted order IDs from session recent_orders'
        );
    }

    echo "All HTTP E2E checks passed.\n";
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    $exitCode = 1;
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
        $restoreStore = $db->prepare('UPDATE toko SET jam_buka = ?, jam_tutup = ?, is_paused = ?, catatan_toko = ? WHERE id_toko = ?');
        $restoreStore->bind_param(
            'ssisi',
            $origStoreState['jam_buka'],
            $origStoreState['jam_tutup'],
            $origStoreState['is_paused'],
            $origStoreState['catatan_toko'],
            $testedStoreId
        );
        $restoreStore->execute();
    }
    if ($createdOrderId > 0) {
        $delOrder = $db->prepare('DELETE FROM pesanan WHERE id_pesanan = ?');
        $delOrder->bind_param('i', $createdOrderId);
        $delOrder->execute();
    }
    if ($createdMenuId > 0) {
        $selDupPhoto = $db->prepare('SELECT foto_menu FROM menu WHERE id_menu = ?');
        $selDupPhoto->bind_param('i', $createdMenuId);
        $selDupPhoto->execute();
        $dupPhotoRow = $selDupPhoto->get_result()->fetch_assoc();
        $delMenu = $db->prepare('DELETE FROM menu WHERE id_menu = ?');
        $delMenu->bind_param('i', $createdMenuId);
        $delMenu->execute();
        if (!empty($dupPhotoRow['foto_menu'])) {
            remove_local_upload(__DIR__ . '/../public/assets/images/makanan', (string) $dupPhotoRow['foto_menu']);
        }
    }
    foreach ($createdReviewIds as $rid) {
        if ($rid > 0) {
            $delRev = $db->prepare('DELETE FROM review WHERE id_review = ?');
            $delRev->bind_param('i', $rid);
            $delRev->execute();
        }
    }
    if ($createdReviewIds && $testedStoreId > 0) {
        sync_store_rating($db, $testedStoreId);
    }
    foreach ([$emptyOwnerUserId, $ownerUserId, $adminUserId] as $uid) {
        if ($uid > 0) {
            $delUser = $db->prepare('DELETE FROM users WHERE id_user = ?');
            $delUser->bind_param('i', $uid);
            $delUser->execute();
        }
    }
    if ($emptyStoreId > 0) {
        $delEmptyStore = $db->prepare('DELETE FROM toko WHERE id_toko = ?');
        $delEmptyStore->bind_param('i', $emptyStoreId);
        $delEmptyStore->execute();
    }
    $db->close();
    $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    clear_rate_limit('order_submit');

    foreach (glob($tmpDir . '/*') ?: [] as $file) {
        @unlink($file);
    }
    @rmdir($tmpDir);
}

exit($exitCode);
