<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';

$roleFilter = trim((string) ($_GET['role'] ?? ''));
if (!in_array($roleFilter, ['admin', 'toko'], true)) {
    $roleFilter = '';
}
$statusFilter = trim((string) ($_GET['status'] ?? ''));
if (!in_array($statusFilter, ['aktif', 'nonaktif'], true)) {
    $statusFilter = '';
}
$tokoFilter = filter_input(INPUT_GET, 'toko', FILTER_VALIDATE_INT);
if ($tokoFilter === false || $tokoFilter === null || $tokoFilter < 1) {
    $tokoFilter = 0;
}
$keyword = trim((string) ($_GET['q'] ?? ''));

$where = [];
$params = [];
$types = '';
if ($roleFilter !== '') {
    $where[] = 'u.role = ?';
    $params[] = $roleFilter;
    $types .= 's';
}
if ($statusFilter === 'aktif') {
    $where[] = 'u.is_active = 1';
} elseif ($statusFilter === 'nonaktif') {
    $where[] = 'u.is_active = 0';
}
if ($tokoFilter > 0) {
    $where[] = 'u.id_toko = ?';
    $params[] = $tokoFilter;
    $types .= 'i';
}
if ($keyword !== '') {
    $like = "%{$keyword}%";
    $where[] = '(u.username LIKE ? OR t.nama_toko LIKE ?)';
    $params[] = $like;
    $params[] = $like;
    $types .= 'ss';
}
$whereSql = $where ? ('WHERE ' . implode(' AND ', $where)) : '';

$userStmt = $koneksi->prepare(
    "SELECT u.id_user, u.username, u.role, u.id_toko, u.is_active, t.nama_toko
     FROM users u
     LEFT JOIN toko t ON t.id_toko = u.id_toko
     $whereSql
     ORDER BY u.id_user ASC"
);
if ($params) {
    $userStmt->bind_param($types, ...$params);
}
$userStmt->execute();
$users = $userStmt->get_result()->fetch_all(MYSQLI_ASSOC);

$userStats = $koneksi->query(
    "SELECT COUNT(*) AS total_cnt,
            COALESCE(SUM(CASE WHEN role = 'admin' AND is_active = 1 THEN 1 ELSE 0 END), 0) AS active_admin_cnt,
            COALESCE(SUM(CASE WHEN role = 'toko' AND is_active = 1 THEN 1 ELSE 0 END), 0) AS active_toko_cnt
     FROM users"
)->fetch_assoc() ?: [];
$hasUserFilters = $roleFilter !== '' || $statusFilter !== '' || $tokoFilter > 0 || $keyword !== '';

$stores = $koneksi->query(
    "SELECT t.id_toko, t.nama_toko,
            COALESCE(SUM(CASE WHEN u.role = 'toko' AND u.is_active = 1 THEN 1 ELSE 0 END), 0) AS active_owner_cnt
     FROM toko t
     LEFT JOIN users u ON u.id_toko = t.id_toko
     GROUP BY t.id_toko, t.nama_toko
     ORDER BY t.nama_toko ASC"
)->fetch_all(MYSQLI_ASSOC);
$storesWithoutOwner = count(array_filter(
    $stores,
    static fn(array $s): bool => (int) ($s['active_owner_cnt'] ?? 0) === 0
));
$currentUserId = (int) ($_SESSION['id_user'] ?? 0);

$renderUserReturnFields = static function () use ($roleFilter, $statusFilter, $tokoFilter, $keyword): void {
    if ($roleFilter !== '') {
        echo '<input type="hidden" name="return_role" value="' . e($roleFilter) . '">' . "\n";
    }
    if ($statusFilter !== '') {
        echo '<input type="hidden" name="return_status" value="' . e($statusFilter) . '">' . "\n";
    }
    if ($tokoFilter > 0) {
        echo '<input type="hidden" name="return_toko" value="' . $tokoFilter . '">' . "\n";
    }
    if ($keyword !== '') {
        echo '<input type="hidden" name="return_q" value="' . e($keyword) . '">' . "\n";
    }
};

$successMessages = [
    'created' => 'Akun pengguna baru berhasil ditambahkan.',
    'toggled' => 'Status aktif akun berhasil diperbarui.',
    'reset' => 'Password akun berhasil direset.',
    'access_updated' => 'Peran dan toko akun berhasil diperbarui.',
];
$errorMessages = [
    'username' => 'Username harus 3–50 karakter (huruf, angka, titik, garis bawah, atau tanda hubung).',
    'password' => 'Password harus 8 sampai 72 karakter.',
    'role' => 'Peran akun tidak valid.',
    'toko' => 'Pilih toko yang valid untuk akun Pemilik Toko.',
    'duplicate' => 'Username sudah digunakan oleh akun lain.',
    'self' => 'Anda tidak dapat menonaktifkan akun yang sedang digunakan.',
    'self_reset' => 'Gunakan halaman Ubah Password untuk mengganti password akun Anda sendiri.',
    'self_role' => 'Anda tidak dapat mengubah peran akun yang sedang digunakan.',
    'last_admin' => 'Minimal harus ada satu akun Admin platform yang aktif.',
    'notfound' => 'Akun tidak ditemukan.',
];

