CREATE TABLE league_category_geneses (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    category_id BIGINT UNSIGNED NOT NULL,

    boundary_kind VARCHAR(24)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    boundary_origin VARCHAR(24)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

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

    genesis_payload LONGTEXT
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    genesis_digest CHAR(64)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,

    PRIMARY KEY (id),
    UNIQUE KEY uq_lcg_category (category_id),
    UNIQUE KEY uq_lcg_identity_digest
        (id, category_id, genesis_digest),

    CONSTRAINT fk_lcg_category
        FOREIGN KEY (category_id)
        REFERENCES categories (id)
        ON DELETE CASCADE ON UPDATE RESTRICT,

    CONSTRAINT ck_lcg_boundary CHECK (
        (
            boundary_kind = 'empty_instrumented'
            AND boundary_origin = 'category_creation'
        )
        OR
        (
            boundary_kind = 'legacy_boundary'
            AND boundary_origin = 'legacy_observation'
        )
    ),

    CONSTRAINT ck_lcg_writer CHECK (
        writer_version REGEXP '[^[:space:]]'
    ),

    CONSTRAINT ck_lcg_actor CHECK (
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

    CONSTRAINT ck_lcg_payload CHECK (
        JSON_VALID(genesis_payload)
    ),

    CONSTRAINT ck_lcg_digest CHECK (
        CHAR_LENGTH(genesis_digest) = 64
        AND BINARY genesis_digest REGEXP '^[0-9a-f]{64}$'
    )
)
ENGINE = InnoDB
ROW_FORMAT = DYNAMIC
DEFAULT CHARACTER SET utf8mb4
COLLATE utf8mb4_bin
COMMENT = 'galotxas:g03-b2c2:00000000000000000000000000000000';
