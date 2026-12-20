<?php

date_default_timezone_set('Asia/Jakarta');

function app_base_url(): string
{
    $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';

    return str_starts_with($scriptName, '/tubes/') ? '/tubes' : '';
}

function start_secure_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return;
    }

    session_set_cookie_params([
        'httponly' => true,
        'secure' => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'samesite' => 'Lax',
        'path' => '/',
    ]);
    session_start();
}

function app_url(string $path = ''): string
{
    return app_base_url() . '/' . ltrim($path, '/');
}

/**
 * Returns the shared cache-busting query token for public CSS and JS assets.
 */
function asset_version(): string
{
    return '20261220a';
}

function e(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
}

function asset_url(string $path, string $directory): string
{
    if (preg_match('/^https?:\\/\\//i', $path)) {
        return $path;
    }

    return app_url('public/assets/images/' . trim($directory, '/') . '/' . rawurlencode($path));
}

function public_asset_url(?string $path, string $directory): string
{
    $val = trim((string) $path);
    if ($val === '') {
        return '';
    }
    if (preg_match('/^https?:\/\//i', $val)) {
        return $val;
    }

    return 'assets/images/' . trim($directory, '/') . '/' . rawurlencode($val);
}

/**
 * Renders a small logo thumbnail with a FontAwesome fallback icon for storefront badges.
 */
function public_badge_icon_html(?string $logo, string $fallbackIcon): string
{
    $src = public_asset_url($logo, 'logo');
    if ($src === '') {
        return '<i class="fas ' . e($fallbackIcon) . '" style="font-size:11px" aria-hidden="true"></i>';
    }

    return '<img src="' . e($src) . '" alt="" loading="lazy"'
        . ' onerror="this.hidden=true;const fb=this.nextElementSibling;if(fb)fb.hidden=false">'
        . '<i class="fas ' . e($fallbackIcon) . '" style="font-size:11px" hidden aria-hidden="true"></i>';
}

function is_store_open(?string $jamBuka, ?string $jamTutup, ?string $nowHm = null, bool $isPaused = false): ?bool
{
    if ($isPaused) {
        return false;
    }
    if (!$jamBuka || !$jamTutup) {
        return null;
    }

    $buka = substr($jamBuka, 0, 5);
    $tutup = substr($jamTutup, 0, 5);
    $now = $nowHm !== null ? substr($nowHm, 0, 5) : date('H:i');

    if ($buka === $tutup) {
        return true;
    }
    if ($tutup < $buka) {
        return $now >= $buka || $now <= $tutup;
    }

    return $now >= $buka && $now <= $tutup;
}

/**
 * Formats store opening/closing hours cleanly, showing 24-hour label when open and close times match.
 */
function format_operating_hours(?string $jamBuka, ?string $jamTutup, bool $withTz = false): string
{
    $buka = $jamBuka ? substr(trim($jamBuka), 0, 5) : '';
    $tutup = $jamTutup ? substr(trim($jamTutup), 0, 5) : '';
    if ($buka === '' || $tutup === '') {
        return '';
    }

    $tz = $withTz ? ' WIB' : '';
    if ($buka === $tutup) {
        return $withTz ? "Buka 24 Jam ({$buka} WIB)" : 'Buka 24 Jam';
    }

    return "{$buka} – {$tutup}{$tz}";
}

/**
 * Returns a human-readable closed/paused reason when a store cannot accept orders, or null when open.
 */
function store_closed_reason(?string $jamBuka, ?string $jamTutup, bool $isPaused = false, ?string $nowHm = null): ?string
{
    if ($isPaused) {
        return 'Toko sedang tutup sementara oleh pemilik dan belum menerima pesanan baru.';
    }

    if (is_store_open($jamBuka, $jamTutup, $nowHm, false) === false) {
        $buka = substr((string) $jamBuka, 0, 5);
        $tutup = substr((string) $jamTutup, 0, 5);
        return "Toko sedang tutup saat ini. Buka kembali pukul {$buka} WIB (jam operasional {$buka} – {$tutup} WIB).";
    }

    return null;
}

/**
 * Returns admin badge label and CSS class for a store's operational status.
 */
function store_operational_badge(?string $jamBuka, ?string $jamTutup, bool $isPaused = false, ?string $nowHm = null): array
{
    if ($isPaused) {
        return ['label' => 'Tutup Sementara', 'class' => 'order-status-dibatalkan'];
    }
    if (is_store_open($jamBuka, $jamTutup, $nowHm, false) === false) {
        return ['label' => 'Aktif (di luar jam)', 'class' => 'order-status-baru'];
    }

    return ['label' => 'Aktif', 'class' => 'order-status-selesai'];
}

function current_user_role(): string
{
    return ($_SESSION['role'] ?? '') === 'toko' ? 'toko' : 'admin';
}

function current_user_store_id(): ?int
{
    if (current_user_role() !== 'toko') {
        return null;
    }

    $storeId = (int) ($_SESSION['id_toko'] ?? 0);
    return $storeId > 0 ? $storeId : null;
}

