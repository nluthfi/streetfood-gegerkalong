<?php
require_once '../app/config/security.php';
start_secure_session();
verify_csrf();
require_once '../app/config/database.php';
require_once '../app/views/layout/public_error.php';

$rawIdToko = filter_input(INPUT_POST, 'id_toko', FILTER_VALIDATE_INT);
$orderBackUrl = ($rawIdToko && $rawIdToko > 0) ? 'page_menu.php?id_toko=' . (int) $rawIdToko . '#cart' : 'index.php';
$orderBackLabel = ($rawIdToko && $rawIdToko > 0) ? 'Kembali ke Keranjang' : 'Daftar Toko';
$orderWindow = 10 * 60;
if (is_rate_limited('order_submit', 10, $orderWindow)) {
    render_public_error(
        'Terlalu Banyak Pesanan',
        'Terlalu banyak pesanan dikirim dalam waktu singkat. Silakan tunggu beberapa menit.',
        $orderBackUrl,
        $orderBackLabel,
        429
    );
}
$inTransaction = false;

try {
    $idToko = post_int('id_toko');
    $nama = post_text('nama', 100);
    $telepon = validate_phone(post_text('telepon', 30));
    $rawAlamat = post_text('alamat_pengiriman', 255, false);
    $catatan = post_text('catatan', 500, false);
    $rawMetode = trim((string) ($_POST['id_metode'] ?? ''));
    $rawMitra = trim((string) ($_POST['id_mitra'] ?? ''));
    $idMetode = $rawMetode !== '' ? post_int('id_metode') : null;
    $idMitra = $rawMitra !== '' ? post_int('id_mitra') : null;
    $alamatPengiriman = ($idMitra !== null && $rawAlamat !== '') ? $rawAlamat : null;
    $deliveryToken = $idMitra !== null ? generate_delivery_token() : null;

    $cartQty = parse_cart_payload((string) ($_POST['cart'] ?? ''));
    $ids = array_keys($cartQty);

    $koneksi->begin_transaction();
    $inTransaction = true;

    $storeStmt = $koneksi->prepare('SELECT jam_buka, jam_tutup, is_paused FROM toko WHERE id_toko = ? LIMIT 1 FOR UPDATE');
    $storeStmt->bind_param('i', $idToko);
    $storeStmt->execute();
    $storeRow = $storeStmt->get_result()->fetch_assoc();
    if (!$storeRow) {
        throw new InvalidArgumentException('Toko tidak ditemukan.');
    }
    $closedReason = store_closed_reason(
        $storeRow['jam_buka'] ?? null,
        $storeRow['jam_tutup'] ?? null,
        (int) ($storeRow['is_paused'] ?? 0) === 1
    );
    if ($closedReason !== null) {
        throw new InvalidArgumentException($closedReason);
    }

    if ($idMetode !== null) {
        $mStmt = $koneksi->prepare('SELECT 1 FROM metode_toko WHERE id_toko = ? AND id_metode = ? LIMIT 1');
        $mStmt->bind_param('ii', $idToko, $idMetode);
        $mStmt->execute();
        if ($mStmt->get_result()->num_rows === 0) {
            throw new InvalidArgumentException('Metode pembayaran tidak tersedia untuk toko ini.');
        }
    } else {
        $hasPayStmt = $koneksi->prepare('SELECT 1 FROM metode_toko WHERE id_toko = ? LIMIT 1');
        $hasPayStmt->bind_param('i', $idToko);
        $hasPayStmt->execute();
        if ($hasPayStmt->get_result()->num_rows > 0) {
            throw new InvalidArgumentException('Metode pembayaran wajib dipilih.');
        }
    }
    if ($idMitra !== null) {
        $dStmt = $koneksi->prepare('SELECT 1 FROM toko_mitra WHERE id_toko = ? AND id_mitra = ? LIMIT 1');
        $dStmt->bind_param('ii', $idToko, $idMitra);
        $dStmt->execute();
        if ($dStmt->get_result()->num_rows === 0) {
            throw new InvalidArgumentException('Mitra pengiriman tidak tersedia untuk toko ini.');
        }
    }

    $ph = implode(',', array_fill(0, count($ids), '?'));
    $types = str_repeat('i', count($ids)) . 'i';
    $bind = $ids;
    $bind[] = $idToko;
    $stmt = $koneksi->prepare("SELECT id_menu, nama_menu, harga, id_toko FROM menu WHERE id_menu IN ($ph) AND id_toko = ? AND is_available = 1 FOR UPDATE");
    $stmt->bind_param($types, ...$bind);
    $stmt->execute();
    $rows = $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
    if (count($rows) !== count($ids)) {
        throw new InvalidArgumentException('Ada menu yang sudah tidak tersedia.');
    }

    $total = 0;
    foreach ($rows as $r) {
        $total += (int) $r['harga'] * $cartQty[(int) $r['id_menu']];
    }

    $stmt = $koneksi->prepare('INSERT INTO pesanan (id_toko, id_mitra, id_metode, nama_pemesan, no_telepon, alamat_pengiriman, catatan, total, status, delivery_token) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
    $status = 'baru';
    $stmt->bind_param('iiissssiss', $idToko, $idMitra, $idMetode, $nama, $telepon, $alamatPengiriman, $catatan, $total, $status, $deliveryToken);
    $stmt->execute();
    $idPesanan = $koneksi->insert_id;

    $detail = $koneksi->prepare('INSERT INTO detail_pesanan (id_pesanan, id_menu, nama_menu, harga_satuan, jumlah, subtotal) VALUES (?, ?, ?, ?, ?, ?)');
    foreach ($rows as $r) {
        $qty = $cartQty[(int) $r['id_menu']];
        $sub = (int) $r['harga'] * $qty;
        $detail->bind_param('iisiii', $idPesanan, $r['id_menu'], $r['nama_menu'], $r['harga'], $qty, $sub);
        $detail->execute();
    }
    $koneksi->commit();
    $inTransaction = false;
    record_rate_attempt('order_submit', $orderWindow);

    // Authorize receipt view in current session without exposing other customers' orders
    remember_session_order((int) $idPesanan, (int) $idToko);

    header('Location: order_success.php?id=' . $idPesanan . '&toko=' . $idToko);
    exit;
} catch (Throwable $e) {
    if ($inTransaction) {
        $koneksi->rollback();
    }
    $message = $e instanceof InvalidArgumentException
        ? $e->getMessage()
        : 'Pesanan gagal diproses. Silakan coba lagi.';
    if (!($e instanceof InvalidArgumentException)) {
        error_log('Order processing failed: ' . $e->getMessage());
    }
    render_public_error('Pesanan Gagal Diproses', $message, $orderBackUrl, $orderBackLabel);
}
