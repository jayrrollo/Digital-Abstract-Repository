-- ip_schema_migration.sql
-- Intellectual Property (IP) potential columns on tbl_research.
-- The system adds these automatically the first time the IP Potential
-- page, an upload or an edit runs (includes/ip_classifier.php).
-- Run this manually only if the database user has no ALTER permission.

ALTER TABLE `tbl_research`
  ADD COLUMN `ipRecommendation` VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN `ipResearchType`   VARCHAR(60)  NULL DEFAULT NULL,
  ADD COLUMN `ipDetails`        TEXT         NULL,
  ADD COLUMN `ipAnalyzedAt`     DATETIME     NULL DEFAULT NULL,
  ADD COLUMN `ipFinal`          VARCHAR(255) NULL DEFAULT NULL,
  ADD COLUMN `ipStatus`         VARCHAR(30)  NULL DEFAULT NULL,
  ADD COLUMN `ipRemarks`        VARCHAR(500) NULL DEFAULT NULL,
  ADD COLUMN `ipReviewedBy`     INT UNSIGNED NULL DEFAULT NULL,
  ADD COLUMN `ipReviewedAt`     DATETIME     NULL DEFAULT NULL;
