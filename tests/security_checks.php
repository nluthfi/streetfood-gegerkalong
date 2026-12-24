<?php

declare(strict_types=1);

require_once __DIR__ . '/../app/config/security.php';
require_once __DIR__ . '/../app/views/layout/alerts.php';
require_once __DIR__ . '/../admin/pesanan/_filters.php';
require_once __DIR__ . '/../admin/menu/_filters.php';

function check_true(bool $condition, string $label): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
}

function check_invalid(callable $fn, string $label): void
{
    try {
        $fn();
    } catch (InvalidArgumentException) {
        return;
    }

    fwrite(STDERR, "FAIL (expected InvalidArgumentException): {$label}\n");
    exit(1);
}

// Cart payload validation
$parsed = parse_cart_payload('{"2":{"qty":1},"10":{"qty":4}}');
check_true($parsed === [2 => 1, 10 => 4], 'parse_cart_payload valid map');

foreach (['', '{bad', '[]', '{}', '{"0":{"qty":1}}', '{"01":{"qty":1}}', '{"1":{"qty":0}}', '{"1":{"qty":100}}', '{"1":"bad"}'] as $bad) {
    check_invalid(static fn(): array => parse_cart_payload($bad), "parse_cart_payload rejects {$bad}");
}

$tooMany = [];
for ($i = 1; $i <= 51; $i++) {
    $tooMany[(string) $i] = ['qty' => 1];
}
check_invalid(
    static fn(): array => parse_cart_payload(json_encode($tooMany, JSON_THROW_ON_ERROR)),
    'parse_cart_payload rejects > 50 items'
);

// Domain validators
check_true(validate_price(100) === 100 && validate_price(10000000) === 10000000, 'validate_price bounds');
check_invalid(static fn(): int => validate_price(99), 'validate_price rejects < 100');
check_invalid(static fn(): int => validate_price(10000001), 'validate_price rejects > 10M');

check_true(validate_halal('tersertifikasi') === 'tersertifikasi', 'validate_halal valid');
check_invalid(static fn(): string => validate_halal('halal'), 'validate_halal rejects unknown');

check_true(validate_time('09:30:45') === '09:30', 'validate_time truncates seconds');
check_invalid(static fn(): string => validate_time('24:00'), 'validate_time rejects 24:00');

check_true(validate_phone('+62 812-3456-7890') === '+62 812-3456-7890', 'validate_phone valid');
check_invalid(static fn(): string => validate_phone('123'), 'validate_phone rejects short');
check_invalid(static fn(): string => validate_phone('------'), 'validate_phone rejects punctuation-only');
check_invalid(static fn(): string => validate_phone('08----'), 'validate_phone rejects < 6 digits');

// POST list normalization
$_POST['ids'] = ['3', '0', '-2', '3', '7', 'abc'];
check_true(post_int_list('ids') === [3, 7], 'post_int_list filters and deduplicates');
$_POST['ids'] = 'not-an-array';
check_true(post_int_list('ids') === [], 'post_int_list handles scalar');

// Escaping & asset helpers
check_true(e('<script>') === '&lt;script&gt;', 'e escapes HTML');
check_true(asset_url('https://cdn.example.com/a.jpg', 'makanan') === 'https://cdn.example.com/a.jpg', 'asset_url keeps remote URL');
check_true(asset_url('foto menu.jpg', 'makanan') === '/public/assets/images/makanan/foto%20menu.jpg', 'asset_url encodes local filename');
check_true(public_asset_url('', 'pict') === '', 'public_asset_url returns empty string for blank path');
check_true(public_asset_url('https://cdn.example.com/b.jpg', 'pict') === 'https://cdn.example.com/b.jpg', 'public_asset_url keeps remote URL');
check_true(public_asset_url('foto toko.jpg', 'pict') === 'assets/images/pict/foto%20toko.jpg', 'public_asset_url encodes local filename');

// Store open/close logic (regular, overnight, 24h, unknown)
check_true(is_store_open(null, '21:00:00', '12:00') === null, 'is_store_open null when missing');
check_true(is_store_open('00:00:00', '00:00:00', '14:30') === true, 'is_store_open 24h 00:00-00:00');
check_true(is_store_open('08:00:00', '08:00:00', '03:15') === true, 'is_store_open 24h 08:00-08:00');
check_true(is_store_open('08:00:00', '21:00:00', '21:00') === true, 'is_store_open inclusive closing minute');
check_true(is_store_open('08:00:00', '21:00:00', '21:01') === false, 'is_store_open closed after closing');
check_true(is_store_open('18:00:00', '02:00:00', '01:30') === true, 'is_store_open overnight open after midnight');
check_true(is_store_open('18:00:00', '02:00:00', '10:00') === false, 'is_store_open overnight closed daytime');
check_true(is_store_open('08:00:00', '21:00:00', '12:00', true) === false, 'is_store_open returns false when paused');
check_true(is_store_open(null, null, '12:00', true) === false, 'is_store_open returns false when paused even without hours');

