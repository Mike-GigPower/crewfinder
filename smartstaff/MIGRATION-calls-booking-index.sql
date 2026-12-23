-- ─────────────────────────────────────────────────────────────────────────
-- MIGRATION — index calls.bookingID
--
-- calls (MyISAM, about 40,000 rows) had no index on bookingID, so every
-- lookup of a booking's calls read the whole table. get-bookings-calendar.php
-- took 16.5 s for one month and get-bookings-bulk.php 6.5 s for one page.
-- With the index: 129 ms and 50 ms, same answers. No data changes.
--
-- Run on TEST (smartst_test) and PROD (smartst_smartstaff) on 23 Dec 2026.
-- The dev copy still needs it.
-- ─────────────────────────────────────────────────────────────────────────

ALTER TABLE `calls`
  ADD INDEX `idx_calls_booking` (`bookingID`);

-- ── Rollback (if ever needed) ────────────────────────────────────────────
-- ALTER TABLE `calls` DROP INDEX `idx_calls_booking`;
