-- BACKFILL-office-notes-from-users-notes.sql
-- Section 4 of BRIEF-office-notes.md, as amended by
-- BRIEF-office-notes-addendum-1.md and addendum 2.
--
-- Copies every crew member's existing `users.notes` into `crew_record_notes`
-- as their FIRST office note -- source 'migrated', author_name 'Earlier notes',
-- author_user_id NULL. `users.notes` itself is NOT touched, here or ever again:
-- it stays as the fallback until a later decision retires it (§7).
--
-- WHEN TO RUN IT ON PROD: immediately BEFORE the DMG is published, not before
-- and not after.
--   Too early  -- anyone editing users.notes in SmartStaff's own UI between the
--                 backfill and the release leaves an edit the thread never
--                 sees (and a re-run will NOT pick it up -- see RE-RUNNABLE).
--   Too late   -- every updated GOAT is already reading crew_record_notes, so
--                 until this runs the crew record header, the Office notes tab
--                 and the Crew Finder hover cards all show nothing at all for
--                 people who have had notes on file for years.
--
-- RE-RUNNABLE, with one limit worth knowing. Every row carries
-- origin_key 'mig:users.notes' and the insert is INSERT IGNORE, so it tests
-- against uq_crn_origin (user_id, origin_key): running it twice adds nothing
-- and cannot double up. A later run therefore works as a DELTA for anyone who
-- had NO note at the first run and has one now.
--   It does NOT pick up an EDIT to somebody who already has a migrated row --
--   their (user_id, 'mig:users.notes') pair exists, so INSERT IGNORE skips
--   them and the thread keeps the older text. That is the real reason for the
--   "immediately before the DMG" rule above, and if an edit does slip through,
--   the fix is to add a corrected note on the Office notes tab rather than to
--   re-run this.
--
-- TEST RUN, 1 Dec 2026 on smartst_test: 5,477 before-count, 5,477 migrated rows
-- after. Section 4's garbled-character check returned the expected handful.
--
-- `created_at` is NOW() -- the moment of the migration, not when the note was
-- written. The original text carries no date of its own, so there is nothing
-- truer available; the UI tags these "Earlier notes" precisely so nobody reads
-- that timestamp as the day somebody typed it.
--
-- SELECT THE DATABASE FIRST (`smartst_test`, then `smartst_smartstaff`). The
-- statements below are unqualified and will otherwise land in whatever is
-- selected.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin, in order. A multi-statement batch
-- aborts at the first failure and leaves you unsure how far it got.


-- ---------------------------------------------------------------------------
-- 1. BEFORE -- how many crew have notes to copy
-- ---------------------------------------------------------------------------
-- usergroupID = 3 is crew, the same test list-crew-bulk.php's roster query
-- uses and the same one office-notes-lib.php's goat_office_notes_is_crew()
-- enforces on every endpoint. A note against a non-crew users.id would have no
-- surface that could ever show it.
--
-- WRITE THIS NUMBER DOWN. It is the only thing section 3 can be checked
-- against.

SELECT COUNT(*) AS crew_with_notes
FROM users
WHERE usergroupID = 3
  AND TRIM(COALESCE(notes, '')) <> '';
-- EXPECT: one number, N. On smartst_test, 1 Dec 2026: 5,477.


