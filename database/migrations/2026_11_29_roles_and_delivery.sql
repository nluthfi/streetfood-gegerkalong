-- Upgrade existing databases created prior to 2026-11-29 to match database/db_streetfood.sql.
-- Run once on an existing MySQL 8.0 / MariaDB instance.

ALTER TABLE `users`
  ADD COLUMN `role` ENUM('admin', 'toko') NOT NULL DEFAULT 'admin' AFTER `password`,
  ADD COLUMN `id_toko` INT(11) DEFAULT NULL AFTER `role`,
  ADD COLUMN `is_active` TINYINT(1) NOT NULL DEFAULT 1 AFTER `id_toko`,
  ADD KEY `idx_users_toko` (`id_toko`),
  ADD CONSTRAINT `fk_users_toko` FOREIGN KEY (`id_toko`) REFERENCES `toko` (`id_toko`) ON DELETE SET NULL ON UPDATE CASCADE;

ALTER TABLE `pesanan`
  ADD COLUMN `id_mitra` INT(11) DEFAULT NULL AFTER `id_toko`,
  ADD COLUMN `id_metode` INT(11) DEFAULT NULL AFTER `id_mitra`,
  MODIFY COLUMN `status` ENUM('baru', 'diproses', 'dikirim', 'selesai', 'dibatalkan') NOT NULL DEFAULT 'baru',
  ADD KEY `idx_pesanan_mitra` (`id_mitra`),
  ADD KEY `idx_pesanan_metode` (`id_metode`),
  ADD CONSTRAINT `fk_pesanan_mitra` FOREIGN KEY (`id_mitra`) REFERENCES `mitra` (`id_mitra`) ON DELETE SET NULL ON UPDATE CASCADE,
  ADD CONSTRAINT `fk_pesanan_metode` FOREIGN KEY (`id_metode`) REFERENCES `bayar` (`id_metode`) ON DELETE SET NULL ON UPDATE CASCADE;
