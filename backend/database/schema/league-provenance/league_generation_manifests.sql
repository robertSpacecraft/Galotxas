CREATE TABLE league_generation_manifests (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id BIGINT UNSIGNED NOT NULL,
    genesis_id BIGINT UNSIGNED NOT NULL,
    genesis_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    generation_sequence INT UNSIGNED NOT NULL,
    generation_run_id CHAR(36)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    provenance_type VARCHAR(32)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    previous_generation_sequence INT UNSIGNED NULL,
    previous_manifest_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NULL,

    recorded_at DATETIME(6) NOT NULL,
    writer_version VARCHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    actor_kind VARCHAR(8)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_source_user_id BIGINT UNSIGNED NULL,
    actor_name_snapshot VARCHAR(255)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    actor_system_key VARCHAR(128)
        CHARACTER SET ascii COLLATE ascii_bin NULL,

    manifest_payload LONGTEXT
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    manifest_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    PRIMARY KEY (id),

    UNIQUE KEY uq_lgm_category_sequence
        (category_id, generation_sequence),
    UNIQUE KEY uq_lgm_category_run
        (category_id, generation_run_id),
    UNIQUE KEY uq_lgm_identity_category_digest
        (id, category_id, manifest_digest),
    UNIQUE KEY uq_lgm_chain_target
        (category_id, generation_sequence, manifest_digest),

    KEY ix_lgm_run (generation_run_id, category_id),
    KEY ix_lgm_genesis
        (genesis_id, category_id, genesis_digest),
    KEY ix_lgm_previous
        (category_id, previous_generation_sequence,
         previous_manifest_digest),

    CONSTRAINT fk_lgm_category
        FOREIGN KEY (category_id)
        REFERENCES categories (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    CONSTRAINT fk_lgm_genesis
        FOREIGN KEY (genesis_id, category_id, genesis_digest)
        REFERENCES league_category_geneses
            (id, category_id, genesis_digest)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    CONSTRAINT fk_lgm_previous
        FOREIGN KEY (
            category_id,
            previous_generation_sequence,
            previous_manifest_digest
        )
        REFERENCES league_generation_manifests (
            category_id,
            generation_sequence,
            manifest_digest
        )
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    CONSTRAINT ck_lgm_sequence CHECK (
        generation_sequence > 0
    ),

    CONSTRAINT ck_lgm_chain CHECK (
        (
            generation_sequence = 1
            AND previous_generation_sequence IS NULL
            AND previous_manifest_digest IS NULL
        )
        OR
        (
            generation_sequence > 1
            AND previous_generation_sequence IS NOT NULL
            AND previous_generation_sequence > 0
            AND previous_generation_sequence + 1
                = generation_sequence
            AND previous_manifest_digest IS NOT NULL
            AND CHAR_LENGTH(previous_manifest_digest) = 64
            AND BINARY previous_manifest_digest
                REGEXP '^[0-9a-f]{64}$'
        )
    ),

    CONSTRAINT ck_lgm_run CHECK (
        CHAR_LENGTH(generation_run_id) = 36
        AND BINARY generation_run_id REGEXP
            '^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$'
    ),

    CONSTRAINT ck_lgm_provenance CHECK (
        provenance_type IN (
            'instrumented_generation',
            'audited_legacy_adoption'
        )
    ),

    CONSTRAINT ck_lgm_writer CHECK (
        writer_version REGEXP '[^[:space:]]'
    ),

    CONSTRAINT ck_lgm_actor CHECK (
        (
            actor_kind = 'user'
            AND actor_source_user_id IS NOT NULL
            AND actor_source_user_id > 0
            AND actor_name_snapshot IS NOT NULL
            AND actor_name_snapshot REGEXP '[^[:space:]]'
            AND actor_system_key IS NULL
        )
        OR
        (
            actor_kind = 'system'
            AND actor_source_user_id IS NULL
            AND actor_name_snapshot IS NULL
            AND actor_system_key IS NOT NULL
            AND BINARY actor_system_key
                REGEXP '^[a-z0-9][a-z0-9._:/-]{0,127}$'
        )
    ),

    CONSTRAINT ck_lgm_payload CHECK (
        JSON_VALID(manifest_payload)
    ),

    CONSTRAINT ck_lgm_digest CHECK (
        CHAR_LENGTH(genesis_digest) = 64
        AND BINARY genesis_digest REGEXP '^[0-9a-f]{64}$'
        AND CHAR_LENGTH(manifest_digest) = 64
        AND BINARY manifest_digest REGEXP '^[0-9a-f]{64}$'
    )
)
ENGINE = InnoDB
ROW_FORMAT = DYNAMIC
DEFAULT CHARACTER SET utf8mb4
COLLATE utf8mb4_bin
COMMENT = 'galotxas:g03-b2c2:00000000000000000000000000000000';
