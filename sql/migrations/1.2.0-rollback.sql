-- ROLLBACK NOTES AND SCHEMA REVERSAL for timefrontiers/php-sms v1.2.0
--
-- An application rollback to 1.1.x does NOT need the schema reversal. v1.1
-- code ignores `content_withheld_at` (it is not one of its fields). A withheld
-- row replayed under v1.1 compares the request body with the empty stored
-- message and returns SMS_IDEMPOTENCY_CONFLICT. Once the purge has redacted a
-- row, v1.1 skips that comparison and replays the recorded outcome instead.
-- The one unsafe case is a withheld row that is still `pending` (inserted,
-- never claimed) and has already been redacted: v1.1 would claim it on a
-- same-key retry and dispatch the empty stored message. Reconcile pending
-- withheld rows (the report below lists them) before deploying v1.1 code,
-- then leave the column in place.
--
-- Run the schema reversal below only to restore the exact v1.1.0 table shape,
-- for example on a disposable copy or before a full package downgrade:
--   1. pause sends that use store_content => false;
--   2. review the report below, and reconcile every pending, dispatching or
--      unknown withheld row first;
--   3. run the guarded DROP.
--
-- After the column is dropped, withheld rows remain with an empty message but
-- lose their withheld marker. Reapplying 1.2.0.sql cannot restore it; those
-- rows then behave as stored-content rows, so a withheld retry with the same
-- key returns SMS_IDEMPOTENCY_CONFLICT. No body is recovered, because none was
-- stored.

-- The reports and the DROP are guarded, so this file may be rerun safely. Once
-- the column is gone, both reports return empty result sets.
SET @sms_v12_has_column = EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms' AND COLUMN_NAME = 'content_withheld_at');

SET @sms_v12_sql = IF(
  @sms_v12_has_column,
  'SELECT `status`, COUNT(*) AS `withheld_rows` FROM `sms` WHERE `content_withheld_at` IS NOT NULL GROUP BY `status` ORDER BY `status`',
  'SELECT NULL AS `status`, 0 AS `withheld_rows` FROM DUAL WHERE FALSE'
);
PREPARE sms_v12_stmt FROM @sms_v12_sql; EXECUTE sms_v12_stmt; DEALLOCATE PREPARE sms_v12_stmt;

SET @sms_v12_sql = IF(
  @sms_v12_has_column,
  'SELECT `id`, `code`, `provider`, `status`, `reference`, `dispatch_started_at` FROM `sms` WHERE `content_withheld_at` IS NOT NULL AND `status` IN (''pending'', ''dispatching'', ''unknown'') ORDER BY `id`',
  'SELECT NULL AS `id`, NULL AS `code`, NULL AS `provider`, NULL AS `status`, NULL AS `reference`, NULL AS `dispatch_started_at` FROM DUAL WHERE FALSE'
);
PREPARE sms_v12_stmt FROM @sms_v12_sql; EXECUTE sms_v12_stmt; DEALLOCATE PREPARE sms_v12_stmt;

SET @sms_v12_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms' AND COLUMN_NAME = 'content_withheld_at'),
  'ALTER TABLE `sms` DROP COLUMN `content_withheld_at`',
  'SELECT 1'
);
PREPARE sms_v12_stmt FROM @sms_v12_sql; EXECUTE sms_v12_stmt; DEALLOCATE PREPARE sms_v12_stmt;