check_true(store_closed_reason('08:00:00', '21:00:00', false, '12:00') === null, 'store_closed_reason null when open');
check_true(store_closed_reason(null, null, false, '12:00') === null, 'store_closed_reason null when hours unset and not paused');
check_true(
    str_contains((string) store_closed_reason('08:00:00', '21:00:00', true, '12:00'), 'tutup sementara'),
    'store_closed_reason reports paused status'
);
$closedHourMsg = (string) store_closed_reason('08:30:00', '21:30:00', false, '22:00');
check_true(
    str_contains($closedHourMsg, '08:30') && str_contains($closedHourMsg, '08:30 – 21:30'),
    'store_closed_reason includes next opening time and operating window'
);

// IP-scoped file-backed rate limiting survives session resets
$rlDir = sys_get_temp_dir() . '/sf_rl_test_' . bin2hex(random_bytes(4));
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
check_true(!is_rate_limited('login_test', 3, 60, $rlDir), 'rate limit initially open');
record_rate_attempt('login_test', 60, $rlDir);
record_rate_attempt('login_test', 60, $rlDir);
check_true(!is_rate_limited('login_test', 3, 60, $rlDir), 'rate limit still open below max');
record_rate_attempt('login_test', 60, $rlDir);
$_SESSION = [];
check_true(is_rate_limited('login_test', 3, 60, $rlDir), 'rate limit persists across session clear');
$_SERVER['REMOTE_ADDR'] = '203.0.113.11';
check_true(!is_rate_limited('login_test', 3, 60, $rlDir), 'rate limit isolated per client IP');
$_SERVER['REMOTE_ADDR'] = '203.0.113.10';
clear_rate_limit('login_test', $rlDir);
check_true(!is_rate_limited('login_test', 3, 60, $rlDir), 'clear_rate_limit resets bucket');
@rmdir($rlDir);

// Password change validation
$sampleHash = password_hash('oldSecret123', PASSWORD_DEFAULT);
check_true(validate_password_change('wrong', 'newSecret123', 'newSecret123', $sampleHash) === 'current', 'rejects wrong current password');
check_true(validate_password_change('oldSecret123', 'short', 'short', $sampleHash) === 'length', 'rejects short new password');
check_true(validate_password_change('oldSecret123', str_repeat('a', 73), str_repeat('a', 73), $sampleHash) === 'length', 'rejects >72 byte password');
check_true(validate_password_change('oldSecret123', 'newSecret123', 'different123', $sampleHash) === 'mismatch', 'rejects confirmation mismatch');
check_true(validate_password_change('oldSecret123', 'oldSecret123', 'oldSecret123', $sampleHash) === 'same', 'rejects reusing current password');
check_true(validate_password_change('oldSecret123', 'newSecret123', 'newSecret123', $sampleHash) === null, 'accepts valid password change');

// Role & store-scoping authorization helpers
$_SESSION['role'] = 'admin';
$_SESSION['id_toko'] = null;
check_true(is_super_admin() === true, 'admin role is super admin');
check_true(current_user_store_id() === null, 'admin role has null store scope');
check_true(can_access_store(5) === true, 'admin role accesses any store');

$_SESSION['role'] = 'toko';
$_SESSION['id_toko'] = 12;
check_true(is_super_admin() === false, 'toko role is not super admin');
check_true(current_user_store_id() === 12, 'toko role returns assigned store id');
check_true(can_access_store(12) === true, 'toko role accesses own store');
check_true(can_access_store(99) === false, 'toko role blocked from other stores');
check_true(can_access_store(0) === false, 'toko role blocked from invalid store id');
$_SESSION = [];

// New user input validation
check_true(validate_new_user_input('ab', 'password123', 'admin', null) === 'username', 'rejects short username');
check_true(validate_new_user_input('bad user!', 'password123', 'admin', null) === 'username', 'rejects invalid username chars');
check_true(validate_new_user_input('valid_user', 'short', 'admin', null) === 'password', 'rejects short user password');
check_true(validate_new_user_input('valid_user', 'password123', 'kurir', null) === 'role', 'rejects unknown role');
check_true(validate_new_user_input('owner_1', 'password123', 'toko', null) === 'toko', 'requires store id for toko role');
check_true(validate_new_user_input('owner_1', 'password123', 'toko', 3) === null, 'accepts valid toko user');
check_true(validate_new_user_input('admin_2', 'password123', 'admin', null) === null, 'accepts valid admin user');

// Password length, date validator, CSV formula neutralization, and order filters
check_true(validate_password_rules('1234567') === 'length', 'validate_password_rules rejects < 8 chars');
check_true(validate_password_rules(str_repeat('x', 73)) === 'length', 'validate_password_rules rejects > 72 bytes');
check_true(validate_password_rules('secret123') === null, 'validate_password_rules accepts valid password');

