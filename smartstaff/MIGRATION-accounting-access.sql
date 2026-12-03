-- MIGRATION-accounting-access.sql
-- Accounting Slice C0 (§3 of BRIEF-accounting-slice-c0.md, rev. 2; design
-- DESIGN-accounting-payroll-v0_2.md §4.5, decisions D3, D7, D13, D14).
--
-- RUN ON smartst_test FIRST. Verify with section 2. Only then smartst_smartstaff.
--
-- Server is MariaDB 11.4.13. InnoDB + utf8mb4_unicode_ci DELIBERATELY, against
-- the MyISAM / latin1_swedish_ci house default -- the same choice and the same
-- collation as MIGRATION-crew-record-notes.sql and MIGRATION-crew-dietary.sql.
-- InnoDB is what makes the CHECK constraints below enforced rather than
-- decorative, AND what gives set-accounting-access.php a real transaction for
-- the replace in C0-4 (revoke the active grant, insert the new one, commit).
--
-- There is NO foreign key to `users`. `users` is MyISAM and cross-engine
-- foreign keys do not exist. Referential integrity to `users` is the
-- application's job, as it already is everywhere else in this schema.
--
-- WHY `goat_accounting_access` AND NOT `accounting_access` (S7): SmartStaff
-- already owns a table called `accounting`, and `accounting_access` would read
-- as part of it. This table is THE GOAT's alone -- SmartStaff's own pages never
-- consult it -- and the design names it `goat_accounting_access`.
--
-- WHAT THIS TABLE IS NOT: it is not the owner list. Owners (every area, and the
-- only people who may grant) live in $GOAT_ACCOUNTING_OWNERS in
-- accounting-access-lib.php, in code, on purpose (C0-1). This table holds only
-- the grants owners make to other admin accounts.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin. A multi-statement batch aborts at
-- the first failure and leaves you unsure how far it got.


-- ---------------------------------------------------------------------------
-- 1. goat_accounting_access -- one row per grant, per area
-- ---------------------------------------------------------------------------
-- `user_id` is a SmartStaff users.id of an ADMIN account. NEVER an EIN: admin
-- accounts return ein "0", and the id that counts is the account the operator
-- SIGNS IN WITH. users.id is signed int(11); INT UNSIGNED matches
-- crew_record_notes and the emergency tables.
--
-- `area` is 'invoicing' or 'payroll', enforced by chk_gaa_area. A grant is PER
-- AREA (D13): Payroll for the bookkeeper does not hand them Invoicing.
--
-- `granted_at` / `revoked_at` are MELBOURNE LOCAL, like crew_record_notes
-- (S8). global.php sets Australia/Melbourne as the default timezone, so every
-- other DATETIME in this schema is already local; one UTC column in the middle
-- of them is how somebody misreads a row by eleven hours.
--
-- `expires_on` is a MELBOURNE CALENDAR DAY AND IT IS INCLUSIVE (C0-2). "Until
-- 12 Dec" means access works for all of 12 Dec and stops at midnight. NULL
-- means no end date, which is allowed (Q3) and shown in amber in THE GOAT.
-- A DATE and not a DATETIME because Joe thinks in days ("while I'm away").
--
-- SOFT REMOVAL (C0-3): `revoked_by` / `revoked_at` are set and the row STAYS,
-- so "who had access when" is readable without the audit log. chk_gaa_revoked
-- keeps the pair honest -- both set or both NULL, never one of them. (`IS NULL`
-- yields TRUE or FALSE and never NULL, so that comparison really does enforce;
-- a CHECK that evaluated to NULL would pass.)
--
-- Changing an end date is a removal plus a new grant (C0-3), and granting an
-- area somebody already has replaces the active row the same way (C0-4), both
-- in ONE transaction. So there is AT MOST ONE ACTIVE ROW per (user_id, area)
-- and "who has access" is one line per person per area.
--
-- THE ACTIVE-GRANT TEST, used everywhere, is
--   revoked_at IS NULL AND (expires_on IS NULL OR expires_on >= :today)
-- where :today is today's Melbourne date COMPUTED IN PHP
-- (goat_accounting_today(), DateTime with Australia/Melbourne, 'Y-m-d') and
-- bound as a string. NEVER CURDATE(): that is the database server's idea of
-- today, which is the one thing this slice must not depend on.
--
-- user_area is (user_id, area) -- the one hot lookup is "the active grants for
-- this one person", which is an equality on both columns. The table is tens of
-- rows, so nothing else needs an index.

