<?php

/**
 * Returns the canonical list of valid admin order status filter keys.
 */
function order_filter_statuses(): array
{
    return ['aktif', 'baru', 'diproses', 'dikirim', 'selesai', 'dibatalkan'];
}

/**
 * Returns allowlisted admin order sort definitions keyed by query value.
 */
function order_sort_options(): array
{
    return [
        '' => ['label' => 'Terbaru Dulu', 'sql' => 'p.tanggal_pesanan DESC, p.id_pesanan DESC'],
        'oldest' => ['label' => 'Terlama Dulu (Antrean)', 'sql' => 'p.tanggal_pesanan ASC, p.id_pesanan ASC'],
    ];
}

/**
 * Returns a SQL expression stripping formatting characters from a phone column.
 */
function normalized_phone_sql(string $column = 'p.no_telepon'): string
{
    return "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(TRIM({$column}), ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";
}

/**
 * Builds shared order filter state and prepared SQL WHERE clauses for pesanan list and CSV export.
 */
function build_order_filters(?int $storeScopeId, array $query): array
{
    $allowedStatuses = order_filter_statuses();
    $status = trim((string) ($query['status'] ?? ''));
    if (!in_array($status, $allowedStatuses, true)) {
        $status = '';
    }

    $keyword = trim((string) ($query['q'] ?? ''));
    $tokoFilter = ($storeScopeId === null) ? max(0, (int) ($query['toko'] ?? 0)) : 0;
    $effectiveStoreId = $storeScopeId ?? ($tokoFilter > 0 ? $tokoFilter : null);
    $rawMitra = trim((string) ($query['mitra'] ?? ''));
    $mitraFilter = '';
    if ($rawMitra === 'direct' || $rawMitra === 'courier') {
        $mitraFilter = $rawMitra;
    } elseif ($rawMitra !== '' && ctype_digit($rawMitra) && (int) $rawMitra > 0) {
        $mitraFilter = (string) (int) $rawMitra;
    }
    $rawBayar = trim((string) ($query['bayar'] ?? ''));
    $bayarFilter = '';
    if ($rawBayar === 'none') {
        $bayarFilter = 'none';
    } elseif ($rawBayar !== '' && ctype_digit($rawBayar) && (int) $rawBayar > 0) {
        $bayarFilter = (string) (int) $rawBayar;
    }
    $dari = validate_date_ymd((string) ($query['dari'] ?? ''));
    $sampai = validate_date_ymd((string) ($query['sampai'] ?? ''));
    if ($dari !== '' && $sampai !== '' && $dari > $sampai) {
        [$dari, $sampai] = [$sampai, $dari];
    }
    $sortOptions = order_sort_options();
    $sort = trim((string) ($query['sort'] ?? ''));
    if (!isset($sortOptions[$sort])) {
        $sort = '';
    }
    $catatanOnly = trim((string) ($query['catatan'] ?? '')) === '1';

    $where = [];
    $params = [];
    $types = '';

    if ($effectiveStoreId !== null) {
        $where[] = 'p.id_toko = ?';
        $params[] = $effectiveStoreId;
        $types .= 'i';
    }
    if ($status === 'aktif') {
        $where[] = "p.status IN ('baru', 'diproses', 'dikirim')";
    } elseif ($status !== '') {
        $where[] = 'p.status = ?';
        $params[] = $status;
        $types .= 's';
    }
    if ($mitraFilter === 'direct') {
        $where[] = 'p.id_mitra IS NULL';
    } elseif ($mitraFilter === 'courier') {
        $where[] = 'p.id_mitra IS NOT NULL';
    } elseif ($mitraFilter !== '') {
        $where[] = 'p.id_mitra = ?';
        $params[] = (int) $mitraFilter;
        $types .= 'i';
    }
    if ($bayarFilter === 'none') {
        $where[] = 'p.id_metode IS NULL';
    } elseif ($bayarFilter !== '') {
        $where[] = 'p.id_metode = ?';
        $params[] = (int) $bayarFilter;
        $types .= 'i';
    }
    if ($dari !== '') {
        $where[] = 'p.tanggal_pesanan >= ?';
        $params[] = $dari . ' 00:00:00';
        $types .= 's';
    }
    if ($sampai !== '') {
        $where[] = 'p.tanggal_pesanan <= ?';
        $params[] = $sampai . ' 23:59:59';
        $types .= 's';
    }
    if ($catatanOnly) {
        $where[] = "TRIM(COALESCE(p.catatan, '')) <> ''";
    }
    if ($keyword !== '') {
        $cleanId = ltrim($keyword, '#');
        $idMatch = ctype_digit($cleanId) ? (int) $cleanId : 0;
        $like = "%{$keyword}%";
        $menuExistsSql = 'EXISTS (SELECT 1 FROM detail_pesanan dpq WHERE dpq.id_pesanan = p.id_pesanan AND dpq.nama_menu LIKE ?)';
        $clauses = [];
        if ($idMatch > 0) {
            $clauses[] = 'p.id_pesanan = ?';
            $params[] = $idMatch;
            $types .= 'i';
        }
        $clauses[] = 'p.nama_pemesan LIKE ?';
        $clauses[] = 'p.no_telepon LIKE ?';
        $clauses[] = 'p.alamat_pengiriman LIKE ?';
        $clauses[] = 'p.catatan LIKE ?';
        $clauses[] = 'p.alasan_batal LIKE ?';
        $clauses[] = 't.nama_toko LIKE ?';
        $clauses[] = $menuExistsSql;
        array_push($params, $like, $like, $like, $like, $like, $like, $like);
        $types .= 'sssssss';

        $keywordDigits = normalize_phone_digits($keyword);
        if (strlen($keywordDigits) >= 6 && preg_match('/^[0-9+\s().-]+$/', $keyword) === 1) {
            $normPhoneSql = normalized_phone_sql('p.no_telepon');
            foreach (phone_variants($keywordDigits) as $variant) {
                $clauses[] = "{$normPhoneSql} LIKE ?";
                $params[] = "%{$variant}%";
                $types .= 's';
            }
        }
        $where[] = '(' . implode(' OR ', $clauses) . ')';
    }

    $activeQuery = [];
    if ($tokoFilter > 0) {
        $activeQuery['toko'] = $tokoFilter;
    }
    if ($status !== '') {
        $activeQuery['status'] = $status;
    }
    if ($mitraFilter !== '') {
        $activeQuery['mitra'] = $mitraFilter;
    }
    if ($bayarFilter !== '') {
        $activeQuery['bayar'] = $bayarFilter;
    }
    if ($keyword !== '') {
        $activeQuery['q'] = $keyword;
    }
    if ($dari !== '') {
        $activeQuery['dari'] = $dari;
    }
    if ($sampai !== '') {
        $activeQuery['sampai'] = $sampai;
    }
    if ($sort !== '') {
        $activeQuery['sort'] = $sort;
    }
    if ($catatanOnly) {
        $activeQuery['catatan'] = '1';
    }

    return [
        'allowedStatuses' => $allowedStatuses,
        'status' => $status,
        'toko' => $tokoFilter,
        'effectiveStoreId' => $effectiveStoreId,
        'mitra' => $mitraFilter,
        'bayar' => $bayarFilter,
        'q' => $keyword,
        'dari' => $dari,
        'sampai' => $sampai,
        'sort' => $sort,
        'catatan' => $catatanOnly,
        'orderSql' => $sortOptions[$sort]['sql'],
        'whereSql' => $where ? ('WHERE ' . implode(' AND ', $where)) : '',
        'params' => $params,
        'types' => $types,
        'activeQuery' => $activeQuery,
    ];
}

