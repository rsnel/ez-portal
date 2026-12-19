#!/usr/bin/php
<?php
// the real lesgroepen from Zermelo: the endpoint courses (with the partner
// token, config PARTNER_TOKEN) gives every course (lesgroep) of a
// roosterproject with its students and teachers; they are stored in the
// tables courses and course_members (sql/migrations/2026-12-08-courses.sql)
//
// the memberships are versioned (sql/migrations/2026-12-08-course-versions.sql):
// when at least one membership of a roosterproject changed since the last
// run (somebody joined or left a group, or got another involvement,
// relations or status), the run makes a new version (course_versions); the
// changed rows get member_version_deleted, the new rows member_version_created
// (both the cversion_id); every version becomes a set of basisgroepen
// (estgrps with cversion_id) and the weeks are coupled again: a week gets the
// version that was valid at the end of the week
//
// usage: courses.php [--nowait] [--dump]
//   --nowait  stop if sync.php or update.php is running (for cron)
//   --dump    show the first course as the portal gives it (names masked)
//             and stop, to see the structure
require_once('common.php');
require_once('zportal.php');

$options = cli_options(array('--nowait', '--dump'), 'courses.php [--nowait] [--dump]');

if (!db_single_field(<<<EOQ
	SELECT COUNT(*) FROM information_schema.tables
	WHERE table_schema = DATABASE() AND table_name = 'course_members'
	EOQ)) fatal('the tables courses and course_members do not exist, see sql/migrations/2026-12-08-courses.sql');
if (!course_versions_exist())
	fatal('the memberships are not versioned yet, see sql/migrations/2026-12-08-course-versions.sql');

$fields = 'id,groupName,subjectCode,subjectName,yearOfEducation,departmentCode,branchCode,students,teachers';

// the user codes in a list of students or teachers: the documentation says
// every entry has participations (userCode, fullName, involvement, for
// teachers also relations) and a status (code, en, nl); entries with the
// fields directly are accepted too
function course_members_of($list) {
	$out = array();
	if (!is_array($list)) return $out;
	foreach ($list as $entry) {
		if (!is_array($entry)) continue;
		$status = NULL;
		if (isset($entry['status'])) {
			$st = $entry['status'];
			if (is_scalar($st)) $status = (int)$st;
			else if (isset($st['code'])) $status = (int)$st['code'];
			else if (isset($st[0]['code'])) $status = (int)$st[0]['code'];
		}
		course_members_walk($entry, $status, $out, 0);
	}
	return $out;
}

// find the members in an entry: every array with a user code (userCode,
// or user/code/studentCode/employeeCode next to other member fields), at
// any depth, so that small differences in the structure don't lose them
function course_members_walk($a, $status, &$out, $depth) {
	if (!is_array($a) || $depth > 4) return;
	$code = NULL;
	foreach (array('userCode', 'studentCode', 'employeeCode', 'user') as $k)
		if (isset($a[$k]) && is_scalar($a[$k]) && $a[$k] !== '') { $code = (string)$a[$k]; break; }
	if ($code !== NULL) {
		$out[] = array('code' => $code,
			'involvement' => isset($a['involvement']) && is_scalar($a['involvement']) ? (string)$a['involvement'] : '',
			'relations' => isset($a['relations']) ? (is_array($a['relations']) ?
				implode(',', $a['relations']) : (string)$a['relations']) : '',
			'status' => $status);
		return;
	}
	foreach ($a as $k => $v) if ($k !== 'status' && is_array($v))
		course_members_walk($v, $status, $out, $depth + 1);
}

// does a value contain a non-empty list (at any depth)? the members of a
// course are in lists; an empty course has only a status and empty lists
function has_list_items($v) {
	if (!is_array($v) || !count($v)) return false;
	if (array_keys($v) === range(0, count($v) - 1)) return true;
	foreach ($v as $x) if (has_list_items($x)) return true;
	return false;
}

// the structure of a value without the data (for a diagnosis): keys and
// types, lists shown by their first element
function structure_of($v, $depth = 0) {
	if (!is_array($v)) return gettype($v);
	if ($depth > 5) return '...';
	if (!count($v)) return '[]';
	if (array_keys($v) === range(0, count($v) - 1))
		return array('list('.count($v).')' => structure_of($v[0], $depth + 1));
	$out = array();
	foreach ($v as $k => $x) $out[$k] = structure_of($x, $depth + 1);
	return $out;
}

// mask names (fullName) for --dump
function mask_names($data) {
	if (!is_array($data)) return $data;
	foreach ($data as $k => $v) {
		if ($k === 'fullName') $data[$k] = '***';
		else $data[$k] = mask_names($v);
	}
	return $data;
}

