# Architectural & Engineering Decisions

## 1. Mempertahankan Stack PHP Native (MySQLi) + Docker Apache
- **Keputusan:** Tetap menggunakan PHP 8.5 native dengan `mysqli` prepared statements, Bootstrap 5 (admin), dan vanilla JS/CSS (storefront).
- **Alasan (Ponytail):** Codebase berjalan ringan, cepat dipahami, sudah memiliki konfigurasi Docker (`Dockerfile`, `docker-compose.yml`, `apache-vhost.conf`) serta helper keamanan terpusat di `app/config/security.php`. Tidak ada kebutuhan mendesak untuk migrasi ke framework besar.

## 2. Otorisasi Struk Pesanan Berbasis Sesi (`recent_orders`)
- **Keputusan:** `public/process_order.php` menyimpan pasangan `[id_pesanan => id_toko]` ke `$_SESSION['recent_orders']` (maks. 20 entri terbaru), dan `public/order_success.php` mewajibkan kecocokan sesi atau mengarahkan ke `public/cek_pesanan.php?id=...`.
- **Alasan:** Menutup celah enumerasi PII pelanggan (nama, nomor telepon, catatan) lewat parameter URL berurutan tanpa menambah tabel token baru di database.
- **Batas (`shortcut` konseptual):** Jika cookie sesi pelanggan hilang/kedaluwarsa setelah memesan, mereka diarahkan ke halaman lacak pesanan dan cukup memasukkan nomor telepon untuk verifikasi.

## 3. Validasi & Sinkronisasi Relasi Terallowlist di `app/config/security.php`
- **Keputusan:** Menyediakan `assert_existing_ids()` dan `sync_relation_ids()` dengan allowlist literal tabel/kolom untuk modul `admin/toko` dan `admin/menu`.
- **Alasan:** Menghilangkan duplikasi loop `DELETE`/`INSERT` dan mencegah error SQL foreign-key mentah ketika ID relasi tidak valid, tanpa menambah layer ORM atau kelas abstrak baru.

## 4. Test Runner CLI Tanpa Dependency Eksternal (`tests/security_checks.php` & `tests/db_integration_checks.php`)
- **Keputusan:** Menambahkan script PHP CLI murni tanpa Composer/PHPUnit untuk menguji validator input, parser keranjang, dan integrasi MySQL (dalam transaksi yang di-rollback).
- **Alasan:** Lingkungan lokal dan cronjob dapat menjalankan verifikasi deterministik hanya dengan `php tests/security_checks.php` dan `php tests/db_integration_checks.php`.

## 5. Rate Limiting Berbasis File-Lock Per `REMOTE_ADDR`
- **Keputusan:** Mengubah `is_rate_limited()`, `record_rate_attempt()`, dan `clear_rate_limit()` di `app/config/security.php` dari penyimpanan sesi (`$_SESSION`) ke file JSON per `hash('sha256', $bucket . '|' . $ip)` yang disinkronkan dengan `flock()` di direktori sementara sistem.
- **Alasan (Ponytail):** Menutup bypass rate-limit lewat penghapusan cookie sesi tanpa perlu menambah tabel database baru atau layanan Redis selama aplikasi berjalan pada satu host.
- **Batas (`shortcut`):** `app/config/security.php` — rate limit disimpan per `REMOTE_ADDR` di temp files lokal; migrasi ke Redis/tabel DB diperlukan jika aplikasi di-scale horizontal ke multi-node.

## 6. Sitemap Dinamis via `public/sitemap.php` + Rewrite Apache
- **Keputusan:** Mengganti file statis `public/sitemap.xml` dengan `public/sitemap.php` dan aturan rewrite `public/.htaccess` (`sitemap.xml` → `sitemap.php`).
- **Alasan:** Seluruh toko yang terdaftar di tabel `toko` otomatis masuk ke sitemap tanpa perlu regenerate manual setelah admin menambah/menghapus toko.

