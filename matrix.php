<?php
// matrix of students and teachers: per student (row) which teacher (column)
// teaches which subjects, from the real groups of Zermelo (courses.php);
// e.g. for mentors and for planning parents' evenings
//
//   matrix.php?q=5v1          a klas (also lesgroepen, afdelingen, students,
//                             more of them with commas)
//   matrix.php?q=5v1&csv      the same as a CSV file (for a spreadsheet)
//
// the version of the groups is the one coupled to week wk (default: this
// week), or else the newest one of the roosterproject; names of students
// only for those who may see names

require_once('common.php');
require_once('html.php');
require_once('schedule.php');

$access_info = get_access_info();
if (!$access_info) {
	header('Location: index.php');
	exit;
}

$weeks = schedule_weeks();
if (!$weeks) fatal("rooster nog niet ingelezen");
$default_week_id = schedule_default_week_id($weeks);
$default_week = $weeks[$default_week_id]['week'];
$week_id = schedule_week_id($weeks, isset($_GET['wk']) ? $_GET['wk'] : '', $default_week_id);
$week = $weeks[$week_id];
if (!canViewProjectSchedules($access_info, $week)) fatal('onvoldoende rechten');
$ctx = schedule_context($weeks, $week_id);
$sisy_id = $ctx['sisy_id'];
$names = canViewProjectNames($access_info, $week);
$q = isset($_GET['q']) ? trim($_GET['q']) : '';

$error = NULL;
$cversion_id = NULL;
if (!course_versions_exist()) $error = 'de echte groepen uit Zermelo (courses.php) zijn er nog niet';
else {
	// the version coupled to the week, or the newest one
	$cversion_id = db_single_field('SELECT cversion_id FROM estgrps WHERE estgrps_id = ?', $ctx['estgrps_id']);
	if (!$cversion_id) $cversion_id = db_single_field(
		'SELECT MAX(cversion_id) FROM course_versions WHERE sisy_id = ?', $sisy_id);
	if (!$cversion_id) $error = 'voor dit roosterproject zijn er nog geen groepen uit Zermelo';
}

// the students of the selection
$students = array();
$notfound = array();
if (!$error) foreach (array_unique(array_filter(array_map('trim', explode(',', $q)), 'strlen')) as $name) {
	$ent = schedule_resolve($name);
	switch ($ent['type']) {
	case 'STAMKLAS':
	case 'LESGROEP':
		$groups = $ent['id'];
		break;
	case 'CATEGORIE':
		$groups = db_single_field(<<<EOQ
			SELECT GROUP_CONCAT(entity_id) FROM entity_zids
			WHERE sisy_id = ? AND parent_entity_id = ?
			EOQ, $sisy_id, $ent['id']);
		break;
	case 'PERSOON':
		$groups = NULL;
		$students[] = (int)$ent['id'];
		continue 2;
	default:
		$notfound[] = $name;
		continue 2;
	}
	if (!$groups) continue;
	$ids = db_single_field(<<<EOQ
		SELECT GROUP_CONCAT(DISTINCT m.entity_id)
		FROM courses AS c
		JOIN course_members AS m ON m.course_id = c.course_id
			AND m.member_role = 'student' AND m.involvement != 'exemption'
			AND m.member_version_created <= ? AND m.member_version_deleted > ?
		WHERE c.sisy_id = ? AND c.entity_id IN ( $groups )
		EOQ, $cversion_id, $cversion_id, $sisy_id);
	if ($ids) $students = array_merge($students, array_map('intval', explode(',', $ids)));
}
$students = array_unique($students);

// per student: name, klas and per teacher the subjects (with the group)
$rows = array();	// student => array('name', 'klas' => array(), 'teachers' => teacher => array(subject))
$teachers = array();	// teacher => number of students
if (count($students)) {
	$in = implode(',', $students);
	foreach (db_all_assoc(<<<EOQ
		SELECT s.entity_name student, u.firstName, u.prefix, u.lastName,
			g.entity_name grp, g.entity_type grp_type, c.subject_code,
			t.entity_name teacher
		FROM course_members AS m
		JOIN courses AS c ON c.course_id = m.course_id AND c.sisy_id = ?
		JOIN entities AS s ON s.entity_id = m.entity_id
		LEFT JOIN users AS u ON u.entity_id = m.entity_id
		LEFT JOIN entities AS g ON g.entity_id = c.entity_id
		LEFT JOIN course_members AS tm ON tm.course_id = c.course_id
			AND tm.member_role = 'teacher'
			AND tm.member_version_created <= ? AND tm.member_version_deleted > ?
		LEFT JOIN entities AS t ON t.entity_id = tm.entity_id
		WHERE m.entity_id IN ( $in ) AND m.member_role = 'student'
		AND m.involvement != 'exemption'
		AND m.member_version_created <= ? AND m.member_version_deleted > ?
		EOQ, $sisy_id, $cversion_id, $cversion_id, $cversion_id, $cversion_id) as $r) {
		$s = $r['student'];
		if (!isset($rows[$s])) $rows[$s] = array('name' => implode(' ', array_filter(array(
			$r['firstName'], $r['prefix'], $r['lastName']), 'strlen')), 'klas' => array(), 'teachers' => array());
		if ($r['grp_type'] == 'STAMKLAS') $rows[$s]['klas'][$r['grp']] = 1;
		if ($r['teacher'] === NULL) continue;
		$subject = $r['subject_code'] != '' ? $r['subject_code'] : $r['grp'];
		$rows[$s]['teachers'][$r['teacher']][$subject] = 1;
	}
	foreach ($rows as $s => $r) foreach ($r['teachers'] as $t => $x)
		$teachers[$t] = (isset($teachers[$t]) ? $teachers[$t] : 0) + 1;
}
// teachers with the most students first, then by name
uksort($teachers, function ($a, $b) use ($teachers) {
	return $teachers[$b] <=> $teachers[$a] ?: strcmp($a, $b);
});
// students by klas, then name (or number)
uksort($rows, function ($a, $b) use ($rows, $names) {
	return strcmp(implode(',', array_keys($rows[$a]['klas'])), implode(',', array_keys($rows[$b]['klas']))) ?:
		($names ? strcmp($rows[$a]['name'], $rows[$b]['name']) : 0) ?: strcmp($a, $b);
});

