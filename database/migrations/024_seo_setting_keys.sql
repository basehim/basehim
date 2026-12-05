-- ============================================================================
-- Basehim Migration 024 — SEO settings under the keys that are read (1.3.1)
--
-- The installer seeded two SEO settings under names nothing reads:
--
--   seo.meta_title_separator = '|'   the SEO screen saves, and SeoHeadService
--                                    reads, seo.title_separator (default '–')
--   seo.enable_sitemap       = '1'   the SEO screen and /sitemap.xml use
--                                    seo.generate_sitemap
--
-- So every site's titles have always used '–' while the settings API and MCP
-- get_settings reported '|', and an integration could read or set only the
-- dead key.
--
-- A separator someone changed through the API (anything but the seeded '|')
-- is carried over, but only where the real key was never saved: a value chosen
-- on the SEO screen always wins. An untouched '|' is NOT carried over, because
-- titles have never shown it; copying it would change every title on the site.
--
-- Idempotent: INSERT IGNORE never overwrites a saved value, and the dead keys
-- are deleted only after their values have been carried over.
-- ============================================================================

INSERT IGNORE INTO {settings} (`setting_group`, `setting_key`, `setting_value`, `is_json`, `autoload`)
SELECT 'seo', 'title_separator', TRIM(`setting_value`), 0, 1
  FROM {settings}
 WHERE `setting_group` = 'seo' AND `setting_key` = 'meta_title_separator'
   AND TRIM(COALESCE(`setting_value`, '')) NOT IN ('', '|');

INSERT IGNORE INTO {settings} (`setting_group`, `setting_key`, `setting_value`, `is_json`, `autoload`)
SELECT 'seo', 'generate_sitemap', `setting_value`, 0, 1
  FROM {settings}
 WHERE `setting_group` = 'seo' AND `setting_key` = 'enable_sitemap';

DELETE FROM {settings}
 WHERE `setting_group` = 'seo' AND `setting_key` IN ('meta_title_separator', 'enable_sitemap');
