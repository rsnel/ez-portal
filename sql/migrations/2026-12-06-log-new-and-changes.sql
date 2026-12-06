-- store 'new' and the change information of every appointment version
-- explicitly (the API docs say the field 'new' should not be used anymore,
-- and an extra appointment can also be cancelled or replaced)
ALTER TABLE `log`
  ADD COLUMN IF NOT EXISTS `appointment_new` tinyint(1) NOT NULL DEFAULT 0 AFTER `appointment_state`,
  ADD COLUMN IF NOT EXISTS `appointment_changed` set('time','location','teacher','group')
    COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '' AFTER `appointment_new`,
  ADD COLUMN IF NOT EXISTS `change_text_id` int(11) DEFAULT NULL AFTER `appointment_changed`;

-- existing rows: 'new' was only stored in the state, the change description
-- was not requested (empty), so the next sync only sees real changes
INSERT INTO `texts` ( `text` )
  SELECT '' FROM DUAL WHERE NOT EXISTS ( SELECT 1 FROM `texts` WHERE `text` = '' );
UPDATE `log` SET `appointment_new` = 1 WHERE `appointment_state` = 'new';
UPDATE `log` SET `change_text_id` = ( SELECT MIN(`text_id`) FROM `texts` WHERE `text` = '' )
  WHERE `change_text_id` IS NULL;
