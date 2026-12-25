CREATE TABLE cup_withdrawal_resolutions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    game_match_id BIGINT UNSIGNED NOT NULL,
    kind VARCHAR(18) NOT NULL,
    first_withdrawal_id BIGINT UNSIGNED NOT NULL,
    second_withdrawal_id BIGINT UNSIGNED NULL,
    resolved_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_cup_withdrawal_resolutions_match_kind (game_match_id, kind),
    KEY ix_cup_withdrawal_resolutions_first (first_withdrawal_id),
    KEY ix_cup_withdrawal_resolutions_second (second_withdrawal_id),
    CONSTRAINT fk_cup_withdrawal_resolutions_match FOREIGN KEY (game_match_id)
        REFERENCES game_matches(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_withdrawal_resolutions_first FOREIGN KEY (first_withdrawal_id)
        REFERENCES cup_withdrawals(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_cup_withdrawal_resolutions_second FOREIGN KEY (second_withdrawal_id)
        REFERENCES cup_withdrawals(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_cup_withdrawal_resolutions_kind CHECK (game_match_id > 0 AND first_withdrawal_id > 0
        AND ((kind = 'walkover' AND second_withdrawal_id IS NULL)
        OR (kind = 'double_withdrawal' AND second_withdrawal_id IS NOT NULL AND second_withdrawal_id > first_withdrawal_id)))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b4-2:TOKEN'
