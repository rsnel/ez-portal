#!/usr/bin/php
<?php
// run with: php tests/test_time_axis.php
// checks time_axis_entries() with the times of the OVC: lessons of 40
// minutes, breaks K (20), G (30) and W (10) at other times in OB and BB
$common = file_get_contents(dirname(__FILE__).'/../common.php');
function config($k) { return array('TIME_AXIS_GROUPS' => '1,2,3|4,5,6',
	'TIME_AXIS_BREAKS' => '10:W,20:K,30:G')[$k]; }
function sec($hm) { list($h, $m) = explode(':', $hm); return 3600*$h + 60*$m; }
function hm($s) { return sprintf('%d:%02d', intdiv($s, 3600), intdiv($s%3600, 60)); }
// stub database: lessons of a basisrooster week
function db_all_assoc($q) {
	$ob = array(1 => '8:30', '9:10', '10:10', '10:50', '11:30', '12:40', '13:20', '14:10', '14:50', '15:30');
	$bb = array(1 => '8:30', '9:10', '9:50', '10:50', '11:30', '12:10', '13:20', '14:10', '14:50', '15:30');
	$rows = array();
	foreach (array(array($ob, '2a1'), array($bb, '5v.wisb1')) as $set) foreach ($set[0] as $u => $hm) {
		$rows[] = array('u' => $u, 't' => sec($hm), 'd' => 2400, 'groups' => $set[1], 'n' => 20);
		$rows[] = array('u' => $u, 't' => sec($hm), 'd' => 4800, 'groups' => $set[1], 'n' => 2); // double lesson
		$rows[] = array('u' => $u, 't' => sec($hm) + 600, 'd' => 2400, 'groups' => $set[1], 'n' => 1); // outlier
	}
	$rows[] = array('u' => 3, 't' => sec('9:00'), 'd' => 2400, 'groups' => 'act', 'n' => 50); // no year
	return $rows;
}
foreach (array('time_axis_columns', 'time_axis_breaks', 'time_axis_entries') as $fn) {
	if (!preg_match('/\nfunction '.$fn.'\(.*?\n}\n/s', $common, $m)) die("$fn not found\n");
	eval($m[0]);
}
$e = time_axis_entries(1, 1, time_axis_columns());
$failures = 0;
foreach (array(0 => 'OB', 1 => 'BB') as $c => $name) {
	$got = implode(' ', array_map(function ($t, $l) { return hm($t).'='.$l; },
		array_keys($e[$c]), $e[$c]));
	$expected = array(
		0 => '8:30=1 9:10=2 9:50=K 10:10=3 10:50=4 11:30=5 12:10=G 12:40=6 13:20=7 14:00=W 14:10=8 14:50=9 15:30=10',
		1 => '8:30=1 9:10=2 9:50=3 10:30=K 10:50=4 11:30=5 12:10=6 12:50=G 13:20=7 14:00=W 14:10=8 14:50=9 15:30=10')[$c];
	if ($got === $expected) echo("ok   $name: $got\n");
	else { $failures++; echo("FAIL $name\n  expected $expected\n  got      $got\n"); }
}
exit($failures ? 1 : 0);
?>
