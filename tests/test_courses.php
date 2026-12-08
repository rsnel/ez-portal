#!/usr/bin/php
<?php
// run with: php tests/test_courses.php
$src = file_get_contents(dirname(__FILE__).'/../courses.php');
foreach (array('course_members_of', 'mask_names') as $fn) {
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
exit($failures ? 1 : 0);
?>