check_true(validate_date_ymd('2026-11-29') === '2026-11-29', 'validate_date_ymd accepts valid date');
check_true(validate_date_ymd('2026-02-30') === '', 'validate_date_ymd rejects impossible calendar date');
check_true(validate_date_ymd('invalid') === '', 'validate_date_ymd rejects malformed date');

check_true(csv_safe_cell('=SUM(A1:A2)') === "'=SUM(A1:A2)", 'csv_safe_cell prefixes =');
check_true(csv_safe_cell('+cmd') === "'+cmd", 'csv_safe_cell prefixes +');
check_true(csv_safe_cell('-100') === "'-100", 'csv_safe_cell prefixes -');
check_true(csv_safe_cell('@evil') === "'@evil", 'csv_safe_cell prefixes @');
check_true(csv_safe_cell("\tcell") === "'\tcell", 'csv_safe_cell prefixes tab');
check_true(csv_safe_cell("Mie\nYamin") === 'Mie Yamin', 'csv_safe_cell normalizes newlines');

$orderFilters = build_order_filters(5, ['toko' => '99', 'status' => 'dikirim', 'dari' => '2026-11-29', 'sampai' => '2026-11-01', 'q' => '#42']);
check_true($orderFilters['dari'] === '2026-11-01' && $orderFilters['sampai'] === '2026-11-29', 'build_order_filters swaps inverted dates');
check_true($orderFilters['types'] === 'isssisssssss', 'build_order_filters builds expected parameter types');
check_true(
    str_contains($orderFilters['whereSql'], 'detail_pesanan')
        && str_contains($orderFilters['whereSql'], 'p.catatan')
        && str_contains($orderFilters['whereSql'], 'p.alasan_batal'),
    'build_order_filters searches ordered menu names, customer notes, and cancel reasons'
);
check_true($orderFilters['params'][0] === 5 && $orderFilters['params'][4] === 42, 'build_order_filters keeps store scope and ignores toko override');
check_true($orderFilters['toko'] === 0 && !isset($orderFilters['activeQuery']['toko']), 'build_order_filters omits toko from activeQuery for store-scoped users');

$superFilters = build_order_filters(null, ['toko' => '7', 'status' => 'baru', 'mitra' => '4']);
check_true($superFilters['toko'] === 7 && $superFilters['effectiveStoreId'] === 7, 'build_order_filters accepts toko filter for super-admin');
check_true($superFilters['mitra'] === '4' && $superFilters['types'] === 'isi' && $superFilters['params'] === [7, 'baru', 4], 'build_order_filters binds toko, status, and mitra for super-admin');
check_true(($superFilters['activeQuery']['toko'] ?? 0) === 7 && ($superFilters['activeQuery']['mitra'] ?? '') === '4', 'build_order_filters preserves toko and mitra in activeQuery');

$directFilters = build_order_filters(null, ['mitra' => 'direct']);
check_true($directFilters['mitra'] === 'direct' && str_contains($directFilters['whereSql'], 'p.id_mitra IS NULL'), 'build_order_filters supports mitra=direct');
check_true($directFilters['types'] === '' && ($directFilters['activeQuery']['mitra'] ?? '') === 'direct', 'build_order_filters preserves mitra=direct without extra bind params');

check_true(format_duration_minutes(null) === '-', 'format_duration_minutes returns - for null');
check_true(format_duration_minutes(0) === '0 mnt', 'format_duration_minutes formats 0 minutes');
check_true(format_duration_minutes(45) === '45 mnt', 'format_duration_minutes formats sub-hour minutes');
check_true(format_duration_minutes(60) === '1 jam', 'format_duration_minutes formats exact hours');
check_true(format_duration_minutes(95) === '1 j 35 mnt', 'format_duration_minutes formats hours and minutes');
check_true(
    str_contains(order_items_where_sql(build_order_filters(null, [])), "p.status <> 'dibatalkan'"),
    'order_items_where_sql excludes cancelled orders when status filter is empty'
);
check_true(
    !str_contains(order_items_where_sql(build_order_filters(null, ['status' => 'dibatalkan'])), "p.status <> 'dibatalkan'"),
    'order_items_where_sql keeps cancelled orders when status=dibatalkan is explicitly selected'
);

$tok1 = generate_delivery_token();
$tok2 = generate_delivery_token();
check_true(preg_match('/^[a-f0-9]{32}$/', $tok1) === 1 && $tok1 !== $tok2, 'generate_delivery_token returns unique 32-hex tokens');
check_true(courier_allowed_next_status('baru') === 'dikirim', 'courier can advance baru -> dikirim');
check_true(courier_allowed_next_status('diproses') === 'dikirim', 'courier can advance diproses -> dikirim');
check_true(courier_allowed_next_status('dikirim') === 'selesai', 'courier can advance dikirim -> selesai');
check_true(courier_allowed_next_status('selesai') === null, 'courier cannot change selesai orders');
check_true(courier_allowed_next_status('dibatalkan') === null, 'courier cannot change dibatalkan orders');
check_true(courier_allowed_next_status('invalid') === null, 'courier rejects unknown statuses');

