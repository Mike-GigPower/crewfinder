-- MIGRATION-accounting-access-dashboard.sql
-- Performance moves to Accounting > Dashboard, as a third grantable area
-- (BRIEF-accounting-dashboard-performance.md rev. 2, §2.1; decisions §0 and
-- §0a/P6). Follows MIGRATION-accounting-access.sql, which created the table.
--
-- RUN ON smartst_test FIRST. Verify with section 2. Only then smartst_smartstaff.
--
-- WHAT THIS DOES AND WHY IT IS A MIGRATION AT ALL. `area` is held to a known
-- list by a CHECK constraint, not by an ENUM, so adding the third area is a
-- constraint swap. Nothing else about the table changes: no new column, no
-- index, no data. `area` is VARCHAR(16) and 'dashboard' is nine characters, so
-- the column itself is already wide enough (§0a/P6).
--
-- Server is MariaDB 11.4.13 (recorded in MIGRATION-accounting-access.sql).
-- `ALTER TABLE ... DROP CONSTRAINT <symbol>` is the MariaDB spelling and it
-- applies to a named CHECK; `DROP CHECK` is the MySQL 8 form and is not needed
-- here (§0a/P6). The constraint name is `chk_gaa_area`, from the CREATE TABLE.
--
-- THE TABLE IS InnoDB, which is what makes the CHECK enforced rather than
-- decorative -- the same reason C0 chose InnoDB against the house MyISAM
-- default. A CHECK on a MyISAM table would be accepted and ignored, so if
-- section 2b below does NOT fail, something is wrong with the engine and not
-- with this migration.
--
-- TWO STATEMENTS, NOT ONE, and deliberately so: this file's predecessor sets
-- the house rule "run ONE STATEMENT AT A TIME in phpMyAdmin", because a
-- multi-statement batch aborts at the first failure and leaves you unsure how
-- far it got. Between them the table briefly has no area constraint. That is
-- harmless: the only writer is set-accounting-access.php, which validates the
-- area against goat_accounting_area_names() before it ever reaches SQL, and
-- goat_accounting_areas_for() ignores an area it does not know even if one
-- were somehow written.
--
-- ORDER OF DEPLOYMENT (§6). This migration is step 1, BEFORE the PHP lib that
-- returns the third area. Run the other way round and set-accounting-access.php
-- would offer Dashboard and the INSERT would fail on the old constraint.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin.


-- ---------------------------------------------------------------------------
-- 1. Widen chk_gaa_area to the three areas
-- ---------------------------------------------------------------------------
-- The order inside IN() is not meaningful to the database. The order THE GOAT
-- draws the areas in lives in goat_accounting_area_names(); this list only has
-- to contain the same three names.

ALTER TABLE `goat_accounting_access` DROP CONSTRAINT `chk_gaa_area`;

ALTER TABLE `goat_accounting_access` ADD CONSTRAINT `chk_gaa_area`
	CHECK (`area` IN ('invoicing', 'payroll', 'dashboard'));


-- ---------------------------------------------------------------------------
-- 2. VERIFICATION -- smartst_test only
-- ---------------------------------------------------------------------------
-- Schema hardcoded rather than DATABASE(): phpMyAdmin has a known
-- schema-resolution quirk from an information_schema context on this box.
-- Swap to 'smartst_smartstaff' when verifying prod.
--
-- Every fixture below uses user_id = 999999 and granted_by = 999998, neither of
-- which is a real users.id, so 2e's clean-up cannot touch a real grant. Same
-- numbers as the C0 migration's section 2, on purpose.

-- 2a. The new constraint landed, and chk_gaa_revoked was NOT disturbed.
SHOW CREATE TABLE `goat_accounting_access`;
-- EXPECT: CONSTRAINT `chk_gaa_area` CHECK (`area` in ('invoicing','payroll','dashboard')),
--         CONSTRAINT `chk_gaa_revoked` still present and unchanged,
--         ENGINE=InnoDB, CHARSET=utf8mb4, COLLATE=utf8mb4_unicode_ci,
--         KEY `user_area` (`user_id`, `area`).

SELECT CONSTRAINT_NAME, CHECK_CLAUSE
FROM information_schema.CHECK_CONSTRAINTS
WHERE CONSTRAINT_SCHEMA = 'smartst_test'
  AND TABLE_NAME = 'goat_accounting_access';
-- EXPECT: two rows -- chk_gaa_area naming all three areas, and chk_gaa_revoked.

-- 2b. A 'dashboard' grant now inserts. MUST SUCCEED (this is the migration).
INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `expires_on`, `note`)
VALUES (999999, 'dashboard', 999998, NOW(), NULL, 'fixture - dashboard');
-- EXPECT: 1 row inserted.

-- 2c. An unknown area is STILL refused. MUST FAIL.
--     The point of the swap is a wider list, not a dropped constraint: if this
--     one succeeds, step 1's ADD did not run and the table is unprotected.
INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `expires_on`, `note`)
VALUES (999999, 'margin', 999998, NOW(), NULL, 'fixture');
-- EXPECT: error 4025 -- CONSTRAINT `chk_gaa_area` failed.

-- 2d. The two original areas are untouched. MUST SUCCEED (both).
INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `expires_on`, `note`)
VALUES (999999, 'invoicing', 999998, NOW(), '2026-12-12', 'fixture - invoicing');

INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `expires_on`, `note`)
VALUES (999999, 'payroll', 999998, NOW(), NULL, 'fixture - payroll');

SELECT `id`, `area`, `expires_on`, `note` FROM `goat_accounting_access`
WHERE `user_id` = 999999 ORDER BY `area`;
-- EXPECT: three rows -- dashboard, invoicing (until 2026-12-12), payroll.

-- 2e. Clean up. LEAVES NO FIXTURE BEHIND: these are the only three rows that
--     can match, because 999999 is not a real users.id.
DELETE FROM `goat_accounting_access` WHERE `user_id` = 999999;

SELECT COUNT(*) FROM `goat_accounting_access` WHERE `user_id` = 999999;
-- EXPECT: 0.
