<?php
// usage: php tests/render_test.php [b|w] > /tmp/rooster.html  (then open it in a browser)
// renders the schedule part of index.php with synthetic data, no database
$repo = dirname(__FILE__).'/..';
$bw = isset($argv[1]) ? $argv[1] : 'w';
date_default_timezone_set('Europe/Amsterdam');
function fatal($s) { throw new Exception($s); }
function config($k) {
	if ($k == 'TIME_AXIS_GROUPS') return getenv('AXIS') ? 'O=1,2,3|B=4,5,6' : '';
	if ($k == 'TIME_AXIS_BREAKS') return '10:W,20:K,30:G';
	if ($k == 'HIDE_SUBJECTS') return getenv('HIDE') !== false ? getenv('HIDE') : '';
	return ($k == 'TEACHERS_UPPERCASE' || $k == 'GROUPS_UPPERCASE') ? (getenv('UPPER') ? 'true' : 'false') : ''; }
// lessons of the whole week for the time axis (AXIS=1): OVC times, onderbouw
// and bovenbouw differ between 9:50 and 13:20
function db_all_assoc($q) {
	$ob = array(1 => '8:30', '9:10', '10:10', '10:50', '11:30', '12:40', '13:20', '14:10', '14:50', '15:30');
	$bb = array(1 => '8:30', '9:10', '9:50', '10:50', '11:30', '12:10', '13:20', '14:10', '14:50', '15:30');
	$rows = array();
	foreach (array(array($ob, '1a1'), array($bb, '5v.wisb1')) as $set) foreach ($set[0] as $u => $hm) {
		list($h, $m) = explode(':', $hm);
		$rows[] = array('u' => $u, 't' => 3600*$h + 60*$m, 'd' => 2400, 'groups' => $set[1], 'n' => 10);
	}
	return $rows;
}
function db_single_field($q) { return 0; } // no subject_renames or time_axes table
function htmlenc($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
function dereference($array, $key) { if (!array_key_exists($key, $array)) fatal("no $key"); return $array[$key]; }

$common = file_get_contents("$repo/common.php");
preg_match('/function isodayname.*?\n}\n/s', $common, $m); eval($m[0]);
preg_match('/function display_teacher.*?\n}\n/s', $common, $m); eval($m[0]);
preg_match('/function display_group.*?\n}\n/s', $common, $m); eval($m[0]);
foreach (array('time_axis_columns', 'time_axis_column_label', 'time_axis_breaks', 'time_axis_entries', 'project_time_axis', 'subject_renames', 'subject_spelling', 'subject_base', 'group_subject_base', 'split_group', 'display_subject', 'stored_name_candidates', 'subjects_hidden') as $fn) { preg_match('/\nfunction '.$fn.'\(.*?\n}\n/s', $common, $m); eval($m[0]); }
$a = strpos($common, '// which versions are shown in the basisrooster');
$b = strpos($common, 'function master_query(');
eval(substr($common, $a, $b - $a));

eval('?>'.file_get_contents("$repo/schedule.php"));
$index = file_get_contents("$repo/index.php");
$a = strpos($index, "<?php\n\t// the lessons as blocks");
$b = strpos($index, "<?php if (\$bw == 'w') { ?>");
$render = substr($index, $a, $b - $a);

$week_id = 10; $rooster_version = 1; $sisy_id = 2;
$link_tail = '&amp;bw='.$bw.'&amp;wk=">'; $link_tail_tail = '';
// ENTITY=...: whose schedule (default room 153, then the room is left out)
$entity_name = getenv('ENTITY') !== false ? getenv('ENTITY') : '153'; $entity_type = 'LOKAAL'; $entity_multiple = 0;
$ctx = array('empty_egrp_id' => 1);
// DY=1..5: the day view
$dy = getenv('DY') ? (int)getenv('DY') : NULL;
$_GET['q'] = getenv('DY') ? '153' : '';
$bw_global = $bw; $safe_week = 50; $default_week = 50;
function schedule_url($d, $wk = NULL) { return "?q=153&amp;dy=$d"; }
$day_link = getenv('DY') ? 'schedule_url' : NULL;
$thismonday = mktime(0, 0, 0, 12, 7, 2026);

// OVC bovenbouw times
$slot = array(1 => '8:30', '9:10', '9:50', '10:50', '11:30', '12:10', '13:20', '14:10', '14:50', '15:30');
function sec($hm) { list($h, $m) = explode(':', $hm); return 3600*$h + 60*$m; }
$id = 0; $data = array();
function les($d, $u, $groups, $teachers, $o = array()) {
	global $id, $data, $slot;
	$id++;
	$row = array('f_aid' => $id, 'zid' => 1000 + $id, 'f_azid' => 5000 + $id,
		'f_d' => $d, 'f_u' => $u, 'f_t' => $u ? sec($slot[$u]) : 0, 'f_dur' => 2400,
		'f_s' => 'normal', 'f_new' => 0, 'f_changed' => '', 'f_change' => '',
		'f_groups' => $groups, 'f_subjects' => '', 'f_teachers' => $teachers, 'f_locations' => '153',
		'f_base_students_egrp_id' => 2, 'f_week_students_egrp_id' => 2,
		'f_base_match' => 1, 'f_week_match' => 1,
		's_id' => NULL, 's_aid' => NULL, 's_d' => NULL, 's_u' => NULL, 's_t' => NULL,
		's_groups' => NULL, 's_subjects' => NULL, 's_teachers' => NULL, 's_locations' => NULL);
	foreach ($o as $k => $v) $row[$k] = $v;
	$data[$id] = $row;
	return $id;
}
function pair($a, $b) {
	global $data;
	foreach (array(array($a, $b), array($b, $a)) as $p) {
		list($x, $y) = $p;
		$data[$x]['s_id'] = $y; $data[$x]['s_aid'] = $data[$y]['f_aid'];
		foreach (array('d', 'u', 't', 'groups', 'subjects', 'teachers', 'locations') as $k)
			$data[$x]['s_'.$k] = $data[$y]['f_'.$k];
	}
}
// a normal week
for ($d = 1; $d <= 5; $d++) for ($u = 1; $u <= 8; $u += ($d + $u) % 3 ? 1 : 2)
	les($d, $u, ($d+$u)%2 ? '6v.wisnp1' : '5h.wisb1', ($d+$u)%2 ? 'snel' : 'woll');
// cancelled in Zermelo's way: original invalid + cancelled version, same instance
$o = les(1, 9, '4h.re1', 'woll', array('f_s' => 'invalid', 'zid' => 77, 'f_azid' => 100));
$c = les(1, 9, '4h.re1', 'woll', array('f_s' => 'cancelled', 'zid' => 77, 'f_azid' => 101, 'f_change' => 'Uitval'));
pair($o, $c);
// moved lesson: tue 9 -> wed 9 with another teacher
$o = les(2, 9, '5v.wisnp1', 'snel', array('f_s' => 'invalid', 'zid' => 78, 'f_azid' => 110));
$n = les(3, 9, '5v.wisnp1', 'kora', array('zid' => 78, 'f_azid' => 111, 'f_changed' => 'time,teacher', 'f_change' => 'Tijd en docent gewijzigd'));
pair($o, $n);
// moved out of this week
les(5, 9, '3a1', 'kora', array('f_s' => 'invalid', 'zid' => 79));
// extra lesson, and an extra lesson that was cancelled
les(4, 9, '6v.wisa2', 'snel', array('f_s' => 'new', 'f_new' => 1, 'f_change' => 'Extra les'));
les(2, 0, 'Act', '', array('f_s' => 'cancelled', 'f_new' => 1, 'f_t' => sec('16:20'), 'f_dur' => 3000));
// activity without time slot, overlapping lessons on thursday
les(4, 0, 'Act', 'berk,harh,luij,rusm,scgl,wejo,zwip', array('f_t' => sec('10:00'), 'f_dur' => 9000));
// shortened lesson (other time in the same slot)
les(5, 8, '4h.wismp3', 'woll', array('f_t' => sec('15:30'), 'f_dur' => 1800));
// thursday afternoon: two moved lessons of the same group and overlapping
// activities with many teachers (related blocks must stay in one lane)
les(4, 0, '', 'boon,heus,nila,timj,zimy', array('f_subjects' => 'Act', 'f_t' => sec('13:10'), 'f_dur' => 3600));
les(4, 6, '3a1', 'kora', array('f_subjects' => 'wi', 'f_s' => 'invalid'));
les(4, 0, '', 'daal,nila,papv,wata,wilr,yumi,zwip', array('f_subjects' => 'Act', 'f_t' => sec('14:10'), 'f_dur' => 3600));
les(4, 7, '3a1', 'kora', array('f_subjects' => 'wi', 'f_s' => 'invalid'));
les(4, 0, '', 'pien', array('f_subjects' => 'Act', 'f_t' => sec('15:10'), 'f_dur' => 3600));
// a changed meeting: descenders (g) on the first line, with a comment
$o = les(3, 10, '', 'beka,looy,papv,wilr,zwip', array('f_subjects' => 'verg', 'f_locations' => '236', 'f_s' => 'invalid', 'zid' => 90, 'f_azid' => 300));
$n = les(3, 10, '', 'snel', array('f_subjects' => 'verg', 'f_locations' => '236', 'zid' => 90, 'f_azid' => 301));
pair($o, $n);
// a narrow changed lesson (thursday, next to other lessons) with a long comment
$o = les(4, 7, '4h.ges2', 'brir,papv', array('f_s' => 'invalid', 'zid' => 91, 'f_azid' => 310, 'f_locations' => '234'));
$n = les(4, 7, '4h.ges2', 'papv', array('zid' => 91, 'f_azid' => 311, 'f_locations' => '234'));
pair($o, $n);
// a team meeting (hidden with HIDE=teamverg)
les(2, 10, '', 'boez,camp,snel', array('f_subjects' => 'teamverg', 'f_locations' => '106'));
// EMPTY=1: a week without lessons (the axis must still be there)
if (getenv('EMPTY')) $data = array();
// sort like master_query
uasort($data, function ($a, $b) { return [$a['f_d'], $a['f_t'], $a['f_dur']] <=> [$b['f_d'], $b['f_t'], $b['f_dur']]; });
?>
<!DOCTYPE html><html><head><meta charset="UTF-8"><link rel="stylesheet" href="<?=$repo?>/css/style.css">
<script src="<?=$repo?>/js/jquery-3.4.1.min.js"></script>
<script src="<?=$repo?>/js/uitklap.js"></script>
<script src="<?=$repo?>/js/tijdas.js"></script></head>
<body><div class="container"><p><?=$bw == 'b' ? 'Basisrooster' : 'Weekrooster'?> van lokaal 153
<?php eval('?>'.$render); ?>
</div></body></html>
