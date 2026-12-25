import assert from 'node:assert/strict';
import fs from 'node:fs';
import path from 'node:path';
import vm from 'node:vm';

const rootDir = path.resolve(import.meta.dirname, '..');

function extractScripts(relPath) {
    const html = fs.readFileSync(path.join(rootDir, relPath), 'utf8');
    const scripts = [];
    const re = /<script\b(?:<\?[\s\S]*?\?>|[^>])*>([\s\S]*?)<\/script>/gi;
    let m;
    while ((m = re.exec(html)) !== null) {
        if (m[1].trim() !== '') {
            scripts.push(m[1]);
        }
    }
    return scripts;
}

function makeClassList(initial = []) {
    const set = new Set(initial);
    return {
        add: (...cls) => cls.forEach(c => set.add(c)),
        remove: (...cls) => cls.forEach(c => set.delete(c)),
        toggle: (c, force) => {
            if (force === undefined) {
                if (set.has(c)) { set.delete(c); return false; }
                set.add(c); return true;
            }
            if (force) set.add(c); else set.delete(c);
            return Boolean(force);
        },
        contains: c => set.has(c),
    };
}

function makeElement(opts = {}) {
    const listeners = {};
    const children = [];
    const attributes = {};
    const el = {
        id: opts.id || '',
        value: opts.value ?? '',
        checked: Boolean(opts.checked),
        indeterminate: false,
        disabled: Boolean(opts.disabled),
        hidden: Boolean(opts.hidden),
        textContent: opts.textContent || '',
        innerHTML: opts.innerHTML || '',
        dataset: { ...(opts.dataset || {}) },
        style: {},
        options: opts.options || [],
        children,
        classList: makeClassList(opts.classes || []),
        parentElement: opts.parentElement || null,
        setAttribute(k, v) { attributes[k] = String(v); },
        getAttribute(k) { return attributes[k] ?? null; },
        removeAttribute(k) { delete attributes[k]; },
        appendChild(child) {
            const idx = children.indexOf(child);
            if (idx !== -1) children.splice(idx, 1);
            children.push(child);
            return child;
        },
        querySelector(sel) {
            if (sel.startsWith('.')) {
                const cls = sel.slice(1);
                return children.find(c => c.classList.contains(cls)) || null;
            }
            return null;
        },
        addEventListener(type, fn) {
            (listeners[type] ||= []).push(fn);
        },
        dispatchEvent(type, extra = {}) {
            for (const fn of listeners[type] || []) {
                fn.call(el, { target: el, ...extra });
            }
        },
        scrollIntoView() {},
        focus() {},
        select() {},
    };
    return el;
}

function makeStorage(seed = {}) {
    const map = new Map(Object.entries(seed));
    return {
        getItem: k => (map.has(k) ? map.get(k) : null),
        setItem: (k, v) => map.set(k, String(v)),
        removeItem: k => map.delete(k),
    };
}

// 1. Compile check all inline scripts across public and admin views
for (const rel of [
    'public/page_menu.php',
    'public/checkout.php',
    'public/index.php',
    'public/order_success.php',
    'public/cek_pesanan.php',
    'public/kurir.php',
    'admin/dashboard.php',
    'admin/menu/menu.php',
    'admin/pesanan/pesanan.php',
    'admin/auth/login.php',
    'admin/auth/ubah_password.php',
    'admin/auth/users.php',
    'app/views/layout/footer.php',
    'app/views/layout/media.php',
]) {
    const blocks = extractScripts(rel);
    assert.ok(blocks.length > 0, `expected inline script in ${rel}`);
    for (const block of blocks) {
        const sanitized = block
            .replace(/<\?=\s*\$closed_reason === null \? 'true' : 'false'\s*\?>/g, 'true')
            .replace(/<\?=[\s\S]*?\?>/g, '""');
        new vm.Script(sanitized, { filename: rel });
    }
}