include '../../app/views/layout/header.php';
include '../../app/views/layout/sidebar.php';
?>

<main class="main-content">
    <div class="mb-4"><h2 class="fw-bold">STREET FOOD</h2></div>

    <?php render_admin_alerts($successMessages, $errorMessages); ?>

    <div class="row g-4">
        <div class="col-lg-5">
            <div class="table-container">
                <div class="table-header">
                    <div>
                        <h4>Tambah Akun</h4>
                        <p>Buat akun Admin atau Pemilik Toko (UMKM)</p>
                    </div>
                </div>

                <form action="proses_user.php" method="POST">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="create">
                    <?php $renderUserReturnFields(); ?>

                    <div class="mb-3">
                        <label for="username" class="form-label">Username</label>
                        <input type="text" id="username" name="username" class="form-control"
                            minlength="3" maxlength="50" pattern="[A-Za-z0-9_.-]{3,50}"
                            title="3–50 karakter: huruf, angka, titik, garis bawah, atau tanda hubung"
                            placeholder="Contoh: pemilik_yamin"<?= ($tokoFilter > 0 && !$users) ? ' autofocus' : '' ?> required>
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Password</label>
                        <div class="password-field-wrap">
                            <input type="password" id="password" name="password" class="form-control"
                                minlength="8" maxlength="72" placeholder="Minimal 8 karakter" required>
                            <button type="button" class="password-toggle-btn" data-toggle-password="password" aria-label="Tampilkan password" aria-pressed="false">
                                <i class="fa-regular fa-eye" aria-hidden="true"></i>
                            </button>
                        </div>
                    </div>

                    <div class="mb-3">
                        <label for="role" class="form-label">Peran</label>
                        <select id="role" name="role" class="form-select" required>
                            <option value="toko"<?= $roleFilter !== 'admin' ? ' selected' : '' ?>>Pemilik Toko (UMKM)</option>
                            <option value="admin"<?= $roleFilter === 'admin' ? ' selected' : '' ?>>Admin Platform</option>
                        </select>
                    </div>

                    <div class="mb-4" id="storeSelectGroup">
                        <label for="id_toko" class="form-label">Toko Terhubung</label>
                        <select id="id_toko" name="id_toko" class="form-select" required>
                            <option value="">-- Pilih Toko --</option>
                            <?php foreach ($stores as $store):
                                $sid = (int) $store['id_toko'];
                            ?>
                            <option value="<?= $sid ?>"<?= $tokoFilter === $sid ? ' selected' : '' ?>>
                                <?= e($store['nama_toko']) ?><?= (int) ($store['active_owner_cnt'] ?? 0) === 0 ? ' (belum ada akun)' : '' ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>

                    <button type="submit" class="btn btn-primary w-100">
                        <i class="fa-solid fa-user-plus" aria-hidden="true"></i> Buat Akun
                    </button>
                </form>
            </div>
        </div>

        <div class="col-lg-7">
            <div class="table-container">
                <div class="table-header">
                    <div>
                        <h4>Daftar Akun (<?= number_format(count($users)) ?>)</h4>
                        <p>
                            <?= number_format((int) ($userStats['active_admin_cnt'] ?? 0)) ?> admin aktif ·
                            <?= number_format((int) ($userStats['active_toko_cnt'] ?? 0)) ?> pemilik toko aktif
                        </p>
                    </div>
                    <?php if ($storesWithoutOwner > 0): ?>
                    <a href="<?= e(app_url('admin/toko/toko.php?status=setup')) ?>" class="usage-pill usage-pill-warn text-decoration-none">
                        <i class="fa-solid fa-user-xmark" aria-hidden="true"></i>
                        <span><?= number_format($storesWithoutOwner) ?> toko belum ada akun aktif</span>
                    </a>
                    <?php endif; ?>
                </div>

                <form method="GET" class="d-flex gap-2 mb-3 flex-wrap">
                    <select name="role" class="form-select" style="max-width: 160px;" aria-label="Filter peran akun">
                        <option value="">Semua Peran</option>
                        <option value="toko"<?= $roleFilter === 'toko' ? ' selected' : '' ?>>Pemilik Toko</option>
                        <option value="admin"<?= $roleFilter === 'admin' ? ' selected' : '' ?>>Admin</option>
                    </select>
                    <select name="status" class="form-select" style="max-width: 150px;" aria-label="Filter status akun">
                        <option value="">Semua Status</option>
                        <option value="aktif"<?= $statusFilter === 'aktif' ? ' selected' : '' ?>>Aktif</option>
                        <option value="nonaktif"<?= $statusFilter === 'nonaktif' ? ' selected' : '' ?>>Nonaktif</option>
                    </select>
                    <select name="toko" class="form-select" style="max-width: 190px;" aria-label="Filter toko akun">
                        <option value="0">Semua Toko</option>
                        <?php foreach ($stores as $store):
                            $sid = (int) $store['id_toko'];
                        ?>
                        <option value="<?= $sid ?>"<?= $tokoFilter === $sid ? ' selected' : '' ?>>
                            <?= e($store['nama_toko']) ?>
                        </option>
                        <?php endforeach; ?>
                    </select>
                    <input class="form-control flex-grow-1" style="min-width: 160px;" type="search" name="q" maxlength="100" value="<?= e($keyword) ?>" placeholder="Cari username atau toko..." aria-label="Kata kunci akun">
                    <button type="submit" class="btn btn-outline-secondary">Filter</button>
                    <?php if ($hasUserFilters): ?>
                    <a href="users.php" class="btn btn-outline-secondary">Reset</a>
                    <?php endif; ?>
                </form>

                <div class="table-responsive">
                    <table class="custom-table">
                        <thead>
                            <tr>
                                <th>Username</th>
                                <th>Peran</th>
                                <th>Toko</th>
                                <th>Status</th>
                                <th>Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($users as $u):
                            $uid = (int) $u['id_user'];
                            $isActive = (int) $u['is_active'] === 1;
                            $isTokoRole = $u['role'] === 'toko';
                        ?>
                            <tr>
                                <td><strong><?= e($u['username']) ?></strong></td>
                                <td>
                                    <span class="custom-badge">
                                        <?= $isTokoRole ? 'Pemilik Toko' : 'Admin' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($isTokoRole && !empty($u['id_toko']) && !empty($u['nama_toko'])): ?>
                                    <a href="<?= e(app_url('admin/toko/edit_toko.php?id=' . (int) $u['id_toko'])) ?>" class="review-store-link"><?= e($u['nama_toko']) ?></a>
                                    <?php else: ?>
                                    <?= $isTokoRole ? e($u['nama_toko'] ?: '-') : 'Semua Toko' ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="order-status-badge <?= $isActive ? 'order-status-selesai' : 'order-status-dibatalkan' ?>">
                                        <?= $isActive ? 'Aktif' : 'Nonaktif' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($uid !== $currentUserId): ?>
                                    <div class="d-flex gap-1 flex-wrap">
                                        <form action="proses_user.php" method="POST" style="display:inline">
                                            <?= csrf_field() ?>
                                            <input type="hidden" name="action" value="toggle">
                                            <input type="hidden" name="id_user" value="<?= $uid ?>">
                                            <?php $renderUserReturnFields(); ?>
                                            <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                                                <?= $isActive ? 'Nonaktifkan' : 'Aktifkan' ?>
                                            </button>
                                        </form>
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal" data-bs-target="#editAccess<?= $uid ?>">
                                            Ubah Akses
                                        </button>
                                        <button type="button" class="btn btn-sm btn-outline-secondary"
                                            data-bs-toggle="modal" data-bs-target="#resetPw<?= $uid ?>">
                                            Reset Password
                                        </button>
                                    </div>
                                    <?php else: ?>
                                    <span class="text-muted small">Akun Anda</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        <?php if (!$users): ?>
                            <tr>
                                <td colspan="5" class="text-center">Tidak ada akun yang sesuai filter.</td>
                            </tr>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>

