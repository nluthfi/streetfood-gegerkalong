# Backlog Pengembangan — Streetfood Gegerkalong

Daftar tugas terprioritas hasil audit codebase (`ponytail-audit`). Jalankan dari atas ke bawah per run.

## P0 — Bug, Keamanan & Konsistensi Data
- [x] **Samakan logika buka-tutup 24 jam (`jam_buka === jam_tutup`)** di `public/page_menu.php` (`is_store_open()` di `app/config/app.php`) dan `public/index.php` (`isTokoOpen` & filter jam panel).
- [x] **Perkuat rate limiting login & lookup** di `app/config/security.php` — rate limit kini persisten per `REMOTE_ADDR` dengan sinkronisasi `flock` pada direktori sementara sistem.
- [x] **Validasi kepemilikan `id_toko` & `id_menu` + uji integrasi DB** (`tests/db_integration_checks.php`) serta perbaikan bug `$koneksi->in_transaction` agar rollback transaksi benar-benar dieksekusi.

## P1 — Ekosistem UMKM, Pelanggan & Mitra
- [x] **Fitur ganti password admin** (`admin/auth/ubah_password.php`, `admin/auth/proses_ubah_password.php`) agar akun `admin1` mudah diamankan dari UI.
- [x] **Portal / peran Pemilik Toko (UMKM)** (`users.role`, `users.id_toko`, `users.is_active`) dengan scoping penuh pada `admin/dashboard.php`, `admin/toko/edit_toko.php`, `admin/menu/*`, dan `admin/pesanan/*`.
- [x] **Tracking & konfirmasi Mitra Pengiriman** (`pesanan.id_mitra`, `pesanan.id_metode`, status `dikirim`) pada `public/checkout.php`, `public/cek_pesanan.php`, dan `admin/pesanan/`.
- [x] **Validasi silang harga & ketersediaan menu real-time di keranjang `localStorage`** saat pengguna membuka `page_menu.php` (`reconcileCartWithLiveMenu()`).
- [x] **Ubah `admin/auth/` menjadi manajemen akun multi-user** (`admin/auth/users.php`, `admin/auth/proses_user.php`) untuk membuat dan mengaktifkan/menonaktifkan akun `admin` dan `toko`.
- [ ] **Status ketersediaan menu (`menu.is_available`) & toggle cepat** di panel Pemilik Toko agar menu habis tidak perlu dihapus atau menyebabkan gagal checkout.
- [ ] **Ringkasan & ekspor laporan penjualan (CSV)** per toko atau periode pada `admin/pesanan/` dan `admin/dashboard.php`.
- [ ] **Reset password akun oleh Admin** di `admin/auth/users.php` dan sinkronisasi status `is_active` pada sesi aktif.

## P2 — Performa, Kualitas Kode & DevEx
- [x] **Gabungkan `render_admin_alerts` ke `admin/pesanan/pesanan.php` & `admin/ulasan/ulasan.php`**.
- [x] **Paginasi di `admin/toko/toko.php` dan `admin/pesanan/pesanan.php`** (25 item per halaman, query relasi `toko.php` di-scope ke ID halaman aktif).
- [x] **Perbaiki `sitemap.xml` menjadi dinamis** (`public/sitemap.php` + rewrite `public/.htaccess`) agar seluruh toko dan `cek_pesanan.php` terindeks.
- [x] **Workflow CI GitHub Actions** (`.github/workflows/ci.yml` menjalankan `php -l`, `security_checks.php`, dan `db_integration_checks.php` di container MySQL 8.0).
- [ ] **Uji HTTP end-to-end terautentikasi (checkout → pesanan → update status → cek_pesanan)** pada runner CLI/CI.
