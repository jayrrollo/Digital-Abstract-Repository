-- Research Adviser Specialization & Recommendation module
-- These tables are created AUTOMATICALLY the first time adviser_management.php,
-- student_advisers.php or student_dashboard.php loads. Run this file manually
-- (phpMyAdmin > offline_kiosk > SQL) only if the automatic creation is blocked
-- by database permissions on your server.
--
-- tbl_advisers              : one row per adviser (a person), detected from
--                             tbl_research.adviserName.
-- tbl_adviseralias          : every normalized spelling of an adviser's name
--                             ("Prof. Jay R T. Rollo", "JayR T. Rollo", ...)
--                             mapped to one adviserID. Research records are
--                             linked to advisers through these keys, so
--                             merging two advisers re-links their research.
-- tbl_adviserspecialization : specializations declared/verified by the
--                             Research Head or Research Coordinator. Values
--                             are the category names from categorizer.php.
--
-- No foreign keys, for the same reason given in sdg_schema_migration.sql;
-- the application keeps these tables consistent itself.

CREATE TABLE IF NOT EXISTS `offline_kiosk`.`tbl_advisers` (
  `adviserID`        INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `adviserName`      VARCHAR(150) NOT NULL,
  `departmentID`     INT UNSIGNED NULL,
  `adviserStatus`    ENUM('Active','Inactive') NOT NULL DEFAULT 'Active',
  `adviserCreatedAt` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  `adviserUpdatedAt` TIMESTAMP NULL DEFAULT NULL ON UPDATE CURRENT_TIMESTAMP,
  PRIMARY KEY (`adviserID`),
  KEY `idx_adviser_department` (`departmentID`),
  KEY `idx_adviser_status` (`adviserStatus`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `offline_kiosk`.`tbl_adviseralias` (
  `aliasKey`  VARCHAR(190) NOT NULL,
  `adviserID` INT UNSIGNED NOT NULL,
  PRIMARY KEY (`aliasKey`),
  KEY `idx_alias_adviser` (`adviserID`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `offline_kiosk`.`tbl_adviserspecialization` (
  `adviserSpecID` INT UNSIGNED NOT NULL AUTO_INCREMENT,
  `adviserID`     INT UNSIGNED NOT NULL,
  `category`      VARCHAR(100) NOT NULL,
  `verifiedBy`    INT UNSIGNED NULL,
  `createdAt`     DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  PRIMARY KEY (`adviserSpecID`),
  UNIQUE KEY `uq_adviser_category` (`adviserID`, `category`),
  KEY `idx_spec_category` (`category`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
