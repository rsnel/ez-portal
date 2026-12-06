#!/usr/bin/php
<?php
// run with: php tests/test_time_axis.php
// checks time_axis_entries() with the times of the OVC: lessons of 40
// minutes, breaks K (20), G (30) and W (10) at other times in OB and BB
$common = file_get_contents(dirname(__FILE__).'/../common.php');
$groups = '1,2,3|4,5,6';
function config($k) { global $groups; return array('TIME_AXIS_GROUPS' => $groups,
	'TIME_AXIS_BREAKS' => '10:W,20:K,30:G')[$k]; }
function htmlenc($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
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
function db_single_field($q) { return 0; } // no table time_axes: always computed
foreach (array('time_axis_columns', 'time_axis_column_label', 'time_axis_breaks', 'time_axis_entries', 'project_time_axis') as $fn) {
	if (!preg_match('/\nfunction '.$fn.'\(.*?\n}\n/s', $common, $m)) die("$fn not found\n");
	eval($m[0]);
}
$axis = project_time_axis(2);
$e = $axis['entries'];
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
if ($axis['labels'] === array('1-3', '4-6')) echo("ok   headers 1-3, 4-6\n");
else { $failures++; echo("FAIL headers ".json_encode($axis['labels'])."\n"); }
// without TIME_AXIS_GROUPS: one column for all years (the lessons of both, so
// the most common start of period 3 decides; lessons without year are skipped)
$one = time_axis_entries(2, array(NULL));
if (count($one) == 1 && isset($one[0][sec('8:30')]) && $one[0][sec('8:30')] === '1')
	echo("ok   one column without TIME_AXIS_GROUPS\n");
else { $failures++; echo("FAIL one column: ".json_encode($one)."\n"); }
if ($axis['end'] === sec('16:10')) echo("ok   end of the day 16:10\n");
else { $failures++; echo("FAIL end of the day: ".json_encode($axis['end'])."\n"); }
// columns with names: O/B, the same entries
$groups = 'O=1,2,3|B=4,5,6';
$named = project_time_axis(2);
if ($named['labels'] === array('O', 'B') && $named['entries'] === $e) echo("ok   named columns O, B\n");
else { $failures++; echo("FAIL named columns ".json_encode($named['labels'])."\n"); }
// the stored form (json) gives the same axis back
if (json_decode(json_encode($e), true) === $e) echo("ok   json round trip\n");
else { $failures++; echo("FAIL json round trip\n"); }
exit($failures ? 1 : 0);
?>
