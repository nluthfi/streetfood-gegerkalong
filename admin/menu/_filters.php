<?php

/**
 * Extracts validated admin menu filter & pagination state from GET or return_* POST keys.
 */
function menu_return_params(array $source, ?int $storeScopeId, string $prefix = ''): array
{
    $query = [];
    $toko = filter_var($source[$prefix . 'toko'] ?? null, FILTER_VALIDATE_INT);
    $kategori = filter_var($source[$prefix . 'kategori'] ?? null, FILTER_VALIDATE_INT);
    $status = trim((string) ($source[$prefix . 'status'] ?? ''));
    $sort = trim((string) ($source[$prefix . 'sort'] ?? ''));
    $q = mb_substr(trim((string) ($source[$prefix . 'q'] ?? '')), 0, 100);
    $page = filter_var($source[$prefix . 'page'] ?? null, FILTER_VALIDATE_INT);

    if ($storeScopeId === null && $toko && $toko > 0) {
        $query['toko'] = $toko;
    }
    if ($kategori && $kategori > 0) {
        $query['kategori'] = $kategori;
    }
    if (in_array($status, ['tersedia', 'habis'], true)) {
        $query['status'] = $status;
    }
    if (in_array($sort, ['terlaris', 'harga_asc', 'harga_desc', 'nama_az'], true)) {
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
    foreach (['toko', 'kategori', 'status', 'sort', 'q', 'page'] as $key) {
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
