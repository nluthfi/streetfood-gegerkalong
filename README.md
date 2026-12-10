# Street Food Gegerkalong

Aplikasi web direktori kuliner, pemesanan, dan manajemen UMKM street food di kawasan Gegerkalong. Dibangun dengan PHP native (MySQLi), MySQL 8.0 / MariaDB, serta konfigurasi siap pakai menggunakan Docker dan Apache.

---

## Fitur Utama

### 1. Halaman Publik (`public/`)
- **Katalog & Filter Toko (`public/index.php`)**: Jelajahi daftar toko kuliner dengan pencarian nama toko/menu, simpan toko ke **Favorit** (`localStorage`), harga menu termurah (`Mulai Rp ...`), info operasional singkat toko bila ada beserta chip filter cepat **Info / Promo**, penanda jumlah item di keranjang aktif per toko, lencana pesanan sesi aktif & tautan **Dashboard** otomatis saat admin login di header, label `Buka 24 Jam` otomatis, jumlah ulasan, filter status buka/favorit/halal/mitra/metode pembayaran/rasa/harga, serta urutkan berdasarkan buka sekarang, rating, jumlah ulasan, nama, atau harga termurah.
- **Detail Toko & Keranjang (`public/page_menu.php`)**: Menampilkan jam operasional, info operasional singkat toko, lokasi beserta tautan cepat **Maps**, kontak telepon klik-untuk-telepon + tautan cepat **Chat WA** toko, tautan **Dashboard** saat sesi admin/UMKM aktif, tombol simpan **Toko Favorit** & **Bagikan** tautan toko, informasi mitra, metode pembayaran, penanda & filter menu **Terlaris** maupun **Tersedia Saja**, daftar menu dengan pencarian, filter rasa, pengurutan & tombol cepat **Reset Filter**, indikator item keranjang aktif pada kartu menu dan tab kategori, keranjang belanja berbasis `localStorage` dengan total nominal langsung pada tombol checkout, ringkasan distribusi bintang 5★–1★ interaktif (bar 0-ulasan dinonaktifkan otomatis) beserta tombol reset filter ulasan, filter (**Positif ≥ 4★**, **Kritis ≤ 3★**, bintang 1–5) & urutan ulasan pelanggan (100 ulasan terbaru dengan opsi muat semua ulasan `?reviews=all`), serta formulir ulasan dengan autofill nama profil lokal (`public/submit_review.php`).
- **Checkout & Pembuatan Pesanan (`public/checkout.php`, `public/process_order.php`, `public/order_success.php`)**: Pemilihan metode pembayaran (`bayar`), mitra pengiriman (`mitra`), alamat pengantaran opsional (`pesanan.alamat_pengiriman`) sesuai toko, tautan cepat **Maps** lokasi toko dan **Ubah Keranjang** (`#cart`), tampilan info operasional toko (`catatan_toko`) bila ada, opsi *opt-in* simpan profil pemesan di perangkat (`localStorage`), validasi jam buka/tutup sementara (`toko.is_paused`), ketersediaan menu (`menu.is_available`), keranjang & harga di sisi server, tombol konfirmasi dengan total nominal pesanan, penyimpanan transaksi ke `pesanan` dan `detail_pesanan`, serta halaman struk ramah cetak lengkap dengan lencana **Cek Pesanan** di header, tautan **Telepon Toko**, tombol salin kode `#ID`, **Pesan Lagi**, dan tautan konfirmasi WhatsApp (`wa.me`).
- **Lacak Status Pesanan & Portal Kurir (`public/cek_pesanan.php`, `public/kurir.php`)**: Pencarian kode pesanan cepat dari header publik (`#ID Pesanan`), daftar tautan 1-klik **Pesanan Sesi Ini** (`$_SESSION['recent_orders']`), muat otomatis status pesanan milik sesi aktif disertai auto-refresh 30 detik yang dapat dijeda, daftar chip **Pesanan Terakhir di Perangkat Ini** (`localStorage`, auto-submit bila nomor telepon sudah terisi), maupun verifikasi nomor telepon (`08...` maupun `62...`) untuk memantau progres pesanan (`baru`, `diproses`, `dikirim`, `selesai`, `dibatalkan`, dengan stepper 3-tahap otomatis untuk ambil langsung), waktu pembaruan status (`status_updated_at`), alasan pembatalan (`alasan_batal`), pembatalan mandiri oleh pelanggan saat status masih `baru`, CTA **Beri Ulasan** saat pesanan `selesai`, **Pesan Lagi** 1-klik ke keranjang toko, cetak struk & salin kode `#ID`, metode pembayaran, mitra pengiriman, alamat antar, tautan **Telepon Toko** klik-untuk-telepon, dan tombol chat WhatsApp toko; sementara kurir dapat membuka tautan **Maps** lokasi toko/tujuan, menyalin alamat antar 1-klik, melihat alasan pembatalan bila pesanan dibatalkan, menghubungi toko/penerima via telepon atau **Chat WA**, dan memperbarui status `dikirim` hingga `selesai` melalui tautan unik bertoken kriptografis tanpa akun penuh.