// compare the current memberships (key => array(id, attributes)) with the
// memberships Zermelo gives now (key => attributes); returns the ids of the
// rows that end and the keys of the rows that start
function course_members_diff($current, $desired) {
	$end = array();
	$start = array();
	foreach ($current as $key => $row)
		if (!isset($desired[$key]) || $desired[$key] !== $row[1]) $end[] = $row[0];
	foreach ($desired as $key => $attr)
		if (!isset($current[$key]) || $current[$key][1] !== $attr) $start[] = $key;
	return array($end, $start);
}

// the group entity of a course: the name as it is, or department.name
function course_group_entity($course) {
	foreach (array($course['groupName'], $course['departmentCode'].'.'.$course['groupName']) as $name) {
		$id = db_single_field(<<<EOQ
			SELECT entity_id FROM entities
			WHERE entity_name = ? AND entity_type IN ('LESGROEP', 'STAMKLAS')
			EOQ, htmlenc($name));
		if ($id) return $id;
	}
	return NULL;
}

$sisys = db_all_assoc('SELECT sisy_id, sisy_zid, sisy_year, sisy_project FROM sisys WHERE sisy_archived != 1 ORDER BY sisy_id');

// first check the token itself (like curl .../api/partners/~me)
list($code, $json, $ret) = zportal_partner_request('partners/~me', array());
if ($code == 401) fatal('the portal does not accept the partner token (HTTP 401); '.partner_token_hint().
	' (it should be the access_token from the answer of /api/oauth/token)');
if ($code != 200) fatal("partners/~me gave HTTP $code: $ret");
$me = dereference($json, 'response', 'data', 0);
echo('partner: '.dereference($me, 'name').', roosterprojecten: '.implode(', ', array_map(function ($s) {
	return $s['id'].' ('.$s['schoolYear'].')'; }, dereference($me, 'schoolInSchoolYears')))."\n");

