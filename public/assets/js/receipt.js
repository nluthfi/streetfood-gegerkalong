(() => {
    if (typeof document === 'undefined') return;

    async function copyTextWithFallback(val) {
        if (!val) return false;
        if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
            try {
                await navigator.clipboard.writeText(val);
                return true;
            } catch (_) {}
        }
        if (typeof document.createElement === 'function' && document.body && typeof document.execCommand === 'function') {
            try {
                const ta = document.createElement('textarea');
                ta.value = val;
                ta.setAttribute('readonly', '');
                ta.style.position = 'fixed';
                ta.style.opacity = '0';
                document.body.appendChild(ta);
                ta.select();
                const ok = Boolean(document.execCommand('copy'));
                document.body.removeChild(ta);
                return ok;
            } catch (_) {}
        }
        return false;
    }

    if (typeof window !== 'undefined') {
        window.streetfoodCopyText = copyTextWithFallback;
        window.streetfoodBindAdminAutoRefresh = ({
            barId,
            textId,
            btnId,
            pauseKey,
            idleLabel,
            getPauseReason,
            onResume,
        }) => {
            const bar = document.getElementById(barId);
            const textEl = document.getElementById(textId);
            const btn = document.getElementById(btnId);
            if (!bar || !textEl || !btn) return () => {};

            let secondsLeft = 30;
            let userPaused = false;
            try {
                if (typeof sessionStorage !== 'undefined') {
                    userPaused = sessionStorage.getItem(pauseKey) === '1';
                }
            } catch (_) {}

            const render = () => {
                if (typeof btn.setAttribute === 'function') {
                    btn.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
                }
                if (userPaused) {
                    textEl.textContent = 'Auto-refresh dijeda';
                    btn.textContent = 'Lanjutkan';
                    return;
                }
                const pauseReason = typeof getPauseReason === 'function' ? getPauseReason() : '';
                if (pauseReason) {
                    textEl.textContent = pauseReason;
                    btn.textContent = 'Jeda';
                    return;
                }
                textEl.textContent = `${idleLabel} dalam ${secondsLeft} dtk`;
                btn.textContent = 'Jeda';
            };

            const reloadClean = () => {
                if (typeof URL === 'function' && window.location && window.location.href) {
                    try {
                        const nextUrl = new URL(window.location.href);
                        nextUrl.searchParams.delete('success');
                        nextUrl.searchParams.delete('error');
                        window.location.href = nextUrl.toString();
                        return;
                    } catch (_) {}
                }
                if (window.location && typeof window.location.reload === 'function') {
                    window.location.reload();
                }
            };

            btn.addEventListener('click', () => {
                userPaused = !userPaused;
                if (!userPaused) {
                    secondsLeft = 30;
                    if (typeof onResume === 'function') onResume();
                }
                try {
                    if (typeof sessionStorage !== 'undefined') {
                        if (userPaused) sessionStorage.setItem(pauseKey, '1');
                        else sessionStorage.removeItem(pauseKey);
                    }
                } catch (_) {}
                render();
            });

            if (typeof document.addEventListener === 'function') {
                document.addEventListener('visibilitychange', () => {
                    if (!document.hidden) render();
                });
            }

            setInterval(() => {
                const pauseReason = typeof getPauseReason === 'function' ? getPauseReason() : '';
                if (Boolean(document.hidden) || userPaused || Boolean(pauseReason)) return;
                secondsLeft = Math.max(0, secondsLeft - 1);
                if (secondsLeft === 0) {
                    reloadClean();
                    return;
                }
                render();
            }, 1000);

            render();
            return render;
        };
    }

    const resolveCourierCopyText = (btn) => {
        const target = btn.dataset && btn.dataset.target ? document.getElementById(btn.dataset.target) : null;
        if (target && target.value) return target.value;
        const path = btn.dataset && btn.dataset.courierPath;
        if (!path) return '';
        try {
            return typeof URL === 'function' && window.location ? new URL(path, window.location.origin).href : path;
        } catch (_) {
            return path;
        }
    };

    const seenCopyBtns = new Set();
    const bindCopyBtn = (btn, resolveText, preserveHtml = false) => {
        if (!btn || seenCopyBtns.has(btn)) return;
        seenCopyBtns.add(btn);
        let origContent = '';
        let resetTimer = null;
        btn.addEventListener('click', async () => {
            const val = typeof resolveText === 'function'
                ? resolveText(btn)
                : ((btn.dataset && (btn.dataset[resolveText] || btn.dataset.copyText)) || '');
            if (!(await copyTextWithFallback(val))) return;
            if (!resetTimer) origContent = preserveHtml ? btn.innerHTML : btn.textContent;
            else clearTimeout(resetTimer);
            btn.textContent = 'Tersalin!';
            resetTimer = setTimeout(() => {
                if (preserveHtml) btn.innerHTML = origContent;
                else btn.textContent = origContent;
                resetTimer = null;
            }, 1600);
        });
    };

    if (typeof document.querySelectorAll === 'function') {
        document.querySelectorAll('[data-copy-text]').forEach((btn) => bindCopyBtn(btn, 'copyText'));
        document.querySelectorAll('.btn-copy-courier').forEach((btn) => bindCopyBtn(btn, resolveCourierCopyText, true));
    }
    [
        { id: 'copyOrderCodeBtn', attr: 'copyOrder' },
        { id: 'copyCourierAddressBtn', attr: 'copyAddress' },
        { id: 'copyDeliveryAddressBtn', attr: 'copyText' },
        { id: 'copyStoreAddressBtn', attr: 'copyText' },
    ].forEach(({ id, attr }) => bindCopyBtn(document.getElementById(id), attr));

    const printBtn = document.getElementById('printReceiptBtn');
    if (printBtn) {
        printBtn.addEventListener('click', () => window.print());
    }

    const reorderBtn = document.getElementById('reorderBtn');
    if (reorderBtn) {
        reorderBtn.addEventListener('click', () => {
            const storeId = parseInt(reorderBtn.dataset.storeId || '0', 10);
            if (!storeId) return;
            try {
                const incoming = JSON.parse(reorderBtn.dataset.items || '{}');
                const key = 'streetfood_cart_toko_' + storeId;
                const existing = JSON.parse(localStorage.getItem(key) || '{}');
                const merged = (existing && typeof existing === 'object' && !Array.isArray(existing)) ? { ...existing } : {};
                Object.entries(incoming).forEach(([id, item]) => {
                    const qty = parseInt(item && item.qty, 10) || 0;
                    if (qty < 1) return;
                    const prev = merged[id] && typeof merged[id] === 'object' ? (parseInt(merged[id].qty, 10) || 0) : 0;
                    const existingFoto = merged[id] && typeof merged[id] === 'object' ? String(merged[id].foto || '') : '';
                    merged[id] = {
                        nama: String(item.nama || ''),
                        harga: parseInt(item.harga, 10) || 0,
                        foto: String(item.foto || '') || existingFoto,
                        qty: Math.min(99, prev + qty),
                    };
                });
                localStorage.setItem(key, JSON.stringify(merged));
            } catch (_) {}
            window.location.href = 'page_menu.php?id_toko=' + storeId + '#cart';
        });
    }
})();
