<?php
// unit tests of the tussenuren (schedule_tussenuren, schedule_student_data,
// schedule_attended in schedule.php): php tests/test_tussenuren.php
eval('?>'.file_get_contents(dirname(__FILE__).'/../schedule.php'));
$failures = 0;
function check($got, $want, $what) {
	global $failures;
	$ok = $got === $want;
	echo(($ok ? 'ok   ' : 'FAIL ').$what.($ok ? '' : ': got '.json_encode($got).', want '.json_encode($want))."\n");
	if (!$ok) $failures++;
}
function sec($hm) { list($h, $m) = explode(':', $hm); return 3600*$h + 60*$m; }
// OVC bovenbouw with breaks: 1 8:30, 2 9:10, 3 9:50, K 10:30, 4 10:50, ...
$col = array();
foreach (array('8:30' => '1', '9:10' => '2', '9:50' => '3', '10:30' => 'K', '10:50' => '4', '11:30' => '5',
	'12:10' => 'G', '12:40' => '6', '13:20' => '7', '14:10' => '8', '14:50' => '9') as $hm => $l) $col[sec($hm)] = $l;
$axis = array('entries' => array($col), 'end' => sec('15:30'));
function lesson($day, $hm, $min = 40) { return array('day' => $day, 'start' => sec($hm), 'end' => sec($hm) + 60*$min); }

check(schedule_tussenuren(array(lesson(1, '8:30'), lesson(1, '9:10'), lesson(1, '11:30')), $axis),
	array(1 => 2, 2 => 0, 3 => 0, 4 => 0, 5 => 0), 'periods 3 and 4 free, the break does not count');
check(schedule_tussenuren(array(lesson(2, '9:10'), lesson(2, '14:50')), $axis)[2], 6,
	'2 and 9: 3, 4, 5, 6, 7, 8 free');
check(schedule_tussenuren(array(lesson(3, '8:30', 80), lesson(3, '9:50')), $axis)[3], 0,
	'a double lesson is no tussenuur');
check(schedule_tussenuren(array(lesson(4, '10:50'), lesson(4, '13:20'), lesson(4, '13:20')), $axis)[4], 2,
	'overlapping lessons count once (5 and 6 free)');
check(schedule_tussenuren(array(lesson(5, '8:30'), lesson(5, '10:00', 30), lesson(5, '12:40')), $axis)[5], 3,
	'an activity at 10:00-10:30: 2 is free, 3 is not, 4 and 5 are free');
check(schedule_tussenuren(array(lesson(1, '8:30'), lesson(1, '10:50')), array('entries' => array(), 'end' => NULL))[1], 2,
	'without a time axis: 100 minutes free counts as 2 (40 minutes each)');
// students out of a group: egrp 7 has students 1 and 2, egrp 8 only 2
$data = array(
	10 => array('f_base_students_egrp_id' => 7, 'f_week_students_egrp_id' => 7),
	11 => array('f_base_students_egrp_id' => 7, 'f_week_students_egrp_id' => 8),
	12 => array('f_base_students_egrp_id' => 8, 'f_week_students_egrp_id' => 8));
$members = array(7 => array(1 => 0, 2 => 1), 8 => array(2 => 0));
$s1 = schedule_student_data($data, 1, $members);
check(array_keys($s1), array(10, 11), 'student 1: the lessons of egrp 7 (base or week)');
check(array($s1[11]['f_base_match'], $s1[11]['f_week_match']), array(1, 0), 'student 1 is unenrolled from lesson 11');
check(count(schedule_student_data($data, 2, $members)), 3, 'student 2: all lessons');
check(count(schedule_attended(array(array('status' => '', 'mark' => ''), array('status' => 'uitval', 'mark' => ''),
	array('status' => 'verplaatstvan', 'mark' => ''), array('status' => '', 'mark' => 'uitgeschreven'),
	array('status' => 'extra', 'mark' => 'ingeschreven')))), 3, 'attended: not uitval, not unenrolled');
exit($failures ? 1 : 0);