// Phone normalization and WhatsApp deep-link helpers
check_true(phones_match('0812-3456-7890', '+62 812 3456 7890'), 'phones_match equates 08 and +62 numbers');
check_true(!phones_match('081234567890', '081299999999'), 'phones_match rejects different numbers');
check_true(whatsapp_phone('0812-3456-7890') === '6281234567890', 'whatsapp_phone normalizes 08... to 628...');
check_true(whatsapp_phone('+62 812 3456 7890') === '6281234567890', 'whatsapp_phone normalizes +62...');
check_true(whatsapp_phone('12345') === null, 'whatsapp_phone rejects too-short phone');
check_true(tel_url('0812-3456-7890') === 'tel:081234567890', 'tel_url strips formatting and keeps digits');
check_true(tel_url('+62 (812) 3456-7890') === 'tel:+6281234567890', 'tel_url keeps leading plus');
check_true(tel_url('0') === null && tel_url('-') === null, 'tel_url rejects placeholder or empty phones');

$waCustomerUrl = whatsapp_url('081234567890', 'Halo tes');
check_true($waCustomerUrl === 'https://wa.me/6281234567890?text=Halo%20tes', 'whatsapp_url builds encoded wa.me link');
check_true(whatsapp_url('invalid') === null, 'whatsapp_url returns null for invalid phone');
check_true(whatsapp_share_url('Link kurir') === 'https://wa.me/?text=Link%20kurir', 'whatsapp_share_url builds share link');

$waStoreMsg = format_order_whatsapp_message(
    [
        'id_pesanan' => 77,
        'nama_toko' => 'Warung Uji',
        'nama_pemesan' => 'Budi',
        'no_telepon' => '081234567890',
        'total' => 30000,
        'status' => 'baru',
        'alamat_pengiriman' => 'Jl. Gegerkalong No. 1',
    ],
    [['nama_menu' => 'Mie Yamin', 'jumlah' => 2, 'subtotal' => 30000]],
    true
);
check_true(str_contains($waStoreMsg, '#77') && str_contains($waStoreMsg, 'Mie Yamin x2') && str_contains($waStoreMsg, 'Rp 30.000'), 'format_order_whatsapp_message formats store confirmation');

$waCancelMsg = format_order_whatsapp_message(
    [
        'id_pesanan' => 77,
        'nama_toko' => 'Warung Uji',
        'nama_pemesan' => 'Budi',
        'total' => 30000,
        'status' => 'dibatalkan',
        'alasan_batal' => 'Stok habis',
    ],
    [],
    false
);
check_true(str_contains($waCancelMsg, 'Dibatalkan') && str_contains($waCancelMsg, 'Stok habis'), 'format_order_whatsapp_message includes cancellation reason');

// Google Maps search link builder
check_true(google_maps_search_url(null) === null, 'google_maps_search_url rejects null');
check_true(google_maps_search_url(' - ') === null && google_maps_search_url('ab') === null, 'google_maps_search_url rejects blank or too-short addresses');
check_true(
    google_maps_search_url("Jl. Gegerkalong\nGirang  No. 12") === 'https://www.google.com/maps/search/?api=1&query=Jl.%20Gegerkalong%20Girang%20No.%2012',
    'google_maps_search_url normalizes whitespace and encodes address'
);

// Reorder cart payload sanitization
$reorderPayload = build_reorder_items_payload([
    ['id_menu' => 10, 'nama_menu' => 'Mie Yamin', 'harga_satuan' => 25000, 'jumlah' => 2],
    ['id_menu' => 10, 'nama_menu' => 'Mie Yamin', 'harga_satuan' => 25000, 'jumlah' => 98],
    ['id_menu' => null, 'nama_menu' => 'Menu Dihapus', 'harga_satuan' => 10000, 'jumlah' => 1],
    ['id_menu' => 15, 'nama_menu' => 'Gratis Invalid', 'harga_satuan' => 5000, 'jumlah' => 0],
]);
check_true(count($reorderPayload) === 1, 'build_reorder_items_payload filters invalid menu ids and zero qty');
check_true(($reorderPayload[10]['qty'] ?? 0) === 99, 'build_reorder_items_payload merges duplicate menu rows capped at 99');
check_true(($reorderPayload[10]['harga'] ?? 0) === 25000 && ($reorderPayload[10]['foto'] ?? null) === '', 'build_reorder_items_payload preserves price and empty foto');

