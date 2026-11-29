-- Verification for timefrontiers/php-sms v1.2.0. Every count must be zero.

SELECT COUNT(*) AS `missing_content_withheld_at`
FROM (
  SELECT 1
  WHERE NOT EXISTS (
    SELECT 1
    FROM information_schema.COLUMNS
    WHERE `TABLE_SCHEMA` = DATABASE()
      AND `TABLE_NAME` = 'sms'
      AND `COLUMN_NAME` = 'content_withheld_at'
  )
) AS `missing`;

-- The column must be TIMESTAMP(6), nullable, default NULL (MariaDB reports a
-- NULL default as the string 'NULL'), placed directly after content_redacted_at.
SELECT COUNT(*) AS `content_withheld_at_shape_mismatch`
FROM information_schema.COLUMNS AS `withheld`
JOIN information_schema.COLUMNS AS `redacted`
  ON `redacted`.`TABLE_SCHEMA` = `withheld`.`TABLE_SCHEMA`
 AND `redacted`.`TABLE_NAME` = `withheld`.`TABLE_NAME`
 AND `redacted`.`COLUMN_NAME` = 'content_redacted_at'
WHERE `withheld`.`TABLE_SCHEMA` = DATABASE()
  AND `withheld`.`TABLE_NAME` = 'sms'
  AND `withheld`.`COLUMN_NAME` = 'content_withheld_at'
  AND (
    LOWER(`withheld`.`COLUMN_TYPE`) <> 'timestamp(6)'
    OR `withheld`.`IS_NULLABLE` <> 'YES'
    OR COALESCE(`withheld`.`COLUMN_DEFAULT`, 'NULL') <> 'NULL'
    OR `withheld`.`ORDINAL_POSITION` <> `redacted`.`ORDINAL_POSITION` + 1
  );

-- A withheld row never stores a body. Guarded so a missing column is reported
-- by the first count above instead of aborting this file.
SET @sms_v12_sql = IF(
  EXISTS (SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'sms' AND COLUMN_NAME = 'content_withheld_at'),
  'SELECT COUNT(*) AS `withheld_rows_with_stored_message` FROM `sms` WHERE `content_withheld_at` IS NOT NULL AND `message` <> ''''',
  'SELECT 0 AS `withheld_rows_with_stored_message`'
);
PREPARE sms_v12_stmt FROM @sms_v12_sql; EXECUTE sms_v12_stmt; DEALLOCATE PREPARE sms_v12_stmt;

SHOW CREATE TABLE `sms`;
