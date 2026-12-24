CREATE TABLE cup_official_sources (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    official_result_id BIGINT UNSIGNED NOT NULL,
    category_id BIGINT UNSIGNED NOT NULL,
    official_version INT UNSIGNED NOT NULL,
    cup_draw_source_id BIGINT UNSIGNED NOT NULL,
    source_schema VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    canonical_payload LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    payload_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    coordinates_schema VARCHAR(40) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    coordinates_payload LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    coordinates_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    actor_name_snapshot VARCHAR(255) NOT NULL,
    recorded_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_cup_official_sources_result (official_result_id),
    UNIQUE KEY uq_cup_official_sources_version (category_id, official_version),
    KEY ix_cup_official_sources_draw (cup_draw_source_id),
    CONSTRAINT fk_cup_official_sources_result FOREIGN KEY (official_result_id)
        REFERENCES category_official_results(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_official_sources_category FOREIGN KEY (category_id)
        REFERENCES categories(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_official_sources_draw FOREIGN KEY (cup_draw_source_id)
        REFERENCES cup_draw_sources(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_cup_official_sources_ids CHECK (official_result_id > 0 AND category_id > 0 AND official_version > 0
        AND cup_draw_source_id > 0 AND actor_user_id > 0),
    CONSTRAINT ck_cup_official_sources_schema CHECK (BINARY source_schema = 'cup-source-v2'
        AND BINARY coordinates_schema = 'cup-official-coordinates-v1'),
    CONSTRAINT ck_cup_official_sources_payload CHECK (JSON_VALID(canonical_payload) AND JSON_TYPE(canonical_payload) = 'OBJECT'
        AND JSON_VALID(coordinates_payload) AND JSON_TYPE(coordinates_payload) = 'OBJECT'),
    CONSTRAINT ck_cup_official_sources_digest CHECK (payload_digest REGEXP '^[0-9a-f]{64}$'
        AND BINARY payload_digest = SHA2(canonical_payload, 256)
        AND coordinates_digest REGEXP '^[0-9a-f]{64}$'
        AND BINARY coordinates_digest = SHA2(coordinates_payload, 256)),
    CONSTRAINT ck_cup_official_sources_actor CHECK (actor_name_snapshot REGEXP '[^[:space:]]')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b4-3:TOKEN'
