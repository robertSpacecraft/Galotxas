CREATE TABLE league_incident_resolutions (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    operation_id CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    category_id BIGINT UNSIGNED NOT NULL,
    game_match_id BIGINT UNSIGNED NOT NULL,
    evidence_type VARCHAR(20) NOT NULL,
    result_report_id BIGINT UNSIGNED NULL,
    reschedule_request_id BIGINT UNSIGNED NULL,
    revision_sequence INT UNSIGNED NOT NULL,
    revision_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
    evidence_payload TEXT NOT NULL,
    evidence_digest CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_user_id BIGINT UNSIGNED NOT NULL,
    actor_name_snapshot VARCHAR(255) NOT NULL,
    reason TEXT NOT NULL,
    resolved_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_lir_result_report (result_report_id),
    UNIQUE KEY uq_lir_reschedule_request (reschedule_request_id),
    KEY ix_lir_match (game_match_id),
    KEY ix_lir_category (category_id),
    KEY ix_lir_operation (operation_id),
    CONSTRAINT fk_lir_category FOREIGN KEY (category_id)
        REFERENCES categories(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_lir_match FOREIGN KEY (game_match_id)
        REFERENCES game_matches(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_lir_result_report FOREIGN KEY (result_report_id)
        REFERENCES match_result_reports(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT fk_lir_reschedule_request FOREIGN KEY (reschedule_request_id)
        REFERENCES match_reschedule_requests(id) ON DELETE RESTRICT ON UPDATE RESTRICT,
    CONSTRAINT ck_lir_evidence CHECK ((evidence_type = 'result_report' AND result_report_id IS NOT NULL
        AND result_report_id > 0 AND reschedule_request_id IS NULL)
        OR (evidence_type = 'reschedule_request' AND reschedule_request_id IS NOT NULL
        AND reschedule_request_id > 0 AND result_report_id IS NULL)),
    CONSTRAINT ck_lir_ids CHECK (category_id > 0 AND game_match_id > 0 AND actor_user_id > 0),
    CONSTRAINT ck_lir_anchor CHECK ((revision_sequence = 0 AND revision_digest IS NULL)
        OR (revision_sequence > 0 AND revision_digest REGEXP '^[0-9a-f]{64}$')),
    CONSTRAINT ck_lir_payload CHECK (JSON_VALID(evidence_payload) AND evidence_digest REGEXP '^[0-9a-f]{64}$'
        AND operation_id REGEXP '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'),
    CONSTRAINT ck_lir_text CHECK (actor_name_snapshot REGEXP '[^[:space:]]'
        AND reason REGEXP '[^[:space:]]' AND CHAR_LENGTH(reason) <= 2000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin COMMENT='galotxas:g03-g04-1:TOKEN'