### 2. Panel Admin & Pemilik Toko (`admin/`)
- **Autentikasi & Multi-User (`admin/auth/`)**: Login berbasis peran (`admin` platform & `toko` pemilik UMKM) dengan verifikasi hash password (`password_verify`), regenerasi ID sesi, sinkronisasi status `is_active` per request, perlindungan CSRF, rate limiting persisten, halaman ubah password, serta manajemen akun multi-user lengkap dengan filter peran/status/toko/kata kunci dan reset password (`admin/auth/users.php`).
- **Dashboard (`admin/dashboard.php`)**: Kartu metrik & tombol CTA **Kelola Pesanan** yang langsung tertaut ke filter terkait, ringkasan pesanan baru/aktif, **Omzet Hari Ini**, **Omzet 7 Hari** beserta tabel tren harian, **Omzet Bulan Ini** dengan rata-rata pesanan & perbandingan bulan sebelumnya, **Pembayaran & Saluran Pesanan (Bulan Ini)**, peringkat **Performa Toko (Bulan Ini)** khusus super-admin, daftar **Menu Terlaris** beserta tautan restok menu habis, **Performa Mitra Pengiriman** (total antar, aktif, selesai, estimasi waktu selesai, serta **Rekap Mitra CSV**), **Ulasan Terbaru** beserta peringatan ulasan ≤ 3★, tampilan jam operasional, rating toko, tautan cepat **Lihat Toko**, serta kontrol cepat **Ubah Jam & Info** maupun **Tutup Toko Sementara / Buka Toko Kembali** bagi pemilik toko (`admin/toko/update_hours.php`, `admin/toko/toggle_pause.php`), serta daftar pesanan terbaru lengkap dengan lencana durasi tunggu, tombol aksi progres 1-klik (**Proses** / **Kirim** / **Selesai**), tautan cepat **Kurir**, dan tautan detail (otomatis ter-scope ke toko milik akun `toko`).
- **Manajemen Pesanan (`admin/pesanan/`)**: Filter tab status (`aktif`, `baru`, `diproses`, `dikirim`, `selesai`, `dibatalkan`), filter toko (super-admin), filter pengiriman/mitra (`Ambil Langsung`, `Semua Mitra Kurir`, atau mitra tertentu), filter metode pembayaran (`bayar`), filter rentang tanggal (`dari`/`sampai`) beserta preset cepat (**Hari Ini**, **7 Hari**, **Bulan Ini**), ringkasan omzet, item terjual, serta distribusi pembayaran/pengiriman terfilter, **Cetak Rekap** kasir siap cetak (`window.print()`), ekspor CSV pesanan, **Rekap Menu CSV**, **Rekap Toko CSV**, dan **Rekap Mitra CSV** (`export_csv.php`), pencarian ID/pemesan/telepon/alamat/menu/toko, tautan telepon pelanggan klik-untuk-telepon + tautan Maps alamat antar + tautan cepat **Kurir** & tombol **Salin** + pratinjau item & catatan pelanggan langsung di tabel, lencana durasi tunggu pesanan aktif + tombol progres 1-klik (**Terima & Proses**, **Kirim Pesanan**, **Tandai Selesai**) maupun aksi massal **Tandai Diproses / Dikirim / Selesai** (`bulk_status.php`), modal rincian item + tautan telepon/WhatsApp pelanggan & kurir, alasan pembatalan opsional, penetapan mitra pengiriman, dan pembaruan status pesanan.
- **Moderasi & Pantau Ulasan (`admin/ulasan/`)**: Filter ulasan berdasarkan triase rating (**Perlu Perhatian ≤ 3★**, **Positif ≥ 4★**, atau bintang 1–5) maupun klik bar distribusi rating aktif dengan toggle reset, toko (super-admin), kata kunci, dan urutan (`Terbaru`, `Terlama`, `Rating Tertinggi`, `Rating Terendah`), ekspor CSV ulasan terfilter (`?export=csv`) maupun ekspor CSV **Ringkasan Rating per Toko** (`?export=stores`, khusus super-admin) dengan kolom triase `≤ 3★`, melihat distribusi rating, akses baca otomatis ter-scope bagi pemilik toko (`toko`), serta penghapusan ulasan khusus super-admin dengan pembaruan otomatis rata-rata `toko.rating`.
- **Manajemen Katalog & Master Data**:
  - `admin/toko/`: CRUD toko (jam buka/tutup, status tutup sementara `is_paused`, filter status operasional `aktif`/`tutup` & ringkasan jumlahnya, lokasi, status halal, foto outlet, relasi mitra & metode pembayaran, serta tautan cepat ke daftar menu & pesanan toko).
  - `admin/menu/`: CRUD menu + duplikasi 1-klik (`Salin`) (harga, deskripsi, kategori, toko, tag rasa, foto lokal/URL, jumlah porsi terjual, tab ringkasan, pengurutan `Terbaru`/`Terlaris`/`Harga`/`Nama`, filter ketersediaan + preservasi filter pada tambah/edit/hapus, toggle cepat per item, serta aksi massal *bulk toggle* `is_available`).
  - `admin/kategori/`, `admin/mitra/`, `admin/bayar/`: Pengelolaan kategori makanan, mitra pengiriman (termasuk ekspor **Rekap Antar CSV**), dan metode pembayaran lengkap dengan validasi relasi sebelum penghapusan.

