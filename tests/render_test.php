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

require(dirname(__FILE__).'/fixture_lessons.php');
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
