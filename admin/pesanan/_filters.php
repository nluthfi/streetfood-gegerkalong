<?php

/**
 * Builds shared order filter state and prepared SQL WHERE clauses for pesanan list and CSV export.
 */
function build_order_filters(?int $storeScopeId, array $query): array
{
    $allowedStatuses = ['baru', 'diproses', 'dikirim', 'selesai', 'dibatalkan'];
    $status = trim((string) ($query['status'] ?? ''));
    if (!in_array($status, $allowedStatuses, true)) {
        $status = '';
    }

    $keyword = trim((string) ($query['q'] ?? ''));
    $tokoFilter = ($storeScopeId === null) ? max(0, (int) ($query['toko'] ?? 0)) : 0;
    $effectiveStoreId = $storeScopeId ?? ($tokoFilter > 0 ? $tokoFilter : null);
    $rawMitra = trim((string) ($query['mitra'] ?? ''));
    $mitraFilter = '';
    if ($rawMitra === 'direct') {
        $mitraFilter = 'direct';
    } elseif ($rawMitra !== '' && ctype_digit($rawMitra) && (int) $rawMitra > 0) {
        $mitraFilter = (string) (int) $rawMitra;
    }
    $dari = validate_date_ymd((string) ($query['dari'] ?? ''));
    $sampai = validate_date_ymd((string) ($query['sampai'] ?? ''));
    if ($dari !== '' && $sampai !== '' && $dari > $sampai) {
        [$dari, $sampai] = [$sampai, $dari];
    }

    $where = [];
    $params = [];
    $types = '';

    if ($effectiveStoreId !== null) {
        $where[] = 'p.id_toko = ?';
        $params[] = $effectiveStoreId;
        $types .= 'i';
    }
    if ($status !== '') {
        $where[] = 'p.status = ?';
        $params[] = $status;
        $types .= 's';
    }
    if ($mitraFilter === 'direct') {
        $where[] = 'p.id_mitra IS NULL';
    } elseif ($mitraFilter !== '') {
        $where[] = 'p.id_mitra = ?';
        $params[] = (int) $mitraFilter;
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
    if ($keyword !== '') {
        $cleanId = ltrim($keyword, '#');
        $idMatch = ctype_digit($cleanId) ? (int) $cleanId : 0;
        $like = "%{$keyword}%";
        if ($idMatch > 0) {
            $where[] = '(p.id_pesanan = ? OR p.nama_pemesan LIKE ? OR p.no_telepon LIKE ? OR p.alamat_pengiriman LIKE ? OR t.nama_toko LIKE ?)';
            $params[] = $idMatch;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $types .= 'issss';
        } else {
            $where[] = '(p.nama_pemesan LIKE ? OR p.no_telepon LIKE ? OR p.alamat_pengiriman LIKE ? OR t.nama_toko LIKE ?)';
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $params[] = $like;
            $types .= 'ssss';
        }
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
    if ($keyword !== '') {
        $activeQuery['q'] = $keyword;
    }
    if ($dari !== '') {
        $activeQuery['dari'] = $dari;
    }
    if ($sampai !== '') {
        $activeQuery['sampai'] = $sampai;
    }

    return [
        'allowedStatuses' => $allowedStatuses,
        'status' => $status,
        'toko' => $tokoFilter,
        'effectiveStoreId' => $effectiveStoreId,
        'mitra' => $mitraFilter,
        'q' => $keyword,
        'dari' => $dari,
        'sampai' => $sampai,
        'whereSql' => $where ? ('WHERE ' . implode(' AND ', $where)) : '',
        'params' => $params,
        'types' => $types,
        'activeQuery' => $activeQuery,
    ];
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
    $stmt = $db->prepare($sql);
    $params = $filters['params'] ?? [];
    if ($params) {
        $stmt->bind_param((string) ($filters['types'] ?? ''), ...$params);
    }
    $stmt->execute();
    return $stmt->get_result()->fetch_all(MYSQLI_ASSOC);
}
