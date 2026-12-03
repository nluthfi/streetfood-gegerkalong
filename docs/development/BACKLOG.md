# Backlog Pengembangan — Streetfood Gegerkalong

Daftar tugas terprioritas hasil evaluasi arsitektur & produk. Jalankan dari atas ke bawah per run.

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
- [x] **Status ketersediaan menu (`menu.is_available`) & toggle cepat** di panel Pemilik Toko (`admin/menu/toggle_availability.php`) serta penegakan di `public/page_menu.php`, `public/checkout.php`, dan `public/process_order.php`.
- [x] **Ringkasan & ekspor laporan penjualan (CSV)** per toko dan rentang tanggal pada `admin/pesanan/pesanan.php` dan `admin/pesanan/export_csv.php`.
- [x] **Reset password akun oleh Admin** di `admin/auth/users.php` dan sinkronisasi status `is_active` pada sesi aktif di `require_admin()`.
- [x] **Tutup toko sementara (*store pause / force closed*)** oleh Pemilik Toko (`toko.is_paused`, `admin/toko/toggle_pause.php`, `admin/dashboard.php`, `admin/toko/edit_toko.php`) agar toko yang sedang tutup mendadak tidak menerima checkout baru.
- [x] **Filter ketersediaan menu & analitik menu terlaris** di `admin/menu/menu.php` (`status=tersedia|habis`) dan `admin/dashboard.php` berbasis agregasi `detail_pesanan` (non-dibatalkan).
- [x] **Penolakan checkout saat toko tutup / sedang libur** beserta pesan jam buka berikutnya di `public/checkout.php` & `public/process_order.php` (`store_closed_reason()`).
- [x] **Aksi massal ketersediaan menu (*bulk toggle*)** di `admin/menu/menu.php` (`admin/menu/bulk_availability.php` + `admin/menu/_filters.php`) untuk toko dengan puluhan menu sekaligus.
- [x] **Alamat pengantaran opsional di checkout** (`pesanan.alamat_pengiriman`) ketika pelanggan memilih mitra pengiriman di `public/checkout.php`, beserta tampilannya di struk, `cek_pesanan.php`, admin, dan ekspor CSV.
- [x] **Tautan status pengiriman ringan untuk Mitra/Kurir** (`public/kurir.php` + `pesanan.delivery_token`) agar kurir dapat melihat detail antar dan mengonfirmasi status `dikirim` / `selesai` tanpa akun penuh.

## P2 — Performa, Kualitas Kode & DevEx
- [x] **Gabungkan `render_admin_alerts` ke `admin/pesanan/pesanan.php` & `admin/ulasan/ulasan.php`**.
- [x] **Paginasi di `admin/toko/toko.php` dan `admin/pesanan/pesanan.php`** (25 item per halaman, query relasi `toko.php` di-scope ke ID halaman aktif).
- [x] **Perbaiki `sitemap.xml` menjadi dinamis** (`public/sitemap.php` + rewrite `public/.htaccess`) agar seluruh toko dan `cek_pesanan.php` terindeks.
- [x] **Workflow CI GitHub Actions** (`.github/workflows/ci.yml` menjalankan `php -l`, `security_checks.php`, dan `db_integration_checks.php` di container MySQL 8.0).
- [x] **Uji HTTP end-to-end terautentikasi (checkout → pesanan → update status → cek_pesanan)** pada runner CLI/CI (`tests/http_e2e_checks.php`).
- [x] **Audit berkala (`ponytail-audit`) dan perbaikan kontras/aksesibilitas UI mobile** pada tabel admin, modal gelap, dan checkout publik.
- [x] **Uji perilaku JS interaktif tanpa dependency eksternal** (`tests/js_behavior_checks.mjs`: `reconcileCartWithLiveMenu()`, filter & sort menu, checkbox massal menu, toggle alamat pengantaran + `pageshow`, dan `isTokoOpen()`).
- [x] **Ringkasan omzet harian/mingguan dan filter toko pada ekspor/dashboard admin** (`admin/dashboard.php` 7 hari terakhir + `admin/pesanan/pesanan.php` & `export_csv.php` filter `toko`, lengkap dengan sinkronisasi `time_zone = '+07:00'` di `app/config/database.php`).
- [x] **Penerapan/verifikasi migrasi SQL terotomasi saat startup Docker atau skrip CLI ringan** (`database/migrate.php`, `docker/entrypoint.sh`, `Dockerfile`, `.github/workflows/ci.yml`).

