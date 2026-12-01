-- SDG (UN Sustainable Development Goals) tagging schema migration
-- Run this once against your offline_kiosk database before using the SDG
-- classification feature. Requires nlp_schema_migration.sql to already be
-- applied (this reuses tbl_research.abstractText as its source text).
--
-- tbl_researchSDG : one row per (research, matched SDG). A single
--                   abstract can legitimately match more than one SDG
--                   (unlike autoCategory, which is a single best-fit
--                   value), so this is a join table, not a column.
-- sdgNumber        : 1-17, per the official UN SDG numbering.
-- sdgName           : cached display name, so pages don't need PHP's
--                      sdg_goal_info() loaded just to render a label.
-- matchScore        : the keyword-match score at classification time, for
--                      transparency/debugging (not shown to end users).
--
-- No foreign key to tbl_research here (deliberately) — tbl_research's
-- researchID column type didn't match a plain INT FK target on this
-- install (MySQL error 3780), and a FK isn't actually needed for the
-- feature to work: the app always writes/deletes these rows itself,
-- keyed off researchID, the same way the rest of this project's tables
-- (tbl_researchTag, tbl_researchAuthor, etc.) already do without one.
-- The UNIQUE KEY + index below are what the feature actually relies on.

CREATE TABLE IF NOT EXISTS `offline_kiosk`.`tbl_researchSDG` (
  `researchSDGID` INT AUTO_INCREMENT PRIMARY KEY,
  `researchID`    INT NOT NULL,
  `sdgNumber`     TINYINT UNSIGNED NOT NULL,
  `sdgName`       VARCHAR(100) NOT NULL,
  `matchScore`    DECIMAL(6,2) NOT NULL DEFAULT 0,
  `createdAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  UNIQUE KEY `uq_research_sdg` (`researchID`, `sdgNumber`),
  KEY `idx_sdgNumber` (`sdgNumber`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
