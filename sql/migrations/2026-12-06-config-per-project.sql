-- settings per roosterproject: a row with sisy_id overrides the global row
-- (sisy_id NULL) with the same key for that project; use
-- ./setconfig.php --project SISY_ID KEY VALUE
ALTER TABLE `config`
  ADD COLUMN IF NOT EXISTS `sisy_id` int(11) DEFAULT NULL AFTER `config_id`;
