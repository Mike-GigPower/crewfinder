-- MIGRATION-crew-transport-v2.sql
-- §F1 of BRIEF-crew-transport-addendum-3.md (1 December 2026).
--
-- SUPERSEDES MIGRATION-crew-transport.sql. That file created the four-mode
-- `crew_transport` (car / pt / lift / other, plus a note). Addendum 3 withdraws
-- the whole vocabulary: the field is now ONE Yes/No question --
--
--   "For transport to events outside the metropolitan area, do you own or have
--    access to a vehicle you can use?"
--
-- -- so the table is DROPPED AND RECREATED rather than migrated (§F1: "The
-- table holds only test rows on test, and one test row (EIN 5925) on prod.
-- Drop and recreate it; don't migrate.").
--
-- ===========================================================================
-- RUN ON smartst_test FIRST. Only then smartst_smartstaff.
--
-- ON PROD, RUN SECTION 0 BEFORE SECTION 1 AND READ THE ANSWER.
--
--   Expect EXACTLY 1 row -- the EIN 5925 test row (users.id 9734).
--
--   IF THE COUNT IS ANYTHING OTHER THAN 1, **STOP**. Do not run section 1.
--   More than one row means crew have answered the live v1 form between the
--   §F0 hide and now, and those answers have to be MAPPED to has_vehicle
--   (§E2: car -> 1, pt / lift -> 0, other -> no row) rather than dropped. Zero
--   rows means you are not on the database you think you are -- check it
--   before creating anything.
-- ===========================================================================
--
-- Server is MariaDB 11.4.13. InnoDB + utf8mb4_unicode_ci DELIBERATELY, against
-- the MyISAM / latin1_swedish_ci house default -- as in
-- MIGRATION-crew-dietary.sql and MIGRATION-crew-record-notes.sql. InnoDB is
-- what makes the CHECK constraints below enforced rather than decorative.
--
-- THIS BOX IS NOT IN STRICT MODE. Proved on smartst_test, 1 Dec 2026, on the
-- v1 table: an insert of mode = 'bicycle' was ACCEPTED with warning 1265 and
-- stored the ENUM's '' sentinel. It did not error and it did not roll back.
--
-- THE SAME FINDING, RESTATED FOR A TINYINT: a value like 'yes' in a TINYINT(1)
-- column does not error here -- it is coerced to 0 with a warning nobody
-- reads, which would silently record "no vehicle" for somebody who said yes.
-- TWO CONSEQUENCES, and both are handled:
--
--   1. chk_ct_vehicle CHECK (has_vehicle IN (0,1)) is on the table. A CHECK is
--      enforced whatever the sql_mode is. It stops 2 and -1; it does NOT stop
--      'yes', because 'yes' has already become 0 by the time the constraint
--      sees it, and 0 is a legal value.
--
--   2. SO THE PHP MUST VALIDATE THE TYPE, and does: transport-set.php accepts
--      has_vehicle only as a JSON BOOLEAN (is_bool() on the decoded body) and
--      answers 400 "has_vehicle must be true or false" for a string, a number,
--      null or a missing key. THE DATABASE CANNOT COVER THIS ONE -- it must
--      keep being covered there.
--
-- There is NO foreign key to `users`. `users` is MyISAM and cross-engine
-- foreign keys do not exist. Referential integrity to `users` is the
-- application's job -- goat_transport_is_crew() in transport-lib.php.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin. A multi-statement batch aborts at
-- the first failure and leaves you unsure how far it got.


-- ---------------------------------------------------------------------------
-- 0. THE GATE -- run this FIRST, on whichever box you are about to migrate
-- ---------------------------------------------------------------------------
-- On PROD this is the step that decides whether section 1 may run at all.
-- On TEST it is informational: test holds only fixtures, so any count is fine.

SELECT COUNT(*) AS rows_now FROM crew_transport;
-- PROD EXPECT: exactly 1.
-- ANYTHING ELSE -> STOP, and read the header note above before going on.

SELECT user_id, mode, note, confirmed_at, updated_at, updated_source
FROM crew_transport;
-- PROD EXPECT: the single row user_id = 9734 (EIN 5925), the 1 Dec prod test.
-- Write down what it says before dropping it, so the one answer that existed
-- can be re-entered through the v2 Crew Hub form afterwards if it mattered.


-- ---------------------------------------------------------------------------
-- 1. crew_transport v2 -- one Yes/No answer per crew member
-- ---------------------------------------------------------------------------
-- ONE answer per crew member, so user_id is the PRIMARY KEY and there is no
-- history table.
--
-- NO ROW MEANS NOT ANSWERED. There is no third has_vehicle value and no
-- 'not_answered' sentinel -- absence carries the whole meaning, and every
-- endpoint treats a missing row exactly as that state. This is also what makes
-- "crew who haven't answered are left out of Has a vehicle" (§F5) fall out of
-- the data rather than needing a rule.
--
-- `user_id` is a SmartStaff users.id. NEVER an EIN. users.id is signed
-- int(11); INT UNSIGNED matches crew_dietary and the emergency tables.
--
-- `has_vehicle` 1 = Yes, 0 = No, and nothing else. The labels live in ONE
-- place, transport-lib.php (§F2), and are copied to Crew Hub lib/transport.ts,
-- THE GOAT TRANSPORT_LABELS (app.py + index.html) and the Apply form.
--
-- THERE IS NO `note` COLUMN. §E4: "No note. Just Yes or No." The v1 table had
-- one, required for mode 'other'; the question no longer has an answer that
-- needs explaining, and dropping the column is what stops a free-text field
-- reappearing by accident at one of the four surfaces.
--
-- `confirmed_at` NULL = not yet confirmed BY THE CREW MEMBER. Set when the crew
-- member themself saves on Crew Hub, or presses "Yes, that's right" on a row
-- the office, the backfill or their application filled in. An office edit KEEPS
-- the existing value -- an operator typing it is not the crew member
-- confirming it.
--
-- `updated_by` is a users.id, and 0 where there is no session to attribute:
-- the §F3 group backfill and the §F3 application backfill both write 0.
--
-- `updated_source`: crewhub = the crew member on Crew Hub, goat = the Gig Power
-- office in THE GOAT, apply = carried across from the application form (at
-- convert, or by the §F3 backfill), migrated = the §F3 pre-fill from the old
-- Own Car / PT Only crew groups.

DROP TABLE IF EXISTS crew_transport;

CREATE TABLE crew_transport (
  user_id        INT UNSIGNED NOT NULL,
  has_vehicle    TINYINT(1) NOT NULL,
  confirmed_at   DATETIME NULL,
  updated_at     DATETIME NOT NULL,
  updated_by     INT UNSIGNED NOT NULL,
  updated_source VARCHAR(10) NOT NULL,
  PRIMARY KEY (user_id),
  KEY idx_ct_vehicle (has_vehicle),
  CONSTRAINT chk_ct_vehicle CHECK (has_vehicle IN (0,1)),
  CONSTRAINT chk_ct_source  CHECK (updated_source IN ('crewhub','goat','apply','migrated'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- DROP + CREATE, not CREATE IF NOT EXISTS: v1's `IF NOT EXISTS` is exactly how
-- smartst_test ended up without chk_ct_mode and needing an ALTER by hand. A
-- plain CREATE after an unconditional DROP lands both constraints on every box,
-- every time.
--
-- idx_ct_vehicle: transport-flags.php reads by `user_id IN (...)`, which is the
-- primary key and does not need it. The index is for the §F3 verification
-- counts (GROUP BY updated_source, has_vehicle) and for any later "how many
-- crew have a vehicle" question asked straight in phpMyAdmin.


-- ---------------------------------------------------------------------------
-- 2. VERIFICATION -- smartst_test only
-- ---------------------------------------------------------------------------
-- Schema hardcoded rather than DATABASE(): phpMyAdmin has a known
-- schema-resolution quirk from an information_schema context on this box.
-- Swap to 'smartst_smartstaff' when verifying prod.

-- 2a. Engine, collation and BOTH CHECKs actually landed
SHOW CREATE TABLE crew_transport;
-- EXPECT: ENGINE=InnoDB, CHARSET=utf8mb4, COLLATE=utf8mb4_unicode_ci,
--         has_vehicle tinyint(1), KEY `idx_ct_vehicle`,
--         CONSTRAINT `chk_ct_vehicle` AND CONSTRAINT `chk_ct_source`,
--         and NO `mode` or `note` column.

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'smartst_test'
  AND TABLE_NAME = 'crew_transport';
-- EXPECT: one row, InnoDB, utf8mb4_unicode_ci.

-- 2b. has_vehicle = 2 is refused. MUST FAIL.
INSERT INTO crew_transport
  (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 2, NULL, NOW(), 999999, 'goat');
-- EXPECT: error 4025 -- CONSTRAINT `chk_ct_vehicle` failed.
--
-- ANYTHING OTHER THAN AN ERROR IS A FAILURE. A warning with no error means
-- chk_ct_vehicle is not on this table -- go back to 2a. Confirm either way:

SELECT COUNT(*) AS should_be_zero FROM crew_transport WHERE user_id = 999999;
-- EXPECT: 0.

-- 2c. A bad `updated_source` is refused. MUST FAIL.
INSERT INTO crew_transport
  (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 1, NULL, NOW(), 999999, 'phone');
-- EXPECT: error 4025 -- CONSTRAINT `chk_ct_source` failed.

-- 2d. THE ONE THE DATABASE CANNOT CATCH -- for the record, not as a gate.
INSERT INTO crew_transport
  (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 'yes', NULL, NOW(), 999999, 'goat');
-- EXPECT ON THIS BOX: the row INSERTS, with warning 1366 and has_vehicle = 0.
--         chk_ct_vehicle does not save you: 'yes' is coerced to 0 before the
--         constraint sees it, and 0 is legal.
--
-- THIS IS WHY transport-set.php REQUIRES A JSON BOOLEAN. Somebody who said
-- "Yes" would be on file as "No". The runbook's validation tests ("yes", 1,
-- null, missing -> all 400) are the real guard, and they are not optional.

SELECT user_id, has_vehicle FROM crew_transport WHERE user_id = 999999;
-- EXPECT: has_vehicle = 0 -- the wrong answer, stored without an error. Then:

DELETE FROM crew_transport WHERE user_id = 999999;

-- 2e. A coherent row inserts fine, both ways round.
INSERT INTO crew_transport
  (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 1, NULL, NOW(), 999999, 'goat');

SELECT user_id, has_vehicle, confirmed_at, updated_by, updated_source
FROM crew_transport WHERE user_id = 999999;
-- EXPECT: exactly ONE row, has_vehicle 1, confirmed_at NULL.

-- 2f. ON DUPLICATE KEY UPDATE replaces rather than duplicates -- the shape
--     transport-set.php writes. One row, has_vehicle now 0, confirmed.
INSERT INTO crew_transport
  (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 0, NOW(), NOW(), 999999, 'crewhub')
ON DUPLICATE KEY UPDATE
  has_vehicle    = VALUES(has_vehicle),
  confirmed_at   = VALUES(confirmed_at),
  updated_at     = VALUES(updated_at),
  updated_by     = VALUES(updated_by),
  updated_source = VALUES(updated_source);

SELECT COUNT(*) AS rows_for_999999 FROM crew_transport WHERE user_id = 999999;
-- EXPECT: 1.

SELECT user_id, has_vehicle, confirmed_at, updated_source
FROM crew_transport WHERE user_id = 999999;
-- EXPECT: has_vehicle 0, confirmed_at set, source crewhub.

-- 2g. Clean up. In a transaction so a mistyped WHERE can be rolled back.
START TRANSACTION;
DELETE FROM crew_transport WHERE user_id = 999999;
SELECT COUNT(*) AS should_be_zero FROM crew_transport WHERE user_id = 999999;
COMMIT;


-- ---------------------------------------------------------------------------
-- 3. PROD
-- ---------------------------------------------------------------------------
-- Section 0 FIRST, and stop unless it says exactly 1. Then section 1, then 2a
-- for verification BY INSPECTION. 2b-2g are already proved on test; there is no
-- reason to write fixtures into prod -- the §F3 verification counts are read
-- straight off this table and a stray 999999 row would show up in them.
--
-- The table is inert until the §F2 endpoints are deployed AND a GOAT that calls
-- them is running, so it is safe to recreate on prod ahead of the release --
-- which is the order §F8 wants (step 2 before step 3).
--
-- THE DROP TAKES THE v1 ROW WITH IT. That is the intent on both boxes. On prod
-- it is the single EIN 5925 test row from 1 Dec, recorded in section 0 before
-- it goes.
