<?php
require_once '../app/config/app.php';
require_once '../app/config/security.php';
start_secure_session();
require_once '../app/config/database.php';

$prefillId = '';
$rawGetId = ltrim(trim((string) ($_GET['id'] ?? '')), "# \t\n\r\0\x0B");
if ($rawGetId !== '' && ctype_digit($rawGetId) && (int) $rawGetId > 0) {
    $prefillId = (string) (int) $rawGetId;
}

$inputOrderId = $prefillId;
$inputPhone = '';
$order = null;
$details = [];
$error = '';
$successNotice = '';
$sessionOrderLinks = [];

if ($_SERVER['REQUEST_METHOD'] === 'GET' && $prefillId !== '') {
    $recentSessionOrders = $_SESSION['recent_orders'] ?? [];
    $sessionOrderId = (int) $prefillId;
    if (is_array($recentSessionOrders) && isset($recentSessionOrders[$sessionOrderId])) {
        $bundle = fetch_public_order_with_details($koneksi, $sessionOrderId, (int) $recentSessionOrders[$sessionOrderId]);
        if ($bundle) {
            $order = $bundle['order'];
            $inputPhone = (string) ($order['no_telepon'] ?? '');
            $details = $bundle['details'];
        } else {
            unset($_SESSION['recent_orders'][$sessionOrderId]);
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verify_csrf();

    $rawOrderInput = trim((string) ($_POST['id_pesanan'] ?? ''));
    $cleanOrderInput = ltrim($rawOrderInput, "# \t\n\r\0\x0B");
    $inputOrderId = $cleanOrderInput;
    $inputPhone = trim((string) ($_POST['no_telepon'] ?? ''));
    $action = trim((string) ($_POST['action'] ?? 'lookup'));

    $lookupWindow = 10 * 60;
    if (is_rate_limited('order_lookup', 15, $lookupWindow)) {
        $error = 'Terlalu banyak percobaan pencarian. Silakan tunggu beberapa menit.';
    } else {
        $orderId = filter_var($cleanOrderInput, FILTER_VALIDATE_INT);
        try {
            if (!$orderId || $orderId < 1) {
                throw new InvalidArgumentException('Nomor pesanan tidak valid.');
            }
            $validatedPhone = validate_phone(post_text('no_telepon', 30));

            $bundle = fetch_public_order_with_details($koneksi, $orderId);
            $found = $bundle['order'] ?? null;

            if ($found && phones_match($validatedPhone, (string) $found['no_telepon'])) {
                clear_rate_limit('order_lookup');
                remember_session_order((int) $found['id_pesanan'], (int) $found['id_toko']);

                if ($action === 'cancel_order') {
                    $rawReason = post_text('alasan_batal', 200, false);
                    $cancelReason = $rawReason !== ''
                        ? mb_substr('Dibatalkan pelanggan: ' . $rawReason, 0, 255)
                        : 'Dibatalkan oleh pelanggan';
                    $upd = $koneksi->prepare(
                        "UPDATE pesanan
                         SET status = 'dibatalkan', alasan_batal = ?, status_updated_at = NOW()
                         WHERE id_pesanan = ? AND status = 'baru'"
                    );
                    $upd->bind_param('si', $cancelReason, $orderId);
                    $upd->execute();

                    if ($upd->affected_rows === 1) {
                        $successNotice = 'Pesanan #' . $orderId . ' berhasil dibatalkan.';
                    } else {
                        $error = 'Pesanan tidak dapat dibatalkan karena statusnya sudah berubah.';
                    }
                    $bundle = fetch_public_order_with_details($koneksi, $orderId) ?: $bundle;
                }

                $order = $bundle['order'];
                $details = $bundle['details'];
            } else {
                record_rate_attempt('order_lookup', $lookupWindow);
                $error = 'Pesanan tidak ditemukan atau nomor telepon tidak sesuai.';
            }
        } catch (Throwable $e) {
            record_rate_attempt('order_lookup', $lookupWindow);
            $error = 'Masukkan nomor pesanan dan nomor telepon yang valid.';
        }
    }
}

$rawSessionOrders = is_array($_SESSION['recent_orders'] ?? null) ? $_SESSION['recent_orders'] : [];
$sessionMap = [];
foreach (array_reverse($rawSessionOrders, true) as $sOrderId => $sTokoId) {
    $oid = (int) $sOrderId;
    $tid = (int) $sTokoId;
    if ($oid > 0 && $tid > 0) {
        $sessionMap[$oid] = $tid;
        if (count($sessionMap) >= 5) {
            break;
        }
    }
}
if ($sessionMap) {
    $sessionIds = array_keys($sessionMap);
    $ph = implode(',', array_fill(0, count($sessionIds), '?'));
    $sStmt = $koneksi->prepare(
        "SELECT p.id_pesanan, p.id_toko, p.total, p.status, t.nama_toko
         FROM pesanan p
         JOIN toko t ON t.id_toko = p.id_toko
         WHERE p.id_pesanan IN ($ph)
         ORDER BY p.id_pesanan DESC"
    );
    $sStmt->bind_param(str_repeat('i', count($sessionIds)), ...$sessionIds);
    $sStmt->execute();
    $validSessionIds = [];
    foreach ($sStmt->get_result()->fetch_all(MYSQLI_ASSOC) as $sRow) {
        $oid = (int) $sRow['id_pesanan'];
        if (($sessionMap[$oid] ?? 0) === (int) $sRow['id_toko']) {
            $sessionOrderLinks[] = $sRow;
            $validSessionIds[$oid] = true;
        }
    }
    foreach ($sessionIds as $sid) {
        if (!isset($validSessionIds[$sid])) {
            unset($_SESSION['recent_orders'][$sid]);
        }
    }
}

$statusLabels = order_status_labels();
$statusMeta = [
    'baru' => [
        'label' => $statusLabels['baru'],
        'desc' => 'Pesanan Anda sudah diterima dan sedang menunggu konfirmasi penjual.',
        'step' => 1,
    ],
    'diproses' => [
        'label' => $statusLabels['diproses'],
        'desc' => 'Penjual sedang menyiapkan pesanan Anda.',
        'step' => 2,
    ],
    'dikirim' => [
        'label' => $statusLabels['dikirim'],
        'desc' => 'Pesanan sedang dikirim oleh mitra pengiriman menuju tujuan Anda.',
        'step' => 3,
    ],
    'selesai' => [
        'label' => $statusLabels['selesai'],
        'desc' => 'Pesanan Anda telah selesai diproses. Terima kasih telah memesan!',
        'step' => 4,
    ],
    'dibatalkan' => [
        'label' => $statusLabels['dibatalkan'],
        'desc' => 'Pesanan ini telah dibatalkan.',
        'step' => 0,
    ],
];
?>
<!DOCTYPE html>
<html lang="id">

<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <title>Cek Status Pesanan – Street Food Gegerkalong</title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap"
        rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= asset_version() ?>">
</head>

<body>
    <header class="topbar">
        <a href="index.php" class="logo">
            <div class="logo-icon">🍜</div>
            <div class="logo-text">STREET FOOD<small>Gegerkalong</small></div>
        </a>
        <a href="index.php" class="back-btn"><i class="fas fa-arrow-left" aria-hidden="true"></i> Daftar Toko</a>
        <?php if (!empty($_SESSION['login'])): ?>
        <div class="topbar-right">
            <a class="btn-login" href="<?= app_url('admin/dashboard.php') ?>">
                <i class="fa-solid fa-gauge" aria-hidden="true"></i>
                <span>Dashboard</span>
            </a>
        </div>
        <?php endif; ?>
    </header>

    <main class="track-wrap">
        <section class="track-card">
            <div class="track-header">
                <h1><i class="fas fa-receipt" aria-hidden="true"></i> Cek Status Pesanan</h1>
                <p>Masukkan nomor pesanan dan nomor telepon yang digunakan saat checkout untuk melihat status terbaru.</p>
            </div>

            <?php if ($successNotice !== ''): ?>
            <div class="review-alert review-alert-success" role="status">
                <i class="fas fa-check-circle" aria-hidden="true"></i>
                <span><?= e($successNotice) ?></span>
            </div>
            <?php endif; ?>

            <?php if ($error !== ''): ?>
            <div class="review-alert review-alert-error" role="alert">
                <i class="fas fa-exclamation-triangle" aria-hidden="true"></i>
                <span><?= e($error) ?></span>
            </div>
            <?php endif; ?>

            <form method="POST" action="cek_pesanan.php" class="track-form">
                <?= csrf_field() ?>
                <div class="track-field">
                    <label for="id_pesanan">Nomor Pesanan</label>
                    <input id="id_pesanan" name="id_pesanan" type="text" inputmode="numeric"
                        placeholder="Contoh: 12 atau #12" maxlength="15"
                        pattern="\s*#?[1-9]\d*\s*" title="Masukkan ID pesanan berupa angka positif (contoh: 12 atau #12)"
                        value="<?= e($inputOrderId) ?>" required>
                </div>
                <div class="track-field">
                    <label for="no_telepon">Nomor Telepon Pemesan</label>
                    <input id="no_telepon" name="no_telepon" type="tel"
                        placeholder="Contoh: 081234567890" maxlength="30"
                        <?= phone_input_attrs() ?>
                        value="<?= e($inputPhone) ?>"<?= (!$order && $prefillId !== '' && $_SERVER['REQUEST_METHOD'] !== 'POST') ? ' autofocus' : '' ?> required>
                </div>
                <button type="submit" class="btn-track-submit">
                    <i class="fas fa-search" aria-hidden="true"></i> Lacak Pesanan
                </button>
            </form>

            <?php if ($sessionOrderLinks): ?>
            <div class="session-orders-box" aria-label="Pesanan aktif sesi ini">
                <div class="recent-orders-header">
                    <span><i class="fas fa-bolt" aria-hidden="true"></i> Pesanan Sesi Ini (Buka Langsung)</span>
                </div>
                <div class="recent-orders-list">
                    <?php foreach ($sessionOrderLinks as $so):
                        $isCurrentSessionOrder = $order && (int) $order['id_pesanan'] === (int) $so['id_pesanan'];
                        $soStatus = (string) ($so['status'] ?? 'baru');
                        $soStatusLabel = $statusLabels[$soStatus] ?? ucfirst($soStatus);
                        $soBadgeClass = public_order_status_badge($soStatus);
                    ?>
                    <a href="cek_pesanan.php?id=<?= (int) $so['id_pesanan'] ?>"
                       data-session-order-id="<?= (int) $so['id_pesanan'] ?>"
                       class="recent-order-chip<?= $isCurrentSessionOrder ? ' is-active' : '' ?>">
                        <strong>#<?= (int) $so['id_pesanan'] ?></strong>
                        <span><?= e($so['nama_toko']) ?> · Rp <?= number_format((int) $so['total'], 0, ',', '.') ?></span>
                        <span class="session-chip-status <?= e($soBadgeClass) ?>"><?= e($soStatusLabel) ?></span>
                    </a>
                    <?php endforeach; ?>
                </div>
            </div>
            <?php endif; ?>

            <div id="recentOrdersBox" class="recent-orders-box" hidden>
                <div class="recent-orders-header">
                    <span><i class="fas fa-clock-rotate-left" aria-hidden="true"></i> Pesanan Terakhir di Perangkat Ini</span>
                    <button type="button" id="clearRecentOrdersBtn" class="recent-orders-clear">Hapus Riwayat</button>
                </div>
                <div id="recentOrdersList" class="recent-orders-list"></div>
                <div id="recentOrdersHint" class="recent-orders-hint" role="status" hidden></div>
            </div>
        </section>

        <?php if ($order):
            $statusKey = (string) ($order['status'] ?? 'baru');
            $meta = $statusMeta[$statusKey] ?? [
                'label' => ucfirst($statusKey),
                'desc' => '',
                'step' => 1,
            ];
            $statusBadgeClass = public_order_status_badge($statusKey);
            $currentStep = (int) $meta['step'];
        ?>
        <section class="track-card track-result" aria-live="polite">
            <div class="track-result-top">
                <div>
                    <div class="track-order-id receipt-code-wrap">
                        <span>Pesanan #<?= (int) $order['id_pesanan'] ?></span>
                        <button type="button" id="copyOrderCodeBtn" class="btn-copy-code" data-copy-order="#<?= (int) $order['id_pesanan'] ?>">Salin</button>
                    </div>
                    <h2><?= e($order['nama_toko']) ?></h2>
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
                    <?= e($meta['label']) ?>
                </span>
            </div>

            <?php if ($meta['desc'] !== ''): ?>
            <p class="track-status-desc"><?= e($meta['desc']) ?></p>
            <?php endif; ?>

            <?php if ($statusKey !== 'dibatalkan'):
                $isDeliveryOrder = !empty($order['id_mitra']) || $statusKey === 'dikirim';
                $steps = [
                    1 => ['icon' => 'fa-clipboard-check', 'label' => 'Diterima'],
                    2 => ['icon' => 'fa-fire-burner', 'label' => 'Diproses'],
                ];
                if ($isDeliveryOrder) {
                    $steps[3] = ['icon' => 'fa-motorcycle', 'label' => 'Dikirim'];
                }
                $steps[4] = ['icon' => 'fa-circle-check', 'label' => 'Selesai'];
            ?>
            <div class="track-stepper<?= $isDeliveryOrder ? '' : ' track-stepper-3' ?>" aria-label="Progres pesanan">
                <?php
                foreach ($steps as $num => $step):
                    $isDone = $currentStep >= $num;
                    $isCurrent = $currentStep === $num;
                ?>
                <div class="track-step<?= $isDone ? ' is-done' : '' ?><?= $isCurrent ? ' is-current' : '' ?>">
                    <div class="track-step-dot">
                        <i class="fas <?= e($step['icon']) ?>" aria-hidden="true"></i>
                    </div>
                    <span><?= e($step['label']) ?></span>
                </div>
                <?php endforeach; ?>
            </div>
            <?php else: ?>
            <div class="review-alert review-alert-error track-cancel-reason" style="margin-bottom:18px">
                <i class="fas fa-ban" aria-hidden="true"></i>
                <?php if (!empty($order['alasan_batal'])): ?>
                <span><strong>Pesanan dibatalkan:</strong> <?= e($order['alasan_batal']) ?></span>
                <?php else: ?>
                <span>Pesanan dibatalkan. Silakan hubungi pihak toko jika membutuhkan informasi lebih lanjut.</span>
                <?php endif; ?>
            </div>
            <?php endif; ?>

            <div class="track-meta">
                <div class="track-meta-row">
                    <span>Nama Pemesan</span>
                    <strong><?= e($order['nama_pemesan']) ?></strong>
                </div>
                <div class="track-meta-row">
                    <span>Nomor Telepon</span>
                    <strong><?= e($order['no_telepon']) ?></strong>
                </div>
                <?php if (!empty($order['metode_pembayaran'])): ?>
                <div class="track-meta-row">
                    <span>Pembayaran</span>
                    <strong><?= e($order['metode_pembayaran']) ?></strong>
                </div>
                <?php endif; ?>
                <div class="track-meta-row">
                    <span>Pengiriman / Mitra</span>
                    <strong><?= e(!empty($order['nama_mitra']) ? $order['nama_mitra'] : 'Ambil Langsung / Pesan di Tempat') ?></strong>
                </div>
                <?php if (!empty($order['alamat_pengiriman'])):
                    $trackDeliveryMapsUrl = google_maps_search_url($order['alamat_pengiriman']);
                ?>
                <div class="track-meta-row">
                    <span>Alamat Pengantaran</span>
                    <span class="courier-contact-group">
                        <span><?= e($order['alamat_pengiriman']) ?></span>
                        <button type="button" id="copyDeliveryAddressBtn" class="btn-copy-code" data-copy-text="<?= e($order['alamat_pengiriman']) ?>">Salin</button>
                        <?php if ($trackDeliveryMapsUrl !== null): ?>
                        <a class="courier-map-link" href="<?= e($trackDeliveryMapsUrl) ?>" target="_blank" rel="noopener">
                            <i class="fas fa-location-dot" aria-hidden="true"></i> Maps
                        </a>
                        <?php endif; ?>
                    </span>
                </div>
                <?php endif; ?>
                <?php if (!empty($order['lokasi_toko'])):
                    $trackStoreMapsUrl = google_maps_search_url($order['lokasi_toko']);
                ?>
                <div class="track-meta-row">
                    <span>Lokasi Toko</span>
                    <span class="courier-contact-group">
                        <span><?= e($order['lokasi_toko']) ?></span>
                        <button type="button" id="copyStoreAddressBtn" class="btn-copy-code" data-copy-text="<?= e($order['lokasi_toko']) ?>">Salin</button>
                        <?php if ($trackStoreMapsUrl !== null): ?>
                        <a class="courier-map-link" href="<?= e($trackStoreMapsUrl) ?>" target="_blank" rel="noopener">
                            <i class="fas fa-location-dot" aria-hidden="true"></i> Maps
                        </a>
                        <?php endif; ?>
                    </span>
                </div>
                <?php endif; ?>
                <?php $trackStoreTelUrl = tel_url($order['telepon_toko'] ?? null); ?>
                <?php if ($trackStoreTelUrl !== null): ?>
                <div class="track-meta-row">
                    <span>Telepon Toko</span>
                    <a class="courier-call-link" href="<?= e($trackStoreTelUrl) ?>">
                        <i class="fas fa-phone" aria-hidden="true"></i> <?= e($order['telepon_toko']) ?>
                    </a>
                </div>
                <?php endif; ?>
                <?php if (!empty($order['catatan'])): ?>
                <div class="track-meta-row">
                    <span>Catatan</span>
                    <span><?= e($order['catatan']) ?></span>
                </div>
                <?php endif; ?>
            </div>

            <?php if ($details): ?>
            <div class="track-items">
                <h3>Rincian Menu</h3>
                <?php foreach ($details as $item): ?>
                <div class="track-item-row">
                    <span><?= e($item['nama_menu']) ?> × <?= (int) $item['jumlah'] ?></span>
                    <strong>Rp <?= number_format((int) $item['subtotal'], 0, ',', '.') ?></strong>
                </div>
                <?php endforeach; ?>
            </div>
            <?php endif; ?>

            <div class="track-total">
                <span>Total Pembayaran</span>
                <span>Rp <?= number_format((int) $order['total'], 0, ',', '.') ?></span>
            </div>

            <?php
            $storeWaCta = order_store_whatsapp_cta($order, $details);
            $storeWaUrl = $storeWaCta['url'];
            $reorderItems = build_reorder_items_payload($details);
            ?>
            <div class="track-actions">
                <a href="cek_pesanan.php?id=<?= (int) $order['id_pesanan'] ?>" class="track-btn-secondary">
                    <i class="fas fa-rotate-right" aria-hidden="true"></i> Muat Ulang Status
                </a>
                <?php if ($storeWaUrl !== null): ?>
                <a class="track-btn-whatsapp" href="<?= e($storeWaUrl) ?>" target="_blank" rel="noopener">
                    <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> <?= e($storeWaCta['label']) ?>
                </a>
                <?php endif; ?>
                <?php if ($reorderItems): ?>
                <button type="button" id="reorderBtn" class="btn-reorder"
                    data-store-id="<?= (int) $order['id_toko'] ?>"
                    data-items="<?= e(json_encode($reorderItems, JSON_UNESCAPED_UNICODE)) ?>">
                    <i class="fas fa-cart-plus" aria-hidden="true"></i> Pesan Lagi
                </button>
                <?php endif; ?>
                <button type="button" id="printReceiptBtn" class="track-btn-secondary">
                    <i class="fas fa-print" aria-hidden="true"></i> Cetak Struk
                </button>
                <?php if ($statusKey === 'selesai'): ?>
                <a class="track-btn-review" href="page_menu.php?id_toko=<?= (int) $order['id_toko'] ?>#reviews">
                    <i class="fas fa-star" aria-hidden="true"></i> Beri Ulasan
                </a>
                <?php endif; ?>
                <a class="track-btn-primary" href="page_menu.php?id_toko=<?= (int) $order['id_toko'] ?>">
                    <i class="fas fa-store" aria-hidden="true"></i> Kunjungi Toko
                </a>
            </div>
            <?php if (in_array($statusKey, ['baru', 'diproses', 'dikirim'], true)): ?>
            <div class="track-auto-refresh" id="trackAutoRefreshBar" data-order-id="<?= (int) $order['id_pesanan'] ?>" role="status">
                <span><i class="fas fa-rotate" aria-hidden="true"></i> <span id="trackAutoRefreshText">Memperbarui status otomatis dalam 30 dtk</span></span>
                <button type="button" id="toggleAutoRefreshBtn" class="track-auto-refresh-btn" aria-pressed="false">Jeda</button>
            </div>
            <?php endif; ?>
            <?php if ($statusKey === 'baru'): ?>
            <div class="track-cancel-box">
                <button type="button" id="toggleSelfCancelBtn" class="btn-cancel-toggle" aria-expanded="false">
                    <i class="fas fa-times-circle" aria-hidden="true"></i> Batalkan Pesanan
                </button>
                <form id="selfCancelForm" method="POST" action="cek_pesanan.php" class="track-cancel-form" hidden>
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="cancel_order">
                    <input type="hidden" name="id_pesanan" value="<?= (int) $order['id_pesanan'] ?>">
                    <input type="hidden" name="no_telepon" value="<?= e($inputPhone) ?>">
                    <label for="selfCancelReason">Alasan pembatalan (opsional)</label>
                    <input id="selfCancelReason" type="text" name="alasan_batal" maxlength="200"
                        list="selfCancelReasonPresets"
                        placeholder="Misal: salah pilih menu atau ubah jadwal">
                    <datalist id="selfCancelReasonPresets">
                        <option value="Salah pilih menu">
                        <option value="Ubah jumlah atau pesanan">
                        <option value="Ingin ganti metode pengiriman">
                        <option value="Salah pilih toko">
                    </datalist>
                    <div class="cancel-reason-chips" aria-label="Pilih cepat alasan pembatalan">
                        <button type="button" class="cancel-reason-chip" data-reason="Salah pilih menu" aria-pressed="false">Salah pilih menu</button>
                        <button type="button" class="cancel-reason-chip" data-reason="Ubah jumlah atau pesanan" aria-pressed="false">Ubah jumlah</button>
                        <button type="button" class="cancel-reason-chip" data-reason="Ingin ganti metode pengiriman" aria-pressed="false">Ganti pengiriman</button>
                        <button type="button" class="cancel-reason-chip" data-reason="Salah pilih toko" aria-pressed="false">Salah toko</button>
                    </div>
                    <div class="track-cancel-actions">
                        <button type="submit" id="selfCancelSubmitBtn" class="btn-cancel-confirm">Konfirmasi Batalkan</button>
                        <button type="button" id="closeSelfCancelBtn" class="btn-cancel-dismiss">Tidak Jadi</button>
                    </div>
                </form>
            </div>
            <?php endif; ?>
        </section>
        <?php endif; ?>
    </main>
    <script>
    (() => {
        const RECENT_KEY = 'streetfood_recent_orders';
        const verifiedOrder = <?= $order ? json_encode([
            'id' => (int) $order['id_pesanan'],
            'toko' => (string) $order['nama_toko'],
            'total' => (int) $order['total'],
            'created_at' => date('d M Y, H:i', strtotime((string) $order['tanggal_pesanan'])),
        ], JSON_UNESCAPED_UNICODE) : 'null' ?>;

        function readRecentOrders() {
            try {
                const parsed = JSON.parse(localStorage.getItem(RECENT_KEY) || '[]');
                if (!Array.isArray(parsed)) return [];
                return parsed.filter(o => o && Number.isInteger(Number(o.id)) && Number(o.id) > 0).slice(0, 8);
            } catch (_) {
                return [];
            }
        }

        if (verifiedOrder && verifiedOrder.id) {
            try {
                const next = [verifiedOrder, ...readRecentOrders().filter(o => Number(o.id) !== Number(verifiedOrder.id))].slice(0, 8);
                localStorage.setItem(RECENT_KEY, JSON.stringify(next));
            } catch (_) {}
        }

        const box = document.getElementById('recentOrdersBox');
        const list = document.getElementById('recentOrdersList');
        const hint = document.getElementById('recentOrdersHint');
        const clearBtn = document.getElementById('clearRecentOrdersBtn');
        const idInput = document.getElementById('id_pesanan');
        const phoneInput = document.getElementById('no_telepon');

        const hideRecentHint = () => {
            if (hint) {
                hint.hidden = true;
                hint.textContent = '';
            }
        };

        if (phoneInput && !phoneInput.value) {
            try {
                const savedProfile = JSON.parse(localStorage.getItem('streetfood_customer_profile') || 'null');
                if (savedProfile && typeof savedProfile.telepon === 'string' && savedProfile.telepon.trim() !== '') {
                    phoneInput.value = savedProfile.telepon.trim();
                }
            } catch (_) {}
        }

        const syncLookupPhoneValidity = () => {
            if (!phoneInput || typeof phoneInput.setCustomValidity !== 'function') return true;
            const raw = (phoneInput.value || '').trim();
            const digits = raw.replace(/\D/g, '');
            const invalid = raw !== '' && digits.length < 6;
            phoneInput.setCustomValidity(invalid ? 'Nomor telepon minimal 6 digit angka.' : '');
            if (digits.length >= 6) hideRecentHint();
            return !invalid;
        };
        if (phoneInput) {
            phoneInput.addEventListener('input', syncLookupPhoneValidity);
            syncLookupPhoneValidity();
            const trackForm = typeof phoneInput.closest === 'function' ? phoneInput.closest('form') : null;
            if (trackForm && typeof trackForm.addEventListener === 'function') {
                trackForm.addEventListener('submit', (e) => {
                    if (!syncLookupPhoneValidity()) {
                        e.preventDefault();
                        if (typeof trackForm.reportValidity === 'function') trackForm.reportValidity();
                    }
                });
            }
        }

        function renderRecentOrders() {
            if (!box || !list) return;
            const sessionIds = new Set(
                typeof document.querySelectorAll === 'function'
                    ? [...document.querySelectorAll('[data-session-order-id]')]
                        .map(el => String((el.dataset && el.dataset.sessionOrderId) || ''))
                    : []
            );
            const items = readRecentOrders().filter(o => !sessionIds.has(String(o.id)));
            list.innerHTML = '';
            if (!items.length) {
                box.hidden = true;
                return;
            }
            items.forEach(item => {
                const btn = document.createElement('button');
                btn.type = 'button';
                btn.className = 'recent-order-chip';
                btn.dataset.orderId = String(item.id);
                if (item.created_at) btn.title = 'Dibuat: ' + String(item.created_at);

                const codeEl = document.createElement('strong');
                codeEl.textContent = '#' + String(item.id);
                btn.appendChild(codeEl);

                const metaEl = document.createElement('span');
                const totalNum = parseInt(item.total, 10);
                const totalText = Number.isFinite(totalNum) && totalNum > 0
                    ? ' · Rp ' + totalNum.toLocaleString('id-ID')
                    : '';
                metaEl.textContent = String(item.toko || 'Toko') + totalText;
                btn.appendChild(metaEl);

                btn.addEventListener('click', () => {
                    if (idInput) idInput.value = String(item.id);
                    const form = idInput && typeof idInput.closest === 'function' ? idInput.closest('form') : null;
                    const phoneDigits = phoneInput ? phoneInput.value.replace(/\D/g, '') : '';
                    if (phoneDigits.length >= 6 && form) {
                        hideRecentHint();
                        if (typeof form.requestSubmit === 'function') {
                            form.requestSubmit();
                        } else if (typeof form.submit === 'function') {
                            form.submit();
                        }
                    } else if (phoneDigits.length > 0 && form) {
                        syncLookupPhoneValidity();
                        if (typeof syncAutoRefresh === 'function') syncAutoRefresh();
                        if (typeof form.reportValidity === 'function') form.reportValidity();
                        if (phoneInput && typeof phoneInput.focus === 'function') phoneInput.focus();
                    } else {
                        if (hint) {
                            hint.textContent = 'Pesanan #' + String(item.id) + ' dipilih — masukkan nomor telepon pemesan (min. 6 digit) lalu klik Lacak Pesanan.';
                            hint.hidden = false;
                        }
                        if (typeof syncAutoRefresh === 'function') syncAutoRefresh();
                        if (phoneInput && typeof phoneInput.focus === 'function') phoneInput.focus();
                    }
                });
                list.appendChild(btn);
            });
            box.hidden = false;
        }

        if (clearBtn) {
            clearBtn.addEventListener('click', () => {
                try { localStorage.removeItem(RECENT_KEY); } catch (_) {}
                hideRecentHint();
                renderRecentOrders();
            });
        }

        const toggleCancelBtn = document.getElementById('toggleSelfCancelBtn');
        const closeCancelBtn = document.getElementById('closeSelfCancelBtn');
        const selfCancelForm = document.getElementById('selfCancelForm');
        const autoBar = document.getElementById('trackAutoRefreshBar');
        const autoText = document.getElementById('trackAutoRefreshText');
        const autoToggleBtn = document.getElementById('toggleAutoRefreshBtn');
        const PAUSE_KEY = 'streetfood_track_autorefresh_paused';
        let userPaused = false;
        let cancelOpen = false;
        let initialOrderId = idInput ? idInput.value : '';
        let initialPhone = phoneInput ? phoneInput.value : '';
        let refreshTimer = null;

        try {
            userPaused = sessionStorage.getItem(PAUSE_KEY) === '1';
        } catch (_) {}

        const isLookupEdited = () =>
            Boolean((idInput && idInput.value !== initialOrderId) || (phoneInput && phoneInput.value !== initialPhone));

        const syncAutoRefresh = () => {
            if (!autoBar || !autoText || !autoToggleBtn) return;
            const targetId = parseInt(autoBar.dataset.orderId || '0', 10);
            clearTimeout(refreshTimer);
            autoToggleBtn.textContent = userPaused ? 'Lanjutkan' : 'Jeda';
            if (typeof autoToggleBtn.setAttribute === 'function') {
                autoToggleBtn.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
            }
            if (userPaused) {
                autoText.textContent = 'Pembaruan otomatis dijeda';
                return;
            }
            if (cancelOpen) {
                autoText.textContent = 'Pembaruan otomatis dijeda saat membatalkan pesanan';
                return;
            }
            if (isLookupEdited()) {
                autoText.textContent = 'Pembaruan otomatis dijeda saat mengisi form pencarian';
                return;
            }
            autoText.textContent = 'Memperbarui status otomatis dalam 30 dtk';
            if (Boolean(document.hidden)) return;
            if (targetId > 0) {
                refreshTimer = setTimeout(() => {
                    if (Boolean(document.hidden)) return;
                    window.location.href = 'cek_pesanan.php?id=' + targetId;
                }, 30000);
            }
        };

        [idInput, phoneInput].forEach((field) => {
            if (!field) return;
            field.addEventListener('input', syncAutoRefresh);
            field.addEventListener('change', syncAutoRefresh);
        });

        if (toggleCancelBtn && selfCancelForm) {
            const reasonInput = document.getElementById('selfCancelReason');
            const chips = typeof document.querySelectorAll === 'function'
                ? [...document.querySelectorAll('.cancel-reason-chip[data-reason]')]
                : [];
            const syncCancelChips = () => {
                if (!reasonInput) return;
                const current = reasonInput.value.trim();
                chips.forEach((c) => {
                    const matched = current !== '' && current === (c.dataset.reason || '');
                    c.classList.toggle('is-selected', matched);
                    c.setAttribute('aria-pressed', matched ? 'true' : 'false');
                });
            };
            const setCancelOpen = (open) => {
                const wasOpen = cancelOpen;
                selfCancelForm.hidden = !open;
                toggleCancelBtn.hidden = open;
                toggleCancelBtn.setAttribute('aria-expanded', open ? 'true' : 'false');
                cancelOpen = Boolean(open);
                syncAutoRefresh();
                if (open) {
                    if (reasonInput && typeof reasonInput.focus === 'function') reasonInput.focus();
                } else {
                    if (reasonInput) reasonInput.value = '';
                    syncCancelChips();
                    if (wasOpen && typeof toggleCancelBtn.focus === 'function') toggleCancelBtn.focus();
                }
            };
            toggleCancelBtn.addEventListener('click', () => setCancelOpen(true));
            if (closeCancelBtn) {
                closeCancelBtn.addEventListener('click', () => setCancelOpen(false));
            }
            if (typeof document.addEventListener === 'function') {
                document.addEventListener('keydown', (e) => {
                    if (e.key === 'Escape' && cancelOpen) setCancelOpen(false);
                });
            }
            if (reasonInput) {
                chips.forEach((chip) => {
                    chip.addEventListener('click', () => {
                        const chipReason = chip.dataset.reason || '';
                        reasonInput.value = reasonInput.value.trim() === chipReason ? '' : chipReason;
                        syncCancelChips();
                        if (typeof reasonInput.focus === 'function') reasonInput.focus();
                    });
                });
                reasonInput.addEventListener('input', syncCancelChips);
            }
            const cancelSubmitBtn = document.getElementById('selfCancelSubmitBtn');
            if (cancelSubmitBtn) {
                const defaultCancelLabel = cancelSubmitBtn.textContent;
                selfCancelForm.addEventListener('submit', (e) => {
                    if (cancelSubmitBtn.disabled) {
                        e.preventDefault();
                        return;
                    }
                    cancelSubmitBtn.disabled = true;
                    cancelSubmitBtn.textContent = 'Membatalkan...';
                    if (closeCancelBtn) closeCancelBtn.disabled = true;
                });
                if (typeof window.addEventListener === 'function') {
                    window.addEventListener('pageshow', () => {
                        cancelSubmitBtn.disabled = false;
                        cancelSubmitBtn.textContent = defaultCancelLabel;
                        if (closeCancelBtn) closeCancelBtn.disabled = false;
                    });
                }
            }
        }

        if (autoBar && autoText && autoToggleBtn) {
            autoToggleBtn.addEventListener('click', () => {
                userPaused = !userPaused;
                if (!userPaused) {
                    initialOrderId = idInput ? idInput.value : '';
                    initialPhone = phoneInput ? phoneInput.value : '';
                }
                try {
                    if (userPaused) sessionStorage.setItem(PAUSE_KEY, '1');
                    else sessionStorage.removeItem(PAUSE_KEY);
                } catch (_) {}
                syncAutoRefresh();
            });
            if (typeof document.addEventListener === 'function') {
                document.addEventListener('visibilitychange', syncAutoRefresh);
            }
            syncAutoRefresh();
        }

        renderRecentOrders();
    })();
    </script>
    <script src="assets/js/receipt.js?v=<?= asset_version() ?>"></script>
</body>

</html>
