-- ============================================================================
-- 029 — media by the post they were uploaded from (1.4.5)
--
-- {media}.post_id has been in the schema since 1.0 and was never written.
-- From 1.4.5 an upload from the post editor records its post there, and the
-- media picker can show "Uploaded to this post". This index serves that
-- filter. Nothing else changes. Safe to repeat.
-- ============================================================================

SET @has_idx = (
    SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{@media}' AND INDEX_NAME = 'idx_post'
);
SET @sql = IF(@has_idx = 0,
    'ALTER TABLE {media} ADD KEY `idx_post` (`post_id`, `created_at`)',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;
