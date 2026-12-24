<?php

require_once __DIR__ . '/app.php';

function csrf_token(): string
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        start_secure_session();
    }

    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }

    return $_SESSION['csrf_token'];
}

function csrf_field(): string
{
    return '<input type="hidden" name="csrf_token" value="' .
        htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

function verify_csrf(): void
{
    if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
        http_response_code(405);
        exit('Method tidak diizinkan.');
    }

    $token = $_POST['csrf_token'] ?? '';
    if (!is_string($token) || !hash_equals(csrf_token(), $token)) {
        http_response_code(403);
        exit('Permintaan tidak valid. Silakan muat ulang halaman.');
    }
}

function post_text(string $key, int $maxLength = 255, bool $required = true): string
{
    $value = trim((string) ($_POST[$key] ?? ''));
    if ($required && $value === '') {
        throw new InvalidArgumentException('Data wajib belum diisi.');
    }
    if (mb_strlen($value) > $maxLength) {
        throw new InvalidArgumentException('Data terlalu panjang.');
    }

    return $value;
}

function post_int(string $key, int $min = 1, ?int $max = null): int
{
    $value = filter_input(INPUT_POST, $key, FILTER_VALIDATE_INT);
    if ($value === false || $value === null || $value < $min || ($max !== null && $value > $max)) {
        throw new InvalidArgumentException('Nilai angka tidak valid.');
    }

    return $value;
}

function upload_image(array $file, string $directory, int $maxBytes = 2097152): string
{
    if (($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
        throw new InvalidArgumentException('Upload gambar gagal.');
    }
    if (($file['size'] ?? 0) > $maxBytes) {
        throw new InvalidArgumentException('Ukuran gambar maksimal 2 MB.');
    }

    $tmp = $file['tmp_name'] ?? '';
    if (!is_string($tmp) || $tmp === '' || !is_uploaded_file($tmp)) {
        throw new InvalidArgumentException('Upload gambar tidak valid.');
    }

    $mime = (new finfo(FILEINFO_MIME_TYPE))->file($tmp);
    $extensions = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    if (!is_string($mime) || !isset($extensions[$mime]) || @getimagesize($tmp) === false) {
        throw new InvalidArgumentException('Format gambar tidak didukung.');
    }

    $directory = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
    if (!is_dir($directory) && !mkdir($directory, 0755, true)) {
        throw new RuntimeException('Folder upload tidak tersedia.');
    }

    $filename = bin2hex(random_bytes(16)) . '.' . $extensions[$mime];
    if (!move_uploaded_file($tmp, $directory . $filename)) {
        throw new RuntimeException('Gambar gagal disimpan.');
    }

    return $filename;
}

/**
 * Uploads an optional image field when a file was provided; returns null when omitted.
 */
function optional_upload_image(string $field, string $directory, int $maxBytes = 2097152): ?string
{
    $file = $_FILES[$field] ?? null;
    if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
        return null;
    }

    return upload_image($file, $directory, $maxBytes);
}

function remove_local_upload(string $directory, ?string $filename): void
{
    if (!$filename || preg_match('/^https?:\/\//i', $filename)) {
        return;
    }

    $filename = basename($filename);
    $path = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $filename;
    if (is_file($path)) {
        unlink($path);
    }
}

function admin_error(Throwable $error, string $fallback): void
{
    error_log($error->getMessage());
    http_response_code(400);
    exit($fallback);
}

function validate_price(int $price): int
{
    if ($price < 100 || $price > 10000000) {
        throw new InvalidArgumentException('Harga harus antara Rp100 dan Rp10.000.000.');
    }
    return $price;
}

function validate_halal(string $status): string
{
    $allowed = ['tersertifikasi', 'belum tersertifikasi', 'non halal'];
    if (!in_array($status, $allowed, true)) {
        throw new InvalidArgumentException('Status halal tidak valid.');
    }
    return $status;
}

