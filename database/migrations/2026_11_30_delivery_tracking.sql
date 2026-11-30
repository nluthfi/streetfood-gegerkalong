-- Upgrade existing databases created prior to 2026-11-30 to match database/db_streetfood.sql.
-- Run once on an existing MySQL 8.0 / MariaDB instance.

ALTER TABLE `pesanan`
  ADD COLUMN `alamat_pengiriman` VARCHAR(255) DEFAULT NULL AFTER `no_telepon`,
  ADD COLUMN `delivery_token` VARCHAR(64) DEFAULT NULL AFTER `status`,
  ADD UNIQUE KEY `uniq_pesanan_delivery_token` (`delivery_token`);
