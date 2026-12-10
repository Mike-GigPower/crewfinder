-- MIGRATION-paid-elsewhere.sql
-- Payroll: a configurable list of crew paid by another company
-- (BRIEF-accounting-paid-elsewhere.md §3, decisions D1, D7, D8).
--
-- RUN ON smartst_test FIRST. Verify with section 2. Only then smartst_smartstaff.
--
-- WHY: Jesse (users.id 7337) is a Pro Stage employee booked as a crew boss on
-- Gig Power calls. He is invoiced to the customer, but Pro Stage pays him, not
-- Gig Power. SmartStaff still puts him in the pay run. This table lets THE GOAT
-- say so on the Payroll screens. It changes NOTHING in `accounting`, the wages
-- file, invoices or SmartStaff's own pages, none of which read it.
--
-- Pattern: MIGRATION-accounting-access.sql. InnoDB + utf8mb4_unicode_ci
-- DELIBERATELY, against the MyISAM / latin1 house default, for the same reason
-- as there: InnoDB is what makes the CHECK constraints enforced rather than
-- decorative. A new InnoDB table takes no lock on anything that exists.
--
-- There is NO foreign key to `users`. `users` is MyISAM and cross-engine
-- foreign keys do not exist. set-paid-elsewhere.php checks the id is a real
-- user before it inserts.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin. A multi-statement batch aborts at
-- the first failure and leaves you unsure how far it got.


-- ---------------------------------------------------------------------------
-- 1. goat_paid_elsewhere -- one row per person paid by another company
-- ---------------------------------------------------------------------------
-- `user_id` is the crew member's users.id. NEVER an EIN (D7): EINs are not
-- unique and are not the key anything else uses.
--
-- `paid_by` is the company's name as a person reads it, e.g. 'Pro Stage'.
-- chk_gpe_paid_by refuses a blank one: an entry that does not say who pays is
-- no use on the pay run.
--
-- PER PERSON, NO DATES (D1, Mike 10 Dec). An entry applies to every pay run the
-- person appears in while it is active.
--
-- `added_at` / `removed_at` are MELBOURNE LOCAL, like goat_accounting_access
-- (D8). global.php sets Australia/Melbourne, so date() is already local.
--
-- SOFT REMOVAL (D1): `removed_by` / `removed_at` are set and the row STAYS, so
-- the history is readable without the audit log. chk_gpe_removed keeps the pair
-- honest -- both set or both NULL. (`IS NULL` yields TRUE or FALSE and never
-- NULL, so that comparison really does enforce.)
--
-- ACTIVE ENTRY: removed_at IS NULL. At most one active entry per user_id,
-- enforced by set-paid-elsewhere.php inside a transaction.
--
-- user_active is (user_id, removed_at): the one hot lookup is "the active entry
-- for this person". The table is a handful of rows.

