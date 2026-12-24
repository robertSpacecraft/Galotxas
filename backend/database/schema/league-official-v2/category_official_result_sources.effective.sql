CREATE TABLE `category_official_result_sources` (
  `id` bigint(20) unsigned NOT NULL AUTO_INCREMENT,
  `official_result_id` bigint(20) unsigned NOT NULL,
  `source_schema` varchar(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `canonical_payload` longtext NOT NULL,
  `payload_digest` char(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
  `recorded_at` datetime(6) NOT NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `uq_cor_sources_result` (`official_result_id`),
  CONSTRAINT `fk_cor_sources_result` FOREIGN KEY (`official_result_id`) REFERENCES `category_official_results` (`id`),
  CONSTRAINT `ck_cor_sources_schema` CHECK (`official_result_id` > 0 and cast(`source_schema` as char charset binary) = 'league-source-v2'),
  CONSTRAINT `ck_cor_sources_payload` CHECK (json_valid(`canonical_payload`) and json_type(`canonical_payload`) = 'OBJECT'),
  CONSTRAINT `ck_cor_sources_digest` CHECK (`payload_digest` regexp '^[0-9a-f]{64}$' and cast(`payload_digest` as char charset binary) = sha2(`canonical_payload`,256))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b2c5:TOKEN'
