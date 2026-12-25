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

    const readSessionPause = (pauseKey) => {
        try {
            return typeof sessionStorage !== 'undefined' && sessionStorage.getItem(pauseKey) === '1';
        } catch (_) {
            return false;
        }
    };
    const writeSessionPause = (pauseKey, paused) => {
        try {
            if (typeof sessionStorage === 'undefined') return;
            if (paused) sessionStorage.setItem(pauseKey, '1');
            else sessionStorage.removeItem(pauseKey);
        } catch (_) {}
    };

    const RECENT_ORDERS_KEY = 'streetfood_recent_orders';
    const readRecentOrders = () => {
        try {
            const parsed = JSON.parse(localStorage.getItem(RECENT_ORDERS_KEY) || '[]');
            if (!Array.isArray(parsed)) return [];
            return parsed.filter(o => o && Number.isInteger(Number(o.id)) && Number(o.id) > 0).slice(0, 8);
        } catch (_) {
            return [];
        }
    };
    const rememberRecentOrder = (entry) => {
        const orderId = Number(entry && entry.id);
        if (!entry || !Number.isInteger(orderId) || orderId <= 0) return [];
        const normalized = {
            id: orderId,
            toko: String(entry.toko || ''),
            total: Math.max(0, parseInt(entry.total, 10) || 0),
            created_at: String(entry.created_at || ''),
        };
        const next = [normalized, ...readRecentOrders().filter(o => Number(o.id) !== orderId)].slice(0, 8);
        try {
            localStorage.setItem(RECENT_ORDERS_KEY, JSON.stringify(next));
        } catch (_) {}
        return next;
    };
    const clearRecentOrders = () => {
        try {
            localStorage.removeItem(RECENT_ORDERS_KEY);
        } catch (_) {}
    };

    const FAV_STORES_KEY = 'streetfood_favorite_stores';
    const readFavoriteStores = () => {
        try {
            const parsed = JSON.parse(localStorage.getItem(FAV_STORES_KEY) || '[]');
            if (Array.isArray(parsed)) {
                return new Set(parsed.map(String).filter(id => /^[1-9]\d*$/.test(id)));
            }
        } catch (_) {}
        return new Set();
    };
    const writeFavoriteStores = (favs) => {
        try {
            const normalized = [...favs].map(String).filter(id => /^[1-9]\d*$/.test(id));
            localStorage.setItem(FAV_STORES_KEY, JSON.stringify(normalized));
        } catch (_) {}
    };

    const CUSTOMER_PROFILE_KEY = 'streetfood_customer_profile';
    const readCustomerProfile = () => {
        try {
            const parsed = JSON.parse(localStorage.getItem(CUSTOMER_PROFILE_KEY) || 'null');
            if (!parsed || typeof parsed !== 'object' || Array.isArray(parsed)) return null;
            const profile = {
                nama: typeof parsed.nama === 'string' ? parsed.nama.trim() : '',
                telepon: typeof parsed.telepon === 'string' ? parsed.telepon.trim() : '',
                alamat: typeof parsed.alamat === 'string' ? parsed.alamat.trim() : '',
            };
            return (profile.nama || profile.telepon || profile.alamat) ? profile : null;
        } catch (_) {
            return null;
        }
    };
    const writeCustomerProfile = (profile) => {
        if (!profile || typeof profile !== 'object') return null;
        const normalized = {
            nama: typeof profile.nama === 'string' ? profile.nama.trim() : '',
            telepon: typeof profile.telepon === 'string' ? profile.telepon.trim() : '',
            alamat: typeof profile.alamat === 'string' ? profile.alamat.trim() : '',
        };
        try {
            localStorage.setItem(CUSTOMER_PROFILE_KEY, JSON.stringify(normalized));
        } catch (_) {}
        return normalized;
    };
    const clearCustomerProfile = () => {
        try {
            localStorage.removeItem(CUSTOMER_PROFILE_KEY);
        } catch (_) {}
    };

    const CART_KEY_PREFIX = 'streetfood_cart_toko_';
    const normalizeStoreId = (storeId) => {
        const key = String(storeId || '').trim();
        return /^[1-9]\d*$/.test(key) ? key : '';
    };
    const normalizeStoreCart = (rawCart) => {
        const next = {};
        if (!rawCart || typeof rawCart !== 'object' || Array.isArray(rawCart)) return next;
        Object.entries(rawCart).forEach(([id, item]) => {
            if (!/^[1-9]\d*$/.test(id) || !item || typeof item !== 'object') return;
            const qty = parseInt(item.qty, 10);
            const harga = item.harga == null || item.harga === '' ? 0 : parseInt(item.harga, 10);
            if (!Number.isFinite(qty) || qty < 1 || !Number.isFinite(harga) || harga < 0) return;
            next[id] = {
                nama: String(item.nama || ''),
                harga,
                foto: String(item.foto || ''),
                qty: Math.min(99, qty),
            };
        });
        return next;
    };
    const readStoreCart = (storeId) => {
        const sid = normalizeStoreId(storeId);
        if (!sid) return {};
        try {
            return normalizeStoreCart(JSON.parse(localStorage.getItem(CART_KEY_PREFIX + sid) || '{}'));
        } catch (_) {
            return {};
        }
    };
    const writeStoreCart = (storeId, cart) => {
        const sid = normalizeStoreId(storeId);
        if (!sid) return {};
        const normalized = normalizeStoreCart(cart);
        try {
            localStorage.setItem(CART_KEY_PREFIX + sid, JSON.stringify(normalized));
        } catch (_) {}
        return normalized;
    };
    const clearStoreCart = (storeId) => {
        const sid = normalizeStoreId(storeId);
        if (!sid) return;
        try {
            localStorage.removeItem(CART_KEY_PREFIX + sid);
        } catch (_) {}
    };

    if (typeof window !== 'undefined') {
        window.streetfoodCopyText = copyTextWithFallback;
        window.streetfoodReadRecentOrders = readRecentOrders;
        window.streetfoodRememberRecentOrder = rememberRecentOrder;
        window.streetfoodClearRecentOrders = clearRecentOrders;
        window.streetfoodFavoriteStoresKey = FAV_STORES_KEY;
        window.streetfoodReadFavoriteStores = readFavoriteStores;
        window.streetfoodWriteFavoriteStores = writeFavoriteStores;
        window.streetfoodReadCustomerProfile = readCustomerProfile;
        window.streetfoodWriteCustomerProfile = writeCustomerProfile;
        window.streetfoodClearCustomerProfile = clearCustomerProfile;
        window.streetfoodCartKeyPrefix = CART_KEY_PREFIX;
        window.streetfoodReadStoreCart = readStoreCart;
        window.streetfoodWriteStoreCart = writeStoreCart;
        window.streetfoodClearStoreCart = clearStoreCart;
        window.streetfoodSyncNonBlankValidity = (input, message) => {
            if (!input || typeof input.setCustomValidity !== 'function') return true;
            const raw = input.value || '';
            const invalid = raw !== '' && raw.trim() === '';
            input.setCustomValidity(invalid ? message : '');
            return !invalid;
        };
        window.streetfoodSyncPhoneDigitsValidity = (input, minDigits = 6, onValid = null) => {
            if (!input || typeof input.setCustomValidity !== 'function') return true;
            const raw = (input.value || '').trim();
            const digits = raw.replace(/\D/g, '');
            const invalid = raw !== '' && digits.length < minDigits;
            input.setCustomValidity(invalid ? `Nomor telepon minimal ${minDigits} digit angka.` : '');
            if (digits.length >= minDigits && typeof onValid === 'function') onValid();
            return !invalid;
        };
        window.streetfoodBindSubmitGuard = (form, btn, {
            pendingText = 'Memproses...',
            restoreHtml = false,
            beforeSubmit = null,
            onSubmit = null,
            onPageshow = null,
        } = {}) => {
            if (!form || !btn) return;
            const defaultContent = restoreHtml ? btn.innerHTML : btn.textContent;
            form.addEventListener('submit', (e) => {
                if (btn.disabled) {
                    e.preventDefault();
                    return;
                }
                if (typeof beforeSubmit === 'function' && beforeSubmit(e) === false) {
                    e.preventDefault();
                    return;
                }
                if (typeof onSubmit === 'function') onSubmit(e);
                btn.disabled = true;
                btn.textContent = pendingText;
            });
            if (typeof window.addEventListener === 'function') {
                window.addEventListener('pageshow', () => {
                    btn.disabled = false;
                    if (restoreHtml) btn.innerHTML = defaultContent;
                    else btn.textContent = defaultContent;
                    if (typeof onPageshow === 'function') onPageshow();
                });
            }
        };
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
            let userPaused = readSessionPause(pauseKey);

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
                writeSessionPause(pauseKey, userPaused);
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

        window.streetfoodBindPublicAutoRefresh = ({
            barId,
            textId,
            btnId,
            pauseKey,
            getTargetUrl,
            getPauseReason,
            onResume,
        }) => {
            const autoBar = document.getElementById(barId);
            const autoText = document.getElementById(textId);
            const autoBtn = document.getElementById(btnId);
            if (!autoBar || !autoText || !autoBtn) return () => {};

            let userPaused = readSessionPause(pauseKey);
            let refreshTimer = null;

            const syncRefresh = () => {
                clearTimeout(refreshTimer);
                autoBtn.textContent = userPaused ? 'Lanjutkan' : 'Jeda';
                if (typeof autoBtn.setAttribute === 'function') {
                    autoBtn.setAttribute('aria-pressed', userPaused ? 'true' : 'false');
                }
                if (userPaused) {
                    autoText.textContent = 'Pembaruan otomatis dijeda';
                    return;
                }
                const reason = typeof getPauseReason === 'function' ? getPauseReason() : '';
                if (reason) {
                    autoText.textContent = reason;
                    return;
                }
                autoText.textContent = 'Memperbarui status otomatis dalam 30 dtk';
                if (Boolean(document.hidden)) return;
                const targetUrl = typeof getTargetUrl === 'function' ? getTargetUrl(autoBar) : '';
                if (targetUrl) {
                    refreshTimer = setTimeout(() => {
                        if (Boolean(document.hidden)) return;
                        window.location.href = targetUrl;
                    }, 30000);
                }
            };

            autoBtn.addEventListener('click', () => {
                userPaused = !userPaused;
                if (!userPaused && typeof onResume === 'function') onResume();
                writeSessionPause(pauseKey, userPaused);
                syncRefresh();
            });
            if (typeof document.addEventListener === 'function') {
                document.addEventListener('visibilitychange', syncRefresh);
            }
            syncRefresh();
            return syncRefresh;
        };

        window.streetfoodBindStorefrontShortcuts = ({ dialogId, onEscape, searchInputId }) => {
            if (typeof document.addEventListener !== 'function') return;
            document.addEventListener('keydown', (e) => {
                const dialog = document.getElementById(dialogId);
                const isDialogOpen = Boolean(dialog && dialog.classList.contains('show'));
                if (e.key === 'Escape' && isDialogOpen && typeof onEscape === 'function') onEscape();
                if (e.key === 'Tab' && isDialogOpen && typeof dialog.querySelectorAll === 'function') {
                    const focusable = [...dialog.querySelectorAll('button:not([disabled]), input:not([disabled]), select:not([disabled]), textarea:not([disabled]), a[href], [tabindex]:not([tabindex="-1"])')]
                        .filter(el => !el.hidden);
                    if (focusable.length) {
                        const first = focusable[0];
                        const last = focusable[focusable.length - 1];
                        if (e.shiftKey && document.activeElement === first) {
                            e.preventDefault();
                            if (typeof last.focus === 'function') last.focus();
                        } else if (!e.shiftKey && document.activeElement === last) {
                            e.preventDefault();
                            if (typeof first.focus === 'function') first.focus();
                        }
                    }
                }
                if (e.key === '/' && !e.ctrlKey && !e.metaKey && !e.altKey) {
                    if (isDialogOpen) return;
                    const tag = e.target && e.target.tagName;
                    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || (e.target && e.target.isContentEditable)) return;
                    const searchEl = document.getElementById(searchInputId);
                    if (searchEl && typeof searchEl.focus === 'function') {
                        e.preventDefault();
                        searchEl.focus();
                    }
                }
            });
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
                const merged = { ...readStoreCart(storeId) };
                Object.entries(incoming).forEach(([id, item]) => {
                    if (!/^[1-9]\d*$/.test(id) || !item || typeof item !== 'object') return;
                    const qty = parseInt(item.qty, 10) || 0;
                    if (qty < 1) return;
                    const prev = merged[id] ? (parseInt(merged[id].qty, 10) || 0) : 0;
                    const existingFoto = merged[id] ? String(merged[id].foto || '') : '';
                    merged[id] = {
                        nama: String(item.nama || ''),
                        harga: Math.max(0, parseInt(item.harga, 10) || 0),
                        foto: String(item.foto || '') || existingFoto,
                        qty: Math.min(99, prev + qty),
                    };
                });
                writeStoreCart(storeId, merged);
            } catch (_) {}
            window.location.href = 'page_menu.php?id_toko=' + storeId + '#cart';
        });
    }
})();
