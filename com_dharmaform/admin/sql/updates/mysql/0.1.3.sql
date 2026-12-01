ALTER TABLE `#__dharmaform_submissions`
  ADD COLUMN `upload_directory` text NULL,
  ADD COLUMN `mx_pending` tinyint unsigned NOT NULL DEFAULT 0,
  ADD COLUMN `notify_after` datetime DEFAULT NULL,
  ADD KEY `idx_notify_after` (`notify_after`);

ALTER TABLE `#__dharmaform_deliveries`
  ADD COLUMN `claimed_at` datetime DEFAULT NULL;

UPDATE `#__dharmaform_deliveries` SET `claimed_at` = `created` WHERE `state` = 0;

UPDATE `#__dharmaform_submissions`
SET `upload_directory` = COALESCE((
  SELECT JSON_UNQUOTE(JSON_EXTRACT(IF(JSON_VALID(`params`), `params`, '{}'), '$.upload_dir'))
  FROM `#__extensions` WHERE `type` = 'component' AND `element` = 'com_dharmaform' LIMIT 1
), '')
WHERE `files` IS NOT NULL AND `files` <> '' AND `files` <> '[]';