function validate_time(string $time): string
{
    if (!preg_match('/^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/', $time)) {
        throw new InvalidArgumentException('Jam operasional tidak valid.');
    }
    return substr($time, 0, 5);
}

function validate_phone(string $phone): string
{
    if (!preg_match('/^[0-9+() -]{6,30}$/', $phone) || strlen(normalize_phone_digits($phone)) < 6) {
        throw new InvalidArgumentException('Nomor telepon tidak valid.');
    }
    return $phone;
}

/**
 * Returns HTML pattern and title attributes enforcing at least 6 digits on tel inputs.
 */
function phone_input_attrs(): string
{
    return 'pattern="[+\(\) \-]*\d(?:[+\(\) \-]*\d){5,}[0-9+\(\) \-]*" '
        . 'title="Masukkan nomor telepon minimal 6 digit angka (contoh: 081234567890)"';
}

/**
 * Validates password length rules (8-72 bytes) and returns 'length' or null.
 */
function validate_password_rules(string $password): ?string
{
    if (mb_strlen($password, 'UTF-8') < 8 || strlen($password) > 72) {
        return 'length';
    }

    return null;
}

/**
 * Validates admin password change rules and returns an error key or null when valid.
 */
function validate_password_change(
    string $currentPassword,
    string $newPassword,
    string $confirmPassword,
    string $storedHash
): ?string {
    if ($currentPassword === '' || !password_verify($currentPassword, $storedHash)) {
        return 'current';
    }
    if (validate_password_rules($newPassword) !== null) {
        return 'length';
    }
    if (!hash_equals($newPassword, $confirmPassword)) {
        return 'mismatch';
    }
    if (hash_equals($currentPassword, $newPassword)) {
        return 'same';
    }

    return null;
}

/**
 * Validates new admin or store-owner account creation inputs and returns an error key or null.
 */
function validate_new_user_input(string $username, string $password, string $role, ?int $storeId): ?string
{
    if (!preg_match('/^[A-Za-z0-9_.-]{3,50}$/', $username)) {
        return 'username';
    }
    if (validate_password_rules($password) !== null) {
        return 'password';
    }
    if (!in_array($role, ['admin', 'toko'], true)) {
        return 'role';
    }
    if ($role === 'toko' && ($storeId === null || $storeId < 1)) {
        return 'toko';
    }

    return null;
}

function rate_limit_path(string $bucket, ?string $dir = null): string
{
    // shortcut: rate limit state stored in local temp files per REMOTE_ADDR, move to Redis/DB table when multi-node
    $baseDir = $dir ?? (rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'streetfood_rate_limits');
    if (!is_dir($baseDir)) {
        @mkdir($baseDir, 0700, true);
    }

    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? 'cli'));
    $key = hash('sha256', $bucket . '|' . ($ip !== '' ? $ip : 'unknown'));
    return rtrim($baseDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . $key . '.json';
}

function rate_limit_entry_active(?array $entry, int $now, int $windowSeconds): bool
{
    return is_array($entry) && ($now - (int) ($entry['start'] ?? 0)) <= $windowSeconds;
}

function rate_limit_increment(?array $entry, int $now, int $windowSeconds): array
{
    if (!rate_limit_entry_active($entry, $now, $windowSeconds)) {
        $entry = ['count' => 0, 'start' => $now];
    }
    $entry['count'] = (int) ($entry['count'] ?? 0) + 1;
    return $entry;
}

/**
 * Checks whether an IP-scoped rate-limit bucket has reached maxAttempts within windowSeconds.
 */