CREATE TABLE IF NOT EXISTS `goat_accounting_access` (
	`id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`user_id`     INT UNSIGNED NOT NULL,              -- users.id of an ADMIN account. Never an EIN.
	`area`        VARCHAR(16)  NOT NULL,
	`granted_by`  INT UNSIGNED NOT NULL,              -- users.id of the owner, from the SESSION
	`granted_at`  DATETIME     NOT NULL,              -- Melbourne local, like crew_record_notes
	`expires_on`  DATE         NULL,                  -- Melbourne calendar day, inclusive; NULL = no end
	`revoked_by`  INT UNSIGNED NULL,
	`revoked_at`  DATETIME     NULL,                  -- Melbourne local, like crew_record_notes
	`note`        VARCHAR(200) NULL,                  -- optional, e.g. "Joe away 8-12 Dec"
	PRIMARY KEY (`id`),
	KEY `user_area` (`user_id`, `area`),
	CONSTRAINT `chk_gaa_area`    CHECK (`area` IN ('invoicing', 'payroll')),
	CONSTRAINT `chk_gaa_revoked` CHECK ((`revoked_by` IS NULL) = (`revoked_at` IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- 2. VERIFICATION -- smartst_test only
-- ---------------------------------------------------------------------------
-- Schema hardcoded rather than DATABASE(): phpMyAdmin has a known
-- schema-resolution quirk from an information_schema context on this box.
-- Swap to 'smartst_smartstaff' when verifying prod.
--
-- Every fixture below uses user_id = 999999 and granted_by = 999998, neither of
-- which is a real users.id, so 2g's clean-up cannot touch a real grant.

-- 2a. Engine, collation, both CHECKs and the key actually landed.
SHOW CREATE TABLE `goat_accounting_access`;
-- EXPECT: ENGINE=InnoDB, CHARSET=utf8mb4, COLLATE=utf8mb4_unicode_ci,
--         CONSTRAINT `chk_gaa_area`, CONSTRAINT `chk_gaa_revoked`,
--         KEY `user_area` (`user_id`, `area`).

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'smartst_test'
  AND TABLE_NAME = 'goat_accounting_access';
-- EXPECT: one row, InnoDB, utf8mb4_unicode_ci.

-- 2b. An unknown area is refused. MUST FAIL.
INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `expires_on`, `note`)
VALUES (999999, 'margin', 999998, NOW(), NULL, 'fixture');
-- EXPECT: error 4025 -- CONSTRAINT `chk_gaa_area` failed.

-- 2c. A half-revoked row is refused, both ways round. MUST FAIL (twice).
INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `revoked_by`, `revoked_at`)
VALUES (999999, 'payroll', 999998, NOW(), 999998, NULL);
-- EXPECT: error 4025 -- CONSTRAINT `chk_gaa_revoked` failed.

INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `revoked_by`, `revoked_at`)
VALUES (999999, 'payroll', 999998, NOW(), NULL, NOW());
-- EXPECT: error 4025 -- CONSTRAINT `chk_gaa_revoked` failed.

-- 2d. Coherent rows insert fine: both areas, with and without an end date, and
--     a note carrying the characters that broke latin1 elsewhere.
INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `expires_on`, `note`)
VALUES (999999, 'payroll', 999998, NOW(), '2026-12-12', 'O''Brien away 8-12 Dec — “cover” 🥜');

INSERT INTO `goat_accounting_access`
  (`user_id`, `area`, `granted_by`, `granted_at`, `expires_on`, `note`)
VALUES (999999, 'invoicing', 999998, NOW(), NULL, NULL);

SELECT `id`, `user_id`, `area`, `expires_on`, `note` FROM `goat_accounting_access`
WHERE `user_id` = 999999;
-- EXPECT: two rows -- payroll until 2026-12-12 with the note's apostrophe,
--         em dash, curly quotes and peanut intact; invoicing with a NULL
--         expires_on and a NULL note.

-- 2e. The active-grant test, with :today bound as PHP would bind it. The
--     expired case is what the 60-second cache and the PHP gate both turn on.
SELECT `id`, `area`, `expires_on` FROM `goat_accounting_access`
WHERE `user_id` = 999999
  AND `revoked_at` IS NULL
  AND (`expires_on` IS NULL OR `expires_on` >= '2026-12-03');
-- EXPECT: both rows (12 Dec is still to come, and NULL never expires).

SELECT `id`, `area`, `expires_on` FROM `goat_accounting_access`
WHERE `user_id` = 999999
  AND `revoked_at` IS NULL
  AND (`expires_on` IS NULL OR `expires_on` >= '2026-12-13');
-- EXPECT: the invoicing row ONLY. 12 Dec is inclusive, so the payroll grant
--         is live all of 12 Dec and gone on 13 Dec (C0-2).

-- 2f. A soft removal takes the row out of the active set and leaves it readable.
UPDATE `goat_accounting_access`
SET `revoked_by` = 999998, `revoked_at` = NOW()
WHERE `user_id` = 999999 AND `area` = 'invoicing';

SELECT `id`, `area`, `revoked_by`, `revoked_at` FROM `goat_accounting_access`
WHERE `user_id` = 999999 AND `revoked_at` IS NOT NULL;
-- EXPECT: the invoicing row, with both revoked_by and revoked_at set.

SELECT COUNT(*) FROM `goat_accounting_access`
WHERE `user_id` = 999999
  AND `revoked_at` IS NULL
  AND (`expires_on` IS NULL OR `expires_on` >= '2026-12-03');
-- EXPECT: 1 -- the payroll grant only.

-- 2g. Clean up. In the SQL tab, wrapped so a mistyped WHERE can be rolled back.
START TRANSACTION;
DELETE FROM `goat_accounting_access` WHERE `user_id` = 999999;
SELECT COUNT(*) FROM `goat_accounting_access`;
-- EXPECT: 0 on a fresh table. If it is not what you expect: ROLLBACK;
COMMIT;
