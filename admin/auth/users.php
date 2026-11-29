<?php
require_once '../../app/config/security.php';
require_admin(['admin']);
require_once '../../app/config/database.php';
require_once '../../app/views/layout/alerts.php';

$users = $koneksi->query(
    'SELECT u.id_user, u.username, u.role, u.id_toko, u.is_active, t.nama_toko
     FROM users u
     LEFT JOIN toko t ON t.id_toko = u.id_toko
     ORDER BY u.id_user ASC'
)->fetch_all(MYSQLI_ASSOC);

$stores = $koneksi->query('SELECT id_toko, nama_toko FROM toko ORDER BY nama_toko ASC')->fetch_all(MYSQLI_ASSOC);
$currentUserId = (int) ($_SESSION['id_user'] ?? 0);

$successMessages = [
    'created' => 'Akun pengguna baru berhasil ditambahkan.',
    'toggled' => 'Status aktif akun berhasil diperbarui.',
];
$errorMessages = [
    'username' => 'Username harus 3–50 karakter (huruf, angka, titik, garis bawah, atau tanda hubung).',
    'password' => 'Password harus 8 sampai 72 karakter.',
    'role' => 'Peran akun tidak valid.',
    'toko' => 'Pilih toko yang valid untuk akun Pemilik Toko.',
    'duplicate' => 'Username sudah digunakan oleh akun lain.',
    'self' => 'Anda tidak dapat menonaktifkan akun yang sedang digunakan.',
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

                    <div class="mb-3">
                        <label for="username" class="form-label">Username</label>
                        <input type="text" id="username" name="username" class="form-control"
                            minlength="3" maxlength="50" pattern="[A-Za-z0-9_.-]{3,50}"
                            placeholder="Contoh: pemilik_yamin" required>
                    </div>

                    <div class="mb-3">
                        <label for="password" class="form-label">Password</label>
                        <input type="password" id="password" name="password" class="form-control"
                            minlength="8" maxlength="72" placeholder="Minimal 8 karakter" required>
                    </div>

                    <div class="mb-3">
                        <label for="role" class="form-label">Peran</label>
                        <select id="role" name="role" class="form-select" required>
                            <option value="toko">Pemilik Toko (UMKM)</option>
                            <option value="admin">Admin Platform</option>
                        </select>
                    </div>

                    <div class="mb-4" id="storeSelectGroup">
                        <label for="id_toko" class="form-label">Toko Terhubung</label>
                        <select id="id_toko" name="id_toko" class="form-select" required>
                            <option value="">-- Pilih Toko --</option>
                            <?php foreach ($stores as $store): ?>
                            <option value="<?= (int) $store['id_toko'] ?>">
                                <?= e($store['nama_toko']) ?>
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
                        <p>Kelola akses admin platform dan pemilik toko</p>
                    </div>
                </div>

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
                                <td><?= $isTokoRole ? e($u['nama_toko'] ?: '-') : 'Semua Toko' ?></td>
                                <td>
                                    <span class="order-status-badge <?= $isActive ? 'order-status-selesai' : 'order-status-dibatalkan' ?>">
                                        <?= $isActive ? 'Aktif' : 'Nonaktif' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($uid !== $currentUserId): ?>
                                    <form action="proses_user.php" method="POST" style="display:inline">
                                        <?= csrf_field() ?>
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id_user" value="<?= $uid ?>">
                                        <button type="submit" class="btn btn-sm <?= $isActive ? 'btn-outline-danger' : 'btn-outline-success' ?>">
                                            <?= $isActive ? 'Nonaktifkan' : 'Aktifkan' ?>
                                        </button>
                                    </form>
                                    <?php else: ?>
                                    <span class="text-muted small">Akun Anda</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</main>

<script>
(() => {
    const roleSelect = document.getElementById('role');
    const storeGroup = document.getElementById('storeSelectGroup');
    const storeSelect = document.getElementById('id_toko');
    if (!roleSelect || !storeGroup || !storeSelect) return;

    const syncStoreField = () => {
        const isToko = roleSelect.value === 'toko';
        storeGroup.style.display = isToko ? '' : 'none';
        storeSelect.required = isToko;
        if (!isToko) storeSelect.value = '';
    };
    roleSelect.addEventListener('change', syncStoreField);
    syncStoreField();
})();
</script>

<?php include '../../app/views/layout/footer.php'; ?>
