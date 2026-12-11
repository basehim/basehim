-- ============================================================================
-- 028 — terms.published_count (1.4.0, BH-5)
--
-- terms.count counts every item a term is attached to: drafts, scheduled,
-- private and trashed ones too. That is right for the admin ("is this tag
-- used at all?") and wrong for visitors, so themes, widgets and the APIs
-- showed numbers bigger than the archive behind them. published_count is
-- what a visitor can open: published, not in the trash. PostRepository
-- keeps both up to date; this fills the new one once. Safe to repeat.
-- ============================================================================

SET @has_col = (
    SELECT COUNT(*) FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = '{@terms}' AND COLUMN_NAME = 'published_count'
);
SET @sql = IF(@has_col = 0,
    'ALTER TABLE {terms} ADD COLUMN `published_count` INT UNSIGNED NOT NULL DEFAULT 0 AFTER `count`',
    'DO 0');
PREPARE stmt FROM @sql;
EXECUTE stmt;
DEALLOCATE PREPARE stmt;

UPDATE {terms} t
   SET t.published_count = (
       SELECT COUNT(*) FROM {post_term} pt JOIN {posts} p ON p.id = pt.post_id
        WHERE pt.term_id = t.id AND p.status = 'published' AND p.deleted_at IS NULL
   );
