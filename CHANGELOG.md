# Changelog

## Unreleased (`main`)
- **Feat:** Tambahkan status ketersediaan menu (`menu.is_available`) via `database/migrations/2026_11_29_menu_availability.sql`, toggle cepat di `admin/menu/menu.php` (`admin/menu/toggle_availability.php`), kontrol di form tambah/edit menu, penanda *Habis* & sinkronisasi keranjang di `public/page_menu.php`, serta penegakan `is_available = 1` di `public/checkout.php` & `public/process_order.php`.
- **Feat:** Tambahkan filter rentang tanggal (`dari`/`sampai`), ringkasan penjualan terfilter, dan ekspor laporan CSV aman anti formula-injection (`admin/pesanan/export_csv.php`, `admin/pesanan/_filters.php`, `csv_safe_cell()`).
- **Feat & Security:** Tambahkan reset password akun oleh Admin di `admin/auth/users.php` & `admin/auth/proses_user.php`, serta verifikasi live `is_active`, `role`, dan `id_toko` pada setiap request di `require_admin()`.
- **Cleanup:** Hapus endpoint mati `admin/menu/ajax_menu.php` yang tidak memiliki caller.
- **CI & Tests:** Tambahkan suite uji HTTP end-to-end terautentikasi `tests/http_e2e_checks.php` (checkout → pesanan → toggle ketersediaan → update status `dikirim` → cek pesanan → ekspor CSV → reset password → eviksi sesi nonaktif) ke `.github/workflows/ci.yml`, dan perluas `tests/security_checks.php` & `tests/db_integration_checks.php`.
- **Feat:** Tambahkan sistem peran multi-tenant (`admin` dan `toko` / Pemilik Toko UMKM) lewat kolom `users.role`, `users.id_toko`, `users.is_active` (`database/db_streetfood.sql` + `database/migrations/2026_11_29_roles_and_delivery.sql`) serta scoping otomatis pada `admin/dashboard.php`, `admin/toko/edit_toko.php`, `admin/menu/*`, dan `admin/pesanan/*`.
- **Feat:** Tambahkan halaman manajemen akun multi-user `admin/auth/users.php` & `admin/auth/proses_user.php` (buat akun admin/toko, aktif/nonaktifkan akun dengan guard admin terakhir).
- **Feat:** Tambahkan pilihan metode pembayaran (`id_metode`) dan mitra pengiriman (`id_mitra`) pada `public/checkout.php` & `public/process_order.php`, penetapan mitra di `admin/pesanan/`, serta status `'dikirim'` (stepper 4 tahap) di `public/cek_pesanan.php` & `public/order_success.php`.
- **CI & Tests:** Tambahkan workflow `.github/workflows/ci.yml` (MySQL 8.0, `php -l`, `tests/security_checks.php`, `tests/db_integration_checks.php`) dan perluas cakupan uji RBAC, validasi akun, dan transaksi pesanan bermitra.

## 2026-11-28 (`dev` → `main` PR #1)
- **Security:** Rate limiting (`is_rate_limited`, `record_rate_attempt`, `clear_rate_limit`) kini disimpan per `REMOTE_ADDR` dengan `flock` di file sementara agar tidak bisa di-bypass dengan menghapus cookie sesi.
- **Security:** Tambahkan fitur ganti password admin terautentikasi (`admin/auth/ubah_password.php`, `admin/auth/proses_ubah_password.php`) lengkap dengan validasi password lama, batas panjang 8–72 karakter, rate limit, dan regenerasi ID sesi.
- **Security:** Tutup celah IDOR kebocoran data pemesan di `public/order_success.php` dengan verifikasi `$_SESSION['recent_orders']` dari `public/process_order.php` (fallback redirect ke `public/cek_pesanan.php`).
- **Fixed:** Perbaiki rollback transaksi MySQLi di 6 endpoint (`public/process_order.php`, `admin/menu/proses_*.php`, `admin/toko/proses_*.php`, `admin/toko/hapus_toko.php`) dengan melacak `$inTransaction` secara eksplisit (menggantikan properti non-eksisten `$koneksi->in_transaction`).
- **Fixed:** Samakan logika toko buka 24 jam (`jam_buka === jam_tutup`) via `is_store_open()` di `app/config/app.php`, `public/page_menu.php`, dan `public/index.php`.
- **Fixed:** Sinkronkan keranjang `localStorage` di `public/page_menu.php` terhadap harga/nama/ketersediaan menu live dari server beserta notifikasi di drawer keranjang.
- **Fixed:** Satukan parsing payload keranjang ke `parse_cart_payload()` di `app/config/security.php` untuk `public/checkout.php` dan `public/process_order.php`, serta cegah bocornya pesan error internal `Throwable` ke pengguna publik.
- **Fixed:** Validasi eksistensi ID relasi (`mitra`, `bayar`, `rasa`, `kategori`, `toko`) lewat `assert_existing_ids()` dan rapikan sinkronisasi relasi `admin/toko` & `admin/menu` lewat `sync_relation_ids()`.
- **Fixed:** Pertahankan `domain` dan `samesite` saat menghapus cookie sesi di `admin/auth/logout.php`, tambahkan cek `notfound` di `admin/kategori/proses_edit.php`, dan hapus partial mati `app/views/layout/logout.php`.
- **Refactor:** Gunakan `render_admin_alerts()` di `admin/pesanan/pesanan.php` & `admin/ulasan/ulasan.php`, serta tambahkan paginasi 25 baris/halaman pada `admin/toko/toko.php` dan `admin/pesanan/pesanan.php`.
- **Feat:** Sajikan `sitemap.xml` dinamis dari daftar toko melalui `public/sitemap.php` dan `public/.htaccess`.
- **Tests & Docs:** Tambahkan `tests/security_checks.php` dan `tests/db_integration_checks.php`, perbarui `README.md`, serta kelola dokumentasi di `docs/development/`.