## 7. Multi-Tenant Role (`admin` vs `toko`) di Panel Admin
- **Keputusan:** Menambahkan kolom `role` (`admin` / `toko`), `id_toko`, dan `is_active` pada tabel `users`, lalu memperluas `require_admin(array $allowedRoles = ['admin', 'toko'])` dan `current_user_store_id()` di `app/config/app.php` untuk membatasi akses dan query di modul `admin/` yang sama tanpa membuat portal terpisah. Sejak 2026-11-29 siang, `require_admin()` juga memverifikasi `is_active`, `role`, dan `id_toko` langsung ke tabel `users` pada setiap request terautentikasi (menggunakan koneksi idempoten di `app/config/database.php`).
- **Alasan (Ponytail):** Pemilik toko (UMKM) berbagi UI dashboard, menu, pesanan, dan edit toko yang sudah ada sehingga duplikasi view/form nyaris nol, sementara penonaktifan akun langsung menghentikan sesi aktif tanpa tabel session store terpisah.

## 8. Tracking Mitra Pengiriman & Pembayaran di Tabel `pesanan`
- **Keputusan:** Menambahkan `id_mitra` dan `id_metode` (nullable FK ke `mitra` & `bayar`) serta status `'dikirim'` pada `pesanan`, dengan migrasi SQL terpisah di `database/migrations/2026_11_29_roles_and_delivery.sql` untuk instance database yang sudah ada.
- **Alasan:** Pelanggan dapat memilih pembayaran dan mitra pengiriman dari opsi yang dimiliki toko saat checkout, dan toko/admin dapat menetapkan mitra pengiriman serta memperbarui progres pengiriman hingga `'dikirim'` dan `'selesai'`.

## 9. Ketersediaan Menu (`menu.is_available`), Ekspor CSV Aman, dan Uji E2E HTTP
- **Keputusan:** Menambahkan kolom `menu.is_available` (`TINYINT(1) DEFAULT 1`) via `database/migrations/2026_11_29_menu_availability.sql` (menjaga riwayat `detail_pesanan` tetap utuh tanpa menghapus menu), menyatukan filter pesanan di `admin/pesanan/_filters.php` untuk `pesanan.php` dan `export_csv.php` (dilengkapi `csv_safe_cell()` anti formula-injection), serta menambahkan `tests/http_e2e_checks.php` berbasis PHP built-in server + `curl`.
- **Alasan (Ponytail):** Satu flag boolean pada `menu` menyelesaikan stok habis dari admin hingga validasi server checkout tanpa sistem inventori kompleks, dan `http_e2e_checks.php` memverifikasi seluruh alur HTTP nyata tanpa dependency eksternal di luar `php` dan `curl`.

## 10. Status Tutup Sementara Toko (`toko.is_paused`) dan Penegakan Jam Operasional di Checkout
- **Keputusan:** Menambahkan kolom `toko.is_paused` (`TINYINT(1) DEFAULT 0`) via `database/migrations/2026_11_29_store_pause.sql`, memperluas `is_store_open()` serta menambahkan `store_closed_reason()` di `app/config/app.php`, lalu menegakkannya di `public/page_menu.php`, `public/checkout.php`, dan `public/process_order.php` serta menyediakan kontrol cepat di `admin/toko/toggle_pause.php`, `admin/dashboard.php`, `admin/toko/toko.php`, dan `admin/toko/edit_toko.php`.
- **Alasan (Ponytail):** Pemilik UMKM dapat menutup toko mendadak dengan satu klik tanpa mengubah jadwal jam buka permanen, sementara seluruh aturan buka/tutup/libur terpusat di satu pasangan fungsi bersama (`is_store_open` & `store_closed_reason`). Di `tests/http_e2e_checks.php`, jam buka toko uji disetel ke `00:00-23:59` selama pengujian (dan dipulihkan di `finally`) agar uji E2E tetap deterministik pada jam berapa pun CI/cron berjalan.

