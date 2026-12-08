#!/usr/bin/php
<?php
// the real lesgroepen from Zermelo: the endpoint courses (with the partner
// token, config PARTNER_TOKEN) gives every course (lesgroep) of a
// roosterproject with its students and teachers; they are stored in the
// tables courses and course_members (sql/migrations/2026-12-08-courses.sql)
// and used by the info pages instead of the estimated groups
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
			if (isset($st['code'])) $status = (int)$st['code'];
			else if (isset($st[0]['code'])) $status = (int)$st[0]['code'];
		}
		$parts = isset($entry['participations']) && is_array($entry['participations']) ?
			$entry['participations'] : array($entry);
		foreach ($parts as $p) {
			if (!is_array($p) || !isset($p['userCode']) || $p['userCode'] === '') continue;
			$out[] = array('code' => $p['userCode'],
				'involvement' => isset($p['involvement']) ? (string)$p['involvement'] : '',
				'relations' => isset($p['relations']) ? (is_array($p['relations']) ?
					implode(',', $p['relations']) : (string)$p['relations']) : '',
				'status' => $status);
		}
	}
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
	$members = 0;
	foreach ($data as $course) {
		foreach (array('groupName', 'subjectCode', 'subjectName', 'departmentCode', 'branchCode') as $k)
			if (!isset($course[$k]) || $course[$k] === NULL) $course[$k] = '';
		$entity_id = course_group_entity($course);
		if ($entity_id) $matched++;
		else $unmatched[] = $course['groupName'];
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
				db_exec(<<<EOQ
					INSERT INTO course_members ( course_id, entity_id, member_role,
						involvement, relations, status_code, member_last_seen )
					VALUES ( ?, ?, ?, ?, ?, ?, ? )
					ON DUPLICATE KEY UPDATE involvement = VALUES(involvement),
						relations = VALUES(relations), status_code = VALUES(status_code),
						member_last_seen = VALUES(member_last_seen)
					EOQ, $course_id, $person, $role, $m['involvement'], $m['relations'],
					$m['status'], $run);
				$members++;
			}
		}
	}
	db_commit();

	echo("{$sisy['sisy_project']} (sisy_zid={$sisy['sisy_zid']}): ".count($data)." courses, ".
		"$matched coupled to a group, $members memberships".
		(count($unmatched) ? '; not found as group: '.implode(', ', array_slice($unmatched, 0, 15)).
			(count($unmatched) > 15 ? ', ...' : '') : '')."\n");
}

lock_release('appointments');

if ($failed) fatal("courses failed for $failed project(s)");

?>
