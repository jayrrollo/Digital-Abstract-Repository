-- Data Privacy Act of 2012 (RA 10173) — proof-of-consent columns on tbl_users.
-- These columns are added AUTOMATICALLY by db_connect.php on the next page load.
-- Run this file manually (phpMyAdmin > offline_kiosk > SQL) only if the automatic
-- ALTER TABLE is blocked by database permissions on your server.
--
-- privacyConsentAt      : date/time the user (or the Research Head on their behalf) consented
-- privacyConsentVersion : version of the Privacy Notice consented to (includes/privacy.php)
-- privacyConsentIP      : IP address the consent was given from
-- privacyConsentMethod  : 'Self sign-up' or 'Attested by Research Head'
--
-- Existing accounts keep NULL in these columns (no consent on record yet).

ALTER TABLE `offline_kiosk`.`tbl_users`
  ADD COLUMN `privacyConsentAt`      DATETIME    NULL,
  ADD COLUMN `privacyConsentVersion` VARCHAR(20) NULL,
  ADD COLUMN `privacyConsentIP`      VARCHAR(45) NULL,
  ADD COLUMN `privacyConsentMethod`  VARCHAR(40) NULL;
