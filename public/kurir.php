<?php
require_once '../app/config/security.php';
start_secure_session();
require_once '../app/config/database.php';
require_once '../app/views/layout/public_error.php';

$isPost = $_SERVER['REQUEST_METHOD'] === 'POST';
$token = strtolower(trim((string) ($isPost ? ($_POST['token'] ?? '') : ($_GET['token'] ?? ''))));

if ($isPost) {
    verify_csrf();
}

$lookupWindow = 600;
if (is_rate_limited('courier_lookup', 30, $lookupWindow)) {
    render_public_error(
        'Terlalu Banyak Percobaan',
        'Terlalu banyak percobaan membuka tautan kurir. Silakan tunggu beberapa menit.',
        'index.php',
        'Daftar Toko',
        429
    );
}

if (!preg_match('/^[a-f0-9]{32}$/', $token)) {
    record_rate_attempt('courier_lookup', $lookupWindow);
    render_public_error(
        'Tautan Kurir Tidak Valid',
        'Tautan pengiriman tidak ditemukan atau sudah tidak berlaku.',
        'index.php',
        'Daftar Toko',
        404
    );
}

$stmt = $koneksi->prepare(
    'SELECT p.*, t.nama_toko, t.lokasi AS lokasi_toko, t.no_telepon AS telepon_toko, t.catatan_toko,
            m.nama_mitra, b.metode_pembayaran
     FROM pesanan p
     JOIN toko t ON t.id_toko = p.id_toko
     JOIN mitra m ON m.id_mitra = p.id_mitra
     LEFT JOIN bayar b ON b.id_metode = p.id_metode
     WHERE p.delivery_token = ? AND p.id_mitra IS NOT NULL
     LIMIT 1'
);
$stmt->bind_param('s', $token);
$stmt->execute();
$order = $stmt->get_result()->fetch_assoc();

if (!$order) {
    record_rate_attempt('courier_lookup', $lookupWindow);
    render_public_error(
        'Tautan Kurir Tidak Valid',
        'Tautan pengiriman tidak ditemukan atau sudah diganti oleh pihak toko.',
        'index.php',
        'Daftar Toko',
        404
    );
}

clear_rate_limit('courier_lookup');

if ($isPost) {
    $requestedNext = trim((string) ($_POST['next_status'] ?? ''));
    $currentStatus = (string) ($order['status'] ?? '');
    $allowedNext = courier_allowed_next_status($currentStatus);

    if ($allowedNext === null || $requestedNext !== $allowedNext) {
        render_public_error(
            'Status Tidak Dapat Diubah',
            'Status pesanan saat ini tidak mengizinkan perubahan tersebut.',
            'kurir.php?token=' . urlencode($token),
            'Muat Ulang Tautan',
            400
        );
    }

    $orderId = (int) $order['id_pesanan'];
    $upd = $koneksi->prepare(
        'UPDATE pesanan SET status = ?, status_updated_at = NOW() WHERE id_pesanan = ? AND delivery_token = ? AND status = ?'
    );
    $upd->bind_param('siss', $allowedNext, $orderId, $token, $currentStatus);
    $upd->execute();

    $resultFlag = $upd->affected_rows === 1 ? $allowedNext : 'conflict';
    header('Location: kurir.php?token=' . urlencode($token) . '&updated=' . urlencode($resultFlag));
    exit;
}

$detailStmt = $koneksi->prepare(
    'SELECT nama_menu, harga_satuan, jumlah, subtotal
     FROM detail_pesanan
     WHERE id_pesanan = ?
     ORDER BY id_detail ASC'
);
$orderId = (int) $order['id_pesanan'];
$detailStmt->bind_param('i', $orderId);
$detailStmt->execute();
$details = $detailStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$statusMeta = [
    'baru' => 'Menunggu Diambil',
    'diproses' => 'Siap / Sedang Disiapkan',
    'dikirim' => 'Dalam Pengiriman',
    'selesai' => 'Selesai Terkirim',
    'dibatalkan' => 'Dibatalkan',
];
$statusKey = (string) ($order['status'] ?? 'baru');
$statusLabel = $statusMeta[$statusKey] ?? ucfirst($statusKey);
$statusBadgeClass = public_order_status_badge($statusKey);
$nextStatus = courier_allowed_next_status($statusKey);
$updatedFlag = trim((string) ($_GET['updated'] ?? ''));

