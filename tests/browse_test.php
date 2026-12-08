<?php
// smoke test of the info pages with stub database functions (no database needed)
// usage: php tests/browse_test.php overview|sisy|week|entity [CATEGORIE|PERSOON] > /tmp/info.html
error_reporting(E_ALL);
set_error_handler(function ($no, $str, $file, $line) { fwrite(STDERR, "PHP: $str (line $line)\n"); });
$_SERVER['EZ_PORTAL_INSTITUTION'] = 'ovc'; $_SERVER['HTTP_HOST'] = 'x'; $_SERVER['PHP_SELF'] = '/ovc/browse.php';
date_default_timezone_set('Europe/Amsterdam');
function fatal($s) { fwrite(STDERR, "fatal: $s\n"); exit(1); }
function htmlenc($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function dereference($a, $k) { if (!array_key_exists($k, $a)) fatal("no $k"); return $a[$k]; }
function config($k) { return ($k == 'TEACHERS_UPPERCASE' || $k == 'GROUPS_UPPERCASE') ? 'true' : 'TRUE'; }
function html_start($t = '', $s = '') { echo("<html><head><link rel=stylesheet href=".dirname(__FILE__)."/../css/style.css></head><body><div class=container>\n"); }
function html_end() { echo("</div></body></html>\n"); }
$common = file_get_contents(dirname(__FILE__).'/../common.php');
preg_match('/function isodayname.*?\n}\n/s', $common, $m); eval($m[0]);
preg_match('/function canViewProjectSchedules.*?\nfunction canViewOwn/s', $common, $m); eval(substr($m[0], 0, -strlen("\nfunction canViewOwn")));
preg_match('/function canViewProjectNames.*?\n}\n/s', $common, $m); eval($m[0]);
preg_match('/function display_teacher.*?\n}\n/s', $common, $m); eval($m[0]);
preg_match('/function display_group.*?\n}\n/s', $common, $m); eval($m[0]);
foreach (array('subject_renames', 'subject_spelling', 'subject_base', 'group_subject_base', 'split_group', 'display_subject', 'stored_name_candidates') as $fn) { preg_match('/\nfunction '.$fn.'\(.*?\n}\n/s', $common, $m); eval($m[0]); }
function config_project($sisy_id) {} // settings per project: not tested here
function get_access_info() { return array('isStudent' => 0, 'isEmployee' => 1, 'entity_name' => 'snel'); }
$sisy = array('sisy_id' => 2, 'sisy_zid' => 7, 'sisy_year' => 2026, 'sisy_school' => 'OVC', 'sisy_project' => 'ovc 2026-2027',
	'sisy_archived' => 0, 'studentCanViewOwnSchedule' => 1, 'studentCanViewProjectSchedules' => 1, 'studentCanViewProjectNames' => 0,
	'employeeCanViewOwnSchedule' => 1, 'employeeCanViewProjectSchedules' => 1);
$user = array('user_id' => 1, 'entity_id' => 5, 'firstName' => 'Rik', 'prefix' => '', 'lastName' => 'Snel', 'isStudent' => 0, 'isEmployee' => 1,
	'isFamilyMember' => 0, 'isSchoolScheduler' => 0, 'isSchoolLeader' => 0, 'isStudentAdministrator' => 0, 'isTeamLeader' => 0,
	'isSectionLeader' => 1, 'isMentor' => 1, 'isParentTeacherNightScheduler' => 0, 'isDean' => 0);
function db_all_assoc($q) {
	global $sisy, $user;
	if (strpos($q, 'n_synced')) return array($sisy + array('n_weeks' => 50, 'n_synced' => 4, 'branches' => 'OVC'),
		array_merge($sisy, array('sisy_id' => 1, 'sisy_year' => 2019, 'sisy_archived' => 1, 'studentCanViewProjectSchedules' => 0, 'employeeCanViewProjectSchedules' => 0, 'n_weeks' => 52, 'n_synced' => 30, 'branches' => 'OVC')));
	if (strpos($q, 'FROM weeks w')) return array(array('week_id' => 10, 'year' => 2026, 'week' => 50, 'monday' => mktime(0,0,0,12,7,2026), 'ma' => 1, 'di' => 1, 'wo' => 0, 'do' => 1, 'vr' => 1, 'last_sync' => 'wk49zo11:54', 'rv' => 2, 'rtype' => 'week', 'pv' => 1));
	if (strpos($q, 'FROM holidays')) return array(array('holiday_name' => 'Kerstvakantie', 'holiday_start' => '2026-12-19', 'holiday_end' => '2027-01-03'));
	if (strpos($q, "'CATEGORIE'")) return array(
		array('cat_id' => 3, 'cat_name' => '6V', 'entity_id' => 20, 'entity_name' => '6V1', 'entity_type' => 'STAMKLAS'),
		array('cat_id' => 3, 'cat_name' => '6V', 'entity_id' => 21, 'entity_name' => '6V.wisB1', 'entity_type' => 'LESGROEP'),
		array('cat_id' => 4, 'cat_name' => '5H', 'entity_id' => NULL, 'entity_name' => NULL, 'entity_type' => NULL));
	if (strpos($q, 'u.isEmployee')) return array(array('entity_id' => 5, 'entity_name' => 'snel') + $user);
	if (strpos($q, 'u.isStudent')) return array(array('entity_id' => 6, 'entity_name' => '12345') + array_merge($user, array('firstName' => 'Jan', 'isStudent' => 1, 'isEmployee' => 0)),
		array('entity_id' => 9, 'entity_name' => '23456') + array_merge($user, array('firstName' => 'Piet', 'isStudent' => 1, 'isEmployee' => 0)),
		array('entity_id' => 11, 'entity_name' => '34567') + array_merge($user, array('firstName' => 'Kees', 'isStudent' => 1, 'isEmployee' => 0)));
	if (strpos($q, "'LOKAAL'")) return array(array('entity_id' => 7, 'entity_name' => '153'));
	if (strpos($q, "'VAK'")) return array(array('entity_id' => 8, 'entity_name' => '/wisb'));
	if (strpos($q, 'FROM roosters WHERE')) return array(
		array('rooster_id' => 1, 'last_modified' => 'wk49vr11:31', 'rooster_type' => 'basis', 'rooster_ok' => 1, 'estgrps_id' => NULL, 'estgrps_comment' => ''),
		array('rooster_id' => 2, 'last_modified' => 'wk49za09:00', 'rooster_type' => 'week', 'rooster_ok' => 1, 'estgrps_id' => 3, 'estgrps_comment' => 'Informatie over de groepen X is niet beschikbaar.'));
	if (strpos($q, 'FROM pversions WHERE')) return array(array('pversion_id' => 1, 'last_modified' => 'wk49vr11:31', 'pversion_ok' => 1));
	if (strpos($q, 'GROUP BY appointment_state')) return array(array('appointment_state' => 'normal', 'appointment_new' => 0, 'n' => 300), array('appointment_state' => 'cancelled', 'appointment_new' => 1, 'n' => 2));
	if (strpos($q, 'change_description')) return array(array('appointment_state' => 'cancelled', 'appointment_new' => 0, 'appointment_changed' => '',
		'appointment_instance_zid' => 77, 'appointment_zid' => 101, 'change_description' => 'Uitval', 'appointment_day' => 1, 'start' => 59400, 'duration' => 3000, 'slot' => 9,
		'groups' => '4H.re1', 'subjects' => 're', 'teachers' => 'woll', 'locations' => '153'),
		array('appointment_state' => 'normal', 'appointment_new' => 0, 'appointment_changed' => 'time,teacher',
		'appointment_instance_zid' => 78, 'appointment_zid' => 111, 'change_description' => NULL, 'appointment_day' => 3, 'start' => 59400, 'duration' => 3000, 'slot' => 0,
		'groups' => '', 'subjects' => 'act', 'teachers' => 'kora,snel', 'locations' => ''));
	// courses.php
	if (strpos($q, 'FIND_IN_SET(g.entity_type')) return array(
		array('grp' => '6V1', 'student' => 6), array('grp' => '5V1', 'student' => 9),
		array('grp' => '5v.wisb1', 'student' => 1), array('grp' => '5v.gs1', 'student' => 2));
	if (strpos($q, "tm.member_role = 'teacher'")) return array(
		array('sisy_id' => 2, 'group_name' => '6v.wisb1', 'subject_code' => 'wisb', 'subject_name' => 'wiskunde B',
			'year_of_education' => 6, 'entity_name' => '6v.wisb1', 'member_role' => 'student',
			'involvement' => 'mandatory', 'relations' => '', 'teachers' => 'snel'),
		array('sisy_id' => 2, 'group_name' => '6v.xx', 'subject_code' => 'xx', 'subject_name' => '',
			'year_of_education' => 6, 'entity_name' => NULL, 'member_role' => 'student',
			'involvement' => 'exemption', 'relations' => '', 'teachers' => NULL));
	// history of a group: version 1 (first), 2: 99999 joined, 3: 12345 exemption
	if (strpos($q, 'member_version_created, m.member_version_deleted')) return array(
		array('member_version_created' => 1, 'member_version_deleted' => 3, 'involvement' => 'mandatory',
			'entity_id' => 6, 'entity_name' => '12345', 'firstName' => 'Jan', 'prefix' => 'de', 'lastName' => 'Vries'),
		array('member_version_created' => 3, 'member_version_deleted' => 2147483647, 'involvement' => 'exemption',
			'entity_id' => 6, 'entity_name' => '12345', 'firstName' => 'Jan', 'prefix' => 'de', 'lastName' => 'Vries'),
		array('member_version_created' => 2, 'member_version_deleted' => 2147483647, 'involvement' => 'guest',
			'entity_id' => 7, 'entity_name' => '99999', 'firstName' => 'Piet', 'prefix' => '', 'lastName' => 'Puk'),
		array('member_version_created' => 1, 'member_version_deleted' => 2, 'involvement' => 'mandatory',
			'entity_id' => 8, 'entity_name' => '88888', 'firstName' => 'Kees', 'prefix' => '', 'lastName' => 'Bol'));
	if (strpos($q, 'LEFT JOIN users AS u')) return array(
		array('sisy_id' => 2, 'subject_code' => 'wisb', 'subject_name' => 'wiskunde B', 'member_role' => 'teacher',
			'involvement' => 'regular', 'relations' => 'mentor', 'entity_id' => 5, 'entity_name' => 'snel',
			'firstName' => 'Rik', 'prefix' => '', 'lastName' => 'Snel'),
		array('sisy_id' => 2, 'subject_code' => 'wisb', 'subject_name' => 'wiskunde B', 'member_role' => 'student',
			'involvement' => 'mandatory', 'relations' => '', 'entity_id' => 6, 'entity_name' => '12345',
			'firstName' => 'Jan', 'prefix' => 'de', 'lastName' => 'Vries'),
		array('sisy_id' => 2, 'subject_code' => 'wisb', 'subject_name' => 'wiskunde B', 'member_role' => 'student',
			'involvement' => 'guest', 'relations' => '', 'entity_id' => 7, 'entity_name' => '99999',
			'firstName' => NULL, 'prefix' => NULL, 'lastName' => NULL));
	// clusterlijnen: slots of lesgroepen in 4 weeks, and students
	if (strpos($q, 'grp, a.appointment_day d')) {
		$rows = array();
		$plan = array('5V' => array('5v.wisb1' => array(array(1, 3), array(2, 5), array(4, 2)),
			'5v.gs1' => array(array(1, 3), array(2, 5)), '5v.nat1' => array(array(1, 4), array(3, 1), array(5, 6)),
			'5v.econ1' => array(array(1, 4), array(3, 1), array(5, 6))),
			'4H' => array('4h.wisa1' => array(array(2, 2), array(3, 3)), '4h.ges1' => array(array(2, 2), array(3, 3), array(4, 0))));
		foreach ($plan as $cat => $groups) foreach ($groups as $g => $slots) foreach ($slots as $sl)
			$rows[] = array('cat' => $cat, 'grp' => $g, 'd' => $sl[0], 'u' => $sl[1], 't' => $sl[1] ? 30000 + 2400*$sl[1] : 51000, 'n' => 4);
		return $rows;
	}
	if (strpos($q, 'st.entity_id student')) return array(
		array('grp' => '5v.wisb1', 'student' => 1), array('grp' => '5v.gs1', 'student' => 2),
		array('grp' => '5v.nat1', 'student' => 1), array('grp' => '5v.econ1', 'student' => 2));
	if (strpos($q, 'first_yw')) { $now = 100*(int)date('o') + (int)date('W'); return array(
		array('sisy_id' => 2, 'entity_id' => 20, 'entity_name' => '6V1', 'entity_type' => 'STAMKLAS', 'first_yw' => $now - 10, 'last_yw' => $now + 20, 'n_weeks' => 12, 'n_lessons' => 30, 'n_solo' => 30, 'subjects' => 'men'),
		array('sisy_id' => 2, 'entity_id' => 21, 'entity_name' => '6V.wisB1', 'entity_type' => 'LESGROEP', 'first_yw' => $now - 10, 'last_yw' => $now - 3, 'n_weeks' => 7, 'n_lessons' => 28, 'n_solo' => 28, 'subjects' => 'wisB'),
		array('sisy_id' => 2, 'entity_id' => 22, 'entity_name' => '6V2', 'entity_type' => 'STAMKLAS', 'first_yw' => $now + 2, 'last_yw' => $now + 2, 'n_weeks' => 1, 'n_lessons' => 1, 'n_solo' => 0, 'subjects' => NULL),
		array('sisy_id' => 1, 'entity_id' => 23, 'entity_name' => '5V1', 'entity_type' => 'STAMKLAS', 'first_yw' => 201935, 'last_yw' => 202026, 'n_weeks' => 35, 'n_lessons' => 70, 'n_solo' => 70, 'subjects' => 'men,lo'));
	}
	if (strpos($q, 'COUNT(*) n') && strpos($q, 'STAMKLAS')) return array(
		array('entity_id' => 6, 'entity_name' => '6V1', 'n' => 30),
		array('entity_id' => 6, 'entity_name' => '6V2', 'n' => 4),
		array('entity_id' => 9, 'entity_name' => '5H1', 'n' => 12),
		array('entity_id' => 9, 'entity_name' => '5H2', 'n' => 12));
	if (strpos($q, 'FROM entity_zids AS z') && strpos($q, 'parent_name')) return array($sisy + array('entitiy_zid_id' => 1, 'entity_id' => 3, 'entity_zid' => 999, 'parent_entity_id' => NULL, 'bos_id' => 1, 'bos_name' => 'OVC', 'parent_id' => NULL, 'parent_name' => NULL));
	if (strpos($q, 'z.parent_entity_id = ?')) return array(array('entity_id' => 20, 'entity_name' => '6V1', 'entity_type' => 'STAMKLAS', 'sisy_project' => 'ovc', 'sisy_year' => 2026));
	fwrite(STDERR, "unknown query: $q\n"); return array();
}
// STAMKLAS_SOURCE=est uses estimated groups, otherwise the fallback from lessons
function db_single_field($q) {
	// COURSES=1: the tables of courses.php exist and have data
	if (strpos($q, 'information_schema') && strpos($q, 'course_versions')) return getenv('COURSES') ? 1 : 0;
	if (strpos($q, 'COUNT(*) FROM course_versions')) return getenv('COURSES') ? 3 : 0;
	if (strpos($q, 'MAX(course_seen)')) return 'wk50di16:40';
	if (strpos($q, 'information_schema')) return 0; // no subject_renames table
	if (strpos($q, 'MAX(estgrps_id)')) return getenv('STAMKLAS_SOURCE') == 'est' ? 3 : NULL;
	fwrite(STDERR, "unknown field: $q\n"); return NULL;
}
function db_all_assoc_rekey($q) {
	if (strpos($q, "COUNT(DISTINCT w.week_id)\n")) return array('5v.wisb1' => 4, '5v.gs1' => 4, '5v.nat1' => 4, '5v.econ1' => 4, '4h.wisa1' => 4, '4h.ges1' => 4);
	if (strpos($q, 'FROM estgrp2ppl')) return array(6 => '6V1');
	if (strpos($q, 'FROM course_versions WHERE sisy_id')) return array(1 => array('created' => 'wk49ma08:00'),
		2 => array('created' => 'wk49wo08:00'), 3 => array('created' => 'wk50di16:40'));
	if (strpos($q, 'GROUP BY entity_type')) return array('PERSOON' => 2000, 'LOKAAL' => 80);
	return array(1 => 300, 2 => 5, 2147483647 => 295);
}
function db_single_row($q) {
	global $sisy, $user;
	if (strpos($q, 'FROM estgrps')) return array('year' => 2026, 'week' => 49);
	if (strpos($q, 'JOIN roosters USING (week_id)')) return array('week_id' => 10, 'year' => 2026, 'week' => 50);
	if (strpos($q, 'log_rows')) return array('log_rows' => 1, 'appointments' => 2, 'participations' => 3, 'roosters' => 4, 'last_sync' => 'wk49zo11:54');
	if (strpos($q, 'FROM sisys WHERE')) return $sisy;
	if (strpos($q, 'FROM weeks JOIN sisys')) return $sisy + array('week_id' => 10, 'year' => 2026, 'week' => 50, 'monday' => mktime(0,0,0,12,7,2026), 'ma' => 1, 'di' => 1, 'wo' => 1, 'do' => 1, 'vr' => 0, 'last_sync' => 'wk49');
	if (strpos($q, 'FROM entities WHERE')) return array('entity_id' => 3, 'entity_name' => $GLOBALS['etype'] == 'PERSOON' ? 'snel' : ($GLOBALS['etype'] == 'LESGROEP' ? '6v.wisb1' : '6V'), 'entity_type' => $GLOBALS['etype'], 'entity_visible' => 1);
	if (strpos($q, 'FROM users WHERE')) return getenv('AS_STUDENT') ? array_merge($user, array('isStudent' => 1, 'isEmployee' => 0)) : $user;
	fwrite(STDERR, "unknown single: $q\n"); return NULL;
}
$src = file_get_contents(dirname(__FILE__).'/../browse.php');
$src = str_replace(array("require_once('common.php');", "require_once('html.php');"), '', $src);
$src = str_replace("require_once('clusters.php');", "require_once('".dirname(__FILE__)."/../clusters.php');", $src);
$src = substr($src, 0, strpos($src, "if (isset(\$_GET['sisy']))"));
eval('?>'.$src);
$page = $argv[1]; $GLOBALS['etype'] = isset($argv[2]) ? $argv[2] : 'CATEGORIE';
if ($page == 'overview') page_overview();
else if ($page == 'sisy') page_sisy(2);
else if ($page == 'week') page_week(10);
else page_entity(3);
