-- the time axis (lesson periods and breaks) of every roosterproject, computed
-- by sync.php from all weeks of the year (config_hash: the settings
-- TIME_AXIS_GROUPS and TIME_AXIS_BREAKS it was computed with)
CREATE TABLE IF NOT EXISTS `time_axes` (
  `sisy_id` int(11) NOT NULL,
  `config_hash` char(32) COLLATE utf8mb4_unicode_ci NOT NULL,
  `axis` mediumtext COLLATE utf8mb4_unicode_ci NOT NULL,
  `time_axis_computed` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`sisy_id`, `config_hash`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