/**
 * Extracts validated return-filter query parameters from an order action POST payload.
 */
function order_return_query_from_post(array $post, ?int $storeScopeId): array
{
    $allowedStatuses = order_filter_statuses();
    $returnQuery = [];

    if ($storeScopeId === null) {
        $returnToko = filter_var($post['return_toko'] ?? null, FILTER_VALIDATE_INT);
        if ($returnToko !== false && $returnToko > 0) {
            $returnQuery['toko'] = $returnToko;
        }
    }

    $returnStatus = trim((string) ($post['return_status'] ?? ''));
    if (in_array($returnStatus, $allowedStatuses, true)) {
        $returnQuery['status'] = $returnStatus;
    }

    $returnMitra = trim((string) ($post['return_mitra'] ?? ''));
    if (in_array($returnMitra, ['direct', 'courier'], true) || ($returnMitra !== '' && ctype_digit($returnMitra) && (int) $returnMitra > 0)) {
        $returnQuery['mitra'] = $returnMitra;
    }

    $returnBayar = trim((string) ($post['return_bayar'] ?? ''));
    if ($returnBayar === 'none' || ($returnBayar !== '' && ctype_digit($returnBayar) && (int) $returnBayar > 0)) {
        $returnQuery['bayar'] = $returnBayar;
    }

    $returnQ = mb_substr(trim((string) ($post['return_q'] ?? '')), 0, 100);
    if ($returnQ !== '') {
        $returnQuery['q'] = $returnQ;
    }

    $returnDari = validate_date_ymd(trim((string) ($post['return_dari'] ?? '')));
    if ($returnDari !== '') {
        $returnQuery['dari'] = $returnDari;
    }

    $returnSampai = validate_date_ymd(trim((string) ($post['return_sampai'] ?? '')));
    if ($returnSampai !== '') {
        $returnQuery['sampai'] = $returnSampai;
    }

    $returnSort = trim((string) ($post['return_sort'] ?? ''));
    if ($returnSort !== '' && isset(order_sort_options()[$returnSort])) {
        $returnQuery['sort'] = $returnSort;
    }
    if (trim((string) ($post['return_catatan'] ?? '')) === '1') {
        $returnQuery['catatan'] = '1';
    }

    $returnPage = filter_var($post['return_page'] ?? null, FILTER_VALIDATE_INT);
    if ($returnPage !== false && $returnPage >= 2) {
        $returnQuery['page'] = $returnPage;
    }

    return $returnQuery;
}

