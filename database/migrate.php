<?php

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit('CLI only.');
}

$checkOnly = in_array('--check', $argv, true);
$waitSeconds = 0;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--wait=')) {
        $waitSeconds = max(0, min(120, (int) substr($arg, 7)));
    }
}

mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

$host = getenv('DB_HOST') ?: 'localhost';
$user = getenv('DB_USER') ?: 'root';
$pass = getenv('DB_PASSWORD') ?: '';
$dbName = getenv('DB_NAME') ?: 'db_streetfood';

$deadline = time() + $waitSeconds;
$koneksi = null;
while (true) {
    try {
        $koneksi = new mysqli($host, $user, $pass, $dbName);
        $koneksi->set_charset('utf8mb4');
        break;
    } catch (mysqli_sql_exception $e) {
        if (time() >= $deadline) {
            fwrite(STDERR, "Database connection failed: {$e->getMessage()}\n");
            exit(1);
        }
        sleep(1);
    }
}

function column_exists(mysqli $db, string $table, string $column): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM INFORMATION_SCHEMA.COLUMNS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?
         LIMIT 1'
    );
    $stmt->bind_param('ss', $table, $column);
    $stmt->execute();
    return $stmt->get_result()->fetch_row() !== null;
}

function table_exists(mysqli $db, string $table): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM INFORMATION_SCHEMA.TABLES
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?
         LIMIT 1'
    );
    $stmt->bind_param('s', $table);
    $stmt->execute();
    return $stmt->get_result()->fetch_row() !== null;
}

function index_exists(mysqli $db, string $table, string $indexName): bool
{
    $stmt = $db->prepare(
        'SELECT 1 FROM INFORMATION_SCHEMA.STATISTICS
         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ?
         LIMIT 1'
    );
    $stmt->bind_param('ss', $table, $indexName);
    $stmt->execute();
    return $stmt->get_result()->fetch_row() !== null;
}

function run_sql_batch(mysqli $db, string $sql): void
{
    if (trim($sql) === '') {
        return;
    }
    $db->multi_query($sql);
    do {
        if ($result = $db->store_result()) {
            $result->free();
        }
    } while ($db->more_results() && $db->next_result());
}

// Schema migrations that may already be present in fresh db_streetfood.sql imports; baseline if columns exist
$legacyMarkers = [
    '2026_11_29_roles_and_delivery.sql' => [['users', 'role'], ['pesanan', 'id_mitra']],
    '2026_11_29_menu_availability.sql' => [['menu', 'is_available']],
    '2026_11_29_store_pause.sql' => [['toko', 'is_paused']],
    '2026_11_30_delivery_tracking.sql' => [['pesanan', 'delivery_token']],
    '2026_11_30_order_cancellation_reason.sql' => [['pesanan', 'alasan_batal'], ['pesanan', 'status_updated_at']],
    '2026_12_04_store_notice.sql' => [['toko', 'catatan_toko']],
];

$legacyIndexMarkers = [
    '2026_12_11_pesanan_indexes.sql' => [
        ['pesanan', 'idx_pesanan_toko_status'],
        ['pesanan', 'idx_pesanan_status_tanggal'],
        ['pesanan', 'idx_pesanan_tanggal'],
    ],
];

$hasTrackingTable = table_exists($koneksi, 'schema_migrations');
if (!$checkOnly && !$hasTrackingTable) {
    $koneksi->query(
        'CREATE TABLE IF NOT EXISTS `schema_migrations` (
            `migration` VARCHAR(120) NOT NULL PRIMARY KEY,
            `applied_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_general_ci'
    );
    $hasTrackingTable = true;
}

$applied = [];
if ($hasTrackingTable) {
    $rows = $koneksi->query('SELECT migration FROM schema_migrations')->fetch_all(MYSQLI_ASSOC);
    foreach ($rows as $row) {
        $applied[$row['migration']] = true;
    }
}

$files = glob(__DIR__ . '/migrations/*.sql') ?: [];
sort($files, SORT_STRING);

$pendingCount = 0;
$appliedNow = 0;

foreach ($files as $path) {
    $name = basename($path);
    if (isset($applied[$name])) {
        continue;
    }

    $alreadyInSchema = false;
    if (isset($legacyMarkers[$name])) {
        $alreadyInSchema = true;
        foreach ($legacyMarkers[$name] as [$table, $column]) {
            if (!column_exists($koneksi, $table, $column)) {
                $alreadyInSchema = false;
                break;
            }
        }
    } elseif (isset($legacyIndexMarkers[$name])) {
        $alreadyInSchema = true;
        foreach ($legacyIndexMarkers[$name] as [$table, $indexName]) {
            if (!index_exists($koneksi, $table, $indexName)) {
                $alreadyInSchema = false;
                break;
            }
        }
    }

    if ($checkOnly) {
        $pendingCount++;
        $status = $alreadyInSchema ? 'baseline-unrecorded' : 'pending';
        fwrite(STDOUT, "[{$status}] {$name}\n");
        continue;
    }

    if (!$alreadyInSchema) {
        $sql = file_get_contents($path);
        if ($sql === false) {
            fwrite(STDERR, "Failed to read migration: {$name}\n");
            exit(1);
        }
        run_sql_batch($koneksi, $sql);
    }

    $ins = $koneksi->prepare('INSERT IGNORE INTO schema_migrations (migration) VALUES (?)');
    $ins->bind_param('s', $name);
    $ins->execute();
    $appliedNow++;
    fwrite(STDOUT, ($alreadyInSchema ? '[baseline] ' : '[applied] ') . "{$name}\n");
}

if ($checkOnly) {
    if ($pendingCount > 0) {
        fwrite(STDERR, "{$pendingCount} migration(s) pending. Run: php database/migrate.php\n");
        exit(1);
    }
    fwrite(STDOUT, "All migrations up to date (" . count($files) . " total).\n");
    exit(0);
}

fwrite(STDOUT, "Migrations complete ({$appliedNow} newly recorded, " . count($files) . " total).\n");
