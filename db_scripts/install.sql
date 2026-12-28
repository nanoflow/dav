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
