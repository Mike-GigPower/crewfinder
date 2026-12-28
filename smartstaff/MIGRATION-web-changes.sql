-- MIGRATION-web-changes.sql
-- The log of changes made in SmartStaff from the web GOAT.
-- GOAT 27 project doc: DESIGN-safe-web-writes-v0_1-2026-12-29.
--
-- RUN ON smartst_test FIRST. Only later smartst_smartstaff.
-- Run it BEFORE the PHP is used: without this table every change is refused.
--
-- Written by ops-write-lib.php only. One row per change, put in BEFORE the change
-- is made; `state` then goes from 'started' to 'done' or 'refused'. A row still at
-- 'started' is a change that nobody knows the end of: compare the booking with
-- before_text and after_text.
--
-- `request_id` is unique, so the same request sent twice is done once.
-- `user_id` is users.id, never an EIN. Times are Melbourne local, like the other
-- goat_ tables. InnoDB + utf8mb4 on purpose, as in MIGRATION-paid-elsewhere.sql.

CREATE TABLE IF NOT EXISTS `goat_web_changes` (
	`id`          INT UNSIGNED NOT NULL AUTO_INCREMENT,
	`request_id`  CHAR(36) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
	`created_at`  DATETIME     NOT NULL,
	`user_id`     INT UNSIGNED NOT NULL,
	`action`      VARCHAR(40)  NOT NULL,
	`subject_id`  INT UNSIGNED NOT NULL,
	`before_text` MEDIUMTEXT   NOT NULL,
	`after_text`  MEDIUMTEXT   NOT NULL,
	`state`       VARCHAR(10)  NOT NULL,
	`finished_at` DATETIME     NULL,
	PRIMARY KEY (`id`),
	UNIQUE KEY `request` (`request_id`),
	KEY `subject` (`action`, `subject_id`),
	CONSTRAINT `chk_gwc_state` CHECK (`state` IN ('started', 'done', 'refused'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- CHECK (expect one row: InnoDB, utf8mb4_unicode_ci)
-- SELECT TABLE_NAME, ENGINE, TABLE_COLLATION FROM information_schema.TABLES
--  WHERE TABLE_SCHEMA = 'smartst_test' AND TABLE_NAME = 'goat_web_changes';
