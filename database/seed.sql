-- Pafta · örnek veri (Antalya). Boş bir veritabanında schema.sql'den sonra çalıştır.
SET NAMES utf8mb4;

INSERT INTO `zones` (`name`, `geometry_json`, `area_m2`) VALUES
('Havalimanı',
 '{"type":"Polygon","coordinates":[[[30.786124,36.923689],[30.776677,36.882646],[30.818073,36.874956],[30.825459,36.915592],[30.786124,36.923689]]]}',
 16956791.020557),
('Fener',
 '{"type":"Polygon","coordinates":[[[30.76212,36.852295],[30.758518,36.845976],[30.792657,36.85202],[30.790941,36.858064],[30.762807,36.870287],[30.748739,36.850921],[30.76212,36.852295]]]}',
 5601601.1211534);