## 11. Alamat Pengantaran Opsional, Tautan Kurir Bertoken Kriptografis, dan Bulk Menu Availability
- **Keputusan:** Menambahkan kolom `pesanan.alamat_pengiriman` (`VARCHAR(255)`) dan `pesanan.delivery_token` (`VARCHAR(64) UNIQUE`) via `database/migrations/2026_11_30_delivery_tracking.sql`; menyediakan halaman kurir ringan `public/kurir.php` yang mengizinkan transisi status monotonik (`baru`/`diproses` → `dikirim` → `selesai`) lewat `courier_allowed_next_status()` + CSRF + rate limit, merotasi token saat mitra berubah dan mencabutnya saat kembali ke ambil langsung di `admin/pesanan/update_status.php`; serta menyediakan aksi massal menu via `admin/menu/bulk_availability.php` dengan atribut HTML5 `form="bulkMenuForm"` (tanpa nested `<form>`) dan helper bersama `admin/menu/_filters.php`.
- **Alasan (Ponytail):** Kurir/mitra dapat langsung mengonfirmasi pengantaran dari tautan unik 128-bit (`bin2hex(random_bytes(16))`) tanpa menambah tabel user/role baru atau manajemen akun kurir penuh, sementara pelanggan tetap bebas memilih ambil langsung tanpa mengisi alamat.
- **Batas (`shortcut` konseptual):** Tautan kurir bersifat *bearer link* per pesanan; jika tautan terlanjur dibagikan ke kurir yang salah, pemilik toko cukup mengganti atau mengosongkan pilihan mitra di `admin/pesanan/pesanan.php` untuk merotasi/mencabut token seketika.

## 12. Runner Migrasi CLI & Entrypoint Docker (`database/migrate.php`, `docker/entrypoint.sh`)
- **Keputusan:** Menambahkan runner PHP CLI `database/migrate.php` (dengan tabel pelacakan `schema_migrations`, deteksi baseline kolom legacy via `INFORMATION_SCHEMA.COLUMNS`, mode `--check`, dan `--wait=<detik>`) yang dipanggil otomatis oleh `docker/entrypoint.sh` sebelum `apache2-foreground`, serta diverifikasi oleh `.github/workflows/ci.yml`.
- **Alasan (Ponytail):** Instance yang sudah berjalan dengan volume `db_data` lama maupun fresh import `database/db_streetfood.sql` otomatis tersinkronisasi tanpa tool migrasi pihak ketiga (Composer/Phinx) dan tanpa gagal akibat kolom yang sudah ada.

## 13. Sinkronisasi Zona Waktu Sesi MySQL (`+07:00`) & Verifikasi JS via Node `vm`
- **Keputusan:** Menyetel `SET time_zone = '+07:00'` pada koneksi di `app/config/database.php` agar `CURRENT_TIMESTAMP` dan agregasi `DATE(tanggal_pesanan)` di `admin/dashboard.php` konsisten dengan `Asia/Jakarta` di PHP; serta menambahkan `tests/js_behavior_checks.mjs` berbasis Node.js `vm` (nol dependency eksternal) untuk menguji sintaks dan logika DOM/state JS interaktif.
- **Alasan (Ponytail):** Menghilangkan selisih 7 jam antara timestamp MySQL UTC (`mysql:8.0` default) dengan label `WIB` dan filter tanggal WIB, sekaligus memberi regresi otomatis cepat untuk JS tanpa membebani repo atau runner lokal dengan Playwright/Chromium.
- **Batas (`shortcut` konseptual):** `tests/js_behavior_checks.mjs` memverifikasi logika JS pada mock DOM ringan; rendering CSS visual dan interaksi Bootstrap modal nyata tetap memerlukan browser fisik/Playwright.

## 14. Tautan WhatsApp Zero-Cost (`wa.me`) & Normalisasi Nomor Terpusat
- **Keputusan:** Memindahkan `normalize_phone_digits()`, `phone_variants()`, dan `phones_match()` dari `public/cek_pesanan.php` ke `app/config/security.php`, serta menambahkan `whatsapp_phone()`, `whatsapp_url()`, `whatsapp_share_url()`, dan `format_order_whatsapp_message()` untuk menghasilkan deep-link `wa.me` di `public/order_success.php`, `public/cek_pesanan.php`, dan modal pesanan `admin/pesanan/pesanan.php`.
- **Alasan (Ponytail):** Memberikan komunikasi instan antara pelanggan, toko UMKM, dan kurir tanpa integrasi gateway WhatsApp berbayar, daemon worker, atau secret API eksternal, sekaligus menjaga satu sumber kebenaran normalisasi nomor telepon (`08...` ↔ `628...`).

