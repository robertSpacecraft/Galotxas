CREATE TABLE category_entry_withdrawal_observations (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id BIGINT UNSIGNED NOT NULL,
    genesis_id BIGINT UNSIGNED NOT NULL,
    genesis_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    withdrawal_id BIGINT UNSIGNED NOT NULL,

    generation_context VARCHAR(32)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    manifest_id BIGINT UNSIGNED NULL,
    manifest_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NULL,

    observation_origin VARCHAR(24)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    confirmation_version SMALLINT UNSIGNED NULL,

    observed_at DATETIME(6) NOT NULL,
    writer_version VARCHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    actor_kind VARCHAR(8)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    actor_source_user_id BIGINT UNSIGNED NULL,
    actor_name_snapshot VARCHAR(255)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    actor_system_key VARCHAR(128)
        CHARACTER SET ascii COLLATE ascii_bin NULL,

    observation_payload LONGTEXT
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    observation_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_cewo_withdrawal (withdrawal_id),

    KEY ix_cewo_category (category_id),
    KEY ix_cewo_genesis
        (genesis_id, category_id, genesis_digest),
    KEY ix_cewo_manifest
        (manifest_id, category_id, manifest_digest),

    CONSTRAINT fk_cewo_category
        FOREIGN KEY (category_id)
        REFERENCES categories (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    CONSTRAINT fk_cewo_genesis
        FOREIGN KEY (genesis_id, category_id, genesis_digest)
        REFERENCES league_category_geneses
            (id, category_id, genesis_digest)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    CONSTRAINT fk_cewo_withdrawal
        FOREIGN KEY (withdrawal_id)
        REFERENCES category_entry_withdrawals (id)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    CONSTRAINT fk_cewo_manifest
        FOREIGN KEY (manifest_id, category_id, manifest_digest)
        REFERENCES league_generation_manifests
            (id, category_id, manifest_digest)
        ON DELETE RESTRICT ON UPDATE RESTRICT,

    CONSTRAINT ck_cewo_context CHECK (
        (
            generation_context = 'manifested_generation'
            AND manifest_id IS NOT NULL
            AND manifest_digest IS NOT NULL
            AND CHAR_LENGTH(manifest_digest) = 64
            AND BINARY manifest_digest REGEXP '^[0-9a-f]{64}$'
        )
        OR
        (
            generation_context IN (
                'before_first_generation',
                'legacy_unproven'
            )
            AND manifest_id IS NULL
            AND manifest_digest IS NULL
        )
    ),

    CONSTRAINT ck_cewo_origin CHECK (
        (
            observation_origin = 'withdrawal_confirmation'
            AND confirmation_version IS NOT NULL
            AND confirmation_version > 0
        )
        OR
        (
            observation_origin = 'legacy_observation'
            AND confirmation_version IS NULL
            AND generation_context = 'legacy_unproven'
        )
    ),

    CONSTRAINT ck_cewo_writer CHECK (
        writer_version REGEXP '[^[:space:]]'
    ),

    CONSTRAINT ck_cewo_actor CHECK (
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

    CONSTRAINT ck_cewo_payload CHECK (
        JSON_VALID(observation_payload)
    ),

    CONSTRAINT ck_cewo_digest CHECK (
        CHAR_LENGTH(genesis_digest) = 64
        AND BINARY genesis_digest REGEXP '^[0-9a-f]{64}$'
        AND CHAR_LENGTH(observation_digest) = 64
        AND BINARY observation_digest REGEXP '^[0-9a-f]{64}$'
    )
)
ENGINE = InnoDB
ROW_FORMAT = DYNAMIC
DEFAULT CHARACTER SET utf8mb4
COLLATE utf8mb4_bin
COMMENT = 'galotxas:g03-b2c2:00000000000000000000000000000000';
