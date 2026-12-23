<footer class="text-center py-3 mt-5">
    <small>
        &copy; Kelompok 3 - C1 2026. All Rights Reserved.
    </small>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.bundle.min.js"></script>
<script>
(() => {
    if (typeof document === 'undefined' || typeof document.querySelectorAll !== 'function') return;
    const nonBlankSel = 'input[type="text"][required], input[type="search"][required], input:not([type])[required], textarea[required]';
    const telSel = 'input[type="tel"][required]';
    const syncNonBlankField = (field) => {
        if (!field || !field.required || field.disabled || field.hidden || typeof field.setCustomValidity !== 'function') {
            return true;
        }
        const raw = field.value || '';
        const invalid = raw !== '' && raw.trim() === '';
        field.setCustomValidity(invalid ? 'Isian tidak boleh hanya spasi.' : '');
        return !invalid;
    };
    const syncTelField = (field) => {
        if (!field || !field.required || field.disabled || field.hidden || typeof field.setCustomValidity !== 'function') {
            return true;
        }
        const raw = field.value || '';
        const digits = raw.replace(/\D/g, '');
        const invalid = raw !== '' && digits.length < 6;
        field.setCustomValidity(invalid ? 'Nomor telepon minimal 6 digit angka.' : '');
        return !invalid;
    };
    document.querySelectorAll(nonBlankSel).forEach((field) => {
        field.addEventListener('input', () => syncNonBlankField(field));
    });
    document.querySelectorAll(telSel).forEach((field) => {
        field.addEventListener('input', () => syncTelField(field));
    });

    const actionSel = [
        'form[action*="update_status.php"]',
        'form[action*="bulk_status.php"]',
        'form[action*="bulk_availability.php"]',
        'form[action*="toggle_availability.php"]',
        'form[action*="toggle_pause.php"]',
        'form[action*="update_hours.php"]',
        'form[action*="proses_user.php"]',
        'form[action*="proses_ubah_password.php"]',
        'form[action*="proses_tambah.php"]',
        'form[action*="proses_edit.php"]',
        'form[action*="hapus_"]',
    ].join(', ');
    const guardedForms = [...document.querySelectorAll(actionSel)];
    guardedForms.forEach((form) => {
        form.addEventListener('submit', (e) => {
            if (e && e.defaultPrevented) return;
            if (typeof form.querySelectorAll === 'function') {
                const textBad = [...form.querySelectorAll(nonBlankSel)].some((field) => !syncNonBlankField(field));
                const telBad = [...form.querySelectorAll(telSel)].some((field) => !syncTelField(field));
                if (textBad || telBad) {
                    e.preventDefault();
                    if (typeof form.reportValidity === 'function') form.reportValidity();
                    return;
                }
            }
            if (form.dataset && form.dataset.submitting === '1') {
                e.preventDefault();
                return;
            }
            if (form.dataset) form.dataset.submitting = '1';
            if (e && e.submitter && e.submitter.style) e.submitter.style.opacity = '0.65';
        });
    });
    if (typeof window !== 'undefined' && typeof window.addEventListener === 'function') {
        window.addEventListener('pageshow', () => {
            guardedForms.forEach((form) => {
                if (form.dataset) delete form.dataset.submitting;
                if (typeof form.querySelectorAll === 'function') {
                    form.querySelectorAll('button[type="submit"]').forEach((btn) => {
                        if (btn.style) btn.style.opacity = '';
                    });
                }
            });
        });
    }
    document.querySelectorAll('[data-toggle-password]').forEach((btn) => {
        btn.addEventListener('click', () => {
            const input = document.getElementById(btn.dataset.togglePassword);
            if (!input) return;
            const show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', show ? 'Sembunyikan password' : 'Tampilkan password');
            const icon = typeof btn.querySelector === 'function' ? btn.querySelector('i') : null;
            if (icon) icon.className = show ? 'fa-regular fa-eye-slash' : 'fa-regular fa-eye';
        });
    });
})();
</script>
</body>
</html>