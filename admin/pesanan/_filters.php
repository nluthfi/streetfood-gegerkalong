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
        'q' => $keyword,
        'dari' => $dari,
        'sampai' => $sampai,
        'whereSql' => $where ? ('WHERE ' . implode(' AND ', $where)) : '',
        'params' => $params,
        'types' => $types,
        'activeQuery' => $activeQuery,
    ];
}
