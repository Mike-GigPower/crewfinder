-- ─────────────────────────────────────────────────────────────────────────
-- MIGRATION — index calendars.user and accounting.bookingID
--
-- Both MyISAM tables had only their id indexed, so every lookup read the
-- whole table:
--   calendars  (290,000 rows)  my-shifts.php, each time crew open their shifts
--              in Crew Hub: 450 ms for that query, now 12 ms
--   accounting (235,000 rows)  get-booking-figures.php: 772 ms, now 168 ms
-- One column each, on purpose: rows still come back in the order they were
-- saved, so a query with no ORDER BY gives the same answer. No data changes.
--
-- Run on TEST (smartst_test) and PROD (smartst_smartstaff) on 23 Dec 2026.
-- Production took 5.4 s and 3.8 s. The dev copy still needs it.
-- ─────────────────────────────────────────────────────────────────────────

ALTER TABLE `calendars`
  ADD INDEX `idx_calendars_user` (`user`);

ALTER TABLE `accounting`
  ADD INDEX `idx_accounting_bookingid` (`bookingID`);

-- ── Rollback (if ever needed) ────────────────────────────────────────────
-- ALTER TABLE `calendars`  DROP INDEX `idx_calendars_user`;
-- ALTER TABLE `accounting` DROP INDEX `idx_accounting_bookingid`;
