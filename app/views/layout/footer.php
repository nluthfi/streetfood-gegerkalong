<footer class="text-center py-3 mt-5">
    <small>
        &copy; Kelompok 3 - C1 2026. All Rights Reserved.
    </small>
</footer>

<script src="https://cdn.jsdelivr.net/npm/bootstrap@5.3.7/dist/js/bootstrap.bundle.min.js"></script>
<script>
(() => {
    if (typeof document === 'undefined' || typeof document.querySelectorAll !== 'function') return;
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
})();
</script>
</body>
</html>