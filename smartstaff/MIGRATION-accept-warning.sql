-- ─────────────────────────────────────────────────────────────────────────
-- MIGRATION — Crew "Accept anyway" log (DESIGN-accept-warnings §4.4)
--
-- A row means: a crew member accepted an offer in Crew Hub AFTER being warned
-- that it breaks one of THE GOAT's rest/hours rules, and the accept landed.
-- One row per warning (an accept can break more than one rule).
--
-- This is a RECORD, not state: append-only, never updated, never deleted.
-- It is NOT call_clash_ack. That table is ops signing off a warning; this is
-- the crew member accepting despite one. THE GOAT reads this to show ops.
--
-- Columns:
--   userID       : the crew member who accepted.
--   callID       : the offered call the warning is about.
--   other_callID : the confirmed shift it conflicts with. NULL for rule 4
--                  (16 h in 24 h is a total, it has no single counterpart).
--   rule_no      : 2 (long-shift rest), 3 (venue change) or 4 (16 h in 24 h).
--   message      : the exact wording the crew member saw, <=255 chars.
--   accepted_at  : unix time() of the accept.
--   outcome      : status written for the tapped call: 5 confirmed, 7 standby.
--
-- Written by respond-to-call.php. Deploy THIS before that file: an insert into
-- a missing table fails silently (the accept still goes through) and the
-- record would be lost.
--
-- Run on TEST (smartst_test) first, verify, then PROD (smartst_smartstaff).
-- Check which database is selected in phpMyAdmin before running.
-- ─────────────────────────────────────────────────────────────────────────

CREATE TABLE IF NOT EXISTS `call_accept_warning` (
  `id`           INT          NOT NULL AUTO_INCREMENT,
  `userID`       INT          NOT NULL,
  `callID`       INT          NOT NULL,
  `other_callID` INT              NULL DEFAULT NULL,
  `rule_no`      TINYINT      NOT NULL,
  `message`      VARCHAR(255) NOT NULL DEFAULT '',
  `accepted_at`  INT          NOT NULL,
  `outcome`      TINYINT      NOT NULL,
  PRIMARY KEY (`id`),
  KEY `idx_call`  (`callID`),
  KEY `idx_other` (`other_callID`),
  KEY `idx_user`  (`userID`, `accepted_at`)
) ENGINE=MyISAM DEFAULT CHARSET=utf8;

-- ── Verification (expect an empty table, correct structure) ──────────────
-- SHOW CREATE TABLE `call_accept_warning`;
-- SELECT COUNT(*) FROM `call_accept_warning`;   -- 0
--
-- ── Rollback ─────────────────────────────────────────────────────────────
-- DROP TABLE `call_accept_warning`;
-- (Roll back respond-to-call.php first — it writes to the table.)
