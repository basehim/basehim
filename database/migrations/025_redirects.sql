-- ============================================================================
-- 025 — Redirect rules (1.4.0)
--
-- Rules people, imports and apps manage: Settings → Redirects, the REST API,
-- MCP and $this->api()->redirects(). Exact rules are found by one indexed
-- lookup on source_hash (sha1 of match_type + the normalized source); prefix
-- and regex rules are few and read from a cached list. Old addresses that
-- core records itself are in {url_history} (026), not here.
-- ============================================================================

CREATE TABLE IF NOT EXISTS {redirects} (
    `id`          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `source`      VARCHAR(2048) NOT NULL,
    `source_hash` CHAR(40) NOT NULL,
    `match_type`  ENUM('exact','prefix','regex') NOT NULL DEFAULT 'exact',
    `query_mode`  ENUM('ignore','exact','pass') NOT NULL DEFAULT 'pass',
    `target`      VARCHAR(2048) NULL,
    `status`      SMALLINT UNSIGNED NOT NULL DEFAULT 301,
    `source_kind` ENUM('manual','slug','structure','term','type','import','app') NOT NULL DEFAULT 'manual',
    `owner`       VARCHAR(80) NULL,
    `enabled`     TINYINT(1) NOT NULL DEFAULT 1,
    `forced`      TINYINT(1) NOT NULL DEFAULT 0,
    `note`        VARCHAR(255) NOT NULL DEFAULT '',
    `hits`        INT UNSIGNED NOT NULL DEFAULT 0,
    `last_hit_at` DATETIME NULL,
    `created_by`  BIGINT UNSIGNED NULL,
    `created_at`  DATETIME NOT NULL,
    `updated_at`  DATETIME NOT NULL,
    `expires_at`  DATETIME NULL,
    UNIQUE KEY `uq_source_hash` (`source_hash`),
    KEY `idx_enabled_match` (`enabled`, `match_type`),
    KEY `idx_owner` (`owner`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
