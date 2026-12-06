#!/usr/bin/php
<?php
// compare Zermelo's field 'new' (documented as 'do not use') with the
// replacement in appointment_is_new() on the real data of one week,
// usage: ./check_new.php [week_id]   (default: the first week that is synced)
// this script only reads from the portal and the database, it changes nothing
require_once('common.php');
require_once('zportal.php');

set_employee_token();

$weeks = get_weeks_to_update();
if (!count($weeks)) fatal('no weeks to check');
$week = $weeks[0];
if (isset($argv[1])) {
	foreach ($weeks as $w) if ($w['week_id'] == $argv[1]) $week = $w;
	if ($week['week_id'] != $argv[1]) fatal("week_id={$argv[1]} is not in the weeks to update");
}

$fields = array('id', 'appointmentInstance', 'start', 'startTimeSlot', 'subjects', 'groups',
	'teachers', 'locations', 'type', 'valid', 'cancelled', 'new', 'hidden', 'changeDescription',
	'timeChanged', 'locationChanged', 'teacherChanged', 'groupChanged');

$start = $week['monday_unix_timestamp'];
$data = zportal_GET_data('appointments', 'start', $start, 'end', $start + 7*24*60*60,
	'fields', $fields, 'schoolInSchoolYear', $week['sisy_zid']);

echo("week {$week['year']}-{$week['week']}: ".count($data)." appointment versions\n\n");

$table = array();
$examples = array();
foreach ($data as $a) {
	$new = $a['new'] ? 1 : 0;
	unset($a['new']);
	$guess = appointment_is_new($a);
	$key = "new=$new guess=$guess";
	if (!isset($table[$key])) $table[$key] = 0;
	$table[$key]++;
	if ($new != $guess || $new) {
		$desc = sprintf("%-22s %s%s v%d c%d %-30s changed:%s %s",
			$key, isodayname(date('N', $a['start'])), $a['startTimeSlot'],
			$a['valid'], $a['cancelled'], implode(',', array_merge($a['groups'], $a['subjects'])),
			appointment_changed($a), '"'.$a['changeDescription'].'"');
		$examples[$key][] = $desc;
	}
}

ksort($table);
foreach ($table as $key => $count) echo("$key: $count\n");

// all distinct change descriptions, with how often they occur with new=0/1
echo("\nchange descriptions (count with new=0 / new=1):\n");
$descs = array();
foreach ($data as $a) {
	$d = $a['changeDescription'];
	if (!isset($descs[$d])) $descs[$d] = array(0, 0);
	$descs[$d][$a['new'] ? 1 : 0]++;
}
ksort($descs);
foreach ($descs as $d => $c) echo(sprintf("%5d %5d  \"%s\"\n", $c[0], $c[1], $d));

foreach ($examples as $key => $list) {
	echo("\n$key (at most 15):\n");
	foreach (array_slice($list, 0, 15) as $line) echo("  $line\n");
}
?>
