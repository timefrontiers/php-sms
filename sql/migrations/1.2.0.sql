-- timefrontiers/php-sms v1.2.0: withheld message content.
-- Run 1.2.0-preflight.sql first, then this file, then 1.2.0-verify.sql.
--
-- One additive, nullable column. Existing rows keep NULL, so their behavior is
-- unchanged. The statement is guarded, so this file may be rerun safely.
-- MySQL/MariaDB DDL commits implicitly; run it on a backed-up copy first.

SET @sms_v12_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms' AND COLUMN_NAME = 'content_withheld_at'),
  'SELECT 1',
  'ALTER TABLE `sms` ADD COLUMN `content_withheld_at` TIMESTAMP(6) NULL DEFAULT NULL AFTER `content_redacted_at`'
);
PREPARE sms_v12_stmt FROM @sms_v12_sql; EXECUTE sms_v12_stmt; DEALLOCATE PREPARE sms_v12_stmt;
