<?php

/**
 * Returns allowlisted admin menu sort definitions keyed by query value.
 */
function menu_sort_options(): array
{
    return [
        '' => ['label' => 'Terbaru', 'sql' => 'm.id_menu DESC'],
        'terlaris' => [
            'label' => 'Terlaris',
            'sql' => "(SELECT COALESCE(SUM(dp.jumlah), 0) FROM detail_pesanan dp JOIN pesanan p ON p.id_pesanan = dp.id_pesanan WHERE dp.id_menu = m.id_menu AND p.status <> 'dibatalkan') DESC, m.id_menu DESC",
        ],
        'harga_asc' => ['label' => 'Harga Terendah', 'sql' => 'm.harga ASC, m.id_menu DESC'],
        'harga_desc' => ['label' => 'Harga Tertinggi', 'sql' => 'm.harga DESC, m.id_menu DESC'],
        'nama_az' => ['label' => 'Nama A–Z', 'sql' => 'm.nama_menu ASC, m.id_menu DESC'],
    ];
}

/**
 * Extracts validated admin menu filter & pagination state from GET or return_* POST keys.
 */
function menu_return_params(array $source, ?int $storeScopeId, string $prefix = ''): array
{
    $query = [];
    $toko = filter_var($source[$prefix . 'toko'] ?? null, FILTER_VALIDATE_INT);
    $kategori = filter_var($source[$prefix . 'kategori'] ?? null, FILTER_VALIDATE_INT);
    $rasa = filter_var($source[$prefix . 'rasa'] ?? null, FILTER_VALIDATE_INT);
    $status = trim((string) ($source[$prefix . 'status'] ?? ''));
    $foto = trim((string) ($source[$prefix . 'foto'] ?? ''));
    $sort = trim((string) ($source[$prefix . 'sort'] ?? ''));
    $q = mb_substr(trim((string) ($source[$prefix . 'q'] ?? '')), 0, 100);
    $page = filter_var($source[$prefix . 'page'] ?? null, FILTER_VALIDATE_INT);

    if ($storeScopeId === null && $toko && $toko > 0) {
        $query['toko'] = $toko;
    }
    if ($kategori && $kategori > 0) {
        $query['kategori'] = $kategori;
    }
    if ($rasa && $rasa > 0) {
        $query['rasa'] = $rasa;
    }
    if (in_array($status, ['tersedia', 'habis'], true)) {
        $query['status'] = $status;
    }
    if ($foto === 'kosong') {
        $query['foto'] = 'kosong';
    }
    $sortOptions = menu_sort_options();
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
 * Renders hidden return_* form inputs for active menu filters and page.
 */
function render_menu_return_fields(array $filters): void
{
    foreach (['toko', 'kategori', 'rasa', 'status', 'foto', 'sort', 'q', 'page'] as $key) {
        $val = (string) ($filters[$key] ?? '');
        if ($val !== '') {
            echo '<input type="hidden" name="return_' . $key . '" value="' . e($val) . '">' . "\n";
        }
    }
}

/**
 * Builds redirect target preserving active admin menu filters and pagination.
 */
function menu_return_target(array $post, ?int $storeScopeId, array $extra = []): string
{
    $query = array_merge($extra, menu_return_params($post, $storeScopeId, 'return_'));
    return app_url('admin/menu/menu.php?' . http_build_query($query));
}
