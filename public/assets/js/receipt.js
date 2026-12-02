(() => {
    if (typeof document === 'undefined') return;

    const copyBtn = document.getElementById('copyOrderCodeBtn');
    if (copyBtn) {
        copyBtn.addEventListener('click', async () => {
            const val = copyBtn.dataset.copyOrder || '';
            try {
                await navigator.clipboard.writeText(val);
            } catch (_) {}
            const prev = copyBtn.textContent;
            copyBtn.textContent = 'Tersalin!';
            setTimeout(() => { copyBtn.textContent = prev; }, 1600);
        });
    }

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
                    merged[id] = {
                        nama: String(item.nama || ''),
                        harga: parseInt(item.harga, 10) || 0,
                        foto: String(item.foto || ''),
                        qty: Math.min(99, prev + qty),
                    };
                });
                localStorage.setItem(key, JSON.stringify(merged));
            } catch (_) {}
            window.location.href = 'page_menu.php?id_toko=' + storeId + '#cart';
        });
    }
})();