<?php foreach ($users as $u):
    $uid = (int) $u['id_user'];
    if ($uid === $currentUserId) {
        continue;
    }
?>
<div class="modal fade" id="editAccess<?= $uid ?>" tabindex="-1" aria-labelledby="editAccessTitle<?= $uid ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="editAccessTitle<?= $uid ?>">Ubah Akses: <?= e($u['username']) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <form action="proses_user.php" method="POST" data-access-form>
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="update_access">
                    <input type="hidden" name="id_user" value="<?= $uid ?>">
                    <?php $renderUserReturnFields(); ?>
                    <div class="mb-3">
                        <label for="access_role_<?= $uid ?>" class="form-label">Peran</label>
                        <select id="access_role_<?= $uid ?>" name="role" class="form-select" data-access-role required>
                            <option value="toko"<?= $u['role'] === 'toko' ? ' selected' : '' ?>>Pemilik Toko (UMKM)</option>
                            <option value="admin"<?= $u['role'] === 'admin' ? ' selected' : '' ?>>Admin Platform</option>
                        </select>
                    </div>
                    <div data-access-store-group>
                        <label for="access_toko_<?= $uid ?>" class="form-label">Toko Terhubung</label>
                        <select id="access_toko_<?= $uid ?>" name="id_toko" class="form-select" data-access-store>
                            <option value="">-- Pilih Toko --</option>
                            <?php foreach ($stores as $store):
                                $sid = (int) $store['id_toko'];
                            ?>
                            <option value="<?= $sid ?>"<?= (int) ($u['id_toko'] ?? 0) === $sid ? ' selected' : '' ?>>
                                <?= e($store['nama_toko']) ?>
                            </option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan Akses</button>
                </div>
            </form>
        </div>
    </div>