-- ---------------------------------------------------------------------------
-- 2. THE BACKFILL
-- ---------------------------------------------------------------------------
-- The nested REPLACEs undo the HTML entities that SmartStaff's own forms
-- encoded into users.notes over the years. THE ORDER MATTERS, and '&amp;' is
-- LAST on purpose: text stored as '&amp;#39;' does not contain the substring
-- '&#39;', so the apostrophe rule cannot fire on it; decoding '&amp;' first
-- would turn it into '&#39;' and a later pass would wrongly reduce it to an
-- apostrophe. Last means '&amp;#39;' ends as the literal '&#39;' the person
-- actually typed.
--
-- Only these four entities are handled, matching the brief. Anything else
-- ('&gt;', '&nbsp;', numeric entities other than &#39;) survives as literal
-- text -- visible, ugly, and fixable by hand, which is the safe direction.
--
-- TRIM last, over the decoded string, so an entity that decodes to whitespace
-- cannot leave a leading or trailing gap. chk_crn_body refuses an empty body,
-- and the WHERE clause already excludes rows that are blank before decoding.
--
-- INSERT IGNORE + origin_key is what makes this safe to repeat -- see
-- RE-RUNNABLE in the header.

INSERT IGNORE INTO crew_record_notes
  (user_id, body, author_user_id, author_name, created_at, source, origin_key)
SELECT u.id,
       TRIM(REPLACE(REPLACE(REPLACE(REPLACE(u.notes,
            '&#39;',  ''''),
            '&quot;', '"'),
            '&lt;',   '<'),
            '&amp;',  '&')),
       NULL,
       'Earlier notes',
       NOW(),
       'migrated',
       'mig:users.notes'
FROM users u
WHERE u.usergroupID = 3
  AND TRIM(COALESCE(u.notes, '')) <> '';
-- EXPECT: N rows affected on a FIRST run -- the same N as section 1.
--         0 rows affected on a re-run, with no error. Anything between the two
--         is a delta: that many people have gained notes since the last run.


-- ---------------------------------------------------------------------------
-- 3. AFTER -- the migrated rows must match the before-count
-- ---------------------------------------------------------------------------

SELECT COUNT(*) AS migrated_notes
FROM crew_record_notes
WHERE source = 'migrated';
-- EXPECT: exactly N, the number from section 1.
--         On smartst_test, 1 Dec 2026: 5,477 = 5,477.
--
-- If it is SHORT, do not re-run blindly: a shortfall means rows were refused,
-- and the only way that happens here is chk_crn_body (a body that decoded to
-- empty). Find them with section 1's WHERE applied to users and compare.
-- If it is OVER, this is not a first run -- migrated rows already existed.


-- ---------------------------------------------------------------------------
-- 4. GARBLED CHARACTERS -- the mixed-encoding rows, to fix by hand
-- ---------------------------------------------------------------------------
-- Some users.notes rows hold UTF-8 bytes that were written through a latin1
-- connection, so they read as 'Ã' / 'â€' sequences. The backfill copies them
-- verbatim -- it cannot tell them apart from text somebody meant.
--
-- COLLATE utf8mb4_bin IS LOAD-BEARING (addendum 2). crew_record_notes.body is
-- utf8mb4_unicode_ci, which is accent-insensitive: under that collation
-- LIKE '%Ã%' also matches a, A, á, à, â... so the plain check returns very
-- nearly every row and tells you nothing. utf8mb4_bin compares bytes, so it
-- matches only the actual mojibake.
--
-- The COLLATE binds to the column, which gives it explicit coercibility and
-- wins over the literal's -- so both sides compare as binary.

SELECT user_id,
       LEFT(body, 120) AS body_start
FROM crew_record_notes
WHERE source = 'migrated'
  AND (body COLLATE utf8mb4_bin LIKE '%Ã%'
    OR body COLLATE utf8mb4_bin LIKE '%â€%')
ORDER BY user_id;
-- EXPECT: a handful of rows -- addendum §4.2 counted 8 in `users` on prod.
--         A result in the thousands means the COLLATE did not take; check it
--         is still on the clause above before believing the number.
--
-- MIKE FIXES THESE BY HAND in THE GOAT, by adding a corrected note on the
-- person's Office notes tab. Migrated notes are append-only by design: nobody
-- can edit or delete them, so the pre-migration text stays exactly as it was
-- and the correction sits above it with a real byline and date.


-- ---------------------------------------------------------------------------
-- 5. SPOT-CHECK IN THE GOAT (test first)
-- ---------------------------------------------------------------------------
-- Pick three crew from section 4's list or from any row with notes, open each
-- in THE GOAT and confirm:
--   - the crew record header shows the migrated text, bylined "Earlier notes";
--   - the Office notes tab shows it tagged "Earlier notes", with NO Delete
--     link (source 'migrated' is never deletable -- office-notes-delete.php
--     requires source = 'goat');
--   - the Crew Finder hover card shows the same text with the same byline.
