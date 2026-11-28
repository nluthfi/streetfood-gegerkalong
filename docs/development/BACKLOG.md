# Backlog Pengembangan — Streetfood Gegerkalong

Daftar tugas terprioritas hasil audit codebase (`ponytail-audit`). Jalankan dari atas ke bawah per run.

## P0 — Bug, Keamanan & Konsistensi Data
- [x] **Samakan logika buka-tutup 24 jam (`jam_buka === jam_tutup`)** di `public/page_menu.php` (`is_store_open()` di `app/config/app.php`) dan `public/index.php` (`isTokoOpen` & filter jam panel).
- [x] **Perkuat rate limiting login & lookup** di `app/config/security.php` — rate limit kini persisten per `REMOTE_ADDR` dengan sinkronisasi `flock` pada direktori sementara sistem.
- [x] **Validasi kepemilikan `id_toko` & `id_menu` + uji integrasi DB** (`tests/db_integration_checks.php`) serta perbaikan bug `$koneksi->in_transaction` agar rollback transaksi benar-benar dieksekusi.

## P1 — Ekosistem UMKM, Pelanggan & Mitra
- [x] **Fitur ganti password admin** (`admin/auth/ubah_password.php`, `admin/auth/proses_ubah_password.php`) agar akun `admin1` mudah diamankan dari UI.
- [ ] **Portal / peran Pemilik Toko (UMKM)** untuk mengelola menu dan status pesanan tokonya sendiri (multi-tenant `users.role` + `users.id_toko`), sesuai visi platform ekosistem UMKM.
- [ ] **Tracking & konfirmasi Mitra Pengiriman** pada tabel `pesanan` (pilih mitra pengiriman saat checkout atau penetapan mitra oleh toko/admin).
- [x] **Validasi silang harga & ketersediaan menu real-time di keranjang `localStorage`** saat pengguna membuka `page_menu.php` (`reconcileCartWithLiveMenu()`).
- [ ] **Ubah `admin/auth/` menjadi manajemen akun multi-user** (daftar/tambah/nonaktifkan user admin dan toko) setelah peran `users.role` diterapkan.

## P2 — Performa, Kualitas Kode & DevEx
- [x] **Gabungkan `render_admin_alerts` ke `admin/pesanan/pesanan.php` & `admin/ulasan/ulasan.php`**.
- [x] **Paginasi di `admin/toko/toko.php` dan `admin/pesanan/pesanan.php`** (25 item per halaman, query relasi `toko.php` di-scope ke ID halaman aktif).
- [x] **Perbaiki `sitemap.xml` menjadi dinamis** (`public/sitemap.php` + rewrite `public/.htaccess`) agar seluruh toko dan `cek_pesanan.php` terindeks.
- [ ] **Uji integrasi HTTP end-to-end & workflow CI** (GitHub Actions menjalankan `php -l`, `security_checks.php`, dan `db_integration_checks.php` di container MySQL).
