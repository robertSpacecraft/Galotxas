CREATE TABLE cup_renunciations (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    category_id BIGINT UNSIGNED NOT NULL,
    category_entry_id BIGINT UNSIGNED NOT NULL,
    affected_player_id BIGINT UNSIGNED NULL,
    league_official_result_id BIGINT UNSIGNED NOT NULL,
    league_source_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    league_position INT UNSIGNED NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    actor_name_snapshot VARCHAR(255) NOT NULL,
    reason TEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    confirmed_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    renounced_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_cup_renunciations_entry (category_entry_id),
    KEY ix_cup_renunciations_category (category_id, id),
    KEY ix_cup_renunciations_league (league_official_result_id),
    CONSTRAINT fk_cup_renunciations_category FOREIGN KEY (category_id)
        REFERENCES categories(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_renunciations_entry FOREIGN KEY (category_entry_id)
        REFERENCES category_entries(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_renunciations_league FOREIGN KEY (league_official_result_id)
        REFERENCES category_official_results(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_cup_renunciations_ids CHECK (category_id > 0 AND category_entry_id > 0
        AND (affected_player_id IS NULL OR affected_player_id > 0)
        AND league_official_result_id > 0 AND league_position > 0 AND actor_user_id > 0),
    CONSTRAINT ck_cup_renunciations_digests CHECK (league_source_digest REGEXP '^[0-9a-f]{64}$'
        AND confirmed_digest REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_cup_renunciations_text CHECK (actor_name_snapshot REGEXP '[^[:space:]]'
        AND reason REGEXP '[^[:space:]]')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b4-1:TOKEN'
