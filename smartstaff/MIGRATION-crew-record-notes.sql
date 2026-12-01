-- MIGRATION-crew-record-notes.sql
-- Session 1 (§1) of BRIEF-office-notes.md, as amended by
-- BRIEF-office-notes-addendum-1.md (design DESIGN-crew-notes-thread-v0_3.md,
-- D1-D8).
--
-- RUN ON smartst_test FIRST. Verify with section 2. Only then smartst_smartstaff.
--
-- Server is MariaDB 11.4.13. InnoDB + utf8mb4_unicode_ci DELIBERATELY, against
-- the MyISAM / latin1_swedish_ci house default -- the same choice and the same
-- collation as MIGRATION-crew-dietary.sql and MIGRATION-crew-emergency-card.sql.
-- InnoDB is what makes the CHECK constraints below enforced rather than
-- decorative.
--
-- There is NO foreign key to `users`. `users` is MyISAM and cross-engine
-- foreign keys do not exist. Referential integrity to `users` is the
-- application's job, as it already is everywhere else in this schema.
--
-- WHY `crew_record_notes` AND NOT `crew_notes` (D8): Crew Hub's Supabase
-- schema already has `crew_notes`, and that is the CREW-FACING booking/call
-- note. These are the office's internal notes on the crew record, which crew
-- must never see. Two different things; two different names.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin. A multi-statement batch aborts at
-- the first failure and leaves you unsure how far it got.


-- ---------------------------------------------------------------------------
-- 1. crew_record_notes -- a THREAD, one row per note
-- ---------------------------------------------------------------------------
-- Replaces the single `users.notes` field. `users.notes` itself is LEFT
-- UNTOUCHED by this migration and is never written again after the release;
-- §4's backfill copies it in as each person's first note.
--
-- `user_id` is a SmartStaff users.id. NEVER an EIN. users.id is signed
-- int(11); INT UNSIGNED matches crew_dietary and the emergency tables.
--
-- `author_user_id` is the users.id of whoever wrote it, and NULL for rows this
-- codebase did not watch somebody type: the §4 backfill of users.notes, and
-- the notes carried across at convert, which were written by a candidate or a
-- recruiter against the application and not against this record.
--
-- `author_name` is FROZEN AT WRITE TIME on purpose. The byline has to stay
-- meaningful after a users row is renamed or goes, and it is the only name
-- available at all for the NULL-author rows above. Same reasoning as
-- crew_emergency_access_log.viewer_username.
--
-- `created_at` is written by PHP (date('Y-m-d H:i:s')), not by NOW(), so one
-- clock stamps every note and the 10-minute delete window in
-- office-notes-delete.php compares two values from that same clock. See the
-- note at the head of office-notes-add.php.
--
-- `source`:
--   goat         typed by an operator in THE GOAT. The only deletable kind.
--   recruitment  carried across by convert / finish-setup from a candidate's
--                application. Keeps the application's author and date.
--   migrated     §4's one-time copy of users.notes. Append-only by design --
--                nobody can edit or delete these, so the pre-migration text
--                stays exactly as it was.
--
-- `origin_key` IS WHAT MAKES RETRIES SAFE and is the whole reason convert,
-- Finish setup and the backfill can be re-run. MariaDB allows any number of
-- NULLs in a unique key, so ordinary typed notes (NULL) never collide with
-- each other, while every derived write carries a deterministic key and goes
-- in with INSERT IGNORE:
--   rec:<candidate-uuid>:<note-uuid>   one carried note
--   rec:<candidate-uuid>:prov          convert's provenance note
--   reonb:<candidate-uuid>:<yyyymmdd>  re-onboard provenance note
--   mig:users.notes                    §4's backfill
--
-- `deleted_at` / `deleted_by`: SOFT delete. The author can take a note back
-- within 10 minutes (D5); the row stays so the thread's history is intact and
-- an accidental delete is recoverable in phpMyAdmin. Every read filters on
-- deleted_at IS NULL.
--
-- idx_crn_user is (user_id, deleted_at, created_at) in that order so the one
-- hot query -- live notes for one person, newest first -- is satisfied by the
-- index: equality, equality, then the sort.