/**
 * Builds the WHERE clause for item breakdown queries, excluding cancelled orders unless explicitly filtered.
 */
function order_items_where_sql(array $filters): string
{
    $whereSql = (string) ($filters['whereSql'] ?? '');
    if (($filters['status'] ?? '') !== '') {
        return $whereSql;
    }

    return $whereSql !== ''
        ? $whereSql . " AND p.status <> 'dibatalkan'"
        : "WHERE p.status <> 'dibatalkan'";
}

/**
 * Executes a prepared order summary query using shared filter bindings.
 */
function run_order_summary_query(mysqli $db, string $sql, array $filters): array
{
    $stmt = $db->prepare($sql);
    $params = $filters['params'] ?? [];
    if ($params) {
        $stmt->bind_param((string) ($filters['types'] ?? ''), ...$params);
    }
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}

/**
 * Aggregates sold menu quantities and revenues for orders matching build_order_filters().
 */
function fetch_order_item_summary(mysqli $db, array $filters): array
{
    $whereSql = order_items_where_sql($filters);
    $sql = "SELECT dp.id_menu, dp.nama_menu, t.nama_toko,
                   COALESCE(SUM(dp.jumlah), 0) AS qty_sold,
                   COALESCE(SUM(dp.subtotal), 0) AS revenue
            FROM detail_pesanan dp
            JOIN pesanan p ON p.id_pesanan = dp.id_pesanan
            JOIN toko t ON t.id_toko = p.id_toko
            $whereSql
            GROUP BY dp.id_menu, dp.nama_menu, t.nama_toko
            ORDER BY qty_sold DESC, revenue DESC, dp.nama_menu ASC";
    return run_order_summary_query($db, $sql, $filters);
}

/**
 * Aggregates top non-empty cancellation reasons for cancelled orders matching build_order_filters().
 */
function fetch_order_cancel_reasons(mysqli $db, array $filters, int $limit = 4): array
{
    $whereSql = (string) ($filters['whereSql'] ?? '');
    $cancelWhere = $whereSql !== ''
        ? $whereSql . " AND p.status = 'dibatalkan' AND TRIM(COALESCE(p.alasan_batal, '')) <> ''"
        : "WHERE p.status = 'dibatalkan' AND TRIM(COALESCE(p.alasan_batal, '')) <> ''";
    $safeLimit = max(1, min(10, $limit));
    $sql = "SELECT TRIM(p.alasan_batal) AS reason, COUNT(*) AS cancel_count
            FROM pesanan p
            JOIN toko t ON t.id_toko = p.id_toko
            $cancelWhere
            GROUP BY TRIM(p.alasan_batal)
            ORDER BY cancel_count DESC, reason ASC
            LIMIT {$safeLimit}";
    return run_order_summary_query($db, $sql, $filters);
}

