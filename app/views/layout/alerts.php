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
        $activeClass = $p === $page ? ' active' : '';
        echo '<li class="page-item' . $activeClass . '">'
            . '<a class="page-link" href="' . e((string) $buildHref($p)) . '">' . $p . '</a>'
            . '</li>';
    }
    echo '</ul></nav>';
}