## P3 — Next Product & Quality Wave
- [x] **Tautan notifikasi WhatsApp cepat (zero-cost `wa.me` deep-link)** di `public/order_success.php`, `public/cek_pesanan.php`, dan modal pesanan `admin/pesanan/pesanan.php` menggunakan helper normalisasi nomor terpusat di `app/config/security.php`.
- [x] **Alasan pembatalan pesanan opsional** (`pesanan.alasan_batal`) dan timestamp pembaruan status (`pesanan.status_updated_at`) beserta tampilan di `public/cek_pesanan.php`, `public/kurir.php`, modal admin, dan ekspor CSV.
- [ ] **Uji browser headless penuh (Playwright Chromium)** di GitHub Actions CI untuk memverifikasi rendering visual Bootstrap modal & CSS responsif nyata.
- [x] **Audit menyeluruh (`ponytail-audit`)** berkala tiap 6–8 run untuk mendeteksi kode mati, duplikasi baru, atau celah skala (selesai 2026-12-01: perbaikan guard hapus toko berakun `users.id_toko` & penyatuan `public_asset_url()`).
- [x] **Filter/urutkan toko & menu favorit di katalog publik** serta ringkasan cepat item terjual per rentang tanggal pada ekspor laporan admin (`public/index.php`, `public/page_menu.php`, `admin/pesanan/pesanan.php`, `admin/pesanan/export_csv.php?mode=items`).
- [x] **Filter menu "Tersedia Saja" di halaman toko & pencarian kode pesanan cepat di header publik** untuk mempermudah pelanggan saat jam ramai (`public/page_menu.php`, `public/index.php`, `public/cek_pesanan.php`).
- [x] **Ringkasan performa mitra pengiriman (jumlah antar & estimasi waktu selesai)** di dashboard/laporan admin (`admin/dashboard.php`, `admin/mitra/mitra.php`, `admin/pesanan/_filters.php`) beserta filter pengiriman/mitra di `admin/pesanan/pesanan.php` & `export_csv.php`.
- [x] **Pengurutan/pencarian cepat di halaman daftar ulasan & riwayat pesanan lokal pelanggan (`localStorage`)** agar pelanggan mudah mengakses pesanan terakhir tanpa mencatat ulang kode pesanan, serta akses ulasan toko ter-scope untuk pemilik UMKM (`admin/ulasan/ulasan.php`, `public/page_menu.php`, `public/order_success.php`, `public/cek_pesanan.php`).
- [x] **Tampilan jam operasional & ubah jadwal buka-tutup cepat di dashboard pemilik toko, pencarian pesanan berdasarkan nama menu, pembatalan mandiri pesanan berstatus `baru` oleh pelanggan, struk ramah cetak + salin kode `#ID`, dan autofill profil pemesan opt-in di checkout** (`admin/dashboard.php`, `admin/toko/update_hours.php`, `admin/pesanan/_filters.php`, `public/cek_pesanan.php`, `public/order_success.php`, `public/checkout.php`).
- [x] **Pesan Lagi (*one-click reorder*), duplikasi menu 1-klik (`Salin`), perbandingan omzet bulanan + rata-rata order di dashboard, serta indikator waktu tunggu & tombol `Terima & Proses` di pesanan** (`public/order_success.php`, `public/cek_pesanan.php`, `public/page_menu.php`, `admin/menu/tambah_menu.php`, `admin/menu/proses_tambah.php`, `admin/dashboard.php`, `admin/toko/toko.php`, `admin/pesanan/pesanan.php`, `admin/pesanan/update_status.php`).
- [x] **Audit berkala (`ponytail-audit`) & gelombang perbaikan pasca-audit (2026-12-02):** penyatuan `format_operating_hours()` (label `Buka 24 Jam` di storefront & admin), lacak pesanan otomatis berbasis sesi di `public/cek_pesanan.php`, lencana jumlah keranjang aktif per kartu toko di `public/index.php`, ekstraksi skrip bersama `public/assets/js/receipt.js`, tombol progres cepat pesanan `Kirim Pesanan` / `Tandai Selesai`, preservasi filter pada edit/hapus menu + jumlah terjual per menu, serta guard hapus `bayar`/`mitra` yang masih direferensikan `pesanan`.
- [x] **Filter & ringkasan metode pembayaran serta saluran pengiriman (`Ambil Langsung` vs `Mitra Kurir`), penanda harga mulai per kartu toko & tautan WhatsApp toko, dan chip pesanan sesi aktif 1-klik di `cek_pesanan.php`** (`admin/pesanan/_filters.php`, `admin/pesanan/pesanan.php`, `admin/pesanan/update_status.php`, `admin/dashboard.php`, `admin/toko/toko.php`, `public/index.php`, `public/page_menu.php`, `public/cek_pesanan.php`).
- [x] **Filter saluran kurir (`mitra=courier`), filter status operasional toko (`aktif`/`tutup`), tab ringkasan ketersediaan menu, tautan WhatsApp di portal kurir, serta indikator keranjang aktif pada kartu menu & tab kategori** (`admin/pesanan/_filters.php`, `admin/pesanan/pesanan.php`, `admin/pesanan/update_status.php`, `admin/dashboard.php`, `admin/toko/toko.php`, `admin/toko/toggle_pause.php`, `admin/menu/menu.php`, `public/kurir.php`, `public/page_menu.php`).
- [x] **Penyatuan helper paginasi admin (`render_admin_pagination()`), kartu metrik & CTA pesanan baru dashboard yang dapat diklik, tautan telepon & WhatsApp di modal detail toko, tombol cepat Reset Filter + autofill nama pengulas di halaman menu, serta CTA Beri Ulasan (`selesai`) & auto-refresh 30 dtk (`GET`) di `cek_pesanan.php`** (`app/views/layout/alerts.php`, `admin/dashboard.php`, `admin/toko/toko.php`, `admin/menu/menu.php`, `admin/pesanan/pesanan.php`, `admin/ulasan/ulasan.php`, `public/page_menu.php`, `public/cek_pesanan.php`).
- [ ] **Audit berkala (`ponytail-audit`)** berikutnya setelah 6–8 run dari audit 2026-12-02.
