-- BACKFILL-crew-transport-from-groups.sql
-- §F3 of BRIEF-crew-transport-addendum-3.md (1 December 2026), which RE-CUTS
-- this file for the Yes/No table. It supersedes the four-mode version (brief
-- §6): there is no `mode` and no `note` any more, only `has_vehicle` 1/0.
--
-- ===========================================================================
-- WHEN AND WHERE: RELEASE DAY, PROD ONLY (smartst_smartstaff).
--
--   Addendum 3 §F8 step 4, in this order and no other:
--
--     1. THIS FILE          (groups       -> has_vehicle)
--     2. BACKFILL-crew-transport-from-applications.md  (applications)
--     3. the GOAT release, unhide Crew Hub with v2, the §F7 notice
--     4. retire the Own Car / PT Only groups
--
--   BEFORE RUNNING IT, crew_transport must be EMPTY, or hold nothing but real
--   Crew Hub answers given since the v2 section went live. It must not still
--   hold test rows: the 1 Dec test rows were deleted on both boxes and prod's
--   table was left empty (addendum 3, Results). Step 0d below re-checks that.
--   Anything with source 'migrated' or 'apply' already in there means a
--   backfill has been run before -- re-running is safe (see RE-RUNNABLE) but
--   you should know it happened before you read the counts.
-- ===========================================================================
--
-- Pre-fills crew_transport from the two SmartStaff crew groups this feature
-- REPLACES: Own Car (groupID 1) -> has_vehicle 1 (Yes), PT Only (groupID 20)
-- -> has_vehicle 0 (No). §E2's mapping, groups half.
--
-- Every row is written source 'migrated', updated_by 0, confirmed_at NULL --
-- the office put people in those groups, the crew member never answered the
-- question, so Crew Hub shows "From our records -- is this right?" with a
-- "Yes, that's right" button, and THE GOAT prints "From crew groups" and
-- "(not yet confirmed by them)".
--
-- THE BOX IS NOT IN STRICT MODE (MIGRATION-crew-transport-v2.sql's header
-- proves it on the v1 table, and restates it for TINYINT). A string like 'yes'
-- in a TINYINT(1) column is COERCED TO 0 with a warning nobody reads, and
-- chk_ct_vehicle cannot catch it because 0 is legal by the time the constraint
-- sees it. THAT IS WHY EVERY WRITE BELOW IS A BARE LITERAL 1 OR 0 -- never a
-- label, never a CASE over text, never a value derived from a string column.
-- If you edit this file, keep it that way.
--
-- The groups themselves are NOT touched here. They are retired at §F8 step 4,
-- AFTER the DMG is live -- older GOATs still filter on the PT Only group and
-- ops still pick Own Car in the group filter until they update.
--
-- EXPECTED FROM THE 1 DEC COUNTS: 480 Yes + 2 No = 482 rows, and nobody in
-- both groups. Step 0 re-counts; if the numbers have moved a lot, or if
-- both_groups is not 0, STOP and tell CC.
--
-- RE-RUNNABLE. INSERT IGNORE tests against the PRIMARY KEY (user_id), so
-- running it twice adds nothing and cannot double up. A later run works as a
-- DELTA for anyone newly added to a group who has no row yet. It does NOT
-- change anybody who already has a row -- by design: that is what protects a
-- Crew Hub answer given since the v2 section went live (§F3's precedence:
-- Crew Hub answer > group pre-fill > application).
--
-- SELECT THE DATABASE FIRST (smartst_smartstaff on prod). The statements below
-- are unqualified and will otherwise land in whatever is selected.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin, in order. A multi-statement
-- batch aborts at the first failure and leaves you unsure how far it got --
-- which is exactly what happened to test 2d on 1 Dec.


-- ---------------------------------------------------------------------------
-- 0. RE-COUNT FIRST. Proceed only if both_groups = 0.
-- ---------------------------------------------------------------------------
-- 0a. CONFIRM THE GROUP IDS ARE STILL THE GROUPS WE MEAN.
--
-- The whole backfill keys on groupID 1 and 20 and never on a name, because a
-- name can be edited in SmartStaff admin and an id cannot. That makes the ids
-- right but unreadable, so this prints the names once for inspection.
--
-- EXPECT: id 1 = "Own Car", id 20 = "PT Only" (give or take capitalisation).
-- IF EITHER NAME IS SOMETHING ELSE, STOP. Nothing below is safe, and the ids
-- have to be re-derived before anything is written.

SELECT id, group_name
FROM crew_groups
WHERE id IN (1, 20)
ORDER BY id;


