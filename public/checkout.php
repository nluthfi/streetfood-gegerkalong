<?php
require_once '../app/config/security.php';
start_secure_session();
require_once '../app/config/database.php';
require_once '../app/views/layout/public_error.php';

$idToko = filter_input(INPUT_GET, 'id_toko', FILTER_VALIDATE_INT);
$rawCart = (string) ($_GET['cart'] ?? '');
if (!$idToko || $idToko < 1 || $rawCart === '') {
    header('Location: index.php');
    exit;
}

$storeExists = false;
try {
    $storeStmt = $koneksi->prepare(
        'SELECT id_toko, nama_toko, lokasi, no_telepon, jam_buka, jam_tutup, is_paused, catatan_toko FROM toko WHERE id_toko = ? LIMIT 1'
    );
    $storeStmt->bind_param('i', $idToko);
    $storeStmt->execute();
    $storeRow = $storeStmt->get_result()->fetch_assoc();
    if (!$storeRow) {
        throw new InvalidArgumentException('Toko tidak ditemukan.');
    }
    $storeExists = true;
    $closedReason = store_closed_reason(
        $storeRow['jam_buka'] ?? null,
        $storeRow['jam_tutup'] ?? null,
        (int) ($storeRow['is_paused'] ?? 0) === 1
    );
    if ($closedReason !== null) {
        throw new InvalidArgumentException($closedReason);
    }

    $cartQty = parse_cart_payload($rawCart);
    $ids = array_keys($cartQty);

    $placeholders = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids)) . 'i';
    $stmt = $koneksi->prepare(
        "SELECT m.id_menu, m.nama_menu, m.harga, m.foto_menu, m.id_toko
         FROM menu m
         WHERE m.id_menu IN ($placeholders) AND m.id_toko = ? AND m.is_available = 1
         ORDER BY m.id_kategori ASC, m.id_menu ASC"
    );
    $bindIds = $ids;
    $bindIds[] = $idToko;
    $stmt->bind_param($types, ...$bindIds);
    $stmt->execute();
    $found = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (count($found) !== count($ids)) {
        throw new InvalidArgumentException('Ada menu yang sudah tidak tersedia di toko ini.');
    }

    $items = [];
    $total = 0;
    $totalQty = 0;
    $storeName = $storeRow['nama_toko'] ?? 'Toko';
    $storeLokasi = $storeRow['lokasi'] ?? '';
    $storePhone = trim((string) ($storeRow['no_telepon'] ?? ''));
    $storeNotice = trim((string) ($storeRow['catatan_toko'] ?? ''));
    $hoursLabel = format_operating_hours($storeRow['jam_buka'] ?? null, $storeRow['jam_tutup'] ?? null);

    foreach ($found as $row) {
        $qty = $cartQty[(int) $row['id_menu']];
        $subtotal = (int) $row['harga'] * $qty;
        $row['qty'] = $qty;
        $row['subtotal'] = $subtotal;
        $items[] = $row;
        $total += $subtotal;
        $totalQty += $qty;
    }

    $payStmt = $koneksi->prepare(
        'SELECT b.id_metode, b.metode_pembayaran, b.logo
         FROM metode_toko mt
         JOIN bayar b ON b.id_metode = mt.id_metode
         WHERE mt.id_toko = ?
         ORDER BY b.metode_pembayaran ASC'
    );
    $payStmt->bind_param('i', $idToko);
    $payStmt->execute();
    $paymentMethods = $payStmt->get_result()->fetch_all(MYSQLI_ASSOC);

    $mitraStmt = $koneksi->prepare(
        'SELECT m.id_mitra, m.nama_mitra, m.logo
         FROM toko_mitra tm
         JOIN mitra m ON m.id_mitra = tm.id_mitra
         WHERE tm.id_toko = ?
         ORDER BY m.nama_mitra ASC'
    );
    $mitraStmt->bind_param('i', $idToko);
    $mitraStmt->execute();
    $deliveryPartners = $mitraStmt->get_result()->fetch_all(MYSQLI_ASSOC);
    $normalizedCartJson = json_encode(
        array_map(static fn(int $qty): array => ['qty' => $qty], $cartQty),
        JSON_THROW_ON_ERROR
    );
} catch (Throwable $e) {
    $message = $e instanceof InvalidArgumentException
        ? $e->getMessage()
        : 'Checkout tidak dapat diproses saat ini.';
    if (!($e instanceof InvalidArgumentException)) {
        error_log('Checkout failed: ' . $e->getMessage());
    }
    render_public_error(
        'Checkout Tidak Valid',
        $message,
        $storeExists ? ('page_menu.php?id_toko=' . (int) $idToko . '#cart') : 'index.php',
        $storeExists ? 'Kembali ke Keranjang' : 'Daftar Toko'
    );
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <title>Checkout – <?= e($storeName) ?></title>
    <link rel="icon" type="image/svg+xml" href="favicon.svg">
    <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.0/css/all.min.css">
    <link rel="stylesheet" href="assets/css/style.css?v=<?= asset_version() ?>">
</head>
<body>
<header class="topbar">
    <a href="index.php" class="logo">
        <div class="logo-icon">🍜</div>
        <div class="logo-text">STREET FOOD<small>Gegerkalong</small></div>
    </a>
    <a href="page_menu.php?id_toko=<?= (int) $idToko ?>" class="back-btn">
        <i class="fas fa-arrow-left" aria-hidden="true"></i> Kembali
    </a>
    <div class="topbar-right">
        <?php $sessionOrderCount = session_recent_order_count(); ?>
        <a class="btn-nav-link" href="cek_pesanan.php" aria-label="<?= $sessionOrderCount > 0 ? 'Cek Status Pesanan (' . $sessionOrderCount . ' pesanan di sesi ini)' : 'Cek Status Pesanan' ?>">
            <i class="fas fa-receipt" aria-hidden="true"></i>
            <span>Cek Pesanan</span>
            <?php if ($sessionOrderCount > 0): ?>
            <span class="nav-order-badge" aria-hidden="true"><?= $sessionOrderCount ?></span>
            <?php endif; ?>
        </a>
        <?php if (!empty($_SESSION['login'])): ?>
        <a class="btn-login" href="<?= app_url('admin/dashboard.php') ?>" aria-label="Buka Dashboard">
            <i class="fa-solid fa-gauge" aria-hidden="true"></i>
            <span>Dashboard</span>
        </a>
        <?php endif; ?>
    </div>
</header>
<main class="checkout-wrap">
    <div class="checkout-card">
        <h1>Checkout</h1>
        <p><?= e($storeName) ?></p>
        <?php
        $checkoutStoreMapsUrl = $storeLokasi !== '' ? google_maps_search_url($storeLokasi) : null;
        $checkoutStoreTelUrl = tel_url($storePhone);
        $checkoutStoreWaUrl = whatsapp_url(
            $storePhone,
            "Halo *{$storeName}*, saya ingin bertanya sebelum checkout di Street Food Gegerkalong."
        );
        if ($storeLokasi !== '' || $hoursLabel !== '' || $checkoutStoreTelUrl !== null || $checkoutStoreWaUrl !== null):
        ?>
        <div class="checkout-store-meta">
            <?php if ($storeLokasi !== ''): ?>
            <span>
                <i class="fas fa-map-marker-alt" style="color:var(--accent2)" aria-hidden="true"></i> <?= e($storeLokasi) ?>
                <button type="button" id="copyCheckoutStoreAddressBtn" class="btn-copy-code" data-copy-text="<?= e($storeLokasi) ?>">Salin</button>
                <?php if ($checkoutStoreMapsUrl !== null): ?>
                <a class="courier-map-link" href="<?= e($checkoutStoreMapsUrl) ?>" target="_blank" rel="noopener">
                    <i class="fas fa-location-dot" aria-hidden="true"></i> Maps
                </a>
                <?php endif; ?>
            </span>
            <?php endif; ?>
            <?php if ($hoursLabel !== ''): ?>
            <span><i class="fas fa-clock" style="color:var(--blue)" aria-hidden="true"></i> <?= e($hoursLabel) ?></span>
            <?php endif; ?>
            <?php if ($checkoutStoreTelUrl !== null || $checkoutStoreWaUrl !== null): ?>
            <span>
                <i class="fas fa-phone" style="color:var(--green)" aria-hidden="true"></i>
                <?php if ($checkoutStoreTelUrl !== null): ?>
                <a href="<?= e($checkoutStoreTelUrl) ?>" class="hero-tel-link"><?= e($storePhone) ?></a>
                <?php endif; ?>
                <?php if ($checkoutStoreWaUrl !== null): ?>
                <a href="<?= e($checkoutStoreWaUrl) ?>" target="_blank" rel="noopener" class="hero-wa-link">
                    <i class="fa-brands fa-whatsapp" aria-hidden="true"></i> Chat WA
                </a>
                <?php endif; ?>
            </span>
            <?php endif; ?>
        </div>
        <?php endif; ?>
        <?php if ($paymentMethods): ?>
        <div class="checkout-payment-list">
            <span class="checkout-payment-label">Pembayaran diterima:</span>
            <?php foreach ($paymentMethods as $pm): ?>
            <span class="bayar-badge">
                <?= public_badge_icon_html($pm['logo'] ?? null, 'fa-wallet') ?>
                <?= e($pm['metode_pembayaran']) ?>
            </span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if ($deliveryPartners): ?>
        <div class="checkout-payment-list">
            <span class="checkout-payment-label">Pengiriman tersedia:</span>
            <?php foreach ($deliveryPartners as $dp): ?>
            <span class="mitra-badge">
                <?= public_badge_icon_html($dp['logo'] ?? null, 'fa-motorcycle') ?>
                <?= e($dp['nama_mitra']) ?>
            </span>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>
        <?php if ($storeNotice !== ''): ?>
        <div class="store-notice-banner checkout-store-notice" role="note">
            <i class="fas fa-bullhorn" aria-hidden="true"></i>
            <span><?= e($storeNotice) ?></span>
        </div>
        <?php endif; ?>
    </div>

    <div class="checkout-card">
        <div class="checkout-section-head">
            <h2>Ringkasan Pesanan (<?= number_format($totalQty) ?> item)</h2>
            <a href="page_menu.php?id_toko=<?= (int) $idToko ?>#cart" class="checkout-edit-cart-link">
                <i class="fas fa-pen" aria-hidden="true"></i> Ubah Keranjang
            </a>
        </div>
        <?php foreach ($items as $item):
            $imgSrc = public_asset_url($item['foto_menu'] ?? '', 'makanan');
        ?>
        <div class="checkout-item">
            <div class="checkout-item-thumb">
                <?php if ($imgSrc !== ''): ?>
                <img src="<?= e($imgSrc) ?>" alt="<?= e($item['nama_menu']) ?>"
                    onerror="this.parentElement.innerHTML='<i class=\'fas fa-utensils\' aria-hidden=\'true\'></i>'">
                <?php else: ?>
                <i class="fas fa-utensils" aria-hidden="true"></i>
                <?php endif; ?>
            </div>
            <div class="grow">
                <strong><?= e($item['nama_menu']) ?></strong>
                <div><?= (int) $item['qty'] ?> × Rp <?= number_format((int) $item['harga'], 0, ',', '.') ?></div>
            </div>
            <strong>Rp <?= number_format((int) $item['subtotal'], 0, ',', '.') ?></strong>
        </div>
        <?php endforeach; ?>
        <div class="checkout-total">
            <span>Total</span>
            <span>Rp <?= number_format($total, 0, ',', '.') ?></span>
        </div>
    </div>

    <div class="checkout-card">
        <h2>Data Pemesan</h2>
        <form id="checkoutForm" class="checkout-form" action="process_order.php" method="POST">
            <?= csrf_field() ?>
            <input type="hidden" name="id_toko" value="<?= (int) $idToko ?>">
            <input type="hidden" name="cart" value="<?= e($normalizedCartJson) ?>">
            <label for="nama">Nama</label>
            <input id="nama" name="nama" maxlength="100" placeholder="Nama lengkap pemesan..." required>
            <label for="telepon">Nomor Telepon</label>
            <input id="telepon" name="telepon" type="tel" maxlength="30" <?= phone_input_attrs() ?> placeholder="Contoh: 081234567890" required>
            <?php if ($paymentMethods): ?>
            <label for="id_metode">Metode Pembayaran</label>
            <select id="id_metode" name="id_metode" required>
                <?php foreach ($paymentMethods as $pm): ?>
                <option value="<?= (int) $pm['id_metode'] ?>"><?= e($pm['metode_pembayaran']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php else: ?>
            <small class="checkout-pickup-hint">Pembayaran dilakukan langsung saat pengambilan / sesuai kesepakatan dengan toko.</small>
            <?php endif; ?>
            <label for="id_mitra">Pengiriman / Mitra</label>
            <select id="id_mitra" name="id_mitra">
                <option value="">Ambil Langsung / Pesan di Tempat</option>
                <?php foreach ($deliveryPartners as $dp): ?>
                <option value="<?= (int) $dp['id_mitra'] ?>"><?= e($dp['nama_mitra']) ?></option>
                <?php endforeach; ?>
            </select>
            <?php if (!$deliveryPartners): ?>
            <small class="checkout-pickup-hint">Toko ini saat ini hanya melayani ambil langsung / pesan di tempat.</small>
            <?php endif; ?>
            <div id="deliveryAddressGroup" class="checkout-delivery-group" hidden>
                <label for="alamat_pengiriman">Alamat Pengantaran <small style="font-weight:400;color:var(--text-muted)">(opsional)</small></label>
                <input id="alamat_pengiriman" name="alamat_pengiriman" maxlength="255" placeholder="Contoh: Jl. Gegerkalong Girang No. 12, Kos/Gedung...">
            </div>
            <label for="catatan">Catatan</label>
            <textarea id="catatan" name="catatan" maxlength="500" rows="4" placeholder="Opsional (misal: pedas sedang, tanpa bawang)"></textarea>
            <label class="checkout-remember-row">
                <input type="checkbox" id="rememberCustomerProfile">
                <span>Simpan nama, telepon, dan alamat di perangkat ini</span>
            </label>
            <div class="checkout-actions">
                <a href="page_menu.php?id_toko=<?= (int) $idToko ?>">Kembali ke Toko</a>
                <button type="submit" id="checkoutSubmitBtn">Buat Pesanan · Rp <?= number_format($total, 0, ',', '.') ?></button>
            </div>
        </form>
    </div>
</main>
<script src="assets/js/receipt.js?v=<?= asset_version() ?>"></script>
<script>
(() => {
    const mitraSelect = document.getElementById('id_mitra');
    const addressGroup = document.getElementById('deliveryAddressGroup');
    const addressInput = document.getElementById('alamat_pengiriman');
    if (!mitraSelect || !addressGroup) return;

    const sync = () => {
        const hasDelivery = mitraSelect.value !== '';
        addressGroup.hidden = !hasDelivery;
        if (addressInput) addressInput.disabled = !hasDelivery;
    };

    mitraSelect.addEventListener('change', sync);
    window.addEventListener('pageshow', sync);
    sync();

    const checkoutForm = document.getElementById('checkoutForm');
    const submitBtn = document.getElementById('checkoutSubmitBtn');
    const namaInput = document.getElementById('nama');
    const telInput = document.getElementById('telepon');
    const rememberBox = document.getElementById('rememberCustomerProfile');

    const saved = typeof window.streetfoodReadCustomerProfile === 'function'
        ? window.streetfoodReadCustomerProfile()
        : null;
    if (saved) {
        if (namaInput && !namaInput.value && saved.nama) namaInput.value = saved.nama;
        if (telInput && !telInput.value && saved.telepon) telInput.value = saved.telepon;
        if (addressInput && !addressInput.value && saved.alamat) addressInput.value = saved.alamat;
        if (rememberBox) rememberBox.checked = true;
    }

    if (rememberBox) {
        rememberBox.addEventListener('change', () => {
            if (!rememberBox.checked && typeof window.streetfoodClearCustomerProfile === 'function') {
                window.streetfoodClearCustomerProfile();
            }
        });
    }

    const syncNonBlankValidity = (input, message) =>
        typeof window.streetfoodSyncNonBlankValidity === 'function'
            ? window.streetfoodSyncNonBlankValidity(input, message)
            : true;
    if (namaInput) {
        namaInput.addEventListener('input', () => syncNonBlankValidity(namaInput, 'Nama pemesan tidak boleh hanya spasi.'));
        syncNonBlankValidity(namaInput, 'Nama pemesan tidak boleh hanya spasi.');
    }
    const syncPhoneValidity = () =>
        typeof window.streetfoodSyncPhoneDigitsValidity === 'function'
            ? window.streetfoodSyncPhoneDigitsValidity(telInput, 6)
            : true;
    if (telInput) {
        telInput.addEventListener('input', syncPhoneValidity);
        syncPhoneValidity();
    }

    if (typeof window.streetfoodBindSubmitGuard === 'function') {
        window.streetfoodBindSubmitGuard(checkoutForm, submitBtn, {
            pendingText: 'Memproses...',
            beforeSubmit: () => {
                const nameValid = syncNonBlankValidity(namaInput, 'Nama pemesan tidak boleh hanya spasi.');
                const phoneValid = syncPhoneValidity();
                if (!nameValid || !phoneValid) {
                    if (typeof checkoutForm.reportValidity === 'function') checkoutForm.reportValidity();
                    return false;
                }
                return true;
            },
            onSubmit: () => {
                if (rememberBox) {
                    if (rememberBox.checked && typeof window.streetfoodWriteCustomerProfile === 'function') {
                        window.streetfoodWriteCustomerProfile({
                            nama: namaInput ? namaInput.value : '',
                            telepon: telInput ? telInput.value : '',
                            alamat: addressInput ? addressInput.value : '',
                        });
                    } else if (!rememberBox.checked && typeof window.streetfoodClearCustomerProfile === 'function') {
                        window.streetfoodClearCustomerProfile();
                    }
                }
            },
            onPageshow: () => {
                syncNonBlankValidity(namaInput, 'Nama pemesan tidak boleh hanya spasi.');
                syncPhoneValidity();
            },
        });
    }
})();
</script>
</body>
</html>
