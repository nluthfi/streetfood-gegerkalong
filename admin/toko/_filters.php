<?php

/**
 * Returns allowlisted admin toko sort definitions keyed by query value.
 */
function toko_sort_options(): array
{
    return [
        '' => ['label' => 'Default', 'sql' => 't.id_toko ASC'],
        'nama_az' => ['label' => 'Nama A–Z', 'sql' => 't.nama_toko ASC, t.id_toko ASC'],
        'rating_desc' => ['label' => 'Rating Tertinggi', 'sql' => 'COALESCE(t.rating, 0) DESC, t.id_toko ASC'],
        'baru_desc' => [
            'label' => 'Pesanan Baru Terbanyak',
            'sql' => "(SELECT COUNT(*) FROM pesanan p WHERE p.id_toko = t.id_toko AND p.status = 'baru') DESC, t.id_toko ASC",
        ],
        'menu_desc' => [
            'label' => 'Menu Terbanyak',
            'sql' => '(SELECT COUNT(*) FROM menu m WHERE m.id_toko = t.id_toko) DESC, t.id_toko ASC',
        ],
    ];
}

/**
 * Returns the SQL predicate matching stores missing menus, payment methods, or an active owner account.
 */
function toko_setup_incomplete_sql(): string
{
    return "(NOT EXISTS (SELECT 1 FROM menu m WHERE m.id_toko = t.id_toko)"
        . " OR NOT EXISTS (SELECT 1 FROM metode_toko mt WHERE mt.id_toko = t.id_toko)"
        . " OR NOT EXISTS (SELECT 1 FROM users u WHERE u.role = 'toko' AND u.id_toko = t.id_toko AND u.is_active = 1))";
}

/**
 * Extracts validated admin toko filter and pagination state from GET or return_* POST keys.
 */
function toko_return_params(array $source, string $prefix = ''): array
{
    $query = [];
    $halal = trim((string) ($source[$prefix . 'halal'] ?? ''));
    $status = trim((string) ($source[$prefix . 'status'] ?? ''));
    $rawMitra = trim((string) ($source[$prefix . 'mitra'] ?? ''));
    $rawBayar = trim((string) ($source[$prefix . 'bayar'] ?? ''));
    $sort = trim((string) ($source[$prefix . 'sort'] ?? ''));
    $q = mb_substr(trim((string) ($source[$prefix . 'q'] ?? '')), 0, 100);
    $page = filter_var($source[$prefix . 'page'] ?? null, FILTER_VALIDATE_INT);

    if (in_array($halal, ['tersertifikasi', 'belum tersertifikasi', 'non halal'], true)) {
        $query['halal'] = $halal;
    }
    if (in_array($status, ['aktif', 'tutup', 'setup'], true)) {
        $query['status'] = $status;
    }
    if ($rawMitra === 'none') {
        $query['mitra'] = 'none';
    } elseif ($rawMitra !== '' && ctype_digit($rawMitra) && (int) $rawMitra > 0) {
        $query['mitra'] = (string) (int) $rawMitra;
    }
    if ($rawBayar === 'none') {
        $query['bayar'] = 'none';
    } elseif ($rawBayar !== '' && ctype_digit($rawBayar) && (int) $rawBayar > 0) {
        $query['bayar'] = (string) (int) $rawBayar;
    }
    $sortOptions = toko_sort_options();
    if ($sort !== '' && isset($sortOptions[$sort])) {
        $query['sort'] = $sort;
    }
    if ($q !== '') {
        $query['q'] = $q;
    }
    if ($page && $page >= 2) {
        $query['page'] = $page;
    }

    return $query;
}

/**
 * Renders hidden return_* form inputs for active toko filters and page.
 */
function render_toko_return_fields(array $filters): void
{
    foreach (['halal', 'status', 'mitra', 'bayar', 'sort', 'q', 'page'] as $key) {
        $val = (string) ($filters[$key] ?? '');
        if ($val !== '') {
            echo '<input type="hidden" name="return_' . $key . '" value="' . e($val) . '">' . "\n";
        }
    }
}

/**
 * Builds redirect target preserving active admin toko filters and pagination.
 */
function toko_return_target(array $post, array $extra = []): string
{
    $query = array_merge($extra, toko_return_params($post, 'return_'));
    return app_url('admin/toko/toko.php' . ($query ? '?' . http_build_query($query) : ''));
}
