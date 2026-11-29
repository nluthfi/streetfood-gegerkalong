-- Upgrade existing databases created prior to 2026-11-29 evening to match database/db_streetfood.sql.
-- Run once on an existing MySQL 8.0 / MariaDB instance.

ALTER TABLE `toko`
  ADD COLUMN `is_paused` TINYINT(1) NOT NULL DEFAULT 0 AFTER `jam_tutup`;
