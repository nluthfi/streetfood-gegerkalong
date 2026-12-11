<?php

/**
 * Extracts validated admin toko filter and pagination state from GET or return_* POST keys.
 */
function toko_return_params(array $source, string $prefix = ''): array
{
    $query = [];
    $halal = trim((string) ($source[$prefix . 'halal'] ?? ''));
    $status = trim((string) ($source[$prefix . 'status'] ?? ''));
    $q = mb_substr(trim((string) ($source[$prefix . 'q'] ?? '')), 0, 100);
    $page = filter_var($source[$prefix . 'page'] ?? null, FILTER_VALIDATE_INT);

    if (in_array($halal, ['tersertifikasi', 'belum tersertifikasi', 'non halal'], true)) {
        $query['halal'] = $halal;
    }
    if (in_array($status, ['aktif', 'tutup'], true)) {
        $query['status'] = $status;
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
    foreach (['halal', 'status', 'q', 'page'] as $key) {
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
