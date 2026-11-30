-- Upgrade existing databases created prior to 2026-11-30 evening to match database/db_streetfood.sql.
-- Run once on an existing MySQL 8.0 / MariaDB instance.

ALTER TABLE `pesanan`
  ADD COLUMN `alasan_batal` VARCHAR(255) DEFAULT NULL AFTER `catatan`,
  ADD COLUMN `status_updated_at` DATETIME DEFAULT NULL AFTER `delivery_token`;