if (isset($options['--dump'])) {
	foreach ($sisys as $sisy) {
		list($code, $json, $ret) = zportal_partner_request('courses',
			array('schoolInSchoolYear', $sisy['sisy_zid'], 'fields', $fields));
		if ($code != 200) { echo("sisy_zid={$sisy['sisy_zid']}: HTTP $code\n"); continue; }
		$data = dereference($json, 'response', 'data');
		echo("sisy_zid={$sisy['sisy_zid']}: ".count($data)." courses, the first one:\n");
		echo(json_encode(mask_names(count($data) ? $data[0] : NULL), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n");
		exit(0);
	}
	fatal('no roosterproject gave courses');
}

lock_acquire_or_wait('appointments', 'fetching courses', isset($options['--nowait']));

$failed = 0;
foreach ($sisys as $sisy) {
	list($code, $json, $ret) = zportal_partner_request('courses',
		array('schoolInSchoolYear', $sisy['sisy_zid'], 'fields', $fields));
	if ($code == 403) {
		echo("{$sisy['sisy_project']} (sisy_zid={$sisy['sisy_zid']}): no rights for this project, skipped\n");
		continue;
	}
	if ($code != 200 || $json === NULL) {
		echo("ERROR {$sisy['sisy_project']} (sisy_zid={$sisy['sisy_zid']}): HTTP $code: $ret\n");
		$failed++;
		continue;
	}
	$data = dereference($json, 'response', 'data');

	db_begin();
	$run = db_single_field('SELECT NOW()');
	$matched = 0;
	$unmatched = array();
	$desired = array();	// course_id|entity_id|role => involvement|relations|status
	foreach ($data as $course) {
		foreach (array('groupName', 'subjectCode', 'subjectName', 'departmentCode', 'branchCode') as $k)
			if (!isset($course[$k]) || $course[$k] === NULL) $course[$k] = '';
		$entity_id = course_group_entity($course);
		if ($entity_id) $matched++;
		else $unmatched[] = $course['groupName'] === '' ? '(zonder naam)' : $course['groupName'];
		db_exec(<<<EOQ
			INSERT INTO courses ( sisy_id, course_zid, group_name, subject_code, subject_name,
				year_of_education, department_code, branch_code, entity_id, course_seen )
			VALUES ( ?, ?, ?, ?, ?, ?, ?, ?, ?, ? )
			ON DUPLICATE KEY UPDATE group_name = VALUES(group_name),
				subject_code = VALUES(subject_code), subject_name = VALUES(subject_name),
				year_of_education = VALUES(year_of_education),
				department_code = VALUES(department_code), branch_code = VALUES(branch_code),
				entity_id = VALUES(entity_id), course_seen = VALUES(course_seen)
			EOQ, $sisy['sisy_id'], dereference($course, 'id'), $course['groupName'],
			$course['subjectCode'], $course['subjectName'],
			isset($course['yearOfEducation']) ? $course['yearOfEducation'] : NULL,
			$course['departmentCode'], $course['branchCode'], $entity_id, $run);
		$course_id = db_single_field('SELECT course_id FROM courses WHERE sisy_id = ? AND course_zid = ?',
			$sisy['sisy_id'], dereference($course, 'id'));

		foreach (array('student' => 'students', 'teacher' => 'teachers') as $role => $field) {
			foreach (course_members_of(isset($course[$field]) ? $course[$field] : array()) as $m) {
				$person = db_get_entity_id(htmlenc(capitalize($m['code'], 'PERSOON')), 'PERSOON');
				$desired["$course_id|$person|$role"] =
					$m['involvement'].'|'.$m['relations'].'|'.$m['status'];
			}
		}
	}

	// the current memberships of the project (also of courses that are gone)
	$current = array();
	foreach (db_all_assoc(<<<EOQ
		SELECT m.course_member_id, m.course_id, m.entity_id, m.member_role,
			m.involvement, m.relations, m.status_code
		FROM course_members AS m
		JOIN courses AS c USING (course_id)
		WHERE c.sisy_id = ? AND m.member_version_deleted = 2147483647
		EOQ, $sisy['sisy_id']) as $r)
		$current["{$r['course_id']}|{$r['entity_id']}|{$r['member_role']}"] =
			array($r['course_member_id'], $r['involvement'].'|'.$r['relations'].'|'.$r['status_code']);

	// courses but no members at all
	if (count($data) && !count($desired)) {
		db_rollback();
		// a project that is not filled in yet (e.g. next school year): the
		// lists of members are all empty; nothing to do, not an error
		$with = NULL;
		foreach ($data as $c) if (has_list_items(isset($c['students']) ? $c['students'] : NULL) ||
			has_list_items(isset($c['teachers']) ? $c['teachers'] : NULL)) { $with = $c; break; }
		if (!$with) {
			echo("{$sisy['sisy_project']} (sisy_zid={$sisy['sisy_zid']}): ".count($data).
				" courses, no members yet\n");
			continue;
		}
		// there are members, but we don't find them: the structure is not
		// what we expect, show it (without data), don't touch the stored ones
		echo("ERROR {$sisy['sisy_project']} (sisy_zid={$sisy['sisy_zid']}): ".count($data).
			" courses but no members found; structure of a course with members:\n".
			json_encode(structure_of($with), JSON_PRETTY_PRINT)."\n");
		$failed++;
		continue;
	}

	list($end, $start) = course_members_diff($current, $desired);
	$cversion_id = NULL;
	if (count($end) || count($start)) {
		db_exec('INSERT INTO course_versions ( sisy_id, cversion_created ) VALUES ( ?, ? )',
			$sisy['sisy_id'], $run);
		$cversion_id = db_last_insert_id();
		foreach (array_chunk($end, 500) as $ids)
			db_exec('UPDATE course_members SET member_version_deleted = ? '.
				'WHERE course_member_id IN ( '.implode(',', array_map('intval', $ids)).' )',
				$cversion_id);
		foreach ($start as $key) {
			list($course_id, $person, $role) = explode('|', $key);
			list($involvement, $relations, $status) = explode('|', $desired[$key]);
			db_exec(<<<EOQ
				INSERT INTO course_members ( course_id, entity_id, member_role,
					involvement, relations, status_code,
					member_version_created, member_first_seen, member_last_seen )
				VALUES ( ?, ?, ?, ?, ?, ?, ?, ?, ? )
				EOQ, $course_id, $person, $role, $involvement, $relations,
				$status === '' ? NULL : (int)$status, $cversion_id, $run, $run);
		}
		mk_course_estgrps($cversion_id);
	}
	db_commit();

	echo("{$sisy['sisy_project']} (sisy_zid={$sisy['sisy_zid']}): ".count($data)." courses, ".
		"$matched coupled to a group, ".count($desired)." memberships".
		(count($unmatched) ? '; not found as group: '.implode(', ', array_slice(array_unique($unmatched), 0, 15)).
			(count($unmatched) > 15 ? ', ...' : '') : '')."\n");
	if ($cversion_id)
		echo('  new version v'.course_version_number($cversion_id).': '.count($start).' new, '.
			count($end).' ended or changed'."\n");
	else echo("  no changes\n");
	// always, also without a new version (e.g. after an interrupted run):
	// only the weeks whose best set of basisgroepen is not coupled yet
	echo('  weeks coupled again: '.recouple_estgrps_of_sisy($sisy['sisy_id'])."\n");
}

lock_release('appointments');

if ($failed) fatal("courses failed for $failed project(s)");

?>
