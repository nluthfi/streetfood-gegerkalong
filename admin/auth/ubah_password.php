<?php
require_once '../../app/config/security.php';
require_admin();
require_once '../../app/config/database.php';
require_once '../../app/views/layout/header.php';
require_once '../../app/views/layout/sidebar.php';
require_once '../../app/views/layout/alerts.php';

$successMessages = [
    'updated' => 'Password akun berhasil diperbarui.',
];
$errorMessages = [
    'current' => 'Password saat ini tidak sesuai.',
    'length' => 'Password baru harus 8 sampai 72 karakter.',
    'mismatch' => 'Konfirmasi password baru tidak cocok.',
    'same' => 'Password baru harus berbeda dari password saat ini.',
    'rate' => 'Terlalu banyak percobaan gagal. Silakan tunggu 15 menit lagi.',
    'notfound' => 'Akun admin tidak ditemukan.',
];
?>

<main class="main-content">
    <div class="form-page">
        <div class="form-card">
            <div class="form-title">
                <h2>Ubah Password</h2>
                <p>Perbarui password akun <strong><?= e($_SESSION['username'] ?? 'admin') ?></strong></p>
            </div>

            <?php render_admin_alerts($successMessages, $errorMessages); ?>

            <form action="proses_ubah_password.php" method="POST">
                <?= csrf_field() ?>

                <div class="mb-3">
                    <label for="current_password" class="form-label">Password Saat Ini</label>
                    <div class="password-field-wrap">
                        <input type="password" id="current_password" name="current_password" class="form-control"
                            autocomplete="current-password" autofocus required>
                        <button type="button" class="password-toggle-btn" data-toggle-password="current_password" aria-label="Tampilkan password" aria-pressed="false">
                            <i class="fa-regular fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="mb-3">
                    <label for="new_password" class="form-label">Password Baru</label>
                    <div class="password-field-wrap">
                        <input type="password" id="new_password" name="new_password" class="form-control"
                            autocomplete="new-password" minlength="8" maxlength="72" required>
                        <button type="button" class="password-toggle-btn" data-toggle-password="new_password" aria-label="Tampilkan password" aria-pressed="false">
                            <i class="fa-regular fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                    <div class="form-text">Minimal 8 karakter (maksimal 72 byte).</div>
                </div>

                <div class="mb-3">
                    <label for="confirm_password" class="form-label">Konfirmasi Password Baru</label>
                    <div class="password-field-wrap">
                        <input type="password" id="confirm_password" name="confirm_password" class="form-control"
                            autocomplete="new-password" minlength="8" maxlength="72" required>
                        <button type="button" class="password-toggle-btn" data-toggle-password="confirm_password" aria-label="Tampilkan password" aria-pressed="false">
                            <i class="fa-regular fa-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>

                <div class="form-action">
                    <button type="submit" class="form-button primary">
                        <i class="fa-solid fa-key" aria-hidden="true"></i>
                        Simpan Password
                    </button>

                    <a href="<?= app_url('admin/dashboard.php') ?>" class="form-button secondary text-decoration-none">
                        Kembali
                    </a>
                </div>
            </form>
        </div>
    </div>
</main>

<script>
(() => {
    const form = document.querySelector('form[action="proses_ubah_password.php"]');
    const currentInput = document.getElementById('current_password');
    const newInput = document.getElementById('new_password');
    const confirmInput = document.getElementById('confirm_password');
    if (!form || !currentInput || !newInput || !confirmInput) return;

    const syncPasswordMatch = () => {
        if (typeof newInput.setCustomValidity === 'function') {
            const sameAsCurrent = newInput.value !== '' && currentInput.value !== '' && newInput.value === currentInput.value;
            newInput.setCustomValidity(sameAsCurrent ? 'Password baru harus berbeda dari password saat ini.' : '');
        }
        if (typeof confirmInput.setCustomValidity === 'function') {
            const mismatch = confirmInput.value !== '' && confirmInput.value !== newInput.value;
            confirmInput.setCustomValidity(mismatch ? 'Konfirmasi password baru tidak cocok.' : '');
        }
    };
    [currentInput, newInput, confirmInput].forEach((input) => input.addEventListener('input', syncPasswordMatch));
    form.addEventListener('submit', (e) => {
        syncPasswordMatch();
        if (typeof form.checkValidity === 'function' && !form.checkValidity()) {
            e.preventDefault();
            if (typeof form.reportValidity === 'function') form.reportValidity();
        }
    });
})();
</script>

<?php include '../../app/views/layout/footer.php'; ?>
