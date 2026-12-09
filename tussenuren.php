<?php
// tussenuren per student: lesson periods without a lesson between the first
// and the last lesson of a day (see schedule_tussenuren() in schedule.php)
//
//   tussenuren.php?q=5v1&wk=50&bw=w      a klas, lesgroep, afdeling or
//                                        students (more with commas)
//
// bw=w counts the weekrooster (without uitval and lessons that the student
// is unenrolled from), bw=b the basisrooster

require_once('common.php');
require_once('html.php');
require_once('schedule.php');

$access_info = get_access_info();
if (!$access_info) {
	header('Location: index.php');
	exit;
}

$bw = (isset($_GET['bw']) && $_GET['bw'] == 'b') ? 'b' : 'w';
$weeks = schedule_weeks();
if (!$weeks) fatal("rooster nog niet ingelezen");
$default_week_id = schedule_default_week_id($weeks);
$default_week = $weeks[$default_week_id]['week'];
$week_id = schedule_week_id($weeks, isset($_GET['wk']) ? $_GET['wk'] : '', $default_week_id);
$week = $weeks[$week_id];
$safe_week = $week['week'];
if (!canViewProjectSchedules($access_info, $week)) fatal('onvoldoende rechten');
$ctx = schedule_context($weeks, $week_id);
$names = canViewProjectNames($access_info, $week);
$q = isset($_GET['q']) ? trim($_GET['q']) : '';
$wk_param = $safe_week == $default_week ? '' : $safe_week;

// the students of the selection
$students = array();
$notfound = array();
foreach (array_unique(array_filter(array_map('trim', explode(',', $q)), 'strlen')) as $name) {
	$ent = schedule_resolve($name);
	switch ($ent['type']) {
	case 'STAMKLAS':
	case 'LESGROEP':
		$groups = $ent['id'];
		break;
	case 'CATEGORIE':
		$groups = db_single_field(<<<EOQ
			SELECT GROUP_CONCAT(entity_id) FROM entity_zids
			WHERE sisy_id = ? AND bos_id = ? AND parent_entity_id = ?
			EOQ, $ctx['sisy_id'], $ctx['bos_id'], $ent['id']);
		break;
	case 'PERSOON':
		$students[] = (int)$ent['id'];
		continue 2;
	default:
		$notfound[] = $name;
		continue 2;
	}
	if (!$groups) continue;
	$lln = lln_query($groups, $ctx['rooster_version'], $ctx['participations_version'],
		$ctx['week_id'], $ctx['estgrps_id']);
	if ($lln) $students = array_merge($students, array_map('intval', explode(',', $lln)));
}
$students = array_unique($students);

// the lessons of all students at once, then per student
$rows = array();
if (count($students)) {
	$ent = array('type' => 'PERSOON', 'name' => '', 'id' => implode(',', $students), 'multiple' => 1);
	$data = db_build_assoc_rekey(master_query($ent['id'], 'students', $ctx['rooster_version'],
		$ctx['participations_version'], $ctx['week_id'], $ctx['estgrps_id']));
	$members = schedule_egrp_members($data);
	$axis = project_time_axis($ctx['sisy_id']);
	$info = db_all_assoc_rekey(<<<EOQ
		SELECT e.entity_id, e.entity_name, u.firstName, u.prefix, u.lastName, u.isStudent
		FROM entities AS e LEFT JOIN users AS u USING (entity_id)
		WHERE e.entity_id IN ( {$ent['id']} )
		EOQ);
	foreach ($students as $s) {
		if (!isset($info[$s]) || !$info[$s]['isStudent']) continue;
		$items = schedule_attended(schedule_lessons(schedule_student_data($data, $s, $members),
			$bw, $ctx['empty_egrp_id']));
		$t = schedule_tussenuren($items, $axis);
		$rows[] = array('student' => $info[$s]['entity_name'],
			'name' => implode(' ', array_filter(array($info[$s]['firstName'], $info[$s]['prefix'],
				$info[$s]['lastName']), 'strlen')),
			'days' => $t, 'total' => array_sum($t), 'lessons' => count($items));
	}
	usort($rows, function ($a, $b) { return $b['total'] <=> $a['total'] ?: strcmp($a['student'], $b['student']); });
}

function index_link($target, $text = NULL) {
	global $bw, $wk_param;
	return '<a href="index.php?q='.urlencode($target).'&amp;bw='.$bw.'&amp;wk='.$wk_param.'">'.
		($text !== NULL ? $text : htmlenc($target)).'</a>';
}

html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
<div class="noprint">
<form method="GET" accept-charset="UTF-8">
<input type="submit" value="Tussenuren van:">
<input name="q" size="40" value="<?=htmlenc($q)?>" placeholder="klas, lesgroep, afdeling of leerlingen, met komma's">
<select name="bw" onchange="this.form.submit()">
<option value="w"<?=$bw == 'w' ? ' selected' : ''?>>weekrooster</option>
<option value="b"<?=$bw == 'b' ? ' selected' : ''?>>basisrooster</option>
</select>
<select name="wk" onchange="this.form.submit()">
<?php foreach ($weeks as $w) { ?>
<option value="<?=$w['week'] == $default_week ? '' : $w['week']?>"<?=$w['week'] == $safe_week ? ' selected' : ''?>>week <?=$w['week']?></option>
<?php } ?>
</select>
<?php if (count($notfound)) { ?>
<span class="error">niet gevonden: <?=htmlenc(implode(', ', $notfound))?></span>
<?php } ?>
</form>
</div>
<?php if (!count($rows)) { ?>
<p>Geef hierboven een klas, lesgroep, afdeling of leerlingen op.
<?php } else {
	$sum = array_sum(array_column($rows, 'total')); ?>
<p>Tussenuren in het <?=$bw == 'b' ? 'basisrooster' : 'weekrooster'?> van week <?=$safe_week?>:
<?=count($rows)?> leerlingen, samen <?=$sum?>, gemiddeld <?=number_format($sum/count($rows), 1, ',', '')?> per leerling.
Een tussenuur is een lesuur zonder les tussen de eerste en de laatste les van een dag<?=$bw == 'w' ? ' (uitval telt niet als les)' : ''?>.
<table class="matrix">
<tr><th>leerling</th><?php if ($names) { ?><th>naam</th><?php } ?>
<?php	for ($d = 1; $d <= 5; $d++) { ?><th><?=isodayname($d)?></th><?php } ?><th>totaal</th><th>lessen</th></tr>
<?php	foreach ($rows as $r) { ?>
<tr><td><?=index_link($r['student'])?></td><?php if ($names) { ?><td><?=$r['name']?></td><?php } ?>
<?php		for ($d = 1; $d <= 5; $d++) { ?><td class="getal"><?=$r['days'][$d] ? $r['days'][$d] : ''?></td><?php } ?>
<td class="getal"><b><?=$r['total']?></b></td><td class="getal"><?=$r['lessons']?></td></tr>
<?php	} ?>
</table>
<?php }
html_end(); ?>