## 15. Alasan Pembatalan (`pesanan.alasan_batal`) & Timestamp Status (`pesanan.status_updated_at`)
- **Keputusan:** Menambahkan kolom `alasan_batal VARCHAR(255) DEFAULT NULL` dan `status_updated_at DATETIME DEFAULT NULL` pada tabel `pesanan` via `database/migrations/2026_11_30_order_cancellation_reason.sql`, menyinkronkan baseline kolomnya di `database/migrate.php`, serta mengosongkan `alasan_batal` secara otomatis jika pesanan dibuka kembali ke status non-dibatalkan di `admin/pesanan/update_status.php` dan memperbarui `status_updated_at = NOW()` baik di admin maupun `public/kurir.php`.
- **Alasan (Ponytail):** Cukup dua kolom nullable pada `pesanan` tanpa menambah tabel log riwayat status terpisah, sudah memberi transparansi alasan pembatalan dan waktu pembaruan terakhir kepada pelanggan dan audit CSV.

## 16. Toko Favorit Client-Side, Rekomendasi Menu Terlaris, & Rekap Item Terjual Admin
- **Keputusan:** Menyimpan daftar toko favorit pelanggan di `localStorage` (`streetfood_favorite_stores`) pada `public/index.php` dan `public/page_menu.php` (tanpa tabel wishlist/akun pelanggan), menampilkan badge/filter/sort `Terlaris` di `public/page_menu.php` langsung dari agregasi `detail_pesanan` non-dibatalkan, serta menambahkan `fetch_order_item_summary()` dan `order_items_where_sql()` di `admin/pesanan/_filters.php` untuk melayani strip ringkasan item terjual di `admin/pesanan/pesanan.php` dan ekspor `admin/pesanan/export_csv.php?mode=items`.
- **Alasan (Ponytail):** Memberikan personalisasi favorit pelanggan, social proof menu terlaris & jumlah ulasan, serta rekap item terjual harian/mingguan UMKM dengan nol perubahan skema database dan satu query agregasi bersama antara layar pesanan dan ekspor CSV.
- **Batas (`shortcut` konseptual):** Toko favorit tersimpan di `localStorage` per browser/perangkat; jika kelak platform menambahkan akun pelanggan terautentikasi, sinkronisasi server dapat ditambahkan saat itu.

## 17. Filter Pengiriman/Mitra, Ringkasan Performa Kurir, & Pencarian Pesanan Cepat di Header
- **Keputusan:** Memperluas `build_order_filters()` di `admin/pesanan/_filters.php` dengan parameter `mitra` (`direct` untuk `p.id_mitra IS NULL` atau ID mitra) agar berlaku seragam di daftar pesanan, redirect `update_status.php`, dan ekspor CSV pesanan/item; menambahkan `fetch_mitra_delivery_summary()` & `format_duration_minutes()` berbasis `TIMESTAMPDIFF(MINUTE, p.tanggal_pesanan, p.status_updated_at)` untuk `admin/dashboard.php` dan `admin/mitra/mitra.php`; serta menambahkan filter menu `Tersedia Saja` (`?tersedia=1`), form pencarian `#ID Pesanan` di header publik (`public/index.php`, `public/page_menu.php`) dengan normalisasi `#` di `public/cek_pesanan.php`, dan guard double-submit pada form checkout & ulasan.
- **Alasan (Ponytail):** Seluruh kebutuhan operasional kurir, filter laporan, dan kemudahan pelanggan di jam ramai diselesaikan dengan nol kolom/tabel database baru dan tetap memakai satu query builder filter bersama (`admin/pesanan/_filters.php`).

## 18. Akses Ulasan Ter-Scope untuk Pemilik Toko, Pengurutan Ulasan, & Riwayat Pesanan Lokal (`localStorage`)
- **Keputusan:** Membuka `admin/ulasan/ulasan.php` untuk peran `toko` secara *read-only* ter-scope ke `current_user_store_id()` sekaligus mempertahankan `admin/ulasan/hapus_ulasan.php` hanya untuk super-admin (`require_admin(['admin'])`); menambahkan allowlist pengurutan ulasan (`newest`, `oldest`, `rating_desc`, `rating_asc`) di admin dan filter/urut rating klien di `public/page_menu.php`; serta menyimpan ringkasan non-PII pesanan terakhir (`id`, `toko`, `total`, `created_at`, maks. 8 entri) ke `localStorage` (`streetfood_recent_orders`) dari `public/order_success.php` dan lookup berhasil di `public/cek_pesanan.php` tanpa melonggarkan verifikasi nomor telepon di server.
- **Alasan (Ponytail):** Pemilik UMKM dapat memantau ulasan tokonya tanpa hak menghapus ulasan negatif, dan pelanggan langsung mengingat kode pesanan terakhir di perangkatnya tanpa menambah akun pelanggan, cookie sensitif, atau tabel baru; elemen chip riwayat di `cek_pesanan.php` dibangun lewat `document.createElement` + `textContent` untuk mencegah DOM XSS.
- **Batas (`shortcut` konseptual):** Riwayat pesanan tersimpan lokal di `localStorage` per browser/perangkat (maks. 8 pesanan) dan tetap mewajibkan verifikasi nomor telepon saat melacak status di server.