// Operating hours formatting & menu return filter helpers
check_true(format_operating_hours(null, '21:00:00') === '', 'format_operating_hours returns empty string when missing');
check_true(format_operating_hours('00:00:00', '00:00:00') === 'Buka 24 Jam', 'format_operating_hours shows 24-hour label');
check_true(format_operating_hours('00:00:00', '00:00:00', true) === 'Buka 24 Jam (00:00 WIB)', 'format_operating_hours shows 24-hour label with tz');
check_true(format_operating_hours('08:30:00', '21:30:00') === '08:30 – 21:30', 'format_operating_hours formats regular range');
check_true(format_operating_hours('08:30:00', '21:30:00', true) === '08:30 – 21:30 WIB', 'format_operating_hours formats regular range with tz');

$_SESSION = [];
check_true(session_recent_order_count() === 0, 'session_recent_order_count returns 0 when empty');
$_SESSION['recent_orders'] = [11 => 2, 12 => 3];
check_true(session_recent_order_count() === 2, 'session_recent_order_count counts active session orders');
remember_session_order(0, 2);
remember_session_order(13, 0);
check_true(session_recent_order_count() === 2, 'remember_session_order ignores invalid IDs');
for ($i = 100; $i < 125; $i++) {
    remember_session_order($i, 2);
}
check_true(session_recent_order_count() === 20, 'remember_session_order caps stored orders at 20');
check_true(!isset($_SESSION['recent_orders'][11]) && isset($_SESSION['recent_orders'][124]), 'remember_session_order evicts oldest entries beyond 20');
$statusLabels = order_status_labels();
check_true(
    count($statusLabels) === 5 && ($statusLabels['dikirim'] ?? '') === 'Dalam Pengiriman',
    'order_status_labels exposes all 5 Indonesian order statuses'
);
$_SESSION = [];

$menuRet = menu_return_params([
    'toko' => '5',
    'kategori' => '2',
    'rasa' => '4',
    'status' => 'habis',
    'foto' => 'kosong',
    'sort' => 'terlaris',
    'q' => 'yamin',
    'page' => '3',
], null);
check_true(
    $menuRet === ['toko' => 5, 'kategori' => 2, 'rasa' => 4, 'status' => 'habis', 'foto' => 'kosong', 'sort' => 'terlaris', 'q' => 'yamin', 'page' => 3],
    'menu_return_params preserves valid super-admin filters including rasa and foto=kosong'
);
$scopedRet = menu_return_params([
    'return_toko' => '5',
    'return_rasa' => '0',
    'return_foto' => 'other',
    'return_status' => 'tersedia',
    'return_page' => '1',
], 2, 'return_');
check_true(
    $scopedRet === ['status' => 'tersedia'],
    'menu_return_params drops toko for scoped owners, rejects invalid rasa/foto, and omits page 1'
);
ob_start();
render_menu_return_fields(['rasa' => 4, 'foto' => 'kosong']);
$menuReturnFieldsHtml = ob_get_clean();
check_true(
    str_contains($menuReturnFieldsHtml, 'name="return_rasa" value="4"')
        && str_contains($menuReturnFieldsHtml, 'name="return_foto" value="kosong"'),
    'render_menu_return_fields outputs hidden inputs for rasa and foto filters'
);

ob_start();
render_admin_pagination(1, 1, static fn(int $p): string => "menu.php?page={$p}");
$singlePageNav = ob_get_clean();
check_true($singlePageNav === '', 'render_admin_pagination outputs nothing when totalPages <= 1');

ob_start();
render_admin_pagination(2, 3, static fn(int $p): string => "pesanan.php?page={$p}&q=a&b", 'Navigasi uji');
$multiPageNav = ob_get_clean();
check_true(
    str_contains($multiPageNav, 'aria-label="Navigasi uji"')
        && str_contains($multiPageNav, '<li class="page-item active"><a class="page-link" href="pesanan.php?page=2&amp;q=a&amp;b" aria-current="page">2</a></li>')
        && str_contains($multiPageNav, '<li class="page-item"><a class="page-link" href="pesanan.php?page=3&amp;q=a&amp;b">3</a></li>'),
    'render_admin_pagination renders escaped links and marks active page with aria-current'
);

check_true(csv_safe_cell("=SUM(A1)\n+1") === "'=SUM(A1) +1", 'csv_safe_cell neutralizes formula prefixes and newlines');
check_true(csv_safe_cell('Bakso Biasa') === 'Bakso Biasa', 'csv_safe_cell leaves normal values intact');
check_true(function_exists('output_csv_download'), 'output_csv_download helper is defined');

$aktifOrderFilter = build_order_filters(null, ['status' => 'aktif']);
check_true(
    ($aktifOrderFilter['status'] ?? '') === 'aktif'
        && ($aktifOrderFilter['activeQuery']['status'] ?? '') === 'aktif'
        && str_contains($aktifOrderFilter['whereSql'], "p.status IN ('baru', 'diproses', 'dikirim')")
        && $aktifOrderFilter['params'] === [],
    'build_order_filters maps status=aktif to active order statuses without extra bindings'
);
check_true(
    order_items_where_sql($aktifOrderFilter) === $aktifOrderFilter['whereSql'],
    'order_items_where_sql keeps status=aktif clause intact'
);

