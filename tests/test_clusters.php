#!/usr/bin/php
<?php
// run with: php tests/test_clusters.php
require_once(dirname(__FILE__).'/../clusters.php');
$failures = 0;
function check($got, $expected, $what) {
	global $failures;
	if ($got === $expected) echo("ok   $what\n");
	else { $failures++; echo("FAIL $what\n  expected ".json_encode($expected)."\n  got      ".json_encode($got)."\n"); }
}
// slots: day|period|start
check(cluster_base_slots(array('1|3|0' => 10, '2|5|0' => 9, '4|2|0' => 1), 10),
	array('1|3|0', '2|5|0'), 'base slots: at least half of the weeks');

// line A: ma3 di5 do2 (wisb1, gs1 with 2 of the 3 slots, ak1); line B: ma4 wo1 vr6
$groups = array(
	'5v.wisb1' => array('1|3', '2|5', '4|2'),
	'5v.gs1'   => array('1|3', '2|5'),
	'5v.ak1'   => array('1|3', '2|5', '4|2'),
	'5v.nat1'  => array('1|4', '3|1', '5|6'),
	'5v.econ1' => array('1|4', '3|1', '5|6'),
	'5v.lo1'   => array('2|1'),
);
$students = array(
	'5v.wisb1' => array(1, 2, 3, 4), '5v.gs1' => array(5, 6), '5v.ak1' => array(7, 8, 9),
	'5v.nat1' => array(1, 5, 7), '5v.econ1' => array(2, 6, 8),
	'5v.lo1' => array(1, 2, 3, 4, 5, 6, 7, 8, 9),
);
$lines = cluster_lines($groups, $students);
$names = array_map(function ($l) { return array_keys($l['groups']); }, $lines);
check($names, array(array('5v.ak1', '5v.gs1', '5v.wisb1'), array('5v.econ1', '5v.nat1'), array('5v.lo1')),
	'three lines: A, B and lo alone');
check($lines[0]['slots'], array('1|3', '2|5', '4|2'), 'slots of line A');

// same times, but many common students: not on one line
$lines = cluster_lines(array('a' => array('1|1', '2|2'), 'b' => array('1|1', '2|2')),
	array('a' => array(1, 2, 3, 4), 'b' => array(3, 4, 5)));
check(count($lines), 2, 'same times with common students: two lines');

// without student data only the times count
$lines = cluster_lines(array('a' => array('1|1', '2|2'), 'b' => array('1|1', '2|2')));
check(count($lines), 1, 'same times without student data: one line');

// a group with only half of its slots on the line goes on its own line
$lines = cluster_lines(array('a' => array('1|1', '2|2', '3|3', '4|4'), 'b' => array('1|1', '5|5')));
check(count($lines), 2, '50% overlap is not enough');

// a slot of a group that is not on its line is reported
$lines = cluster_lines(array('a' => array('1|1', '2|2', '3|3'), 'b' => array('1|1', '2|2', '5|5')));
check($lines[0]['groups']['b']['outside'], array('5|5'), 'slot outside the line');
exit($failures ? 1 : 0);
?>
