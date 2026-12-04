-- Upgrade existing databases to support optional store operational announcements/notices.
-- Run once on an existing MySQL 8.0 / MariaDB instance.

ALTER TABLE `toko`
  ADD COLUMN `catatan_toko` VARCHAR(255) DEFAULT NULL AFTER `is_paused`;