/**
 * Aggregates order count and revenue per payment method for orders matching build_order_filters().
 */
function fetch_order_payment_summary(mysqli $db, array $filters): array
{
    $whereSql = order_items_where_sql($filters);
    $sql = "SELECT COALESCE(p.id_metode, 0) AS id_metode,
                   COALESCE(b.metode_pembayaran, 'Tanpa Metode') AS label,
                   COUNT(*) AS order_count,
                   COALESCE(SUM(p.total), 0) AS revenue
            FROM pesanan p
            JOIN toko t ON t.id_toko = p.id_toko
            LEFT JOIN bayar b ON b.id_metode = p.id_metode
            $whereSql
            GROUP BY COALESCE(p.id_metode, 0), COALESCE(b.metode_pembayaran, 'Tanpa Metode')
            ORDER BY revenue DESC, order_count DESC, label ASC";
    return run_order_summary_query($db, $sql, $filters);
}

/**
 * Aggregates order count and revenue between direct pickup and courier delivery.
 */
function fetch_order_channel_summary(mysqli $db, array $filters): array
{
    $whereSql = order_items_where_sql($filters);
    $sql = "SELECT CASE WHEN p.id_mitra IS NULL THEN 'direct' ELSE 'courier' END AS channel_key,
                   CASE WHEN p.id_mitra IS NULL THEN 'Ambil Langsung' ELSE 'Mitra Kurir' END AS label,
                   COUNT(*) AS order_count,
                   COALESCE(SUM(p.total), 0) AS revenue
            FROM pesanan p
            JOIN toko t ON t.id_toko = p.id_toko
            $whereSql
            GROUP BY channel_key, label
            ORDER BY order_count DESC, channel_key ASC";
    return run_order_summary_query($db, $sql, $filters);
}

/**
 * Aggregates customer retention metrics and repeat buyers by normalized phone number.
 */
function fetch_customer_retention_summary(mysqli $db, array $filters, ?int $limit = null): array
{
    $whereSql = order_items_where_sql($filters);
    $normPhoneSql = normalized_phone_sql('p.no_telepon');
    $groupSql = "SELECT
            CASE
                WHEN LEFT(clean_phone, 2) = '62' AND CHAR_LENGTH(clean_phone) > 4
                THEN CONCAT('0', SUBSTRING(clean_phone, 3))
                ELSE clean_phone
            END AS phone_key,
            SUBSTRING(MAX(CONCAT(COALESCE(DATE_FORMAT(tanggal_pesanan, '%Y%m%d%H%i%s'), '00000000000000'), LPAD(id_pesanan, 10, '0'), '|', COALESCE(nama_pemesan, ''))), 26) AS customer_name,
            SUBSTRING(MAX(CONCAT(COALESCE(DATE_FORMAT(tanggal_pesanan, '%Y%m%d%H%i%s'), '00000000000000'), LPAD(id_pesanan, 10, '0'), '|', COALESCE(no_telepon, ''))), 26) AS latest_phone,
            COUNT(*) AS order_count,
            COALESCE(SUM(total), 0) AS total_spent,
            COUNT(DISTINCT id_toko) AS store_count,
            MAX(tanggal_pesanan) AS last_order_at
        FROM (
            SELECT p.id_pesanan, p.id_toko, p.nama_pemesan, p.no_telepon, p.total, p.tanggal_pesanan,
                   {$normPhoneSql} AS clean_phone
            FROM pesanan p
            JOIN toko t ON t.id_toko = p.id_toko
            $whereSql
        ) normalized_orders
        WHERE clean_phone <> ''
        GROUP BY phone_key";

    $customers = [];
    if ($limit === null || $limit > 0) {
        $listSql = "SELECT phone_key, customer_name, latest_phone, order_count, total_spent, store_count, last_order_at
                    FROM ($groupSql) customer_groups
                    ORDER BY order_count DESC, total_spent DESC, last_order_at DESC, phone_key ASC";
        if ($limit !== null) {
            $listSql .= ' LIMIT ' . (int) $limit;
        }
        $customers = run_order_summary_query($db, $listSql, $filters);
    }

    if ($limit !== null) {
        $metricsSql = "SELECT
                COUNT(*) AS unique_customers,
                COALESCE(SUM(CASE WHEN order_count >= 2 THEN 1 ELSE 0 END), 0) AS repeat_customers,
                COALESCE(SUM(CASE WHEN order_count >= 2 THEN order_count ELSE 0 END), 0) AS repeat_orders,
                COALESCE(SUM(order_count), 0) AS total_orders
            FROM ($groupSql) customer_totals";
        $metricsRow = run_order_summary_query($db, $metricsSql, $filters)[0] ?? [];
        $uniqueCustomers = (int) ($metricsRow['unique_customers'] ?? 0);
        $repeatCustomers = (int) ($metricsRow['repeat_customers'] ?? 0);
        $repeatOrders = (int) ($metricsRow['repeat_orders'] ?? 0);
        $totalOrders = (int) ($metricsRow['total_orders'] ?? 0);
    } else {
        $uniqueCustomers = count($customers);
        $repeatCustomers = 0;
        $repeatOrders = 0;
        $totalOrders = 0;
        foreach ($customers as $cust) {
            $cnt = (int) ($cust['order_count'] ?? 0);
            $totalOrders += $cnt;
            if ($cnt >= 2) {
                $repeatCustomers++;
                $repeatOrders += $cnt;
            }
        }
    }

    return [
        'unique_customers' => $uniqueCustomers,
        'repeat_customers' => $repeatCustomers,
        'repeat_orders' => $repeatOrders,
        'total_orders' => $totalOrders,
        'customers' => $customers,
    ];
}

