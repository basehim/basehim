-- ============================================================================
-- 026 — Old addresses (1.4.0)
--
-- Filled by core whenever a published item's address changes (slug, type,
-- term slug, an app's prefix) or an import brings the old site's address.
-- A row stores the object, not the new path: the current address is worked
-- out when the old one is requested, so an item renamed three times still
-- reaches its latest address in one hop and no chain can form.
-- ============================================================================

CREATE TABLE IF NOT EXISTS {url_history} (
    `id`          BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    `path_hash`   CHAR(40) NOT NULL,
    `path`        VARCHAR(2048) NOT NULL,
    `object_type` VARCHAR(20) NOT NULL,
    `object_id`   BIGINT UNSIGNED NOT NULL,
    `reason`      ENUM('slug','parent','category','structure','prefix','type','import','trash') NOT NULL DEFAULT 'slug',
    `hits`        INT UNSIGNED NOT NULL DEFAULT 0,
    `last_hit_at` DATETIME NULL,
    `created_at`  DATETIME NOT NULL,
    UNIQUE KEY `uq_path_hash` (`path_hash`),
    KEY `idx_object` (`object_type`, `object_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
