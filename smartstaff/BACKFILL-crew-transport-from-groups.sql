-- BACKFILL-crew-transport-from-groups.sql
-- Section 6 of BRIEF-crew-transport.md.
--
-- Pre-fills crew_transport from the two SmartStaff crew groups this feature
-- REPLACES: Own Car (groupID 1) -> mode 'car', PT Only (groupID 20) -> mode
-- 'pt'. Every row is written source 'migrated', updated_by 0, confirmed_at
-- NULL -- the office put people in those groups, the crew member never said
-- it, so Crew Hub shows "From our records -- is this right?" with a
-- "Yes, that's right" button, and THE GOAT prints "From crew groups" and
-- "(not yet confirmed by them)".
--
-- The groups themselves are NOT touched here. §8 retires them, AFTER the DMG
-- is live -- older GOATs still filter on the PT Only group and ops still pick
-- Own Car in the group filter until they update.
--
-- WHEN TO RUN IT ON PROD: §0.1 step 6, immediately BEFORE the DMG is
-- published, and before §6b (addendum B2).
--   Too early -- a crew member who answers on Crew Hub between this and the
--                release keeps their own answer (INSERT IGNORE), so that is
--                safe; the real cost is ops editing group membership in
--                SmartStaff in the gap, which this will not pick up on a
--                re-run for anyone who already has a row.
--   Too late  -- every updated GOAT is already reading crew_transport, so
--                until this runs, "Own car only" matches nobody and the car
--                icon appears on no one, which looks like a broken release.
--
-- EXPECTED FROM THE 1 DEC COUNTS: 480 'car' + 2 'pt' = 482 rows, and nobody
-- in both groups. Step 0 re-counts; if the numbers have moved a lot, or if
-- both_groups is not 0, STOP and tell CC.
--
-- RE-RUNNABLE. INSERT IGNORE tests against the PRIMARY KEY (user_id), so
-- running it twice adds nothing and cannot double up. A later run works as a
-- DELTA for anyone newly added to a group who has no row yet. It does NOT
-- change anybody who already has a row -- by design: that is what protects a
-- Crew Hub answer given since step 3 went live (§6's precedence, extended by
-- addendum B2: Crew Hub answer > group pre-fill > application).
--
-- SELECT THE DATABASE FIRST (smartst_smartstaff on prod). The statements below
-- are unqualified and will otherwise land in whatever is selected.
--
-- Run ONE STATEMENT AT A TIME in phpMyAdmin, in order. A multi-statement
-- batch aborts at the first failure and leaves you unsure how far it got.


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
-- silently -- 'car', because section 1 runs first -- which is a decision
-- nobody has taken. It is not a hard error to fix, but it is a decision:
-- somebody is recorded as both having a car and being public-transport-only,
-- and which one is true has to come from Mike, not from statement order.
--
-- own_car and pt_only moving by a handful is normal (ops edit group
-- membership). Moving by hundreds is not -- check 0a again.


-- 0c. How many of these people ALREADY have an answer, and will therefore be
--     left alone by the INSERT IGNOREs below.
--
-- This is the number that explains the gap between own_car above and the rows
-- section 2 counts. It is normally small and rising -- Crew Hub (§0.1 step 3)
-- can be live for days before this runs.

SELECT COUNT(*) AS already_answered
FROM crew_transport t
WHERE t.user_id IN (
  SELECT DISTINCT m.userID
  FROM crew_groups_map m JOIN users u ON u.id = m.userID
  WHERE m.groupID IN (1, 20) AND u.usergroupID = 3
);

-- EXPECT: small, and whatever it is, those people KEEP their own answer.


-- ---------------------------------------------------------------------------
-- 1. THE WRITES
-- ---------------------------------------------------------------------------
-- INSERT IGNORE, not INSERT ... ON DUPLICATE KEY UPDATE: anyone who has
-- already answered -- on Crew Hub, or in THE GOAT since the endpoints went
-- live -- MUST KEEP THEIR ANSWER. A real answer always beats a pre-fill from
-- a group, and that is the whole of the precedence rule.
--
-- 'migrated' passes chk_ct_source. It is NOT a source transport-set.php will
-- accept from a caller (it is refused there with a 400), precisely so this
-- file is the only thing that can mint one.
--
-- updated_by 0: there is no session here to attribute the write to, and 0 is
-- never a real users.id. MIGRATION-crew-transport.sql's column comment says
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

