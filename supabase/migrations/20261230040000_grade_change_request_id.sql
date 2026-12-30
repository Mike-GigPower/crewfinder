-- Change pay grade from the web GOAT (GOAT 27, DESIGN-web-pay-grade, section 12).
--
-- The web GOAT can send the same change twice when an answer is lost. request_id is the
-- number it gives each change, and unique means the database itself refuses a second row.
-- Rows from the desktop have none: any number of nulls are allowed.
--
-- Additive only. grade-change-log never mentions this column and carries on as it is.
-- Run it before goat-web-write is asked to log a grade change; until then that one job
-- answers "read" and adds nothing.

alter table public.grade_change_log add column request_id uuid unique;
