-- Read-only preflight for timefrontiers/php-sms v1.2.0.
-- Run against the database that holds the v1.1.0 `sms` table.
-- The first result set must be empty. The second shows whether 1.2.0.sql has
-- already been applied; an empty result means it has not.

SELECT `expected`.`column_name` AS `missing_v11_column`
FROM (
  SELECT 'idempotency_key_hash' AS `column_name`
  UNION ALL SELECT 'version'
  UNION ALL SELECT 'content_expires_at'
  UNION ALL SELECT 'content_redacted_at'
) AS `expected`
LEFT JOIN information_schema.COLUMNS AS `actual`
  ON `actual`.`TABLE_SCHEMA` = DATABASE()
 AND `actual`.`TABLE_NAME` = 'sms'
 AND `actual`.`COLUMN_NAME` = `expected`.`column_name`
WHERE `actual`.`COLUMN_NAME` IS NULL;

SELECT `COLUMN_NAME`, `COLUMN_TYPE`, `IS_NULLABLE`, `COLUMN_DEFAULT`, `ORDINAL_POSITION`
FROM information_schema.COLUMNS
WHERE `TABLE_SCHEMA` = DATABASE()
  AND `TABLE_NAME` = 'sms'
  AND `COLUMN_NAME` = 'content_withheld_at';

SELECT COUNT(*) AS `sms_rows` FROM `sms`;