function is_super_admin(): bool
{
    return current_user_role() === 'admin';
}

function can_access_store(int $storeId): bool
{
    $scopeId = current_user_store_id();
    return $scopeId === null || ($storeId > 0 && $scopeId === $storeId);
}

/**
 * Counts orders stored in the current customer session for storefront navigation badges.
 */
function session_recent_order_count(): int
{
    $orders = $_SESSION['recent_orders'] ?? null;
    return is_array($orders) ? count($orders) : 0;
}

/**
 * Returns customer-facing Indonesian labels for order status keys.
 */
function order_status_labels(): array
{
    return [
        'baru' => 'Menunggu Konfirmasi',
        'diproses' => 'Sedang Diproses',
        'dikirim' => 'Dalam Pengiriman',
        'selesai' => 'Selesai',
        'dibatalkan' => 'Dibatalkan',
    ];
}

/**
 * Returns the public storefront badge CSS class for an order status key.
 */
function public_order_status_badge(string $status): string
{
    return match ($status) {
        'diproses', 'dikirim' => 'status-badge-diproses',
        'selesai' => 'status-badge-selesai',
        'dibatalkan' => 'status-badge-dibatalkan',
        default => 'status-badge-baru',
    };
}

/**
 * Returns normalized lowercase flavor keys from the rasa table in canonical display order.
 */
function fetch_rasa_keys(mysqli $db): array
{
    $res = $db->query(
        "SELECT DISTINCT LOWER(TRIM(nama_rasa)) AS rasa_key
         FROM rasa
         WHERE TRIM(nama_rasa) <> ''"
    );
    if (!$res) {
        return [];
    }

    $keys = [];
    while ($row = $res->fetch_assoc()) {
        $key = (string) ($row['rasa_key'] ?? '');
        if ($key !== '') {
            $keys[] = $key;
        }
    }

    $priority = ['pedas' => 1, 'manis' => 2, 'asin' => 3, 'berkuah' => 4, 'asam' => 5];
    usort($keys, static function (string $a, string $b) use ($priority): int {
        $pa = $priority[$a] ?? 6;
        $pb = $priority[$b] ?? 6;
        return $pa !== $pb ? ($pa <=> $pb) : strcmp($a, $b);
    });

    return $keys;
}

/**
 * Authorizes and remembers a customer-verified order in the current session (capped at 20).
 */
function remember_session_order(int $orderId, int $storeId): void
{
    if ($orderId < 1 || $storeId < 1) {
        return;
    }

    $recentOrders = is_array($_SESSION['recent_orders'] ?? null) ? $_SESSION['recent_orders'] : [];
    unset($recentOrders[$orderId]);
    $recentOrders[$orderId] = $storeId;
    if (count($recentOrders) > 20) {
        $recentOrders = array_slice($recentOrders, -20, null, true);
    }
    $_SESSION['recent_orders'] = $recentOrders;
}

/**
 * Ensures an authenticated user session exists and matches one of allowedRoles.
 */
function require_admin(array $allowedRoles = ['admin', 'toko']): void
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        start_secure_session();
    }

    $userId = (int) ($_SESSION['id_user'] ?? 0);
    if (empty($_SESSION['login']) || $userId < 1) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            http_response_code(403);
            exit('Silakan login terlebih dahulu.');
        }
        header('Location: ' . app_url('admin/auth/login.php'));
        exit;
    }

    global $koneksi;
    if (!($koneksi instanceof mysqli)) {
        require __DIR__ . '/database.php';
    }

    $stmt = $koneksi->prepare('SELECT role, id_toko, is_active FROM users WHERE id_user = ? LIMIT 1');
    $stmt->bind_param('i', $userId);
    $stmt->execute();
    $freshUser = $stmt->get_result()->fetch_assoc();

    if (!$freshUser || (int) ($freshUser['is_active'] ?? 0) !== 1) {
        $_SESSION = [];
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            http_response_code(403);
            exit('Akun tidak aktif.');
        }
        header('Location: ' . app_url('admin/auth/login.php?error=inactive'));
        exit;
    }

    $role = ($freshUser['role'] ?? 'admin') === 'toko' ? 'toko' : 'admin';
    $storeId = !empty($freshUser['id_toko']) ? (int) $freshUser['id_toko'] : null;
    $_SESSION['role'] = $role;
    $_SESSION['id_toko'] = $storeId;

    if ($role === 'toko' && $storeId === null) {
        $_SESSION = [];
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            http_response_code(403);
            exit('Akun toko belum terhubung ke toko aktif.');
        }
        header('Location: ' . app_url('admin/auth/login.php?error=inactive'));
        exit;
    }

    if (!in_array($role, $allowedRoles, true)) {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            http_response_code(403);
            exit('Akses ditolak.');
        }
        header('Location: ' . app_url('admin/dashboard.php?error=forbidden'));
        exit;
    }
}