---

## Struktur Direktori

```text
streetfood-gegerkalong/
├── admin/                  # Modul panel admin (auth, dashboard, toko, menu, pesanan, ulasan, kategori, mitra, bayar)
├── app/
│   ├── config/
│   │   ├── app.php         # Konfigurasi timezone, session cookie, helper URL & escaping HTML
│   │   ├── database.php    # Koneksi MySQLi berbasis environment variable
│   │   └── security.php    # Helper CSRF, validasi input, upload gambar, dan rate limiting
│   └── views/layout/       # Header, navigasi atas (sidebar.php), dan footer panel admin
├── database/
│   ├── db_streetfood.sql   # Skema tabel lengkap + data awal (seed)
│   ├── migrate.php         # Runner migrasi SQL CLI idempoten (--check / --wait)
│   └── migrations/         # Skrip migrasi inkremental SQL
├── docker/
│   ├── apache-vhost.conf   # Konfigurasi Apache VirtualHost (DocumentRoot public/, Alias /admin)
│   ├── entrypoint.sh       # Menjalankan migrasi DB otomatis sebelum Apache start
│   └── php.ini             # Konfigurasi PHP produksi/container
├── public/                 # Entrypoint publik, aset CSS/gambar, checkout, lacak pesanan, ulasan
├── .env.example            # Contoh environment variable untuk Docker Compose
├── .htaccess               # Aturan dasar Apache (nonaktifkan directory listing & security headers)
├── Dockerfile              # Image PHP 8.5 + Apache (mysqli, pdo, pdo_mysql, headers, rewrite)
├── docker-compose.yml      # Orkestrasi layanan app + MySQL 8.0
└── index.php               # Redirect root ke direktori public/
```

