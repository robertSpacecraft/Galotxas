CREATE TABLE category_official_result_sources (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    official_result_id BIGINT UNSIGNED NOT NULL,
    source_schema VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    canonical_payload LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    payload_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    recorded_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_cor_sources_result (official_result_id),
    CONSTRAINT fk_cor_sources_result FOREIGN KEY (official_result_id)
        REFERENCES category_official_results(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_cor_sources_schema CHECK (official_result_id > 0 AND BINARY source_schema = 'league-source-v2'),
    CONSTRAINT ck_cor_sources_payload CHECK (JSON_VALID(canonical_payload) AND JSON_TYPE(canonical_payload) = 'OBJECT'),
    CONSTRAINT ck_cor_sources_digest CHECK (payload_digest REGEXP '^[0-9a-f]{64}$'
        AND BINARY payload_digest = SHA2(canonical_payload, 256))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b2c5:TOKEN'
