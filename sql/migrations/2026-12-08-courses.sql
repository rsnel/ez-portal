-- the real lesgroepen from Zermelo (endpoint courses, partner token): every
-- course with its students and teachers; first/last seen keep track of
-- changes: a member is current if its last_seen equals the course_seen of
-- its course (the time of the last run of courses.php that saw the course)
CREATE TABLE IF NOT EXISTS `courses` (
  `course_id` int(11) NOT NULL AUTO_INCREMENT,
  `sisy_id` int(11) NOT NULL,
  `course_zid` bigint(20) NOT NULL,
  `group_name` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `subject_code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `subject_name` varchar(128) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `year_of_education` int(11) DEFAULT NULL,
  `department_code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `branch_code` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `entity_id` int(11) DEFAULT NULL,
  `course_first_seen` timestamp NOT NULL DEFAULT current_timestamp(),
  `course_seen` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`course_id`),
  UNIQUE KEY `sisy_course` (`sisy_id`, `course_zid`),
  KEY `entity_id` (`entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `course_members` (
  `course_member_id` int(11) NOT NULL AUTO_INCREMENT,
  `course_id` int(11) NOT NULL,
  `entity_id` int(11) NOT NULL,
  `member_role` enum('student','teacher') COLLATE utf8mb4_unicode_ci NOT NULL,
  `involvement` varchar(32) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `relations` varchar(64) COLLATE utf8mb4_unicode_ci NOT NULL DEFAULT '',
  `status_code` int(11) DEFAULT NULL,
  `member_first_seen` timestamp NOT NULL DEFAULT current_timestamp(),
  `member_last_seen` timestamp NOT NULL DEFAULT current_timestamp(),
  PRIMARY KEY (`course_member_id`),
  UNIQUE KEY `course_member` (`course_id`, `entity_id`, `member_role`),
  KEY `entity_id` (`entity_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