/**
 * Formats an average duration in minutes into a concise Indonesian label.
 */
function format_duration_minutes($minutes): string
{
    if ($minutes === null || $minutes === '') {
        return '-';
    }
    $mins = max(0, (int) round((float) $minutes));
    if ($mins < 60) {
        return $mins . ' mnt';
    }
    $hours = intdiv($mins, 60);
    $rem = $mins % 60;
    return $rem > 0 ? "{$hours} j {$rem} mnt" : "{$hours} jam";
}

/**
 * Aggregates delivery counts, active/completed totals, revenue, and avg completion minutes per courier.
 */
function fetch_mitra_delivery_summary(mysqli $db, array $filters): array
{
    $whereSql = order_items_where_sql($filters) . ' AND p.id_mitra IS NOT NULL';
    $sql = "SELECT m.id_mitra, m.nama_mitra,
                   COUNT(*) AS total_deliveries,
                   COALESCE(SUM(CASE WHEN p.status = 'dikirim' THEN 1 ELSE 0 END), 0) AS active_deliveries,
                   COALESCE(SUM(CASE WHEN p.status = 'selesai' THEN 1 ELSE 0 END), 0) AS completed_deliveries,
                   COALESCE(SUM(p.total), 0) AS total_revenue,
                   ROUND(AVG(CASE
                       WHEN p.status = 'selesai'
                        AND p.status_updated_at IS NOT NULL
                        AND p.status_updated_at >= p.tanggal_pesanan
                       THEN TIMESTAMPDIFF(MINUTE, p.tanggal_pesanan, p.status_updated_at)
                   END)) AS avg_minutes
            FROM pesanan p
            JOIN mitra m ON m.id_mitra = p.id_mitra
            JOIN toko t ON t.id_toko = p.id_toko
            $whereSql
            GROUP BY m.id_mitra, m.nama_mitra
            ORDER BY completed_deliveries DESC, total_deliveries DESC, m.nama_mitra ASC";
    return run_order_summary_query($db, $sql, $filters);
}

/**
 * Returns admin badge labels and CSS classes keyed by canonical order status.
 */
function admin_order_status_meta(): array
{
    return [
        'baru' => ['label' => 'Baru', 'class' => 'order-status-baru'],
        'diproses' => ['label' => 'Diproses', 'class' => 'order-status-diproses'],
        'dikirim' => ['label' => 'Dikirim', 'class' => 'order-status-diproses'],
        'selesai' => ['label' => 'Selesai', 'class' => 'order-status-selesai'],
        'dibatalkan' => ['label' => 'Dibatalkan', 'class' => 'order-status-dibatalkan'],
    ];
}

/**
 * Returns the next quick-status action definition for an order row, or null when terminal/unavailable.
 */
