-- Upgrade existing databases created prior to 2026-11-29 afternoon to match database/db_streetfood.sql.
-- Run once on an existing MySQL 8.0 / MariaDB instance.

ALTER TABLE `menu`
  ADD COLUMN `is_available` TINYINT(1) NOT NULL DEFAULT 1 AFTER `id_toko`;
