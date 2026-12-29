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

-- Hesaplar. Kullanıcı adı küçük harfe çevrilmiş ASCII'dir (uygulama denetler); parola Argon2id özeti.
CREATE TABLE IF NOT EXISTS `users` (
  `id`            BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `username`      VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `password_hash` VARCHAR(255) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `failed_logins` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  `locked_until`  TIMESTAMP NULL DEFAULT NULL,
  `last_login_at` TIMESTAMP NULL DEFAULT NULL,
  `created_at`    TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_users_username` (`username`),
  CONSTRAINT `chk_users_username` CHECK (`username` REGEXP '^[a-z0-9][a-z0-9._-]{1,30}[a-z0-9]$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Oturumlar: çerezdeki belirtecin SHA-256 özeti. Kullanıcı silinince oturumları da gider.
CREATE TABLE IF NOT EXISTS `sessions` (
  `token_hash`   BINARY(32) NOT NULL,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_seen_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `expires_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`token_hash`),
  KEY `idx_sessions_user` (`user_id`, `last_seen_at`),
  KEY `idx_sessions_expires` (`expires_at`),
  CONSTRAINT `fk_sessions_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- Bölge sahipliği: owner_id NULL ise ortak bölge (herkes görür). Sahipli bölge öntanımlı özeldir (is_public = 0).
-- Kullanıcı silinince bölgeleri de silinir.
ALTER TABLE `zones` ADD COLUMN IF NOT EXISTS `owner_id` BIGINT UNSIGNED NULL DEFAULT NULL AFTER `meta_json`;
ALTER TABLE `zones` ADD COLUMN IF NOT EXISTS `is_public` TINYINT(1) NOT NULL DEFAULT 0 AFTER `owner_id`;
ALTER TABLE `zones` ADD INDEX IF NOT EXISTS `idx_zones_owner` (`owner_id`, `is_public`);
ALTER TABLE `zones` ADD CONSTRAINT `fk_zones_owner` FOREIGN KEY IF NOT EXISTS (`owner_id`) REFERENCES `users` (`id`) ON DELETE CASCADE;

-- Salt okunur paylaşım: bölge başına bir nonce. Bağlantılar bu nonce'la imzalanır (src/Share/ShareToken.php);
-- satır silinince ya da nonce değişince o bölgenin bütün paylaşım bağlantıları geçersiz olur.
-- Ayrı tabloda durur: zones'ta bir sütun olsaydı her paylaşım bölgenin sürümünü ve updated_at'ini değiştirirdi.
CREATE TABLE IF NOT EXISTS `zone_shares` (
  `zone_id`    BIGINT UNSIGNED NOT NULL,
  `nonce`      BINARY(8) NOT NULL,
  `created_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`zone_id`),
  CONSTRAINT `fk_zone_shares_zone` FOREIGN KEY (`zone_id`) REFERENCES `zones` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB;

-- API anahtarları: betiklerin ve öteki uygulamaların oturumsuz erişimi. Anahtarın kendisi saklanmaz, SHA-256 özeti
-- tutulur; `prefix` anahtarın görünen, arama için kullanılan başıdır. Kullanıcı silinince anahtarları da gider.
CREATE TABLE IF NOT EXISTS `api_keys` (
  `id`           BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id`      BIGINT UNSIGNED NOT NULL,
  `name`         VARCHAR(60) NOT NULL,
  `prefix`       CHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `key_hash`     BINARY(32) NOT NULL,
  `scope`        ENUM('read','write') NOT NULL DEFAULT 'write',
  `created_at`   TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `last_used_at` TIMESTAMP NULL DEFAULT NULL,
  `expires_at`   TIMESTAMP NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_api_keys_prefix` (`prefix`),
  KEY `idx_api_keys_user` (`user_id`),
  CONSTRAINT `fk_api_keys_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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