</div>
<div class="modal fade" id="resetPw<?= $uid ?>" tabindex="-1" aria-labelledby="resetPwTitle<?= $uid ?>" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content border-0 rounded-4">
            <div class="modal-header border-0">
                <h5 class="modal-title fw-bold" id="resetPwTitle<?= $uid ?>">Reset Password: <?= e($u['username']) ?></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Tutup"></button>
            </div>
            <form action="proses_user.php" method="POST">
                <div class="modal-body">
                    <?= csrf_field() ?>
                    <input type="hidden" name="action" value="reset_password">
                    <input type="hidden" name="id_user" value="<?= $uid ?>">
                    <?php $renderUserReturnFields(); ?>
                    <label for="new_password_<?= $uid ?>" class="form-label">Password Baru</label>
                    <div class="password-field-wrap">
                        <input type="password" id="new_password_<?= $uid ?>" name="new_password" class="form-control"
                            minlength="8" maxlength="72" placeholder="Minimal 8 karakter" required>
                        <button type="button" class="password-toggle-btn" data-toggle-password="new_password_<?= $uid ?>" aria-label="Tampilkan password" aria-pressed="false">
                            <i class="fa-regular fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
                <div class="modal-footer border-0">
                    <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Batal</button>
                    <button type="submit" class="btn btn-primary">Simpan Password</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php endforeach; ?>

<script>
(() => {
    const bindRoleStoreToggle = (roleSelect, storeGroup, storeSelect) => {
        if (!roleSelect || !storeGroup || !storeSelect) return null;
        const sync = () => {
            const isToko = roleSelect.value === 'toko';
            storeGroup.style.display = isToko ? '' : 'none';
            storeSelect.required = isToko;
            if (!isToko) storeSelect.value = '';
        };
        roleSelect.addEventListener('change', sync);
        sync();
        return sync;
    };

    const createRoleSync = bindRoleStoreToggle(
        document.getElementById('role'),
        document.getElementById('storeSelectGroup'),
        document.getElementById('id_toko')
    );

    if (typeof document.querySelectorAll === 'function') {
        const accessSyncByForm = new Map();
        document.querySelectorAll('[data-access-form]').forEach((form) => {
            const syncFn = bindRoleStoreToggle(
                form.querySelector('[data-access-role]'),
                form.querySelector('[data-access-store-group]'),
                form.querySelector('[data-access-store]')
            );
            if (syncFn) accessSyncByForm.set(form, syncFn);
        });

        if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
            window.addEventListener('pageshow', () => {
                if (createRoleSync) createRoleSync();
                accessSyncByForm.forEach((syncFn) => syncFn());
            });
        }

        document.querySelectorAll('.modal').forEach((modal) => {
            modal.addEventListener('hidden.bs.modal', () => {
                const form = typeof modal.querySelector === 'function' ? modal.querySelector('form') : null;
                if (form) {
                    if (typeof form.reset === 'function') form.reset();
                    const syncFn = accessSyncByForm.get(form);
                    if (syncFn) syncFn();
                }
                if (typeof modal.querySelectorAll === 'function') {
                    modal.querySelectorAll('[data-toggle-password]').forEach((btn) => {
                        const input = btn.dataset && btn.dataset.togglePassword
                            ? document.getElementById(btn.dataset.togglePassword)
                            : null;
                        if (input) input.type = 'password';
                        btn.setAttribute('aria-pressed', 'false');
                        btn.setAttribute('aria-label', 'Tampilkan password');
                        const icon = typeof btn.querySelector === 'function' ? btn.querySelector('i') : null;
                        if (icon) icon.className = 'fa-regular fa-eye';
                    });
                }
            });
        });
    }
})();
</script>

<?php include '../../app/views/layout/footer.php'; ?>