-- 1a. Own Car -> car.

INSERT IGNORE INTO crew_transport
  (user_id, mode, note, confirmed_at, updated_at, updated_by, updated_source)
SELECT DISTINCT m.userID, 'car', NULL, NULL, NOW(), 0, 'migrated'
FROM crew_groups_map m JOIN users u ON u.id = m.userID
WHERE m.groupID = 1 AND u.usergroupID = 3;

-- EXPECT: own_car minus the Own Car members already counted in 0c.


-- 1b. PT Only -> pt.

INSERT IGNORE INTO crew_transport
  (user_id, mode, note, confirmed_at, updated_at, updated_by, updated_source)
SELECT DISTINCT m.userID, 'pt', NULL, NULL, NOW(), 0, 'migrated'
FROM crew_groups_map m JOIN users u ON u.id = m.userID
WHERE m.groupID = 20 AND u.usergroupID = 3;

-- EXPECT: pt_only minus the PT Only members already counted in 0c.
--
-- Section 1a runs FIRST and section 1b cannot overwrite it, so if
-- both_groups were ever non-zero those people would end up 'car'. Step 0b
-- exists to make sure that case never silently happens.


-- ---------------------------------------------------------------------------
-- 2. VERIFY
-- ---------------------------------------------------------------------------
-- 2a. The breakdown. THIS IS THE NUMBER TO WRITE DOWN -- §6b's verify
--     compares against it to prove the application backfill changed nothing
--     here.

SELECT updated_source, mode, COUNT(*) AS n
FROM crew_transport
GROUP BY 1, 2
ORDER BY 1, 2;

-- EXPECT: migrated/car ~= 480 minus any already answered,
--         migrated/pt   ~= 2.
-- Plus whatever crewhub/goat rows already existed from step 0c. Nothing with
-- source 'apply' yet -- that is §6b.


-- 2b. Every migrated row is unconfirmed and attributed to nobody. A row that
--     fails this came from somewhere else and the counts above are not what
--     they look like.

SELECT COUNT(*) AS migrated_rows,
       SUM(confirmed_at IS NOT NULL) AS wrongly_confirmed,
       SUM(updated_by <> 0)          AS wrongly_attributed,
       SUM(note IS NOT NULL)         AS unexpected_notes
FROM crew_transport
WHERE updated_source = 'migrated';

-- EXPECT: the three SUMs all 0.


-- 2c. Nothing landed against a non-crew users.id. The JOIN in section 1
--     should make this impossible; it is checked because it is cheap and
--     because an unused row would quietly inflate 2a.

SELECT t.user_id, t.mode, u.usergroupID
FROM crew_transport t
LEFT JOIN users u ON u.id = t.user_id
WHERE t.updated_source = 'migrated'
  AND (u.id IS NULL OR u.usergroupID <> 3);

-- EXPECT: no rows. If any appear, delete them in a transaction:
--   START TRANSACTION;
--   DELETE FROM crew_transport WHERE updated_source = 'migrated' AND user_id IN (<ids>);
--   SELECT COUNT(*) FROM crew_transport WHERE user_id IN (<ids>);   -- expect 0
--   COMMIT;


-- 2d. Then in THE GOAT, on the release candidate: "Own car only" returns
--     ~148 active crew, and nobody who was in PT Only (§6's verify, and §9
--     test 6). That is the check that proves the Finder reads this table
--     rather than the groups.


-- ---------------------------------------------------------------------------
-- 3. NOT PART OF THIS FILE
-- ---------------------------------------------------------------------------
-- §6b (addendum B2) backfills the ~212 already-converted crew from their
-- APPLICATION answers, which is the bigger source of 'pt' (up to 86, against
-- this file's 2). It runs AFTER this, also with INSERT IGNORE, so this file's
-- rows win -- see BACKFILL-crew-transport-from-applications.md.
--
-- §8 retires the groups. NOT BEFORE THE DMG IS LIVE.
