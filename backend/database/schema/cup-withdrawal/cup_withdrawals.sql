CREATE TABLE cup_withdrawals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    cup_draw_source_id BIGINT UNSIGNED NOT NULL,
    category_entry_id BIGINT UNSIGNED NOT NULL,
    affected_player_id BIGINT UNSIGNED NULL,
    source_game_match_id BIGINT UNSIGNED NOT NULL,
    effective_stage VARCHAR(16) NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    actor_name_snapshot VARCHAR(255) NOT NULL,
    reason TEXT NOT NULL,
    confirmed_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    withdrawn_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_cup_withdrawals_draw_entry (cup_draw_source_id, category_entry_id),
    KEY ix_cup_withdrawals_entry (category_entry_id),
    KEY ix_cup_withdrawals_match (source_game_match_id),
    CONSTRAINT fk_cup_withdrawals_draw FOREIGN KEY (cup_draw_source_id)
        REFERENCES cup_draw_sources(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_withdrawals_entry FOREIGN KEY (category_entry_id)
        REFERENCES category_entries(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_withdrawals_match FOREIGN KEY (source_game_match_id)
        REFERENCES game_matches(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_cup_withdrawals_ids CHECK (cup_draw_source_id > 0 AND category_entry_id > 0
        AND source_game_match_id > 0 AND actor_user_id > 0 AND (affected_player_id IS NULL OR affected_player_id > 0)),
    CONSTRAINT ck_cup_withdrawals_stage CHECK (effective_stage IN ('semifinal', 'final', 'third_place')),
    CONSTRAINT ck_cup_withdrawals_digest CHECK (confirmed_digest REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT ck_cup_withdrawals_text CHECK (actor_name_snapshot REGEXP '[^[:space:]]'
        AND reason REGEXP '[^[:space:]]' AND CHAR_LENGTH(reason) <= 2000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b4-2:TOKEN'
