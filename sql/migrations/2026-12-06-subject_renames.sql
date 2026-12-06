-- how subjects are shown: subject_from is the subject as it is in Zermelo,
-- group_from is how that subject is written in the names of lesgroepen
-- (may be NULL), both are shown as subject_to; this only changes what is
-- shown, searching for the new name (4H.wism3, /wism) also works
CREATE TABLE IF NOT EXISTS `subject_renames` (
  `subject_rename_id` int(11) NOT NULL AUTO_INCREMENT,
  `subject_from` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  `group_from` varchar(64) COLLATE utf8mb4_unicode_ci DEFAULT NULL,
  `subject_to` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL,
  PRIMARY KEY (`subject_rename_id`),
  UNIQUE KEY `subject_from` (`subject_from`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- wism+ (groups 4h.wismp3) and wisn+ (groups 5v.wisnp2) become wism and wisn
INSERT IGNORE INTO `subject_renames` ( `subject_from`, `group_from`, `subject_to` ) VALUES
  ( 'wism+', 'wismp', 'wism' ),
  ( 'wisn+', 'wisnp', 'wisn' );