---

## Skema Database

File [`database/db_streetfood.sql`](database/db_streetfood.sql) berisi skema dan seed data untuk tabel berikut:
- **Master & Katalog**: `toko`, `menu`, `kategori`, `rasa`, `menu_rasa`, `mitra`, `toko_mitra`, `bayar`, `metode_toko`
- **Transaksi & Interaksi**: `pesanan`, `detail_pesanan`, `review`
- **Autentikasi Admin**: `users` (menyertakan akun awal `admin1` pada seed SQL)

> **Catatan Keamanan:** Segera ganti password akun admin bawaan setelah instalasi pada lingkungan produksi atau staging.

---

## Cara Menjalankan

### Opsi 1: Menggunakan Docker Compose (Direkomendasikan)

1. Salin file konfigurasi environment dan sesuaikan kredensialnya:
   ```bash
   cp .env.example .env
   ```
2. Jalankan container aplikasi dan database:
   ```bash
   docker compose up -d --build
   ```
   Layanan `db` akan mengimpor `database/db_streetfood.sql` secara otomatis saat inisialisasi volume pertama kali.
3. Akses aplikasi melalui browser:
   - Storefront publik: `http://localhost:8080/`
   - Panel admin: `http://localhost:8080/admin/auth/login.php`

### Opsi 2: Server PHP / Apache Lokal (XAMPP, LAMPP, dll.)

1. Buat database `db_streetfood` lalu impor file `database/db_streetfood.sql`.
2. Konfigurasikan environment variable (opsional, jika berbeda dari default):
   - `DB_HOST` (default: `localhost`)
   - `DB_USER` (default: `root`)
   - `DB_PASSWORD` (default: `""`)
   - `DB_NAME` (default: `db_streetfood`)
3. Arahkan VirtualHost ke `public/` (dan alias `/admin` ke `admin/` seperti di [`docker/apache-vhost.conf`](docker/apache-vhost.conf)), atau akses melalui URL proyek Anda (helper `app_base_url()` di [`app/config/app.php`](app/config/app.php) juga mendukung prefix `/tubes/`).

---

## Keamanan & Verifikasi

Beberapa perlindungan yang diterapkan pada repositori ini:
- **Proteksi CSRF & Session**: Token CSRF pada form `POST` admin dan publik, cookie sesi `HttpOnly` dan `SameSite=Lax`.
- **Query Aman**: Prepared statement MySQLi untuk query dinamis, input form, transaksi pesanan, dan moderasi.
- **Upload Gambar Tervalidasi**: Pemeriksaan ukuran maksimal 2 MB, MIME type via `finfo`, serta validasi `getimagesize` (`jpg`, `png`, `webp`).
- **Pembatasan Akses Direktori**: Apache vhost memblokir akses langsung ke `app/`, `database/`, `docker/`, dan `.git`.

Untuk memeriksa sintaks seluruh file PHP, perilaku JS interaktif, status migrasi SQL, serta menjalankan self-check validasi, integrasi database, dan HTTP end-to-end secara lokal:
```bash
find admin app database public tests index.php -name '*.php' -print0 | xargs -0 -n1 php -l
node tests/js_behavior_checks.mjs
php tests/security_checks.php
DB_HOST=127.0.0.1 DB_USER=streetfood_app DB_PASSWORD=streetfood_app_password DB_NAME=db_streetfood php database/migrate.php --check
DB_HOST=127.0.0.1 DB_USER=streetfood_app DB_PASSWORD=streetfood_app_password DB_NAME=db_streetfood php tests/db_integration_checks.php
DB_HOST=127.0.0.1 DB_USER=streetfood_app DB_PASSWORD=streetfood_app_password DB_NAME=db_streetfood php tests/http_e2e_checks.php
```