function cell_subjects($subjects) {
	return implode(', ', array_map(function ($v) { return plain(display_subject(htmlenc($v))); }, array_keys($subjects)));
}

if (isset($_GET['csv'])) {
	header('Content-Type: text/csv; charset=UTF-8');
	header('Content-Disposition: attachment; filename="matrix-'.preg_replace('/[^A-Za-z0-9.]+/', '_', $q).'.csv"');
	$out = fopen('php://output', 'w');
	fwrite($out, "\xEF\xBB\xBF");	// so that spreadsheets read UTF-8
	$head = array('leerling');
	if ($names) $head[] = 'naam';
	$head[] = 'klas';
	foreach ($teachers as $t => $n) $head[] = plain(display_teacher($t));
	fputcsv($out, $head, ';');
	foreach ($rows as $s => $r) {
		$line = array(html_entity_decode($s));
		if ($names) $line[] = html_entity_decode($r['name'], ENT_QUOTES, 'UTF-8');
		$line[] = implode(',', array_keys($r['klas']));
		foreach ($teachers as $t => $n) $line[] = isset($r['teachers'][$t]) ? cell_subjects($r['teachers'][$t]) : '';
		fputcsv($out, $line, ';');
	}
	fclose($out);
	exit;
}

// links to the schedule (index.php) of the week
$link_tail = '&amp;bw=w&amp;wk='.($week['week'] == $default_week ? '' : $week['week']).'">';
function index_link($target, $text = NULL) {
	global $link_tail;
	return '<a href="index.php?q='.urlencode($target).$link_tail.($text !== NULL ? $text : htmlenc($target)).'</a>';
}

html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
<div class="noprint">
<form method="GET" accept-charset="UTF-8">
<input type="submit" value="Matrix leerlingen &times; docenten van:">
<input name="q" size="40" value="<?=htmlenc($q)?>" placeholder="klas, lesgroep, afdeling of leerlingen, met komma's">
<input type="hidden" name="wk" value="<?=$week['week'] == $default_week ? '' : $week['week']?>">
<?php if (count($notfound)) { ?>
<span class="error">niet gevonden: <?=htmlenc(implode(', ', $notfound))?></span>
<?php } ?>
</form>
</div>
<?php if ($error) { ?>
<p class="error"><?=$error?>
<?php } else if (!count($rows)) { ?>
<p>Geef hierboven een klas, lesgroep, afdeling of leerlingen op.
<?php } else { ?>
<p>Leerlingen &times; docenten volgens Zermelo (groepen v<?=course_version_number($cversion_id)?>, week <?=$week['week']?>),
<?=count($rows)?> leerlingen, <?=count($teachers)?> docenten.
<a href="?q=<?=urlencode($q)?>&amp;wk=<?=$week['week'] == $default_week ? '' : $week['week']?>&amp;csv">[download als CSV]</a>
<div class="naast-scroll">
<table class="info matrix">
<tr><th>leerling</th><?php if ($names) { ?><th>naam</th><?php } ?><th>klas</th>
<?php	foreach ($teachers as $t => $n) { ?><th><?=index_link($t, display_teacher($t))?></th><?php } ?></tr>
<?php	foreach ($rows as $s => $r) { ?>
<tr><td><?=index_link($s)?></td><?php if ($names) { ?><td><?=$r['name']?></td><?php } ?>
<td><?=implode(', ', array_map(function ($k) { return index_link($k, display_group($k)); }, array_keys($r['klas'])))?></td>
<?php		foreach ($teachers as $t => $n) { ?><td><?=isset($r['teachers'][$t]) ? htmlenc(cell_subjects($r['teachers'][$t])) : ''?></td><?php } ?></tr>
<?php	} ?>
</table>
</div>
<?php }
html_end(); ?>
