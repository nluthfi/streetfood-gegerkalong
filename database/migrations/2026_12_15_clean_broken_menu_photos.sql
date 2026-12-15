-- Clear broken non-file / missing seed menu photo strings so storefront renders fallback icons cleanly
UPDATE `menu`
SET `foto_menu` = ''
WHERE `foto_menu` <> ''
  AND `foto_menu` NOT LIKE 'http%'
  AND `foto_menu` NOT REGEXP '\\.(jpe?g|png|webp|gif)$';

UPDATE `menu`
SET `foto_menu` = ''
WHERE `id_menu` = 901
  AND `foto_menu` = 'cireng_rujak.jpg';