$storeTelHref = tel_url($order['telepon_toko'] ?? null) ?? '';
$customerTelHref = tel_url($order['no_telepon'] ?? null) ?? '';
$storeMapsUrl = google_maps_search_url($order['lokasi_toko'] ?? null);
$deliveryMapsUrl = google_maps_search_url($order['alamat_pengiriman'] ?? null);
$storeWaHref = whatsapp_url(
    $order['telepon_toko'] ?? '',
    "Halo *{$order['nama_toko']}*, saya kurir {$order['nama_mitra']} untuk pesanan *#{$orderId}*."
);
$customerWaNotes = [
    'baru' => "pesanan *#{$orderId}* dari *{$order['nama_toko']}* sedang menunggu konfirmasi.",
    'diproses' => "pesanan *#{$orderId}* dari *{$order['nama_toko']}* akan segera saya ambil.",
    'dikirim' => "pesanan *#{$orderId}* dari *{$order['nama_toko']}* sedang dalam perjalanan menuju lokasi Anda.",
    'selesai' => "pesanan *#{$orderId}* dari *{$order['nama_toko']}* sudah tiba/selesai. Terima kasih!",
    'dibatalkan' => "pesanan *#{$orderId}* dari *{$order['nama_toko']}* telah dibatalkan."
        . (!empty($order['alasan_batal']) ? " Alasan: {$order['alasan_batal']}" : ''),
];
$customerWaText = "Halo *{$order['nama_pemesan']}*, saya kurir {$order['nama_mitra']}: "
    . ($customerWaNotes[$statusKey] ?? "informasi pesanan *#{$orderId}* dari *{$order['nama_toko']}*.");
if (!empty($order['alamat_pengiriman'])) {
    $customerWaText .= "\nAlamat antar: {$order['alamat_pengiriman']}";
}
$customerWaHref = whatsapp_url($order['no_telepon'] ?? '', $customerWaText);
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <title>Pengiriman #<?= $orderId ?> – <?= e($order['nama_mitra']) ?></title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= asset_version() ?>">
</head>
<body>
<header class="topbar">
    <a href="index.php" class="logo">
        <div class="logo-icon">🍜</div>
        <div class="logo-text">STREET FOOD<small>Portal Kurir</small></div>
    </a>
    <div class="topbar-right">
        <a href="kurir.php?token=<?= urlencode($token) ?>" class="btn-nav-link" title="Muat ulang status pengiriman" aria-label="Muat ulang status pengiriman">
            <i class="fas fa-rotate-right" aria-hidden="true"></i>
            <span>Muat Ulang</span>
        </a>
        <span class="bayar-badge">
            <i class="fas fa-motorcycle" aria-hidden="true"></i>
            <?= e($order['nama_mitra']) ?>
        </span>
    </div>
</header>