function is_rate_limited(string $bucket, int $maxAttempts, int $windowSeconds, ?string $dir = null): bool
{
    $now = time();
    $path = rate_limit_path($bucket, $dir);
    if (is_file($path)) {
        $fp = @fopen($path, 'rb');
        if ($fp !== false) {
            if (flock($fp, LOCK_SH)) {
                $raw = stream_get_contents($fp);
                flock($fp, LOCK_UN);
                fclose($fp);
                $entry = is_string($raw) ? json_decode($raw, true) : null;
                return rate_limit_entry_active(is_array($entry) ? $entry : null, $now, $windowSeconds)
                    && (int) ($entry['count'] ?? 0) >= $maxAttempts;
            }
            fclose($fp);
        }
    }

    if (session_status() === PHP_SESSION_ACTIVE) {
        $entry = $_SESSION['rate_limits'][$bucket] ?? null;
        return rate_limit_entry_active(is_array($entry) ? $entry : null, $now, $windowSeconds)
            && (int) ($entry['count'] ?? 0) >= $maxAttempts;
    }

    return false;
}

/**
 * Records an attempt in an IP-scoped rate-limit bucket using flock synchronization.
 */
function record_rate_attempt(string $bucket, int $windowSeconds, ?string $dir = null): void
{
    $now = time();
    $path = rate_limit_path($bucket, $dir);
    $fp = @fopen($path, 'c+b');
    if ($fp !== false && flock($fp, LOCK_EX)) {
        $raw = stream_get_contents($fp);
        $entry = is_string($raw) ? json_decode($raw, true) : null;
        $updated = rate_limit_increment(is_array($entry) ? $entry : null, $now, $windowSeconds);
        rewind($fp);
        ftruncate($fp, 0);
        fwrite($fp, json_encode($updated));
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);
        return;
    }
    if ($fp !== false) {
        fclose($fp);
    }

    if (session_status() !== PHP_SESSION_ACTIVE) {
        start_secure_session();
    }
    $entry = $_SESSION['rate_limits'][$bucket] ?? null;
    $_SESSION['rate_limits'][$bucket] = rate_limit_increment(is_array($entry) ? $entry : null, $now, $windowSeconds);
}

/**
 * Clears an IP-scoped rate-limit bucket after a successful action.
 */
function clear_rate_limit(string $bucket, ?string $dir = null): void
{
    $path = rate_limit_path($bucket, $dir);
    if (is_file($path)) {
        @unlink($path);
    }
    if (session_status() === PHP_SESSION_ACTIVE) {
        unset($_SESSION['rate_limits'][$bucket]);
    }
}

/**
 * Parses positive unique integer IDs from a POST array input.
 */
function post_int_list(string $key): array
{
    $raw = $_POST[$key] ?? [];
    if (!is_array($raw)) {
        return [];
    }

    $ids = array_filter(array_map('intval', $raw), static fn(int $id): bool => $id > 0);
    return array_values(array_unique($ids));
}

/**
 * Decodes and validates a JSON cart payload into [menuId => qty].
 */
function parse_cart_payload(string $rawCart): array
{
    try {
        $cart = json_decode($rawCart, true, 16, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        throw new InvalidArgumentException('Keranjang tidak valid.');
    }

    if (!is_array($cart) || $cart === [] || count($cart) > 50) {
        throw new InvalidArgumentException('Keranjang tidak valid.');
    }

    $normalized = [];
    foreach ($cart as $id => $item) {
        $menuId = filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $qty = is_array($item)
            ? filter_var($item['qty'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 99]])
            : false;
        if ($menuId === false || $qty === false) {
            throw new InvalidArgumentException('Isi keranjang tidak valid.');
        }
        // Merge duplicate key representations (e.g. "01" and "1") safely within qty limit
        $combinedQty = ($normalized[$menuId] ?? 0) + $qty;
        if ($combinedQty > 99) {
            throw new InvalidArgumentException('Isi keranjang tidak valid.');
        }
        $normalized[$menuId] = $combinedQty;
    }

    return $normalized;
}

/**
 * Verifies all positive integer IDs exist in an allowlisted lookup table.
 */
