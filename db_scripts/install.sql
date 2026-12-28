CREATE TABLE IF NOT EXISTS %PREFIX%_plugin_dav_sync
(
    sync_id                 integer unsigned    NOT NULL    AUTO_INCREMENT,
    sync_org_id             integer unsigned    NOT NULL,
    sync_usr_id             integer unsigned    NOT NULL,
    sync_collection_type    varchar(16)         NOT NULL,
    sync_collection_id      varchar(64)         NOT NULL,
    sync_token              varchar(64)         NOT NULL,
    sync_resources          longtext            NOT NULL,
    sync_timestamp_create   timestamp           NOT NULL    DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (sync_id),
    CONSTRAINT %PREFIX%_uq_dvs_lookup UNIQUE (sync_org_id, sync_usr_id, sync_collection_type, sync_collection_id, sync_token),
    CONSTRAINT %PREFIX%_uq_dvs_created UNIQUE (sync_timestamp_create, sync_id)
)
ENGINE = InnoDB
DEFAULT CHARSET = utf8mb4
COLLATE = utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS %PREFIX%_plugin_dav_sync_cache
(
    cache_id                 integer unsigned    NOT NULL    AUTO_INCREMENT,
    cache_org_id             integer unsigned    NOT NULL,
    cache_usr_id             integer unsigned    NOT NULL,
    cache_collection_type    varchar(16)         NOT NULL,
    cache_collection_id      varchar(64)         NOT NULL,
    cache_token              varchar(64)         NOT NULL,
    cache_resources          longtext            NOT NULL,
    cache_settings_hash      varchar(64)         NOT NULL,
    cache_computed_at        timestamp           NOT NULL    DEFAULT CURRENT_TIMESTAMP,
    PRIMARY KEY (cache_id),
    CONSTRAINT %PREFIX%_uq_dvc_lookup UNIQUE (cache_org_id, cache_usr_id, cache_collection_type, cache_collection_id),
    CONSTRAINT %PREFIX%_uq_dvc_computed UNIQUE (cache_computed_at, cache_id)
)
ENGINE = InnoDB
DEFAULT CHARSET = utf8mb4
COLLATE = utf8mb4_unicode_ci;
