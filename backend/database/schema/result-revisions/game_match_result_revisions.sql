CREATE TABLE game_match_result_revisions (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    category_id BIGINT UNSIGNED NOT NULL,
    game_match_id BIGINT UNSIGNED NOT NULL,

    revision_sequence INT UNSIGNED NOT NULL,
    previous_revision_sequence INT UNSIGNED NULL,
    previous_revision_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NULL,

    coverage_kind VARCHAR(24)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    event_kind VARCHAR(32)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    operation_id CHAR(36)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    command_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    generation_context VARCHAR(32)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    manifest_id BIGINT UNSIGNED NULL,
    manifest_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NULL,

    cause_withdrawal_id BIGINT UNSIGNED NULL,
    cause_game_match_id BIGINT UNSIGNED NULL,

    recorded_at DATETIME(6) NOT NULL,

    schema_version SMALLINT UNSIGNED NOT NULL,

    writer_version VARCHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    actor_kind VARCHAR(8)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    actor_source_user_id BIGINT UNSIGNED NULL,

    actor_system_key VARCHAR(128)
        CHARACTER SET ascii COLLATE ascii_bin NULL,

    reason TEXT
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,

    before_state_payload LONGTEXT
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,

    after_state_payload LONGTEXT
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,

    causal_payload LONGTEXT
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,

    revision_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    PRIMARY KEY (id),

    UNIQUE KEY uq_gmrr_match_sequence
        (game_match_id, revision_sequence),

    UNIQUE KEY uq_gmrr_match_operation
        (game_match_id, operation_id),

    UNIQUE KEY uq_gmrr_chain_target
        (
            category_id,
            game_match_id,
            revision_sequence,
            revision_digest
        ),

    KEY ix_gmrr_category_match
        (category_id, game_match_id),

    KEY ix_gmrr_previous
        (
            category_id,
            game_match_id,
            previous_revision_sequence,
            previous_revision_digest
        ),

    KEY ix_gmrr_manifest
        (manifest_id, category_id, manifest_digest),

    KEY ix_gmrr_withdrawal
        (cause_withdrawal_id),

    KEY ix_gmrr_cause_match
        (cause_game_match_id),

    CONSTRAINT fk_gmrr_category
        FOREIGN KEY (category_id)
        REFERENCES categories (id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_gmrr_match
        FOREIGN KEY (game_match_id)
        REFERENCES game_matches (id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_gmrr_previous
        FOREIGN KEY (
            category_id,
            game_match_id,
            previous_revision_sequence,
            previous_revision_digest
        )
        REFERENCES game_match_result_revisions (
            category_id,
            game_match_id,
            revision_sequence,
            revision_digest
        )
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_gmrr_manifest
        FOREIGN KEY (
            manifest_id,
            category_id,
            manifest_digest
        )
        REFERENCES league_generation_manifests (
            id,
            category_id,
            manifest_digest
        )
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_gmrr_withdrawal
        FOREIGN KEY (cause_withdrawal_id)
        REFERENCES category_entry_withdrawals (id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT fk_gmrr_cause_match
        FOREIGN KEY (cause_game_match_id)
        REFERENCES category_entry_withdrawal_matches
            (game_match_id)
        ON DELETE RESTRICT
        ON UPDATE RESTRICT,

    CONSTRAINT ck_gmrr_positive_ids CHECK (
        category_id > 0
        AND game_match_id > 0
        AND (
            manifest_id IS NULL
            OR manifest_id > 0
        )
        AND (
            cause_withdrawal_id IS NULL
            OR cause_withdrawal_id > 0
        )
        AND (
            cause_game_match_id IS NULL
            OR cause_game_match_id > 0
        )
    ),

    CONSTRAINT ck_gmrr_schema CHECK (
        schema_version = 1
    ),

    CONSTRAINT ck_gmrr_sequence CHECK (
        revision_sequence > 0
    ),

    CONSTRAINT ck_gmrr_chain CHECK (
        (
            revision_sequence = 1
            AND BINARY coverage_kind = 'first_observed'
            AND previous_revision_sequence IS NULL
            AND previous_revision_digest IS NULL
        )
        OR
        (
            revision_sequence > 1
            AND BINARY coverage_kind = 'continuous'
            AND previous_revision_sequence IS NOT NULL
            AND previous_revision_sequence > 0
            AND previous_revision_sequence + 1
                = revision_sequence
            AND previous_revision_digest IS NOT NULL
        )
    ),

    CONSTRAINT ck_gmrr_event CHECK (
        BINARY event_kind IN (
            'report_submitted',
            'reports_agreed',
            'reports_disagreed',
            'admin_set_result',
            'admin_validate_result',
            'admin_correct_result',
            'admin_reset_result',
            'admin_status_changed',
            'admin_attribution_changed',
            'conflict_resolved',
            'withdrawal_not_played',
            'withdrawal_legacy_annulled'
        )
    ),

    CONSTRAINT ck_gmrr_operation CHECK (
        CHAR_LENGTH(operation_id) = 36
        AND BINARY operation_id REGEXP
            '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
    ),

    CONSTRAINT ck_gmrr_context CHECK (
        (
            BINARY generation_context = 'manifested_generation'
            AND manifest_id IS NOT NULL
            AND manifest_digest IS NOT NULL
        )
        OR
        (
            BINARY generation_context = 'legacy_unproven'
            AND manifest_id IS NULL
            AND manifest_digest IS NULL
        )
    ),

    CONSTRAINT ck_gmrr_withdrawal_cause CHECK (
        (
            BINARY event_kind IN (
                'withdrawal_not_played',
                'withdrawal_legacy_annulled'
            )
            AND cause_withdrawal_id IS NOT NULL
            AND cause_game_match_id IS NOT NULL
            AND cause_game_match_id = game_match_id
        )
        OR
        (
            BINARY event_kind NOT IN (
                'withdrawal_not_played',
                'withdrawal_legacy_annulled'
            )
            AND cause_withdrawal_id IS NULL
            AND cause_game_match_id IS NULL
        )
    ),

    CONSTRAINT ck_gmrr_actor CHECK (
        (
            BINARY actor_kind = 'user'
            AND actor_source_user_id IS NOT NULL
            AND actor_source_user_id > 0
            AND actor_system_key IS NULL
        )
        OR
        (
            BINARY actor_kind = 'system'
            AND actor_source_user_id IS NULL
            AND actor_system_key IS NOT NULL
            AND BINARY actor_system_key
                REGEXP '^[a-z0-9][a-z0-9._:/-]{0,127}$'
        )
    ),

    CONSTRAINT ck_gmrr_writer CHECK (
        writer_version REGEXP '[^[:space:]]'
    ),

    CONSTRAINT ck_gmrr_reason CHECK (
        reason IS NULL
        OR reason REGEXP '[^[:space:]]'
    ),

    CONSTRAINT ck_gmrr_payloads CHECK (
        JSON_VALID(before_state_payload)
        AND JSON_VALID(after_state_payload)
        AND JSON_VALID(causal_payload)
    ),

    CONSTRAINT ck_gmrr_digests CHECK (
        CHAR_LENGTH(command_digest) = 64
        AND BINARY command_digest REGEXP '^[0-9a-f]{64}$'

        AND CHAR_LENGTH(revision_digest) = 64
        AND BINARY revision_digest REGEXP '^[0-9a-f]{64}$'

        AND (
            previous_revision_digest IS NULL
            OR (
                CHAR_LENGTH(previous_revision_digest) = 64
                AND BINARY previous_revision_digest
                    REGEXP '^[0-9a-f]{64}$'
            )
        )

        AND (
            manifest_digest IS NULL
            OR (
                CHAR_LENGTH(manifest_digest) = 64
                AND BINARY manifest_digest
                    REGEXP '^[0-9a-f]{64}$'
            )
        )
    )
)
ENGINE = InnoDB
ROW_FORMAT = DYNAMIC
DEFAULT CHARACTER SET utf8mb4
COLLATE utf8mb4_bin
COMMENT = 'galotxas:g03-b2c2b:00000000000000000000000000000000';
