-- DIALUP_QUEUE_PERMISSIONS_AUDIT_V01
-- STAGED ONLY - DO NOT EXECUTE YET

CREATE TABLE dialup_user_queue_permissions_audit (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,

    admin_username VARCHAR(190)
        CHARACTER SET utf8mb4
        COLLATE utf8mb4_bin NOT NULL,

    target_username VARCHAR(190)
        CHARACTER SET utf8mb4
        COLLATE utf8mb4_bin NOT NULL,

    queue_id INT UNSIGNED NOT NULL,

    old_view_history TINYINT(1) NOT NULL,
    new_view_history TINYINT(1) NOT NULL,

    old_manage_jobs TINYINT(1) NOT NULL,
    new_manage_jobs TINYINT(1) NOT NULL,

    changed_at DATETIME NOT NULL,

    PRIMARY KEY (id),
    KEY idx_target_time (target_username, changed_at),
    KEY idx_queue_time (queue_id, changed_at)
)
ENGINE=InnoDB
DEFAULT CHARACTER SET utf8mb4
COLLATE=utf8mb4_unicode_ci;
