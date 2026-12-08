-- versions of the real groups (courses): every run of courses.php in which
-- at least one membership changes (joined, left, other involvement,
-- relations or status) makes a new version of the roosterproject; a
-- membership row is valid from member_version_created up to (not
-- including) member_version_deleted (2147483647: still valid), like the
-- rows of log and participations; the version columns hold the
-- cversion_id (it only grows, so it works as a version number)
CREATE TABLE IF NOT EXISTS `course_versions` (
  `cversion_id` int(11) NOT NULL AUTO_INCREMENT,
  `sisy_id` int(11) NOT NULL,
  `cversion_created` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`cversion_id`),
  KEY `sisy_id` (`sisy_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- the memberships of the first runs (without versions) are fetched again
DELETE FROM `course_members`;
ALTER TABLE `course_members`
  DROP INDEX IF EXISTS `course_member`,
  ADD COLUMN IF NOT EXISTS `member_version_created` int(11) NOT NULL DEFAULT 0 AFTER `status_code`,
  ADD COLUMN IF NOT EXISTS `member_version_deleted` int(11) NOT NULL DEFAULT 2147483647 AFTER `member_version_created`,
  ADD KEY IF NOT EXISTS `course_version` (`course_id`, `member_version_deleted`);

-- estimated groups can now also come from a version of the real groups:
-- then cversion_id is set and pversion_id is NULL
ALTER TABLE `estgrps`
  MODIFY `pversion_id` int(11) DEFAULT NULL,
  ADD COLUMN IF NOT EXISTS `cversion_id` int(11) DEFAULT NULL,
  ADD UNIQUE KEY IF NOT EXISTS `cversion_id` (`cversion_id`);
