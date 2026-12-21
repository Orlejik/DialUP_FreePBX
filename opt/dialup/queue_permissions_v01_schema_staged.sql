-- DIALUP_QUEUE_PERMISSIONS_V01
-- STAGED SCHEMA ONLY - DO NOT EXECUTE BEFORE APPROVAL
--
-- Permissions are assigned explicitly per FreePBX username and queue.
-- No permission rows are granted automatically.
-- Administrative wildcard access is handled by the PHP helper.
--
-- can_view_history: view operator call history
-- can_manage_jobs: cancel/reactivate imported jobs

CREATE TABLE IF NOT EXISTS dialup_user_queue_permissions (
    username VARCHAR(190)
        CHARACTER SET utf8mb4
        COLLATE utf8mb4_bin
        NOT NULL,

    queue_id INT UNSIGNED NOT NULL,

    can_view_history TINYINT(1) NOT NULL DEFAULT 0,

    can_manage_jobs TINYINT(1) NOT NULL DEFAULT 0,

    created_at DATETIME NOT NULL,

    updated_at DATETIME NOT NULL,

    PRIMARY KEY (username, queue_id),

    KEY idx_queue_id (queue_id)
)
ENGINE=InnoDB
DEFAULT CHARACTER SET utf8mb4
COLLATE=utf8mb4_unicode_ci;