-- 0b. THE COUNTS, and the both-groups test that gates the whole file.
--
-- usergroupID = 3 is crew, the same test list-crew-bulk.php's roster query
-- uses and the same one goat_transport_is_crew() enforces on every endpoint.
-- A transport answer against a non-crew users.id has no surface that could
-- ever show it.
--
-- DISTINCT inside each subquery: crew_groups_map has no unique key on
-- (userID, groupID), so a double membership would otherwise count twice and
-- make own_car disagree with the rows section 1 actually writes.
--
-- WRITE THESE THREE NUMBERS DOWN. They are the only thing section 2 can be
-- checked against.

SELECT SUM(oc.userID IS NOT NULL AND pt.userID IS NOT NULL) AS both_groups,
       SUM(oc.userID IS NOT NULL)                           AS own_car,
       SUM(pt.userID IS NOT NULL)                            AS pt_only
FROM users u
LEFT JOIN (SELECT DISTINCT userID FROM crew_groups_map WHERE groupID = 1)  oc ON oc.userID = u.id
LEFT JOIN (SELECT DISTINCT userID FROM crew_groups_map WHERE groupID = 20) pt ON pt.userID = u.id
WHERE u.usergroupID = 3;

-- EXPECT (1 Dec): both_groups = 0, own_car = 480, pt_only = 2.
--
-- both_groups MUST BE 0. If it is not, STOP AND TELL CC. The two sections
-- below would both fire for those people and the first one to run would win
-- silently -- has_vehicle 1, because section 1a runs first -- which is a
-- decision nobody has taken. It is not a hard error to fix, but it is a
-- decision: somebody is recorded as both owning a vehicle and being
-- public-transport-only, and which one is true has to come from Mike, not
-- from statement order.
--
-- own_car and pt_only moving by a handful is normal (ops edit group
-- membership). Moving by hundreds is not -- check 0a again.


-- 0c. How many of these people ALREADY have an answer, and will therefore be
--     left alone by the INSERT IGNOREs below.
--
-- This is the number that explains the gap between own_car above and the rows
-- section 2 counts. It is normally small and rising -- the v2 Crew Hub section
-- can be live for a while before this runs.

SELECT COUNT(*) AS already_answered
FROM crew_transport t
WHERE t.user_id IN (
  SELECT DISTINCT m.userID
  FROM crew_groups_map m JOIN users u ON u.id = m.userID
  WHERE m.groupID IN (1, 20) AND u.usergroupID = 3
);

-- EXPECT: small, and whatever it is, those people KEEP their own answer.


-- 0d. WHAT IS IN THE TABLE AT ALL, before anything is written.
--
-- The pre-condition in the header, checked rather than assumed. On 1 Dec both
-- boxes were left with an empty crew_transport, so on release day this should
-- be either nothing, or crewhub/goat rows only.

SELECT updated_source, has_vehicle, COUNT(*) AS n
FROM crew_transport
GROUP BY 1, 2
ORDER BY 1, 2;

-- EXPECT: no rows at all, or 'crewhub' / 'goat' lines only.
-- A 'migrated' or 'apply' line means a backfill has already been run. Stop and
-- work out which, and when, before you read section 2's numbers -- they will
-- otherwise look like this run's work.


-- ---------------------------------------------------------------------------
-- 1. THE WRITES
-- ---------------------------------------------------------------------------
-- INSERT IGNORE, not INSERT ... ON DUPLICATE KEY UPDATE: anyone who has
-- already answered -- on Crew Hub, or in THE GOAT since the endpoints went
-- live -- MUST KEEP THEIR ANSWER. A real answer always beats a pre-fill from
-- a group, and that is the whole of the precedence rule.
--
-- 'migrated' passes chk_ct_source. It is NOT a source transport-set.php will
-- accept from a caller (it is refused there with a 400 -- addendum 3 §9
-- test 11 on both boxes), precisely so this file is the only thing that can
-- mint one.
--
-- updated_by 0: there is no session here to attribute the write to, and 0 is
-- never a real users.id. MIGRATION-crew-transport-v2.sql's column comment says
-- the same.
--
-- confirmed_at NULL: the crew member has not said this, the office's group
-- membership did. That NULL is what puts the "Yes, that's right" button on
-- Crew Hub and "(not yet confirmed by them)" on the GOAT record.
--
-- NOW() rather than a literal: the clock here is the DATABASE's, not PHP's,
-- unlike every endpoint write. These rows all carry the same instant and
-- nothing compares them against a PHP timestamp, so the mismatch is harmless
-- -- but it is why a migrated row's date is "the day of the backfill" and not
-- a day anybody did anything.
--
-- There is no `note` column to write and no `mode` column to write. If either
-- name appears in a statement you are about to run, you are holding the v1
-- file.