## 19. Ubah Jam Operasional Cepat, Pencarian Pesanan Berbasis Menu, Pembatalan Mandiri (`baru`), Struk Ramah Cetak, & Profil Checkout Opt-In
- **Keputusan:** Menambahkan endpoint `admin/toko/update_hours.php` (memakai `require_admin()`, `verify_csrf()`, `can_access_store()`, dan `validate_time()`) beserta form ringkas di `admin/dashboard.php`; memperluas `build_order_filters()` di `admin/pesanan/_filters.php` dengan subkueri `EXISTS` pada `detail_pesanan.nama_menu` (tanpa join tambahan yang menggandakan baris); menambahkan aksi pembatalan mandiri `action=cancel_order` di `public/cek_pesanan.php` yang terikat pada verifikasi nomor telepon + pembaruan atomik `WHERE id_pesanan = ? AND status = 'baru'`; menambahkan tombol salin kode `#ID`, tombol cetak `window.print()`, serta aturan `@media print` di `public/order_success.php`, `public/cek_pesanan.php`, dan `public/assets/css/style.css`; serta menambahkan penyimpanan profil pemesan opt-in (`streetfood_customer_profile`) di `public/checkout.php`.
- **Alasan (Ponytail):** Seluruh kebutuhan operasional harian UMKM dan kenyamanan pelanggan (ubah jadwal, cari pesanan per menu, batal order baru sebelum diproses, cetak struk PDF/kertas, dan checkout ulang) tuntas tanpa perubahan skema database, tanpa tabel profil pelanggan, dan tanpa dependency JS/PDF eksternal.
- **Batas (`shortcut` konseptual):** Pembatalan mandiri hanya diizinkan selama `status = 'baru'` sebelum penjual memproses pesanan, dan profil checkout opt-in tersimpan lokal di `localStorage` per perangkat.

## 20. Pesan Lagi (*Reorder*), Duplikasi Menu Aman, Metrik Bulanan, & Aksi Cepat Pesanan
- **Keputusan:** Menambahkan `build_reorder_items_payload()` di `app/config/security.php` untuk tombol **Pesan Lagi** pada `public/order_success.php` dan `public/cek_pesanan.php` yang menggabungkan item ke keranjang `localStorage` lalu membuka drawer `#cart` di `public/page_menu.php` (serta menyelaraskan `foto` secara diam-diam di `reconcileCartWithLiveMenu()` tanpa notifikasi palsu); menambahkan duplikasi menu via parameter `?copy=<id>` dan `copy_from` di `admin/menu/tambah_menu.php` & `admin/menu/proses_tambah.php` dengan penyalinan file foto lokal ke nama acak baru (sehingga `hapus_menu.php` tidak menghapus foto menu asal) serta pengecekan `can_access_store()`; menambahkan **Omzet Bulan Ini** + perbandingan bulan lalu di query agregasi tunggal `admin/dashboard.php` dan tautan jumlah pesanan per toko di `admin/toko/toko.php`; serta menambahkan lencana durasi tunggu (`format_duration_minutes()`) dan tombol 1-klik `quick_status=diproses` (**Terima & Proses**) pada `admin/pesanan/pesanan.php` dan `admin/pesanan/update_status.php`.
- **Alasan (Ponytail):** Memberikan nilai produk tinggi bagi pelanggan berulang dan efisiensi harian UMKM tanpa skema/tabel database baru, tanpa endpoint duplikasi terpisah, dan tanpa query SQL ekstra di dashboard.
- **Batas (`shortcut` konseptual):** `quick_status` hanya mendukung aksi cepat tombol untuk transisi pesanan `baru` → `diproses`; transisi lain tetap menggunakan dropdown status standar pada form yang sama.
