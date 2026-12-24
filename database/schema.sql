-- Pafta · veritabanı şeması
-- MariaDB 10.6 ve üstü (utf8mb4, SRID 4326 / WGS 84).
-- Güvenle tekrar çalıştırılabilir: tablo varsa dokunulmaz, tetikleyiciler yenilenir.
--   mariadb pafta < database/schema.sql
--   mariadb pafta < database/seed.sql      (isteğe bağlı örnek veri)

SET NAMES utf8mb4;
SET time_zone = '+00:00';

CREATE TABLE IF NOT EXISTS `zones` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `name`          VARCHAR(190) NOT NULL,
  -- İstemciden gelen GeoJSON geometrisi (Polygon / MultiPolygon). Diğer geometri alanları bundan türetilir.
  `geometry_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL CHECK (JSON_VALID(`geometry_json`)),
  `geometry_geom` GEOMETRY REF_SYSTEM_ID=4326 NOT NULL,
  `bbox_geom`     POLYGON REF_SYSTEM_ID=4326 NOT NULL,
  `bbox_json`     LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (JSON_VALID(`bbox_json`)),
  `centroid_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (JSON_VALID(`centroid_json`)),
  `area_m2`       DOUBLE DEFAULT NULL,
  `tags_json`     LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (JSON_VALID(`tags_json`)),
  `style_json`    LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (JSON_VALID(`style_json`)),
  `meta_json`     LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (JSON_VALID(`meta_json`)),
  `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `updated_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  KEY `idx_zones_name` (`name`),
  SPATIAL KEY `sp_zones_geom` (`geometry_geom`),
  SPATIAL KEY `sp_zones_bbox` (`bbox_geom`),
  CONSTRAINT `chk_zones_type` CHECK (ST_GeometryType(`geometry_geom`) IN ('POLYGON', 'MULTIPOLYGON'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Eski sürümden gelen tablolar için: stil sütunu yoksa ekle.
ALTER TABLE `zones` ADD COLUMN IF NOT EXISTS
  `style_json` LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin DEFAULT NULL CHECK (JSON_VALID(`style_json`)) AFTER `tags_json`;

-- Bölgelerin sürümü: her ekleme, güncelleme ve silmede bir artar. İstemci önbelleği bununla tazelenir.
CREATE TABLE IF NOT EXISTS `zone_revision` (
  `id`  TINYINT UNSIGNED NOT NULL,
  `rev` BIGINT UNSIGNED NOT NULL DEFAULT 0,
  PRIMARY KEY (`id`),
  CONSTRAINT `chk_zone_revision_tek` CHECK (`id` = 1)
) ENGINE=InnoDB;
INSERT IGNORE INTO `zone_revision` (`id`, `rev`) VALUES (1, 0);

-- geometry_json → geometry_geom, sınır kutusu ve merkez
DROP TRIGGER IF EXISTS `trg_zones_bi`;
DROP TRIGGER IF EXISTS `trg_zones_bu`;
DROP TRIGGER IF EXISTS `trg_zones_ai`;
DROP TRIGGER IF EXISTS `trg_zones_au`;
DROP TRIGGER IF EXISTS `trg_zones_ad`;

DELIMITER $$
CREATE TRIGGER `trg_zones_bi` BEFORE INSERT ON `zones` FOR EACH ROW
BEGIN
  SET NEW.geometry_geom = ST_GeomFromGeoJSON(NEW.geometry_json, 1, 4326);
  SET NEW.bbox_geom     = ST_Envelope(NEW.geometry_geom);
  SET NEW.bbox_json     = ST_AsGeoJSON(NEW.bbox_geom);
  SET NEW.centroid_json = ST_AsGeoJSON(ST_Centroid(NEW.geometry_geom));
END$$

CREATE TRIGGER `trg_zones_bu` BEFORE UPDATE ON `zones` FOR EACH ROW
BEGIN
  IF NOT (NEW.geometry_json <=> OLD.geometry_json) THEN
    SET NEW.geometry_geom = ST_GeomFromGeoJSON(NEW.geometry_json, 1, 4326);
    SET NEW.bbox_geom     = ST_Envelope(NEW.geometry_geom);
    SET NEW.bbox_json     = ST_AsGeoJSON(NEW.bbox_geom);
    SET NEW.centroid_json = ST_AsGeoJSON(ST_Centroid(NEW.geometry_geom));
  END IF;
END$$

CREATE TRIGGER `trg_zones_ai` AFTER INSERT ON `zones` FOR EACH ROW
  UPDATE `zone_revision` SET `rev` = `rev` + 1 WHERE `id` = 1$$
CREATE TRIGGER `trg_zones_au` AFTER UPDATE ON `zones` FOR EACH ROW
  UPDATE `zone_revision` SET `rev` = `rev` + 1 WHERE `id` = 1$$
CREATE TRIGGER `trg_zones_ad` AFTER DELETE ON `zones` FOR EACH ROW
  UPDATE `zone_revision` SET `rev` = `rev` + 1 WHERE `id` = 1$$
DELIMITER ;