$badgeImgHtml = public_badge_icon_html('1778730036-gofood_logo.png', 'fa-motorcycle');
check_true(
    str_contains($badgeImgHtml, 'assets/images/logo/1778730036-gofood_logo.png')
        && str_contains($badgeImgHtml, 'fa-motorcycle')
        && str_contains($badgeImgHtml, 'hidden'),
    'public_badge_icon_html renders logo img with hidden icon fallback'
);
$badgeFallbackHtml = public_badge_icon_html('', 'fa-wallet');
check_true(
    !str_contains($badgeFallbackHtml, '<img') && str_contains($badgeFallbackHtml, 'fa-wallet'),
    'public_badge_icon_html renders plain icon when logo is empty'
);

require_once __DIR__ . '/../admin/toko/_filters.php';
$tokoRet = toko_return_params([
    'halal' => 'tersertifikasi',
    'status' => 'aktif',
    'sort' => 'baru_desc',
    'q' => 'Mie',
    'page' => '3',
]);
check_true(
    $tokoRet === ['halal' => 'tersertifikasi', 'status' => 'aktif', 'sort' => 'baru_desc', 'q' => 'Mie', 'page' => 3],
    'toko_return_params preserves halal, status, sort, q, and page'
);
check_true(
    toko_return_params(['sort' => 'DROP TABLE']) === [],
    'toko_return_params rejects unknown sort values'
);

$overdueBadge = order_wait_badge_html([
    'status' => 'baru',
    'tanggal_pesanan' => date('Y-m-d H:i:s', time() - 1200),
]);
check_true(
    str_contains($overdueBadge, 'order-wait-badge is-overdue') && str_contains($overdueBadge, 'lalu'),
    'order_wait_badge_html marks baru orders >= 15m as overdue'
);
check_true(
    order_wait_badge_html(['status' => 'selesai', 'tanggal_pesanan' => date('Y-m-d H:i:s', time() - 1200)]) === '',
    'order_wait_badge_html returns empty string for terminal statuses'
);

ob_start();
render_order_customer_summary([
    'nama_pemesan' => 'Budi <Test>',
    'no_telepon' => '08123456789',
    'alamat_pengiriman' => 'Jl. Gegerkalong 10',
    'catatan' => str_repeat('a', 70),
], 'https://wa.me/628123456789?text=hi');
$custSummaryHtml = ob_get_clean();
check_true(
    str_contains($custSummaryHtml, 'Budi &lt;Test&gt;')
        && str_contains($custSummaryHtml, 'tel:08123456789')
        && str_contains($custSummaryHtml, 'https://wa.me/628123456789')
        && str_contains($custSummaryHtml, 'google.com/maps/search')
        && str_contains($custSummaryHtml, '…'),
    'render_order_customer_summary escapes name, renders tel/WA/Maps links, and truncates long notes'
);

$menuSortOpts = menu_sort_options();
check_true(
    isset($menuSortOpts[''], $menuSortOpts['terlaris'], $menuSortOpts['harga_asc'], $menuSortOpts['harga_desc'], $menuSortOpts['nama_az']),
    'menu_sort_options defines all expected admin menu sort keys'
);
check_true(
    menu_return_params(['sort' => 'DROP TABLE', 'status' => 'tersedia'], null) === ['status' => 'tersedia'],
    'menu_return_params rejects unknown sort values via menu_sort_options'
);

check_true(
    admin_clamped_page_url('pesanan.php?page=2&status=baru', ['success' => 'status', 'error' => 'bad!val', 'extra' => '1'])
        === 'pesanan.php?page=2&status=baru&success=status',
    'admin_clamped_page_url preserves valid flash keys and ignores invalid or extra params'
);
check_true(
    admin_clamped_page_url('ulasan.php', ['error' => 'notfound']) === 'ulasan.php?error=notfound',
    'admin_clamped_page_url appends query separator when target URL has no query string'
);

$courierWaWithAddr = format_courier_dispatch_whatsapp(
    [
        'id_pesanan' => 88,
        'nama_toko' => 'Warung Uji',
        'nama_pemesan' => 'Siti',
        'alamat_pengiriman' => 'Jl. Gegerkalong No. 5',
    ],
    'https://example.test/public/kurir.php?token=abc'
);
check_true(
    str_contains($courierWaWithAddr, '#88')
        && str_contains($courierWaWithAddr, 'https://example.test/public/kurir.php?token=abc')
        && str_contains($courierWaWithAddr, 'Alamat: Jl. Gegerkalong No. 5'),
    'format_courier_dispatch_whatsapp includes courier URL and delivery address'
);
$courierWaNoAddr = format_courier_dispatch_whatsapp(
    ['id_pesanan' => 89, 'nama_toko' => 'Warung Uji', 'nama_pemesan' => 'Siti'],
    'https://example.test/public/kurir.php?token=def'
);
check_true(
    !str_contains($courierWaNoAddr, 'Alamat:'),
    'format_courier_dispatch_whatsapp omits Alamat line when delivery address is blank'
);

