-- MIGRATION-crew-transport.sql
--
-- ===========================================================================
-- SUPERSEDED -- DO NOT RUN. 1 December 2026.
--
-- Replaced by MIGRATION-crew-transport-v2.sql (BRIEF-crew-transport-addendum-3
-- .md §F1), which DROPS the table this file creates and recreates it with a
-- single has_vehicle TINYINT(1) and no `mode` and no `note`.
--
-- Addendum 3 withdrew the four-mode vocabulary (car / pt / lift / other) and
-- the note: the field is now ONE Yes/No question, "For transport to events
-- outside the metropolitan area, do you own or have access to a vehicle you
-- can use?".
--
-- KEPT FOR THE RECORD, because the reasoning below is still live:
--   * the non-strict-mode finding of 1 Dec (section 2b) is why v2 carries
--     chk_ct_vehicle AND why transport-set.php type-checks in PHP;
--   * the InnoDB / utf8mb4_unicode_ci choice and the no-foreign-key note
--     carry over unchanged.
--
-- The one row this file's table held on prod (EIN 5925 / users.id 9734) is
-- dropped by v2 section 1, after v2 section 0 records it.
-- ===========================================================================
--
-- Section 1 of BRIEF-crew-transport.md, as amended by
-- BRIEF-crew-transport-addendum-1.md.
--
-- RUN ON smartst_test FIRST. Verify with section 2. Only then smartst_smartstaff.
--
-- Server is MariaDB 11.4.13. InnoDB + utf8mb4_unicode_ci DELIBERATELY, against
-- the MyISAM / latin1_swedish_ci house default -- the same choice and the same
-- collation as MIGRATION-crew-dietary.sql and MIGRATION-crew-record-notes.sql.
-- InnoDB is what makes the CHECK constraints below enforced rather than
-- decorative.
--
-- THIS BOX IS NOT IN STRICT MODE. Proved on smartst_test, 1 Dec 2026: the
-- section 2b insert of mode = 'bicycle' was ACCEPTED with warning 1265 ("Data
-- truncated for column 'mode'") and stored mode = '' -- the ENUM's
-- invalid-value sentinel. It did not error and it did not roll back.
--
-- TWO CONSEQUENCES, and both are already handled:
--
--   1. AN ENUM IS NOT A GUARD HERE. It silently coerces anything it does not
--      recognise to ''. So `mode` carries chk_ct_mode as well, below -- a
--      CHECK constraint is enforced whatever the sql_mode is, and '' fails it
--      exactly as 'bicycle' would have. The ENUM is kept for the storage and
--      the self-documentation; the CHECK is what makes a bad mode impossible.
--
--   2. OVER-LONG VARCHARs TRUNCATE SILENTLY, rather than being refused. A
--      256-character `note` would be stored cut to 255 with a warning nobody
--      reads. transport-set.php therefore enforces the 255 limit ITSELF, in
--      PHP, before the write (goat_transport_len() against
--      goat_transport_max_note()) and answers 400 -- it must keep doing so,
--      and the same is true of dietary-set.php's 300 and
--      office-notes-add.php's 4,000, for the same reason.
--
-- Changing sql_mode on this box is not in scope here, and would be a decision
-- taken across the whole of SmartStaff rather than for one table.
--
-- There is NO foreign key to `users`. `users` is MyISAM and cross-engine
-- foreign keys do not exist. Referential integrity to `users` is the
-- application's job, as it already is everywhere else in this schema --
-- here, goat_transport_is_crew() in transport-lib.php.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin. A multi-statement batch aborts at
-- the first failure and leaves you unsure how far it got.


-- ---------------------------------------------------------------------------
-- 1. crew_transport -- one row per crew member
-- ---------------------------------------------------------------------------
-- ONE transport answer per crew member, so user_id is the PRIMARY KEY and
-- there is no history table. Brief §0: "Each crew member has one transport
-- answer."
--
-- NO ROW MEANS NOT ANSWERED. There is no 'not_answered' member of the enum,
-- which is the one structural difference from crew_dietary: dietary needed a
-- three-valued state because "no dietary requirements" is a button somebody
-- pressed and had to be distinguishable from "never asked". Transport has no
-- equivalent -- every answer names a mode -- so absence carries the whole
-- meaning and every endpoint treats a missing row exactly as not answered.
--
-- `user_id` is a SmartStaff users.id. NEVER an EIN. users.id is signed
-- int(11); INT UNSIGNED matches crew_dietary and the emergency tables.
--
-- `mode` is the vocabulary of BRIEF §0.2, as an ENUM *and* as chk_ct_mode, so
-- a bad code cannot be stored even by hand in phpMyAdmin -- see the
-- non-strict-mode note in the header for why the ENUM alone was not enough.
-- A new code is a change to BOTH, in the same ALTER. transport-lib.php's
-- goat_transport_modes() is the authoritative copy for labels and display
-- order; THIS ENUM AND THAT ARRAY MUST AGREE. Adding a code is a change to
-- this table and to all five label copies at once (addendum B1).
--
-- `note` is free text, required by the application layer only when
-- mode = 'other' and only from the 'goat' and 'crewhub' sources (§2.3). The
-- 'apply' source carries the applicant's own words here instead (§5.5), which
-- is why there is no CHECK tying 'other' to a non-null note -- it would
-- refuse perfectly good convert writes.
--
-- `confirmed_at` NULL = not yet confirmed BY THE CREW MEMBER. Set when the
-- crew member themself saves on Crew Hub, or presses "Yes, that's right" on a
-- record the office or their application filled in. An office edit KEEPS the
-- existing value (§2.3 OPS path) -- an operator typing it is not the crew
-- member confirming it.
--
-- `updated_by` is a users.id, and 0 where there is no session to attribute:
-- the §6 group backfill and the §6b application backfill both write 0.
--
-- `updated_source`: crewhub = the crew member on Crew Hub, goat = the Gig
-- Power office in THE GOAT, apply = carried across from the application form
-- (at convert, or by the §6b backfill), migrated = the §6 pre-fill from the
-- old Own Car / PT Only crew groups.

CREATE TABLE IF NOT EXISTS crew_transport (
  user_id        INT UNSIGNED NOT NULL,
  mode           ENUM('car','pt','lift','other') NOT NULL,
  note           VARCHAR(255) NULL,
  confirmed_at   DATETIME NULL,
  updated_at     DATETIME NOT NULL,
  updated_by     INT UNSIGNED NOT NULL,
  updated_source VARCHAR(10) NOT NULL,
  PRIMARY KEY (user_id),
  KEY idx_ct_mode (mode),
  CONSTRAINT chk_ct_mode   CHECK (mode IN ('car','pt','lift','other')),
  CONSTRAINT chk_ct_source CHECK (updated_source IN ('crewhub','goat','apply','migrated'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- IF THE TABLE ALREADY EXISTS, the statement above is a NO-OP (IF NOT EXISTS)
-- and chk_ct_mode will NOT land. That is the case on smartst_test, which was
-- created before the non-strict finding; Mike has already added the constraint
-- there by hand. For any other box in that position:
--
--   ALTER TABLE crew_transport
--     ADD CONSTRAINT chk_ct_mode CHECK (mode IN ('car','pt','lift','other'));
--
-- MariaDB VALIDATES EXISTING ROWS when adding a CHECK, so clear out any row
-- the pre-CHECK 2b insert left behind FIRST or the ALTER fails:
--
--   SELECT user_id, mode FROM crew_transport WHERE mode NOT IN ('car','pt','lift','other');
--   -- expect no rows; delete any (the 999999 fixture) before the ALTER.
--
-- On PROD the table does not exist yet, so the CREATE above carries both
-- constraints and no ALTER is needed.

-- idx_ct_mode: transport-flags.php reads by `user_id IN (...)`, which is the
-- primary key and does not need it. The index is for the §6 / §6b verification
-- counts (GROUP BY updated_source, mode) and for any later "how many crew have
-- a car" question asked straight in phpMyAdmin.


-- ---------------------------------------------------------------------------
-- 2. VERIFICATION -- smartst_test only
-- ---------------------------------------------------------------------------
-- Schema hardcoded rather than DATABASE(): phpMyAdmin has a known
-- schema-resolution quirk from an information_schema context on this box.
-- Swap to 'smartst_smartstaff' when verifying prod.

-- 2a. Engine, collation, the ENUM and BOTH CHECKs actually landed
SHOW CREATE TABLE crew_transport;
-- EXPECT: ENGINE=InnoDB, CHARSET=utf8mb4, COLLATE=utf8mb4_unicode_ci,
--         mode enum('car','pt','lift','other'), KEY `idx_ct_mode`,
--         CONSTRAINT `chk_ct_mode` AND CONSTRAINT `chk_ct_source`.
--
-- IF `chk_ct_mode` IS MISSING, STOP -- the table predates it and the ALTER in
-- section 1 has not been run here. Without it a bad mode stores as '' on this
-- box, which is the whole reason the constraint exists.

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'smartst_test'
  AND TABLE_NAME = 'crew_transport';
-- EXPECT: one row, InnoDB, utf8mb4_unicode_ci.

-- 2b. A bad `mode` is refused. MUST FAIL.
--
-- THIS IS THE TEST THAT FOUND THE NON-STRICT SETTING. Before chk_ct_mode
-- existed, this insert SUCCEEDED here with warning 1265 and stored mode = ''.
-- It is now the regression test for the constraint that stops that.
INSERT INTO crew_transport
  (user_id, mode, note, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 'bicycle', NULL, NULL, NOW(), 999999, 'goat');
-- EXPECT: error 4025 -- CONSTRAINT `chk_ct_mode` failed.
--
-- The ENUM still coerces 'bicycle' to '' first, and warning 1265 may still be
-- reported; chk_ct_mode then rejects '' and the row does not land. What
-- matters is that the statement ERRORS and inserts nothing.
--
-- ANYTHING OTHER THAN AN ERROR IS A FAILURE. A warning with no error means
-- chk_ct_mode is not on this table -- go back to 2a. Confirm either way:

SELECT COUNT(*) AS should_be_zero FROM crew_transport WHERE user_id = 999999;
-- EXPECT: 0. If it is 1, inspect the row -- `mode` will be '' -- delete it,
--         and do not proceed until 2a shows chk_ct_mode.

-- 2c. A bad `updated_source` is refused. MUST FAIL.
INSERT INTO crew_transport
  (user_id, mode, note, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 'car', NULL, NULL, NOW(), 999999, 'phone');
-- EXPECT: error 4025 -- CONSTRAINT `chk_ct_source` failed.

-- 2d. A coherent row inserts fine, and 4-byte UTF-8 survives in the note.
INSERT INTO crew_transport
  (user_id, mode, note, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 'other', 'Car to Sunshine then train -- 4 byte check 🚗',
        NULL, NOW(), 999999, 'goat');

SELECT user_id, mode, note, confirmed_at, updated_by, updated_source
FROM crew_transport WHERE user_id = 999999;
-- EXPECT: exactly ONE row -- the row above, with the car emoji intact,
--         confirmed_at NULL. If 2b left a second row with mode '', stop.

-- 2e. ON DUPLICATE KEY UPDATE replaces rather than duplicates -- the shape
--     transport-set.php writes. One row, mode now 'car', note cleared.
INSERT INTO crew_transport
  (user_id, mode, note, confirmed_at, updated_at, updated_by, updated_source)
VALUES (999999, 'car', NULL, NOW(), NOW(), 999999, 'crewhub')
ON DUPLICATE KEY UPDATE
  mode           = VALUES(mode),
  note           = VALUES(note),
  confirmed_at   = VALUES(confirmed_at),
  updated_at     = VALUES(updated_at),
  updated_by     = VALUES(updated_by),
  updated_source = VALUES(updated_source);

SELECT COUNT(*) AS rows_for_999999 FROM crew_transport WHERE user_id = 999999;
-- EXPECT: 1.

SELECT user_id, mode, note, confirmed_at, updated_source
FROM crew_transport WHERE user_id = 999999;
-- EXPECT: car, note NULL, confirmed_at set, source crewhub.

-- 2f. Clean up. In a transaction so a mistyped WHERE can be rolled back.
START TRANSACTION;
DELETE FROM crew_transport WHERE user_id = 999999;
SELECT COUNT(*) AS should_be_zero FROM crew_transport WHERE user_id = 999999;
COMMIT;


-- ---------------------------------------------------------------------------
-- 3. PROD
-- ---------------------------------------------------------------------------
-- Run section 1 only, then 2a for verification BY INSPECTION. 2b-2f are
-- already proved on test; there is no reason to write fixtures into prod.
--
-- The table is inert until the §2 endpoints are deployed AND a GOAT that calls
-- them is running, so it is safe to create on prod well ahead of the DMG --
-- which is the order §0.1 wants (step 1 before step 2).