function admin_order_next_quick_action(array $orderRow, bool $compact = false): ?array
{
    $status = (string) ($orderRow['status'] ?? '');
    if ($status === 'baru') {
        return [
            'status' => 'diproses',
            'label' => $compact ? 'Proses' : 'Terima & Proses',
            'icon' => 'fa-fire-burner',
            'btnClass' => 'btn-warning',
        ];
    }
    if ($status === 'diproses' && !empty($orderRow['id_mitra'])) {
        return [
            'status' => 'dikirim',
            'label' => $compact ? 'Kirim' : 'Kirim Pesanan',
            'icon' => 'fa-motorcycle',
            'btnClass' => 'btn-outline-info',
        ];
    }
    if (in_array($status, ['diproses', 'dikirim'], true)) {
        return [
            'status' => 'selesai',
            'label' => $compact ? 'Selesai' : 'Tandai Selesai',
            'icon' => 'fa-circle-check',
            'btnClass' => 'btn-outline-success',
        ];
    }

    return null;
}

/**
 * Fetches detail_pesanan rows keyed by id_pesanan for a list of order IDs (chunked for large batches).
 */
function fetch_order_details_map(mysqli $db, array $orderIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $orderIds), static fn(int $id): bool => $id > 0)));
    if ($ids === []) {
        return [];
    }

    $byOrder = [];
    foreach (array_chunk($ids, 500) as $chunkIds) {
        $placeholders = implode(',', array_fill(0, count($chunkIds), '?'));
        $stmt = $db->prepare(
            "SELECT id_pesanan, nama_menu, harga_satuan, jumlah, subtotal
             FROM detail_pesanan
             WHERE id_pesanan IN ($placeholders)
             ORDER BY id_detail ASC"
        );
        $stmt->bind_param(str_repeat('i', count($chunkIds)), ...$chunkIds);
        $stmt->execute();

        foreach ($stmt->get_result()->fetch_all(MYSQLI_ASSOC) as $row) {
            $byOrder[(int) $row['id_pesanan']][] = $row;
        }
    }
    return $byOrder;
}

/**
 * Formats a concise single-line preview of ordered menu items for admin tables.
 */
function format_order_items_preview(array $details, int $maxItems = 2): string
{
    if ($details === []) {
        return '';
    }

    $preview = implode(', ', array_map(
        static fn(array $d): string => $d['nama_menu'] . ' ×' . (int) $d['jumlah'],
        array_slice($details, 0, $maxItems)
    ));
    if (count($details) > $maxItems) {
        $preview .= ', +' . (count($details) - $maxItems) . ' lagi';
    }
    return $preview;
}

/**
 * Aggregates non-cancelled order counts, completed counts, and revenue per store for admin reporting.
 */
function fetch_store_performance_summary(mysqli $db, array $filters): array
{
    $whereSql = order_items_where_sql($filters);
    $sql = "SELECT t.id_toko, t.nama_toko, t.jam_buka, t.jam_tutup, t.is_paused, t.rating,
                   COUNT(*) AS total_orders,
                   COALESCE(SUM(CASE WHEN p.status = 'selesai' THEN 1 ELSE 0 END), 0) AS completed_orders,
                   COALESCE(SUM(p.total), 0) AS total_revenue
            FROM pesanan p
            JOIN toko t ON t.id_toko = p.id_toko
            $whereSql
            GROUP BY t.id_toko, t.nama_toko, t.jam_buka, t.jam_tutup, t.is_paused, t.rating
            ORDER BY total_revenue DESC, total_orders DESC, t.nama_toko ASC";
    return run_order_summary_query($db, $sql, $filters);
}

/**
 * Returns HTML for the wait-time badge on active orders, or empty string for terminal statuses.
 */
function order_wait_badge_html(array $order): string
{
    $status = (string) ($order['status'] ?? '');
    if (!in_array($status, ['baru', 'diproses', 'dikirim'], true)) {
        return '';
    }
    $orderTs = strtotime((string) ($order['tanggal_pesanan'] ?? ''));
    if ($orderTs === false || $orderTs > time()) {
        return '';
    }
    $elapsedMin = (int) floor((time() - $orderTs) / 60);
    $overdueClass = ($status === 'baru' && $elapsedMin >= 15) ? ' is-overdue' : '';
    return '<small class="order-wait-badge' . $overdueClass . '" title="Durasi sejak pesanan masuk">'
        . e(format_duration_minutes($elapsedMin)) . ' lalu</small>';
}