check_true(
    store_operational_badge('08:00', '22:00', true, '12:00') === ['label' => 'Tutup Sementara', 'class' => 'order-status-dibatalkan']
        && store_operational_badge('08:00', '22:00', false, '23:00') === ['label' => 'Aktif (di luar jam)', 'class' => 'order-status-baru']
        && store_operational_badge('08:00', '22:00', false, '12:00') === ['label' => 'Aktif', 'class' => 'order-status-selesai'],
    'store_operational_badge maps paused, out-of-hours, and active stores consistently'
);

$adminStatusMeta = admin_order_status_meta();
check_true(
    array_keys($adminStatusMeta) === ['baru', 'diproses', 'dikirim', 'selesai', 'dibatalkan']
        && ($adminStatusMeta['baru']['label'] ?? '') === 'Baru'
        && ($adminStatusMeta['dibatalkan']['class'] ?? '') === 'order-status-dibatalkan',
    'admin_order_status_meta returns canonical admin labels and badge classes'
);

check_true(
    (admin_order_next_quick_action(['status' => 'baru'], false)['status'] ?? '') === 'diproses'
        && (admin_order_next_quick_action(['status' => 'baru'], true)['label'] ?? '') === 'Proses'
        && (admin_order_next_quick_action(['status' => 'diproses', 'id_mitra' => 2], false)['status'] ?? '') === 'dikirim'
        && (admin_order_next_quick_action(['status' => 'diproses', 'id_mitra' => null], false)['status'] ?? '') === 'selesai'
        && (admin_order_next_quick_action(['status' => 'dikirim', 'id_mitra' => 2], true)['label'] ?? '') === 'Selesai'
        && admin_order_next_quick_action(['status' => 'selesai'], false) === null
        && admin_order_next_quick_action(['status' => 'dibatalkan'], false) === null,
    'admin_order_next_quick_action maps status transitions and terminal states consistently'
);

$waCtaBaru = order_store_whatsapp_cta(
    [
        'id_pesanan' => 91,
        'nama_toko' => 'Warung Uji',
        'nama_pemesan' => 'Budi',
        'no_telepon' => '081234567890',
        'telepon_toko' => '081298765432',
        'total' => 25000,
        'status' => 'baru',
    ],
    [['nama_menu' => 'Batagor', 'jumlah' => 1, 'subtotal' => 25000]]
);
$waCtaDikirim = order_store_whatsapp_cta([
    'id_pesanan' => 91,
    'nama_toko' => 'Warung Uji',
    'nama_pemesan' => 'Budi',
    'telepon_toko' => '081298765432',
    'status' => 'dikirim',
]);
$waCtaNoPhone = order_store_whatsapp_cta([
    'id_pesanan' => 91,
    'nama_toko' => 'Warung Uji',
    'nama_pemesan' => 'Budi',
    'telepon_toko' => '',
    'status' => 'selesai',
]);
check_true(
    $waCtaBaru['label'] === 'Konfirmasi via WhatsApp'
        && str_contains((string) $waCtaBaru['url'], 'https://wa.me/6281298765432?text=')
        && str_contains(rawurldecode((string) $waCtaBaru['url']), 'Batagor')
        && $waCtaDikirim['label'] === 'Chat Toko (WA)'
        && str_contains(rawurldecode((string) $waCtaDikirim['url']), 'status: Dalam Pengiriman')
        && $waCtaNoPhone['label'] === 'Chat Toko (WA)'
        && $waCtaNoPhone['url'] === null,
    'order_store_whatsapp_cta builds status-aware labels and messages'
);

check_true(
    preg_match('/^[A-Za-z0-9._-]+$/', asset_version()) === 1,
    'asset_version returns a valid cache-busting token'
);

check_true(
    public_order_status_badge('baru') === 'status-badge-baru'
        && public_order_status_badge('diproses') === 'status-badge-diproses'
        && public_order_status_badge('dikirim') === 'status-badge-diproses'
        && public_order_status_badge('selesai') === 'status-badge-selesai'
        && public_order_status_badge('dibatalkan') === 'status-badge-dibatalkan'
        && public_order_status_badge('unknown') === 'status-badge-baru',
    'public_order_status_badge maps all public order statuses and falls back safely'
);

