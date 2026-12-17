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
    $rows = array_map(static fn(array $store): array => [
        (string) $store['nama_toko'],
        store_operational_badge($store['jam_buka'] ?? null, $store['jam_tutup'] ?? null, (int) ($store['is_paused'] ?? 0) === 1)['label'],
        !empty($store['rating']) ? number_format((float) $store['rating'], 1) : '-',
        (string) (int) $store['total_orders'],
        (string) (int) $store['completed_orders'],
        (string) (int) $store['total_revenue'],
    ], $stores);
    output_csv_download(
        'rekap-toko-pesanan-' . date('Ymd-His') . '.csv',
        ['Nama Toko', 'Operasional', 'Rating', 'Total Pesanan', 'Selesai', 'Total Penjualan (Rp)'],
        $rows
    );
}

if ($mode === 'mitra') {
    $mitras = fetch_mitra_delivery_summary($koneksi, $filters);
    $rows = array_map(static fn(array $mitra): array => [
        (string) $mitra['nama_mitra'],
        (string) (int) $mitra['total_deliveries'],
        (string) (int) $mitra['active_deliveries'],
        (string) (int) $mitra['completed_deliveries'],
        format_duration_minutes($mitra['avg_minutes'] ?? null),
        (string) (int) $mitra['total_revenue'],
    ], $mitras);
    output_csv_download(
        'rekap-mitra-pesanan-' . date('Ymd-His') . '.csv',
        ['Nama Mitra', 'Total Antar', 'Sedang Dikirim', 'Selesai', 'Rata-Rata Selesai', 'Total Penjualan (Rp)'],
        $rows
    );
}

if ($mode === 'bayar') {
    $payments = fetch_order_payment_summary($koneksi, $filters);
    $rows = array_map(static fn(array $pay): array => [
        (string) $pay['label'],
        (string) (int) $pay['order_count'],
        (string) (int) $pay['revenue'],
    ], $payments);
    output_csv_download(
        'rekap-pembayaran-pesanan-' . date('Ymd-His') . '.csv',
        ['Metode Pembayaran', 'Total Pesanan', 'Total Penjualan (Rp)'],
        $rows
    );
}

if ($mode === 'items') {
    $items = fetch_order_item_summary($koneksi, $filters);
    $rows = array_map(static fn(array $item): array => [
        (string) $item['nama_menu'],
        (string) $item['nama_toko'],
        (string) (int) $item['qty_sold'],
        (string) (int) $item['revenue'],
    ], $items);
    output_csv_download(
        'rekap-menu-pesanan-' . date('Ymd-His') . '.csv',
        ['Nama Menu', 'Toko', 'Terjual (Porsi)', 'Total Penjualan (Rp)'],
        $rows
    );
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
    foreach (array_chunk($orderIds, 500) as $chunkIds) {
        $placeholders = implode(',', array_fill(0, count($chunkIds), '?'));
        $itemStmt = $koneksi->prepare(
            "SELECT id_pesanan, nama_menu, jumlah
             FROM detail_pesanan
             WHERE id_pesanan IN ($placeholders)
             ORDER BY id_detail ASC"
        );
        $itemStmt->bind_param(str_repeat('i', count($chunkIds)), ...$chunkIds);
        $itemStmt->execute();
        foreach ($itemStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $item) {
            $itemsByOrder[(int) $item['id_pesanan']][] = $item['nama_menu'] . ' x' . (int) $item['jumlah'];
        }
    }
}

$rows = array_map(static function (array $order) use ($itemsByOrder): array {
    $oid = (int) $order['id_pesanan'];
    return [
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
}, $orders);

output_csv_download(
    'laporan-pesanan-' . date('Ymd-His') . '.csv',
    [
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
    ],
    $rows
);