-- 1a. Own Car -> has_vehicle 1 (Yes).

INSERT IGNORE INTO crew_transport
  (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
SELECT DISTINCT m.userID, 1, NULL, NOW(), 0, 'migrated'
FROM crew_groups_map m JOIN users u ON u.id = m.userID
WHERE m.groupID = 1 AND u.usergroupID = 3;

-- EXPECT: own_car minus the Own Car members already counted in 0c.


-- 1b. PT Only -> has_vehicle 0 (No).

INSERT IGNORE INTO crew_transport
  (user_id, has_vehicle, confirmed_at, updated_at, updated_by, updated_source)
SELECT DISTINCT m.userID, 0, NULL, NOW(), 0, 'migrated'
FROM crew_groups_map m JOIN users u ON u.id = m.userID
WHERE m.groupID = 20 AND u.usergroupID = 3;

-- EXPECT: pt_only minus the PT Only members already counted in 0c.
--
-- Section 1a runs FIRST and section 1b cannot overwrite it, so if
-- both_groups were ever non-zero those people would end up has_vehicle 1.
-- Step 0b exists to make sure that case never silently happens.


-- ---------------------------------------------------------------------------
-- 2. VERIFY
-- ---------------------------------------------------------------------------
-- 2a. The breakdown, source x has_vehicle. THIS IS THE NUMBER TO WRITE DOWN --
--     the applications file's V1 compares against it to prove that backfill
--     changed nothing here.

SELECT updated_source, has_vehicle, COUNT(*) AS n
FROM crew_transport
GROUP BY 1, 2
ORDER BY 1, 2;

-- EXPECT: migrated / 1 ~= 480 minus any already answered,
--         migrated / 0 ~= 2.
-- Plus whatever crewhub/goat rows already existed from step 0c. Nothing with
-- source 'apply' yet -- that is the applications file, next.
--
-- has_vehicle comes back as 0 and 1, not Yes and No. The labels live in ONE
-- place, transport-lib.php (§F2); SQL output is not one of the four surfaces
-- that carries them.


-- 2b. Every migrated row is unconfirmed and attributed to nobody. A row that
--     fails this came from somewhere else and the counts above are not what
--     they look like.

SELECT COUNT(*) AS migrated_rows,
       SUM(confirmed_at IS NOT NULL)        AS wrongly_confirmed,
       SUM(updated_by <> 0)                 AS wrongly_attributed,
       SUM(has_vehicle NOT IN (0, 1))       AS not_a_boolean
FROM crew_transport
WHERE updated_source = 'migrated';

-- EXPECT: the three SUMs all 0.
--
-- not_a_boolean should be impossible -- chk_ct_vehicle refuses 2 and -1, and
-- section 1 writes literals. It is here because the non-strict box means a
-- coercion bug would show up as a legal value, so the one thing worth proving
-- is that the column holds only what we meant to put in it.


-- 2c. Nothing landed against a non-crew users.id. The JOIN in section 1
--     should make this impossible; it is checked because it is cheap and
--     because an unused row would quietly inflate 2a.

SELECT t.user_id, t.has_vehicle, u.usergroupID
FROM crew_transport t
LEFT JOIN users u ON u.id = t.user_id
WHERE t.updated_source = 'migrated'
  AND (u.id IS NULL OR u.usergroupID <> 3);

-- EXPECT: no rows. If any appear, delete them in a transaction:
--   START TRANSACTION;
--   DELETE FROM crew_transport WHERE updated_source = 'migrated' AND user_id IN (<ids>);
--   SELECT COUNT(*) FROM crew_transport WHERE user_id IN (<ids>);   -- expect 0
--   COMMIT;


-- 2d. Then in THE GOAT, on the release candidate: the "Has a vehicle" tick
--     (§F5, `require_vehicle`) returns the same ~148 active crew the old
--     "Own car only" tick returned -- the Own Car group is mapped to Yes one
--     for one, so the set is unchanged -- and nobody who was in PT Only.
--     Those people now give the reason "No vehicle", and crew with no row at
--     all give "Vehicle not answered". That is the check that proves the
--     Finder reads this table rather than the groups.


-- ---------------------------------------------------------------------------
-- 3. NOT PART OF THIS FILE
-- ---------------------------------------------------------------------------
-- BACKFILL-crew-transport-from-applications.md backfills the already-converted
-- crew from their APPLICATION answers, which is the bigger source of No (up to
-- 86, against this file's 2). It runs AFTER this, also with INSERT IGNORE, so
-- this file's rows win.
--
-- §F8 step 4 retires the groups. NOT BEFORE THE DMG IS LIVE.