function assert_existing_ids(mysqli $db, string $table, string $column, array $ids, string $label): void
{
    $allowed = [
        'mitra' => 'id_mitra',
        'bayar' => 'id_metode',
        'rasa' => 'id_rasa',
        'kategori' => 'id_kategori',
        'toko' => 'id_toko',
    ];
    if (($allowed[$table] ?? null) !== $column) {
        throw new InvalidArgumentException('Tabel referensi tidak valid.');
    }
    if ($ids === []) {
        return;
    }

    $uniqueIds = array_values(array_unique(array_map('intval', $ids)));
    $placeholders = implode(',', array_fill(0, count($uniqueIds), '?'));
    $stmt = $db->prepare("SELECT COUNT(DISTINCT `$column`) AS cnt FROM `$table` WHERE `$column` IN ($placeholders)");
    $stmt->bind_param(str_repeat('i', count($uniqueIds)), ...$uniqueIds);
    $stmt->execute();
    $cnt = (int) ($stmt->get_result()->fetch_assoc()['cnt'] ?? 0);
    if ($cnt !== count($uniqueIds)) {
        throw new InvalidArgumentException($label . ' tidak ditemukan.');
    }
}

/**
 * Checks case-insensitively whether a master-table display name already exists.
 */
function has_duplicate_master_name(mysqli $db, string $table, string $name, ?int $excludeId = null): bool
{
    $allowed = [
        'kategori' => ['id_kategori', 'kategori_makanan'],
        'bayar' => ['id_metode', 'metode_pembayaran'],
        'mitra' => ['id_mitra', 'nama_mitra'],
    ];
    if (!isset($allowed[$table])) {
        throw new InvalidArgumentException('Tabel master tidak valid.');
    }

    [$idCol, $nameCol] = $allowed[$table];
    $sql = "SELECT 1 FROM `$table` WHERE LOWER(TRIM(`$nameCol`)) = LOWER(TRIM(?))";
    if ($excludeId !== null && $excludeId > 0) {
        $sql .= " AND `$idCol` <> ?";
    }
    $stmt = $db->prepare($sql . ' LIMIT 1');
    if ($excludeId !== null && $excludeId > 0) {
        $stmt->bind_param('si', $name, $excludeId);
    } else {
        $stmt->bind_param('s', $name);
    }
    $stmt->execute();

    return $stmt->get_result()->num_rows > 0;
}

/**
 * Replaces or inserts many-to-many integer relation rows for an allowlisted junction table.
 */
function sync_relation_ids(
    mysqli $db,
    string $junctionTable,
    string $ownerCol,
    string $relCol,
    int $ownerId,
    array $relIds,
    bool $replace = false
): void {
    $allowed = [
        'toko_mitra' => ['id_toko', 'id_mitra'],
        'metode_toko' => ['id_toko', 'id_metode'],
        'menu_rasa' => ['id_menu', 'id_rasa'],
    ];
    if (($allowed[$junctionTable] ?? null) !== [$ownerCol, $relCol]) {
        throw new InvalidArgumentException('Tabel relasi tidak valid.');
    }

    if ($replace) {
        $del = $db->prepare("DELETE FROM `$junctionTable` WHERE `$ownerCol` = ?");
        $del->bind_param('i', $ownerId);
        $del->execute();
    }
    if ($relIds === []) {
        return;
    }

    $ins = $db->prepare("INSERT INTO `$junctionTable` (`$ownerCol`, `$relCol`) VALUES (?, ?)");
    foreach ($relIds as $relId) {
        $ins->bind_param('ii', $ownerId, $relId);
        $ins->execute();
    }
}

/**
 * Validates a YYYY-MM-DD date string and returns it, or '' when empty/invalid.
 */
function validate_date_ymd(string $value): string
{
    $value = trim($value);
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $value, $m)) {
        return '';
    }

    return checkdate((int) $m[2], (int) $m[3], (int) $m[1]) ? $value : '';
}

