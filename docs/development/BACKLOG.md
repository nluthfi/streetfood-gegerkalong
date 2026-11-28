# Backlog Pengembangan — Streetfood Gegerkalong

Daftar tugas terprioritas hasil audit codebase (`ponytail-audit`). Jalankan dari atas ke bawah per run.

## P0 — Bug, Keamanan & Konsistensi Data
- [ ] **Samakan logika buka-tutup 24 jam (`jam_buka === jam_tutup`)** di `public/page_menu.php` dan `public/index.php` (JS `isTokoOpen`) — saat ini jika jam buka dan jam tutup sama (mis. `00:00`–`00:00`), `page_menu.php` menganggap toko tutup hampir sepanjang hari.
- [ ] **Perkuat rate limiting login & lookup** di `app/config/security.php` — saat ini rate limit hanya berbasis `$_SESSION`, sehingga mudah di-bypass dengan membuang cookie sesi. Pertimbangkan penyimpanan file-lock / tabel DB ringan berbasis IP/username untuk endpoint sensitif (`admin/auth/proses_login.php`, `public/cek_pesanan.php`, `public/submit_review.php`).
- [ ] **Validasi kepemilikan `id_toko` & `id_menu` saat update/delete** dan tambahkan uji integrasi DB untuk alur checkout → `process_order.php` → `cek_pesanan.php` (termasuk rollback transaksi).

## P1 — Ekosistem UMKM, Pelanggan & Mitra
- [ ] **Fitur ganti password admin & manajemen akun** di panel admin (`admin/auth/`) agar akun default `admin1` mudah diamankan langsung dari UI tanpa query SQL manual.
- [ ] **Portal / peran Pemilik Toko (UMKM)** untuk mengelola menu dan status pesanan tokonya sendiri (multi-tenant `users.role` + `users.id_toko`), sesuai visi platform ekosistem UMKM.
- [ ] **Tracking & konfirmasi Mitra Pengiriman** pada tabel `pesanan` (pilih mitra pengiriman saat checkout atau penetapan mitra oleh toko/admin).
- [ ] **Validasi silang harga & ketersediaan menu real-time di keranjang `localStorage`** saat pengguna kembali membuka `page_menu.php` (sinkronkan harga/nama terbaru dari server).

## P2 — Performa, Kualitas Kode & DevEx
- [ ] **Gabungkan `render_admin_alerts` ke `admin/pesanan/pesanan.php` & `admin/ulasan/ulasan.php`** agar banner sukses/error konsisten dengan modul admin lain.
- [ ] **Paginasi di `admin/toko/toko.php` dan `admin/pesanan/pesanan.php`** (saat ini `pesanan.php` dibatasi `LIMIT 200` tanpa navigasi halaman berikutnya).
- [ ] **Perbaiki `public/sitemap.xml`** atau generate dinamis agar halaman toko (`page_menu.php?id_toko=...`) dan `cek_pesanan.php` terindeks rapi.
- [ ] **Uji integrasi HTTP/DB otomatis** dalam pipeline CI / script Docker agar regresi runtime SQL dan form POST langsung terdeteksi.
