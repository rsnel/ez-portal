<?php
// the data of the stub database (tests/stub/db.php): two weeks (50 and 51
// of 2026) of roosterproject 2 with the lessons of tests/fixture_lessons.php,
// a teacher (snel, cookie tok-snel) and a student (12345, cookie tok-12345);
// queries that are not known are reported on stderr (UNHANDLED) and give
// an empty answer, so that a test sees them

require(dirname(__FILE__).'/../fixture_lessons.php');

$stub_monday = mktime(0, 0, 0, 12, 7, 2026);
$stub_weeks = array(
	10 => array('week_id' => 10, 'year' => 2026, 'week' => 50, 'monday' => $stub_monday),
	11 => array('week_id' => 11, 'year' => 2026, 'week' => 51, 'monday' => $stub_monday + 7*86400));

// entity_id => array(name, type, isEmployee, isStudent, firstName, prefix, lastName, parent)
$stub_entities = array(
	1 => array('snel', 'PERSOON', 1, 0, 'Rik', '', 'Snel'),
	2 => array('woll', 'PERSOON', 1, 0, 'W', '', 'Wol'),
	3 => array('kora', 'PERSOON', 1, 0, 'K', '', 'Kor'),
	4 => array('153', 'LOKAAL'), 5 => array('234', 'LOKAAL'), 6 => array('236', 'LOKAAL'), 7 => array('106', 'LOKAAL'),
	10 => array('12345', 'PERSOON', 0, 1, 'Jan', 'de', 'Vries'),
	11 => array('12346', 'PERSOON', 0, 1, 'Piet', '', 'Puk'),
	12 => array('12347', 'PERSOON', 0, 1, 'Kees', '', 'Bol'),
	20 => array('6v.wisnp1', 'LESGROEP'), 21 => array('5h.wisb1', 'LESGROEP'),
	22 => array('4h.re1', 'LESGROEP'), 25 => array('5v.wisnp1', 'LESGROEP'),
	23 => array('5v1', 'STAMKLAS'), 24 => array('3a1', 'STAMKLAS'),
	30 => array('6V', 'CATEGORIE'),
	40 => array('wi', 'VAK'));
// students of the groups (also the basisgroepen: egrp 100 + entity_id)
$stub_members = array(20 => array(10, 11), 21 => array(11, 12), 22 => array(10), 25 => array(10, 12),
	23 => array(10, 11, 12), 24 => array());
// courses (COURSES=1): group entity => array(array(subject, teacher), ...)
$stub_courses = array(20 => array(array('wisB', 1)), 21 => array(array('wisB', 2)), 22 => array(array('re', 3)),
	25 => array(array('wisB', 1)), 23 => array(array('ne', 2), array('lo', 3)));
$stub_access = array('tok-snel' => array(1, 1), 'tok-12345' => array(2, 10));

function stub_entity_row($id) {
	global $stub_entities;
	$e = $stub_entities[$id];
	return array('entity_id' => $id, 'entity_name' => $e[0], 'entity_type' => $e[1], 'entity_visible' => 1);
}
function stub_user_row($id) {
	global $stub_entities;
	$e = $stub_entities[$id];
	return array('entity_id' => $id, 'isEmployee' => $e[2], 'isStudent' => $e[3], 'isFamilyMember' => 0,
		'firstName' => $e[4], 'prefix' => $e[5], 'lastName' => $e[6]);
}
function stub_id($name) {
	global $stub_entities;
	foreach ($stub_entities as $id => $e) if (strtolower($e[0]) == strtolower($name)) return $id;
	return NULL;
}
function stub_names($ids) {
	global $stub_entities;
	$out = array();
	foreach (explode(',', $ids) as $id) if (isset($stub_entities[trim($id)])) $out[] = $stub_entities[trim($id)][0];
	return $out;
}
// the egrp of the students of a lesson: of its first group
function stub_egrp($groups) {
	$id = stub_id(explode(',', $groups)[0]);
	return $id ? 100 + $id : 1;
}
function stub_egrp_members($egrp) {
	global $stub_members;
	return isset($stub_members[$egrp - 100]) ? $stub_members[$egrp - 100] : array();
}
function stub_has($list, $names) {
	foreach (explode(',', strtolower($list)) as $x) if (in_array($x, array_map('strtolower', $names))) return true;
	return false;
}