/**
 * Neutralizes spreadsheet formula injection in CSV cells.
 */
function csv_safe_cell(mixed $value): string
{
    $text = preg_replace("/\r\n|\r|\n/", ' ', (string) $value) ?? '';
    if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
        return "'" . $text;
    }

    return $text;
}

/**
 * Streams a UTF-8 BOM CSV download with formula neutralization and terminates execution.
 */
function output_csv_download(string $filename, array $headers, iterable $rows): never
{
    $safeName = preg_replace('/[^A-Za-z0-9._-]/', '-', $filename) ?: 'export.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $safeName . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, $headers, ',', '"', '\\');
    foreach ($rows as $row) {
        fputcsv($out, array_map('csv_safe_cell', $row), ',', '"', '\\');
    }
    fclose($out);
    exit;
}

/**
 * Generates a 32-hex cryptographic token for lightweight courier order access.
 */
function generate_delivery_token(): string
{
    return bin2hex(random_bytes(16));
}

/**
 * Returns the single allowed next order status for a courier, or null when terminal/locked.
 */
function courier_allowed_next_status(string $currentStatus): ?string
{
    return match ($currentStatus) {
        'baru', 'diproses' => 'dikirim',
        'dikirim' => 'selesai',
        default => null,
    };
}

function normalize_phone_digits(string $phone): string
{
    return preg_replace('/\D+/', '', $phone) ?? '';
}

function phone_variants(string $digits): array
{
    if ($digits === '') {
        return [];
    }

    $variants = [$digits];
    if (str_starts_with($digits, '62') && strlen($digits) > 4) {
        $variants[] = '0' . substr($digits, 2);
    } elseif (str_starts_with($digits, '0') && strlen($digits) > 4) {
        $variants[] = '62' . substr($digits, 1);
    }

    return array_values(array_unique($variants));
}

/**
 * Returns a SQL expression stripping formatting characters from a phone column.
 */
function normalized_phone_sql(string $column = 'p.no_telepon'): string
{
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM({$column}), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
}

function phones_match(string $inputPhone, string $storedPhone): bool
{
    $inputDigits = normalize_phone_digits($inputPhone);
    $storedDigits = normalize_phone_digits($storedPhone);

    if (strlen($inputDigits) < 6 || strlen($storedDigits) < 6) {
        return false;
    }

    foreach (phone_variants($inputDigits) as $a) {
        foreach (phone_variants($storedDigits) as $b) {
            if (hash_equals($b, $a)) {
                return true;
            }
        }
    }

    return false;
}

/**
 * Normalizes a phone number into international WhatsApp digits (62...), or null when invalid.
 */
function whatsapp_phone(?string $phone): ?string
{
    $digits = normalize_phone_digits((string) $phone);
    if (strlen($digits) < 6 || strlen($digits) > 16) {
        return null;
    }
    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (str_starts_with($digits, '8')) {
        $digits = '62' . $digits;
    }

    return preg_match('/^[1-9]\d{5,15}$/', $digits) === 1 ? $digits : null;
}

/**
 * Builds a sanitized tel: URI from a phone string, or null when no dialable number exists.
 */
function tel_url(?string $phone): ?string
{
    $clean = preg_replace('/[^0-9+]/', '', (string) $phone) ?? '';
    return strlen(normalize_phone_digits($clean)) >= 6 ? 'tel:' . $clean : null;
}

/**
 * Builds a zero-cost wa.me deep-link for a recipient phone, or null when phone is invalid.
 */
function whatsapp_url(?string $phone, string $message = ''): ?string
{
    $waPhone = whatsapp_phone($phone);
    if ($waPhone === null) {
        return null;
    }

    return 'https://wa.me/' . $waPhone . ($message !== '' ? '?text=' . rawurlencode($message) : '');
}

/**
 * Builds a wa.me share link without a pre-selected recipient.
 */
function whatsapp_share_url(string $message): string
{
    return 'https://wa.me/?text=' . rawurlencode($message);
}

