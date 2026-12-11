-- Add composite status/date indexes on pesanan for sidebar badge, dashboard, and order list queries.
-- Run once on an existing MySQL 8.0 / MariaDB instance.

ALTER TABLE `pesanan`
  ADD KEY `idx_pesanan_toko_status` (`id_toko`, `status`),
  ADD KEY `idx_pesanan_status_tanggal` (`status`, `tanggal_pesanan`),
  ADD KEY `idx_pesanan_tanggal` (`tanggal_pesanan`);
