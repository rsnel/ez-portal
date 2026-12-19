#!/usr/bin/php
<?php
// run with: php tests/test_courses.php
$src = file_get_contents(dirname(__FILE__).'/../courses.php');
foreach (array('course_members_of', 'course_members_walk', 'structure_of', 'has_list_items', 'mask_names', 'course_members_diff') as $fn) {
	if (!preg_match('/\nfunction '.$fn.'\(.*?\n}\n/s', $src, $m)) die("$fn not found\n");
	eval($m[0]);
}
$failures = 0;
function check($got, $expected, $what) {
	global $failures;
	if ($got === $expected) echo("ok   $what\n");
	else { $failures++; echo("FAIL $what\n  expected ".json_encode($expected)."\n  got      ".json_encode($got)."\n"); }
}
// as documented: entries with participations and a status
$students = array(
	array('participations' => array(array('userCode' => '12345', 'fullName' => 'Jan', 'involvement' => 'mandatory')),
		'status' => array('code' => 2000, 'en' => 'x', 'nl' => 'y')),
	array('participations' => array(array('userCode' => '23456', 'fullName' => 'Piet', 'involvement' => 'exemption')),
		'status' => array(array('code' => 4001, 'en' => 'x', 'nl' => 'y'))),
	array('participations' => array()),
);
check(course_members_of($students), array(
	array('code' => '12345', 'involvement' => 'mandatory', 'relations' => '', 'status' => 2000),
	array('code' => '23456', 'involvement' => 'exemption', 'relations' => '', 'status' => 4001)),
	'students with participations and status');
// teachers with relations (string or list)
check(course_members_of(array(array('participations' => array(
		array('userCode' => 'snel', 'involvement' => 'regular', 'relations' => array('mentor', 'teamLeader')))))),
	array(array('code' => 'snel', 'involvement' => 'regular', 'relations' => 'mentor,teamLeader', 'status' => NULL)),
	'teacher with relations');
// entries with the fields directly
check(course_members_of(array(array('userCode' => 'kora', 'involvement' => 'regular'))),
	array(array('code' => 'kora', 'involvement' => 'regular', 'relations' => '', 'status' => NULL)),
	'flat entries');
check(course_members_of(NULL), array(), 'no list');
check(mask_names(array('a' => array(array('fullName' => 'Jan', 'userCode' => '1')))),
	array('a' => array(array('fullName' => '***', 'userCode' => '1'))), 'names masked for --dump');
// other structures: a member object one level deeper, a plain status
check(course_members_of(array(array('student' => array('userCode' => '555', 'involvement' => 'mandatory'), 'status' => 2000))),
	array(array('code' => '555', 'involvement' => 'mandatory', 'relations' => '', 'status' => 2000)), 'member one level deeper');
check(structure_of(array('id' => 1, 'students' => array(array('userCode' => 'x')))),
	array('id' => 'integer', 'students' => array('list(1)' => array('userCode' => 'string'))), 'structure without data');
// versions: what ends and what starts
$current = array('1|10|student' => array(101, 'mandatory||2000'),
	'1|11|student' => array(102, 'mandatory||2000'),
	'2|12|teacher' => array(103, 'regular|mentor|'));
check(course_members_diff($current, array('1|10|student' => 'mandatory||2000',
	'1|11|student' => 'mandatory||2000', '2|12|teacher' => 'regular|mentor|')),
	array(array(), array()), 'no change, no new version');
check(course_members_diff($current, array('1|10|student' => 'mandatory||2000',
	'1|11|student' => 'exemption||2000', '1|13|student' => 'mandatory||2000')),
	array(array(102, 103), array('1|11|student', '1|13|student')),
	'other involvement, left and joined');
check(course_members_diff(array(), array('1|10|student' => 'x')), array(array(), array('1|10|student')),
	'first run');
// a project that is not filled in yet: a status and empty lists
$empty = array('status' => array('code' => 2000, 'nl' => 'x', 'en' => 'x'), 'participations' => array());
check(has_list_items($empty), false, 'empty course: no members');
check(has_list_items(array('status' => array('code' => 1), 'participations' => array(array('userCode' => 'x')))), true,
	'course with participations');
check(has_list_items(array(array('userCode' => 'x'))), true, 'plain list of members');
exit($failures ? 1 : 0);
?>
