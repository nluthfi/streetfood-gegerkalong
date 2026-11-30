<?php

/**
 * Builds redirect target preserving active admin menu filters and pagination.
 */
function menu_return_target(array $post, ?int $storeScopeId, array $extra = []): string
{
    $query = $extra;
    $returnToko = filter_var($post['return_toko'] ?? null, FILTER_VALIDATE_INT);
    $returnKategori = filter_var($post['return_kategori'] ?? null, FILTER_VALIDATE_INT);
    $returnStatus = trim((string) ($post['return_status'] ?? ''));
    $returnQ = mb_substr(trim((string) ($post['return_q'] ?? '')), 0, 100);
    $returnPage = filter_var($post['return_page'] ?? null, FILTER_VALIDATE_INT);

    if ($storeScopeId === null && $returnToko && $returnToko > 0) {
        $query['toko'] = $returnToko;
    }
    if ($returnKategori && $returnKategori > 0) {
        $query['kategori'] = $returnKategori;
    }
    if (in_array($returnStatus, ['tersedia', 'habis'], true)) {
        $query['status'] = $returnStatus;
    }
    if ($returnQ !== '') {
        $query['q'] = $returnQ;
    }
    if ($returnPage && $returnPage >= 2) {
        $query['page'] = $returnPage;
    }

    return app_url('admin/menu/menu.php?' . http_build_query($query));
}
