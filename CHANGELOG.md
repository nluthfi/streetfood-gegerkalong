# Changelog

## Unreleased (`dev`)
- **Security:** Tutup celah IDOR kebocoran data pemesan di `public/order_success.php` dengan verifikasi `$_SESSION['recent_orders']` dari `public/process_order.php` (fallback redirect ke `public/cek_pesanan.php`).
- **Fixed:** Satukan parsing payload keranjang ke `parse_cart_payload()` di `app/config/security.php` untuk `public/checkout.php` dan `public/process_order.php`, serta cegah bocornya pesan error internal `Throwable` ke pengguna publik.
- **Fixed:** Validasi eksistensi ID relasi (`mitra`, `bayar`, `rasa`, `kategori`, `toko`) lewat `assert_existing_ids()` dan rapikan sinkronisasi relasi `admin/toko` & `admin/menu` lewat `sync_relation_ids()`.
- **Fixed:** Pertahankan `domain` dan `samesite` saat menghapus cookie sesi di `admin/auth/logout.php`, tambahkan cek `notfound` di `admin/kategori/proses_edit.php`, dan hapus partial mati `app/views/layout/logout.php`.
- **Tests & Docs:** Tambahkan `tests/security_checks.php`, perbarui `README.md`, serta inisialisasi `docs/development/BACKLOG.md`, `docs/development/DECISIONS.md`, dan laporan eksekusi.
