CREATE TABLE cup_draw_sources (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id BIGINT UNSIGNED NOT NULL,
    draw_sequence INT UNSIGNED NOT NULL,
    league_official_result_id BIGINT UNSIGNED NOT NULL,
    semifinal_round_id BIGINT UNSIGNED NOT NULL,
    source_schema VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    canonical_payload LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    payload_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    actor_name_snapshot VARCHAR(255) NOT NULL,
    recorded_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_cup_draw_sources_sequence (category_id, draw_sequence),
    UNIQUE KEY uq_cup_draw_sources_round (semifinal_round_id),
    KEY ix_cup_draw_sources_league (league_official_result_id),
    CONSTRAINT fk_cup_draw_sources_category FOREIGN KEY (category_id)
        REFERENCES categories(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_draw_sources_league FOREIGN KEY (league_official_result_id)
        REFERENCES category_official_results(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_cup_draw_sources_ids CHECK (category_id > 0 AND draw_sequence > 0
        AND league_official_result_id > 0 AND semifinal_round_id > 0 AND actor_user_id > 0),
    CONSTRAINT ck_cup_draw_sources_schema CHECK (BINARY source_schema = 'cup-draw-v1'),
    CONSTRAINT ck_cup_draw_sources_payload CHECK (JSON_VALID(canonical_payload) AND JSON_TYPE(canonical_payload) = 'OBJECT'),
    CONSTRAINT ck_cup_draw_sources_digest CHECK (payload_digest REGEXP '^[0-9a-f]{64}$'
        AND BINARY payload_digest = SHA2(canonical_payload, 256)),
    CONSTRAINT ck_cup_draw_sources_actor CHECK (actor_name_snapshot REGEXP '[^[:space:]]')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b4-1:TOKEN'