require_once __DIR__ . '/../admin/pesanan/_filters.php';
ob_start();
render_order_courier_quick_links(['id_pesanan' => 42, 'id_mitra' => 3, 'delivery_token' => 'abc123', 'status' => 'diproses'], true);
$wrappedCourierHtml = ob_get_clean();
ob_start();
render_order_courier_quick_links(['id_pesanan' => 42, 'id_mitra' => 3, 'delivery_token' => 'abc123', 'status' => 'dibatalkan'], false);
$cancelledCourierHtml = ob_get_clean();
ob_start();
render_order_courier_quick_links(['id_pesanan' => 42, 'id_mitra' => null, 'delivery_token' => null, 'status' => 'diproses'], false);
$directCourierHtml = ob_get_clean();
check_true(
    str_contains($wrappedCourierHtml, 'order-courier-quick')
        && str_contains($wrappedCourierHtml, 'kurir.php?token=abc123')
        && str_contains($wrappedCourierHtml, 'aria-label="Salin tautan kurir pesanan #42"')
        && $cancelledCourierHtml === ''
        && $directCourierHtml === '',
    'render_order_courier_quick_links outputs wrapped/inline courier controls only for active courier orders'
);

$telAttrs = phone_input_attrs();
check_true(
    str_contains($telAttrs, 'pattern="') && str_contains($telAttrs, 'title="'),
    'phone_input_attrs returns shared HTML5 tel pattern and title attributes'
);

$phoneQueryFilters = build_order_filters(null, ['q' => '+62 812-3456-7890']);
$nonPhoneQueryFilters = build_order_filters(null, ['q' => 'bakso urat']);
check_true(
    str_contains($phoneQueryFilters['whereSql'], normalized_phone_sql('p.no_telepon'))
        && in_array('%6281234567890%', $phoneQueryFilters['params'], true)
        && in_array('%081234567890%', $phoneQueryFilters['params'], true)
        && !str_contains($nonPhoneQueryFilters['whereSql'], 'REPLACE('),
    'build_order_filters adds normalized phone variants only for phone-like queries'
);

ob_start();
render_order_quick_status_button(['status' => 'baru'], false, 'align-self-start');
$quickFullHtml = ob_get_clean();
ob_start();
render_order_quick_status_button(['status' => 'diproses', 'id_mitra' => 3], true);
$quickCompactHtml = ob_get_clean();
ob_start();
render_order_quick_status_button(['status' => 'selesai'], false);
$quickTerminalHtml = ob_get_clean();
check_true(
    str_contains($quickFullHtml, 'name="quick_status" value="diproses"')
        && str_contains($quickFullHtml, 'align-self-start')
        && str_contains($quickFullHtml, 'Terima &amp; Proses')
        && str_contains($quickCompactHtml, 'name="quick_status" value="dikirim"')
        && str_contains($quickCompactHtml, '> Kirim</button>')
        && $quickTerminalHtml === '',
    'render_order_quick_status_button renders full/compact quick action buttons and skips terminal statuses'
);

require_once __DIR__ . '/../app/views/layout/media.php';
require_once __DIR__ . '/../admin/toko/_filters.php';
check_true(
    !function_exists('render_logo_edit_field'),
    'render_logo_edit_field passthrough wrapper has been removed'
);

$tokoSetupParams = toko_return_params([
    'status' => 'setup',
    'halal' => 'tersertifikasi',
    'mitra' => 'none',
    'bayar' => '5',
    'q' => 'test',
]);
$tokoInvalidFilterParams = toko_return_params([
    'mitra' => 'abc',
    'bayar' => '0',
]);
ob_start();
render_toko_return_fields($tokoSetupParams);
$tokoReturnFieldsHtml = ob_get_clean();
$tokoSetupSql = toko_setup_incomplete_sql();
check_true(
    ($tokoSetupParams['status'] ?? '') === 'setup'
        && ($tokoSetupParams['mitra'] ?? '') === 'none'
        && ($tokoSetupParams['bayar'] ?? '') === '5'
        && !isset($tokoInvalidFilterParams['mitra'], $tokoInvalidFilterParams['bayar'])
        && str_contains($tokoReturnFieldsHtml, 'name="return_mitra" value="none"')
        && str_contains($tokoReturnFieldsHtml, 'name="return_bayar" value="5"')
        && str_contains($tokoSetupSql, 'FROM menu')
        && str_contains($tokoSetupSql, 'FROM metode_toko')
        && str_contains($tokoSetupSql, 'FROM users'),
    'toko_return_params and render_toko_return_fields validate and preserve status/mitra/bayar filters'
);

$notedFilters = build_order_filters(null, ['catatan' => '1']);
$notedReturn = order_return_query_from_post(['return_catatan' => '1', 'return_status' => 'baru'], null);
check_true(
    $notedFilters['catatan'] === true
        && ($notedFilters['activeQuery']['catatan'] ?? '') === '1'
        && str_contains($notedFilters['whereSql'], "TRIM(COALESCE(p.catatan, '')) <> ''")
        && ($notedReturn['catatan'] ?? '') === '1',
    'build_order_filters and order_return_query_from_post support and preserve catatan=1'
);

check_true(
    normalized_phone_sql('t.no_telepon') === "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM(t.no_telepon), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')"
        && asset_version() === '20261224b',
    'normalized_phone_sql is centralized in security.php and asset_version is updated'
);

echo "All security and validation checks passed.\n";
