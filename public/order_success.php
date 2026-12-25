<?php
require_once '../app/config/security.php';
start_secure_session();
require_once '../app/config/database.php';

$id = filter_input(INPUT_GET, 'id', FILTER_VALIDATE_INT);
$toko = filter_input(INPUT_GET, 'toko', FILTER_VALIDATE_INT);
if (!$id || !$toko) {
    header('Location: index.php');
    exit;
}

$recentOrders = $_SESSION['recent_orders'] ?? [];
if (!is_array($recentOrders) || (int) ($recentOrders[$id] ?? 0) !== $toko) {
    header('Location: cek_pesanan.php?id=' . (int) $id);
    exit;
}

$bundle = fetch_public_order_with_details($koneksi, (int) $id, (int) $toko);
if (!$bundle) {
    header('Location: index.php');
    exit;
}
$order = $bundle['order'];
$details = $bundle['details'];
$reorderItems = build_reorder_items_payload($details);

$statusLabels = order_status_labels();
$statusKey = (string) ($order['status'] ?? 'baru');
$statusText = $statusLabels[$statusKey] ?? $statusKey;
$statusMetaMap = [
    'baru' => ['title' => 'Pesanan Berhasil Dibuat', 'icon' => '✓'],
    'diproses' => ['title' => 'Pesanan Sedang Diproses', 'icon' => '✓'],
    'dikirim' => ['title' => 'Pesanan Dalam Pengiriman', 'icon' => '✓'],
    'selesai' => ['title' => 'Pesanan Selesai', 'icon' => '✓'],
    'dibatalkan' => ['title' => 'Pesanan Dibatalkan', 'icon' => '✕'],
];
$receiptHeader = $statusMetaMap[$statusKey] ?? ['title' => 'Pesanan Berhasil Dibuat', 'icon' => '✓'];
$receiptStatusBadge = public_order_status_badge($statusKey);
$storeWaCta = order_store_whatsapp_cta($order, $details);
$storeWaLabel = $storeWaCta['label'];
$storeWaUrl = $storeWaCta['url'];
?>
<!doctype html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width,initial-scale=1">
    <meta name="robots" content="noindex,nofollow">
    <title>Pesanan #<?= (int)$order['id_pesanan'] ?> - <?= e($order['nama_toko']) ?></title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= asset_version() ?>">
    <style>
        .success-wrap{max-width:640px;margin:48px auto;padding:0 20px}
        .success-card{background:var(--card);border:1px solid var(--border);border-radius:20px;padding:32px;box-shadow:0 12px 36px rgba(0,0,0,.25)}
        .success-icon{width:56px;height:56px;margin:0 auto 16px;border-radius:50%;background:rgba(34,197,94,.15);color:var(--green);display:flex;align-items:center;justify-content:center;font-size:28px;font-weight:800}
        .success-icon.is-cancelled{background:rgba(239,68,68,.15);color:var(--red)}
        .success-header{text-align:center;margin-bottom:24px}
        .success-header h1{font-size:24px;margin-bottom:6px;color:var(--text)}
        .success-header p{color:var(--text-muted);font-size:14px}
        .success-meta{display:grid;gap:10px;padding:16px 0;border-top:1px solid var(--border);border-bottom:1px solid var(--border);margin-bottom:18px;font-size:14px}
        .success-row{display:flex;justify-content:space-between;gap:12px}
        .success-row span:first-child{color:var(--text-muted)}
        .success-status{display:inline-block;padding:3px 10px;border-radius:999px;font-weight:700;font-size:12px}
        .success-items{display:grid;gap:10px;margin-bottom:18px}
        .success-items-heading{font-size:12px;font-weight:700;text-transform:uppercase;letter-spacing:.5px;color:var(--text-muted);margin-bottom:10px}
        .success-item{display:flex;justify-content:space-between;gap:12px;font-size:14px}
        .success-total{display:flex;justify-content:space-between;font-size:18px;font-weight:800;padding-top:14px;border-top:1px solid var(--border);color:var(--accent)}
        .success-actions{display:flex;gap:10px;flex-wrap:wrap;margin-top:24px}
        .success-actions a{flex:1;min-width:160px;text-align:center;padding:13px 18px;border-radius:12px;text-decoration:none;font-weight:700}
        .btn-back-store{background:var(--accent);color:#0f1623}
        .btn-back-store:hover{background:#e09800}
        .btn-back-home{background:var(--bg);border:1px solid var(--border);color:var(--text)}
    </style>
</head>
<body>
<header class="topbar">
    <a href="index.php" class="logo">
        <div class="logo-icon">🍜</div>
        <div class="logo-text">STREET FOOD<small>Gegerkalong</small></div>
    </a>
    <div class="topbar-right">
        <?php $sessionOrderCount = session_recent_order_count(); ?>
        <a class="btn-nav-link" href="cek_pesanan.php" aria-label="<?= $sessionOrderCount > 0 ? 'Cek Status Pesanan (' . $sessionOrderCount . ' pesanan di sesi ini)' : 'Cek Status Pesanan' ?>">
            <span aria-hidden="true">🧾</span>
            <span>Cek Pesanan</span>
            <?php if ($sessionOrderCount > 0): ?>
            <span class="nav-order-badge" aria-hidden="true"><?= $sessionOrderCount ?></span>
            <?php endif; ?>
        </a>
        <?php if (!empty($_SESSION['login'])): ?>
        <a class="btn-login" href="<?= app_url('admin/dashboard.php') ?>" aria-label="Buka Dashboard">
            <i aria-hidden="true" style="font-style:normal">📊</i>
            <span>Dashboard</span>
        </a>
        <?php endif; ?>
    </div>
</header>
<main class="success-wrap">
    <div class="success-card">
        <div class="success-header">
            <div class="success-icon<?= $statusKey === 'dibatalkan' ? ' is-cancelled' : '' ?>"><?= e($receiptHeader['icon']) ?></div>
            <h1><?= e($receiptHeader['title']) ?></h1>
            <p><?= e($order['nama_toko']) ?></p>
        </div>

        <div class="success-meta">
            <div class="success-row">
                <span>Nomor Pesanan</span>
                <span class="receipt-code-wrap">
                    <strong>#<?= (int)$order['id_pesanan'] ?></strong>
                    <button type="button" id="copyOrderCodeBtn" class="btn-copy-code" data-copy-order="#<?= (int)$order['id_pesanan'] ?>">Salin</button>
                </span>
            </div>
            <div class="success-row">
                <span>Waktu Pesan</span>
                <strong><?= e(date('d M Y, H:i', strtotime((string) $order['tanggal_pesanan']))) ?> WIB</strong>
            </div>
            <div class="success-row">
                <span>Pemesan</span>
                <strong><?= e($order['nama_pemesan']) ?></strong>
            </div>
            <div class="success-row">
                <span>Telepon</span>
                <strong><?= e($order['no_telepon']) ?></strong>
            </div>
            <div class="success-row">
                <span>Status</span>
                <span class="success-status <?= e($receiptStatusBadge) ?>"><?= e($statusText) ?></span>
            </div>
            <?php if (!empty($order['status_updated_at'])): ?>
            <div class="success-row">
                <span>Status Diperbarui</span>
                <strong><?= e(date('d M Y, H:i', strtotime((string) $order['status_updated_at']))) ?> WIB</strong>
            </div>
            <?php endif; ?>
            <?php if (($order['status'] ?? '') === 'dibatalkan' && !empty($order['alasan_batal'])): ?>
            <div class="success-row">
                <span>Alasan Pembatalan</span>
                <strong><?= e($order['alasan_batal']) ?></strong>
            </div>
            <?php endif; ?>
            <?php if (!empty($order['metode_pembayaran'])): ?>
            <div class="success-row">
                <span>Pembayaran</span>
                <strong><?= e($order['metode_pembayaran']) ?></strong>
            </div>
            <?php endif; ?>
            <div class="success-row">
                <span>Pengiriman / Mitra</span>
                <strong><?= e(!empty($order['nama_mitra']) ? $order['nama_mitra'] : 'Ambil Langsung / Pesan di Tempat') ?></strong>
            </div>
            <?php if (!empty($order['alamat_pengiriman'])):
                $deliveryMapsUrl = google_maps_search_url($order['alamat_pengiriman']);
            ?>
            <div class="success-row">
                <span>Alamat Pengantaran</span>
                <span class="courier-contact-group">
                    <span><?= e($order['alamat_pengiriman']) ?></span>
                    <button type="button" id="copyDeliveryAddressBtn" class="btn-copy-code" data-copy-text="<?= e($order['alamat_pengiriman']) ?>">Salin</button>
                    <?php if ($deliveryMapsUrl !== null): ?>
                    <a class="courier-map-link" href="<?= e($deliveryMapsUrl) ?>" target="_blank" rel="noopener">Buka Maps</a>
                    <?php endif; ?>
                </span>
            </div>
            <?php endif; ?>
            <?php if (!empty($order['lokasi_toko'])):
                $storeMapsUrl = google_maps_search_url($order['lokasi_toko']);
            ?>
            <div class="success-row">
                <span>Lokasi Toko</span>
                <span class="courier-contact-group">
                    <span><?= e($order['lokasi_toko']) ?></span>
                    <button type="button" id="copyStoreAddressBtn" class="btn-copy-code" data-copy-text="<?= e($order['lokasi_toko']) ?>">Salin</button>
                    <?php if ($storeMapsUrl !== null): ?>
                    <a class="courier-map-link" href="<?= e($storeMapsUrl) ?>" target="_blank" rel="noopener">Buka Maps</a>
                    <?php endif; ?>
                </span>
            </div>
            <?php endif; ?>
            <?php $receiptStoreTelUrl = tel_url($order['telepon_toko'] ?? null); ?>
            <?php if ($receiptStoreTelUrl !== null): ?>
            <div class="success-row">
                <span>Telepon Toko</span>
                <a class="courier-call-link" href="<?= e($receiptStoreTelUrl) ?>"><?= e($order['telepon_toko']) ?></a>
            </div>
            <?php endif; ?>
            <?php if (!empty($order['catatan'])): ?>
            <div class="success-row">
                <span>Catatan</span>
                <span><?= e($order['catatan']) ?></span>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($details):
            $totalReceiptQty = array_sum(array_map(static fn(array $d): int => (int) ($d['jumlah'] ?? 0), $details));
        ?>
        <div class="success-items-heading">Rincian Pesanan (<?= number_format($totalReceiptQty) ?> porsi)</div>
        <div class="success-items">
            <?php foreach ($details as $d): ?>
            <div class="success-item">
                <span><?= e($d['nama_menu']) ?> × <?= (int)$d['jumlah'] ?><?php if ((int)$d['jumlah'] > 1 && (int)($d['harga_satuan'] ?? 0) > 0): ?> <small class="item-unit-price">(@ Rp <?= number_format((int)$d['harga_satuan'], 0, ',', '.') ?>)</small><?php endif; ?></span>
                <strong>Rp <?= number_format((int)$d['subtotal'], 0, ',', '.') ?></strong>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="success-total">
            <span>Total</span>
            <span>Rp <?= number_format((int)$order['total'], 0, ',', '.') ?></span>
        </div>

        <?php if (in_array($statusKey, ['baru', 'diproses', 'dikirim'], true)): ?>
        <div class="track-auto-refresh" id="receiptAutoRefreshBar"
             data-refresh-url="<?= e('order_success.php?id=' . (int) $order['id_pesanan'] . '&toko=' . (int) $order['id_toko']) ?>"
             role="status">
            <span><span id="receiptAutoRefreshText">Memperbarui status otomatis dalam 30 dtk</span></span>
            <button type="button" id="toggleReceiptRefreshBtn" class="track-auto-refresh-btn" aria-pressed="false">Jeda</button>
        </div>
        <?php endif; ?>

        <div class="success-actions">
            <?php if ($storeWaUrl !== null): ?>
            <a class="btn-whatsapp-public" href="<?= e($storeWaUrl) ?>" target="_blank" rel="noopener"><?= e($storeWaLabel) ?></a>
            <?php endif; ?>
            <?php if ($reorderItems): ?>
            <button type="button" id="reorderBtn" class="btn-reorder"
                data-store-id="<?= (int) $order['id_toko'] ?>"
                data-items="<?= e(json_encode($reorderItems, JSON_UNESCAPED_UNICODE)) ?>">Pesan Lagi</button>
            <?php endif; ?>
            <button type="button" id="printReceiptBtn" class="btn-print-receipt">Cetak / Simpan Struk</button>
            <?php if ($statusKey === 'selesai'): ?>
            <a class="track-btn-review" href="page_menu.php?id_toko=<?= (int) $toko ?>#reviews">★ Beri Ulasan</a>
            <?php endif; ?>
            <a class="btn-back-store" href="cek_pesanan.php?id=<?= (int)$order['id_pesanan'] ?>">Lacak Status Pesanan</a>
            <a class="btn-back-home" href="page_menu.php?id_toko=<?= (int)$toko ?>">Kembali ke Toko</a>
            <a class="btn-back-home" href="index.php">Daftar Toko</a>
        </div>
    </div>
</main>
<script src="assets/js/receipt.js?v=<?= asset_version() ?>"></script>
<script>
try {
    const orderId = <?= (int) $order['id_pesanan'] ?>;
    const clearedKey = 'streetfood_cart_cleared_' + orderId;
    let alreadyCleared = false;
    try {
        alreadyCleared = typeof sessionStorage !== 'undefined' && sessionStorage.getItem(clearedKey) === '1';
    } catch (_) {}
    if (!alreadyCleared) {
        if (typeof window !== 'undefined' && typeof window.streetfoodClearStoreCart === 'function') {
            window.streetfoodClearStoreCart(<?= (int)$toko ?>);
        }
        try {
            if (typeof sessionStorage !== 'undefined') sessionStorage.setItem(clearedKey, '1');
        } catch (_) {}
    }
    if (typeof window !== 'undefined' && typeof window.streetfoodRememberRecentOrder === 'function') {
        window.streetfoodRememberRecentOrder({
            id: orderId,
            toko: <?= json_encode((string) $order['nama_toko'], JSON_UNESCAPED_UNICODE) ?>,
            total: <?= (int) $order['total'] ?>,
            created_at: <?= json_encode(date('d M Y, H:i', strtotime((string) $order['tanggal_pesanan'])), JSON_UNESCAPED_UNICODE) ?>
        });
    }
} catch (_) {}
</script>
<script>
if (typeof window !== 'undefined' && typeof window.streetfoodBindPublicAutoRefresh === 'function') {
    window.streetfoodBindPublicAutoRefresh({
        barId: 'receiptAutoRefreshBar',
        textId: 'receiptAutoRefreshText',
        btnId: 'toggleReceiptRefreshBtn',
        pauseKey: 'streetfood_receipt_autorefresh_paused',
        getTargetUrl: (bar) => (bar.dataset && bar.dataset.refreshUrl) || '',
    });
}
</script>
</body>
</html>