<main class="track-wrap">
    <?php if ($updatedFlag === 'dikirim'): ?>
    <div class="review-alert review-alert-success" role="status">
        <i class="fas fa-motorcycle" aria-hidden="true"></i>
        <span>Status diperbarui menjadi <strong>Dalam Pengiriman</strong>. Hati-hati di jalan!</span>
    </div>
    <?php elseif ($updatedFlag === 'selesai'): ?>
    <div class="review-alert review-alert-success" role="status">
        <i class="fas fa-circle-check" aria-hidden="true"></i>
        <span>Pengantaran selesai dikonfirmasi. Terima kasih!</span>
    </div>
    <?php elseif ($updatedFlag === 'conflict'): ?>
    <div class="review-alert review-alert-error" role="alert">
        <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
        <span>Status pesanan sudah berubah sebelum dikonfirmasi. Periksa status terbaru di bawah ini.</span>
    </div>
    <?php endif; ?>

    <section class="track-card track-result">
        <div class="track-result-top">
            <div>
                <div class="track-order-id receipt-code-wrap">
                    <span>Pengiriman Pesanan #<?= $orderId ?></span>
                    <button type="button" id="copyOrderCodeBtn" class="btn-copy-code" data-copy-order="#<?= $orderId ?>">Salin</button>
                </div>
                <h1 class="track-store-title"><?= e($order['nama_toko']) ?></h1>
                <p class="track-date">
                    <i class="far fa-clock" aria-hidden="true"></i>
                    <?= e(date('d M Y, H:i', strtotime((string) $order['tanggal_pesanan']))) ?> WIB
                </p>
                <?php if (!empty($order['status_updated_at'])): ?>
                <p class="track-updated-at">
                    Status diperbarui: <?= e(date('d M Y, H:i', strtotime((string) $order['status_updated_at']))) ?> WIB
                </p>
                <?php endif; ?>
            </div>
            <span class="track-status-pill <?= e($statusBadgeClass) ?>">
                <?= e($statusLabel) ?>
            </span>
        </div>

        <div class="track-meta">
            <div class="track-meta-row">
                <span>Ambil di Toko</span>
                <strong><?= e($order['nama_toko']) ?></strong>
            </div>
            <?php if (!empty($order['lokasi_toko'])): ?>
            <div class="track-meta-row">
                <span>Lokasi Toko</span>
                <span class="courier-contact-group">
                    <span><?= e($order['lokasi_toko']) ?></span>
                    <button type="button" id="copyCourierStoreAddressBtn" class="btn-copy-code"
                        data-copy-text="<?= e($order['lokasi_toko']) ?>">Salin</button>
                    <?php if ($storeMapsUrl !== null): ?>
                    <a class="courier-map-link" href="<?= e($storeMapsUrl) ?>" target="_blank" rel="noopener">
                        <i class="fas fa-location-dot" aria-hidden="true"></i> Maps
                    </a>
                    <?php endif; ?>
                </span>
            </div>
            <?php endif; ?>
            <?php if ($storeTelHref !== ''): ?>
            <div class="track-meta-row">
                <span>Telepon Toko</span>
                <span class="courier-contact-group">
                    <a class="courier-call-link" href="<?= e($storeTelHref) ?>">
                        <i class="fas fa-phone" aria-hidden="true"></i> <?= e($order['telepon_toko']) ?>
                    </a>
                    <?php if ($storeWaHref !== null): ?>
                    <a class="hero-wa-link" href="<?= e($storeWaHref) ?>" target="_blank" rel="noopener">
                        <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat WA
                    </a>
                    <?php endif; ?>
                </span>
            </div>
            <?php endif; ?>
            <?php $courierStoreNotice = trim((string) ($order['catatan_toko'] ?? '')); ?>
            <?php if ($courierStoreNotice !== ''): ?>
            <div class="track-meta-row">
                <span>Info Toko</span>
                <span><?= e($courierStoreNotice) ?></span>
            </div>
            <?php endif; ?>
            <div class="track-meta-row">
                <span>Penerima</span>
                <strong><?= e($order['nama_pemesan']) ?></strong>
            </div>
            <div class="track-meta-row">
                <span>Telepon Penerima</span>
                <?php if ($customerTelHref !== ''): ?>
                <span class="courier-contact-group">
                    <a class="courier-call-link" href="<?= e($customerTelHref) ?>">
                        <i class="fas fa-phone" aria-hidden="true"></i> <?= e($order['no_telepon']) ?>
                    </a>
                    <?php if ($customerWaHref !== null): ?>
                    <a class="hero-wa-link" href="<?= e($customerWaHref) ?>" target="_blank" rel="noopener">
                        <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat WA
                    </a>
                    <?php endif; ?>
                </span>
                <?php else: ?>
                <strong><?= e($order['no_telepon']) ?></strong>
                <?php endif; ?>
            </div>
            <div class="track-meta-row">
                <span>Alamat Antar</span>
                <?php if (!empty($order['alamat_pengiriman'])): ?>
                <span class="courier-contact-group">
                    <strong><?= e($order['alamat_pengiriman']) ?></strong>
                    <button type="button" id="copyCourierAddressBtn" class="btn-copy-code"
                        data-copy-address="<?= e($order['alamat_pengiriman']) ?>">Salin</button>
                    <?php if ($deliveryMapsUrl !== null): ?>
                    <a class="courier-map-link" href="<?= e($deliveryMapsUrl) ?>" target="_blank" rel="noopener">
                        <i class="fas fa-location-dot" aria-hidden="true"></i> Maps
                    </a>
                    <?php endif; ?>
                </span>
                <?php else: ?>
                <strong>Koordinasi langsung via telepon pemesan</strong>
                <?php endif; ?>
            </div>
            <div class="track-meta-row">
                <span>Pembayaran</span>
                <strong><?= e($order['metode_pembayaran'] ?: 'Bayar di Tempat') ?></strong>
            </div>
            <?php if (!empty($order['catatan'])): ?>
            <div class="track-meta-row">
                <span>Catatan</span>
                <span><?= e($order['catatan']) ?></span>
            </div>
            <?php endif; ?>
        </div>

        <?php if ($details):
            $totalCourierQty = array_sum(array_map(static fn(array $item): int => (int) ($item['jumlah'] ?? 0), $details));
        ?>
        <div class="track-items">
            <h3>Daftar Item (<?= number_format($totalCourierQty) ?> porsi)</h3>
            <?php foreach ($details as $item): ?>
            <div class="track-item-row">
                <span><?= e($item['nama_menu']) ?> × <?= (int) $item['jumlah'] ?><?php if ((int) $item['jumlah'] > 1 && (int) ($item['harga_satuan'] ?? 0) > 0): ?> <small class="item-unit-price">(@ Rp <?= number_format((int) $item['harga_satuan'], 0, ',', '.') ?>)</small><?php endif; ?></span>
                <strong>Rp <?= number_format((int) $item['subtotal'], 0, ',', '.') ?></strong>
            </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <div class="track-total">
            <span>Total Tagihan</span>
            <span>Rp <?= number_format((int) $order['total'], 0, ',', '.') ?></span>
        </div>

        <div class="courier-actions">
            <?php if ($nextStatus === 'dikirim'): ?>
            <form method="POST" action="kurir.php">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <input type="hidden" name="next_status" value="dikirim">
                <button type="submit" class="btn-track-submit courier-btn-primary">
                    <i class="fas fa-motorcycle" aria-hidden="true"></i> Mulai Antar (Tandai Dikirim)
                </button>
            </form>
            <?php elseif ($nextStatus === 'selesai'): ?>
            <form method="POST" action="kurir.php">
                <?= csrf_field() ?>
                <input type="hidden" name="token" value="<?= e($token) ?>">
                <input type="hidden" name="next_status" value="selesai">
                <button type="submit" class="btn-track-submit courier-btn-complete">
                    <i class="fas fa-circle-check" aria-hidden="true"></i> Pesanan Tiba &amp; Selesai
                </button>
            </form>
            <?php elseif ($statusKey === 'selesai'): ?>
            <div class="review-alert review-alert-success" style="margin-bottom:0">
                <i class="fas fa-circle-check" aria-hidden="true"></i>
                <span>Pesanan sudah selesai dikirim. Tidak ada tindakan lanjutan.</span>
            </div>
            <?php else: ?>
            <div class="review-alert review-alert-error" style="margin-bottom:0">
                <i class="fas fa-ban" aria-hidden="true"></i>
                <?php if (!empty($order['alasan_batal'])): ?>
                <span><strong>Pesanan dibatalkan:</strong> <?= e($order['alasan_batal']) ?></span>
                <?php else: ?>
                <span>Pesanan ini telah dibatalkan.</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>
        </div>
        <?php if (in_array($statusKey, ['baru', 'diproses', 'dikirim'], true)): ?>
        <div class="track-auto-refresh" id="courierAutoRefreshBar" data-refresh-url="kurir.php?token=<?= urlencode($token) ?>" role="status">
            <span><i class="fas fa-rotate" aria-hidden="true"></i> <span id="courierAutoRefreshText">Memperbarui status otomatis dalam 30 dtk</span></span>
            <button type="button" id="toggleCourierRefreshBtn" class="track-auto-refresh-btn" aria-pressed="false">Jeda</button>
        </div>
        <?php endif; ?>
    </section>
</main>
<script src="assets/js/receipt.js?v=<?= asset_version() ?>"></script>
<script>
(() => {
    if (typeof window !== 'undefined' && typeof window.streetfoodBindSubmitGuard === 'function') {
        document.querySelectorAll('.courier-actions form').forEach((form) => {
            window.streetfoodBindSubmitGuard(form, form.querySelector('button[type="submit"]'), {
                pendingText: 'Memproses...',
                restoreHtml: true,
            });
        });
    }

    if (typeof window !== 'undefined' && typeof window.streetfoodBindPublicAutoRefresh === 'function') {
        window.streetfoodBindPublicAutoRefresh({
            barId: 'courierAutoRefreshBar',
            textId: 'courierAutoRefreshText',
            btnId: 'toggleCourierRefreshBtn',
            pauseKey: 'streetfood_courier_autorefresh_paused',
            getTargetUrl: (bar) => (bar.dataset && bar.dataset.refreshUrl) || '',
        });
    }
})();
</script>
</body>
</html>
