CREATE TABLE cup_official_participants (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    official_result_id BIGINT UNSIGNED NOT NULL,
    final_position TINYINT UNSIGNED NOT NULL,
    source_entry_id BIGINT UNSIGNED NOT NULL,
    entry_type VARCHAR(6) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    source_player_id BIGINT UNSIGNED NULL,
    source_team_id BIGINT UNSIGNED NULL,
    members_payload LONGTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    seed TINYINT UNSIGNED NOT NULL,
    league_position INT UNSIGNED NOT NULL,
    decisive_match_id BIGINT UNSIGNED NOT NULL,
    position_source VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    identity_projection VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    display_name_snapshot VARCHAR(255) NOT NULL,
    public_display_name VARCHAR(255) NOT NULL,
    public_anonymized_at DATETIME(6) NULL,
    recorded_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_cup_official_participants_position (official_result_id, final_position),
    UNIQUE KEY uq_cup_official_participants_entry (official_result_id, source_entry_id),
    UNIQUE KEY uq_cup_official_participants_seed (official_result_id, seed),
    KEY ix_cup_official_participants_entry (source_entry_id),
    KEY ix_cup_official_participants_player (source_player_id),
    KEY ix_cup_official_participants_team (source_team_id),
    KEY ix_cup_official_participants_match (decisive_match_id),
    CONSTRAINT fk_cup_official_participants_result FOREIGN KEY (official_result_id)
        REFERENCES category_official_results(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_cup_official_participants_ids CHECK (official_result_id > 0 AND source_entry_id > 0
        AND decisive_match_id > 0 AND league_position > 0
        AND final_position BETWEEN 1 AND 4 AND seed BETWEEN 1 AND 4
        AND (source_player_id IS NULL OR source_player_id > 0)
        AND (source_team_id IS NULL OR source_team_id > 0)),
    CONSTRAINT ck_cup_official_participants_kind CHECK (
        (BINARY entry_type = 'player' AND source_player_id IS NOT NULL AND source_team_id IS NULL)
        OR (BINARY entry_type = 'team' AND source_player_id IS NULL AND source_team_id IS NOT NULL)),
    CONSTRAINT ck_cup_official_participants_members CHECK (JSON_VALID(members_payload)
        AND JSON_TYPE(members_payload) = 'ARRAY' AND (
            (entry_type = 'player' AND JSON_LENGTH(members_payload) = 0)
            OR (entry_type = 'team' AND JSON_LENGTH(members_payload) = 2 AND COALESCE(
                JSON_TYPE(JSON_EXTRACT(members_payload, '$[0]')) = 'OBJECT'
                AND JSON_TYPE(JSON_EXTRACT(members_payload, '$[1]')) = 'OBJECT'
                AND JSON_LENGTH(members_payload, '$[0]') = 2 AND JSON_LENGTH(members_payload, '$[1]') = 2
                AND JSON_TYPE(JSON_EXTRACT(members_payload, '$[0].player_id')) = 'INTEGER'
                AND JSON_TYPE(JSON_EXTRACT(members_payload, '$[1].player_id')) = 'INTEGER'
                AND JSON_EXTRACT(members_payload, '$[0].player_id') > 0
                AND JSON_EXTRACT(members_payload, '$[1].player_id') > 0
                AND JSON_EXTRACT(members_payload, '$[0].player_id') <> JSON_EXTRACT(members_payload, '$[1].player_id')
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(members_payload, '$[0].role')) IN ('front', 'back')
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(members_payload, '$[1].role')) IN ('front', 'back')
                AND BINARY JSON_UNQUOTE(JSON_EXTRACT(members_payload, '$[0].role'))
                    <> BINARY JSON_UNQUOTE(JSON_EXTRACT(members_payload, '$[1].role')), 0)))),
    CONSTRAINT ck_cup_official_participants_source CHECK (BINARY position_source IN ('played', 'walkover')),
    CONSTRAINT ck_cup_official_participants_identity CHECK (
        ((entry_type = 'player' AND BINARY identity_projection IN ('alias', 'name_initial', 'anonymous'))
            OR (entry_type = 'team' AND BINARY identity_projection = 'team_name'))
        AND display_name_snapshot REGEXP '[^[:space:]]'
        AND public_display_name REGEXP '[^[:space:]]'
        AND public_anonymized_at IS NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-b4-3:TOKEN'