/**
 * Builds a Google Maps search URL for a street address or store location, or null when blank.
 */
function google_maps_search_url(?string $query): ?string
{
    $clean = trim(preg_replace('/\s+/', ' ', (string) $query) ?? '');
    if ($clean === '' || $clean === '-' || mb_strlen($clean, 'UTF-8') < 3) {
        return null;
    }

    return 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode($clean);
}

/**
 * Formats an order summary or status update message for WhatsApp deep-links.
 */
function format_order_whatsapp_message(array $order, array $details = [], bool $toStore = true): string
{
    $orderId = (int) ($order['id_pesanan'] ?? 0);
    $storeName = trim((string) ($order['nama_toko'] ?? 'Street Food Gegerkalong'));
    $customer = trim((string) ($order['nama_pemesan'] ?? 'Pelanggan'));
    $total = number_format((int) ($order['total'] ?? 0), 0, ',', '.');
    $delivery = !empty($order['nama_mitra']) ? (string) $order['nama_mitra'] : 'Ambil Langsung / Pesan di Tempat';

    $statusLabels = order_status_labels();
    $statusKey = (string) ($order['status'] ?? 'baru');
    $statusText = $statusLabels[$statusKey] ?? ucfirst($statusKey);

    if ($toStore) {
        $lines = [
            "Halo *{$storeName}*, saya ingin mengonfirmasi pesanan *#{$orderId}*:",
            "Pemesan: {$customer} (" . trim((string) ($order['no_telepon'] ?? '')) . ')',
        ];
        foreach ($details as $item) {
            $sub = number_format((int) ($item['subtotal'] ?? 0), 0, ',', '.');
            $lines[] = '- ' . trim((string) ($item['nama_menu'] ?? '')) . ' x' . (int) ($item['jumlah'] ?? 0) . " (Rp {$sub})";
        }
        $lines[] = "Total: *Rp {$total}*";
        if (!empty($order['metode_pembayaran'])) {
            $lines[] = 'Pembayaran: ' . $order['metode_pembayaran'];
        }
        $lines[] = "Pengiriman: {$delivery}";
        if (!empty($order['alamat_pengiriman'])) {
            $lines[] = 'Alamat: ' . $order['alamat_pengiriman'];
        }
        if (!empty($order['catatan'])) {
            $lines[] = 'Catatan: ' . $order['catatan'];
        }

        return implode("\n", $lines);
    }

    $lines = [
        "Halo *{$customer}*, berikut pembaruan Pesanan *#{$orderId}* di *{$storeName}*:",
        "Status: *{$statusText}*",
    ];
    if ($statusKey === 'dibatalkan' && !empty($order['alasan_batal'])) {
        $lines[] = 'Alasan pembatalan: ' . $order['alasan_batal'];
    }
    $lines[] = "Total: Rp {$total}";
    $lines[] = "Pengiriman: {$delivery}";
    if (!empty($order['alamat_pengiriman'])) {
        $lines[] = 'Alamat: ' . $order['alamat_pengiriman'];
    }

    return implode("\n", $lines);
}

/**
 * Returns status-aware store WhatsApp CTA label and deep-link for customer order receipts/trackers.
 */
function order_store_whatsapp_cta(array $order, array $details = []): array
{
    $statusLabels = order_status_labels();
    $statusKey = (string) ($order['status'] ?? 'baru');
    $statusText = $statusLabels[$statusKey] ?? $statusKey;
    $label = $statusKey === 'baru' ? 'Konfirmasi via WhatsApp' : 'Chat Toko (WA)';
    $message = $statusKey === 'baru'
        ? format_order_whatsapp_message($order, $details, true)
        : "Halo *{$order['nama_toko']}*, saya ingin menanyakan Pesanan *#{$order['id_pesanan']}* (status: {$statusText}) atas nama {$order['nama_pemesan']}.";

    return [
        'label' => $label,
        'url' => whatsapp_url($order['telepon_toko'] ?? null, $message),
    ];
}

