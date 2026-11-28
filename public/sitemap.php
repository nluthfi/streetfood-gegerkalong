<?php
require_once __DIR__ . '/../app/config/app.php';
require_once __DIR__ . '/../app/config/database.php';

/**
 * Resolves a validated public base URL for sitemap entries without trusting arbitrary Host headers.
 */
function sitemap_base_url(): string
{
    $configured = trim((string) (getenv('APP_URL') ?: ''));
    if ($configured !== '' && filter_var($configured, FILTER_VALIDATE_URL)) {
        return rtrim($configured, '/');
    }

    $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $host = (string) ($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[a-zA-Z0-9.-]+(?::\d{1,5})?$/', $host)) {
        $host = 'localhost';
    }

    return $scheme . '://' . $host . app_base_url();
}

$baseUrl = sitemap_base_url();
$storeResult = $koneksi->query('SELECT id_toko FROM toko ORDER BY id_toko ASC');

$urls = [
    ['loc' => $baseUrl . '/', 'priority' => '1.0'],
    ['loc' => $baseUrl . '/cek_pesanan.php', 'priority' => '0.5'],
];

while ($row = $storeResult->fetch_assoc()) {
    $urls[] = [
        'loc' => $baseUrl . '/page_menu.php?id_toko=' . (int) $row['id_toko'],
        'priority' => '0.8',
    ];
}

if (!headers_sent()) {
    header('Content-Type: application/xml; charset=UTF-8');
}

echo "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n";
echo "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\">\n";
foreach ($urls as $item) {
    $loc = htmlspecialchars($item['loc'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
    echo "  <url>\n";
    echo "    <loc>{$loc}</loc>\n";
    echo "    <priority>{$item['priority']}</priority>\n";
    echo "  </url>\n";
}
echo "</urlset>\n";
