-- NLP features schema migration
-- Run this once against your offline_kiosk database before using any of
-- the new features (categorization, similarity check, related studies,
-- trend visualization, upgraded search).
--
-- abstractText  : plain text extracted once from each abstract PDF, cached
--                 here so every feature below can reuse it without
--                 re-parsing the PDF file on every request.
-- autoCategory  : the subject category auto-assigned by the keyword-based
--                 categorizer (e.g. "Networking", "Mobile Development").
-- indexedAt     : when this record was last processed by the indexer, so
--                 the reindex tool can skip records that are already
--                 up to date and only process what's missing or stale.

ALTER TABLE `offline_kiosk`.`tbl_research`
  ADD COLUMN `abstractText` MEDIUMTEXT NULL AFTER `manuscriptPDF`,
  ADD COLUMN `autoCategory` VARCHAR(100) NULL AFTER `abstractText`,
  ADD COLUMN `indexedAt` DATETIME NULL AFTER `autoCategory`;

-- Speeds up "research in category X" and trend-by-category queries.
ALTER TABLE `offline_kiosk`.`tbl_research`
  ADD INDEX `idx_autoCategory` (`autoCategory`);

-- FULLTEXT index on the cached abstract text, so the upgraded search can
-- match against full abstract content, not just the title.
ALTER TABLE `offline_kiosk`.`tbl_research`
  ADD FULLTEXT INDEX `ft_abstractText` (`abstractText`);