/**
 * Renders customer name, phone/WA links, delivery address/Maps, and truncated note preview for admin order tables.
 */
function render_order_customer_summary(array $order, ?string $waUrl): void
{
    $customerName = (string) ($order['nama_pemesan'] ?? '');
    $phone = (string) ($order['no_telepon'] ?? '');
    $telHref = tel_url($phone !== '' ? $phone : null);
    echo e($customerName) . '<br>';
    if ($telHref !== null) {
        echo '<small><a href="' . e($telHref) . '" class="review-store-link">' . e($phone) . '</a></small>';
    } else {
        echo '<small class="text-muted">' . e($phone) . '</small>';
    }
    if ($waUrl !== null) {
        echo "\n" . '<a href="' . e($waUrl) . '" target="_blank" rel="noopener" class="hero-wa-link"'
            . ' title="Kirim pembaruan status ke WhatsApp pelanggan" aria-label="Chat WhatsApp ' . e($customerName) . '">'
            . '<i class="fa-brands fa-whatsapp" aria-hidden="true"></i> WA</a>';
    }
    $address = (string) ($order['alamat_pengiriman'] ?? '');
    if ($address !== '') {
        $mapsUrl = google_maps_search_url($address);
        echo '<br><small class="text-muted"><i class="fa-solid fa-location-dot" aria-hidden="true"></i> ' . e($address) . '</small>';
        if ($mapsUrl !== null) {
            echo "\n" . '<a href="' . e($mapsUrl) . '" target="_blank" rel="noopener" class="courier-map-link ms-1">Maps</a>';
        }
    }
    $note = trim((string) ($order['catatan'] ?? ''));
    if ($note !== '') {
        $shortNote = mb_strlen($note, 'UTF-8') > 60
            ? mb_substr($note, 0, 57, 'UTF-8') . '…'
            : $note;
        echo '<br><small class="order-note-preview" title="' . e($note) . '">'
            . '<i class="fa-regular fa-note-sticky" aria-hidden="true"></i> ' . e($shortNote) . '</small>';
    }
}

/**
 * Renders quick courier confirmation link and 1-click copy button when an active order has a courier token.
 */
function render_order_courier_quick_links(array $order, bool $wrapBlock = false): void
{
    if (empty($order['id_mitra']) || empty($order['delivery_token']) || ($order['status'] ?? '') === 'dibatalkan') {
        return;
    }

    $oid = (int) ($order['id_pesanan'] ?? 0);
    $courierPath = app_url('public/kurir.php?token=' . urlencode((string) $order['delivery_token']));
    if ($wrapBlock) {
        echo '<div class="order-courier-quick d-flex align-items-center gap-1 flex-wrap mt-1">';
    }
    echo '<a href="' . e($courierPath) . '" target="_blank" rel="noopener" class="courier-map-link" title="Buka halaman konfirmasi kurir">'
        . '<i class="fa-solid fa-motorcycle" aria-hidden="true"></i> Kurir</a>' . "\n"
        . '<button type="button" class="btn-copy-code btn-copy-courier" data-courier-path="' . e($courierPath) . '"'
        . ' title="Salin tautan konfirmasi kurir" aria-label="Salin tautan kurir pesanan #' . $oid . '">Salin</button>';
    if ($wrapBlock) {
        echo '</div>';
    }
}

/**
 * Renders the single-click next quick-status submit button for an order row, if eligible.
 */
function render_order_quick_status_button(array $orderRow, bool $compact = false, string $extraClass = ''): void
{
    $quickAction = admin_order_next_quick_action($orderRow, $compact);
    if ($quickAction === null) {
        return;
    }

    $classAttr = 'btn btn-sm ' . $quickAction['btnClass'] . ' fw-semibold' . ($extraClass !== '' ? ' ' . $extraClass : '');
    echo '<button type="submit" name="quick_status" value="' . e($quickAction['status']) . '" formnovalidate'
        . ' class="' . e($classAttr) . '">'
        . '<i class="fa-solid ' . e($quickAction['icon']) . '" aria-hidden="true"></i> '
        . e($quickAction['label']) . '</button>';
}