/**
 * Formats a WhatsApp dispatch message containing the courier confirmation link and optional delivery address.
 */
function format_courier_dispatch_whatsapp(array $order, string $courierUrl): string
{
    $oid = (int) ($order['id_pesanan'] ?? 0);
    $storeName = trim((string) ($order['nama_toko'] ?? 'Street Food Gegerkalong'));
    $customer = trim((string) ($order['nama_pemesan'] ?? 'Pelanggan'));
    $address = trim((string) ($order['alamat_pengiriman'] ?? ''));

    $msg = "Pengantaran Pesanan #{$oid} ({$storeName}) untuk {$customer}: {$courierUrl}";
    if ($address !== '') {
        $msg .= "\nAlamat: {$address}";
    }

    return $msg;
}

/**
 * Builds a sanitized menu-id => item payload for client-side reorder cart prefill.
 */
function build_reorder_items_payload(array $details): array
{
    $items = [];
    foreach ($details as $row) {
        $menuId = (int) ($row['id_menu'] ?? 0);
        $qty = (int) ($row['jumlah'] ?? 0);
        if ($menuId < 1 || $qty < 1) {
            continue;
        }
        $prevQty = (int) ($items[$menuId]['qty'] ?? 0);
        $items[$menuId] = [
            'nama' => (string) ($row['nama_menu'] ?? ''),
            'harga' => max(0, (int) ($row['harga_satuan'] ?? 0)),
            'foto' => '',
            'qty' => min(99, $prevQty + $qty),
        ];
    }

    return $items;
}

/**
 * Recalculates and persists a store's average review rating without relying on DB triggers.
 */
function sync_store_rating(mysqli $db, int $storeId): void
{
    if ($storeId < 1) {
        return;
    }

    $stmt = $db->prepare(
        'UPDATE toko SET rating = (SELECT ROUND(AVG(rating), 2) FROM review WHERE id_toko = ?) WHERE id_toko = ?'
    );
    $stmt->bind_param('ii', $storeId, $storeId);
    $stmt->execute();
}

/**
 * Loads a public order with store, payment, courier metadata and ordered line items, or null if not found/mismatched.
 */
function fetch_public_order_with_details(mysqli $db, int $orderId, ?int $expectedStoreId = null): ?array
{
    if ($orderId < 1 || ($expectedStoreId !== null && $expectedStoreId < 1)) {
        return null;
    }

    $sql = 'SELECT p.*, t.nama_toko, t.lokasi AS lokasi_toko, t.no_telepon AS telepon_toko,
                   m.nama_mitra, b.metode_pembayaran
            FROM pesanan p
            JOIN toko t ON t.id_toko = p.id_toko
            LEFT JOIN mitra m ON m.id_mitra = p.id_mitra
            LEFT JOIN bayar b ON b.id_metode = p.id_metode
            WHERE p.id_pesanan = ?';
    if ($expectedStoreId !== null) {
        $sql .= ' AND p.id_toko = ?';
    }
    $stmt = $db->prepare($sql . ' LIMIT 1');
    if ($expectedStoreId !== null) {
        $stmt->bind_param('ii', $orderId, $expectedStoreId);
    } else {
        $stmt->bind_param('i', $orderId);
    }
    $stmt->execute();
    $order = $stmt->get_result()->fetch_assoc();
    if (!$order) {
        return null;
    }

    $detailStmt = $db->prepare(
        'SELECT id_menu, nama_menu, harga_satuan, jumlah, subtotal
         FROM detail_pesanan
         WHERE id_pesanan = ?
         ORDER BY id_detail ASC'
    );
    $detailStmt->bind_param('i', $orderId);
    $detailStmt->execute();
    $details = $detailStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    return ['order' => $order, 'details' => $details];
}