// 2. page_menu.php: reconcileCartWithLiveMenu, cart actions, and menu filtering/sorting
{
    const raw = extractScripts('public/page_menu.php')[0]
        .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
        .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
        .replace(/search: [^\n]*/, 'search: "",')
        .replace(/rasa: [^\n]*/, 'rasa: "",')
        .replace(/kat: [^\n]*/, 'kat: 0,')
        .replace(/terlaris: [^\n]*/, 'terlaris: false,')
        .replace(/tersedia: [^\n]*/, 'tersedia: false,')
        .replace(/sort: [^\n]*/, 'sort: "",');

    const item1 = makeElement({
        classes: ['menu-item'],
        dataset: { id: '10', nama: 'Mie Yamin Baru', title: 'mie yamin baru', search: 'mie yamin baru', rasa: 'manis', katId: '1', harga: '22000', foto: 'a.jpg', available: '1', terlaris: '1', sold: '12', order: '0' },
    });
    const item2 = makeElement({
        classes: ['menu-item'],
        dataset: { id: '11', nama: 'Baso Kuah', title: 'baso kuah', search: 'baso kuah', rasa: 'asin,berkuah', katId: '1', harga: '18000', foto: 'b.jpg', available: '1', terlaris: '1', sold: '25', order: '1' },
    });
    const item3 = makeElement({
        classes: ['menu-item'],
        dataset: { id: '12', nama: 'Es Habis', title: 'es habis', search: 'es habis', rasa: 'manis', katId: '3', harga: '8000', foto: '', available: '0', terlaris: '0', sold: '0', order: '2' },
    });

    const katNavAllBadge = makeElement({ classes: ['kat-cart-badge'], hidden: true, textContent: '0' });
    const katNavAllBtn = makeElement({ classes: ['kat-nav-item', 'active'], dataset: { kat: '0' } });
    katNavAllBtn.appendChild(katNavAllBadge);
    const katNav1Badge = makeElement({ classes: ['kat-cart-badge'], hidden: true, textContent: '0' });
    const katNav1Btn = makeElement({ classes: ['kat-nav-item'], dataset: { kat: '1' } });
    katNav1Btn.appendChild(katNav1Badge);
    const katNav3Badge = makeElement({ classes: ['kat-cart-badge'], hidden: true, textContent: '0' });
    const katNav3Btn = makeElement({ classes: ['kat-nav-item'], dataset: { kat: '3' } });
    katNav3Btn.appendChild(katNav3Badge);
    const katNavButtons = [katNavAllBtn, katNav1Btn, katNav3Btn];

    const katList1 = makeElement({ id: 'kat-list-1' });
    const katList3 = makeElement({ id: 'kat-list-3' });
    const katSec1 = makeElement({ id: 'kat-1', classes: ['kategori-section'], dataset: { katId: '1' } });
    katSec1.appendChild(makeElement({ classes: ['kat-count'] }));
    const katSec3 = makeElement({ id: 'kat-3', classes: ['kategori-section'], dataset: { katId: '3' } });
    katSec3.appendChild(makeElement({ classes: ['kat-count'] }));

    const reviewCards = [
        makeElement({ classes: ['review-card'], dataset: { rating: '5', order: '0' } }),
        makeElement({ classes: ['review-card'], dataset: { rating: '2', order: '1' } }),
        makeElement({ classes: ['review-card'], dataset: { rating: '4', order: '2' } }),
        makeElement({ classes: ['review-card'], dataset: { rating: '5', order: '3' } }),
        makeElement({ classes: ['review-card'], dataset: { rating: '1', order: '4' } }),
        makeElement({ classes: ['review-card', 'is-hidden-review'], dataset: { rating: '3', order: '5' } }),
    ];
    const reviewsList = makeElement({ id: 'reviewsList' });
    reviewCards.forEach(c => reviewsList.appendChild(c));

    const ids = {
        cartCount: makeElement({ id: 'cartCount' }),
        cartItems: makeElement({ id: 'cartItems' }),
        cartTotal: makeElement({ id: 'cartTotal' }),
        cartTotalDrawer: makeElement({ id: 'cartTotalDrawer' }),
        cartClearBtn: makeElement({ id: 'cartClearBtn' }),
        checkoutButton: makeElement({ id: 'checkoutButton' }),
        cartFloat: makeElement({ id: 'cartFloat' }),
        cartItemsList: makeElement({ id: 'cartItemsList' }),
        cartSyncNotice: makeElement({ id: 'cartSyncNotice', hidden: true }),
        'qty-10': makeElement({ id: 'qty-10' }),
        'qty-11': makeElement({ id: 'qty-11' }),
        'qty-12': makeElement({ id: 'qty-12' }),
        menuFlatList: makeElement({ id: 'menuFlatList', hidden: true }),
        menuGroupedList: makeElement({ id: 'menuGroupedList', hidden: false }),
        emptyMenu: makeElement({ id: 'emptyMenu', hidden: true }),
        visibleMenuCount: makeElement({ id: 'visibleMenuCount' }),
        katNav: makeElement({ id: 'katNav' }),
        searchMenuInput: makeElement({ id: 'searchMenuInput' }),
        searchMenuClear: makeElement({ id: 'searchMenuClear' }),
        btnMenuQuickReset: makeElement({ id: 'btnMenuQuickReset', hidden: true }),
        menuSortSelect: makeElement({ id: 'menuSortSelect' }),
        chipTerlaris: makeElement({ id: 'chipTerlaris' }),
        chipTersedia: makeElement({ id: 'chipTersedia' }),
        storeFavBtn: makeElement({ id: 'storeFavBtn' }),
        nama_pengulas: makeElement({ id: 'nama_pengulas', value: '' }),
        reviewsList,
        reviewRatingFilter: makeElement({ id: 'reviewRatingFilter', value: '0' }),
        reviewSortSelect: makeElement({ id: 'reviewSortSelect', value: 'newest' }),
        btnReviewQuickReset: makeElement({ id: 'btnReviewQuickReset', hidden: true }),
        emptyFilteredReviews: makeElement({ id: 'emptyFilteredReviews', hidden: true }),
        toggleReviewsBtn: makeElement({ id: 'toggleReviewsBtn', textContent: 'Lihat 1 ulasan lainnya' }),
        reviewForm: makeElement({ id: 'reviewForm' }),
        reviewSubmitBtn: makeElement({ id: 'reviewSubmitBtn', textContent: 'Kirim Ulasan' }),
        'kat-list-1': katList1,
        'kat-list-3': katList3,
        'kat-1': katSec1,
        'kat-3': katSec3,
    };

    const storage = makeStorage({
        streetfood_cart_toko_2: JSON.stringify({
            '10': { nama: 'Mie Yamin Lama', harga: 20000, foto: 'a.jpg', qty: 2 },
            '12': { nama: 'Es Habis', harga: 8000, foto: '', qty: 1 },
        }),
        streetfood_customer_profile: JSON.stringify({ nama: 'Siti Pelanggan' }),
    });

    const starDistBtn5 = makeElement({ classes: ['review-dist-item'], dataset: { starFilter: '5' } });
    const starDistBtn2 = makeElement({ classes: ['review-dist-item'], dataset: { starFilter: '2' } });
    const docListeners = {};
    const winListeners = {};
    const replacedUrls = [];
    const ctx = {
        localStorage: storage,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        window: {
            location: { pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' },
            history: {
                replaceState(_state, _title, url) {
                    replacedUrls.push(url);
                    if (typeof url === 'string' && !url.includes('#')) {
                        ctx.window.location.hash = '';
                    }
                },
            },
            addEventListener: (t, fn) => (winListeners[t] ||= []).push(fn),
        },
        document: {
            getElementById: id => ids[id] || null,
            querySelector(sel) {
                const m = sel.match(/^\.menu-item\[data-id="(\d+)"\]$/);
                if (m) return [item1, item2, item3].find(i => i.dataset.id === m[1]) || null;
                return null;
            },
            querySelectorAll(sel) {
                if (sel === '.menu-item') return [item1, item2, item3];
                if (sel === '.kategori-section') return [katSec1, katSec3];
                if (sel === '#reviewsList .review-card') return reviewCards;
                if (sel === '.kat-nav-item') return katNavButtons;
                if (sel === '.rasa-chip' || sel === '.rasa-chip[data-rasa]') return [];
                if (sel === '.review-dist-item[data-star-filter]') return [starDistBtn5, starDistBtn2];
                if (sel === '.star-picker input[name="rating"]') return [];
                return [];
            },
            addEventListener: (t, fn) => (docListeners[t] ||= []).push(fn),
        },
    };

    vm.runInNewContext(
        fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8') + '\n' + raw,
        ctx
    );

    // reconcileCartWithLiveMenu dropped sold-out #12 and updated #10 price 20000 -> 22000
    assert.equal(ids.cartSyncNotice.hidden, false);
    assert.match(ids.cartSyncNotice.textContent, /1 menu diperbarui/);
    assert.match(ids.cartSyncNotice.textContent, /1 menu sudah tidak tersedia/);
    const syncedCart = JSON.parse(storage.getItem('streetfood_cart_toko_2'));
    assert.equal(syncedCart['12'], undefined);
    assert.equal(syncedCart['10'].harga, 22000);
    assert.equal(ids.cartCount.textContent, 2);
    assert.match(ids.checkoutButton.innerHTML, /Checkout · Rp\s*44\.000/);
    assert.equal(item1.classList.contains('in-cart'), true);
    assert.equal(item2.classList.contains('in-cart'), false);
    assert.equal(katNavAllBadge.hidden, false);
    assert.equal(katNavAllBadge.textContent, '2');
    assert.equal(katNav1Badge.hidden, false);
    assert.equal(katNav1Badge.textContent, '2');
    assert.equal(katNav3Badge.hidden, true);

    // Adding sold-out item #12 is ignored; adding #11 updates cart count, in-cart class, & category badge
    ctx.addToCart(12);
    assert.equal(ids.cartCount.textContent, 2);
    ctx.addToCart(11);
    assert.equal(ids.cartCount.textContent, 3);
    assert.equal(item2.classList.contains('in-cart'), true);
    assert.equal(katNav1Badge.textContent, '3');

    ctx.changeQty(10, -2);
    assert.equal(item1.classList.contains('in-cart'), false);
    assert.equal(katNav1Badge.textContent, '1');

    // Decrementing last item to 0 hides stale sync notice and strips #cart hash; fresh add clears stale notice
    ctx.window.location.hash = '#cart';
    ctx.changeQty(11, -1);
    assert.equal(ids.cartSyncNotice.hidden, true);
    assert.equal(ctx.window.location.hash, '');
    ids.cartSyncNotice.hidden = false;
    ctx.addToCart(11);
    assert.equal(ids.cartSyncNotice.hidden, true);

    ctx.clearCart();
    assert.equal(ids.checkoutButton.disabled, true);
    assert.match(ids.checkoutButton.innerHTML, /Checkout$/);
    assert.equal(item2.classList.contains('in-cart'), false);
    assert.equal(katNavAllBadge.hidden, true);
    assert.equal(katNav1Badge.hidden, true);

    // Closing or clearing cart strips stale #cart hash and syncMenuUrl does not re-append it
    ctx.window.location.hash = '#cart';
    ctx.closeCart();
    assert.equal(ctx.window.location.hash, '');
    assert.equal(replacedUrls[replacedUrls.length - 1], '/public/page_menu.php?id_toko=2');
    ctx.window.location.hash = '#cart';
    ctx.applyMenuFilters(true);
    assert.equal(replacedUrls[replacedUrls.length - 1].includes('#cart'), false);
    ctx.clearCart();
    assert.equal(ctx.window.location.hash, '');

    // Cross-tab storage sync & same-tab pageshow (bfcache) sync on page_menu.php
    assert.equal((winListeners.storage || []).length, 1);
    assert.equal((winListeners.pageshow || []).length, 2);
    storage.setItem('streetfood_cart_toko_2', JSON.stringify({
        11: { nama: 'Baso', harga: 15000, qty: 2 },
    }));
    winListeners.storage[0]({ key: 'unrelated_key' });
    assert.equal(ids.cartCount.textContent, 0);
    winListeners.storage[0]({ key: 'streetfood_cart_toko_2' });
    assert.equal(ids.cartCount.textContent, 2);
    assert.equal(item2.classList.contains('in-cart'), true);
    assert.match(ids.checkoutButton.innerHTML, /Checkout · Rp\s*36\.000/);
    storage.removeItem('streetfood_cart_toko_2');
    winListeners.pageshow.forEach(fn => fn());
    assert.equal(ids.cartCount.textContent, 0);
    assert.equal(item2.classList.contains('in-cart'), false);

    const pageMenuHtml = fs.readFileSync(path.join(rootDir, 'public/page_menu.php'), 'utf8');
    assert.match(pageMenuHtml, /id="cartFloat"[\s\S]*event\.preventDefault\(\);openCart\(\)/);
    const formCss = fs.readFileSync(path.join(rootDir, 'public/assets/css/form.css'), 'utf8');
    assert.doesNotMatch(formCss, /(^|\n)\s*\.sidebar\b/);
    assert.match(formCss, /\.admin-nav \.nav-link\s*\{[\s\S]*display:\s*inline-flex[\s\S]*border:\s*1px solid transparent/);

    assert.equal(ids.nama_pengulas.value, 'Siti Pelanggan');
    assert.equal(ids.btnMenuQuickReset.hidden, true);

    // Filtering by rasa + sorting switches to flatList in ascending price order, then reset restores grouped
    ctx.selectRasa('berkuah');
    assert.equal(ids.btnMenuQuickReset.hidden, false);
    assert.equal(ids.visibleMenuCount.textContent, '1');
    assert.equal(item1.hidden, true);
    assert.equal(item2.hidden, false);

    ctx.selectRasa('');
    ctx.selectSort('harga_asc');
    assert.equal(ids.katNav.hidden, false);
    assert.equal(ids.menuGroupedList.hidden, true);
    assert.equal(ids.menuFlatList.hidden, false);
    assert.deepEqual(ids.menuFlatList.children.map(c => c.dataset.id), ['12', '11', '10']);

    ctx.selectSort('terlaris');
    assert.deepEqual(ids.menuFlatList.children.map(c => c.dataset.id), ['11', '10', '12']);

    ctx.toggleTerlaris();
    assert.equal(ids.chipTerlaris.classList.contains('active'), true);
    assert.equal(ids.visibleMenuCount.textContent, '2');
    assert.equal(item3.hidden, true);

    ctx.toggleTerlaris();
    ctx.toggleTersedia();
    assert.equal(ids.chipTersedia.classList.contains('active'), true);
    assert.equal(ids.visibleMenuCount.textContent, '2');
    assert.equal(item3.hidden, true);

    ctx.toggleStoreFavorite();
    assert.equal(ids.storeFavBtn.classList.contains('active'), true);
    assert.deepEqual(JSON.parse(storage.getItem('streetfood_favorite_stores')), ['2']);

    ctx.resetMenuFilters();
    assert.equal(ids.btnMenuQuickReset.hidden, true);
    assert.equal(ids.chipTerlaris.classList.contains('active'), false);
    assert.equal(ids.chipTersedia.classList.contains('active'), false);
    assert.equal(ids.menuGroupedList.hidden, false);
    assert.equal(ids.menuFlatList.hidden, true);
    assert.equal(ids.visibleMenuCount.textContent, '3');

    // Review filter, sort, expand, and submit pageshow restore
    assert.equal(ids.btnReviewQuickReset.hidden, true);
    ids.reviewSortSelect.value = 'rating_asc';
    ctx.applyReviewFilterAndSort();
    assert.equal(ids.btnReviewQuickReset.hidden, false);
    assert.deepEqual(reviewsList.children.map(c => c.dataset.order), ['4', '1', '5', '2', '0', '3']);
    assert.equal(reviewCards[3].classList.contains('is-hidden-review'), true);

    ctx.toggleMoreReviews();
    assert.equal(reviewCards[3].classList.contains('is-hidden-review'), false);
    assert.equal(ids.toggleReviewsBtn.textContent, 'Sembunyikan ulasan');

    ids.reviewRatingFilter.value = '5';
    ctx.applyReviewFilterAndSort();
    assert.equal(ids.toggleReviewsBtn.hidden, true);
    assert.equal(ids.emptyFilteredReviews.hidden, true);
    assert.equal(reviewCards[1].hidden, true);
    assert.equal(reviewCards[0].hidden, false);
    assert.equal(starDistBtn5.classList.contains('active'), true);
    assert.equal(starDistBtn5.getAttribute('aria-pressed'), 'true');
    assert.equal(starDistBtn2.classList.contains('active'), false);

    ctx.filterReviewsByStar(5);
    assert.equal(ids.reviewRatingFilter.value, '0');
    assert.equal(starDistBtn5.classList.contains('active'), false);
    assert.equal(starDistBtn5.getAttribute('aria-pressed'), 'false');

    ctx.filterReviewsByStar(2);
    assert.equal(ids.reviewRatingFilter.value, '2');
    assert.equal(starDistBtn2.classList.contains('active'), true);
    assert.equal(reviewCards[0].hidden, true);
    assert.equal(reviewCards[1].hidden, false);

    ctx.resetReviewFilters();
    assert.equal(ids.btnReviewQuickReset.hidden, true);
    assert.equal(ids.reviewRatingFilter.value, '0');
    assert.equal(ids.reviewSortSelect.value, 'newest');
    assert.equal(ids.toggleReviewsBtn.dataset.expanded, '0');
    assert.equal(reviewCards[5].classList.contains('is-hidden-review'), true);
    assert.equal(starDistBtn2.classList.contains('active'), false);
    assert.equal(reviewCards[0].hidden, false);
    assert.equal(reviewCards[1].hidden, false);

    ids.reviewRatingFilter.value = 'low';
    ctx.applyReviewFilterAndSort();
    assert.equal(reviewCards[0].hidden, true);
    assert.equal(reviewCards[1].hidden, false);
    assert.equal(reviewCards[4].hidden, false);

    ids.reviewRatingFilter.value = 'high';
    ctx.applyReviewFilterAndSort();
    assert.equal(reviewCards[0].hidden, false);
    assert.equal(reviewCards[1].hidden, true);
    assert.equal(reviewCards[2].hidden, false);

    ids.reviewForm.dispatchEvent('submit', { preventDefault() {} });
    assert.equal(ids.reviewSubmitBtn.disabled, true);
    ids.reviewRatingFilter.value = '5';
    (winListeners.pageshow || []).forEach(fn => fn());
    assert.equal(ids.reviewSubmitBtn.disabled, false);
    assert.equal(ids.reviewSubmitBtn.textContent, 'Kirim Ulasan');
    assert.equal(reviewCards[1].hidden, true);
    assert.equal(starDistBtn5.classList.contains('active'), true);
    assert.equal(ids.btnReviewQuickReset.hidden, false);
}

// 3. checkout.php: delivery address visibility/disabled toggle, profile autofill, double-submit guard, + pageshow sync
{
    const mitraSelect = makeElement({ id: 'id_mitra', value: '' });
    const addressGroup = makeElement({ id: 'deliveryAddressGroup', hidden: true });
    const addressInput = makeElement({ id: 'alamat_pengiriman', value: '' });
    const namaInput = makeElement({ id: 'nama', value: '' });
    const telInput = makeElement({ id: 'telepon', value: '' });
    let telValidity = '';
    let reportValidityCalls = 0;
    telInput.setCustomValidity = (msg) => { telValidity = String(msg || ''); };
    const rememberBox = makeElement({ id: 'rememberCustomerProfile', checked: false });
    const checkoutForm = makeElement({ id: 'checkoutForm' });
    checkoutForm.reportValidity = () => { reportValidityCalls += 1; return telValidity === ''; };
    const checkoutSubmitBtn = makeElement({ id: 'checkoutSubmitBtn', textContent: 'Buat Pesanan', disabled: false });
    const storage = makeStorage({
        streetfood_customer_profile: JSON.stringify({
            nama: 'Rani',
            telepon: '081299988877',
            alamat: 'Jl. Gegerkalong Girang 10',
        }),
    });
    const winListeners = {};
    const ctx = {
        localStorage: storage,
        window: {
            addEventListener: (t, fn) => (winListeners[t] ||= []).push(fn),
        },
        document: {
            getElementById: id => ({
                id_mitra: mitraSelect,
                deliveryAddressGroup: addressGroup,
                alamat_pengiriman: addressInput,
                nama: namaInput,
                telepon: telInput,
                rememberCustomerProfile: rememberBox,
                checkoutForm,
                checkoutSubmitBtn,
            }[id] || null),
        },
    };

    vm.runInNewContext(
        fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8') + '\n' + extractScripts('public/checkout.php')[0],
        ctx
    );
    assert.equal(namaInput.value, 'Rani');
    assert.equal(telInput.value, '081299988877');
    assert.equal(addressInput.value, 'Jl. Gegerkalong Girang 10');
    assert.equal(rememberBox.checked, true);
    assert.equal(addressGroup.hidden, true);
    assert.equal(addressInput.disabled, true);

    mitraSelect.value = '2';
    mitraSelect.dispatchEvent('change');
    assert.equal(addressGroup.hidden, false);
    assert.equal(addressInput.disabled, false);

    namaInput.value = 'Rani Baru';
    telInput.value = '------';
    telInput.dispatchEvent('input');
    assert.notEqual(telValidity, '');
    let invalidPhonePrevented = false;
    checkoutForm.dispatchEvent('submit', { preventDefault() { invalidPhonePrevented = true; } });
    assert.equal(invalidPhonePrevented, true);
    assert.equal(reportValidityCalls, 1);
    assert.equal(checkoutSubmitBtn.disabled, false);

    telInput.value = '081299988877';
    telInput.dispatchEvent('input');
    assert.equal(telValidity, '');

    let prevented = false;
    checkoutForm.dispatchEvent('submit', { preventDefault() { prevented = true; } });
    assert.equal(prevented, false);
    assert.equal(checkoutSubmitBtn.disabled, true);
    assert.equal(checkoutSubmitBtn.textContent, 'Memproses...');
    assert.equal(JSON.parse(storage.getItem('streetfood_customer_profile')).nama, 'Rani Baru');

    rememberBox.checked = false;
    rememberBox.dispatchEvent('change');
    assert.equal(storage.getItem('streetfood_customer_profile'), null);

    checkoutForm.dispatchEvent('submit', { preventDefault() { prevented = true; } });
    assert.equal(prevented, true);

    mitraSelect.value = '';
    (winListeners.pageshow || []).forEach(fn => fn());
    assert.equal(addressGroup.hidden, true);
    assert.equal(addressInput.disabled, true);
    assert.equal(checkoutSubmitBtn.disabled, false);
    assert.equal(checkoutSubmitBtn.textContent, 'Buat Pesanan');
}

// 4. admin/menu/menu.php: bulk checkbox select-all, indeterminate, count, and buttons
{
    const selectAll = makeElement({ id: 'selectAllMenus' });
    const box1 = makeElement({ classes: ['menu-bulk-checkbox'], dataset: { available: '0' } });
    const box2 = makeElement({ classes: ['menu-bulk-checkbox'], dataset: { available: '1' } });
    const countEl = makeElement({ id: 'bulkSelectedCount' });
    const btn1 = makeElement({ value: '1', disabled: true });
    const btn2 = makeElement({ value: '0', disabled: true });

    const ctx = {
        document: {
            getElementById: id => ({ selectAllMenus: selectAll, bulkSelectedCount: countEl }[id] || null),
            querySelectorAll(sel) {
                if (sel === '.menu-bulk-checkbox') return [box1, box2];
                if (sel === '[data-bulk-btn]') return [btn1, btn2];
                return [];
            },
        },
    };

    vm.runInNewContext(extractScripts('admin/menu/menu.php')[0], ctx);
    assert.equal(countEl.textContent, '0 menu dipilih');
    assert.equal(btn1.disabled, true);

    box1.checked = true;
    box1.dispatchEvent('change');
    assert.equal(countEl.textContent, '1 menu dipilih');
    assert.equal(selectAll.indeterminate, true);
    assert.equal(selectAll.checked, false);
    assert.equal(btn1.disabled, false);
    assert.equal(btn2.disabled, true);

    selectAll.checked = true;
    selectAll.dispatchEvent('change');
    assert.equal(box2.checked, true);
    assert.equal(countEl.textContent, '2 menu dipilih');
    assert.equal(selectAll.indeterminate, false);
    assert.equal(btn1.disabled, false);
    assert.equal(btn2.disabled, false);

    selectAll.checked = false;
    selectAll.dispatchEvent('change');
    assert.equal(box1.checked, false);
    assert.equal(box2.checked, false);
    assert.equal(btn2.disabled, true);
}

// 5. public/index.php: isTokoOpen, store favorites, favorite filter chip, and sort options
{
    const indexScript = extractScripts('public/index.php')[0];
    const card1 = makeElement({
        classes: ['store-card'],
        dataset: { id: '1', order: '0', title: 'warung a', nama: 'warung a', halal: 'tersertifikasi', jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '1', hasAvail: '1', hasNotice: '1', rating: '4.5', reviewCount: '12', minHarga: '10000' },
    });
    const card2 = makeElement({
        classes: ['store-card'],
        dataset: { id: '2', order: '1', title: 'warung b', nama: 'warung b', halal: 'tersertifikasi', jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0', hasAvail: '1', hasNotice: '0', rating: '4.2', reviewCount: '3', minHarga: '15000' },
    });
    const card3 = makeElement({
        classes: ['store-card'],
        dataset: { id: '3', order: '2', title: 'warung c', nama: 'warung c', halal: 'tersertifikasi', jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0', hasAvail: '0', hasNotice: '0', rating: '4.9', reviewCount: '1', minHarga: '20000' },
    });
    const favBtn1 = makeElement({ classes: ['store-fav-btn'], dataset: { favId: '1' } });
    const favBtn2 = makeElement({ classes: ['store-fav-btn'], dataset: { favId: '2' } });
    const cartPill1 = makeElement({ classes: ['store-cart-pill'], dataset: { cartStore: '1' }, hidden: true });
    const cartPill2 = makeElement({ classes: ['store-cart-pill'], dataset: { cartStore: '2' }, hidden: true });
    const grid = makeElement({ id: 'storesGrid' });
    const sortEl = makeElement({
        id: 'sortSelect',
        value: '',
        options: [{ value: '' }, { value: 'buka_dulu' }, { value: 'ulasan_desc' }, { value: 'rating_desc' }],
    });
    const ids = {
        searchInput: makeElement({ id: 'searchInput', value: '' }),
        searchClear: makeElement({ id: 'searchClear' }),
        sortSelect: sortEl,
        storesGrid: grid,
        countVisible: makeElement({ id: 'countVisible' }),
        emptyState: makeElement({ id: 'emptyState' }),
        filterDot: makeElement({ id: 'filterDot' }),
        btnFilter: makeElement({ id: 'btnFilter' }),
        btnQuickReset: makeElement({ id: 'btnQuickReset' }),
        statBuka: makeElement({ id: 'statBuka' }),
        favCountBadge: makeElement({ id: 'favCountBadge' }),
        'chip-all': makeElement({ id: 'chip-all', classes: ['fchip', 'active'] }),
        'chip-buka': makeElement({ id: 'chip-buka', classes: ['fchip'] }),
        'chip-halal': makeElement({ id: 'chip-halal', classes: ['fchip'] }),
        'chip-rating': makeElement({ id: 'chip-rating', classes: ['fchip'] }),
        'chip-favorit': makeElement({ id: 'chip-favorit', classes: ['fchip'] }),
        'chip-tersedia': makeElement({ id: 'chip-tersedia', classes: ['fchip'] }),
        'chip-info': makeElement({ id: 'chip-info', classes: ['fchip'] }),
    };
    const storage = makeStorage({
        streetfood_cart_toko_2: JSON.stringify({
            '10': { qty: 2 },
            '11': { qty: 1 },
        }),
    });
    const indexWinListeners = {};
    const ctx = {
        Intl,
        Date,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        setInterval: () => 0,
        localStorage: storage,
        window: {
            location: { pathname: '/public/index.php', search: '' },
            history: { replaceState() {} },
            addEventListener: (t, fn) => (indexWinListeners[t] ||= []).push(fn),
        },
        document: {
            getElementById: id => ids[id] || null,
            querySelector: () => null,
            querySelectorAll(sel) {
                if (sel === '.store-card') return [card1, card2, card3];
                if (sel === '.store-fav-btn[data-fav-id]') return [favBtn1, favBtn2];
                if (sel === '.store-cart-pill[data-cart-store]') return [cartPill1, cartPill2];
                if (sel === '.fchip') return [ids['chip-all'], ids['chip-buka'], ids['chip-halal'], ids['chip-rating'], ids['chip-favorit'], ids['chip-tersedia'], ids['chip-info']];
                return [];
            },
            addEventListener() {},
        },
    };
    const receiptBundleForIndex = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    vm.runInNewContext(receiptBundleForIndex + '\n' + indexScript, ctx);
    assert.equal(cartPill1.hidden, true);
    assert.equal(cartPill2.hidden, false);
    assert.equal(cartPill2.textContent, '3 item di keranjang');
    storage.setItem('streetfood_cart_toko_1', JSON.stringify({ '5': { qty: 1 } }));
    (indexWinListeners.storage || []).forEach(fn => fn({ key: 'streetfood_cart_toko_1' }));
    assert.equal(cartPill1.hidden, false);
    assert.equal(cartPill1.textContent, '1 item di keranjang');
    storage.setItem('streetfood_cart_toko_1', JSON.stringify({ '5': { qty: 2, harga: 15000 } }));
    (indexWinListeners.storage || []).forEach(fn => fn({ key: 'streetfood_cart_toko_1' }));
    assert.match(cartPill1.textContent, /^2 item di keranjang · Rp\s*30\.000$/);
    assert.equal(ctx.isTokoOpen('00:00:00', '00:00:00', false), true);
    assert.equal(ctx.isTokoOpen('08:00:00', '21:00:00', true), false);
    assert.equal(ctx.isTokoOpen(null, '21:00:00', false), null);

    // Midnight hour '24' from Intl must normalize to 0 (00:xx) instead of 1440+
    const midnightIds = {
        searchInput: makeElement({ id: 'searchInput', value: '' }),
        sortSelect: makeElement({ id: 'sortSelect', value: '' }),
        storesGrid: makeElement({ id: 'storesGrid' }),
        countVisible: makeElement({ id: 'countVisible' }),
        emptyState: makeElement({ id: 'emptyState' }),
        filterDot: makeElement({ id: 'filterDot' }),
        btnFilter: makeElement({ id: 'btnFilter' }),
        'chip-all': makeElement({ id: 'chip-all' }),
    };
    const midnightCtx = {
        Intl: {
            DateTimeFormat: class {
                formatToParts() {
                    return [{ type: 'hour', value: '24' }, { type: 'minute', value: '05' }];
                }
            },
        },
        Date,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        setInterval: () => 0,
        localStorage: makeStorage(),
        window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
        document: { getElementById: id => midnightIds[id] || null, querySelector: () => null, querySelectorAll: () => [], addEventListener() {} },
    };
    const receiptBundleForMidnight = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    vm.runInNewContext(receiptBundleForMidnight + '\n' + indexScript, midnightCtx);
    assert.equal(midnightCtx.nowMin(), 5);
    assert.equal(midnightCtx.isTokoOpen('00:00:00', '02:00:00', false), true);
    const indexPhpHtml = fs.readFileSync(path.join(rootDir, 'public/index.php'), 'utf8');
    assert.match(indexPhpHtml, /mitra-badge[\s\S]*public_badge_icon_html\(/);

    sortEl.value = 'buka_dulu';
    ctx.applyFilters(false);
    assert.deepEqual(grid.children.map(c => c.dataset.id), ['2', '3', '1']);

    sortEl.value = 'ulasan_desc';
    ctx.applyFilters(false);
    assert.deepEqual(grid.children.map(c => c.dataset.id), ['1', '2', '3']);

    card1.dataset.rating = '4.9';
    sortEl.value = 'rating_desc';
    ctx.applyFilters(false);
    assert.deepEqual(grid.children.map(c => c.dataset.id), ['1', '3', '2']);
    card1.dataset.rating = '4.8';

    ctx.toggleFavoriteStore(2);
    assert.equal(ids.favCountBadge.textContent, '1');
    assert.equal(favBtn2.getAttribute('aria-pressed'), 'true');
    ctx.toggleChip('favorit');
    assert.equal(ids.countVisible.textContent, 1);
    assert.equal(card1.classList.contains('hidden'), true);
    assert.equal(card2.classList.contains('hidden'), false);

    ctx.resetFilter();
    ctx.toggleChip('info');
    assert.equal(ids['chip-info'].classList.contains('active'), true);
    assert.equal(ids.countVisible.textContent, 1);
    assert.equal(card1.classList.contains('hidden'), false);
    assert.equal(card2.classList.contains('hidden'), true);

    ctx.resetFilter();
    assert.equal(ids['chip-info'].classList.contains('active'), false);
    assert.equal(ids.countVisible.textContent, 3);

    // Menu Tersedia chip filters out stores with data-has-avail=0 and resets cleanly
    ctx.toggleChip('tersedia');
    assert.equal(ids['chip-tersedia'].classList.contains('active'), true);
    assert.equal(ids.countVisible.textContent, 2);
    assert.equal(card3.classList.contains('hidden'), true);
    ctx.toggleChip('all');
    assert.equal(ids['chip-tersedia'].classList.contains('active'), false);
    assert.equal(ids.countVisible.textContent, 3);

    // pageshow syncs restored searchInput, sortSelect, and searchClear visibility
    ids.searchInput.value = 'warung b';
    sortEl.value = 'rating_desc';
    (indexWinListeners.pageshow || []).forEach(fn => fn());
    assert.equal(ids.searchClear.classList.contains('show'), true);
    assert.equal(ids.countVisible.textContent, 1);
    ctx.resetFilter();

    // rating_asc places unrated stores (0) after rated stores and breaks rating ties by review count
    card1.dataset.rating = '0';
    card3.dataset.rating = '4.2';
    card3.dataset.reviewCount = '8';
    sortEl.options.push({ value: 'rating_asc' });
    sortEl.value = 'rating_asc';
    ctx.applyFilters(false);
    assert.deepEqual(grid.children.map(c => c.dataset.id), ['3', '2', '1']);
    card3.dataset.rating = '4.9';
    card3.dataset.reviewCount = '1';

    // Search matches store notice text included in data-nama, and resetFilter cancels pending search debounce
    card1.dataset.nama = 'warung yamin jaya promo jumat';
    ids.searchInput.value = 'promo jumat';
    ids.searchInput.dispatchEvent('input');
    ctx.resetFilter();
    assert.equal(ids.searchInput.value, '');
    await new Promise(resolve => setTimeout(resolve, 260));
    assert.equal(ids.countVisible.textContent, 3);

    const styleCssText = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
    assert.match(styleCssText, /\.sort-wrap:hover\{[^}]*background-color:/);
    ids.searchInput.value = 'promo jumat';
    ctx.applyFilters(false);
    assert.equal(ids.countVisible.textContent, 1);
    assert.equal(card1.classList.contains('hidden'), false);
    assert.equal(card2.classList.contains('hidden'), true);
    ctx.resetFilter();
}

// 6. admin/pesanan/pesanan.php: cancel reason toggle & courier WhatsApp link URL rewrite
{
    const reasonInput = makeElement({ hidden: true, disabled: true });
    const form = {
        querySelector(sel) {
            return sel === '[data-cancel-reason]' ? reasonInput : null;
        },
    };
    const statusSelect = makeElement({ value: 'baru' });
    statusSelect.closest = sel => (sel === 'form' ? form : null);

    const courierInput = makeElement({
        dataset: { courierPath: '/public/kurir.php?token=abcdef1234567890abcdef1234567890' },
    });
    const courierWaPath = '/public/kurir.php?token=abcdef1234567890abcdef1234567890';
    const courierWaLink = makeElement({
        dataset: { courierPath: courierWaPath },
    });
    courierWaLink.href = 'https://wa.me/?text=' + encodeURIComponent(`Pengantaran Pesanan #12 (Warung Tes) untuk Budi: ${courierWaPath}`);

    const refreshBar = makeElement({ id: 'ordersAutoRefreshBar' });
    const refreshText = makeElement({ id: 'ordersAutoRefreshText' });
    const refreshBtn = makeElement({ id: 'toggleOrdersRefreshBtn' });
    const selectAllOrders = makeElement({ id: 'selectAllOrders', checked: false, indeterminate: false });
    const bulkOrderBox1 = makeElement({ checked: false, dataset: { status: 'baru', hasMitra: '0' } });
    const bulkOrderBox2 = makeElement({ checked: false, dataset: { status: 'diproses', hasMitra: '1' } });
    const bulkSelectedOrderCount = makeElement({ id: 'bulkSelectedOrderCount', textContent: '0 pesanan dipilih' });
    const bulkOrderBtn = makeElement({ value: 'selesai', disabled: true });
    const bulkDispatchBtn = makeElement({ value: 'dikirim', disabled: true });
    const filterSearchInput = makeElement({ value: '' });
    const starDistBtn5 = makeElement({ classes: ['review-dist-item'], dataset: { starFilter: '5' } });
    const starDistBtn2 = makeElement({ classes: ['review-dist-item'], dataset: { starFilter: '2' } });
    const docListeners = {};
    const sessStore = makeStorage();
    const intervals = [];
    let reloadCount = 0;

    const ctx = {
        URL,
        encodeURIComponent,
        setTimeout,
        setInterval: fn => { intervals.push(fn); return intervals.length; },
        sessionStorage: sessStore,
        window: {
            location: {
                origin: 'https://streetfood.example',
                reload() { reloadCount += 1; },
            },
        },
        navigator: { clipboard: { writeText: async () => {} } },
        document: {
            getElementById: id => ({
                ordersAutoRefreshBar: refreshBar,
                ordersAutoRefreshText: refreshText,
                toggleOrdersRefreshBtn: refreshBtn,
                selectAllOrders,
                bulkSelectedOrderCount,
            }[id] || null),
            addEventListener(type, fn) {
                (docListeners[type] ||= []).push(fn);
            },
            querySelectorAll(sel) {
                if (sel === '[data-status-select]') return [statusSelect];
                if (sel === '.courier-link-input[data-courier-path]') return [courierInput];
                if (sel === '.btn-wa-courier[data-courier-path]') return [courierWaLink];
                if (sel === '.btn-copy-courier') return [];
                if (sel === '.order-bulk-checkbox') return [bulkOrderBox1, bulkOrderBox2];
                if (sel === '[data-bulk-order-btn]') return [bulkOrderBtn, bulkDispatchBtn];
                if (sel.includes('.custom-table form select') && sel.includes('#ordersFilterForm')) return [statusSelect, reasonInput, filterSearchInput];
                return [];
            },
        },
    };

    const receiptBundle = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    vm.runInNewContext(receiptBundle + '\n' + extractScripts('admin/pesanan/pesanan.php')[0], ctx);
    assert.equal(reasonInput.hidden, true);
    assert.equal(reasonInput.disabled, true);
    assert.equal(courierInput.value, 'https://streetfood.example/public/kurir.php?token=abcdef1234567890abcdef1234567890');
    assert.match(courierWaLink.href, /^https:\/\/wa\.me\/\?text=.*https%3A%2F%2Fstreetfood\.example%2Fpublic%2Fkurir\.php/);
    assert.equal(refreshText.textContent, 'Memperbarui daftar pesanan otomatis dalam 30 dtk');
    assert.equal(intervals.length, 1);

    // Changing modal/table form field or filter bar marks dirty and pauses auto-refresh
    reasonInput.dispatchEvent('input');
    assert.match(refreshText.textContent, /perubahan belum disimpan/);
    refreshBtn.dispatchEvent('click');
    assert.equal(refreshBtn.textContent, 'Lanjutkan');
    refreshBtn.dispatchEvent('click');
    assert.equal(refreshText.textContent, 'Memperbarui daftar pesanan otomatis dalam 30 dtk');

    filterSearchInput.value = 'yamin';
    filterSearchInput.dispatchEvent('input');
    assert.match(refreshText.textContent, /perubahan belum disimpan/);
    refreshBtn.dispatchEvent('click');
    refreshBtn.dispatchEvent('click');
    assert.equal(refreshText.textContent, 'Memperbarui daftar pesanan otomatis dalam 30 dtk');

    // Selecting bulk order checkboxes updates count/buttons and pauses auto-refresh
    bulkOrderBox1.checked = true;
    bulkOrderBox1.dispatchEvent('change');
    assert.equal(bulkSelectedOrderCount.textContent, '1 pesanan dipilih');
    assert.equal(bulkOrderBtn.disabled, false);
    assert.equal(bulkDispatchBtn.disabled, true);
    assert.equal(selectAllOrders.indeterminate, true);
    assert.match(refreshText.textContent, /pesanan dipilih/);
    selectAllOrders.checked = true;
    selectAllOrders.dispatchEvent('change');
    assert.equal(bulkOrderBox2.checked, true);
    assert.equal(bulkSelectedOrderCount.textContent, '2 pesanan dipilih');
    assert.equal(bulkDispatchBtn.disabled, false);
    selectAllOrders.checked = false;
    selectAllOrders.dispatchEvent('change');
    assert.equal(bulkSelectedOrderCount.textContent, '0 pesanan dipilih');
    assert.equal(bulkOrderBtn.disabled, true);
    assert.equal(bulkDispatchBtn.disabled, true);
    assert.equal(refreshText.textContent, 'Memperbarui daftar pesanan otomatis dalam 30 dtk');

    intervals[0]();
    assert.equal(refreshText.textContent, 'Memperbarui daftar pesanan otomatis dalam 29 dtk');

    // Pause and resume via toggle button
    refreshBtn.dispatchEvent('click');
    assert.equal(sessStore.getItem('streetfood_orders_autorefresh_paused'), '1');
    assert.equal(refreshText.textContent, 'Auto-refresh dijeda');
    assert.equal(refreshBtn.textContent, 'Lanjutkan');
    intervals[0]();
    assert.equal(refreshText.textContent, 'Auto-refresh dijeda');

    refreshBtn.dispatchEvent('click');
    assert.equal(sessStore.getItem('streetfood_orders_autorefresh_paused'), null);
    assert.equal(refreshText.textContent, 'Memperbarui daftar pesanan otomatis dalam 30 dtk');

    // Modal open pauses refresh, modal close resumes
    (docListeners['show.bs.modal'] || []).forEach(fn => fn());
    assert.match(refreshText.textContent, /detail terbuka/);
    intervals[0]();
    assert.equal(reloadCount, 0);
    (docListeners['hidden.bs.modal'] || []).forEach(fn => fn());
    assert.equal(refreshText.textContent, 'Memperbarui daftar pesanan otomatis dalam 30 dtk');

    // Editing a row field pauses auto-refresh
    statusSelect.value = 'dibatalkan';
    statusSelect.dispatchEvent('change');
    assert.equal(reasonInput.hidden, false);
    assert.equal(reasonInput.disabled, false);
    assert.match(refreshText.textContent, /belum disimpan/);

    statusSelect.value = 'diproses';
    statusSelect.dispatchEvent('change');
    assert.equal(reasonInput.hidden, true);
    assert.equal(reasonInput.disabled, true);

    // Orders auto-refresh strips stale success/error query params while keeping filters
    const cleanOrdersCtx = {
        URL,
        encodeURIComponent,
        setTimeout,
        setInterval: fn => { cleanOrdersCtx._tick = fn; return 1; },
        sessionStorage: makeStorage(),
        window: { location: { origin: 'https://streetfood.example', href: 'https://streetfood.example/admin/pesanan/pesanan.php?success=status&error=old&status=baru&toko=2', reload() {} } },
        navigator: { clipboard: { writeText: async () => {} } },
        document: {
            getElementById: id => ({
                ordersAutoRefreshBar: makeElement(),
                ordersAutoRefreshText: makeElement(),
                toggleOrdersRefreshBtn: makeElement(),
            }[id] || null),
            addEventListener() {},
            querySelectorAll: () => [],
        },
    };
    vm.runInNewContext(receiptBundle + '\n' + extractScripts('admin/pesanan/pesanan.php')[0], cleanOrdersCtx);
    for (let i = 0; i < 30; i++) cleanOrdersCtx._tick();
    assert.equal(cleanOrdersCtx.window.location.href, 'https://streetfood.example/admin/pesanan/pesanan.php?status=baru&toko=2');
}

// 7. order_success.php & cek_pesanan.php: localStorage recent orders, copy/print receipt, and self-cancel toggle
{
    const storage = makeStorage({
        streetfood_cart_toko_2: '{"10":{"qty":1}}',
        streetfood_customer_profile: JSON.stringify({ telepon: '081277766655' }),
    });
    let copiedText = '';
    let printCalls = 0;
    let navigatedHref = '';
    const successCopyBtn = makeElement({ id: 'copyOrderCodeBtn', textContent: 'Salin', dataset: { copyOrder: '#42' } });
    const successPrintBtn = makeElement({ id: 'printReceiptBtn' });
    const successReorderBtn = makeElement({
        id: 'reorderBtn',
        dataset: {
            storeId: '2',
            items: JSON.stringify({ '10': { nama: 'Mie Yamin', harga: 25000, foto: '', qty: 2 } }),
        },
    });

    const receiptJs = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    new vm.Script(receiptJs, { filename: 'public/assets/js/receipt.js' });

    const successScript = extractScripts('public/order_success.php')[0]
        .replace(/<\?=\s*\(int\)\$toko\s*\?>/, '2')
        .replace(/<\?=\s*\(int\)\s*\$order\['id_pesanan'\]\s*\?>/, '42')
        .replace(/<\?=\s*json_encode\(\(string\)\s*\$order\['nama_toko'\][\s\S]*?\?>/, '"Warung Uji"')
        .replace(/<\?=\s*\(int\)\s*\$order\['total'\]\s*\?>/, '35000')
        .replace(/<\?=\s*json_encode\(date\([\s\S]*?\?>/, '"01 Dec 2026, 17:00"');

    const successSess = makeStorage();
    const successCtx = {
        localStorage: storage,
        sessionStorage: successSess,
        setTimeout,
        window: {
            print: () => { printCalls += 1; },
            location: { set href(v) { navigatedHref = v; } },
        },
        navigator: { clipboard: { writeText: async t => { copiedText = t; } } },
        document: {
            getElementById: id => ({
                copyOrderCodeBtn: successCopyBtn,
                printReceiptBtn: successPrintBtn,
                reorderBtn: successReorderBtn,
            }[id] || null),
        },
    };
    vm.runInNewContext(receiptJs + '\n' + successScript, successCtx);
    assert.equal(storage.getItem('streetfood_cart_toko_2'), null);
    assert.equal(successSess.getItem('streetfood_cart_cleared_42'), '1');
    storage.setItem('streetfood_cart_toko_2', '{"99":{"qty":1}}');
    vm.runInNewContext(successScript, successCtx);
    assert.equal(storage.getItem('streetfood_cart_toko_2'), '{"99":{"qty":1}}');
    const saved = JSON.parse(storage.getItem('streetfood_recent_orders'));
    assert.equal(saved.length, 1);
    assert.equal(saved[0].id, 42);
    assert.equal(saved[0].toko, 'Warung Uji');

    successCopyBtn.dispatchEvent('click');
    await new Promise(r => setImmediate(r));
    assert.equal(copiedText, '#42');
    assert.equal(successCopyBtn.textContent, 'Tersalin!');
    successPrintBtn.dispatchEvent('click');
    assert.equal(printCalls, 1);
    successReorderBtn.dispatchEvent('click');
    assert.equal(navigatedHref, 'page_menu.php?id_toko=2#cart');
    assert.equal(JSON.parse(storage.getItem('streetfood_cart_toko_2'))['10'].qty, 2);

    const box = makeElement({ id: 'recentOrdersBox', hidden: true });
    const list = makeElement({ id: 'recentOrdersList' });
    const clearBtn = makeElement({ id: 'clearRecentOrdersBtn' });
    const idInput = makeElement({ id: 'id_pesanan', value: '' });
    let phoneFocused = false;
    let lookupPhoneValidity = '';
    const phoneInput = makeElement({ id: 'no_telepon', value: '' });
    phoneInput.focus = () => { phoneFocused = true; };
    phoneInput.setCustomValidity = (msg) => { lookupPhoneValidity = String(msg || ''); };
    const toggleCancelBtn = makeElement({ id: 'toggleSelfCancelBtn', hidden: false });
    const closeCancelBtn = makeElement({ id: 'closeSelfCancelBtn' });
    const selfCancelForm = makeElement({ id: 'selfCancelForm', hidden: true });
    let reasonFocused = false;
    const selfCancelReason = makeElement({ id: 'selfCancelReason', value: '' });
    selfCancelReason.focus = () => { reasonFocused = true; };
    const cancelChip1 = makeElement({ dataset: { reason: 'Salah pilih menu' } });
    const selfCancelSubmitBtn = makeElement({ id: 'selfCancelSubmitBtn', textContent: 'Konfirmasi Batalkan' });
    const trackCopyBtn = makeElement({ id: 'copyOrderCodeBtn', textContent: 'Salin', dataset: { copyOrder: '#99' } });
    const trackPrintBtn = makeElement({ id: 'printReceiptBtn' });
    const trackReorderBtn = makeElement({
        id: 'reorderBtn',
        dataset: {
            storeId: '2',
            items: JSON.stringify({ '10': { nama: 'Mie Yamin', harga: 25000, foto: '', qty: 3 } }),
        },
    });
    const autoRefreshBar = makeElement({ id: 'trackAutoRefreshBar', dataset: { orderId: '99' } });
    const autoRefreshText = makeElement({ id: 'trackAutoRefreshText', textContent: 'Memperbarui status otomatis dalam 30 dtk' });
    const autoRefreshBtn = makeElement({ id: 'toggleAutoRefreshBtn', textContent: 'Jeda' });

    const trackScript = extractScripts('public/cek_pesanan.php')[0].replace(
        /const verifiedOrder = [\s\S]*?;/,
        'const verifiedOrder = { id: 99, toko: "Warung Lain", total: 18000, created_at: "01 Dec 2026, 17:05" };'
    );

    let scheduledRefreshCount = 0;
    let clearedRefreshCount = 0;
    const trackWinListeners = {};
    vm.runInNewContext(receiptJs + '\n' + trackScript, {
        localStorage: storage,
        setTimeout: (fn, ms) => {
            if (ms === 30000) {
                scheduledRefreshCount += 1;
                return scheduledRefreshCount;
            }
            return setTimeout(fn, ms);
        },
        clearTimeout: (id) => {
            if (typeof id === 'number') clearedRefreshCount += 1;
            else clearTimeout(id);
        },
        window: {
            print: () => { printCalls += 1; },
            location: { set href(v) { navigatedHref = v; } },
            addEventListener: (t, fn) => (trackWinListeners[t] ||= []).push(fn),
        },
        navigator: { clipboard: { writeText: async t => { copiedText = t; } } },
        document: {
            getElementById: id => ({
                recentOrdersBox: box,
                recentOrdersList: list,
                clearRecentOrdersBtn: clearBtn,
                id_pesanan: idInput,
                no_telepon: phoneInput,
                toggleSelfCancelBtn: toggleCancelBtn,
                closeSelfCancelBtn: closeCancelBtn,
                selfCancelForm,
                selfCancelReason,
                selfCancelSubmitBtn,
                copyOrderCodeBtn: trackCopyBtn,
                printReceiptBtn: trackPrintBtn,
                reorderBtn: trackReorderBtn,
                trackAutoRefreshBar: autoRefreshBar,
                trackAutoRefreshText: autoRefreshText,
                toggleAutoRefreshBtn: autoRefreshBtn,
            }[id] || null),
            querySelectorAll: sel => (sel === '.cancel-reason-chip[data-reason]' ? [cancelChip1] : []),
            createElement: () => makeElement(),
        },
    });

    assert.equal(scheduledRefreshCount, 1);
    autoRefreshBtn.dispatchEvent('click');
    assert.equal(autoRefreshBtn.textContent, 'Lanjutkan');
    assert.equal(autoRefreshText.textContent, 'Pembaruan otomatis dijeda');
    assert.ok(clearedRefreshCount >= 1);
    autoRefreshBtn.dispatchEvent('click');
    assert.equal(autoRefreshBtn.textContent, 'Jeda');
    assert.equal(scheduledRefreshCount, 2);

    assert.equal(box.hidden, false);
    assert.equal(phoneInput.value, '081277766655');
    assert.equal(lookupPhoneValidity, '');
    phoneInput.value = '---12';
    phoneInput.dispatchEvent('input');
    assert.notEqual(lookupPhoneValidity, '');
    assert.equal(autoRefreshText.textContent, 'Pembaruan otomatis dijeda saat mengisi form pencarian');
    phoneInput.value = '081277766655';
    phoneInput.dispatchEvent('input');
    assert.equal(lookupPhoneValidity, '');
    assert.equal(autoRefreshText.textContent, 'Memperbarui status otomatis dalam 30 dtk');
    assert.equal(list.children.length, 2);
    assert.equal(list.children[0].dataset.orderId, '99');
    assert.equal(list.children[1].dataset.orderId, '42');

    list.children[1].dispatchEvent('click');
    assert.equal(idInput.value, '42');
    assert.equal(phoneFocused, true);
    assert.equal(autoRefreshText.textContent, 'Pembaruan otomatis dijeda saat mengisi form pencarian');

    // 7a-2. When enclosing form exists and phone is prefilled, recent chip submits immediately
    let submittedCount = 0;
    const mockForm = { requestSubmit() { submittedCount += 1; } };
    idInput.closest = sel => (sel === 'form' ? mockForm : null);
    list.children[0].dispatchEvent('click');
    assert.equal(idInput.value, '99');
    assert.equal(submittedCount, 1);
    delete idInput.closest;
    idInput.value = '';
    idInput.dispatchEvent('input');
    assert.equal(autoRefreshText.textContent, 'Memperbarui status otomatis dalam 30 dtk');

    toggleCancelBtn.dispatchEvent('click');
    assert.equal(selfCancelForm.hidden, false);
    assert.equal(toggleCancelBtn.hidden, true);
    assert.equal(toggleCancelBtn.getAttribute('aria-expanded'), 'true');
    assert.equal(autoRefreshText.textContent, 'Pembaruan otomatis dijeda saat membatalkan pesanan');
    cancelChip1.dispatchEvent('click');
    assert.equal(selfCancelReason.value, 'Salah pilih menu');
    assert.equal(reasonFocused, true);
    let cancelPrevented = false;
    selfCancelForm.dispatchEvent('submit', { preventDefault() { cancelPrevented = true; } });
    assert.equal(cancelPrevented, false);
    assert.equal(selfCancelSubmitBtn.disabled, true);
    assert.equal(selfCancelSubmitBtn.textContent, 'Membatalkan...');
    selfCancelForm.dispatchEvent('submit', { preventDefault() { cancelPrevented = true; } });
    assert.equal(cancelPrevented, true);
    (trackWinListeners.pageshow || []).forEach(fn => fn());
    assert.equal(selfCancelSubmitBtn.disabled, false);
    assert.equal(selfCancelSubmitBtn.textContent, 'Konfirmasi Batalkan');
    closeCancelBtn.dispatchEvent('click');
    assert.equal(selfCancelForm.hidden, true);
    assert.equal(toggleCancelBtn.hidden, false);
    assert.equal(autoRefreshText.textContent, 'Memperbarui status otomatis dalam 30 dtk');
    assert.equal(scheduledRefreshCount, 5);

    trackCopyBtn.dispatchEvent('click');
    await new Promise(r => setImmediate(r));
    assert.equal(copiedText, '#99');
    trackPrintBtn.dispatchEvent('click');
    assert.equal(printCalls, 2);
    trackReorderBtn.dispatchEvent('click');
    assert.equal(JSON.parse(storage.getItem('streetfood_cart_toko_2'))['10'].qty, 5);

    // 7b. Reorder #cart hash hydrates empty foto silently and auto-opens drawer on page_menu.php
    const pageMenuRaw = extractScripts('public/page_menu.php')[0]
        .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
        .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
        .replace(/search: [^\n]*/, 'search: "",')
        .replace(/rasa: [^\n]*/, 'rasa: "",')
        .replace(/kat: [^\n]*/, 'kat: 0,')
        .replace(/terlaris: [^\n]*/, 'terlaris: false,')
        .replace(/tersedia: [^\n]*/, 'tersedia: false,')
        .replace(/sort: [^\n]*/, 'sort: "",');
    const drawerOverlay = makeElement({ id: 'cartOverlay' });
    const drawerPanel = makeElement({ id: 'cartDrawer' });
    const syncNoticeEl = makeElement({ id: 'cartSyncNotice', hidden: true });
    const liveItem = makeElement({
        classes: ['menu-item'],
        dataset: { id: '10', nama: 'Mie Yamin', title: 'mie yamin', search: 'mie yamin', rasa: '', katId: '1', harga: '25000', foto: 'hydrated.jpg', available: '1', terlaris: '0', sold: '0', order: '0' },
    });
    const reorderStorage = makeStorage({
        streetfood_cart_toko_2: JSON.stringify({
            '10': { nama: 'Mie Yamin', harga: 25000, foto: '', qty: 5 },
        }),
    });
    const shareBtnLabel = makeElement({ textContent: 'Bagikan' });
    const shareBtn = makeElement({ id: 'shareStoreBtn' });
    shareBtn.querySelector = sel => (sel === 'span' ? shareBtnLabel : null);
    let sharedClipboardUrl = '';
    const pageMenuIds = {
        cartCount: makeElement({ id: 'cartCount' }),
        cartItems: makeElement({ id: 'cartItems' }),
        cartTotal: makeElement({ id: 'cartTotal' }),
        cartTotalDrawer: makeElement({ id: 'cartTotalDrawer' }),
        cartClearBtn: makeElement({ id: 'cartClearBtn' }),
        checkoutButton: makeElement({ id: 'checkoutButton' }),
        cartFloat: makeElement({ id: 'cartFloat' }),
        cartItemsList: makeElement({ id: 'cartItemsList' }),
        cartSyncNotice: syncNoticeEl,
        cartOverlay: drawerOverlay,
        cartDrawer: drawerPanel,
        'qty-10': makeElement({ id: 'qty-10' }),
        menuFlatList: makeElement({ id: 'menuFlatList', hidden: true }),
        menuGroupedList: makeElement({ id: 'menuGroupedList', hidden: false }),
        emptyMenu: makeElement({ id: 'emptyMenu', hidden: true }),
        visibleMenuCount: makeElement({ id: 'visibleMenuCount' }),
        katNav: makeElement({ id: 'katNav' }),
        storeFavBtn: makeElement({ id: 'storeFavBtn' }),
        shareStoreBtn: shareBtn,
        'kat-list-1': makeElement({ id: 'kat-list-1' }),
        'kat-1': makeElement({ id: 'kat-1', classes: ['kategori-section'], dataset: { katId: '1' } }),
    };
    const pageMenuCtx = vm.createContext({
        localStorage: reorderStorage,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        navigator: { clipboard: { writeText: async text => { sharedClipboardUrl = text; } } },
        window: {
            location: { origin: 'https://example.test', pathname: '/public/page_menu.php', hash: '#cart' },
            history: { replaceState() {} },
            addEventListener() {},
        },
        document: {
            getElementById: id => pageMenuIds[id] || null,
            querySelector: sel => (sel === '.menu-item[data-id="10"]' ? liveItem : null),
            querySelectorAll: sel => (sel === '.menu-item' ? [liveItem] : []),
            addEventListener() {},
        },
    });
    const receiptSource7b = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    vm.runInContext(receiptSource7b, pageMenuCtx);
    vm.runInContext(pageMenuRaw, pageMenuCtx);
    assert.equal(drawerOverlay.classList.contains('show'), true);
    assert.equal(drawerPanel.classList.contains('show'), true);
    assert.equal(syncNoticeEl.hidden, true);
    assert.equal(JSON.parse(reorderStorage.getItem('streetfood_cart_toko_2'))['10'].foto, 'hydrated.jpg');
    await pageMenuCtx.shareStore();
    assert.equal(sharedClipboardUrl, 'https://example.test/public/page_menu.php?id_toko=2');
    assert.equal(shareBtnLabel.textContent, 'Tersalin!');

    // 7c. Reorder #cart hash opens drawer even when all saved items are sold out so #cartSyncNotice is visible
    const emptySyncOverlay = makeElement({ id: 'cartOverlay' });
    const emptySyncDrawer = makeElement({ id: 'cartDrawer' });
    const emptySyncNotice = makeElement({ id: 'cartSyncNotice', hidden: true });
    const soldOutOnlyItem = makeElement({
        classes: ['menu-item'],
        dataset: { id: '99', nama: 'Habis', title: 'habis', search: 'habis', rasa: '', katId: '1', harga: '15000', foto: '', available: '0', terlaris: '0', sold: '0', order: '0' },
    });
    const emptySyncIds = {
        ...pageMenuIds,
        cartOverlay: emptySyncOverlay,
        cartDrawer: emptySyncDrawer,
        cartSyncNotice: emptySyncNotice,
        cartItemsList: makeElement({ id: 'cartItemsList' }),
        'qty-99': makeElement({ id: 'qty-99' }),
    };
    const emptySyncCtx = vm.createContext({
        localStorage: makeStorage({
            streetfood_cart_toko_2: JSON.stringify({
                '99': { nama: 'Habis', harga: 15000, foto: '', qty: 2 },
            }),
        }),
        URLSearchParams,
        setTimeout,
        clearTimeout,
        window: {
            location: { origin: 'https://example.test', pathname: '/public/page_menu.php', hash: '#cart' },
            history: { replaceState() {} },
            addEventListener() {},
        },
        document: {
            getElementById: id => emptySyncIds[id] || null,
            querySelector: sel => (sel === '.menu-item[data-id="99"]' ? soldOutOnlyItem : null),
            querySelectorAll: sel => (sel === '.menu-item' ? [soldOutOnlyItem] : []),
            addEventListener() {},
        },
    });
    vm.runInContext(receiptJs + '\n' + pageMenuRaw, emptySyncCtx);
    assert.equal(emptySyncOverlay.classList.contains('show'), true);
    assert.equal(emptySyncDrawer.classList.contains('show'), true);
    assert.equal(emptySyncNotice.hidden, false);
    assert.match(emptySyncNotice.textContent, /1 menu sudah tidak tersedia/);

    clearBtn.dispatchEvent('click');
    assert.equal(storage.getItem('streetfood_recent_orders'), null);
    assert.equal(box.hidden, true);
}

// 8. shareStore() execCommand fallback and @media print CSS rules
{
    const pageMenuRaw = extractScripts('public/page_menu.php')[0]
        .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 7;')
        .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
        .replace(/search: [^\n]*/, 'search: "",')
        .replace(/rasa: [^\n]*/, 'rasa: "",')
        .replace(/kat: [^\n]*/, 'kat: 0,')
        .replace(/terlaris: [^\n]*/, 'terlaris: false,')
        .replace(/tersedia: [^\n]*/, 'tersedia: false,')
        .replace(/sort: [^\n]*/, 'sort: "",');
    const shareFallbackLabel = makeElement({ textContent: 'Bagikan' });
    const shareFallbackBtn = makeElement({ id: 'shareStoreBtn', dataset: { storeName: 'Warung Fallback' } });
    shareFallbackBtn.querySelector = sel => (sel === 'span' ? shareFallbackLabel : null);
    const appendedNodes = [];
    let execCopyResult = false;
    let copiedFallbackValue = '';
    const fallbackIds = {
        cartCount: makeElement({ id: 'cartCount' }),
        cartItems: makeElement({ id: 'cartItems' }),
        cartTotal: makeElement({ id: 'cartTotal' }),
        cartTotalDrawer: makeElement({ id: 'cartTotalDrawer' }),
        cartClearBtn: makeElement({ id: 'cartClearBtn' }),
        checkoutButton: makeElement({ id: 'checkoutButton' }),
        cartFloat: makeElement({ id: 'cartFloat' }),
        cartItemsList: makeElement({ id: 'cartItemsList' }),
        cartSyncNotice: makeElement({ id: 'cartSyncNotice', hidden: true }),
        cartOverlay: makeElement({ id: 'cartOverlay' }),
        cartDrawer: makeElement({ id: 'cartDrawer' }),
        menuFlatList: makeElement({ id: 'menuFlatList', hidden: true }),
        menuGroupedList: makeElement({ id: 'menuGroupedList', hidden: false }),
        emptyMenu: makeElement({ id: 'emptyMenu', hidden: true }),
        visibleMenuCount: makeElement({ id: 'visibleMenuCount' }),
        katNav: makeElement({ id: 'katNav' }),
        storeFavBtn: makeElement({ id: 'storeFavBtn' }),
        shareStoreBtn: shareFallbackBtn,
    };
    const fallbackCtx = vm.createContext({
        localStorage: makeStorage(),
        URLSearchParams,
        setTimeout,
        clearTimeout,
        navigator: {},
        window: {
            location: { origin: 'http://localhost:8080', pathname: '/public/page_menu.php', hash: '' },
            history: { replaceState() {} },
            addEventListener() {},
        },
        document: {
            body: {
                appendChild(node) { appendedNodes.push(node); },
                removeChild(node) {
                    const i = appendedNodes.indexOf(node);
                    if (i !== -1) appendedNodes.splice(i, 1);
                },
            },
            createElement: tag => makeElement({ id: tag }),
            execCommand(cmd) {
                if (cmd === 'copy' && appendedNodes[0]) {
                    copiedFallbackValue = appendedNodes[0].value;
                }
                return execCopyResult;
            },
            getElementById: id => fallbackIds[id] || null,
            querySelector: () => null,
            querySelectorAll: () => [],
            addEventListener() {},
        },
    });
    const receiptSource = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    vm.runInContext(receiptSource, fallbackCtx);
    vm.runInContext(pageMenuRaw, fallbackCtx);

    await fallbackCtx.shareStore();
    assert.equal(shareFallbackLabel.textContent, 'Bagikan');
    assert.equal(appendedNodes.length, 0);

    execCopyResult = true;
    await fallbackCtx.shareStore();
    assert.equal(copiedFallbackValue, 'http://localhost:8080/public/page_menu.php?id_toko=7');
    assert.equal(shareFallbackLabel.textContent, 'Tersalin!');
    assert.equal(appendedNodes.length, 0);

    const css = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
    assert.match(css, /\.track-auto-refresh[\s\S]*display:\s*none\s*!important/);
    assert.match(css, /body:not\(\.modal-open\) \.table-container > nav/);
    assert.match(css, /body:not\(\.modal-open\) \.order-courier-quick/);
    assert.match(css, /body:not\(\.modal-open\) \.order-bulk-col/);
    assert.match(css, /\.review-dist-item:disabled/);
}

// 9. receipt.js clipboard fallback (order code & courier address) and pesanan inline courier copy + double-click guard
{
    const receiptRaw = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    const copyOrderBtn = makeElement({ id: 'copyOrderCodeBtn', textContent: 'Salin', dataset: { copyOrder: '#88' } });
    const copyAddrBtn = makeElement({ id: 'copyCourierAddressBtn', textContent: 'Salin', dataset: { copyAddress: 'Jl. Gegerkalong 10' } });
    const appended = [];
    let execOk = false;
    let lastCopied = '';
    let nextTimerId = 1;
    const scheduled = new Map();
    const fakeSetTimeout = fn => {
        const id = nextTimerId++;
        scheduled.set(id, fn);
        return id;
    };
    const fakeClearTimeout = id => {
        scheduled.delete(id);
    };
    const receiptIds = {
        copyOrderCodeBtn: copyOrderBtn,
        copyCourierAddressBtn: copyAddrBtn,
    };
    const receiptCtx = vm.createContext({
        setTimeout: fakeSetTimeout,
        clearTimeout: fakeClearTimeout,
        navigator: {},
        window: { location: { href: '' }, print() {} },
        document: {
            body: {
                appendChild(node) { appended.push(node); },
                removeChild(node) {
                    const i = appended.indexOf(node);
                    if (i !== -1) appended.splice(i, 1);
                },
            },
            createElement: tag => makeElement({ id: tag }),
            execCommand(cmd) {
                if (cmd === 'copy' && appended[0]) lastCopied = appended[0].value;
                return execOk;
            },
            getElementById: id => receiptIds[id] || null,
        },
    });
    vm.runInContext(receiptRaw, receiptCtx);

    await copyOrderBtn.dispatchEvent('click');
    assert.equal(copyOrderBtn.textContent, 'Salin');
    await copyAddrBtn.dispatchEvent('click');
    assert.equal(copyAddrBtn.textContent, 'Salin');

    execOk = true;
    await copyOrderBtn.dispatchEvent('click');
    assert.equal(lastCopied, '#88');
    assert.equal(copyOrderBtn.textContent, 'Tersalin!');
    // Rapid second click must not overwrite original label with 'Tersalin!'
    await copyOrderBtn.dispatchEvent('click');
    for (const fn of scheduled.values()) fn();
    scheduled.clear();
    assert.equal(copyOrderBtn.textContent, 'Salin');
    assert.equal(appended.length, 0);

    await copyAddrBtn.dispatchEvent('click');
    assert.equal(lastCopied, 'Jl. Gegerkalong 10');
    assert.equal(copyAddrBtn.textContent, 'Tersalin!');
    for (const fn of scheduled.values()) fn();
    scheduled.clear();
    assert.equal(copyAddrBtn.textContent, 'Salin');
    assert.equal(appended.length, 0);

    const pesananScripts = extractScripts('admin/pesanan/pesanan.php');
    const pesananRaw = pesananScripts[pesananScripts.length - 1];
    const inlineCopyBtn = makeElement({
        id: 'inlineCourierCopy',
        innerHTML: 'Salin',
        textContent: 'Salin',
        dataset: { courierPath: '/public/kurir.php?token=0123456789abcdef0123456789abcdef' },
    });
    const modalCopyInput = makeElement({
        id: 'courierLink99',
        value: 'http://localhost:8080/public/kurir.php?token=fedcba9876543210fedcba9876543210',
    });
    const modalCopyBtn = makeElement({
        id: 'modalCourierCopy',
        innerHTML: '<i class="fa-regular fa-copy"></i> Salin',
        textContent: 'Salin',
        dataset: { target: 'courierLink99' },
    });
    const adminAppended = [];
    let adminCopied = '';
    const adminScheduled = new Map();
    const pesananCtx = vm.createContext({
        URL,
        setTimeout: fn => {
            const id = nextTimerId++;
            adminScheduled.set(id, fn);
            return id;
        },
        setInterval: () => 0,
        clearTimeout: id => { adminScheduled.delete(id); },
        navigator: {},
        window: { location: { origin: 'http://localhost:8080', reload() {} }, print() {} },
        document: {
            body: {
                appendChild(node) { adminAppended.push(node); },
                removeChild(node) {
                    const i = adminAppended.indexOf(node);
                    if (i !== -1) adminAppended.splice(i, 1);
                },
            },
            createElement: tag => makeElement({ id: tag }),
            execCommand(cmd) {
                if (cmd === 'copy' && adminAppended[0]) adminCopied = adminAppended[0].value;
                return true;
            },
            getElementById: id => (id === 'courierLink99' ? modalCopyInput : null),
            querySelectorAll: sel => (sel === '.btn-copy-courier' ? [inlineCopyBtn, modalCopyBtn] : []),
            addEventListener() {},
        },
    });
    vm.runInContext(receiptRaw, pesananCtx);
    vm.runInContext(pesananRaw, pesananCtx);
    await inlineCopyBtn.dispatchEvent('click');
    assert.equal(adminCopied, 'http://localhost:8080/public/kurir.php?token=0123456789abcdef0123456789abcdef');
    assert.equal(inlineCopyBtn.textContent, 'Tersalin!');
    await inlineCopyBtn.dispatchEvent('click');
    await modalCopyBtn.dispatchEvent('click');
    assert.equal(adminCopied, 'http://localhost:8080/public/kurir.php?token=fedcba9876543210fedcba9876543210');
    assert.equal(modalCopyBtn.textContent, 'Tersalin!');
    for (const fn of adminScheduled.values()) fn();
    adminScheduled.clear();
    assert.equal(inlineCopyBtn.innerHTML, 'Salin');
    assert.equal(modalCopyBtn.innerHTML, '<i class="fa-regular fa-copy"></i> Salin');
    assert.equal(adminAppended.length, 0);

    const styleCss = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
    assert.match(styleCss, /\.courier-map-link,\s*\.hero-wa-link,\s*\.courier-actions,\s*\.btn-copy-code/);
    assert.match(styleCss, /\.order-modal-update-box/);
    assert.match(styleCss, /\.cancel-reason-chip/);
    assert.match(styleCss, /\.cancel-reason-chip\.is-selected/);
    assert.match(styleCss, /\.order-items-summary \.usage-pill\.is-active-preset/);
}

// 10. Generic [data-copy-text] copy buttons and kurir.php double-submit guard
{
    const receiptRaw = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    const copyStoreBtn = makeElement({ id: 'copyStoreAddressBtn', textContent: 'Salin', dataset: { copyText: 'Jl. Gegerkalong Girang 5' } });
    const copyDeliveryBtn = makeElement({ id: 'copyDeliveryAddressBtn', textContent: 'Salin', dataset: { copyText: 'Jl. Setiabudi 88' } });
    const copiedList = [];
    const timers = [];
    const copyCtx = vm.createContext({
        setTimeout: fn => { timers.push(fn); return timers.length; },
        clearTimeout() {},
        navigator: {
            clipboard: {
                async writeText(val) { copiedList.push(val); },
            },
        },
        window: { location: { href: '' }, print() {} },
        document: {
            getElementById: id => (id === 'copyStoreAddressBtn' ? copyStoreBtn : (id === 'copyDeliveryAddressBtn' ? copyDeliveryBtn : null)),
            querySelectorAll: sel => (sel === '[data-copy-text]' ? [copyStoreBtn, copyDeliveryBtn] : []),
        },
    });
    vm.runInContext(receiptRaw, copyCtx);
    await copyStoreBtn.dispatchEvent('click');
    await copyDeliveryBtn.dispatchEvent('click');
    await new Promise(r => setTimeout(r, 0));
    assert.deepEqual(copiedList, ['Jl. Gegerkalong Girang 5', 'Jl. Setiabudi 88']);
    assert.equal(copyStoreBtn.textContent, 'Tersalin!');
    assert.equal(copyDeliveryBtn.textContent, 'Tersalin!');
    timers.forEach(fn => fn());
    assert.equal(copyStoreBtn.textContent, 'Salin');
    assert.equal(copyDeliveryBtn.textContent, 'Salin');

    const kurirScript = extractScripts('public/kurir.php')[0];
    const kurirBtn = makeElement({ innerHTML: '<i></i> Mulai Antar', textContent: 'Mulai Antar' });
    const kurirForm = makeElement({ classes: ['courier-form'] });
    kurirForm.querySelector = sel => (sel === 'button[type="submit"]' ? kurirBtn : null);
    const courierAutoBar = makeElement({ id: 'courierAutoRefreshBar', dataset: { refreshUrl: 'kurir.php?token=abc123' } });
    const courierAutoText = makeElement({ id: 'courierAutoRefreshText' });
    const courierAutoBtn = makeElement({ id: 'toggleCourierRefreshBtn', textContent: 'Jeda' });
    const kurirElements = {
        courierAutoRefreshBar: courierAutoBar,
        courierAutoRefreshText: courierAutoText,
        toggleCourierRefreshBtn: courierAutoBtn,
    };
    const kurirWinListeners = {};
    const kurirTimers = [];
    const kurirCtx = vm.createContext({
        setTimeout: (fn, ms) => { kurirTimers.push({ fn, ms }); return kurirTimers.length; },
        clearTimeout() {},
        window: { addEventListener: (t, fn) => (kurirWinListeners[t] ||= []).push(fn), location: { href: '' } },
        document: {
            getElementById: id => kurirElements[id] || null,
            querySelectorAll: sel => (sel === '.courier-actions form' ? [kurirForm] : []),
        },
    });
    vm.runInContext(receiptRaw + '\n' + kurirScript, kurirCtx);
    let prevented = false;
    kurirForm.dispatchEvent('submit', { preventDefault() { prevented = true; } });
    assert.equal(prevented, false);
    assert.equal(kurirBtn.disabled, true);
    assert.equal(kurirBtn.textContent, 'Memproses...');
    kurirForm.dispatchEvent('submit', { preventDefault() { prevented = true; } });
    assert.equal(prevented, true);
    (kurirWinListeners.pageshow || []).forEach(fn => fn());
    assert.equal(kurirBtn.disabled, false);
    assert.equal(kurirBtn.innerHTML, '<i></i> Mulai Antar');

    assert.equal(courierAutoText.textContent, 'Memperbarui status otomatis dalam 30 dtk');
    assert.equal(courierAutoBtn.textContent, 'Jeda');
    assert.equal(kurirTimers[0].ms, 30000);
    await courierAutoBtn.dispatchEvent('click');
    assert.equal(courierAutoText.textContent, 'Pembaruan otomatis dijeda');
    assert.equal(courierAutoBtn.textContent, 'Lanjutkan');
    await courierAutoBtn.dispatchEvent('click');
    assert.equal(courierAutoText.textContent, 'Memperbarui status otomatis dalam 30 dtk');
    assert.equal(courierAutoBtn.textContent, 'Jeda');
    kurirTimers[kurirTimers.length - 1].fn();
    assert.equal(kurirCtx.window.location.href, 'kurir.php?token=abc123');
}

// 11. Clipboard rejection fallback to execCommand and cancel reason chip active state sync
{
    const receiptRaw = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    const fallbackAppended = [];
    let fallbackCopied = '';
    const fallbackCtx = vm.createContext({
        setTimeout,
        clearTimeout,
        navigator: {
            clipboard: {
                async writeText() {
                    throw new Error('NotAllowedError');
                },
            },
        },
        window: { location: { href: '' }, print() {} },
        document: {
            body: {
                appendChild(node) { fallbackAppended.push(node); },
                removeChild(node) {
                    const i = fallbackAppended.indexOf(node);
                    if (i !== -1) fallbackAppended.splice(i, 1);
                },
            },
            createElement: tag => makeElement({ id: tag }),
            execCommand(cmd) {
                if (cmd === 'copy' && fallbackAppended[0]) fallbackCopied = fallbackAppended[0].value;
                return true;
            },
            getElementById: () => null,
            querySelectorAll: () => [],
        },
    });
    vm.runInContext(receiptRaw, fallbackCtx);
    const ok = await fallbackCtx.window.streetfoodCopyText('FALLBACK-TEXT-123');
    assert.equal(ok, true);
    assert.equal(fallbackCopied, 'FALLBACK-TEXT-123');
    assert.equal(fallbackAppended.length, 0);

    const cekScript = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
        + '\n' + extractScripts('public/cek_pesanan.php')[0].replace(
        /const verifiedOrder = [\s\S]*?;/,
        'const verifiedOrder = null;'
    );
    const toggleBtn = makeElement({ id: 'toggleSelfCancelBtn' });
    const closeBtn = makeElement({ id: 'closeSelfCancelBtn' });
    const cancelForm = makeElement({ id: 'selfCancelForm', hidden: true });
    const reasonInput = makeElement({ id: 'selfCancelReason', value: '' });
    const chipA = makeElement({ classes: ['cancel-reason-chip'], dataset: { reason: 'Salah pilih menu' } });
    const chipB = makeElement({ classes: ['cancel-reason-chip'], dataset: { reason: 'Salah pilih toko' } });
    const cekElements = {
        toggleSelfCancelBtn: toggleBtn,
        closeSelfCancelBtn: closeBtn,
        selfCancelForm: cancelForm,
        selfCancelReason: reasonInput,
    };
    const cekCtx = vm.createContext({
        localStorage: { getItem: () => null, setItem() {}, removeItem() {} },
        setTimeout,
        clearTimeout,
        window: { addEventListener() {}, location: { href: '' } },
        document: {
            getElementById: id => cekElements[id] || null,
            querySelectorAll: sel => (sel === '.cancel-reason-chip[data-reason]' ? [chipA, chipB] : []),
        },
    });
    vm.runInContext(cekScript, cekCtx);
    await chipA.dispatchEvent('click');
    assert.equal(reasonInput.value, 'Salah pilih menu');
    assert.equal(chipA.classList.contains('is-selected'), true);
    assert.equal(chipA.getAttribute('aria-pressed'), 'true');
    assert.equal(chipB.classList.contains('is-selected'), false);
    reasonInput.value = 'Custom alasan';
    await reasonInput.dispatchEvent('input');
    assert.equal(chipA.classList.contains('is-selected'), false);
    assert.equal(chipA.getAttribute('aria-pressed'), 'false');

    // Session-box order IDs are excluded from localStorage recentOrdersBox to avoid duplicate chips
    const dedupBox = makeElement({ id: 'recentOrdersBox', hidden: true });
    const dedupList = makeElement({ id: 'recentOrdersList' });
    const dedupStorage = makeStorage({
        streetfood_recent_orders: JSON.stringify([
            { id: 99, toko: 'Toko Sesi', total: 20000 },
            { id: 88, toko: 'Toko Lama', total: 15000 },
        ]),
    });
    const sessionChip99 = makeElement({ dataset: { sessionOrderId: '99' } });
    const dedupCtx = vm.createContext({
        localStorage: dedupStorage,
        setTimeout,
        clearTimeout,
        window: { addEventListener() {}, location: { href: '' } },
        document: {
            getElementById: id => ({ recentOrdersBox: dedupBox, recentOrdersList: dedupList }[id] || null),
            querySelectorAll: sel => (sel === '[data-session-order-id]' ? [sessionChip99] : []),
            createElement: () => makeElement(),
        },
    });
    vm.runInNewContext(cekScript, dedupCtx);
    assert.equal(dedupBox.hidden, false);
    assert.equal(dedupList.children.length, 1);
    assert.equal(dedupList.children[0].dataset.orderId, '88');
}

// 12. cek_pesanan recent-order chip digit validation & dashboard auto-refresh with unsaved edit guard
{
    const cekScript = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
        + '\n' + extractScripts('public/cek_pesanan.php')[0].replace(
        /const verifiedOrder = [\s\S]*?;/,
        'const verifiedOrder = null;'
    );
    const chipBox = makeElement({ id: 'recentOrdersBox', hidden: true });
    const chipList = makeElement({ id: 'recentOrdersList' });
    const chipHint = makeElement({ id: 'recentOrdersHint', hidden: true });
    const chipIdInput = makeElement({ id: 'id_pesanan', value: '' });
    const chipPhoneInput = makeElement({ id: 'no_telepon', value: '------' });
    let submittedCount = 0;
    let phoneFocused = false;
    const mockTrackForm = {
        addEventListener() {},
        reportValidity: () => true,
        requestSubmit() { submittedCount++; },
    };
    chipIdInput.closest = () => mockTrackForm;
    chipPhoneInput.closest = () => mockTrackForm;
    chipPhoneInput.focus = () => { phoneFocused = true; };
    const chipStorage = makeStorage({
        streetfood_recent_orders: JSON.stringify([{ id: 77, toko: 'Toko Chip', total: 12000, created_at: '15 Dec 2026, 12:00' }]),
    });
    const chipCtx = vm.createContext({
        localStorage: chipStorage,
        setTimeout,
        clearTimeout,
        window: { addEventListener() {}, location: { href: '' } },
        document: {
            getElementById: id => ({ recentOrdersBox: chipBox, recentOrdersList: chipList, recentOrdersHint: chipHint, id_pesanan: chipIdInput, no_telepon: chipPhoneInput }[id] || null),
            querySelectorAll: () => [],
            createElement: () => makeElement(),
        },
    });
    vm.runInContext(cekScript, chipCtx);
    assert.equal(chipList.children.length, 1);
    assert.equal(chipList.children[0].title, 'Dibuat: 15 Dec 2026, 12:00');
    await chipList.children[0].dispatchEvent('click');
    assert.equal(submittedCount, 0);
    assert.equal(phoneFocused, true);
    assert.equal(chipHint.hidden, false);
    assert.match(chipHint.textContent, /#77/);
    chipPhoneInput.value = '081-234';
    await chipList.children[0].dispatchEvent('click');
    assert.equal(submittedCount, 1);
    assert.equal(chipHint.hidden, true);

    const dashScripts = extractScripts('admin/dashboard.php');
    assert.equal(dashScripts.length, 1);
    const dashBar = makeElement({ id: 'dashboardAutoRefreshBar' });
    const dashText = makeElement({ id: 'dashboardAutoRefreshText' });
    const dashBtn = makeElement({ id: 'toggleDashboardRefreshBtn', textContent: 'Jeda' });
    const dashHoursInput = makeElement({ id: 'quickJamBuka', value: '08:00' });
    const dashSession = makeStorage();
    let dashReloadCount = 0;
    let dashIntervalFn = null;
    const dashCtx = vm.createContext({
        sessionStorage: dashSession,
        setInterval: (fn) => { dashIntervalFn = fn; return 1; },
        window: { location: { reload() { dashReloadCount++; } } },
        document: {
            getElementById: id => ({
                dashboardAutoRefreshBar: dashBar,
                dashboardAutoRefreshText: dashText,
                toggleDashboardRefreshBtn: dashBtn,
            }[id] || null),
            querySelectorAll: sel => (sel === '.dashboard-hours-form input' ? [dashHoursInput] : []),
        },
    });
    const receiptBundleDash = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    vm.runInContext(receiptBundleDash + '\n' + dashScripts[0], dashCtx);
    assert.equal(dashText.textContent, 'Memperbarui ringkasan & pesanan otomatis dalam 30 dtk');
    await dashHoursInput.dispatchEvent('input');
    assert.equal(dashText.textContent, 'Auto-refresh dijeda karena perubahan jam/info toko belum disimpan');
    dashIntervalFn();
    assert.equal(dashReloadCount, 0);
    await dashBtn.dispatchEvent('click');
    assert.equal(dashBtn.textContent, 'Lanjutkan');
    assert.equal(dashSession.getItem('streetfood_dashboard_autorefresh_paused'), '1');
    await dashBtn.dispatchEvent('click');
    assert.equal(dashBtn.textContent, 'Jeda');
    assert.equal(dashSession.getItem('streetfood_dashboard_autorefresh_paused'), null);
    for (let i = 0; i < 30; i++) dashIntervalFn();
    assert.equal(dashReloadCount, 1);

    // Dashboard auto-refresh strips stale success/error query params when URL is available
    const cleanDashCtx = {
        URL,
        sessionStorage: makeStorage(),
        setInterval: (fn) => { cleanDashCtx._tick = fn; return 1; },
        window: { location: { href: 'https://streetfood.example/admin/dashboard.php?success=order_status&error=old', reload() {} } },
        document: {
            getElementById: id => ({
                dashboardAutoRefreshBar: makeElement(),
                dashboardAutoRefreshText: makeElement(),
                toggleDashboardRefreshBtn: makeElement(),
            }[id] || null),
            querySelectorAll: () => [],
        },
    };
    vm.runInNewContext(receiptBundleDash + '\n' + dashScripts[0], cleanDashCtx);
    for (let i = 0; i < 30; i++) cleanDashCtx._tick();
    assert.equal(cleanDashCtx.window.location.href, 'https://streetfood.example/admin/dashboard.php');

    // page_menu.php: #loadAllReviewsLink syncs with active menu filters and active katNav pill stays visible
    const pmRaw = extractScripts('public/page_menu.php')[0]
        .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
        .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
        .replace(/search: [^\n]*/, 'search: "",')
        .replace(/rasa: [^\n]*/, 'rasa: "",')
        .replace(/kat: [^\n]*/, 'kat: 0,')
        .replace(/terlaris: [^\n]*/, 'terlaris: false,')
        .replace(/tersedia: [^\n]*/, 'tersedia: false,')
        .replace(/sort: [^\n]*/, 'sort: "",');
    const pmItem1 = makeElement({
        classes: ['menu-item'],
        dataset: { id: '21', nama: 'Yamin', title: 'yamin', search: 'yamin', rasa: 'manis', katId: '1', harga: '20000', foto: '', available: '1', terlaris: '0', sold: '0', order: '0' },
    });
    const pmItem2 = makeElement({
        classes: ['menu-item'],
        dataset: { id: '22', nama: 'Es Teh', title: 'es teh', search: 'es teh', rasa: 'manis', katId: '3', harga: '5000', foto: '', available: '1', terlaris: '0', sold: '0', order: '1' },
    });
    const pmKatAll = makeElement({ classes: ['kat-nav-item', 'active'], dataset: { kat: '0' } });
    const pmKat1 = makeElement({ classes: ['kat-nav-item'], dataset: { kat: '1' } });
    const pmKat3 = makeElement({ classes: ['kat-nav-item'], dataset: { kat: '3' } });
    const loadAllReviewsLink = makeElement({ id: 'loadAllReviewsLink' });
    loadAllReviewsLink.href = 'page_menu.php?id_toko=2&reviews=all#reviewsSection';
    const pmSearchInput = makeElement({ id: 'searchMenuInput', value: '' });
    const pmIds = {
        cartCount: makeElement(),
        cartItems: makeElement(),
        cartTotal: makeElement(),
        cartTotalDrawer: makeElement(),
        cartClearBtn: makeElement(),
        checkoutButton: makeElement(),
        cartFloat: makeElement(),
        cartItemsList: makeElement(),
        searchMenuInput: pmSearchInput,
        'qty-21': makeElement(),
        'qty-22': makeElement(),
        menuFlatList: makeElement({ hidden: true }),
        menuGroupedList: makeElement({ hidden: false }),
        emptyMenu: makeElement({ hidden: true }),
        visibleMenuCount: makeElement(),
        katNav: makeElement(),
        'kat-list-1': makeElement(),
        'kat-list-3': makeElement(),
        loadAllReviewsLink,
    };
    const pmCtx = {
        localStorage: makeStorage(),
        URLSearchParams,
        setTimeout,
        clearTimeout,
        window: {
            location: { pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' },
            history: { replaceState() {} },
            addEventListener() {},
        },
        document: {
            getElementById: id => pmIds[id] || null,
            querySelector(sel) {
                const m = sel.match(/^\.menu-item\[data-id="(\d+)"\]$/);
                return m ? ([pmItem1, pmItem2].find(i => i.dataset.id === m[1]) || null) : null;
            },
            querySelectorAll(sel) {
                if (sel === '.menu-item') return [pmItem1, pmItem2];
                if (sel === '.kat-nav-item') return [pmKatAll, pmKat1, pmKat3];
                return [];
            },
            addEventListener() {},
        },
    };
    vm.runInNewContext(pmRaw, pmCtx);
    pmSearchInput.value = 'yamin';
    pmSearchInput.dispatchEvent('input');
    pmCtx.selectKategori(3);
    assert.equal(pmKat3.hidden, false);
    assert.match(loadAllReviewsLink.href, /search_menu=yamin/);
    assert.match(loadAllReviewsLink.href, /kategori=3/);
    assert.match(loadAllReviewsLink.href, /reviews=all#reviewsSection$/);

    // index.php: dynamic rasa chips stay synced with .cb-rasa and reset on chip-all
    const idxScript = extractScripts('public/index.php')[0];
    const dynPanelRasa = makeElement({ classes: ['chip-opt', 'cb-rasa'], dataset: { val: 'gurih' } });
    const dynBarRasa = makeElement({ id: 'chip-rasa-gurih', classes: ['fchip'], dataset: { rasaChip: 'gurih' } });
    const idxIds = {
        searchInput: makeElement({ id: 'searchInput', value: '' }),
        searchClear: makeElement({ id: 'searchClear' }),
        sortSelect: makeElement({ id: 'sortSelect', value: '', options: [{ value: '' }] }),
        storesGrid: makeElement({ id: 'storesGrid' }),
        countVisible: makeElement({ id: 'countVisible' }),
        emptyState: makeElement({ id: 'emptyState' }),
        filterDot: makeElement({ id: 'filterDot' }),
        btnFilter: makeElement({ id: 'btnFilter' }),
        'chip-all': makeElement({ id: 'chip-all', classes: ['fchip', 'active'] }),
        'chip-buka': makeElement({ id: 'chip-buka', classes: ['fchip'] }),
        'chip-halal': makeElement({ id: 'chip-halal', classes: ['fchip'] }),
        'chip-rating': makeElement({ id: 'chip-rating', classes: ['fchip'] }),
        'chip-rasa-gurih': dynBarRasa,
    };
    const idxCtx = {
        Intl,
        Date,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        setInterval: () => 0,
        localStorage: makeStorage(),
        window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
        document: {
            getElementById: id => idxIds[id] || null,
            querySelector: () => null,
            querySelectorAll(sel) {
                if (sel === '.cb-rasa') return [dynPanelRasa];
                if (sel === '.fchip[data-rasa-chip]') return [dynBarRasa];
                if (sel === '.fchip') return [idxIds['chip-all'], dynBarRasa];
                return [];
            },
            addEventListener() {},
        },
    };
    vm.runInNewContext(idxScript, idxCtx);
    idxCtx.toggleRasaChip('gurih');
    assert.equal(dynBarRasa.classList.contains('active'), true);
    assert.equal(dynPanelRasa.classList.contains('active'), true);
    idxCtx.toggleChip('all');
    assert.equal(dynBarRasa.classList.contains('active'), false);
    assert.equal(dynPanelRasa.classList.contains('active'), false);

    // admin/pesanan/pesanan.php: .btn-wa-courier upgrades relative courier path in server-rendered WA share URL
    const pesananWaPath = '/public/kurir.php?token=0123456789abcdef0123456789abcdef';
    const pesananWaEl = makeElement({
        classes: ['btn-wa-courier'],
        dataset: { courierPath: pesananWaPath },
    });
    pesananWaEl.href = 'https://wa.me/?text=' + encodeURIComponent(`Pengantaran Pesanan #55 (Warung Rasa) untuk Andi: ${pesananWaPath}\nAlamat: Jl. Gegerkalong Tengah 8`);
    const pesananCtx = {
        URL,
        encodeURIComponent,
        setTimeout,
        setInterval: () => 0,
        sessionStorage: makeStorage(),
        window: { location: { origin: 'https://streetfood.example', reload() {} } },
        document: {
            getElementById: () => null,
            addEventListener() {},
            querySelectorAll(sel) {
                if (sel === '.btn-wa-courier[data-courier-path]') return [pesananWaEl];
                return [];
            },
        },
    };
    vm.runInNewContext(extractScripts('admin/pesanan/pesanan.php')[0], pesananCtx);
    assert.match(decodeURIComponent(pesananWaEl.href), /Alamat: Jl\. Gegerkalong Tengah 8/);

    // admin/auth/users.php: access modal toggle hides and clears store selector for admin role
    const userScript = extractScripts('admin/auth/users.php')[0];
    const modalRoleSel = makeElement({ value: 'toko' });
    const modalStoreGrp = makeElement();
    const modalStoreSel = makeElement({ value: '4' });
    const modalForm = {
        querySelector(sel) {
            if (sel === '[data-access-role]') return modalRoleSel;
            if (sel === '[data-access-store-group]') return modalStoreGrp;
            if (sel === '[data-access-store]') return modalStoreSel;
            return null;
        },
    };
    const usersCtx = {
        document: {
            getElementById: () => null,
            querySelectorAll: sel => (sel === '[data-access-form]' ? [modalForm] : []),
        },
    };
    vm.runInNewContext(userScript, usersCtx);
    assert.equal(modalStoreSel.required, true);
    modalRoleSel.value = 'admin';
    modalRoleSel.dispatchEvent('change');
    assert.equal(modalStoreGrp.style.display, 'none');
    assert.equal(modalStoreSel.required, false);
    assert.equal(modalStoreSel.value, '');

    // index.php: hostile jam/halal URL params do not throw CSS selector SyntaxError in hydrateFromUrl
    const hostileJamBtn = makeElement({ classes: ['chip-opt'], dataset: { jam: '' } });
    const hostileHalalBtn = makeElement({ classes: ['chip-opt'], dataset: { halal: '' } });
    const hostileIds = {
        searchInput: makeElement({ id: 'searchInput', value: '' }),
        searchClear: makeElement({ id: 'searchClear' }),
        sortSelect: makeElement({ id: 'sortSelect', value: '', options: [{ value: '' }] }),
        storesGrid: makeElement({ id: 'storesGrid' }),
        countVisible: makeElement({ id: 'countVisible' }),
        emptyState: makeElement({ id: 'emptyState' }),
        filterDot: makeElement({ id: 'filterDot' }),
        btnFilter: makeElement({ id: 'btnFilter' }),
        'chip-all': makeElement({ id: 'chip-all', classes: ['fchip', 'active'] }),
        'chip-buka': makeElement({ id: 'chip-buka', classes: ['fchip'] }),
        'chip-halal': makeElement({ id: 'chip-halal', classes: ['fchip'] }),
        'chip-rating': makeElement({ id: 'chip-rating', classes: ['fchip'] }),
    };
    const hostileCtx = {
        Intl,
        Date,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        setInterval: () => 0,
        localStorage: makeStorage(),
        window: { location: { pathname: '/public/index.php', search: '?jam=foo"bar&halal="]' }, history: { replaceState() {} }, addEventListener() {} },
        document: {
            getElementById: id => hostileIds[id] || null,
            querySelector(sel) {
                throw new Error('Unexpected querySelector call with: ' + sel);
            },
            querySelectorAll(sel) {
                if (sel === '#jamChips .chip-opt') return [hostileJamBtn];
                if (sel === '#halalChips .chip-opt') return [hostileHalalBtn];
                return [];
            },
            addEventListener() {},
        },
    };
    vm.runInNewContext(idxScript, hostileCtx);
    assert.equal(hostileIds.countVisible.textContent, 0);

    // admin/pesanan/pesanan.php: inline validation blocks Dikirim without courier on Simpan
    const statusSel = makeElement({ value: 'baru' });
    const cancelReasonInput = makeElement({ hidden: true, disabled: true });
    let courierValidityMsg = '';
    const mitraSel = makeElement({ value: '' });
    mitraSel.setCustomValidity = (msg) => { courierValidityMsg = String(msg || ''); };
    let validityReported = 0;
    const statusUpdateForm = makeElement();
    statusUpdateForm.querySelector = (sel) => {
        if (sel === '[data-cancel-reason]') return cancelReasonInput;
        if (sel === 'select[name="id_mitra"]') return mitraSel;
        return null;
    };
    statusUpdateForm.reportValidity = () => { validityReported++; return false; };
    statusSel.closest = () => statusUpdateForm;
    const orderValidationCtx = {
        URL,
        encodeURIComponent,
        setTimeout,
        setInterval: () => 0,
        sessionStorage: makeStorage(),
        window: { location: { origin: 'https://streetfood.example', reload() {} } },
        document: {
            getElementById: () => null,
            addEventListener() {},
            querySelectorAll(sel) {
                if (sel === '[data-status-select]') return [statusSel];
                return [];
            },
        },
    };
    vm.runInNewContext(extractScripts('admin/pesanan/pesanan.php')[0], orderValidationCtx);
    statusSel.value = 'dikirim';
    statusSel.dispatchEvent('change');
    assert.notEqual(courierValidityMsg, '');
    let blockedSubmit = false;
    statusUpdateForm.dispatchEvent('submit', {
        preventDefault() { blockedSubmit = true; },
        submitter: { name: 'save_btn' },
    });
    assert.equal(blockedSubmit, true);
    assert.equal(validityReported, 1);
    mitraSel.value = '3';
    mitraSel.dispatchEvent('change');
    assert.equal(courierValidityMsg, '');
    let allowedSubmit = true;
    statusUpdateForm.dispatchEvent('submit', {
        preventDefault() { allowedSubmit = false; },
        submitter: { name: 'save_btn' },
    });
    assert.equal(allowedSubmit, true);

    // page_menu.php: external storage sync with clean non-empty cart clears stale #cartSyncNotice
    const extPmRaw = extractScripts('public/page_menu.php')[0]
        .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
        .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
        .replace(/search: [^\n]*/, 'search: "",')
        .replace(/rasa: [^\n]*/, 'rasa: "",')
        .replace(/kat: [^\n]*/, 'kat: 0,')
        .replace(/terlaris: [^\n]*/, 'terlaris: false,')
        .replace(/tersedia: [^\n]*/, 'tersedia: false,')
        .replace(/sort: [^\n]*/, 'sort: "",');
    const extItem = makeElement({
        classes: ['menu-item'],
        dataset: { id: '10', nama: 'Mie Yamin', harga: '18000', foto: 'a.jpg', available: '1', katId: '1', search: 'mie yamin', rasa: '', order: '0', sold: '0', terlaris: '0' },
    });
    const extNotice = makeElement({ id: 'cartSyncNotice', hidden: false, textContent: 'Stale sync notice' });
    const extStorage = makeStorage({
        streetfood_cart_toko_2: JSON.stringify({ '10': { nama: 'Mie Yamin', harga: 18000, foto: 'a.jpg', qty: 1 } }),
    });
    const extWinListeners = {};
    const extIds = {
        cartCount: makeElement(),
        cartItems: makeElement(),
        cartTotal: makeElement(),
        cartTotalDrawer: makeElement(),
        cartFloat: makeElement(),
        cartItemsList: makeElement(),
        cartSyncNotice: extNotice,
        'qty-10': makeElement(),
        menuFlatList: makeElement({ hidden: true }),
        menuGroupedList: makeElement({ hidden: false }),
        emptyMenu: makeElement({ hidden: true }),
        visibleMenuCount: makeElement(),
        katNav: makeElement(),
        'kat-list-1': makeElement(),
    };
    const extCtx = {
        localStorage: extStorage,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        window: {
            location: { pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' },
            history: { replaceState() {} },
            addEventListener: (t, fn) => (extWinListeners[t] ||= []).push(fn),
        },
        document: {
            getElementById: id => extIds[id] || null,
            querySelector(sel) {
                const m = sel.match(/^\.menu-item\[data-id="(\d+)"\]$/);
                return m && m[1] === '10' ? extItem : null;
            },
            querySelectorAll: sel => (sel === '.menu-item' ? [extItem] : []),
            addEventListener() {},
        },
    };
    vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8') + '\n' + extPmRaw, extCtx);
    extNotice.hidden = false;
    extWinListeners.storage.forEach(fn => fn({ key: 'streetfood_cart_toko_2' }));
    assert.equal(extNotice.hidden, true);

    // page_menu.php: initial load with #cart hash and empty cart clears stale #cart hash
    const hashClearReplaced = [];
    const hashClearCtx = {
        localStorage: makeStorage(),
        URLSearchParams,
        setTimeout,
        clearTimeout,
        window: {
            location: { pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '#cart' },
            history: { replaceState: (_s, _t, url) => hashClearReplaced.push(url) },
            addEventListener() {},
        },
        document: {
            getElementById: id => extIds[id] || null,
            querySelector: () => null,
            querySelectorAll: () => [],
            addEventListener() {},
        },
    };
    vm.runInNewContext(extPmRaw, hashClearCtx);
    assert.equal(hashClearReplaced.some(u => !String(u).includes('#cart')), true);

    // page_menu.php: favorite button syncs on pageshow/storage and flat sort breaks ties by availability and order
    const favStorage = makeStorage({ streetfood_favorite_stores: JSON.stringify([]) });
    const storeFavIcon = makeElement({ classes: ['fa-regular', 'fa-heart'] });
    const storeFavBtn = makeElement({ id: 'storeFavBtn', classes: [], children: [storeFavIcon] });
    const sortFlatList = makeElement({ id: 'menuFlatList', hidden: true });
    const sortGroupedList = makeElement({ id: 'menuGroupedList', hidden: false });
    const sortItemSoldOut = makeElement({
        classes: ['menu-item'],
        dataset: { id: '31', nama: 'Bakso', title: 'bakso', search: 'bakso', rasa: '', katId: '1', harga: '15000', foto: '', available: '0', terlaris: '0', sold: '0', order: '0' },
    });
    const sortItemAvailA = makeElement({
        classes: ['menu-item'],
        dataset: { id: '32', nama: 'Mie A', title: 'mie a', search: 'mie a', rasa: '', katId: '1', harga: '15000', foto: '', available: '1', terlaris: '0', sold: '0', order: '1' },
    });
    const sortItemAvailB = makeElement({
        classes: ['menu-item'],
        dataset: { id: '33', nama: 'Mie B', title: 'mie b', search: 'mie b', rasa: '', katId: '1', harga: '15000', foto: '', available: '1', terlaris: '0', sold: '0', order: '2' },
    });
    const sortWinListeners = {};
    const sortIds = {
        ...extIds,
        storeFavBtn,
        menuFlatList: sortFlatList,
        menuGroupedList: sortGroupedList,
        menuSortSelect: makeElement({ id: 'menuSortSelect', value: '' }),
        'qty-31': makeElement(),
        'qty-32': makeElement(),
        'qty-33': makeElement(),
    };
    const sortCtx = {
        localStorage: favStorage,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        window: {
            location: { pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' },
            history: { replaceState() {} },
            addEventListener: (t, fn) => (sortWinListeners[t] ||= []).push(fn),
        },
        document: {
            getElementById: id => sortIds[id] || null,
            querySelector: () => null,
            querySelectorAll: sel => (sel === '.menu-item' ? [sortItemSoldOut, sortItemAvailA, sortItemAvailB] : []),
            addEventListener() {},
        },
    };
    const favReceiptJs = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
    vm.runInNewContext(favReceiptJs + '\n' + extPmRaw, sortCtx);
    assert.equal(storeFavBtn.classList.contains('active'), false);
    favStorage.setItem('streetfood_favorite_stores', JSON.stringify(['2']));
    sortWinListeners.storage.forEach(fn => fn({ key: 'streetfood_favorite_stores' }));
    assert.equal(storeFavBtn.classList.contains('active'), true);
    assert.equal(storeFavBtn.getAttribute('aria-pressed'), 'true');
    favStorage.setItem('streetfood_favorite_stores', JSON.stringify([]));
    sortWinListeners.pageshow.forEach(fn => fn());
    assert.equal(storeFavBtn.classList.contains('active'), false);

    sortCtx.selectSort('harga_asc');
    assert.deepEqual(sortFlatList.children.map(el => el.dataset.id), ['32', '33', '31']);

    // index.php: favorite state and quickFavorit filter sync on storage & pageshow
    const idxFavStorage = makeStorage({ streetfood_favorite_stores: JSON.stringify([]) });
    const idxFavIcon = makeElement({ classes: ['fa-regular', 'fa-heart'] });
    const idxFavBtn = makeElement({ classes: ['store-fav-btn'], dataset: { favId: '7' }, children: [idxFavIcon] });
    const idxFavCard = makeElement({
        classes: ['store-card'],
        dataset: { id: '7', order: '0', title: 'warung', nama: 'warung', halal: '', jamBuka: '00:00:00', jamTutup: '23:59:00', paused: '0', hasAvail: '1', hasNotice: '0', rating: '4.5', reviewCount: '2', minHarga: '10000', kategoriIds: '', mitraIds: '', bayarIds: '', rasa: '' },
    });
    const idxTieCard = makeElement({
        classes: ['store-card'],
        dataset: { id: '8', order: '1', title: 'warung', nama: 'warung', halal: '', jamBuka: '00:00:00', jamTutup: '23:59:00', paused: '0', hasAvail: '1', hasNotice: '0', rating: '4.5', reviewCount: '2', minHarga: '10000', kategoriIds: '', mitraIds: '', bayarIds: '', rasa: '' },
    });
    const idxCardStatus1 = makeElement({ classes: ['card-status'], dataset: { jamBuka: '00:00:00', jamTutup: '23:59:00', paused: '0' } });
    const idxWinListeners = {};
    const idxFavBadge = makeElement({ id: 'favCountBadge', textContent: '0' });
    const idxFavIds = {
        searchInput: makeElement({ id: 'searchInput', value: '' }),
        searchClear: makeElement({ id: 'searchClear' }),
        sortSelect: makeElement({ id: 'sortSelect', value: '', options: [{ value: '' }, { value: 'nama_az' }, { value: 'nama_za' }] }),
        storesGrid: makeElement({ id: 'storesGrid' }),
        countVisible: makeElement({ id: 'countVisible' }),
        emptyState: makeElement({ id: 'emptyState' }),
        filterDot: makeElement({ id: 'filterDot' }),
        btnFilter: makeElement({ id: 'btnFilter' }),
        statBuka: makeElement({ id: 'statBuka', textContent: '0' }),
        favCountBadge: idxFavBadge,
        'chip-all': makeElement({ id: 'chip-all', classes: ['fchip', 'active'] }),
        'chip-buka': makeElement({ id: 'chip-buka', classes: ['fchip'] }),
        'chip-halal': makeElement({ id: 'chip-halal', classes: ['fchip'] }),
        'chip-rating': makeElement({ id: 'chip-rating', classes: ['fchip'] }),
        'chip-favorit': makeElement({ id: 'chip-favorit', classes: ['fchip'] }),
    };
    const idxFavCtx = {
        Intl,
        Date,
        URLSearchParams,
        setTimeout,
        clearTimeout,
        setInterval: () => 0,
        localStorage: idxFavStorage,
        window: {
            location: { pathname: '/public/index.php', search: '' },
            history: { replaceState() {} },
            addEventListener: (t, fn) => (idxWinListeners[t] ||= []).push(fn),
        },
        document: {
            getElementById: id => idxFavIds[id] || null,
            querySelector: () => null,
            querySelectorAll(sel) {
                if (sel === '.store-card') return [idxFavCard, idxTieCard];
                if (sel === '.store-fav-btn[data-fav-id]') return [idxFavBtn];
                if (sel === '.card-status') return [idxCardStatus1];
                return [];
            },
            addEventListener() {},
        },
    };
    vm.runInNewContext(favReceiptJs + '\n' + extractScripts('public/index.php')[0], idxFavCtx);
    assert.equal(idxFavIds.statBuka.textContent, 1);
    idxFavIds.sortSelect.value = 'nama_az';
    idxFavCtx.applyFilters(false);
    assert.deepEqual(idxFavIds.storesGrid.children.map(c => c.dataset.id), ['7', '8']);
    idxFavIds.sortSelect.value = 'nama_za';
    idxFavCtx.applyFilters(false);
    assert.deepEqual(idxFavIds.storesGrid.children.map(c => c.dataset.id), ['7', '8']);
    idxFavIds.sortSelect.value = '';
    idxFavCtx.toggleChip('favorit');
    assert.equal(String(idxFavIds.countVisible.textContent), '0');
    idxFavStorage.setItem('streetfood_favorite_stores', JSON.stringify(['7']));
    idxWinListeners.storage.forEach(fn => fn({ key: 'streetfood_favorite_stores' }));
    assert.equal(idxFavBadge.textContent, '1');
    assert.equal(idxFavBtn.classList.contains('active'), true);
    assert.equal(String(idxFavIds.countVisible.textContent), '1');
    idxFavStorage.setItem('streetfood_favorite_stores', JSON.stringify([]));
    idxCardStatus1.dataset.paused = '1';
    idxWinListeners.pageshow.forEach(fn => fn());
    assert.equal(idxFavIds.statBuka.textContent, 0);
    assert.equal(idxCardStatus1.textContent, '● Tutup Sementara');
    assert.equal(idxFavBadge.textContent, '0');
    assert.equal(String(idxFavIds.countVisible.textContent), '0');

    // page_menu.php: shareStore falls back to clipboard on non-AbortError and ignores AbortError
    const shareLabelEl = makeElement({ textContent: 'Bagikan' });
    const shareBtnEl = makeElement({
        id: 'shareStoreBtn',
        dataset: { storeName: 'Warung Share' },
        children: [shareLabelEl],
    });
    shareBtnEl.querySelector = sel => (sel === 'span' ? shareLabelEl : null);
    let copiedShareUrl = '';
    let shareError = Object.assign(new Error('Share blocked'), { name: 'NotAllowedError' });
    const shareScript = extractScripts('public/page_menu.php')[0]
        .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 5;')
        .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
        .replace(/search: [^\n]*/, 'search: "",')
        .replace(/rasa: [^\n]*/, 'rasa: "",')
        .replace(/kat: [^\n]*/, 'kat: 0,')
        .replace(/terlaris: [^\n]*/, 'terlaris: false,')
        .replace(/tersedia: [^\n]*/, 'tersedia: false,')
        .replace(/sort: [^\n]*/, 'sort: "",');
    const shareIds = {
        shareStoreBtn: shareBtnEl,
        cartCount: makeElement(),
        cartItems: makeElement(),
        cartTotal: makeElement(),
        cartTotalDrawer: makeElement(),
        cartFloat: makeElement(),
    };
    const shareCtx = {
        localStorage: makeStorage(),
        URLSearchParams,
        setTimeout,
        clearTimeout,
        navigator: {
            share: async () => { throw shareError; },
        },
        window: {
            location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '' },
            history: { replaceState() {} },
            addEventListener() {},
            streetfoodCopyText: async (text) => { copiedShareUrl = text; return true; },
        },
        document: {
            title: 'Warung Share',
            getElementById: id => shareIds[id] || null,
            querySelector: () => null,
            querySelectorAll: () => [],
            addEventListener() {},
        },
    };
    vm.runInNewContext(shareScript, shareCtx);
    await shareCtx.shareStore();
    assert.equal(copiedShareUrl, 'https://streetfood.example/public/page_menu.php?id_toko=5');
    assert.equal(shareLabelEl.textContent, 'Tersalin!');

    copiedShareUrl = '';
    shareError = Object.assign(new Error('Cancelled'), { name: 'AbortError' });
    await shareCtx.shareStore();
    assert.equal(copiedShareUrl, '');

    // HTML5 input patterns compile cleanly under Unicode Sets ('v') and 'u' flags
    for (const relPath of ['app/config/security.php', 'public/cek_pesanan.php']) {
        const html = fs.readFileSync(path.join(rootDir, relPath), 'utf8');
        const patterns = [...html.matchAll(/\bpattern="([^"]+)"/g)].map(m => m[1]);
        assert.ok(patterns.length > 0, `${relPath} should define input patterns`);
        patterns.forEach((pat) => {
            assert.doesNotThrow(() => new RegExp(`^(?:${pat})$`, 'v'), `${relPath} pattern invalid in v mode: ${pat}`);
            assert.doesNotThrow(() => new RegExp(`^(?:${pat})$`, 'u'), `${relPath} pattern invalid in u mode: ${pat}`);
        });
    }
    for (const relPath of ['public/checkout.php', 'public/cek_pesanan.php', 'admin/toko/tambah_toko.php', 'admin/toko/edit_toko.php']) {
        const src = fs.readFileSync(path.join(rootDir, relPath), 'utf8');
        assert.ok(src.includes('phone_input_attrs()'), `${relPath} should reuse phone_input_attrs()`);
    }

    // page_menu.php: external empty-cart sync closes open drawer and pageshow syncs starPickerHint
    {
        const starRadio5 = makeElement({ value: '5', checked: true });
        const starHintEl = makeElement({ id: 'starPickerHint', textContent: 'Pilih jumlah bintang' });
        const extDrawer = makeElement({ id: 'cartDrawer', classes: ['show'] });
        const extOverlay = makeElement({ id: 'cartOverlay', classes: ['show'] });
        const extNotice = makeElement({ id: 'cartSyncNotice', hidden: false, textContent: 'stale' });
        const extStore = makeStorage({ streetfood_cart_toko_5: JSON.stringify({ 10: { nama: 'X', harga: 1000, foto: '', qty: 1 } }) });
        const extWinListeners = {};
        const extIds = {
            starPickerHint: starHintEl,
            cartDrawer: extDrawer,
            cartOverlay: extOverlay,
            cartSyncNotice: extNotice,
            cartCount: makeElement(),
            cartItems: makeElement(),
            cartTotal: makeElement(),
            cartTotalDrawer: makeElement(),
            cartFloat: makeElement(),
            cartItemsList: makeElement(),
        };
        const extCtx = {
            localStorage: extStore,
            URLSearchParams,
            setTimeout,
            clearTimeout,
            window: {
                location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '#cart' },
                history: { replaceState(_s, _t, u) { extCtx.window.location.hash = u.includes('#') ? u.slice(u.indexOf('#')) : ''; } },
                addEventListener: (t, fn) => (extWinListeners[t] ||= []).push(fn),
            },
            document: {
                getElementById: id => extIds[id] || null,
                querySelector: () => null,
                querySelectorAll: sel => (sel === '.star-picker input[name="rating"]' ? [starRadio5] : []),
                addEventListener() {},
            },
        };
        vm.runInNewContext(shareScript, extCtx);
        assert.equal(starHintEl.textContent, '5 - Sangat bagus');
        extStore.removeItem('streetfood_cart_toko_5');
        extWinListeners.pageshow.forEach(fn => fn());
        assert.equal(extDrawer.classList.contains('show'), false);
        assert.equal(extOverlay.classList.contains('show'), false);
        assert.equal(extNotice.hidden, true);
        assert.equal(extCtx.window.location.hash, '');
    }

    // pesanan.php: quick_status submit clears stale customValidity on id_mitra select
    {
        const qStatusSel = makeElement({ value: 'dikirim' });
        let qCustomValidity = '';
        const qMitraSel = makeElement({ value: '' });
        qMitraSel.setCustomValidity = (msg) => { qCustomValidity = msg; };
        const qForm = makeElement();
        qForm.querySelector = sel => (sel === 'select[name="id_mitra"]' ? qMitraSel : null);
        qStatusSel.closest = sel => (sel === 'form' ? qForm : null);
        const pesananRaw = extractScripts('admin/pesanan/pesanan.php')[0].replace(/<\?=[\s\S]*?\?>/g, '""');
        vm.runInNewContext(pesananRaw, {
            window: { location: { origin: 'https://streetfood.example', href: 'https://streetfood.example/admin/pesanan/pesanan.php' }, addEventListener() {} },
            document: {
                getElementById: () => null,
                querySelectorAll: sel => (sel === '[data-status-select]' ? [qStatusSel] : []),
                addEventListener() {},
            },
            setInterval: () => 0,
            URL,
        });
        assert.ok(qCustomValidity !== '');
        let qPrevented = false;
        qForm.dispatchEvent('submit', { submitter: { name: 'quick_status' }, preventDefault() { qPrevented = true; } });
        assert.equal(qPrevented, false);
        assert.equal(qCustomValidity, '');
    }

    // footer.php: double-submit guard locks valid action forms and skips defaultPrevented submits
    {
        const footerScript = extractScripts('app/views/layout/footer.php')[0];
        const submitBtn = makeElement({ style: {} });
        const actionForm = makeElement({ dataset: {} });
        actionForm.querySelectorAll = () => [submitBtn];
        const invalidForm = makeElement({ dataset: {} });
        invalidForm.querySelectorAll = () => [];
        const footerWinListeners = {};

        vm.runInNewContext(footerScript, {
            window: { addEventListener: (t, fn) => (footerWinListeners[t] ||= []).push(fn) },
            document: {
                querySelectorAll: () => [actionForm, invalidForm],
            },
        });

        invalidForm.dispatchEvent('submit', { defaultPrevented: true, preventDefault() {} });
        assert.equal(invalidForm.dataset.submitting, undefined);

        let preventedFirst = false;
        actionForm.dispatchEvent('submit', { defaultPrevented: false, submitter: submitBtn, preventDefault() { preventedFirst = true; } });
        assert.equal(preventedFirst, false);
        assert.equal(actionForm.dataset.submitting, '1');
        assert.equal(submitBtn.style.opacity, '0.65');

        let preventedSecond = false;
        actionForm.dispatchEvent('submit', { defaultPrevented: false, submitter: submitBtn, preventDefault() { preventedSecond = true; } });
        assert.equal(preventedSecond, true);

        (footerWinListeners.pageshow || []).forEach(fn => fn());
        assert.equal(actionForm.dataset.submitting, undefined);
        assert.equal(submitBtn.style.opacity, '');
        assert.ok(footerScript.includes('proses_user.php') && footerScript.includes('update_hours.php') && footerScript.includes('hapus_'));
    }

    // page_menu.php: cart drawer renders utensil fallback icon when foto is empty or broken
    {
        const cartListEl = makeElement({ id: 'cartItemsList' });
        const menuEl1 = makeElement({ classes: ['menu-item'], dataset: { id: '1', nama: 'Menu Tanpa Foto', harga: '10000', foto: '', available: '1' } });
        const menuEl2 = makeElement({ classes: ['menu-item'], dataset: { id: '2', nama: 'Menu Dengan Foto', harga: '15000', foto: 'assets/images/makanan/x.jpg', available: '1' } });
        const cartCtx = {
            localStorage: makeStorage({
                streetfood_cart_toko_5: JSON.stringify({
                    1: { nama: 'Menu Tanpa Foto', harga: 10000, foto: '', qty: 1 },
                    2: { nama: 'Menu Dengan Foto', harga: 15000, foto: 'assets/images/makanan/x.jpg', qty: 2 },
                }),
            }),
            URLSearchParams,
            setTimeout,
            clearTimeout,
            window: {
                location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '' },
                history: { replaceState() {} },
                addEventListener() {},
            },
            document: {
                getElementById: id => ({
                    cartItemsList: cartListEl,
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    cartFloat: makeElement(),
                    menuFlatList: makeElement({ id: 'menuFlatList', hidden: true }),
                    menuGroupedList: makeElement({ id: 'menuGroupedList', hidden: false }),
                    'qty-1': makeElement(),
                    'qty-2': makeElement(),
                }[id] || null),
                querySelector: () => null,
                querySelectorAll: sel => (sel === '.menu-item' ? [menuEl1, menuEl2] : []),
                addEventListener() {},
            },
        };
        vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8') + '\n' + shareScript, cartCtx);
        cartCtx.renderCartDrawer();
        assert.ok(cartListEl.innerHTML.includes('<div class="cart-item-img"><i class="fas fa-utensils" aria-hidden="true"></i></div>'));
        assert.ok(cartListEl.innerHTML.includes('onerror="this.parentElement.innerHTML='));
    }

    // receipt.js: reorder preserves existing cart foto when incoming foto is blank
    {
        const receiptRaw = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
        const reorderEl = makeElement({
            id: 'reorderBtn',
            dataset: {
                storeId: '7',
                items: JSON.stringify({ 55: { nama: 'Seblak', harga: 12000, foto: '', qty: 1 } }),
            },
        });
        const rStore = makeStorage({
            streetfood_cart_toko_7: JSON.stringify({
                55: { nama: 'Seblak', harga: 12000, foto: 'assets/images/makanan/seblak.jpg', qty: 2 },
            }),
        });
        const rCtx = {
            localStorage: rStore,
            setTimeout,
            clearTimeout,
            window: { location: { origin: 'https://streetfood.example', href: '' } },
            document: {
                getElementById: id => (id === 'reorderBtn' ? reorderEl : null),
                querySelectorAll: () => [],
            },
        };
        vm.runInNewContext(receiptRaw, rCtx);
        reorderEl.dispatchEvent('click');
        const savedCart = JSON.parse(rStore.getItem('streetfood_cart_toko_7'));
        assert.equal(savedCart['55'].qty, 3);
        assert.equal(savedCart['55'].foto, 'assets/images/makanan/seblak.jpg');
    }

    // cek_pesanan.php & kurir.php: auto-refresh pause persists in sessionStorage across reloads
    {
        const cekRaw = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
            + '\n' + extractScripts('public/cek_pesanan.php')[0].replace(/<\?=[\s\S]*?\?>/g, 'null');
        const cekSess = makeStorage();
        const cekAutoBar = makeElement({ id: 'trackAutoRefreshBar', dataset: { orderId: '42' } });
        const cekAutoText = makeElement({ id: 'trackAutoRefreshText' });
        const cekAutoBtn = makeElement({ id: 'toggleAutoRefreshBtn' });
        const runCek = () => vm.runInNewContext(cekRaw, {
            localStorage: makeStorage(),
            sessionStorage: cekSess,
            setTimeout: () => 1,
            clearTimeout() {},
            window: { location: { href: '' }, addEventListener() {} },
            document: {
                getElementById: id => ({
                    trackAutoRefreshBar: cekAutoBar,
                    trackAutoRefreshText: cekAutoText,
                    toggleAutoRefreshBtn: cekAutoBtn,
                    recentOrdersBox: makeElement({ hidden: true }),
                    recentOrdersList: makeElement(),
                }[id] || null),
                querySelectorAll: () => [],
            },
        });
        runCek();
        assert.equal(cekAutoBtn.textContent, 'Jeda');
        cekAutoBtn.dispatchEvent('click');
        assert.equal(cekSess.getItem('streetfood_track_autorefresh_paused'), '1');
        assert.equal(cekAutoBtn.textContent, 'Lanjutkan');
        runCek();
        assert.equal(cekAutoBtn.textContent, 'Lanjutkan');
        assert.equal(cekAutoText.textContent, 'Pembaruan otomatis dijeda');

        const kurirRaw = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
            + '\n' + extractScripts('public/kurir.php')[0].replace(/<\?=[\s\S]*?\?>/g, '""');
        const kurirSess = makeStorage({ streetfood_courier_autorefresh_paused: '1' });
        const kurirBar = makeElement({ id: 'courierAutoRefreshBar', dataset: { refreshUrl: 'kurir.php?token=abc' } });
        const kurirText = makeElement({ id: 'courierAutoRefreshText' });
        const kurirBtn = makeElement({ id: 'toggleCourierRefreshBtn' });
        vm.runInNewContext(kurirRaw, {
            sessionStorage: kurirSess,
            setTimeout: () => 1,
            clearTimeout() {},
            window: { location: { href: '' }, addEventListener() {} },
            document: {
                getElementById: id => ({
                    courierAutoRefreshBar: kurirBar,
                    courierAutoRefreshText: kurirText,
                    toggleCourierRefreshBtn: kurirBtn,
                }[id] || null),
                querySelectorAll: () => [],
            },
        });
        assert.equal(kurirBtn.textContent, 'Lanjutkan');
        assert.equal(kurirText.textContent, 'Pembaruan otomatis dijeda');
        kurirBtn.dispatchEvent('click');
        assert.equal(kurirSess.getItem('streetfood_courier_autorefresh_paused'), null);
        assert.equal(kurirBtn.textContent, 'Jeda');
    }

    // index.php: toggleRasaPanel does not prematurely activate topbar rasa chip before applyFilters
    {
        const panelRasaBtn = makeElement({ classes: ['chip-opt', 'cb-rasa'], dataset: { val: 'pedas' } });
        const topbarRasaChip = makeElement({ id: 'chip-rasa-pedas', classes: ['fchip'], dataset: { rasaChip: 'pedas' } });
        const chipAllEl = makeElement({ id: 'chip-all', classes: ['fchip', 'active'] });
        const rasaIds = {
            searchInput: makeElement({ id: 'searchInput', value: '' }),
            searchClear: makeElement({ id: 'searchClear' }),
            sortSelect: makeElement({ id: 'sortSelect', value: '', options: [{ value: '' }] }),
            storesGrid: makeElement({ id: 'storesGrid' }),
            countVisible: makeElement({ id: 'countVisible' }),
            emptyState: makeElement({ id: 'emptyState' }),
            filterDot: makeElement({ id: 'filterDot' }),
            btnFilter: makeElement({ id: 'btnFilter' }),
            statBuka: makeElement({ id: 'statBuka' }),
            favCountBadge: makeElement({ id: 'favCountBadge' }),
            'chip-all': chipAllEl,
            'chip-rasa-pedas': topbarRasaChip,
        };
        const rasaCtx = {
            Intl,
            Date,
            URLSearchParams,
            setTimeout,
            clearTimeout,
            setInterval: () => 0,
            localStorage: makeStorage(),
            window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                getElementById: id => rasaIds[id] || null,
                querySelector: () => null,
                querySelectorAll(sel) {
                    if (sel === '.cb-rasa') return [panelRasaBtn];
                    if (sel === '.cb-rasa.active') return panelRasaBtn.classList.contains('active') ? [panelRasaBtn] : [];
                    if (sel === '.fchip[data-rasa-chip]') return [topbarRasaChip];
                    return [];
                },
                addEventListener() {},
            },
        };
        vm.runInNewContext(extractScripts('public/index.php')[0], rasaCtx);
        rasaCtx.toggleRasaPanel(panelRasaBtn);
        assert.equal(panelRasaBtn.classList.contains('active'), true);
        assert.equal(topbarRasaChip.classList.contains('active'), false);
        assert.equal(chipAllEl.classList.contains('active'), true);
        rasaCtx.applyFilters(false);
        assert.equal(topbarRasaChip.classList.contains('active'), true);
        assert.equal(chipAllEl.classList.contains('active'), false);
    }

    // page_menu.php: searchMenuClear toggles even when store has zero menu items
    {
        const emptySearchInput = makeElement({ id: 'searchMenuInput', value: '' });
        const emptySearchClear = makeElement({ id: 'searchMenuClear' });
        const emptyPmCtx = {
            URLSearchParams,
            setTimeout,
            clearTimeout,
            localStorage: makeStorage(),
            window: {
                location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' },
                history: { replaceState() {} },
                addEventListener() {},
            },
            document: {
                getElementById: id => ({
                    searchMenuInput: emptySearchInput,
                    searchMenuClear: emptySearchClear,
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    cartFloat: makeElement(),
                    cartItemsList: makeElement(),
                }[id] || null),
                querySelector: () => null,
                querySelectorAll: () => [],
                addEventListener() {},
            },
        };
        const pmSrc = extractScripts('public/page_menu.php')[0]
            .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
            .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
            .replace(/search: [^\n]*/, 'search: "",')
            .replace(/rasa: [^\n]*/, 'rasa: "",')
            .replace(/kat: [^\n]*/, 'kat: 0,')
            .replace(/terlaris: [^\n]*/, 'terlaris: false,')
            .replace(/tersedia: [^\n]*/, 'tersedia: false,')
            .replace(/sort: [^\n]*/, 'sort: "",');
        vm.runInNewContext(pmSrc, emptyPmCtx);
        emptySearchInput.value = 'bakso';
        emptySearchInput.dispatchEvent('input');
        assert.equal(emptySearchClear.classList.contains('show'), true);
        emptySearchClear.dispatchEvent('click');
        assert.equal(emptySearchClear.classList.contains('show'), false);
    }

    // CSS & layout assertions: review-trend-delta styled, duplicate .topbar removed, header form.css uses asset_version()
    {
        const cssText = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
        assert.match(cssText, /\.review-trend-delta\s*\{/);
        assert.match(cssText, /\.review-trend-delta\.is-up\s*\{/);
        assert.match(cssText, /\.review-trend-delta\.is-down\s*\{/);
        assert.equal((cssText.match(/^\.topbar\s*\{/gm) || []).length, 1);
        assert.equal((cssText.match(/^\.status-buka\s*\{/gm) || []).length, 1);
        const headerPhp = fs.readFileSync(path.join(rootDir, 'app/views/layout/header.php'), 'utf8');
        assert.match(headerPhp, /form\.css\?v='\s*\.\s*asset_version\(\)/);
        const bulkStatusPhp = fs.readFileSync(path.join(rootDir, 'admin/pesanan/bulk_status.php'), 'utf8');
        assert.match(bulkStatusPhp, /FOR UPDATE/);
    }

    // index.php: filter dialog focus, aria-expanded, body overflow, and active panel count badge
    {
        let filterTriggerFocused = false;
        let filterCloseFocused = false;
        const filterCloseBtn = makeElement({ classes: ['close-btn'] });
        filterCloseBtn.focus = () => { filterCloseFocused = true; };
        const filterPanelEl = makeElement({ id: 'filterPanel' });
        filterPanelEl.querySelector = sel => (sel === '.close-btn' ? filterCloseBtn : null);
        const filterOverlayEl = makeElement({ id: 'overlay' });
        const btnFilterEl = makeElement({ id: 'btnFilter' });
        btnFilterEl.focus = () => { filterTriggerFocused = true; };
        const filterDotEl = makeElement({ id: 'filterDot' });
        const halalChip = makeElement({ classes: ['chip-opt'], dataset: { halal: 'tersertifikasi' } });
        const panelRasa = makeElement({ classes: ['chip-opt', 'cb-rasa'], dataset: { val: 'pedas' } });
        const dlgBody = { style: { overflow: '' } };
        const dlgIds = {
            searchInput: makeElement({ id: 'searchInput', value: '' }),
            searchClear: makeElement({ id: 'searchClear' }),
            sortSelect: makeElement({ id: 'sortSelect', value: '', options: [{ value: '' }] }),
            storesGrid: makeElement({ id: 'storesGrid' }),
            countVisible: makeElement({ id: 'countVisible' }),
            emptyState: makeElement({ id: 'emptyState' }),
            filterDot: filterDotEl,
            btnFilter: btnFilterEl,
            filterPanel: filterPanelEl,
            overlay: filterOverlayEl,
            statBuka: makeElement({ id: 'statBuka' }),
            favCountBadge: makeElement({ id: 'favCountBadge' }),
            'chip-all': makeElement({ id: 'chip-all', classes: ['fchip', 'active'] }),
        };
        const dlgCtx = {
            Intl,
            Date,
            URLSearchParams,
            setTimeout,
            clearTimeout,
            setInterval: () => 0,
            localStorage: makeStorage(),
            window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                body: dlgBody,
                getElementById: id => dlgIds[id] || null,
                querySelector: () => null,
                querySelectorAll(sel) {
                    if (sel === '.cb-rasa') return [panelRasa];
                    if (sel === '.cb-rasa.active') return panelRasa.classList.contains('active') ? [panelRasa] : [];
                    return [];
                },
                addEventListener() {},
            },
        };
        vm.runInNewContext(extractScripts('public/index.php')[0], dlgCtx);
        dlgCtx.closeFilter();
        assert.equal(filterTriggerFocused, false);
        dlgCtx.openFilter();
        assert.equal(filterPanelEl.classList.contains('show'), true);
        assert.equal(filterOverlayEl.classList.contains('show'), true);
        assert.equal(btnFilterEl.getAttribute('aria-expanded'), 'true');
        assert.equal(dlgBody.style.overflow, 'hidden');
        assert.equal(filterCloseFocused, true);
        dlgCtx.closeFilter();
        assert.equal(filterPanelEl.classList.contains('show'), false);
        assert.equal(btnFilterEl.getAttribute('aria-expanded'), 'false');
        assert.equal(dlgBody.style.overflow, '');
        assert.equal(filterTriggerFocused, true);

        dlgCtx.setHalal(halalChip, 'tersertifikasi');
        dlgCtx.toggleRasaPanel(panelRasa);
        dlgCtx.applyFilters(false);
        assert.equal(filterDotEl.classList.contains('show'), true);
        assert.equal(filterDotEl.textContent, '2');
        dlgCtx.resetFilter();
        assert.equal(filterDotEl.classList.contains('show'), false);
        assert.equal(filterDotEl.textContent, '');
    }

    // page_menu.php: cart drawer focus management, aria-expanded, and scroll lock
    {
        let cartTriggerFocused = false;
        let cartCloseFocused = false;
        const cartCloseBtn = makeElement({ classes: ['cart-close'] });
        cartCloseBtn.focus = () => { cartCloseFocused = true; };
        const cartDrawerEl = makeElement({ id: 'cartDrawer' });
        cartDrawerEl.querySelector = sel => (sel === '.cart-close' ? cartCloseBtn : null);
        const cartOverlayEl = makeElement({ id: 'cartOverlay' });
        const cartFloatEl = makeElement({ id: 'cartFloat' });
        cartFloatEl.focus = () => { cartTriggerFocused = true; };
        const cartBody = { style: { overflow: '' } };
        const cartDlgStorage = makeStorage({
            streetfood_cart_toko_2: JSON.stringify({ 1: { nama: 'Seblak', harga: 15000, foto: '', qty: 1 } }),
        });
        const cartMenuItem = makeElement({ dataset: { id: '1', nama: 'Seblak', harga: '15000', foto: '', available: '1', katId: '1' } });
        const cartDlgCtx = {
            URLSearchParams,
            setTimeout,
            clearTimeout,
            localStorage: cartDlgStorage,
            window: {
                location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' },
                history: { replaceState() {} },
                addEventListener() {},
            },
            document: {
                body: cartBody,
                getElementById: id => ({
                    cartDrawer: cartDrawerEl,
                    cartOverlay: cartOverlayEl,
                    cartFloat: cartFloatEl,
                    cartItemsList: makeElement(),
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    menuFlatList: makeElement(),
                    menuGroupedList: makeElement(),
                }[id] || null),
                querySelector: () => null,
                querySelectorAll: sel => (sel === '.menu-item' ? [cartMenuItem] : []),
                addEventListener() {},
            },
        };
        const cartPmSrc = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
            + '\n' + extractScripts('public/page_menu.php')[0]
            .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
            .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
            .replace(/search: [^\n]*/, 'search: "",')
            .replace(/rasa: [^\n]*/, 'rasa: "",')
            .replace(/kat: [^\n]*/, 'kat: 0,')
            .replace(/terlaris: [^\n]*/, 'terlaris: false,')
            .replace(/tersedia: [^\n]*/, 'tersedia: false,')
            .replace(/sort: [^\n]*/, 'sort: "",');
        vm.runInNewContext(cartPmSrc, cartDlgCtx);
        cartDlgCtx.closeCart();
        assert.equal(cartTriggerFocused, false);
        cartDlgCtx.openCart();
        assert.equal(cartDrawerEl.classList.contains('show'), true);
        assert.equal(cartFloatEl.getAttribute('aria-expanded'), 'true');
        assert.equal(cartBody.style.overflow, 'hidden');
        assert.equal(cartCloseFocused, true);
        cartDlgCtx.closeCart();
        assert.equal(cartDrawerEl.classList.contains('show'), false);
        assert.equal(cartFloatEl.getAttribute('aria-expanded'), 'false');
        assert.equal(cartBody.style.overflow, '');
        assert.equal(cartTriggerFocused, true);
    }

    // login.php & footer.php: password visibility toggle updates type, aria attributes, and icon
    {
        const pwInput = makeElement({ id: 'password' });
        pwInput.type = 'password';
        const pwIcon = makeElement();
        pwIcon.className = 'bi bi-eye';
        const pwBtn = makeElement({ dataset: { togglePassword: 'password' } });
        pwBtn.querySelector = sel => (sel === 'i' ? pwIcon : null);
        const loginScript = extractScripts('admin/auth/login.php')[0];
        vm.runInNewContext(loginScript, {
            document: {
                getElementById: id => (id === 'password' ? pwInput : null),
                querySelectorAll: sel => (sel === '[data-toggle-password]' ? [pwBtn] : []),
            },
        });
        pwBtn.dispatchEvent('click');
        assert.equal(pwInput.type, 'text');
        assert.equal(pwBtn.getAttribute('aria-pressed'), 'true');
        assert.equal(pwBtn.getAttribute('aria-label'), 'Sembunyikan password');
        assert.equal(pwIcon.className, 'bi bi-eye-slash');
        pwBtn.dispatchEvent('click');
        assert.equal(pwInput.type, 'password');
        assert.equal(pwBtn.getAttribute('aria-pressed'), 'false');
        assert.equal(pwBtn.getAttribute('aria-label'), 'Tampilkan password');
        assert.equal(pwIcon.className, 'bi bi-eye');

        const adminPwInput = makeElement({ id: 'new_password' });
        adminPwInput.type = 'password';
        const adminPwIcon = makeElement();
        adminPwIcon.className = 'fa-regular fa-eye';
        const adminPwBtn = makeElement({ dataset: { togglePassword: 'new_password' } });
        adminPwBtn.querySelector = sel => (sel === 'i' ? adminPwIcon : null);
        const footerScript = extractScripts('app/views/layout/footer.php')[0];
        vm.runInNewContext(footerScript, {
            window: { addEventListener() {} },
            document: {
                getElementById: id => (id === 'new_password' ? adminPwInput : null),
                querySelectorAll: sel => (sel === '[data-toggle-password]' ? [adminPwBtn] : []),
            },
        });
        adminPwBtn.dispatchEvent('click');
        assert.equal(adminPwInput.type, 'text');
        assert.equal(adminPwIcon.className, 'fa-regular fa-eye-slash');
    }

    // index.php: cancelling filterPanel reverts unapplied panel edits and blocks '/' search shortcut while open
    {
        const halalDefaultChip = makeElement({ classes: ['chip-opt', 'active'], dataset: { halal: '' } });
        const halalCertChip = makeElement({ classes: ['chip-opt'], dataset: { halal: 'tersertifikasi' } });
        const hargaDefaultChip = makeElement({ classes: ['chip-opt', 'active'], dataset: { harga: '0' } });
        const harga5kChip = makeElement({ classes: ['chip-opt'], dataset: { harga: '5000' } });
        const panelEl = makeElement({ id: 'filterPanel' });
        const searchEl = makeElement({ id: 'searchInput', value: '' });
        let searchFocused = false;
        searchEl.focus = () => { searchFocused = true; };
        const storeCard = makeElement({
            classes: ['store-card'],
            dataset: {
                id: '10',
                order: '0',
                title: 'warung nonhalal',
                nama: 'warung nonhalal',
                halal: 'non halal',
                jamBuka: '00:00:00',
                jamTutup: '00:00:00',
                paused: '0',
                minHarga: '12000',
                rating: '4.5',
                reviewCount: '3',
            },
        });
        const cancelDocListeners = {};
        const cancelIds = {
            searchInput: searchEl,
            searchClear: makeElement({ id: 'searchClear' }),
            sortSelect: makeElement({ id: 'sortSelect', value: '', options: [{ value: '' }] }),
            storesGrid: makeElement({ id: 'storesGrid' }),
            countVisible: makeElement({ id: 'countVisible' }),
            emptyState: makeElement({ id: 'emptyState' }),
            filterDot: makeElement({ id: 'filterDot' }),
            btnFilter: makeElement({ id: 'btnFilter' }),
            filterPanel: panelEl,
            overlay: makeElement({ id: 'overlay' }),
            statBuka: makeElement({ id: 'statBuka' }),
            favCountBadge: makeElement({ id: 'favCountBadge' }),
            'chip-all': makeElement({ id: 'chip-all', classes: ['fchip', 'active'] }),
            'chip-buka': makeElement({ id: 'chip-buka', classes: ['fchip'] }),
        };
        const cancelCtx = {
            Intl,
            Date,
            URLSearchParams,
            setTimeout,
            clearTimeout,
            setInterval: () => 0,
            localStorage: makeStorage(),
            window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                body: { style: { overflow: '' } },
                getElementById: id => cancelIds[id] || null,
                querySelector: () => null,
                querySelectorAll(sel) {
                    if (sel === '.store-card') return [storeCard];
                    if (sel === '#halalChips .chip-opt') return [halalDefaultChip, halalCertChip];
                    if (sel === '#hargaChips .chip-opt') return [hargaDefaultChip, harga5kChip];
                    return [];
                },
                addEventListener(type, fn) { (cancelDocListeners[type] ||= []).push(fn); },
            },
        };
        vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8'), cancelCtx);
        vm.runInNewContext(extractScripts('public/index.php')[0], cancelCtx);
        cancelCtx.openFilter();
        assert.equal(panelEl.getAttribute('aria-hidden'), 'false');
        cancelDocListeners.keydown.forEach(fn => fn({ key: '/', ctrlKey: false, metaKey: false, altKey: false, target: {}, preventDefault() {} }));
        assert.equal(searchFocused, false);
        cancelCtx.setHalal(halalCertChip, 'tersertifikasi');
        cancelCtx.setHarga(harga5kChip, 5000);
        cancelCtx.closeFilter();
        assert.equal(panelEl.getAttribute('aria-hidden'), 'true');
        assert.equal(halalDefaultChip.classList.contains('active'), true);
        assert.equal(halalCertChip.classList.contains('active'), false);
        assert.equal(hargaDefaultChip.classList.contains('active'), true);
        assert.equal(harga5kChip.classList.contains('active'), false);
        cancelCtx.toggleChip('buka');
        assert.equal(cancelIds.countVisible.textContent, 1);
    }

    // page_menu.php: empty cart keeps cartFloat untabbable & hidden, and '/' shortcut is ignored while cartDrawer is open
    {
        const cartFloatEl = makeElement({ id: 'cartFloat' });
        const cartDrawerEl = makeElement({ id: 'cartDrawer' });
        const searchMenuEl = makeElement({ id: 'searchMenuInput', value: '' });
        let menuSearchFocused = false;
        searchMenuEl.focus = () => { menuSearchFocused = true; };
        const pmDocListeners = {};
        const pmCtx = {
            URLSearchParams,
            setTimeout,
            clearTimeout,
            localStorage: makeStorage(),
            window: {
                location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' },
                history: { replaceState() {} },
                addEventListener() {},
            },
            document: {
                body: { style: { overflow: '' } },
                getElementById: id => ({
                    cartDrawer: cartDrawerEl,
                    cartOverlay: makeElement(),
                    cartFloat: cartFloatEl,
                    cartItemsList: makeElement(),
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    searchMenuInput: searchMenuEl,
                }[id] || null),
                querySelector: () => null,
                querySelectorAll: () => [],
                addEventListener(type, fn) { (pmDocListeners[type] ||= []).push(fn); },
            },
        };
        const pmSrc = extractScripts('public/page_menu.php')[0]
            .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
            .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
            .replace(/search: [^\n]*/, 'search: "",')
            .replace(/rasa: [^\n]*/, 'rasa: "",')
            .replace(/kat: [^\n]*/, 'kat: 0,')
            .replace(/terlaris: [^\n]*/, 'terlaris: false,')
            .replace(/tersedia: [^\n]*/, 'tersedia: false,')
            .replace(/sort: [^\n]*/, 'sort: "",');
        vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8'), pmCtx);
        vm.runInNewContext(pmSrc, pmCtx);
        assert.equal(cartFloatEl.tabIndex, -1);
        assert.equal(cartFloatEl.getAttribute('aria-hidden'), 'true');
        pmCtx.openCart();
        assert.equal(cartDrawerEl.getAttribute('aria-hidden'), 'false');
        pmDocListeners.keydown.forEach(fn => fn({ key: '/', ctrlKey: false, metaKey: false, altKey: false, target: {}, preventDefault() {} }));
        assert.equal(menuSearchFocused, false);
        pmCtx.closeCart();
        assert.equal(cartDrawerEl.getAttribute('aria-hidden'), 'true');
    }

    // users.php: hidden.bs.modal resets unsubmitted access form & password toggle state
    {
        const userSrc = extractScripts('admin/auth/users.php')[0];
        const roleSel = makeElement({ value: 'toko' });
        const storeGrp = makeElement();
        const storeSel = makeElement({ value: '4' });
        let resetCalled = false;
        const accessForm = {
            reset() {
                resetCalled = true;
                roleSel.value = 'toko';
                storeSel.value = '4';
            },
            querySelector(sel) {
                if (sel === '[data-access-role]') return roleSel;
                if (sel === '[data-access-store-group]') return storeGrp;
                if (sel === '[data-access-store]') return storeSel;
                return null;
            },
        };
        const pwInput = makeElement({ id: 'new_password_2' });
        pwInput.type = 'text';
        const pwIcon = makeElement();
        pwIcon.className = 'fa-regular fa-eye-slash';
        const pwBtn = makeElement({ dataset: { togglePassword: 'new_password_2' } });
        pwBtn.setAttribute('aria-pressed', 'true');
        pwBtn.querySelector = sel => (sel === 'i' ? pwIcon : null);
        const modalEl = makeElement({ classes: ['modal'] });
        modalEl.querySelector = sel => (sel === 'form' ? accessForm : null);
        modalEl.querySelectorAll = sel => (sel === '[data-toggle-password]' ? [pwBtn] : []);
        vm.runInNewContext(userSrc, {
            document: {
                getElementById: id => (id === 'new_password_2' ? pwInput : null),
                querySelectorAll(sel) {
                    if (sel === '[data-access-form]') return [accessForm];
                    if (sel === '.modal') return [modalEl];
                    return [];
                },
            },
        });
        roleSel.value = 'admin';
        roleSel.dispatchEvent('change');
        assert.equal(storeSel.value, '');
        modalEl.dispatchEvent('hidden.bs.modal');
        assert.equal(resetCalled, true);
        assert.equal(storeGrp.style.display, '');
        assert.equal(storeSel.required, true);
        assert.equal(storeSel.value, '4');
        assert.equal(pwInput.type, 'password');
        assert.equal(pwBtn.getAttribute('aria-pressed'), 'false');
        assert.equal(pwIcon.className, 'fa-regular fa-eye');
    }

    // cek_pesanan.php: self-cancel form focuses reason on open, resets input/chips & restores focus on dismiss/Escape
    {
        const toggleCancelBtn = makeElement({ id: 'toggleSelfCancelBtn' });
        const closeCancelBtn = makeElement({ id: 'closeSelfCancelBtn' });
        const selfCancelForm = makeElement({ id: 'selfCancelForm', hidden: true });
        const reasonInput = makeElement({ id: 'selfCancelReason', value: '' });
        const chip1 = makeElement({ classes: ['cancel-reason-chip'], dataset: { reason: 'Salah pilih menu' } });
        let focusedTarget = null;
        toggleCancelBtn.focus = () => { focusedTarget = 'toggle'; };
        reasonInput.focus = () => { focusedTarget = 'reason'; };
        const docListeners = {};
        const cekSrc = extractScripts('public/cek_pesanan.php')[0]
            .replace(/const verifiedOrder = [\s\S]*?;/, 'const verifiedOrder = null;');
        vm.runInNewContext(cekSrc, {
            localStorage: makeStorage(),
            sessionStorage: makeStorage(),
            setTimeout,
            clearTimeout,
            window: { location: { href: '' }, addEventListener() {} },
            document: {
                getElementById: id => ({
                    toggleSelfCancelBtn: toggleCancelBtn,
                    closeSelfCancelBtn: closeCancelBtn,
                    selfCancelForm,
                    selfCancelReason: reasonInput,
                }[id] || null),
                querySelectorAll: sel => (sel === '.cancel-reason-chip[data-reason]' ? [chip1] : []),
                addEventListener(type, fn) { (docListeners[type] ||= []).push(fn); },
            },
        });
        toggleCancelBtn.dispatchEvent('click');
        assert.equal(selfCancelForm.hidden, false);
        assert.equal(focusedTarget, 'reason');
        chip1.dispatchEvent('click');
        assert.equal(reasonInput.value, 'Salah pilih menu');
        assert.equal(chip1.classList.contains('is-selected'), true);
        assert.equal(chip1.getAttribute('aria-pressed'), 'true');
        closeCancelBtn.dispatchEvent('click');
        assert.equal(selfCancelForm.hidden, true);
        assert.equal(reasonInput.value, '');
        assert.equal(chip1.classList.contains('is-selected'), false);
        assert.equal(chip1.getAttribute('aria-pressed'), 'false');
        assert.equal(focusedTarget, 'toggle');
        toggleCancelBtn.dispatchEvent('click');
        reasonInput.value = 'Ubah jadwal';
        docListeners.keydown.forEach(fn => fn({ key: 'Escape' }));
        assert.equal(selfCancelForm.hidden, true);
        assert.equal(reasonInput.value, '');
        assert.equal(focusedTarget, 'toggle');
    }

    // index.php & page_menu.php: filter chips sync aria-pressed, category nav syncs aria-current, and whitespace-only forms stay unlocked
    {
        const chipAll = makeElement({ id: 'chip-all', classes: ['fchip', 'active'] });
        const chipBuka = makeElement({ id: 'chip-buka', classes: ['fchip'] });
        const harga0 = makeElement({ classes: ['chip-opt', 'active'], dataset: { harga: '0' } });
        const harga5k = makeElement({ classes: ['chip-opt'], dataset: { harga: '5000' } });
        const ids = {
            'chip-all': chipAll,
            'chip-buka': chipBuka,
            searchInput: makeElement({ value: '' }),
            sortSelect: makeElement({ value: '' }),
            storesGrid: makeElement(),
            countVisible: makeElement(),
            emptyState: makeElement(),
            statBuka: makeElement(),
        };
        const idxCtx = {
            URLSearchParams,
            Intl,
            setTimeout,
            clearTimeout,
            setInterval: () => 1,
            localStorage: makeStorage(),
            window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                getElementById: id => ids[id] || null,
                querySelectorAll(sel) {
                    if (sel === '.fchip, .chip-opt') return [chipAll, chipBuka, harga0, harga5k];
                    if (sel === '#hargaChips .chip-opt') return [harga0, harga5k];
                    return [];
                },
                addEventListener() {},
            },
        };
        vm.runInNewContext(extractScripts('public/index.php')[0], idxCtx);
        assert.equal(chipAll.getAttribute('aria-pressed'), 'true');
        assert.equal(chipBuka.getAttribute('aria-pressed'), 'false');
        idxCtx.toggleChip('buka');
        assert.equal(chipAll.getAttribute('aria-pressed'), 'false');
        assert.equal(chipBuka.getAttribute('aria-pressed'), 'true');
        idxCtx.setHarga(harga5k, 5000);
        assert.equal(harga5k.getAttribute('aria-pressed'), 'true');
        assert.equal(harga0.getAttribute('aria-pressed'), 'false');

        const kat0 = makeElement({ classes: ['kat-nav-item', 'active'], dataset: { kat: '0' }, querySelector: () => makeElement() });
        const kat1 = makeElement({ classes: ['kat-nav-item'], dataset: { kat: '1' }, querySelector: () => makeElement() });
        const rasaAll = makeElement({ classes: ['rasa-chip', 'active'], dataset: { rasa: '' } });
        const chipTersedia = makeElement({ id: 'chipTersedia', classes: ['rasa-chip'] });
        const menuItem1 = makeElement({
            classes: ['menu-item'],
            dataset: { id: '1', nama: 'Mie', title: 'mie', search: 'mie', rasa: '', katId: '1', harga: '10000', available: '1', order: '0' },
        });
        const reviewForm = makeElement({ id: 'reviewForm' });
        const reviewSubmitBtn = makeElement({ id: 'reviewSubmitBtn', textContent: 'Kirim Ulasan' });
        const reviewName = makeElement({ id: 'nama_pengulas', value: '   ' });
        const reviewComment = makeElement({ id: 'komentar', value: 'Enak' });
        let reviewValidity = '';
        let reviewReportCalled = false;
        reviewName.setCustomValidity = msg => { reviewValidity = msg; };
        reviewComment.setCustomValidity = () => {};
        reviewForm.reportValidity = () => { reviewReportCalled = true; };
        const pmSrc2 = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
            + '\n' + extractScripts('public/page_menu.php')[0]
            .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 2;')
            .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
            .replace(/search: [^\n]*/, 'search: "",')
            .replace(/rasa: [^\n]*/, 'rasa: "",')
            .replace(/kat: [^\n]*/, 'kat: 0,')
            .replace(/terlaris: [^\n]*/, 'terlaris: false,')
            .replace(/tersedia: [^\n]*/, 'tersedia: false,')
            .replace(/sort: [^\n]*/, 'sort: "",');
        const pmCtx2 = {
            URLSearchParams,
            setTimeout,
            clearTimeout,
            localStorage: makeStorage(),
            window: { location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=2', hash: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                getElementById: id => ({
                    katNav: makeElement(),
                    menuFlatList: makeElement(),
                    menuGroupedList: makeElement(),
                    emptyMenu: makeElement(),
                    visibleMenuCount: makeElement(),
                    chipTersedia,
                    cartFloat: makeElement(),
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    reviewForm,
                    reviewSubmitBtn,
                    nama_pengulas: reviewName,
                    komentar: reviewComment,
                    'kat-list-1': makeElement(),
                }[id] || null),
                querySelector: sel => (sel === '.menu-item[data-id="1"]' ? menuItem1 : null),
                querySelectorAll(sel) {
                    if (sel === '.menu-item') return [menuItem1];
                    if (sel === '.kat-nav-item') return [kat0, kat1];
                    if (sel === '.rasa-chip' || sel === '.rasa-chip[data-rasa]') return [rasaAll, chipTersedia];
                    return [];
                },
                addEventListener() {},
            },
        };
        vm.runInNewContext(pmSrc2, pmCtx2);
        assert.equal(kat0.getAttribute('aria-current'), 'true');
        assert.equal(kat1.getAttribute('aria-current'), null);
        assert.equal(rasaAll.getAttribute('aria-pressed'), 'true');
        assert.equal(chipTersedia.getAttribute('aria-pressed'), 'false');
        pmCtx2.selectKategori(1);
        assert.equal(kat0.getAttribute('aria-current'), null);
        assert.equal(kat1.getAttribute('aria-current'), 'true');
        pmCtx2.toggleTersedia();
        assert.equal(chipTersedia.getAttribute('aria-pressed'), 'true');
        let reviewPrevented = false;
        reviewForm.dispatchEvent('submit', { preventDefault() { reviewPrevented = true; } });
        assert.equal(reviewPrevented, true);
        assert.equal(reviewReportCalled, true);
        assert.equal(reviewSubmitBtn.disabled, false);
        assert.notEqual(reviewValidity, '');

        const coForm = makeElement({ id: 'checkoutForm' });
        const coBtn = makeElement({ id: 'checkoutSubmitBtn', textContent: 'Buat Pesanan' });
        const coName = makeElement({ id: 'nama', value: '   ' });
        const coTel = makeElement({ id: 'telepon', value: '08123456789' });
        let coNameValidity = '';
        let coReportCalled = false;
        coName.setCustomValidity = msg => { coNameValidity = msg; };
        coTel.setCustomValidity = () => {};
        coForm.reportValidity = () => { coReportCalled = true; };
        vm.runInNewContext(
            fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8') + '\n' + extractScripts('public/checkout.php')[0],
            {
            localStorage: makeStorage(),
            window: { addEventListener() {} },
            document: {
                getElementById: id => ({
                    id_mitra: makeElement({ value: '' }),
                    deliveryAddressGroup: makeElement(),
                    alamat_pengiriman: makeElement(),
                    checkoutForm: coForm,
                    checkoutSubmitBtn: coBtn,
                    nama: coName,
                    telepon: coTel,
                }[id] || null),
            },
        });
        let coPrevented = false;
        coForm.dispatchEvent('submit', { preventDefault() { coPrevented = true; } });
        assert.equal(coPrevented, true);
        assert.equal(coReportCalled, true);
        assert.equal(coBtn.disabled, false);
        assert.notEqual(coNameValidity, '');
    }

    // 25. Auth login/password inline checks, admin footer non-blank guard, modal Tab trap/inert, empty-store URL sync, item ARIA labels, and cancel chip toggle
    {
        const loginForm = makeElement();
        const usernameInput = makeElement({ id: 'username', value: '   ' });
        const loginSubmitBtn = makeElement({ id: 'loginSubmitBtn', textContent: 'Masuk' });
        let loginValidity = '';
        let loginReported = false;
        usernameInput.setCustomValidity = msg => { loginValidity = msg; };
        loginForm.reportValidity = () => { loginReported = true; };
        const loginWinListeners = {};
        vm.runInNewContext(extractScripts('admin/auth/login.php')[0], {
            window: { addEventListener: (t, fn) => (loginWinListeners[t] ||= []).push(fn) },
            document: {
                getElementById: id => ({ username: usernameInput, loginSubmitBtn }[id] || null),
                querySelector: sel => (sel === 'form[action="proses_login.php"]' ? loginForm : null),
                querySelectorAll: () => [],
            },
        });
        assert.notEqual(loginValidity, '');
        let blankLoginPrevented = false;
        loginForm.dispatchEvent('submit', { preventDefault() { blankLoginPrevented = true; } });
        assert.equal(blankLoginPrevented, true);
        assert.equal(loginReported, true);
        assert.equal(loginSubmitBtn.disabled, false);

        usernameInput.value = 'admin1';
        usernameInput.dispatchEvent('input');
        assert.equal(loginValidity, '');
        let validLoginPrevented = false;
        loginForm.dispatchEvent('submit', { preventDefault() { validLoginPrevented = true; } });
        assert.equal(validLoginPrevented, false);
        assert.equal(loginSubmitBtn.disabled, true);
        assert.equal(loginSubmitBtn.textContent, 'Memproses...');
        let doubleLoginPrevented = false;
        loginForm.dispatchEvent('submit', { preventDefault() { doubleLoginPrevented = true; } });
        assert.equal(doubleLoginPrevented, true);
        (loginWinListeners.pageshow || []).forEach(fn => fn());
        assert.equal(loginSubmitBtn.disabled, false);
        assert.equal(loginSubmitBtn.textContent, 'Masuk');

        const pwForm = makeElement();
        const curPw = makeElement({ id: 'current_password', value: 'Secret123' });
        const newPw = makeElement({ id: 'new_password', value: 'Secret123' });
        const confPw = makeElement({ id: 'confirm_password', value: 'Mismatch99' });
        let newPwMsg = '';
        let confPwMsg = '';
        let pwFormValid = true;
        newPw.setCustomValidity = msg => { newPwMsg = msg; };
        confPw.setCustomValidity = msg => { confPwMsg = msg; };
        pwForm.checkValidity = () => pwFormValid;
        pwForm.reportValidity = () => {};
        vm.runInNewContext(extractScripts('admin/auth/ubah_password.php')[0], {
            document: {
                getElementById: id => ({ current_password: curPw, new_password: newPw, confirm_password: confPw }[id] || null),
                querySelector: sel => (sel === 'form[action="proses_ubah_password.php"]' ? pwForm : null),
            },
        });
        pwFormValid = false;
        let pwPrevented = false;
        pwForm.dispatchEvent('submit', { preventDefault() { pwPrevented = true; } });
        assert.equal(pwPrevented, true);
        assert.notEqual(newPwMsg, '');
        assert.notEqual(confPwMsg, '');
        newPw.value = 'NewSecret456';
        confPw.value = 'NewSecret456';
        confPw.dispatchEvent('input');
        assert.equal(newPwMsg, '');
        assert.equal(confPwMsg, '');

        const footerForm = makeElement({ dataset: {} });
        const blankAdminField = makeElement({ value: '   ' });
        blankAdminField.required = true;
        let adminFieldValidity = '';
        let adminFormReported = false;
        blankAdminField.setCustomValidity = msg => { adminFieldValidity = msg; };
        footerForm.querySelectorAll = () => [blankAdminField];
        footerForm.reportValidity = () => { adminFormReported = true; };
        vm.runInNewContext(extractScripts('app/views/layout/footer.php')[0], {
            window: { addEventListener() {} },
            document: {
                querySelectorAll(sel) {
                    if (sel.includes('textarea[required]') && !sel.includes('update_status')) return [blankAdminField];
                    if (sel.includes('proses_tambah.php')) return [footerForm];
                    return [];
                },
            },
        });
        let footerBlocked = false;
        footerForm.dispatchEvent('submit', { preventDefault() { footerBlocked = true; } });
        assert.equal(footerBlocked, true);
        assert.equal(adminFormReported, true);
        assert.notEqual(adminFieldValidity, '');
        assert.equal(footerForm.dataset.submitting, undefined);

        // filterPanel inert + Tab trap
        const firstFilterBtn = makeElement();
        const lastFilterBtn = makeElement();
        let firstFilterFocused = false;
        let lastFilterFocused = false;
        firstFilterBtn.focus = () => { firstFilterFocused = true; };
        lastFilterBtn.focus = () => { lastFilterFocused = true; };
        const filterPanelEl = makeElement({ id: 'filterPanel', classes: [] });
        filterPanelEl.inert = true;
        filterPanelEl.querySelector = () => firstFilterBtn;
        filterPanelEl.querySelectorAll = () => [firstFilterBtn, lastFilterBtn];
        const filterDocListeners = {};
        const filterTrapCtx = {
            Intl,
            Date,
            URLSearchParams,
            setTimeout,
            clearTimeout,
            setInterval: () => 0,
            localStorage: makeStorage(),
            window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                body: { style: {} },
                activeElement: firstFilterBtn,
                getElementById: id => ({
                    filterPanel: filterPanelEl,
                    overlay: makeElement(),
                    btnFilter: makeElement(),
                    searchInput: makeElement({ value: '' }),
                    sortSelect: makeElement({ value: '' }),
                    storesGrid: makeElement(),
                    countVisible: makeElement(),
                    emptyState: makeElement(),
                    'chip-all': makeElement(),
                }[id] || null),
                querySelector: () => null,
                querySelectorAll: () => [],
                addEventListener: (t, fn) => (filterDocListeners[t] ||= []).push(fn),
            },
        };
        vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8'), filterTrapCtx);
        vm.runInNewContext(extractScripts('public/index.php')[0], filterTrapCtx);
        filterTrapCtx.openFilter();
        assert.equal(filterPanelEl.inert, false);
        let tabShiftPrevented = false;
        (filterDocListeners.keydown || []).forEach(fn => fn({ key: 'Tab', shiftKey: true, preventDefault() { tabShiftPrevented = true; } }));
        assert.equal(tabShiftPrevented, true);
        assert.equal(lastFilterFocused, true);
        filterTrapCtx.document.activeElement = lastFilterBtn;
        let tabFwdPrevented = false;
        (filterDocListeners.keydown || []).forEach(fn => fn({ key: 'Tab', shiftKey: false, preventDefault() { tabFwdPrevented = true; } }));
        assert.equal(tabFwdPrevented, true);
        assert.equal(firstFilterFocused, true);
        filterTrapCtx.closeFilter();
        assert.equal(filterPanelEl.inert, true);

        // page_menu empty-store search URL sync, cart inert + Tab trap + back-btn fallback, and per-item ARIA labels
        const emptyReplacedUrls = [];
        const cartCloseBtn = makeElement({ classes: ['cart-close'] });
        const cartCheckoutBtn = makeElement({ id: 'checkoutButton' });
        let cartCloseFocusCount = 0;
        let backBtnFocused = false;
        cartCloseBtn.focus = () => { cartCloseFocusCount++; };
        const backBtnEl = makeElement({ classes: ['back-btn'] });
        backBtnEl.focus = () => { backBtnFocused = true; };
        const cartDrawerEl2 = makeElement({ id: 'cartDrawer' });
        cartDrawerEl2.inert = true;
        cartDrawerEl2.querySelector = sel => (sel === '.cart-close' ? cartCloseBtn : null);
        cartDrawerEl2.querySelectorAll = () => [cartCloseBtn, cartCheckoutBtn];
        const cartFloatEl2 = makeElement({ id: 'cartFloat' });
        const emptyPmDocListeners = {};
        const emptyPmSrc = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
            + '\n' + extractScripts('public/page_menu.php')[0]
            .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 5;')
            .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
            .replace(/search: [^\n]*/, 'search: "",')
            .replace(/rasa: [^\n]*/, 'rasa: "",')
            .replace(/kat: [^\n]*/, 'kat: 0,')
            .replace(/terlaris: [^\n]*/, 'terlaris: false,')
            .replace(/tersedia: [^\n]*/, 'tersedia: false,')
            .replace(/sort: [^\n]*/, 'sort: "",');
        const emptyPmCtx = {
            URLSearchParams,
            setTimeout,
            clearTimeout,
            localStorage: makeStorage(),
            window: {
                location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '' },
                history: { replaceState(_s, _t, u) { emptyReplacedUrls.push(u); } },
                addEventListener() {},
            },
            document: {
                body: { style: {} },
                activeElement: cartCheckoutBtn,
                getElementById: id => ({
                    cartDrawer: cartDrawerEl2,
                    cartOverlay: makeElement(),
                    cartFloat: cartFloatEl2,
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    cartItemsList: makeElement(),
                    checkoutButton: cartCheckoutBtn,
                    searchMenuClear: makeElement(),
                }[id] || null),
                querySelector: sel => (sel === '.back-btn' ? backBtnEl : null),
                querySelectorAll: () => [],
                addEventListener: (t, fn) => (emptyPmDocListeners[t] ||= []).push(fn),
            },
        };
        vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8'), emptyPmCtx);
        vm.runInNewContext(emptyPmSrc, emptyPmCtx);
        vm.runInNewContext("menuState.search = 'bakso'; applyMenuFilters(true);", emptyPmCtx);
        assert.ok(emptyReplacedUrls.some(u => u.includes('search_menu=bakso')));
        emptyPmCtx.openCart();
        assert.equal(cartDrawerEl2.inert, false);
        let cartTabPrevented = false;
        (emptyPmDocListeners.keydown || []).forEach(fn => fn({ key: 'Tab', shiftKey: false, preventDefault() { cartTabPrevented = true; } }));
        assert.equal(cartTabPrevented, true);
        assert.equal(cartCloseFocusCount >= 2, true);
        emptyPmCtx.closeCart();
        assert.equal(cartDrawerEl2.inert, true);
        assert.equal(backBtnFocused, true);

        // renderQtyControl and renderCartDrawer include menu name in aria-label
        const qtyControlEl = makeElement({ id: 'qty-77' });
        const drawerListEl = makeElement({ id: 'cartItemsList' });
        const menuEl77 = makeElement({
            classes: ['menu-item'],
            dataset: { id: '77', nama: 'Mie Ayam', title: 'mie ayam', search: 'mie ayam', rasa: '', katId: '1', harga: '15000', available: '1', order: '0' },
        });
        const labelPmCtx = {
            URLSearchParams,
            setTimeout,
            clearTimeout,
            localStorage: makeStorage({
                streetfood_cart_toko_5: JSON.stringify({ '77': { nama: 'Mie Ayam', harga: 15000, foto: '', qty: 2 } }),
            }),
            window: { location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                getElementById: id => ({
                    'qty-77': qtyControlEl,
                    cartItemsList: drawerListEl,
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    cartFloat: makeElement(),
                    menuFlatList: makeElement(),
                    menuGroupedList: makeElement(),
                    'kat-list-1': makeElement(),
                }[id] || null),
                querySelector: sel => (sel === '.menu-item[data-id="77"]' ? menuEl77 : null),
                querySelectorAll: sel => (sel === '.menu-item' ? [menuEl77] : []),
                addEventListener() {},
            },
        };
        vm.runInNewContext(emptyPmSrc, labelPmCtx);
        labelPmCtx.renderQtyControl('77');
        labelPmCtx.renderCartDrawer();
        assert.match(qtyControlEl.innerHTML, /aria-label="Kurangi jumlah Mie Ayam"/);
        assert.match(qtyControlEl.innerHTML, /aria-label="Tambah jumlah Mie Ayam"/);
        assert.match(drawerListEl.innerHTML, /aria-label="Kurangi jumlah Mie Ayam"/);
        assert.match(drawerListEl.innerHTML, /aria-label="Tambah jumlah Mie Ayam"/);

        // cek_pesanan cancel-reason-chip toggles off on second click
        const toggleChip = makeElement({ classes: ['cancel-reason-chip'], dataset: { reason: 'Salah toko' } });
        const toggleReasonInput = makeElement({ id: 'selfCancelReason', value: '' });
        const toggleCekScript = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
            + '\n' + extractScripts('public/cek_pesanan.php')[0]
            .replace(/const verifiedOrder = [\s\S]*?JSON_UNESCAPED_UNICODE\) : 'null' \?>;/, 'const verifiedOrder = null;');
        vm.runInNewContext(toggleCekScript, {
            localStorage: makeStorage(),
            sessionStorage: makeStorage(),
            setTimeout,
            clearTimeout,
            window: { location: {}, addEventListener() {} },
            document: {
                getElementById: id => ({
                    toggleSelfCancelBtn: makeElement(),
                    closeSelfCancelBtn: makeElement(),
                    selfCancelForm: makeElement(),
                    selfCancelReason: toggleReasonInput,
                }[id] || null),
                querySelectorAll: sel => (sel === '.cancel-reason-chip[data-reason]' ? [toggleChip] : []),
                addEventListener() {},
            },
        });
        toggleChip.dispatchEvent('click');
        assert.equal(toggleReasonInput.value, 'Salah toko');
        assert.equal(toggleChip.getAttribute('aria-pressed'), 'true');
        toggleChip.dispatchEvent('click');
        assert.equal(toggleReasonInput.value, '');
        assert.equal(toggleChip.getAttribute('aria-pressed'), 'false');

        // page_menu.php: cart drawer focus restoration on renderCartDrawer/clearCart & empty-state focus fallback
        let closeFocusCount = 0;
        let plusFocusCount = 0;
        let menuSearchFocusCount = 0;
        let reviewFilterFocusCount = 0;
        const drawerCloseEl = makeElement({ classes: ['cart-close'] });
        drawerCloseEl.focus = () => { closeFocusCount += 1; };
        const newPlusBtnEl = makeElement({ classes: ['btn-qty', 'btn-qty-plus'] });
        newPlusBtnEl.focus = () => { plusFocusCount += 1; };
        const cartDrawerFocusEl = makeElement({ id: 'cartDrawer', classes: ['cart-drawer', 'show'] });
        cartDrawerFocusEl.querySelector = sel => (sel === '.cart-close' ? drawerCloseEl : null);
        const activeQtyPlusBtn = makeElement({ classes: ['btn-qty', 'btn-qty-plus'] });
        activeQtyPlusBtn.closest = sel => (sel === '.cart-item[data-cart-id]' ? { dataset: { cartId: '77' } } : null);
        const drawerListFocusEl = makeElement({ id: 'cartItemsList' });
        drawerListFocusEl.querySelector = sel => (sel.includes('data-cart-id="77"') ? newPlusBtnEl : null);
        const cartClearFocusBtn = makeElement({ id: 'cartClearBtn' });
        cartClearFocusBtn.closest = sel => (sel === '#cartDrawer' ? cartDrawerFocusEl : null);
        const menuSearchInputEl = makeElement({ id: 'searchMenuInput', value: 'x' });
        menuSearchInputEl.focus = () => { menuSearchFocusCount += 1; };
        const emptyMenuResetBtn = makeElement({ classes: ['btn-reset-inline'] });
        emptyMenuResetBtn.closest = sel => (sel === '#emptyMenu' ? {} : null);
        const reviewRatingFilterEl = makeElement({ id: 'reviewRatingFilter', value: '5' });
        reviewRatingFilterEl.focus = () => { reviewFilterFocusCount += 1; };
        const emptyReviewResetBtn = makeElement({ classes: ['btn-reset-inline'] });
        emptyReviewResetBtn.closest = sel => (sel === '#emptyFilteredReviews' ? {} : null);
        const focusDoc = {
            body: { style: {} },
            activeElement: activeQtyPlusBtn,
            getElementById: id => ({
                cartDrawer: cartDrawerFocusEl,
                cartItemsList: drawerListFocusEl,
                cartClearBtn: cartClearFocusBtn,
                cartCount: makeElement(),
                cartItems: makeElement(),
                cartTotal: makeElement(),
                cartTotalDrawer: makeElement(),
                cartFloat: makeElement(),
                checkoutButton: makeElement(),
                searchMenuInput: menuSearchInputEl,
                reviewRatingFilter: reviewRatingFilterEl,
                reviewSortSelect: makeElement({ value: 'newest' }),
                menuFlatList: makeElement(),
                menuGroupedList: makeElement(),
                'kat-list-1': makeElement(),
            }[id] || null),
            querySelector: sel => (sel === '.menu-item[data-id="77"]' ? menuEl77 : null),
            querySelectorAll: sel => (sel === '.menu-item' ? [menuEl77] : []),
            addEventListener() {},
        };
        const focusPmCtx = {
            URLSearchParams,
            setTimeout,
            clearTimeout,
            localStorage: makeStorage({
                streetfood_cart_toko_5: JSON.stringify({ '77': { nama: 'Mie Ayam', harga: 15000, foto: '', qty: 2 } }),
            }),
            window: { location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: focusDoc,
        };
        vm.runInNewContext(emptyPmSrc, focusPmCtx);
        focusPmCtx.renderCartDrawer();
        assert.equal(plusFocusCount, 1);
        assert.match(drawerListFocusEl.innerHTML, /data-cart-id="77"/);
        focusDoc.activeElement = cartClearFocusBtn;
        focusPmCtx.clearCart();
        assert.equal(closeFocusCount, 1);
        focusDoc.activeElement = emptyMenuResetBtn;
        focusPmCtx.resetMenuFilters();
        assert.equal(menuSearchFocusCount, 1);
        focusDoc.activeElement = emptyReviewResetBtn;
        focusPmCtx.resetReviewFilters();
        assert.equal(reviewFilterFocusCount, 1);

        // index.php: resetFilter from #emptyState moves focus to #searchInput
        let homeSearchFocusCount = 0;
        const homeSearchInput = makeElement({ id: 'searchInput', value: 'bakmi' });
        homeSearchInput.focus = () => { homeSearchFocusCount += 1; };
        const homeEmptyResetBtn = makeElement({ classes: ['btn-reset-inline'] });
        homeEmptyResetBtn.closest = sel => (sel === '#emptyState' ? {} : null);
        const homeFocusCtx = {
            Intl,
            URLSearchParams,
            setTimeout,
            setInterval: () => 0,
            clearTimeout,
            localStorage: makeStorage(),
            window: { location: { pathname: '/public/', search: '' }, history: { replaceState() {} }, addEventListener() {} },
            document: {
                activeElement: homeEmptyResetBtn,
                getElementById: id => ({
                    searchInput: homeSearchInput,
                    sortSelect: makeElement({ value: '' }),
                    storesGrid: makeElement(),
                    countVisible: makeElement(),
                    emptyState: makeElement(),
                    'chip-all': makeElement(),
                    'chip-buka': makeElement(),
                    'chip-halal': makeElement(),
                    'chip-rating': makeElement(),
                }[id] || null),
                querySelectorAll: () => [],
                addEventListener() {},
            },
        };
        vm.runInNewContext(extractScripts('public/index.php')[0], homeFocusCtx);
        homeFocusCtx.resetFilter();
        assert.equal(homeSearchFocusCount, 1);

        // Auto-refresh aria-pressed sync on cek_pesanan.php, kurir.php, dashboard.php, and pesanan.php
        const cekAutoBtn = makeElement({ id: 'toggleAutoRefreshBtn', textContent: 'Jeda' });
        const cekAutoBar = makeElement({ id: 'trackAutoRefreshBar', dataset: { orderId: '12' } });
        vm.runInNewContext(toggleCekScript, {
            localStorage: makeStorage(),
            sessionStorage: makeStorage(),
            setTimeout: () => 1,
            clearTimeout() {},
            window: { location: {}, addEventListener() {} },
            document: {
                getElementById: id => ({
                    trackAutoRefreshBar: cekAutoBar,
                    trackAutoRefreshText: makeElement({ id: 'trackAutoRefreshText' }),
                    toggleAutoRefreshBtn: cekAutoBtn,
                }[id] || null),
                querySelectorAll: () => [],
                addEventListener() {},
            },
        });
        assert.equal(cekAutoBtn.getAttribute('aria-pressed'), 'false');
        cekAutoBtn.dispatchEvent('click');
        assert.equal(cekAutoBtn.getAttribute('aria-pressed'), 'true');

        const kurirAutoBtn = makeElement({ id: 'toggleCourierRefreshBtn', textContent: 'Jeda' });
        const kurirScript = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
            + '\n' + extractScripts('public/kurir.php')[0];
        vm.runInNewContext(kurirScript, {
            sessionStorage: makeStorage(),
            setTimeout: () => 1,
            clearTimeout() {},
            window: { location: {}, addEventListener() {} },
            document: {
                getElementById: id => ({
                    courierAutoRefreshBar: makeElement({ dataset: { refreshUrl: 'kurir.php?token=abc' } }),
                    courierAutoRefreshText: makeElement(),
                    toggleCourierRefreshBtn: kurirAutoBtn,
                }[id] || null),
                querySelectorAll: () => [],
                addEventListener() {},
            },
        });
        assert.equal(kurirAutoBtn.getAttribute('aria-pressed'), 'false');
        kurirAutoBtn.dispatchEvent('click');
        assert.equal(kurirAutoBtn.getAttribute('aria-pressed'), 'true');

        const dashAutoBtn = makeElement({ id: 'toggleDashboardRefreshBtn', textContent: 'Jeda' });
        const receiptBundleFocus = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8');
        vm.runInNewContext(receiptBundleFocus + '\n' + extractScripts('admin/dashboard.php')[0], {
            URL,
            sessionStorage: makeStorage(),
            setInterval: () => 1,
            window: { location: { href: 'https://streetfood.example/admin/dashboard.php' } },
            document: {
                getElementById: id => ({
                    dashboardAutoRefreshBar: makeElement(),
                    dashboardAutoRefreshText: makeElement(),
                    toggleDashboardRefreshBtn: dashAutoBtn,
                }[id] || null),
                querySelectorAll: () => [],
            },
        });
        assert.equal(dashAutoBtn.getAttribute('aria-pressed'), 'false');
        dashAutoBtn.dispatchEvent('click');
        assert.equal(dashAutoBtn.getAttribute('aria-pressed'), 'true');

        // Bulk eligibility edge case: diproses without courier keeps Tandai Dikirim disabled
        const noCourierBox = makeElement({ checked: true, dataset: { status: 'diproses', hasMitra: '0' } });
        const dispatchBtnOnly = makeElement({ value: 'dikirim', disabled: true });
        const selesaiBtnOnly = makeElement({ value: 'selesai', disabled: true });
        const ordersRefreshBtn = makeElement({ id: 'toggleOrdersRefreshBtn', textContent: 'Jeda' });
        vm.runInNewContext(receiptBundleFocus + '\n' + extractScripts('admin/pesanan/pesanan.php')[0], {
            URL,
            encodeURIComponent,
            setTimeout,
            setInterval: () => 1,
            sessionStorage: makeStorage(),
            window: { location: { origin: 'https://streetfood.example', href: 'https://streetfood.example/admin/pesanan/pesanan.php' } },
            document: {
                getElementById: id => ({
                    ordersAutoRefreshBar: makeElement(),
                    ordersAutoRefreshText: makeElement(),
                    toggleOrdersRefreshBtn: ordersRefreshBtn,
                    selectAllOrders: makeElement(),
                    bulkSelectedOrderCount: makeElement(),
                }[id] || null),
                addEventListener() {},
                querySelectorAll: sel => {
                    if (sel === '.order-bulk-checkbox') return [noCourierBox];
                    if (sel === '[data-bulk-order-btn]') return [dispatchBtnOnly, selesaiBtnOnly];
                    return [];
                },
            },
        });
        assert.equal(dispatchBtnOnly.disabled, true);
        assert.equal(selesaiBtnOnly.disabled, false);
        assert.equal(ordersRefreshBtn.getAttribute('aria-pressed'), 'false');
        ordersRefreshBtn.dispatchEvent('click');
        assert.equal(ordersRefreshBtn.getAttribute('aria-pressed'), 'true');

        // CSS focus-visible ring coverage for dialogs, drawers, checkout, and tracking controls
        const styleCssFocus = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
        for (const sel of ['.recent-order-chip:focus-visible', '.cart-close:focus-visible', '.btn-checkout:focus-visible', '.track-auto-refresh-btn:focus-visible', '.btn-apply:focus-visible']) {
            assert.ok(styleCssFocus.includes(sel), `expected ${sel} in style.css`);
        }
        assert.doesNotMatch(styleCssFocus, /\.recent-order-chip:focus-visible\s*\{[^}]*outline:\s*none/);

        // page_menu.php: deleting one cart item focuses neighbor item control, and addToCart clears inline float transform
        {
            const neighborMinus = makeElement({ classes: ['btn-qty', 'btn-qty-minus'] });
            let neighborFocused = 0;
            neighborMinus.focus = () => { neighborFocused += 1; };
            const itemRow1 = makeElement({ classes: ['cart-item'], dataset: { cartId: '77' } });
            const itemRow2 = makeElement({ classes: ['cart-item'], dataset: { cartId: '78' } });
            itemRow2.querySelector = sel => (sel === '.btn-qty-minus' ? neighborMinus : null);
            const activeItemMinus = makeElement({ classes: ['btn-qty', 'btn-qty-minus'] });
            activeItemMinus.closest = sel => (sel === '.cart-item[data-cart-id]' ? itemRow1 : null);
            const cartDrawerEl = makeElement({ id: 'cartDrawer', classes: ['cart-drawer', 'show'] });
            cartDrawerEl.querySelector = () => makeElement({ classes: ['cart-close'] });
            const cartListEl = makeElement({ id: 'cartItemsList' });
            let firstListRead = true;
            cartListEl.querySelectorAll = sel => {
                if (sel !== '.cart-item[data-cart-id]') return [];
                if (firstListRead) {
                    firstListRead = false;
                    return [itemRow1, itemRow2];
                }
                return [itemRow2];
            };
            cartListEl.querySelector = () => null;
            const menu77 = makeElement({ classes: ['menu-item'], dataset: { id: '77', nama: 'Mie', harga: '10000', available: '1', katId: '1', order: '0' } });
            const menu78 = makeElement({ classes: ['menu-item'], dataset: { id: '78', nama: 'Teh', harga: '5000', available: '1', katId: '1', order: '1' } });
            const floatEl = makeElement({ id: 'cartFloat', style: {} });
            let pulseResetFn = null;
            const neighborDoc = {
                body: { style: {} },
                activeElement: activeItemMinus,
                getElementById: id => ({
                    cartDrawer: cartDrawerEl,
                    cartItemsList: cartListEl,
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    cartFloat: floatEl,
                    checkoutButton: makeElement(),
                    'qty-77': makeElement(),
                    'qty-78': makeElement(),
                    menuFlatList: makeElement(),
                    menuGroupedList: makeElement(),
                    'kat-list-1': makeElement(),
                }[id] || null),
                querySelector: sel => (sel === '.menu-item[data-id="77"]' ? menu77 : (sel === '.menu-item[data-id="78"]' ? menu78 : null)),
                querySelectorAll: sel => (sel === '.menu-item' ? [menu77, menu78] : []),
                addEventListener() {},
            };
            const neighborCtx = {
                URLSearchParams,
                setTimeout: (fn) => { pulseResetFn = fn; return 1; },
                clearTimeout,
                localStorage: makeStorage({
                    streetfood_cart_toko_5: JSON.stringify({
                        '77': { nama: 'Mie', harga: 10000, foto: '', qty: 1 },
                        '78': { nama: 'Teh', harga: 5000, foto: '', qty: 1 },
                    }),
                }),
                window: { location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '' }, history: { replaceState() {} }, addEventListener() {} },
                document: neighborDoc,
            };
            vm.runInNewContext(emptyPmSrc, neighborCtx);
            neighborCtx.changeQty(77, -1);
            assert.equal(neighborFocused, 1);
            neighborCtx.addToCart(77);
            assert.notEqual(floatEl.style.transform, '');
            pulseResetFn();
            assert.equal(floatEl.style.transform, '');
        }

        // Hidden-tab auto-refresh guard & partial-phone chip validity on cek_pesanan, kurir, dashboard, and pesanan
        {
            const partialHint = makeElement({ id: 'recentOrdersHint', hidden: true });
            const partialId = makeElement({ id: 'id_pesanan', value: '' });
            const partialPhone = makeElement({ id: 'no_telepon', value: '081' });
            let partialReported = 0;
            let partialSubmitted = 0;
            const partialForm = {
                addEventListener() {},
                reportValidity: () => { partialReported += 1; return false; },
                requestSubmit: () => { partialSubmitted += 1; },
            };
            partialId.closest = () => partialForm;
            partialPhone.closest = () => partialForm;
            const partialList = makeElement({ id: 'recentOrdersList' });
            const hiddenDocListeners = {};
            const cekDoc = {
                hidden: true,
                getElementById: id => ({
                    recentOrdersBox: makeElement({ hidden: true }),
                    recentOrdersList: partialList,
                    recentOrdersHint: partialHint,
                    id_pesanan: partialId,
                    no_telepon: partialPhone,
                    trackAutoRefreshBar: makeElement({ dataset: { orderId: '12' } }),
                    trackAutoRefreshText: makeElement(),
                    toggleAutoRefreshBtn: makeElement({ textContent: 'Jeda' }),
                }[id] || null),
                querySelectorAll: () => [],
                createElement: () => makeElement(),
                addEventListener: (t, fn) => (hiddenDocListeners[t] ||= []).push(fn),
            };
            let scheduledTimers = 0;
            vm.runInNewContext(toggleCekScript, {
                localStorage: makeStorage({
                    streetfood_recent_orders: JSON.stringify([{ id: 55, toko: 'Warung', total: 10000, created_at: '20 Dec 2026' }]),
                }),
                sessionStorage: makeStorage(),
                setTimeout: () => { scheduledTimers += 1; return scheduledTimers; },
                clearTimeout() {},
                window: { location: {}, addEventListener() {} },
                document: cekDoc,
            });
            assert.equal(scheduledTimers, 0);
            cekDoc.hidden = false;
            (hiddenDocListeners.visibilitychange || []).forEach(fn => fn());
            assert.equal(scheduledTimers, 1);
            await partialList.children[0].dispatchEvent('click');
            assert.equal(partialSubmitted, 0);
            assert.equal(partialReported, 1);
            assert.equal(partialHint.hidden, true);

            let kurirTimers = 0;
            const kurirDocListeners = {};
            const kurirDoc = {
                hidden: true,
                getElementById: id => ({
                    courierAutoRefreshBar: makeElement({ dataset: { refreshUrl: 'kurir.php?token=abc' } }),
                    courierAutoRefreshText: makeElement(),
                    toggleCourierRefreshBtn: makeElement({ textContent: 'Jeda' }),
                }[id] || null),
                querySelectorAll: () => [],
                addEventListener: (t, fn) => (kurirDocListeners[t] ||= []).push(fn),
            };
            vm.runInNewContext(kurirScript, {
                sessionStorage: makeStorage(),
                setTimeout: () => { kurirTimers += 1; return kurirTimers; },
                clearTimeout() {},
                window: { location: {}, addEventListener() {} },
                document: kurirDoc,
            });
            assert.equal(kurirTimers, 0);
            kurirDoc.hidden = false;
            (kurirDocListeners.visibilitychange || []).forEach(fn => fn());
            assert.equal(kurirTimers, 1);
        }

        // pesanan.php & dashboard.php & menu.php: hidden-tab tick skip, modal close reset, and pageshow bulk sync
        {
            const mStatusSel = makeElement({ value: 'baru' });
            const mMitraSel = makeElement({ value: '' });
            const mReasonInput = makeElement({ hidden: true, disabled: true });
            let modalResetCount = 0;
            const mForm = makeElement();
            mForm.reset = () => {
                modalResetCount += 1;
                mStatusSel.value = 'baru';
                mMitraSel.value = '';
            };
            mForm.querySelector = sel => (sel === '[data-cancel-reason]' ? mReasonInput : (sel === 'select[name="id_mitra"]' ? mMitraSel : null));
            mStatusSel.closest = sel => (sel === 'form' ? mForm : null);
            const bulkBox = makeElement({ checked: false, dataset: { status: 'baru', hasMitra: '0' } });
            const bulkDiprosesBtn = makeElement({ value: 'diproses', disabled: true });
            const refreshTextEl = makeElement();
            const docListeners = {};
            const winListeners = {};
            const orderDoc = {
                hidden: true,
                getElementById: id => ({
                    ordersAutoRefreshBar: makeElement(),
                    ordersAutoRefreshText: refreshTextEl,
                    toggleOrdersRefreshBtn: makeElement({ textContent: 'Jeda' }),
                    selectAllOrders: makeElement(),
                    bulkSelectedOrderCount: makeElement(),
                }[id] || null),
                addEventListener: (t, fn) => (docListeners[t] ||= []).push(fn),
                querySelectorAll: sel => {
                    if (sel === '[data-status-select]') return [mStatusSel];
                    if (sel === '.order-bulk-checkbox') return [bulkBox];
                    if (sel === '[data-bulk-order-btn]') return [bulkDiprosesBtn];
                    if (sel === '.order-modal-update-box form select, .order-modal-update-box form input') return [mStatusSel];
                    return [];
                },
            };
            let orderIntervalFn = null;
            let orderReloads = 0;
            vm.runInNewContext(receiptBundleFocus + '\n' + extractScripts('admin/pesanan/pesanan.php')[0], {
                URL,
                encodeURIComponent,
                setTimeout,
                setInterval: (fn) => { orderIntervalFn = fn; return 1; },
                sessionStorage: makeStorage(),
                window: {
                    location: { origin: 'https://streetfood.example', href: 'https://streetfood.example/admin/pesanan/pesanan.php', reload() { orderReloads += 1; } },
                    addEventListener: (t, fn) => (winListeners[t] ||= []).push(fn),
                },
                document: orderDoc,
            });
            for (let i = 0; i < 35; i++) orderIntervalFn();
            assert.equal(orderReloads, 0);
            (docListeners['show.bs.modal'] || []).forEach(fn => fn());
            mStatusSel.value = 'dibatalkan';
            mStatusSel.dispatchEvent('change');
            assert.equal(mReasonInput.hidden, false);
            (docListeners['hidden.bs.modal'] || []).forEach(fn => fn({ target: { querySelector: sel => (sel === '.order-modal-update-box form' ? mForm : null) } }));
            assert.equal(modalResetCount, 1);
            assert.equal(mReasonInput.hidden, true);
            assert.match(refreshTextEl.textContent, /Memperbarui daftar pesanan otomatis/);
            bulkBox.checked = true;
            (winListeners.pageshow || []).forEach(fn => fn());
            assert.equal(bulkDiprosesBtn.disabled, false);

            const menuBulkBox = makeElement({ checked: false, dataset: { available: '0' } });
            const menuAvailBtn = makeElement({ value: '1', disabled: true });
            const menuWinListeners = {};
            vm.runInNewContext(extractScripts('admin/menu/menu.php')[0], {
                window: { addEventListener: (t, fn) => (menuWinListeners[t] ||= []).push(fn) },
                document: {
                    getElementById: id => ({ selectAllMenus: makeElement(), bulkSelectedCount: makeElement() }[id] || null),
                    querySelectorAll: sel => (sel === '.menu-bulk-checkbox' ? [menuBulkBox] : (sel === '[data-bulk-btn]' ? [menuAvailBtn] : [])),
                },
            });
            menuBulkBox.checked = true;
            (menuWinListeners.pageshow || []).forEach(fn => fn());
            assert.equal(menuAvailBtn.disabled, false);

            // index.php: hidden-tab polling skip, visibilitychange resume, and live open-count filter sync
            const liveCardOpen = makeElement({
                classes: ['store-card'],
                dataset: { id: '91', order: '0', title: 'warung pagi', nama: 'warung pagi', halal: 'tersertifikasi', jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0', hasAvail: '1', hasNotice: '0', rating: '4.5', reviewCount: '1', minHarga: '10000' },
            });
            const liveCardToggle = makeElement({
                classes: ['store-card'],
                dataset: { id: '92', order: '1', title: 'warung malam', nama: 'warung malam', halal: 'tersertifikasi', jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0', hasAvail: '1', hasNotice: '0', rating: '4.5', reviewCount: '1', minHarga: '10000' },
            });
            const liveStatus1 = makeElement({ classes: ['card-status'], dataset: { jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0' } });
            const liveStatus2 = makeElement({ classes: ['card-status'], dataset: { jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0' } });
            const liveStatBuka = makeElement({ id: 'statBuka' });
            const liveCountVisible = makeElement({ id: 'countVisible' });
            const liveGrid = makeElement({ id: 'storesGrid' });
            const liveDocListeners = {};
            let liveIntervalFn = null;
            const liveDoc = {
                hidden: true,
                getElementById: id => ({
                    searchInput: makeElement({ value: '' }),
                    sortSelect: makeElement({ value: '' }),
                    storesGrid: liveGrid,
                    countVisible: liveCountVisible,
                    emptyState: makeElement(),
                    filterDot: makeElement(),
                    btnFilter: makeElement(),
                    statBuka: liveStatBuka,
                    'chip-all': makeElement({ classes: ['fchip', 'active'] }),
                    'chip-buka': makeElement({ classes: ['fchip'] }),
                }[id] || null),
                querySelectorAll(sel) {
                    if (sel === '.store-card') return [liveCardOpen, liveCardToggle];
                    if (sel === '.card-status') return [liveStatus1, liveStatus2];
                    return [];
                },
                addEventListener: (t, fn) => (liveDocListeners[t] ||= []).push(fn),
            };
            const liveCtx = {
                Intl,
                Date,
                URLSearchParams,
                setTimeout,
                clearTimeout,
                setInterval: fn => { liveIntervalFn = fn; return 1; },
                localStorage: makeStorage(),
                window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
                document: liveDoc,
            };
            vm.runInNewContext(extractScripts('public/index.php')[0], liveCtx);
            liveCtx.toggleChip('buka');
            assert.equal(liveCountVisible.textContent, 2);
            liveStatus2.dataset.paused = '1';
            liveCardToggle.dataset.paused = '1';
            liveIntervalFn();
            assert.equal(liveStatBuka.textContent, 2);
            assert.equal(liveCountVisible.textContent, 2);
            liveDoc.hidden = false;
            (liveDocListeners.visibilitychange || []).forEach(fn => fn());
            assert.equal(liveStatBuka.textContent, 1);
            assert.equal(liveCountVisible.textContent, 1);

            // Quick-order pattern rejects whitespace-only and lone '#' while allowing positive IDs
            const quickOrderRe = new RegExp('^(?:' + String.raw`\s*#?[1-9]\d*\s*` + ')$', 'v');
            assert.equal(quickOrderRe.test('12'), true);
            assert.equal(quickOrderRe.test(' #45 '), true);
            assert.equal(quickOrderRe.test('   '), false);
            assert.equal(quickOrderRe.test('#'), false);
            assert.equal(quickOrderRe.test('#0'), false);

            // style.css: @media print enforces dark print colors on order table links, notes, and wait badges
            const printCss = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
            assert.match(printCss, /body:not\(\.modal-open\)\s+\.review-store-link/);
            assert.match(printCss, /body:not\(\.modal-open\)\s+\.order-cancel-note/);
            assert.match(printCss, /body:not\(\.modal-open\)\s+\.order-wait-badge\.is-overdue/);
            assert.match(printCss, /\.btn-back-store:focus-visible/);

            // index.php: equal-count store open/close swap still re-filters buka_sekarang via openSignature
            const swapCard1 = makeElement({
                classes: ['store-card'],
                dataset: { id: '201', order: '0', title: 'toko satu', nama: 'toko satu', halal: 'tersertifikasi', jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0', hasAvail: '1', hasNotice: '0', rating: '4.5', reviewCount: '1', minHarga: '10000' },
            });
            const swapCard2 = makeElement({
                classes: ['store-card'],
                dataset: { id: '202', order: '1', title: 'toko dua', nama: 'toko dua', halal: 'tersertifikasi', jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '1', hasAvail: '1', hasNotice: '0', rating: '4.5', reviewCount: '1', minHarga: '10000' },
            });
            const swapStatus1 = makeElement({ classes: ['card-status'], dataset: { jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '0' } });
            swapStatus1.closest = () => swapCard1;
            const swapStatus2 = makeElement({ classes: ['card-status'], dataset: { jamBuka: '00:00:00', jamTutup: '00:00:00', paused: '1' } });
            swapStatus2.closest = () => swapCard2;
            const swapCountVisible = makeElement({ id: 'countVisible' });
            const swapCtx = {
                Intl,
                Date,
                URLSearchParams,
                setTimeout,
                clearTimeout,
                setInterval: () => 1,
                localStorage: makeStorage(),
                window: { location: { pathname: '/public/index.php', search: '' }, history: { replaceState() {} }, addEventListener() {} },
                document: {
                    hidden: false,
                    getElementById: id => ({
                        searchInput: makeElement({ value: '' }),
                        sortSelect: makeElement({ value: '' }),
                        storesGrid: makeElement({ id: 'storesGrid' }),
                        countVisible: swapCountVisible,
                        emptyState: makeElement(),
                        filterDot: makeElement(),
                        btnFilter: makeElement(),
                        statBuka: makeElement({ id: 'statBuka' }),
                        'chip-all': makeElement({ classes: ['fchip', 'active'] }),
                        'chip-buka': makeElement({ classes: ['fchip'] }),
                    }[id] || null),
                    querySelectorAll(sel) {
                        if (sel === '.store-card') return [swapCard1, swapCard2];
                        if (sel === '.card-status') return [swapStatus1, swapStatus2];
                        return [];
                    },
                    addEventListener() {},
                },
            };
            vm.runInNewContext(extractScripts('public/index.php')[0], swapCtx);
            swapCtx.toggleChip('buka');
            assert.equal(swapCountVisible.textContent, 1);
            assert.equal(swapCard1.classList.contains('hidden'), false);
            assert.equal(swapCard2.classList.contains('hidden'), true);
            swapStatus1.dataset.paused = '1';
            swapCard1.dataset.paused = '1';
            swapStatus2.dataset.paused = '0';
            swapCard2.dataset.paused = '0';
            swapCtx.updateAllStatus();
            assert.equal(swapCountVisible.textContent, 1);
            assert.equal(swapCard1.classList.contains('hidden'), true);
            assert.equal(swapCard2.classList.contains('hidden'), false);

            // page_menu.php: syncMenuUrl trims leading/trailing whitespace in search_menu
            const trimUrls = [];
            const trimPmSrc = extractScripts('public/page_menu.php')[0]
                .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 5;')
                .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
                .replace(/search: [^\n]*/, 'search: "",')
                .replace(/rasa: [^\n]*/, 'rasa: "",')
                .replace(/kat: [^\n]*/, 'kat: 0,')
                .replace(/terlaris: [^\n]*/, 'terlaris: false,')
                .replace(/tersedia: [^\n]*/, 'tersedia: false,')
                .replace(/sort: [^\n]*/, 'sort: "",');
            const trimPmCtx = {
                URLSearchParams,
                setTimeout,
                clearTimeout,
                localStorage: makeStorage(),
                window: {
                    location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=5', hash: '' },
                    history: { replaceState(_s, _t, u) { trimUrls.push(u); } },
                    addEventListener() {},
                },
                document: {
                    body: { style: {} },
                    getElementById: id => ({
                        cartDrawer: makeElement({ id: 'cartDrawer' }),
                        cartOverlay: makeElement(),
                        cartFloat: makeElement({ id: 'cartFloat' }),
                        cartCount: makeElement(),
                        cartItems: makeElement(),
                        cartTotal: makeElement(),
                        cartTotalDrawer: makeElement(),
                        cartItemsList: makeElement(),
                        checkoutButton: makeElement(),
                        searchMenuClear: makeElement(),
                    }[id] || null),
                    querySelector: () => null,
                    querySelectorAll: () => [],
                    addEventListener() {},
                },
            };
            vm.runInNewContext(trimPmSrc, trimPmCtx);
            vm.runInNewContext("menuState.search = '  bakso  '; applyMenuFilters(true);", trimPmCtx);
            assert.ok(trimUrls.some(u => u.endsWith('search_menu=bakso')));

            // sidebar.php, form.css, and admin checkbox groups include mobile ARIA labels and focus-visible rings
            const sidebarSrc = fs.readFileSync(path.join(rootDir, 'app/views/layout/sidebar.php'), 'utf8');
            const formCss = fs.readFileSync(path.join(rootDir, 'public/assets/css/form.css'), 'utf8');
            const editMenuSrc = fs.readFileSync(path.join(rootDir, 'admin/menu/edit_menu.php'), 'utf8');
            const editTokoSrc = fs.readFileSync(path.join(rootDir, 'admin/toko/edit_toko.php'), 'utf8');
            assert.match(sidebarSrc, /aria-label="<\?= e\(\$navAriaLabel\) \?>"/);
            assert.match(sidebarSrc, /class="admin-logout" title="Logout" aria-label="Logout"/);
            assert.match(formCss, /\.admin-logout:focus-visible/);
            assert.match(formCss, /\.btn-action:focus-visible/);
            assert.match(editMenuSrc, /role="group" aria-labelledby="rasaGroupLabel"/);
            assert.match(editTokoSrc, /role="group" aria-labelledby="mitraGroupLabel"/);

            // 34. Escape shortcut only triggers on open dialog, qty focus survives add/remove, pageshow syncs menu filters, receipt validation helpers, and admin focus-visible/media semantics
            let escapedClosed = 0;
            const guardDlg = makeElement({ id: 'guardDlg' });
            const guardDocListeners = {};
            const guardCtx = {
                window: {},
                document: {
                    activeElement: null,
                    getElementById: id => (id === 'guardDlg' ? guardDlg : null),
                    querySelectorAll: () => [],
                    addEventListener(t, fn) { (guardDocListeners[t] ||= []).push(fn); },
                },
            };
            vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8'), guardCtx);
            guardCtx.window.streetfoodBindStorefrontShortcuts({
                dialogId: 'guardDlg',
                onEscape: () => { escapedClosed++; },
                searchInputId: 'missingSearch',
            });
            guardDocListeners.keydown.forEach(fn => fn({ key: 'Escape' }));
            assert.equal(escapedClosed, 0);
            guardDlg.classList.add('show');
            guardDocListeners.keydown.forEach(fn => fn({ key: 'Escape' }));
            assert.equal(escapedClosed, 1);

            const blankField = makeElement({ value: '   ' });
            let blankMsg = null;
            blankField.setCustomValidity = m => { blankMsg = m; };
            assert.equal(guardCtx.window.streetfoodSyncNonBlankValidity(blankField, 'Wajib isi'), false);
            assert.equal(blankMsg, 'Wajib isi');
            blankField.value = 'Valid';
            assert.equal(guardCtx.window.streetfoodSyncNonBlankValidity(blankField, 'Wajib isi'), true);
            assert.equal(blankMsg, '');

            const telField = makeElement({ value: '08-12' });
            let telMsg = null;
            let telValidCalls = 0;
            telField.setCustomValidity = m => { telMsg = m; };
            assert.equal(guardCtx.window.streetfoodSyncPhoneDigitsValidity(telField, 6, () => { telValidCalls++; }), false);
            assert.notEqual(telMsg, '');
            assert.equal(telValidCalls, 0);
            telField.value = '+62 812-3456';
            assert.equal(guardCtx.window.streetfoodSyncPhoneDigitsValidity(telField, 6, () => { telValidCalls++; }), true);
            assert.equal(telMsg, '');
            assert.equal(telValidCalls, 1);

            // page_menu.php: qty control restores focus on add -> plus, minus -> minus, minus-to-zero -> add, and pageshow syncs search/sort
            const qtyAddBtn = makeElement({ classes: ['btn-add'] });
            const qtyMinusBtn = makeElement({ classes: ['btn-qty-minus'] });
            const qtyPlusBtn = makeElement({ classes: ['btn-qty-plus'] });
            let qtyFocusedRole = '';
            qtyAddBtn.focus = () => { qtyFocusedRole = 'add'; };
            qtyMinusBtn.focus = () => { qtyFocusedRole = 'minus'; };
            qtyPlusBtn.focus = () => { qtyFocusedRole = 'plus'; };
            const qtyWrap = makeElement({ id: 'qty-10' });
            qtyWrap.querySelector = sel => ({ '.btn-add': qtyAddBtn, '.btn-qty-minus': qtyMinusBtn, '.btn-qty-plus': qtyPlusBtn }[sel] || null);
            const qtyItemEl = makeElement({
                classes: ['menu-item'],
                dataset: { id: '10', nama: 'Seblak', title: 'seblak', search: 'seblak pedas', rasa: '', katId: '1', harga: '12000', available: '1', order: '0' },
            });
            const qtyItem2El = makeElement({
                classes: ['menu-item'],
                dataset: { id: '11', nama: 'Es Teh', title: 'es teh', search: 'es teh', rasa: '', katId: '1', harga: '5000', available: '1', order: '1' },
            });
            const qtySearchInput = makeElement({ id: 'searchMenuInput', value: '' });
            const qtySortSelect = makeElement({ id: 'menuSortSelect', value: '' });
            const qtyWinListeners = {};
            const qtyDoc = {
                body: { style: {} },
                activeElement: qtyAddBtn,
                getElementById: id => ({
                    'qty-10': qtyWrap,
                    searchMenuInput: qtySearchInput,
                    menuSortSelect: qtySortSelect,
                    searchMenuClear: makeElement(),
                    katNav: makeElement(),
                    menuFlatList: makeElement(),
                    menuGroupedList: makeElement(),
                    emptyMenu: makeElement(),
                    visibleMenuCount: makeElement(),
                    cartFloat: makeElement({ id: 'cartFloat' }),
                    cartCount: makeElement(),
                    cartItems: makeElement(),
                    cartTotal: makeElement(),
                    cartTotalDrawer: makeElement(),
                    cartItemsList: makeElement(),
                    checkoutButton: makeElement(),
                    'kat-list-1': makeElement(),
                }[id] || null),
                querySelector: sel => (sel === '.menu-item[data-id="10"]' ? qtyItemEl : null),
                querySelectorAll: sel => (sel === '.menu-item' ? [qtyItemEl, qtyItem2El] : []),
                addEventListener() {},
            };
            qtyAddBtn.closest = sel => (sel === '#qty-10' ? qtyWrap : null);
            qtyMinusBtn.closest = sel => (sel === '#qty-10' ? qtyWrap : null);
            qtyPlusBtn.closest = sel => (sel === '#qty-10' ? qtyWrap : null);
            const qtyPmSrc = fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
                + '\n' + extractScripts('public/page_menu.php')[0]
                    .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 9;')
                    .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
                    .replace(/search: [^\n]*/, 'search: "",')
                    .replace(/rasa: [^\n]*/, 'rasa: "",')
                    .replace(/kat: [^\n]*/, 'kat: 0,')
                    .replace(/terlaris: [^\n]*/, 'terlaris: false,')
                    .replace(/tersedia: [^\n]*/, 'tersedia: false,')
                    .replace(/sort: [^\n]*/, 'sort: "",');
            const qtyCtx = {
                URLSearchParams,
                setTimeout,
                clearTimeout,
                localStorage: makeStorage(),
                window: {
                    location: { origin: 'https://streetfood.example', pathname: '/public/page_menu.php', search: '?id_toko=9', hash: '' },
                    history: { replaceState() {} },
                    addEventListener(t, fn) { (qtyWinListeners[t] ||= []).push(fn); },
                },
                document: qtyDoc,
            };
            vm.runInNewContext(qtyPmSrc, qtyCtx);
            qtyCtx.addToCart(10);
            assert.equal(qtyFocusedRole, 'plus');
            qtyDoc.activeElement = qtyPlusBtn;
            qtyCtx.addToCart(10);
            assert.equal(qtyFocusedRole, 'plus');
            qtyDoc.activeElement = qtyMinusBtn;
            qtyCtx.changeQty(10, -1);
            assert.equal(qtyFocusedRole, 'minus');
            qtyCtx.changeQty(10, -1);
            assert.equal(qtyFocusedRole, 'add');

            qtySearchInput.value = 'es teh';
            qtySortSelect.value = 'harga_asc';
            qtyWinListeners.pageshow.forEach(fn => fn());
            assert.equal(qtyItemEl.hidden, true);
            assert.equal(qtyItem2El.hidden, false);

            const mediaSrc = fs.readFileSync(path.join(rootDir, 'app/views/layout/media.php'), 'utf8');
            assert.ok(!mediaSrc.includes('<label class="form-label"><?= e($previewLabel) ?></label>'));
            assert.ok(mediaSrc.includes('<span class="form-label d-block"><?= e($previewLabel) ?></span>'));
            assert.match(formCss, /\.btn:focus-visible/);
            assert.match(formCss, /\.page-link:focus-visible/);
            assert.match(formCss, /\.track-auto-refresh-btn:focus-visible/);
            assert.match(formCss, /\.form-check-input:focus-visible/);
            assert.match(formCss, /\.admin-brand:focus-visible/);
            assert.match(formCss, /\.checkbox-card input:focus-visible/);
            assert.match(formCss, /\.rating-badge:focus-visible/);

            const styleCssFull = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
            const loginCssFull = fs.readFileSync(path.join(rootDir, 'public/assets/auth/login.css'), 'utf8');
            assert.match(styleCssFull, /\.logo:focus-visible/);
            assert.match(styleCssFull, /\.quick-order-input:focus-visible/);
            assert.match(styleCssFull, /\.sort-select:focus-visible/);
            assert.match(loginCssFull, /\.form-control-kustom:focus-visible/);
            assert.doesNotMatch(loginCssFull, /\.kustom-checkbox/);

            // streetfoodBindSubmitGuard locks after valid submit and restores HTML/text on pageshow
            const guardWinListeners = {};
            const guardForm = makeElement({ id: 'gForm' });
            const guardBtn = makeElement({ innerHTML: '<b>Kirim</b>', textContent: 'Kirim' });
            let allowSubmit = false;
            let onSubmitCalls = 0;
            const guardTestCtx = {
                window: { addEventListener: (t, fn) => { (guardWinListeners[t] ||= []).push(fn); } },
                document: { getElementById: () => null, querySelectorAll: () => [] },
            };
            vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8'), guardTestCtx);
            guardTestCtx.window.streetfoodBindSubmitGuard(guardForm, guardBtn, {
                pendingText: 'Mengirim...',
                restoreHtml: true,
                beforeSubmit: () => allowSubmit,
                onSubmit: () => { onSubmitCalls += 1; },
            });
            let blockedByValidation = false;
            guardForm.dispatchEvent('submit', { preventDefault() { blockedByValidation = true; } });
            assert.equal(blockedByValidation, true);
            assert.equal(guardBtn.disabled, false);
            assert.equal(onSubmitCalls, 0);

            allowSubmit = true;
            let lockedSubmit = false;
            guardForm.dispatchEvent('submit', { preventDefault() { lockedSubmit = true; } });
            assert.equal(lockedSubmit, false);
            assert.equal(guardBtn.disabled, true);
            assert.equal(guardBtn.textContent, 'Mengirim...');
            assert.equal(onSubmitCalls, 1);
            guardForm.dispatchEvent('submit', { preventDefault() { lockedSubmit = true; } });
            assert.equal(lockedSubmit, true);

            (guardWinListeners.pageshow || []).forEach(fn => fn());
            assert.equal(guardBtn.disabled, false);
            assert.equal(guardBtn.innerHTML, '<b>Kirim</b>');

            // order_success.php binds streetfoodBindPublicAutoRefresh for active receipts
            const receiptAutoScripts = extractScripts('public/order_success.php');
            assert.equal(receiptAutoScripts.length, 2);
            const recBar = makeElement({ id: 'receiptAutoRefreshBar', dataset: { refreshUrl: 'order_success.php?id=88&toko=2' } });
            const recText = makeElement({ id: 'receiptAutoRefreshText', textContent: '' });
            const recBtn = makeElement({ id: 'toggleReceiptRefreshBtn', textContent: 'Jeda' });
            const recSess = makeStorage();
            let recScheduled = 0;
            const recCtx = {
                sessionStorage: recSess,
                localStorage: makeStorage(),
                setTimeout(fn, ms) { if (ms === 30000) recScheduled += 1; return recScheduled; },
                clearTimeout() {},
                window: { location: { href: 'https://streetfood.example/public/order_success.php?id=88&toko=2' } },
                document: {
                    hidden: false,
                    getElementById: (id) => ({ receiptAutoRefreshBar: recBar, receiptAutoRefreshText: recText, toggleReceiptRefreshBtn: recBtn }[id] || null),
                    querySelectorAll: () => [],
                    addEventListener() {},
                },
            };
            vm.runInNewContext(
                fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8') + '\n' + receiptAutoScripts[1],
                recCtx
            );
            assert.equal(recScheduled, 1);
            recBtn.dispatchEvent('click');
            assert.equal(recSess.getItem('streetfood_receipt_autorefresh_paused'), '1');
            assert.equal(recBtn.getAttribute('aria-pressed'), 'true');

            // cek_pesanan.php binds submit guard on lookup form and restores HTML on pageshow
            const lookupWinListeners = {};
            const lookupBtn = makeElement({ classes: ['btn-track-submit'], innerHTML: '<i class="fas fa-search"></i> Lacak Pesanan', textContent: 'Lacak Pesanan' });
            const lookupForm = makeElement();
            lookupForm.querySelector = (sel) => (sel === '.btn-track-submit' ? lookupBtn : null);
            lookupForm.reportValidity = () => {};
            const lookupPhone = makeElement({ id: 'no_telepon', value: '081234567890' });
            lookupPhone.closest = () => lookupForm;
            lookupPhone.setCustomValidity = () => {};
            const lookupId = makeElement({ id: 'id_pesanan', value: '42' });
            lookupId.closest = () => lookupForm;
            const lookupCtx = {
                localStorage: makeStorage(),
                sessionStorage: makeStorage(),
                setTimeout,
                clearTimeout,
                window: {
                    location: { href: 'https://streetfood.example/public/cek_pesanan.php' },
                    addEventListener(t, fn) { (lookupWinListeners[t] ||= []).push(fn); },
                },
                document: {
                    hidden: false,
                    getElementById: (id) => ({ id_pesanan: lookupId, no_telepon: lookupPhone }[id] || null),
                    querySelectorAll: () => [],
                    addEventListener() {},
                },
            };
            vm.runInNewContext(
                fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8')
                    + '\n' + extractScripts('public/cek_pesanan.php')[0].replace(/const verifiedOrder = [\s\S]*?;/, 'const verifiedOrder = null;'),
                lookupCtx
            );
            let lookupSecondPrevented = false;
            lookupForm.dispatchEvent('submit', { preventDefault() { lookupSecondPrevented = true; } });
            assert.equal(lookupSecondPrevented, false);
            assert.equal(lookupBtn.disabled, true);
            assert.equal(lookupBtn.textContent, 'Mencari...');
            lookupForm.dispatchEvent('submit', { preventDefault() { lookupSecondPrevented = true; } });
            assert.equal(lookupSecondPrevented, true);
            (lookupWinListeners.pageshow || []).forEach(fn => fn());
            assert.equal(lookupBtn.disabled, false);
            assert.equal(lookupBtn.innerHTML, '<i class="fas fa-search"></i> Lacak Pesanan');

            // index.php & page_menu.php clear search inputs on Escape
            const escHomeSearch = makeElement({ id: 'searchInput', value: 'sate' });
            const escHomeClear = makeElement({ id: 'searchClear' });
            const escHomeSort = makeElement({ id: 'sortSelect', value: '', options: [{ value: '' }] });
            const escHomeCount = makeElement({ id: 'countVisible', textContent: '0' });
            const escHomeEmpty = makeElement({ id: 'emptyState' });
            const escHomeAllChip = makeElement({ id: 'chip-all' });
            let escHomeUrl = '';
            const escHomeCtx = {
                localStorage: makeStorage(),
                setTimeout,
                clearTimeout,
                setInterval() {},
                URLSearchParams,
                Intl,
                window: {
                    location: { pathname: '/public/index.php', search: '?q=sate' },
                    history: { replaceState(_s, _t, u) { escHomeUrl = u; } },
                },
                document: {
                    hidden: false,
                    getElementById: (id) => ({
                        searchInput: escHomeSearch,
                        searchClear: escHomeClear,
                        sortSelect: escHomeSort,
                        countVisible: escHomeCount,
                        emptyState: escHomeEmpty,
                        'chip-all': escHomeAllChip,
                        storesGrid: makeElement({ appendChild() {} }),
                    }[id] || null),
                    querySelectorAll: () => [],
                },
            };
            vm.runInNewContext(extractScripts('public/index.php')[0], escHomeCtx);
            let escHomePrevented = false;
            escHomeSearch.dispatchEvent('keydown', { key: 'Escape', preventDefault() { escHomePrevented = true; } });
            assert.equal(escHomePrevented, true);
            assert.equal(escHomeSearch.value, '');
            assert.equal(escHomeClear.classList.contains('show'), false);
            assert.equal(escHomeUrl, '/public/index.php');

            const escPmInput = makeElement({ id: 'searchMenuInput', value: 'bakso' });
            const escPmClear = makeElement({ id: 'searchMenuClear', classes: ['show'] });
            const escPmItem = makeElement({ classes: ['menu-item'], dataset: { search: 'bakso urat', katId: '1', id: '1', available: '1', nama: 'Bakso Urat', harga: '15000', order: '0' } });
            const escPmSrc = extractScripts('public/page_menu.php')[0]
                .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 9;')
                .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
                .replace(/search: [^\n]*/, 'search: "bakso",')
                .replace(/rasa: [^\n]*/, 'rasa: "",')
                .replace(/kat: [^\n]*/, 'kat: 0,')
                .replace(/terlaris: [^\n]*/, 'terlaris: false,')
                .replace(/tersedia: [^\n]*/, 'tersedia: false,')
                .replace(/sort: [^\n]*/, 'sort: "",');
            let escPmUrl = '';
            const escPmCtx = {
                localStorage: makeStorage(),
                setTimeout,
                clearTimeout,
                setInterval() {},
                URLSearchParams,
                window: {
                    location: { pathname: '/public/page_menu.php', search: '?id_toko=9&search_menu=bakso' },
                    history: { replaceState(_s, _t, u) { escPmUrl = u; } },
                },
                document: {
                    hidden: false,
                    getElementById: (id) => ({
                        searchMenuInput: escPmInput,
                        searchMenuClear: escPmClear,
                        cartCount: makeElement(),
                        cartItems: makeElement(),
                        cartTotal: makeElement(),
                        cartTotalDrawer: makeElement(),
                        cartFloat: makeElement(),
                        menuFlatList: makeElement(),
                        menuGroupedList: makeElement(),
                    }[id] || null),
                    querySelectorAll: (sel) => (sel === '.menu-item' ? [escPmItem] : []),
                },
            };
            vm.runInNewContext(escPmSrc, escPmCtx);
            let escPmPrevented = false;
            escPmInput.dispatchEvent('keydown', { key: 'Escape', preventDefault() { escPmPrevented = true; } });
            assert.equal(escPmPrevented, true);
            assert.equal(escPmInput.value, '');
            assert.equal(escPmClear.classList.contains('show'), false);
            assert.equal(escPmUrl, '/public/page_menu.php?id_toko=9');

            assert.match(formCss, /\.admin-nav \.nav-link:focus-visible/);
            assert.match(formCss, /\.modal-content \.btn-close:focus-visible/);
            assert.match(formCss, /\.order-status-badge:focus-visible/);
            assert.match(formCss, /\.hero-wa-link:focus-visible/);
            assert.match(formCss, /\.admin-cancel-reason-input:focus-visible/);
            assert.match(formCss, /\.dashboard-hours-form input:focus-visible/);

            assert.match(styleCssFull, /\.mitra-row \.bayar-badge/);
            assert.match(styleCssFull, /\.reviews-older-note a:focus-visible/);
            assert.match(styleCssFull, /\.courier-call-link[\s\S]*?color:\s*#111827\s*!important/);
            assert.match(styleCssFull, /\.track-cancel-reason[\s\S]*?color:\s*#991b1b\s*!important/);
            assert.match(styleCssFull, /\.modal\.show \.admin-alert-error[\s\S]*?color:\s*#991b1b\s*!important/);
            assert.match(styleCssFull, /body:not\(\.modal-open\) \.order-summary-item strong[\s\S]*?color:\s*#111827\s*!important/);

            // Verify store popularity sort (pesanan_desc) on public/index.php
            const popGridChildren = [];
            const popCardA = makeElement({ classes: ['store-card'], dataset: { id: '1', order: '0', orders: '2', rating: '4.9', reviewCount: '10', title: 'alpha', nama: 'alpha', jamBuka: '08:00', jamTutup: '22:00', paused: '0', hasAvail: '1', minHarga: '10000' } });
            const popCardB = makeElement({ classes: ['store-card'], dataset: { id: '2', order: '1', orders: '15', rating: '4.5', reviewCount: '4', title: 'beta', nama: 'beta', jamBuka: '08:00', jamTutup: '22:00', paused: '0', hasAvail: '1', minHarga: '12000' } });
            const popGrid = makeElement({ id: 'storesGrid' });
            popGrid.appendChild = (c) => { popGridChildren.push(c); return c; };
            const popSort = makeElement({ id: 'sortSelect', value: 'pesanan_desc', options: [{ value: '' }, { value: 'pesanan_desc' }] });
            const popCtx = {
                localStorage: makeStorage(),
                setTimeout,
                clearTimeout,
                setInterval() {},
                URLSearchParams,
                Intl,
                window: {
                    location: { pathname: '/public/index.php', search: '?sort=pesanan_desc' },
                    history: { replaceState() {} },
                },
                document: {
                    hidden: false,
                    getElementById: (id) => ({
                        searchInput: makeElement({ id: 'searchInput' }),
                        searchClear: makeElement({ id: 'searchClear' }),
                        sortSelect: popSort,
                        countVisible: makeElement({ id: 'countVisible' }),
                        emptyState: makeElement({ id: 'emptyState' }),
                        'chip-all': makeElement({ id: 'chip-all' }),
                        storesGrid: popGrid,
                    }[id] || null),
                    querySelectorAll: (sel) => (sel === '.store-card' ? [popCardA, popCardB] : []),
                },
            };
            vm.runInNewContext(extractScripts('public/index.php')[0], popCtx);
            assert.equal(popGridChildren.map(c => c.dataset.id).join(','), '2,1');

            // Verify footer tel digit guard and pesanan cancel-reason focus
            const telForm = makeElement({ dataset: {} });
            const badTelField = makeElement({ value: '12345' });
            badTelField.required = true;
            let telValidityMsg = '';
            let telReported = false;
            badTelField.setCustomValidity = (msg) => { telValidityMsg = msg; };
            telForm.querySelectorAll = (sel) => (sel.includes('tel') ? [badTelField] : []);
            telForm.reportValidity = () => { telReported = true; };
            vm.runInNewContext(extractScripts('app/views/layout/footer.php')[0], {
                window: { addEventListener() {} },
                document: {
                    querySelectorAll(sel) {
                        if (sel.includes('type="tel"')) return [badTelField];
                        if (sel.includes('proses_tambah.php')) return [telForm];
                        return [];
                    },
                },
            });
            let telBlocked = false;
            telForm.dispatchEvent('submit', { preventDefault() { telBlocked = true; } });
            assert.equal(telBlocked, true);
            assert.equal(telReported, true);
            assert.match(telValidityMsg, /6 digit/);
            badTelField.value = '08123456';
            badTelField.dispatchEvent('input');
            assert.equal(telValidityMsg, '');

            const orderSelect = makeElement({ value: 'baru' });
            const orderReasonInput = makeElement({ value: '' });
            let reasonFocused = false;
            orderReasonInput.focus = () => { reasonFocused = true; };
            const orderRowForm = makeElement({});
            orderRowForm.querySelector = (sel) => (sel === '[data-cancel-reason]' ? orderReasonInput : null);
            orderSelect.closest = () => orderRowForm;
            vm.runInNewContext(extractScripts('admin/pesanan/pesanan.php')[0], {
                window: { location: { origin: 'http://localhost' } },
                document: {
                    hidden: false,
                    addEventListener() {},
                    getElementById: () => null,
                    querySelectorAll: (sel) => (sel === '[data-status-select]' ? [orderSelect] : []),
                },
            });
            orderSelect.value = 'dibatalkan';
            orderSelect.dispatchEvent('change');
            assert.equal(orderReasonInput.hidden, false);
            assert.equal(orderReasonInput.disabled, false);
            assert.equal(reasonFocused, true);

            // Verify unified receipt.js recent-orders helper sanitizes corrupt IDs and caps at 8
            const recentStorage = makeStorage({
                streetfood_recent_orders: JSON.stringify([
                    { id: 0, toko: 'Bad Zero' },
                    { id: 'abc', toko: 'Bad NaN' },
                    { id: 101, toko: 'Valid 1', total: 10000, created_at: '01 Dec' },
                ]),
            });
            const recentWin = {};
            vm.runInNewContext(fs.readFileSync(path.join(rootDir, 'public/assets/js/receipt.js'), 'utf8'), {
                localStorage: recentStorage,
                sessionStorage: makeStorage(),
                window: recentWin,
                document: { getElementById: () => null },
                navigator: {},
            });
            assert.equal(recentWin.streetfoodReadRecentOrders().map(o => o.id).join(','), '101');
            recentWin.streetfoodRememberRecentOrder({ id: -5, toko: 'Invalid' });
            assert.equal(recentWin.streetfoodReadRecentOrders().map(o => o.id).join(','), '101');
            for (let idx = 201; idx <= 209; idx += 1) {
                recentWin.streetfoodRememberRecentOrder({ id: idx, toko: 'Toko ' + idx, total: 15000, created_at: '24 Dec' });
            }
            const cappedOrders = recentWin.streetfoodReadRecentOrders();
            assert.equal(cappedOrders.length, 8);
            assert.equal(cappedOrders[0].id, 209);
            assert.equal(cappedOrders[7].id, 202);
            recentWin.streetfoodClearRecentOrders();
            assert.equal(recentWin.streetfoodReadRecentOrders().length, 0);
            assert.equal(recentStorage.getItem('streetfood_recent_orders'), null);

            // Verify unified receipt.js favorite-stores helpers sanitize invalid IDs
            recentStorage.setItem('streetfood_favorite_stores', JSON.stringify(['abc', '12', 0, '4']));
            assert.equal([...recentWin.streetfoodReadFavoriteStores()].join(','), '12,4');
            recentWin.streetfoodWriteFavoriteStores(new Set(['9', 'bad', '15']));
            assert.equal(recentStorage.getItem('streetfood_favorite_stores'), JSON.stringify(['9', '15']));

            // Verify unified receipt.js customer-profile helpers normalize & clear safely
            recentStorage.setItem('streetfood_customer_profile', JSON.stringify(['invalid']));
            assert.equal(recentWin.streetfoodReadCustomerProfile(), null);
            recentWin.streetfoodWriteCustomerProfile({ nama: '  Budi  ', telepon: ' 08123456789 ', alamat: '  Jl. Gegerkalong  ' });
            assert.deepEqual({ ...recentWin.streetfoodReadCustomerProfile() }, {
                nama: 'Budi',
                telepon: '08123456789',
                alamat: 'Jl. Gegerkalong',
            });
            recentWin.streetfoodClearCustomerProfile();
            assert.equal(recentWin.streetfoodReadCustomerProfile(), null);

            // Verify unified receipt.js per-store cart helpers sanitize invalid keys/values & clamp qty
            recentStorage.setItem('streetfood_cart_toko_12', JSON.stringify({
                '0': { nama: 'Invalid Zero', harga: 5000, qty: 2 },
                '-5': { nama: 'Invalid Neg', harga: 5000, qty: 1 },
                'abc': { nama: 'Invalid Alpha', harga: 5000, qty: 1 },
                '8': { nama: 'Negative Price', harga: -100, qty: 1 },
                '9': { nama: 'Zero Qty', harga: 5000, qty: 0 },
                '10': { nama: 'Mie Yamin', harga: 15000, foto: 'a.jpg', qty: 150 },
                '11': { qty: 2 },
            }));
            assert.deepEqual(JSON.parse(JSON.stringify(recentWin.streetfoodReadStoreCart(12))), {
                '10': { nama: 'Mie Yamin', harga: 15000, foto: 'a.jpg', qty: 99 },
                '11': { nama: '', harga: 0, foto: '', qty: 2 },
            });
            recentWin.streetfoodWriteStoreCart(12, {
                '0': { nama: 'Skip Zero', harga: 5000, qty: 1 },
                '15': { nama: 'Bakso', harga: 12000, qty: 3 },
            });
            assert.deepEqual(JSON.parse(JSON.stringify(recentWin.streetfoodReadStoreCart(12))), {
                '15': { nama: 'Bakso', harga: 12000, foto: '', qty: 3 },
            });
            recentWin.streetfoodClearStoreCart(12);
            assert.deepEqual(JSON.parse(JSON.stringify(recentWin.streetfoodReadStoreCart(12))), {});
            assert.equal(recentStorage.getItem('streetfood_cart_toko_12'), null);

            // Verify toggleReviewsBtn aria-expanded sync in page_menu.php and CSS print/focus rules
            const toggleRevBtn = makeElement({ id: 'toggleReviewsBtn', dataset: { expanded: '0', defaultExpanded: '0' } });
            const revCards = Array.from({ length: 7 }, (_, i) => makeElement({
                classes: ['review-card', ...(i >= 5 ? ['is-hidden-review'] : [])],
                dataset: { rating: '5', order: String(i) },
            }));
            const revList = makeElement({ id: 'reviewsList' });
            const revEls = {
                reviewsList: revList,
                toggleReviewsBtn: toggleRevBtn,
                reviewRatingFilter: makeElement({ value: '0' }),
                reviewSortSelect: makeElement({ value: 'newest' }),
            };
            const revCtx = {
                STORE_ID: 1,
                STORE_CAN_ORDER: true,
                localStorage: makeStorage(),
                sessionStorage: makeStorage(),
                setTimeout,
                clearTimeout,
                window: { location: { pathname: '/public/page_menu.php', search: '', hash: '' }, history: { replaceState() {} }, addEventListener() {} },
                document: {
                    getElementById: (id) => (revEls[id] ||= makeElement({ id })),
                    querySelectorAll: (sel) => (sel === '#reviewsList .review-card' ? revCards : []),
                },
            };
            const revScript = extractScripts('public/page_menu.php')[0]
                .replace(/const STORE_ID = [^\n]*;/, 'const STORE_ID = 1;')
                .replace(/const STORE_CAN_ORDER = [^\n]*;/, 'const STORE_CAN_ORDER = true;')
                .replace(/search: [^\n]*/, 'search: "",')
                .replace(/rasa: [^\n]*/, 'rasa: "",')
                .replace(/kat: [^\n]*/, 'kat: 0,')
                .replace(/terlaris: [^\n]*/, 'terlaris: false,')
                .replace(/tersedia: [^\n]*/, 'tersedia: false,')
                .replace(/sort: [^\n]*/, 'sort: "",');
            vm.runInNewContext(revScript, revCtx);
            assert.equal(toggleRevBtn.getAttribute('aria-expanded'), 'false');
            revCtx.toggleMoreReviews();
            assert.equal(toggleRevBtn.getAttribute('aria-expanded'), 'true');

            const styleCssText = fs.readFileSync(path.join(rootDir, 'public/assets/css/style.css'), 'utf8');
            const formCssText = fs.readFileSync(path.join(rootDir, 'public/assets/css/form.css'), 'utf8');
            assert.match(styleCssText, /\.success-icon\s*\{[\s\S]*?#166534/);
            assert.match(styleCssText, /\.success-icon\.is-cancelled\s*\{[\s\S]*?#991b1b/);
            assert.match(styleCssText, /\.status-badge-dikirim,\s*\.order-status-dikirim\s*\{[\s\S]*?#075985/);
            assert.match(styleCssText, /\.item-unit-price\s*\{/);
            assert.match(styleCssText, /\.hero-name-title\s*\{/);
            assert.match(styleCssText, /\.track-result-top h1,\s*\.track-result-top h2\s*\{/);
            assert.match(styleCssText, /\.track-result h1,\s*\.track-result h2\s*\{/);
            assert.match(styleCssText, /\.courier-call-link,\s*\.hero-tel-link\s*\{/);
            assert.match(styleCssText, /\.checkout-store-meta span\s*\{[\s\S]*?flex-wrap:\s*wrap/);
            assert.match(styleCssText, /\.review-write-link:focus-visible/);
            assert.match(formCssText, /\.custom-badge:focus-visible/);
            assert.match(formCssText, /\.review-dist-item:focus-visible/);
            assert.match(formCssText, /\.form-control:focus-visible/);
            assert.match(styleCssText, /\.recent-order-chip\s*\{[\s\S]*?text-decoration:\s*none;/);
        }
    }
}

console.log('All JS behavior checks passed.');
