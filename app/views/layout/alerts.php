<?php

/**
 * Renders standardized admin success/error flash banners from query parameters.
 */
function render_admin_alerts(array $successMessages, array $errorMessages = []): void
{
    $successKey = (string) ($_GET['success'] ?? '');
    $errorKey = (string) ($_GET['error'] ?? '');

    if ($successKey !== '' && isset($successMessages[$successKey])) {
        echo '<div class="admin-alert-success" role="status">'
            . '<i class="fa-solid fa-circle-check" aria-hidden="true"></i>'
            . '<span>' . e($successMessages[$successKey]) . '</span>'
            . '</div>';
    }

    if ($errorKey !== '' && isset($errorMessages[$errorKey])) {
        echo '<div class="admin-alert-error" role="alert">'
            . '<i class="fa-solid fa-triangle-exclamation" aria-hidden="true"></i>'
            . '<span>' . e($errorMessages[$errorKey]) . '</span>'
            . '</div>';
    }
}

/**
 * Renders Bootstrap pagination links when totalPages exceeds 1.
 */
function render_admin_pagination(int $page, int $totalPages, callable $buildHref, string $ariaLabel = 'Navigasi halaman'): void
{
    if ($totalPages <= 1) {
        return;
    }

    echo '<nav class="mt-3" aria-label="' . e($ariaLabel) . '"><ul class="pagination flex-wrap">';
    for ($p = 1; $p <= $totalPages; $p++) {
        $isActive = $p === $page;
        $activeClass = $isActive ? ' active' : '';
        $ariaCurrent = $isActive ? ' aria-current="page"' : '';
        echo '<li class="page-item' . $activeClass . '">'
            . '<a class="page-link" href="' . e((string) $buildHref($p)) . '"' . $ariaCurrent . '>' . $p . '</a>'
            . '</li>';
    }
    echo '</ul></nav>';
}

/**
 * Appends safe success/error flash keys onto a clamped pagination redirect URL.
 */
function admin_clamped_page_url(string $targetUrl, array $query): string
{
    $flash = [];
    foreach (['success', 'error'] as $key) {
        $val = $query[$key] ?? '';
        if (is_string($val) && preg_match('/^[A-Za-z0-9_-]{1,50}$/', $val) === 1) {
            $flash[$key] = $val;
        }
    }
    if ($flash === []) {
        return $targetUrl;
    }

    return $targetUrl . (str_contains($targetUrl, '?') ? '&' : '?') . http_build_query($flash);
}

/**
 * Redirects out-of-range admin pagination requests to totalPages while preserving flash alerts.
 */
function admin_clamp_page_redirect(int $page, int $totalPages, callable $buildHref, ?array $query = null): void
{
    if ($page <= $totalPages) {
        return;
    }

    header('Location: ' . admin_clamped_page_url((string) $buildHref($totalPages), $query ?? $_GET));
    exit;
}
