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