CREATE TABLE IF NOT EXISTS crew_record_notes (
  id             INT UNSIGNED NOT NULL AUTO_INCREMENT,
  user_id        INT UNSIGNED NOT NULL,          -- users.id, NEVER an EIN
  body           TEXT NOT NULL,
  author_user_id INT UNSIGNED NULL,              -- users.id of the writer; NULL for migrated
  author_name    VARCHAR(120) NOT NULL,          -- frozen at write time
  created_at     DATETIME NOT NULL,              -- Melbourne local, like crew_dietary
  source         VARCHAR(12) NOT NULL,
  origin_key     VARCHAR(80) NULL,               -- idempotency for convert/backfill
  deleted_at     DATETIME NULL,
  deleted_by     INT UNSIGNED NULL,
  PRIMARY KEY (id),
  KEY idx_crn_user (user_id, deleted_at, created_at),
  UNIQUE KEY uq_crn_origin (user_id, origin_key),
  CONSTRAINT chk_crn_source CHECK (source IN ('goat','recruitment','migrated')),
  CONSTRAINT chk_crn_body   CHECK (CHAR_LENGTH(TRIM(body)) > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;


-- ---------------------------------------------------------------------------
-- 2. VERIFICATION -- smartst_test only
-- ---------------------------------------------------------------------------
-- Schema hardcoded rather than DATABASE(): phpMyAdmin has a known
-- schema-resolution quirk from an information_schema context on this box.
-- Swap to 'smartst_smartstaff' when verifying prod.
--
-- Every fixture below uses user_id = 999999, which is not a real users.id, so
-- 2h's clean-up cannot touch a real person's notes.

-- 2a. Engine, collation, both CHECKs and both keys actually landed.
SHOW CREATE TABLE crew_record_notes;
-- EXPECT: ENGINE=InnoDB, CHARSET=utf8mb4, COLLATE=utf8mb4_unicode_ci,
--         CONSTRAINT `chk_crn_source`, CONSTRAINT `chk_crn_body`,
--         KEY `idx_crn_user` (user_id, deleted_at, created_at),
--         UNIQUE KEY `uq_crn_origin` (user_id, origin_key).

SELECT TABLE_NAME, ENGINE, TABLE_COLLATION
FROM information_schema.TABLES
WHERE TABLE_SCHEMA = 'smartst_test'
  AND TABLE_NAME = 'crew_record_notes';
-- EXPECT: one row, InnoDB, utf8mb4_unicode_ci.

-- 2b. A blank body is refused. MUST FAIL.
INSERT INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
VALUES (999999, '   ', 1, 'Fixture', NOW(), 'goat', NULL);
-- EXPECT: error 4025 -- CONSTRAINT `chk_crn_body` failed.

-- 2c. An unknown source is refused. MUST FAIL.
INSERT INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
VALUES (999999, 'Body', 1, 'Fixture', NOW(), 'phone', NULL);
-- EXPECT: error 4025 -- CONSTRAINT `chk_crn_source` failed.

-- 2d. A coherent row inserts fine, and 4-byte UTF-8 plus the characters that
--     broke latin1 `users.notes` survive the round trip.
INSERT INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
VALUES (999999, 'O''Brien <5 shifts — “quoted” 🥜', 1, 'Fixture', NOW(), 'goat', NULL);

SELECT id, user_id, body, author_name, source FROM crew_record_notes
WHERE user_id = 999999;
-- EXPECT: the row above, apostrophe / em dash / curly quotes / peanut intact.

-- 2e. TWO rows with origin_key NULL are both accepted -- ordinary typed notes
--     must never collide with each other.
INSERT INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
VALUES (999999, 'Second ordinary note', 1, 'Fixture', NOW(), 'goat', NULL);

SELECT COUNT(*) FROM crew_record_notes
WHERE user_id = 999999 AND origin_key IS NULL;
-- EXPECT: 2.

-- 2f. The SAME (user_id, origin_key) twice -- the second is refused.
INSERT INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
VALUES (999999, 'Carried note', NULL, 'Recruitment', NOW(), 'recruitment', 'rec:fixture:prov');
-- EXPECT: success, 1 row.

INSERT INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
VALUES (999999, 'Carried note again', NULL, 'Recruitment', NOW(), 'recruitment', 'rec:fixture:prov');
-- EXPECT: error 1062 -- Duplicate entry for key 'uq_crn_origin'.

-- 2g. And the same insert with INSERT IGNORE is a silent no-op, which is what
--     convert, Finish setup and §4's backfill rely on to be re-runnable.
INSERT IGNORE INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
VALUES (999999, 'Carried note again', NULL, 'Recruitment', NOW(), 'recruitment', 'rec:fixture:prov');
-- EXPECT: 0 rows affected, no error.

SELECT COUNT(*) FROM crew_record_notes
WHERE user_id = 999999 AND origin_key = 'rec:fixture:prov';
-- EXPECT: 1.

-- 2h. Clean up. In the SQL tab, wrapped so a mistyped WHERE can be rolled back.
START TRANSACTION;

DELETE FROM crew_record_notes WHERE user_id = 999999;

SELECT COUNT(*) FROM crew_record_notes WHERE user_id = 999999;
-- EXPECT: 0. If it is not 0, ROLLBACK and look before going on.

COMMIT;


-- ---------------------------------------------------------------------------
-- 3. PROD
-- ---------------------------------------------------------------------------
-- Run section 1 only, then 2a for verification BY INSPECTION. 2b-2h are
-- already proved on test; there is no reason to write fixtures into prod.
--
-- §4's backfill (BACKFILL-office-notes-from-users-notes.sql) is a SEPARATE
-- file and a separate step, run on prod immediately before the DMG is
-- published -- not here.
