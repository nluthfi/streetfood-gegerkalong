<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once __DIR__ . '/_filters.php';

$storeScopeId = current_user_store_id();
$filters = build_order_filters($storeScopeId, $_GET);
$mode = trim((string) ($_GET['mode'] ?? 'orders'));

if ($mode === 'stores') {
    if ($storeScopeId !== null) {
        http_response_code(403);
        exit('Akses ditolak.');
    }
    $stores = fetch_store_performance_summary($koneksi, $filters);
    $filename = 'rekap-toko-pesanan-' . date('Ymd-His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Nama Toko', 'Operasional', 'Rating', 'Total Pesanan', 'Selesai', 'Total Penjualan (Rp)'], ',', '"', '\\');
    foreach ($stores as $store) {
        $row = [
            (string) $store['nama_toko'],
            ((int) ($store['is_paused'] ?? 0) === 1) ? 'Tutup Sementara' : 'Aktif',
            !empty($store['rating']) ? number_format((float) $store['rating'], 1) : '-',
            (string) (int) $store['total_orders'],
            (string) (int) $store['completed_orders'],
            (string) (int) $store['total_revenue'],
        ];
        fputcsv($out, array_map('csv_safe_cell', $row), ',', '"', '\\');
    }
    fclose($out);
    exit;
}

if ($mode === 'items') {
    $items = fetch_order_item_summary($koneksi, $filters);
    $filename = 'rekap-menu-pesanan-' . date('Ymd-His') . '.csv';
    header('Content-Type: text/csv; charset=UTF-8');
    header('Content-Disposition: attachment; filename="' . $filename . '"');
    header('Cache-Control: no-store');

    $out = fopen('php://output', 'wb');
    fwrite($out, "\xEF\xBB\xBF");
    fputcsv($out, ['Nama Menu', 'Toko', 'Terjual (Porsi)', 'Total Penjualan (Rp)'], ',', '"', '\\');
    foreach ($items as $item) {
        $row = [
            (string) $item['nama_menu'],
            (string) $item['nama_toko'],
            (string) (int) $item['qty_sold'],
            (string) (int) $item['revenue'],
        ];
        fputcsv($out, array_map('csv_safe_cell', $row), ',', '"', '\\');
    }
    fclose($out);
    exit;
}

$whereSql = $filters['whereSql'];
$params = $filters['params'];
$types = $filters['types'];

$sql = "SELECT p.id_pesanan, p.tanggal_pesanan, p.status_updated_at, p.nama_pemesan, p.no_telepon, p.alamat_pengiriman,
               p.status, p.alasan_batal, p.total, p.catatan, t.nama_toko, m.nama_mitra, b.metode_pembayaran
        FROM pesanan p
        JOIN toko t ON t.id_toko = p.id_toko
        LEFT JOIN mitra m ON m.id_mitra = p.id_mitra
        LEFT JOIN bayar b ON b.id_metode = p.id_metode
        $whereSql
        ORDER BY p.tanggal_pesanan DESC, p.id_pesanan DESC";
$stmt = $koneksi->prepare($sql);
if ($params) {
    $stmt->bind_param($types, ...$params);
}
$stmt->execute();
$orders = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);

$itemsByOrder = [];
if ($orders) {
    $orderIds = array_map(static fn(array $o): int => (int) $o['id_pesanan'], $orders);
    $placeholders = implode(',', array_fill(0, count($orderIds), '?'));
    $itemStmt = $koneksi->prepare(
        "SELECT id_pesanan, nama_menu, jumlah
         FROM detail_pesanan
         WHERE id_pesanan IN ($placeholders)
         ORDER BY id_detail ASC"
    );
    $itemStmt->bind_param(str_repeat('i', count($orderIds)), ...$orderIds);
    $itemStmt->execute();
    foreach ($itemStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $item) {
        $itemsByOrder[(int) $item['id_pesanan']][] = $item['nama_menu'] . ' x' . (int) $item['jumlah'];
    }
}

$filename = 'laporan-pesanan-' . date('Ymd-His') . '.csv';
header('Content-Type: text/csv; charset=UTF-8');
header('Content-Disposition: attachment; filename="' . $filename . '"');
header('Cache-Control: no-store');

$out = fopen('php://output', 'wb');
fwrite($out, "\xEF\xBB\xBF");
fputcsv($out, [
    'ID Pesanan',
    'Tanggal',
    'Toko',
    'Pemesan',
    'No Telepon',
    'Alamat Pengiriman',
    'Pembayaran',
    'Mitra Pengiriman',
    'Status',
    'Alasan Pembatalan',
    'Pembaruan Status',
    'Total (Rp)',
    'Item Pesanan',
    'Catatan',
], ',', '"', '\\');

foreach ($orders as $order) {
    $oid = (int) $order['id_pesanan'];
    $row = [
        '#' . $oid,
        (string) $order['tanggal_pesanan'],
        (string) $order['nama_toko'],
        (string) $order['nama_pemesan'],
        (string) $order['no_telepon'],
        (string) ($order['alamat_pengiriman'] ?: '-'),
        (string) ($order['metode_pembayaran'] ?: '-'),
        (string) ($order['nama_mitra'] ?: 'Ambil Langsung'),
        (string) $order['status'],
        (string) ($order['alasan_batal'] ?? ''),
        (string) ($order['status_updated_at'] ?? ''),
        (string) (int) $order['total'],
        implode('; ', $itemsByOrder[$oid] ?? []),
        (string) ($order['catatan'] ?? ''),
    ];
    fputcsv($out, array_map('csv_safe_cell', $row), ',', '"', '\\');
}
fclose($out);
exit;
