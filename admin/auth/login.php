<?php
require_once '../../app/config/app.php';
require_once '../../app/config/security.php';
start_secure_session();

if (!empty($_SESSION['login'])) {
    header('Location: ' . app_url('admin/dashboard.php'));
    exit;
}

$errorMessages = [
    'invalid' => 'Username atau password salah. Silakan coba lagi.',
    'rate' => 'Terlalu banyak percobaan login. Silakan tunggu 15 menit lagi.',
    'inactive' => 'Akun ini sedang dinonaktifkan atau belum terhubung ke toko.',
];
$errorCode = (string) ($_GET['error'] ?? '');
$errorMessage = $errorMessages[$errorCode] ?? '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex,nofollow">
    <title>Login - Street Food Gegerkalong</title>
    <link rel="icon" type="image/svg+xml" href="<?= app_url('public/favicon.svg') ?>">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
    <link href="https://cdn.jsdelivr.net/npm/bootstrap-icons@1.11.3/font/bootstrap-icons.min.css" rel="stylesheet">
    <link rel="stylesheet" href="<?= app_url('public/assets/auth/login.css?v=' . asset_version()) ?>">
</head>
<body>

    <main class="login-container d-flex align-items-center justify-content-center">
        <div class="login-box card p-4 p-sm-5 text-center">
            
            <div class="login-logo mb-3">
                🍜 STREET FOOD <span>GEGERKALONG</span>
            </div>
            
            <h1 class="h5 text-white fw-bold mb-1">Selamat Datang</h1>
            <p class="subtitle mb-4">Silakan masuk ke akun Anda</p>

            <?php if ($errorMessage !== ''): ?>
            <div class="alert alert-danger py-2 px-3 small text-start mb-3" role="alert">
                <i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>
                <?= e($errorMessage) ?>
            </div>
            <?php endif; ?>

            <form action="proses_login.php" method="POST">
                <?= csrf_field() ?>
                
                <div class="mb-3 text-start">
                    <label for="username" class="form-label text-light-gray small fw-medium mb-2">Username</label>
                    <div class="input-group-kustom">
                        <i class="bi bi-person-fill input-icon"></i>
                        <input type="text" class="form-control-kustom" id="username" name="username" maxlength="255" autocomplete="username" placeholder="Masukkan username Anda..." autofocus required>
                    </div>
                </div>

                <div class="mb-4 text-start">
                    <label for="password" class="form-label text-light-gray small fw-medium mb-2">Password</label>
                    <div class="input-group-kustom">
                        <i class="bi bi-lock-fill input-icon"></i>
                        <input type="password" class="form-control-kustom has-toggle" id="password" name="password" autocomplete="current-password" placeholder="Masukkan kata sandi..." required>
                        <button type="button" class="password-toggle-btn" data-toggle-password="password" aria-label="Tampilkan password" aria-pressed="false">
                            <i class="bi bi-eye" aria-hidden="true"></i>
                        </button>
                    </div>
                </div>
                <button type="submit" id="loginSubmitBtn" class="btn-accent-kustom w-100 fw-bold py-3 mb-2">Masuk</button>
            </form>

            <div class="mt-3">
                <a href="<?= app_url('public/') ?>" class="text-secondary-gray text-decoration-none">
                    <i class="bi bi-arrow-left"></i>
                    Kembali ke Beranda
                </a>
            </div>
        </div>
    </main>

    <script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/js/bootstrap.bundle.min.js"></script>
    <script>
    (() => {
        const loginForm = typeof document.querySelector === 'function'
            ? document.querySelector('form[action="proses_login.php"]')
            : null;
        const usernameInput = typeof document.getElementById === 'function'
            ? document.getElementById('username')
            : null;
        const submitBtn = typeof document.getElementById === 'function'
            ? document.getElementById('loginSubmitBtn')
            : null;

        const syncUsernameValidity = () => {
            if (!usernameInput || typeof usernameInput.setCustomValidity !== 'function') return true;
            const raw = usernameInput.value || '';
            const invalid = raw !== '' && raw.trim() === '';
            usernameInput.setCustomValidity(invalid ? 'Username tidak boleh hanya spasi.' : '');
            return !invalid;
        };
        if (usernameInput) {
            usernameInput.addEventListener('input', syncUsernameValidity);
            syncUsernameValidity();
        }
        if (loginForm && submitBtn) {
            const defaultLabel = submitBtn.textContent;
            loginForm.addEventListener('submit', (e) => {
                if (submitBtn.disabled) {
                    e.preventDefault();
                    return;
                }
                if (!syncUsernameValidity()) {
                    e.preventDefault();
                    if (typeof loginForm.reportValidity === 'function') loginForm.reportValidity();
                    return;
                }
                submitBtn.disabled = true;
                submitBtn.textContent = 'Memproses...';
            });
            if (typeof window.addEventListener === 'function') {
                window.addEventListener('pageshow', () => {
                    submitBtn.disabled = false;
                    submitBtn.textContent = defaultLabel;
                });
            }
        }

        document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
            btn.addEventListener('click', () => {
                const input = document.getElementById(btn.dataset.togglePassword);
                if (!input) return;
                const show = input.type === 'password';
                input.type = show ? 'text' : 'password';
                btn.setAttribute('aria-pressed', show ? 'true' : 'false');
                btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
                const icon = btn.querySelector('i');
                if (icon) icon.className = show ? 'bi bi-eye-slash' : 'bi bi-eye';
            });
        });
    })();
    </script>
</body>
</html>