CREATE TABLE IF NOT EXISTS `goat_paid_elsewhere` (
	`id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`user_id`     INT UNSIGNED NOT NULL,              -- users.id of the crew member. Never an EIN.
	`paid_by`     VARCHAR(40)  NOT NULL,              -- e.g. 'Pro Stage'
	`note`        VARCHAR(200) NULL,
	`added_by`    INT UNSIGNED NOT NULL,              -- users.id of the person adding, from the SESSION
	`added_at`    DATETIME     NOT NULL,              -- Melbourne local, like goat_accounting_access
	`removed_by`  INT UNSIGNED NULL,
	`removed_at`  DATETIME     NULL,                  -- Melbourne local
	PRIMARY KEY (`id`),
	KEY `user_active` (`user_id`, `removed_at`),
	CONSTRAINT `chk_gpe_removed` CHECK ((`removed_by` IS NULL) = (`removed_at` IS NULL)),
	CONSTRAINT `chk_gpe_paid_by` CHECK (CHAR_LENGTH(TRIM(`paid_by`)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- 2. VERIFICATION -- smartst_test only
-- ---------------------------------------------------------------------------
-- Schema hardcoded rather than DATABASE(): phpMyAdmin has a known
-- schema-resolution quirk from an information_schema context on this box.
-- Swap to 'smartst_smartstaff' when verifying prod.
--
-- Every fixture below uses user_id = 999999 and added_by = 999998, neither of
-- which is a real users.id, so 2e's clean-up cannot touch a real entry.

-- 2a. Engine, collation, both CHECKs and the key actually landed.
SHOW CREATE TABLE `goat_paid_elsewhere`;
-- EXPECT: ENGINE=InnoDB, CHARSET=utf8mb4, COLLATE=utf8mb4_unicode_ci,
--         CONSTRAINT `chk_gpe_removed`, CONSTRAINT `chk_gpe_paid_by`,
--         KEY `user_active` (`user_id`, `removed_at`).

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'smartst_test'
  AND TABLE_NAME = 'goat_paid_elsewhere';
-- EXPECT: one row, InnoDB, utf8mb4_unicode_ci.

-- 2b. A half-removed row is refused, both ways round. MUST FAIL (twice).
INSERT INTO `goat_paid_elsewhere`
  (`user_id`, `paid_by`, `added_by`, `added_at`, `removed_by`, `removed_at`)
VALUES (999999, 'Pro Stage', 999998, NOW(), 999998, NULL);
-- EXPECT: error 4025 -- CONSTRAINT `chk_gpe_removed` failed.

INSERT INTO `goat_paid_elsewhere`
  (`user_id`, `paid_by`, `added_by`, `added_at`, `removed_by`, `removed_at`)
VALUES (999999, 'Pro Stage', 999998, NOW(), NULL, NOW());
-- EXPECT: error 4025 -- CONSTRAINT `chk_gpe_removed` failed.

-- 2c. A blank paid_by is refused, empty and all-spaces. MUST FAIL (twice).
INSERT INTO `goat_paid_elsewhere`
  (`user_id`, `paid_by`, `added_by`, `added_at`)
VALUES (999999, '', 999998, NOW());
-- EXPECT: error 4025 -- CONSTRAINT `chk_gpe_paid_by` failed.

INSERT INTO `goat_paid_elsewhere`
  (`user_id`, `paid_by`, `added_by`, `added_at`)
VALUES (999999, '   ', 999998, NOW());
-- EXPECT: error 4025 -- CONSTRAINT `chk_gpe_paid_by` failed.

-- 2d. A coherent row inserts, with a note carrying the characters that broke
--     latin1 elsewhere, and a soft removal leaves it readable.
INSERT INTO `goat_paid_elsewhere`
  (`user_id`, `paid_by`, `note`, `added_by`, `added_at`)
VALUES (999999, 'Pro Stage', 'O''Brien — “crew boss” 🥜', 999998, NOW());

SELECT `id`, `user_id`, `paid_by`, `note` FROM `goat_paid_elsewhere`
WHERE `user_id` = 999999 AND `removed_at` IS NULL;
-- EXPECT: one row, the note's apostrophe, em dash, curly quotes and peanut intact.

UPDATE `goat_paid_elsewhere`
SET `removed_by` = 999998, `removed_at` = NOW()
WHERE `user_id` = 999999 AND `removed_at` IS NULL;

SELECT COUNT(*) FROM `goat_paid_elsewhere`
WHERE `user_id` = 999999 AND `removed_at` IS NULL;
-- EXPECT: 0 -- no active entry left.

SELECT COUNT(*) FROM `goat_paid_elsewhere`
WHERE `user_id` = 999999 AND `removed_at` IS NOT NULL;
-- EXPECT: 1 -- the removed row is still there.

-- 2e. Clean up. In the SQL tab, wrapped so a mistyped WHERE can be rolled back.
START TRANSACTION;
DELETE FROM `goat_paid_elsewhere` WHERE `user_id` = 999999;
SELECT COUNT(*) FROM `goat_paid_elsewhere`;
-- EXPECT: 0 on a fresh table. If it is not what you expect: ROLLBACK;
COMMIT;