// the rows of master_query for the entities in the query
function stub_master($q) {
	global $data;
	$rows = array();
	$kind = NULL; $ids = NULL;
	if (preg_match('/(teachers|locations|groups|subjects)2week\.entity_id IN \( ([0-9,]+) \)/', $q, $m)) {
		$kind = $m[1]; $ids = $m[2];
	} else if (preg_match('/base\.entity_id IN \( ([0-9,]+) \)/', $q, $m)) {
		$kind = 'students'; $ids = $m[1];
	}
	foreach ($data as $id => $row) {
		$row['f_base_students_egrp_id'] = $row['f_week_students_egrp_id'] = stub_egrp($row['f_groups']);
		$row['f_base_match'] = $row['f_week_match'] = 1;
		if ($kind == 'students') {
			$members = stub_egrp_members($row['f_base_students_egrp_id']);
			$hit = count(array_intersect($members, explode(',', $ids))) > 0;
			if (!$hit) continue;
		} else if ($kind) {
			if (!stub_has($row['f_'.$kind], stub_names($ids))) continue;
		}
		$rows[] = array('f_id' => $id) + $row;
	}
	return $rows;
}

function stub_db($kind, $q, $args) {
	global $stub_weeks, $stub_entities, $stub_access, $stub_members;
	$q1 = preg_replace('/\s+/', ' ', $q);
	$has = function ($s) use ($q1) { return strpos($q1, $s) !== false; };

	if ($kind == 'exec') return 0;
	if ($has('information_schema')) return (getenv('COURSES') && ($has("'course") || $has("'cversion_id'"))) ? 1 : 0;
	if ($has('SELECT config_key, config_value FROM config')) return array();
	if ($has('FROM access JOIN entities USING (entity_id) JOIN users')) {
		foreach ($stub_access as $tok => $a) {
			if (($has('access_token = ?') && $args[0] === $tok) || ($has('access_id = ?') && $args[0] == $a[0]))
				return array('access_id' => $a[0], 'access_token' => $tok) + stub_entity_row($a[1]) + stub_user_row($a[1]);
		}
		return NULL;
	}
	if ($has('FROM weeks JOIN ( SELECT DISTINCT week_id FROM roosters') && $has('ORDER BY year, week') && $kind == 'all') {
		$out = array();
		foreach ($stub_weeks as $w) $out[] = array('week_id' => $w['week_id'], 'year' => $w['year'], 'week' => $w['week'],
			'sisy_id' => 2, 'sisy_school' => 'OVC', 'sisy_project' => 'OVC 2026-2027',
			'monday_unix_timestamp' => $w['monday'], 'last_sync' => 'wk50wo09:55',
			'studentCanViewOwnSchedule' => 1, 'studentCanViewProjectSchedules' => 1,
			'studentCanViewProjectNames' => getenv('STUDENT_NAMES') ? 1 : 0,
			'employeeCanViewOwnSchedule' => 1, 'employeeCanViewProjectSchedules' => 1);
		return $out;
	}
	if ($has('AND ( year > ? OR ( year = ? AND week >= ? ) )')) return 10;
	if ($has('SELECT version, WKTM(last_modified) last_modified, rooster_id')) return array('version' => 3, 'last_modified' => 'wk49vr16:00', 'rooster_id' => 100 + $args[0]);
	if ($has('SELECT rooster_type, estgrps_id, estgrps_comment FROM roosters')) return array('rooster_type' => 'week', 'estgrps_id' => 4, 'estgrps_comment' => '');
	if ($has('SELECT pversion_id FROM roosters JOIN estgrps')) return 5;
	if ($has('FROM pversions JOIN weeks USING (week_id)')) return array('week' => 49, 'version' => 1, 'last_modified' => 'wk48vr16:00');
	if ($has('SELECT version, WKTM(last_modified) last_modified FROM ( SELECT COUNT(pversion_id)')) return array('version' => 2, 'last_modified' => 'wk49vr16:00');
	if ($has('SELECT COUNT(bos_id) FROM boss')) return 1;
	if ($has('SELECT bos_id FROM boss')) return 7;
	if ($has("SELECT egrp_id FROM egrps WHERE egrp = ''")) return 1;
	if ($has('SELECT * FROM entities WHERE entity_name = ?')) {
		$id = stub_id($args[0]);
		return $id ? stub_entity_row($id) : NULL;
	}
	if ($has('SELECT * FROM users WHERE entity_id = ?')) return stub_user_row($args[0]);
	if ($has('FROM log AS f_l JOIN appointments AS f_a')) return stub_master($q1);
	// lln_query: the students of groups
	if ($has('FROM estgrp2ppl AS ep JOIN entities2egrps AS e2e ON e2e.egrp_id = ep.egrp_id WHERE ep.estgrps_id = ? AND ep.entity_id IN')) {
		preg_match('/ep\.entity_id IN \( ([0-9,]+) \)/', $q1, $m);
		$out = array();
		foreach (explode(',', $m[1]) as $g) if (isset($stub_members[$g])) $out = array_merge($out, $stub_members[$g]);
		return implode(',', array_unique($out));
	}
	if ($has('SELECT GROUP_CONCAT(students_egrp_id)') || ($has('appointments2groups') && $kind == 'field')) return '';
	// the time axis: the times of the lesson periods
	if ($has('a.appointment_timeSlot u, TIME_TO_SEC(a.appointment_time) t')) {
		$slot = array(1 => '8:30', '9:10', '9:50', '10:50', '11:30', '12:10', '13:20', '14:10', '14:50', '15:30');
		$rows = array();
		foreach ($slot as $u => $hm) {
			list($h, $mi) = explode(':', $hm);
			$rows[] = array('u' => $u, 't' => 3600*$h + 60*$mi, 'd' => 2400, 'groups' => '5v1', 'n' => 10);
		}
		return $rows;
	}
	// student_groups_html: groups of students in the basisgroepen
	if ($has('SELECT s.entity_name student, g.entity_name grp, g.entity_type FROM estgrp2ppl')) {
		preg_match('/e2e\.entity_id IN \( ([0-9,]+) \)/', $q1, $m);
		$out = array();
		foreach (explode(',', $m[1]) as $s) foreach ($stub_members as $g => $ms) if (in_array($s, $ms))
			$out[] = array('student' => $stub_entities[$s][0], 'grp' => $stub_entities[$g][0], 'entity_type' => $stub_entities[$g][1]);
		return $out;
	}
	// search.php
	if ($has('FROM entities AS e JOIN entity_zids AS z')) {
		$like = strtolower(trim($args[1], '%'));
		$out = array();
		foreach ($stub_entities as $id => $e) {
			$full = isset($e[4]) ? strtolower(trim("$e[4] $e[5] $e[6]")) : '';
			$byname = $full != '' && strpos($full, $like) !== false && (!empty($e[2]) || $args[2]);
			if (strpos(strtolower($e[0]), $like) === false && !$byname) continue;
			$out[] = array('entity_name' => $e[0], 'entity_type' => $e[1], 'isStudent' => isset($e[3]) ? $e[3] : NULL,
				'isEmployee' => isset($e[2]) ? $e[2] : NULL, 'firstName' => isset($e[4]) ? $e[4] : NULL,
				'prefix' => isset($e[5]) ? $e[5] : NULL, 'lastName' => isset($e[6]) ? $e[6] : NULL);
		}
		return $out;
	}
	// tussenuren: members of egrps, info of students
	if ($has('SELECT egrp_id, GROUP_CONCAT(entity_id) members FROM entities2egrps')) {
		preg_match('/egrp_id IN \( ([0-9,]+) \)/', $q1, $m);
		$out = array();
		foreach (explode(',', $m[1]) as $e) { $ms = stub_egrp_members($e); if (count($ms)) $out[] = array('egrp_id' => $e, 'members' => implode(',', $ms)); }
		return $out;
	}
	if ($has('SELECT e.entity_id, e.entity_name, u.firstName, u.prefix, u.lastName, u.isStudent FROM entities AS e')) {
		preg_match('/IN \( ([0-9,]+) \)/', $q1, $m);
		$out = array();
		foreach (explode(',', $m[1]) as $id) $out[] = array_intersect_key(stub_entity_row($id) + stub_user_row($id),
			array_flip(array('entity_id', 'entity_name', 'firstName', 'prefix', 'lastName', 'isStudent')));
		return $out;
	}
	// student_groups_html: subjects in stamklasverband
	if ($has('SELECT s.entity_name student, g.entity_name stamklas, GROUP_CONCAT(DISTINCT c.subject_code')) {
		global $stub_courses;
		preg_match('/m\.entity_id IN \( ([0-9,]+) \)/', $q1, $m);
		$out = array();
		foreach (explode(',', $m[1]) as $st) foreach ($stub_courses as $g => $cs)
			if ($stub_entities[$g][1] == 'STAMKLAS' && in_array($st, $stub_members[$g]))
				$out[] = array('student' => $stub_entities[$st][0], 'stamklas' => $stub_entities[$g][0],
					'subjects' => implode(',', array_column($cs, 0)));
		return $out;
	}
	// courses
	if ($has('SELECT cversion_id FROM estgrps WHERE estgrps_id = ?')) return 7;
	if ($has('SELECT COUNT(*) FROM course_versions WHERE sisy_id = ( SELECT')) return 2;
	if ($has('SELECT GROUP_CONCAT(DISTINCT m.entity_id) FROM courses AS c')) {
		preg_match('/c\.entity_id IN \( ([0-9,]+) \)/', $q1, $m);
		$out = array();
		foreach (explode(',', $m[1]) as $g) if (isset($stub_members[$g])) $out = array_merge($out, $stub_members[$g]);
		return implode(',', array_unique($out));
	}
	if ($has('FROM course_members AS m JOIN courses AS c ON c.course_id = m.course_id AND c.sisy_id = ?')) {
		global $stub_courses;
		preg_match('/m\.entity_id IN \( ([0-9,]+) \)/', $q1, $m);
		$out = array();
		foreach (explode(',', $m[1]) as $st) foreach ($stub_courses as $g => $cs) {
			if (!in_array($st, $stub_members[$g])) continue;
			foreach ($cs as $c) $out[] = array('student' => $stub_entities[$st][0], 'firstName' => $stub_entities[$st][4],
				'prefix' => $stub_entities[$st][5], 'lastName' => $stub_entities[$st][6],
				'grp' => $stub_entities[$g][0], 'grp_type' => $stub_entities[$g][1], 'subject_code' => $c[0],
				'teacher' => $stub_entities[$c[1]][0]);
		}
		return $out;
	}
	// lists of entities of a type
	if ($has('FROM entities') && $has('JOIN entity_zids') && preg_match("/entity_type = '([A-Z]+)'/", $q1, $m) && $kind == 'all') {
		$out = array();
		foreach ($stub_entities as $id => $e) if ($e[1] == $m[1] && (!$has('isEmployee') || !empty($e[2])))
			$out[] = array('entity_id' => $id, 'entity_name' => $e[0]);
		return $out;
	}
	if ($has('SELECT GROUP_CONCAT(entity_id) FROM entity_zids WHERE sisy_id = ? AND bos_id = ? AND parent_entity_id IN')) return '20,21';
	if ($kind == 'field') { error_log("UNHANDLED field: $q1"); return NULL; }
	if ($kind == 'row') { error_log("UNHANDLED row: $q1"); return NULL; }
	error_log("UNHANDLED $kind: $q1");
	return array();
}
?>
