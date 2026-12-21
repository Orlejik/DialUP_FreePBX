-- Dial Up - Per-Queue FTP Sources V01
-- STAGED SCHEMA: NOT APPLIED TO PRODUCTION
-- FTP URLs are stored encrypted, never as plaintext.

CREATE TABLE IF NOT EXISTS dialup_queue_sources (
    queue_id INT UNSIGNED NOT NULL,
    enabled TINYINT(1) NOT NULL DEFAULT 0,
    uri_ciphertext TEXT NOT NULL,
    uri_display VARCHAR(255) NOT NULL,
    update_period_seconds INT UNSIGNED NOT NULL DEFAULT 360,
    delete_after_import TINYINT(1) NOT NULL DEFAULT 0,
    last_checked_at DATETIME DEFAULT NULL,
    last_imported_at DATETIME DEFAULT NULL,
    last_deleted_at DATETIME DEFAULT NULL,
    last_error_code VARCHAR(64) DEFAULT NULL,
    updated_by VARCHAR(128) DEFAULT NULL,
    updated_at DATETIME NOT NULL,
    PRIMARY KEY (queue_id),
    KEY idx_source_enabled (enabled)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS dialup_queue_source_events (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    queue_id INT UNSIGNED NOT NULL,
    source_key VARCHAR(190) DEFAULT NULL,
    action VARCHAR(32) NOT NULL,
    result VARCHAR(32) NOT NULL,
    error_code VARCHAR(64) DEFAULT NULL,
    created_at DATETIME NOT NULL,
    PRIMARY KEY (id),
    KEY idx_queue_time (queue_id, created_at),
    KEY idx_source_key (source_key)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
