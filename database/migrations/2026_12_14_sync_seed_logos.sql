-- Sync seeded mitra & bayar logo filenames to existing files in public/assets/images/logo/
UPDATE `mitra` SET `logo` = '1778730036-gofood_logo.png' WHERE `id_mitra` = 1 AND `logo` = '1778989503-02e93f409c073b09f20262ed135fccca.png';
UPDATE `mitra` SET `logo` = '1778731353-grabfood_logo.jpg' WHERE `id_mitra` = 2 AND `logo` = '1778989583-bfde3f38cf9202d49795528ad2045211.jpg';
UPDATE `mitra` SET `logo` = '1778731362-shopeefood_logo.jpg' WHERE `id_mitra` = 3 AND `logo` = '1778989601-6148d61d91688acaa7208499af9a378c.jpg';

UPDATE `bayar` SET `logo` = '1778732195-download (20).jpg' WHERE `id_metode` = 1 AND `logo` = '1778989744-c74065540ccade0683a869b622cdc4a6.jpg';
UPDATE `bayar` SET `logo` = '1778732149-download (19).jpg' WHERE `id_metode` = 2 AND `logo` = '1778989778-61c98a1dffc2e04424d592564cef941f.jpg';
UPDATE `bayar` SET `logo` = '1778732131-Dana Indonesia Digital Wallet Logo Vector - iconLogoVector.jpg' WHERE `id_metode` = 3 AND `logo` = '1778989819-cbaa0388892e0a154353c2a1cb8b3fee.jpg';
UPDATE `bayar` SET `logo` = '1778732161-sad.jpg' WHERE `id_metode` = 4 AND `logo` = '1778989866-a6cbe6a3c5e9b03ef09ebfc0969323d2.jpg';
UPDATE `bayar` SET `logo` = '1778732115-Cash free icons designed by Flat Icons.jpg' WHERE `id_metode` = 5 AND `logo` = '1778990035-8f34360bb7a1a91b4b0ba9452f11ae08.jpg';
UPDATE `bayar` SET `logo` = '' WHERE `id_metode` = 6 AND `logo` = '1779272475-988827ba70ba45ec5fb9c36423d8d09e.jpg';
