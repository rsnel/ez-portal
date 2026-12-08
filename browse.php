<?php
// info pages: browse everything that ez-portal knows
// browse.php                  overview of all schoolInSchoolYears (roosterprojecten)
// browse.php?sisy=ID          one schoolInSchoolYear: weeks, departments and
//                             groups, teachers, rooms, subjects, students, holidays
// browse.php?week=ID          one week: all versions and the changes in it
// browse.php?e=ID             one entity (person, group, room, subject, department)

require_once('common.php');
require_once('html.php');
require_once('clusters.php');

$access_info = get_access_info();

if (!$access_info) {
	header('Location: https://'.$_SERVER['HTTP_HOST'].dirname($_SERVER['PHP_SELF']).'/');
	exit;
}

// link to the schedule of $name (names in the database are already html encoded)
function rlink($name, $text = NULL, $wk = '') {
	// same encoding as make_link() in index.php
	return '<a href="index.php?q='.urlencode($name).
		'&amp;bw=w&amp;wk='.urlencode($wk).'">'.($text === NULL ? $name : $text).'</a>';
}

// link to an info page
function blink($params, $text) {
	return '<a href="browse.php?'.http_build_query($params, '', '&amp;').'">'.$text.'</a>';
}

// a comma separated list of names, every name links to its schedule
// $display: function that says how the names are shown (display_teacher, ...)
function rlinks($names, $wk = '', $display = NULL) {
	if ($names == '') return '';
	return implode(', ', array_map(function ($n) use ($wk, $display) {
		return rlink($n, $display ? $display($n) : NULL, $wk); }, explode(',', $names)));
}

// link to the schedule of a group, shown with display_group()
function glink($name) {
	return rlink($name, display_group($name));
}

function hhmm($seconds) {
	return sprintf('%d:%02d', intdiv((int)$seconds, 3600), intdiv((int)$seconds%3600, 60));
}

// Dutch names for the stored states and change flags
function state_name($state) {
	static $names = array('normal' => 'normaal', 'cancelled' => 'uitval',
		'new' => 'extra', 'invalid' => 'vervangen');
	return isset($names[$state]) ? $names[$state] : $state;
}

function changed_names($changed) {
	static $names = array('time' => 'tijd', 'location' => 'lokaal',
		'teacher' => 'docent', 'group' => 'groep');
	if ($changed == '') return '';
	return implode(', ', array_map(function ($c) use ($names) {
		return isset($names[$c]) ? $names[$c] : $c; }, explode(',', $changed)));
}

function yesno($bool) {
	return $bool ? 'ja' : 'nee';
}

function get_sisy($sisy_id) {
	$sisy = db_single_row('SELECT * FROM sisys WHERE sisy_id = ?', $sisy_id);
	if (!$sisy) fatal("roosterproject $sisy_id bestaat niet");
	return $sisy;
}

function require_allowed($sisy) {
	global $access_info;
	if (!canViewProjectSchedules($access_info, $sisy)) {
		html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
Je hebt geen rechten om de gegevens van dit roosterproject te bekijken.
<?php		html_end();
		exit;
	}
}

function show_names($sisy) {
	global $access_info;
	return canViewProjectNames($access_info, $sisy);
}

function full_name($user) {
	return implode(' ', array_filter(array($user['firstName'], $user['prefix'], $user['lastName']),
		function ($part) { return $part != ''; }));
}

function header_links($extra = '') { ?>
<p class="noprint"><a href="index.php">rooster</a> &middot; <?=blink(array(), 'overzicht')?><?=$extra?></p>
<?php }

function page_overview() {
	global $access_info;
	$sisys = db_all_assoc(<<<EOQ
		SELECT s.*,
			( SELECT COUNT(*) FROM weeks w WHERE w.sisy_id = s.sisy_id ) n_weeks,
			( SELECT COUNT(DISTINCT r.week_id) FROM roosters r
				JOIN weeks w USING (week_id)
				WHERE w.sisy_id = s.sisy_id AND r.rooster_ok = 1 ) n_synced,
			( SELECT GROUP_CONCAT(b.bos_name ORDER BY b.bos_name SEPARATOR ', ')
				FROM boss b WHERE b.sisy_id = s.sisy_id ) branches
		FROM sisys s
		ORDER BY sisy_year DESC, sisy_id DESC
		EOQ);

	$stats = db_single_row(<<<EOQ
		SELECT ( SELECT COUNT(*) FROM log ) log_rows,
			( SELECT COUNT(*) FROM appointments ) appointments,
			( SELECT COUNT(*) FROM participations ) participations,
			( SELECT COUNT(*) FROM roosters ) roosters,
			( SELECT WKTM(MAX(week_last_sync)) FROM weeks ) last_sync
		EOQ);

	$types = db_all_assoc_rekey(<<<EOQ
		SELECT entity_type, COUNT(*) FROM entities GROUP BY entity_type
		EOQ);

	html_start($_SERVER['EZ_PORTAL_INSTITUTION'].' - info');
	header_links(); ?>
<h3>Roosterprojecten</h3>
<table class="info">
<tr><th>jaar</th><th>project</th><th>school</th><th>vestigingen</th><th>gearchiveerd</th>
<th>roosters zichtbaar voor</th><th>weken (ingelezen/totaal)</th></tr>
<?php	foreach ($sisys as $sisy) {
		$who = array();
		if ($sisy['employeeCanViewProjectSchedules']) $who[] = 'medewerkers';
		if ($sisy['studentCanViewProjectSchedules']) $who[] = 'leerlingen';
		$name = $sisy['sisy_project'] != '' ? $sisy['sisy_project'] : '(zonder naam)';
		if (canViewProjectSchedules($access_info, $sisy))
			$name = blink(array('sisy' => $sisy['sisy_id']), $name); ?>
<tr><td><?=$sisy['sisy_year']?></td><td><?=$name?></td><td><?=$sisy['sisy_school']?></td>
<td><?=$sisy['branches']?></td><td><?=yesno($sisy['sisy_archived'])?></td>
<td><?=implode(', ', $who)?></td><td><?=$sisy['n_synced']?>/<?=$sisy['n_weeks']?></td></tr>
<?php	} ?>
</table>
<h3>Database</h3>
<table class="info">
<tr><td>afspraakversies (log)</td><td><?=$stats['log_rows']?></td></tr>
<tr><td>verschillende afspraken</td><td><?=$stats['appointments']?></td></tr>
<tr><td>deelnames</td><td><?=$stats['participations']?></td></tr>
<tr><td>roosterversies</td><td><?=$stats['roosters']?></td></tr>
<?php	foreach ($types as $type => $count) { ?>
<tr><td><?=strtolower($type)?></td><td><?=$count?></td></tr>
<?php	} ?>
<tr><td>laatste synchronisatie</td><td><?=$stats['last_sync']?></td></tr>
</table>
<?php	html_end();
}

// the stamklas of every student in a schoolInSchoolYear, returns
// array(entity_id => stamklas name(s), how it was determined)
// - from the estimated basisgroepen (estgrps) if there are any, they are
//   made from a complete week with a basisrooster
// - otherwise from the newest synced week: the stamklas that occurs most
//   often in the lessons that the student takes part in
// are there real groups from Zermelo (courses.php) for this project? returns
// the time of the last run that saw them, or NULL
function courses_seen($sisy_id) {
	static $cache = array();
	if (array_key_exists($sisy_id, $cache)) return $cache[$sisy_id];
	$has = db_single_field(<<<EOQ
		SELECT COUNT(*) FROM information_schema.tables
		WHERE table_schema = DATABASE() AND table_name = 'course_versions'
		EOQ);
	return $cache[$sisy_id] = $has && db_single_field(
		'SELECT COUNT(*) FROM course_versions WHERE sisy_id = ?', $sisy_id) ? db_single_field(
		'SELECT WKTM(MAX(course_seen)) FROM courses WHERE sisy_id = ?', $sisy_id) : NULL;
}

// the current students of every group from courses (not those with an
// exemption): array(group entity name => array(student entity_id, ...))
function course_group_students($sisy_id, $types = array('LESGROEP', 'STAMKLAS')) {
	$out = array();
	if (!courses_seen($sisy_id)) return $out;
	foreach (db_all_assoc(<<<EOQ
		SELECT g.entity_name grp, m.entity_id student
		FROM courses AS c
		JOIN course_members AS m ON m.course_id = c.course_id
			AND m.member_version_deleted = 2147483647 AND m.member_role = 'student'
		JOIN entities AS g ON g.entity_id = c.entity_id
		WHERE c.sisy_id = ? AND m.involvement != 'exemption'
		AND FIND_IN_SET(g.entity_type, ?)
		EOQ, $sisy_id, implode(',', $types)) as $r)
		$out[$r['grp']][] = $r['student'];
	return $out;
}

function student_stamklassen($sisy_id) {
	// the real stamklassen from Zermelo, if they are there
	if (courses_seen($sisy_id)) {
		$map = array();
		foreach (course_group_students($sisy_id, array('STAMKLAS')) as $grp => $students)
			foreach ($students as $s) $map[$s][] = $grp;
		if (count($map)) {
			foreach ($map as &$groups) {
				sort($groups);
				$groups = implode(',', array_unique($groups));
			}
			return array($map, 'uit Zermelo (lesgroepen), bijgewerkt '.courses_seen($sisy_id));
		}
	}
	$estgrps_id = db_single_field(<<<EOQ
		SELECT MAX(estgrps_id)
		FROM estgrps
		JOIN pversions USING (pversion_id)
		JOIN weeks USING (week_id)
		WHERE sisy_id = ?
		EOQ, $sisy_id);

	if ($estgrps_id) {
		$map = db_all_assoc_rekey(<<<EOQ
			SELECT ee.entity_id, GROUP_CONCAT(DISTINCT g.entity_name ORDER BY g.entity_name)
			FROM estgrp2ppl AS ep
			JOIN entities AS g ON g.entity_id = ep.entity_id AND g.entity_type = 'STAMKLAS'
			JOIN entities2egrps AS ee ON ee.egrp_id = ep.egrp_id
			WHERE ep.estgrps_id = ?
			GROUP BY ee.entity_id
			EOQ, $estgrps_id);
		$week = db_single_row(<<<EOQ
			SELECT year, week FROM estgrps
			JOIN pversions USING (pversion_id) JOIN weeks USING (week_id)
			WHERE estgrps_id = ?
			EOQ, $estgrps_id);
		return array($map, 'uit de basisgroepen van week '.$week['year'].'-'.$week['week']);
	}

	$week = db_single_row(<<<EOQ
		SELECT week_id, year, week FROM weeks
		JOIN roosters USING (week_id)
		WHERE sisy_id = ? AND rooster_ok = 1
		AND year*100 + week <= YEAR(NOW())*100 + WEEK(NOW(), 3)
		ORDER BY year DESC, week DESC
		EOQ, $sisy_id);
	if (!$week) $week = db_single_row(<<<EOQ
		SELECT week_id, year, week FROM weeks
		JOIN roosters USING (week_id)
		WHERE sisy_id = ? AND rooster_ok = 1
		ORDER BY year, week
		EOQ, $sisy_id);
	if (!$week) return array(array(), 'niet beschikbaar (nog geen rooster ingelezen)');

	$counts = db_all_assoc(<<<EOQ
		SELECT st.entity_id, g.entity_name, COUNT(*) n
		FROM log AS l
		JOIN appointments AS a USING (appointment_id)
		JOIN entities2egrps AS ge ON ge.egrp_id = a.groups_egrp_id
		JOIN entities AS g ON g.entity_id = ge.entity_id AND g.entity_type = 'STAMKLAS'
		JOIN participations AS p ON p.week_id = l.week_id
			AND p.appointment_instance_zid = l.appointment_instance_zid
			AND p.participations_version_deleted = 2147483647
		JOIN entities2egrps AS st ON st.egrp_id = p.students_egrp_id
		WHERE l.week_id = ? AND l.rooster_version_deleted = 2147483647
		GROUP BY st.entity_id, g.entity_id
		EOQ, $week['week_id']);

	$best = array();
	foreach ($counts as $c) {
		if (!isset($best[$c['entity_id']]) || $c['n'] > $best[$c['entity_id']]['n'])
			$best[$c['entity_id']] = $c;
		else if ($c['n'] == $best[$c['entity_id']]['n'])
			$best[$c['entity_id']]['entity_name'] .= ','.$c['entity_name'];
	}
	$map = array();
	foreach ($best as $id => $c) $map[$id] = $c['entity_name'];
	return array($map, 'geschat uit de lessen van week '.$week['year'].'-'.$week['week']);
}

// the clusterlijnen of every department of a project, inferred from the
// schedule (see clusters.php): the base slots of every lesgroep from the
// newest version of all weeks (normal and cancelled lessons, no extra ones),
// the students from the newest synced week up to now;
// returns array(department name => list of lines)
function project_clusterlijnen($sisy_id) {
	$rows = db_all_assoc(<<<EOQ
		SELECT c.entity_name cat, g.entity_name grp, a.appointment_day d,
			a.appointment_timeSlot u, TIME_TO_SEC(a.appointment_time) t,
			COUNT(DISTINCT w.week_id) n
		FROM weeks AS w
		JOIN log AS l ON l.week_id = w.week_id
		JOIN appointments AS a ON a.appointment_id = l.appointment_id
		JOIN entities2egrps AS ge ON ge.egrp_id = a.groups_egrp_id
		JOIN entities AS g ON g.entity_id = ge.entity_id AND g.entity_type = 'LESGROEP'
		JOIN entity_zids AS gz ON gz.entity_id = g.entity_id AND gz.sisy_id = w.sisy_id
		JOIN entities AS c ON c.entity_id = gz.parent_entity_id
		WHERE w.sisy_id = ? AND l.rooster_version_deleted = 2147483647
		AND l.appointment_state IN ('normal', 'cancelled') AND NOT l.appointment_new
		AND a.appointment_day BETWEEN 1 AND 5
		GROUP BY g.entity_id, a.appointment_day, a.appointment_timeSlot, a.appointment_time
		EOQ, $sisy_id);
	$weeks = db_all_assoc_rekey(<<<EOQ
		SELECT g.entity_name, COUNT(DISTINCT w.week_id)
		FROM weeks AS w
		JOIN log AS l ON l.week_id = w.week_id
		JOIN appointments AS a ON a.appointment_id = l.appointment_id
		JOIN entities2egrps AS ge ON ge.egrp_id = a.groups_egrp_id
		JOIN entities AS g ON g.entity_id = ge.entity_id AND g.entity_type = 'LESGROEP'
		WHERE w.sisy_id = ? AND l.rooster_version_deleted = 2147483647
		AND l.appointment_state IN ('normal', 'cancelled') AND NOT l.appointment_new
		GROUP BY g.entity_id
		EOQ, $sisy_id);

	// slot keys sort by day, period, start time
	$counts = array();
	$cat_of = array();
	foreach ($rows as $r) {
		$key = sprintf('%d|%02d|%05d', $r['d'], $r['u'], $r['t']);
		$counts[$r['grp']][$key] = $r['n'];
		$cat_of[$r['grp']] = $r['cat'];
	}

	// students per lesgroep: the real groups from Zermelo, otherwise from
	// the newest synced week up to now
	$students = course_group_students($sisy_id, array('LESGROEP'));
	$week = count($students) ? NULL : db_single_row(<<<EOQ
		SELECT week_id FROM weeks
		JOIN roosters USING (week_id)
		WHERE sisy_id = ? AND rooster_ok = 1
		AND year*100 + week <= YEAR(NOW())*100 + WEEK(NOW(), 3)
		ORDER BY year DESC, week DESC
		EOQ, $sisy_id);
	if ($week) foreach (db_all_assoc(<<<EOQ
		SELECT g.entity_name grp, st.entity_id student
		FROM log AS l
		JOIN appointments AS a ON a.appointment_id = l.appointment_id
		JOIN entities2egrps AS ge ON ge.egrp_id = a.groups_egrp_id
		JOIN entities AS g ON g.entity_id = ge.entity_id AND g.entity_type = 'LESGROEP'
		JOIN participations AS p ON p.week_id = l.week_id
			AND p.appointment_instance_zid = l.appointment_instance_zid
			AND p.participations_version_deleted = 2147483647
		JOIN entities2egrps AS st ON st.egrp_id = p.students_egrp_id
		WHERE l.week_id = ? AND l.rooster_version_deleted = 2147483647
		GROUP BY g.entity_id, st.entity_id
		EOQ, $week['week_id']) as $r) $students[$r['grp']][] = $r['student'];

	$by_cat = array();
	foreach ($counts as $grp => $c)
		$by_cat[$cat_of[$grp]][$grp] = cluster_base_slots($c, isset($weeks[$grp]) ? $weeks[$grp] : 0);
	uksort($by_cat, 'strnatcasecmp');
	$out = array();
	foreach ($by_cat as $cat => $groups) {
		$lines = cluster_lines($groups, $students);
		if (count($lines)) $out[$cat] = $lines;
	}
	return $out;
}

// a slot key ('day|period|start') as it is shown: di5, or di 14:10 without period
function slot_name($key) {
	list($d, $u, $t) = explode('|', $key);
	return isodayname((int)$d).((int)$u ? (int)$u : ' '.hhmm((int)$t));
}

function page_sisy($sisy_id) {
	$sisy = get_sisy($sisy_id);
	require_allowed($sisy);
	config_project($sisy_id);
	$names = show_names($sisy);

	$weeks = db_all_assoc(<<<EOQ
		SELECT w.week_id, w.year, w.week, UNIX_TIMESTAMP(w.monday_timestamp) monday,
			w.ma, w.di, w.wo, w.do, w.vr, WKTM(w.week_last_sync) last_sync,
			( SELECT COUNT(*) FROM roosters r
				WHERE r.week_id = w.week_id AND r.rooster_ok = 1 ) rv,
			( SELECT r.rooster_type FROM roosters r
				WHERE r.week_id = w.week_id AND r.rooster_ok = 1
				ORDER BY r.rooster_id DESC LIMIT 1 ) rtype,
			( SELECT COUNT(*) FROM pversions p
				WHERE p.week_id = w.week_id AND p.pversion_ok = 1 ) pv
		FROM weeks w
		WHERE w.sisy_id = ?
		ORDER BY w.year, w.week
		EOQ, $sisy_id);

	$holidays = db_all_assoc(<<<EOQ
		SELECT holiday_name, holiday_start, holiday_end FROM holidays
		WHERE sisy_id = ? ORDER BY holiday_start
		EOQ, $sisy_id);

	$cats = db_all_assoc(<<<EOQ
		SELECT c.entity_id cat_id, c.entity_name cat_name,
			g.entity_id, g.entity_name, g.entity_type
		FROM entity_zids AS cz
		JOIN entities AS c ON c.entity_id = cz.entity_id
		LEFT JOIN entity_zids AS gz ON gz.parent_entity_id = c.entity_id
			AND gz.sisy_id = cz.sisy_id
		LEFT JOIN entities AS g ON g.entity_id = gz.entity_id AND g.entity_visible
		WHERE cz.sisy_id = ? AND c.entity_type = 'CATEGORIE' AND c.entity_visible
		ORDER BY c.entity_name, g.entity_name
		EOQ, $sisy_id);

	$docfilter = config('DOCFILTER');
	$teachers = db_all_assoc(<<<EOQ
		SELECT e.entity_id, e.entity_name, u.*
		FROM entity_zids AS z
		JOIN entities AS e USING (entity_id)
		JOIN users AS u USING (entity_id)
		WHERE z.sisy_id = ? AND u.isEmployee AND e.entity_visible AND $docfilter
		ORDER BY e.entity_name
		EOQ, $sisy_id);

	$students = db_all_assoc(<<<EOQ
		SELECT e.entity_id, e.entity_name, u.*
		FROM entity_zids AS z
		JOIN entities AS e USING (entity_id)
		JOIN users AS u USING (entity_id)
		WHERE z.sisy_id = ? AND u.isStudent AND e.entity_visible
		ORDER BY e.entity_name
		EOQ, $sisy_id);

	list($stamklas, $stamklas_source) = student_stamklassen($sisy_id);
	$per_stamklas = array();
	foreach ($students as &$st) {
		$st['stamklas'] = isset($stamklas[$st['entity_id']]) ? $stamklas[$st['entity_id']] : '';
		foreach (explode(',', $st['stamklas']) as $k) if ($k != '') {
			if (!isset($per_stamklas[$k])) $per_stamklas[$k] = 0;
			$per_stamklas[$k]++;
		}
	}
	unset($st);
	usort($students, function ($a, $b) {
		// students without stamklas at the end
		return ($a['stamklas'] == '') <=> ($b['stamklas'] == '') ?:
			strnatcasecmp($a['stamklas'], $b['stamklas']) ?:
			strnatcasecmp($a['entity_name'], $b['entity_name']);
	});

	$rooms = db_all_assoc(<<<EOQ
		SELECT e.entity_id, e.entity_name
		FROM entity_zids AS z
		JOIN entities AS e USING (entity_id)
		WHERE z.sisy_id = ? AND e.entity_type = 'LOKAAL' AND e.entity_visible
		ORDER BY e.entity_name
		EOQ, $sisy_id);

	// subjects have no zid, so we take the subjects that occur in the appointments
	$subjects = db_all_assoc(<<<EOQ
		SELECT DISTINCT e.entity_id, e.entity_name
		FROM weeks AS w
		JOIN log AS l USING (week_id)
		JOIN appointments AS a USING (appointment_id)
		JOIN entities2egrps AS ee ON ee.egrp_id = a.subjects_egrp_id
		JOIN entities AS e ON e.entity_id = ee.entity_id
		WHERE w.sisy_id = ? AND e.entity_type = 'VAK'
		ORDER BY e.entity_name
		EOQ, $sisy_id);

	html_start($_SERVER['EZ_PORTAL_INSTITUTION'].' - '.$sisy['sisy_project']);
	header_links(); ?>
<h2><?=$sisy['sisy_project']?> (<?=$sisy['sisy_year']?>)</h2>
<p><?=$sisy['sisy_school']?><?=$sisy['sisy_archived'] ? ', gearchiveerd' : ''?>.
<a href="#weken">weken</a> &middot; <a href="#afdelingen">afdelingen en groepen</a> &middot;
<a href="#docenten">docenten</a> &middot; <a href="#lokalen">lokalen</a> &middot;
<a href="#vakken">vakken</a> &middot; <a href="#clusterlijnen">clusterlijnen</a> &middot;
<a href="#leerlingen">leerlingen</a> &middot;
<a href="#vakanties">vakanties</a></p>

<h3 id="weken">Weken</h3>
<table class="info">
<tr><th>week</th><th>maandag</th><th>lesdagen</th><th>roosterversies</th><th>type</th>
<th>deelnameversies</th><th>laatste synchronisatie</th><th></th></tr>
<?php	foreach ($weeks as $w) {
		$days = '';
		foreach (array('ma', 'di', 'wo', 'do', 'vr') as $d)
			$days .= $w[$d] ? $d.' ' : '<del>'.$d.'</del> '; ?>
<tr><td><?=blink(array('week' => $w['week_id']), $w['year'].'-'.$w['week'])?></td>
<td><?=date('j-n', $w['monday'])?></td><td><?=$days?></td>
<td><?=$w['rv']?></td><td><?=$w['rtype']?></td><td><?=$w['pv']?></td>
<td><?=$w['last_sync']?></td>
<td><?=$w['rv'] ? '<a href="index.php?q=*&amp;bw=w&amp;wk='.$w['week'].'">rooster</a>' : ''?></td></tr>
<?php	} ?>
</table>

<h3 id="afdelingen">Afdelingen en groepen</h3>
<table class="info">
<tr><th>afdeling</th><th>stamklassen</th><th>lesgroepen</th></tr>
<?php	$by_cat = array();
	foreach ($cats as $row) {
		if (!isset($by_cat[$row['cat_id']]))
			$by_cat[$row['cat_id']] = array('name' => $row['cat_name'],
				'STAMKLAS' => array(), 'LESGROEP' => array());
		if ($row['entity_id']) $by_cat[$row['cat_id']][$row['entity_type']][] =
			glink($row['entity_name']).($row['entity_type'] == 'STAMKLAS' &&
				isset($per_stamklas[$row['entity_name']]) ?
				'&nbsp;<span class="tiny">('.$per_stamklas[$row['entity_name']].')</span>' : '');
	}
	foreach ($by_cat as $cat_id => $cat) { ?>
<tr><td><?=glink($cat['name'])?> <?=blink(array('e' => $cat_id), '&#9432;')?></td>
<td><?=implode(' ', $cat['STAMKLAS'])?></td>
<td><?=implode(' ', $cat['LESGROEP'])?></td></tr>
<?php	} ?>
</table>

<h3 id="docenten">Docenten (<?=count($teachers)?>)</h3>
<table class="info">
<tr><th>afkorting</th><?=$names ? '<th>naam</th>' : ''?><th>rollen</th></tr>
<?php	foreach ($teachers as $t) { ?>
<tr><td><?=rlink($t['entity_name'], display_teacher($t['entity_name']))?> <?=blink(array('e' => $t['entity_id']), '&#9432;')?></td>
<?=$names ? '<td>'.full_name($t).'</td>' : ''?><td><?=implode(', ', roles($t))?></td></tr>
<?php	} ?>
</table>

<h3 id="lokalen">Lokalen (<?=count($rooms)?>)</h3>
<p class="lijst"><?php foreach ($rooms as $r) echo(rlink($r['entity_name']).' '); ?></p>

<h3 id="vakken">Vakken (<?=count($subjects)?>)</h3>
<p class="lijst"><?php foreach ($subjects as $v) echo(rlink($v['entity_name'], substr(display_subject($v['entity_name']), 1)).' '); ?></p>

<h3 id="clusterlijnen">Clusterlijnen</h3>
<p>Lesgroepen van een afdeling die tegelijk geroosterd zijn (een leerling volgt
per lijn &eacute;&eacute;n vak). Zermelo geeft de clusterlijnen niet door; ze zijn
afgeleid uit het rooster: de vaste lesmomenten van elke lesgroep (in minstens de
helft van de weken), lesgroepen met grotendeels dezelfde momenten en (bijna) geen
gemeenschappelijke leerlingen staan op een lijn. Tussen haakjes: momenten van een
lesgroep buiten zijn lijn.</p>
<?php	$clusterlijnen = project_clusterlijnen($sisy_id);
	if (!count($clusterlijnen)) { ?>
<p>Geen lesgroepen gevonden in de ingelezen weken.</p>
<?php	} else { ?>
<table class="info">
<tr><th>afdeling</th><th>lijn</th><th>lesmomenten</th><th>lesgroepen</th></tr>
<?php		foreach ($clusterlijnen as $cat => $lines) {
			foreach ($lines as $i => $line) { ?>
<tr><?php		if ($i == 0) { ?><td rowspan="<?=count($lines)?>"><?=glink($cat)?></td><?php } ?>
<td><?=$i + 1?></td><td><?=implode(' ', array_map('slot_name', $line['slots']))?></td>
<td><?php		$out = array();
				foreach ($line['groups'] as $grp => $g) $out[] = glink($grp).(count($g['outside']) ?
					' <span class="tiny">('.implode(' ', array_map('slot_name', $g['outside'])).')</span>' : '');
				echo(implode(', ', $out)); ?></td></tr>
<?php			}
		} ?>
</table>
<?php	} ?>

<h3 id="leerlingen">Leerlingen (<?=count($students)?>)</h3>
<p>Stamklas: <?=$stamklas_source?>.</p>
<details><summary>toon alle leerlingen</summary>
<table class="info">
<tr><th>stamklas</th><th>leerlingnummer</th><?=$names ? '<th>naam</th>' : ''?></tr>
<?php	foreach ($students as $s) { ?>
<tr><td><?=rlinks($s['stamklas'], '', 'display_group')?></td><td><?=rlink($s['entity_name'])?> <?=blink(array('e' => $s['entity_id']), '&#9432;')?></td><?=$names ? '<td>'.full_name($s).'</td>' : ''?></tr>
<?php	} ?>
</table>
</details>

<h3 id="vakanties">Vakanties</h3>
<table class="info">
<tr><th>naam</th><th>van</th><th>tot en met</th></tr>
<?php	foreach ($holidays as $h) { ?>
<tr><td><?=$h['holiday_name']?></td><td><?=$h['holiday_start']?></td><td><?=$h['holiday_end']?></td></tr>
<?php	} ?>
</table>
<?php	html_end();
}

function roles($user) {
	static $roles = array('isSchoolLeader' => 'schoolleiding', 'isSchoolScheduler' => 'roostermaker',
		'isTeamLeader' => 'teamleider', 'isSectionLeader' => 'sectievoorzitter',
		'isMentor' => 'mentor', 'isDean' => 'decaan',
		'isStudentAdministrator' => 'leerlingadministratie',
		'isParentTeacherNightScheduler' => 'planner ouderavond');
	$out = array();
	foreach ($roles as $key => $name) if (!empty($user[$key])) $out[] = $name;
	return $out;
}

function page_week($week_id) {
	$week = db_single_row(<<<EOQ
		SELECT *, UNIX_TIMESTAMP(monday_timestamp) monday, WKTM(week_last_sync) last_sync
		FROM weeks JOIN sisys USING (sisy_id) WHERE week_id = ?
		EOQ, $week_id);
	if (!$week) fatal("week $week_id bestaat niet");
	require_allowed($week);
	config_project($week['sisy_id']);

	$roosters = db_all_assoc(<<<EOQ
		SELECT rooster_id, WKTM(rooster_lastModified) last_modified, rooster_type,
			rooster_ok, estgrps_id, estgrps_comment
		FROM roosters WHERE week_id = ? ORDER BY rooster_id
		EOQ, $week_id);
	$created = db_all_assoc_rekey(<<<EOQ
		SELECT rooster_version_created, COUNT(*) FROM log
		WHERE week_id = ? GROUP BY rooster_version_created
		EOQ, $week_id);
	$deleted = db_all_assoc_rekey(<<<EOQ
		SELECT rooster_version_deleted, COUNT(*) FROM log
		WHERE week_id = ? GROUP BY rooster_version_deleted
		EOQ, $week_id);

	$pversions = db_all_assoc(<<<EOQ
		SELECT pversion_id, WKTM(pversion_lastModified) last_modified, pversion_ok
		FROM pversions WHERE week_id = ? ORDER BY pversion_id
		EOQ, $week_id);
	$p_created = db_all_assoc_rekey(<<<EOQ
		SELECT participations_version_created, COUNT(*) FROM participations
		WHERE week_id = ? GROUP BY participations_version_created
		EOQ, $week_id);
	$p_deleted = db_all_assoc_rekey(<<<EOQ
		SELECT participations_version_deleted, COUNT(*) FROM participations
		WHERE week_id = ? GROUP BY participations_version_deleted
		EOQ, $week_id);

	// the newest complete version
	$version = 0;
	foreach ($roosters as $r) if ($r['rooster_ok']) $version++;

	$states = db_all_assoc(<<<EOQ
		SELECT appointment_state, appointment_new, COUNT(*) n
		FROM log
		WHERE week_id = ? AND rooster_version_created <= ? AND rooster_version_deleted > ?
		GROUP BY appointment_state, appointment_new
		EOQ, $week_id, $version, $version);

	// everything that differs from the basisrooster in the newest version
	$changes = db_all_assoc(<<<EOQ
		SELECT l.appointment_state, l.appointment_new, l.appointment_changed,
			l.appointment_instance_zid, l.appointment_zid, t.text change_description,
			a.appointment_day, TIME_TO_SEC(a.appointment_time) start,
			a.appointment_duration duration, a.appointment_timeSlot slot,
			a.groups, a.subjects, a.teachers, a.locations
		FROM log AS l
		JOIN appointments AS a USING (appointment_id)
		LEFT JOIN texts AS t ON t.text_id = l.change_text_id
		WHERE l.week_id = ? AND l.rooster_version_created <= ?
		AND l.rooster_version_deleted > ?
		AND ( l.appointment_state != 'normal' OR l.appointment_new
			OR l.appointment_changed != '' )
		ORDER BY a.appointment_day, a.appointment_time,
			l.appointment_instance_zid, l.appointment_zid
		EOQ, $week_id, $version, $version);

	$holidays = db_all_assoc(<<<EOQ
		SELECT holiday_name, holiday_start, holiday_end FROM holidays
		WHERE sisy_id = ? AND holiday_start <= FROM_UNIXTIME(?) AND holiday_end >= FROM_UNIXTIME(?)
		EOQ, $week['sisy_id'], $week['monday'] + 4*86400, $week['monday']);

	html_start($_SERVER['EZ_PORTAL_INSTITUTION'].' - week '.$week['week']);
	header_links(' &middot; '.blink(array('sisy' => $week['sisy_id']), $week['sisy_project'])); ?>
<h2>Week <?=$week['year']?>-<?=$week['week']?> (<?=date('j-n', $week['monday'])?> t/m <?=date('j-n', $week['monday'] + 4*86400)?>)</h2>
<p>Lesdagen: <?php foreach (array('ma', 'di', 'wo', 'do', 'vr') as $d)
	echo($week[$d] ? $d.' ' : '<del>'.$d.'</del> '); ?>
<?php	foreach ($holidays as $h) echo(' &middot; '.$h['holiday_name']); ?>.
Laatste synchronisatie <?=$week['last_sync']?>.
<?php	if ($version) { ?>
<a href="index.php?q=*&amp;bw=w&amp;wk=<?=$week['week']?>">weekrooster</a>,
<a href="index.php?q=*&amp;bw=b&amp;wk=<?=$week['week']?>">basisrooster</a>.
<?php	} ?></p>

<h3>Roosterversies</h3>
<table class="info">
<tr><th>versie</th><th>laatst gewijzigd</th><th>type</th><th>nieuw</th><th>vervallen</th>
<th>klaar</th><th>basisgroepen</th></tr>
<?php	$v = 0;
	foreach ($roosters as $r) { $v++; ?>
<tr><td><?=$v?></td><td><?=$r['last_modified']?></td><td><?=$r['rooster_type']?></td>
<td><?=isset($created[$v]) ? $created[$v] : 0?></td><td><?=isset($deleted[$v]) ? $deleted[$v] : 0?></td>
<td><?=yesno($r['rooster_ok'])?></td><td><?=$r['estgrps_id'] ? 'ja' : 'nee'?><?=$r['estgrps_comment'] ? ' ('.$r['estgrps_comment'].')' : ''?></td></tr>
<?php	} ?>
</table>

<h3>Deelnameversies</h3>
<table class="info">
<tr><th>versie</th><th>laatst gewijzigd</th><th>nieuw</th><th>vervallen</th><th>klaar</th></tr>
<?php	$v = 0;
	foreach ($pversions as $p) { $v++; ?>
<tr><td><?=$v?></td><td><?=$p['last_modified']?></td>
<td><?=isset($p_created[$v]) ? $p_created[$v] : 0?></td><td><?=isset($p_deleted[$v]) ? $p_deleted[$v] : 0?></td>
<td><?=yesno($p['pversion_ok'])?></td></tr>
<?php	} ?>
</table>

<h3>Afspraakversies in versie <?=$version?></h3>
<table class="info">
<tr><th>toestand</th><th>extra</th><th>aantal</th></tr>
<?php	foreach ($states as $s) { ?>
<tr><td><?=state_name($s['appointment_state'])?></td><td><?=yesno($s['appointment_new'])?></td><td><?=$s['n']?></td></tr>
<?php	} ?>
</table>

<h3>Wijzigingen (<?=count($changes)?>)</h3>
<table class="info">
<tr><th>dag</th><th>tijd</th><th>uur</th><th>toestand</th><th>gewijzigd</th><th>groepen</th>
<th>vakken</th><th>docenten</th><th>lokalen</th><th>omschrijving</th><th>afspraak</th></tr>
<?php	foreach ($changes as $c) {
		$state = state_name($c['appointment_state']);
		if ($c['appointment_new'] && $c['appointment_state'] != 'new') $state .= ' (extra)'; ?>
<tr><td><?=$c['appointment_day'] >= 1 && $c['appointment_day'] <= 7 ? isodayname($c['appointment_day']) : '?'?></td>
<td><?=hhmm($c['start'])?>-<?=hhmm($c['start'] + $c['duration'])?></td>
<td><?=$c['slot'] ? $c['slot'] : ''?></td><td><?=$state?></td>
<td><?=changed_names($c['appointment_changed'])?></td>
<td><?=rlinks($c['groups'], $week['week'], 'display_group')?></td><td><?=display_subject($c['subjects'])?></td>
<td><?=rlinks($c['teachers'], $week['week'], 'display_teacher')?></td><td><?=rlinks($c['locations'], $week['week'])?></td>
<td><?=htmlenc((string)$c['change_description'])?></td>
<td class="tiny"><?=$c['appointment_instance_zid']?>/<?=$c['appointment_zid']?></td></tr>
<?php	} ?>
</table>
<?php	html_end();
}

// in which groups (stamklassen and lesgroepen) a teacher teaches or a
// student takes part, over all synced weeks, per schoolInSchoolYear;
// only lessons of the newest schedule version of every week, replaced
// versions (invalid) are not counted; returns rows with first and last
// week (year*100 + week), number of weeks and lessons (cancelled lessons
// count as weeks, not as lessons) and the subjects
function entity_groups_history($entity_id, $as) {
	if ($as == 'teacher') $from = <<<EOQ
		FROM entities2egrps AS me
		JOIN appointments AS a ON a.teachers_egrp_id = me.egrp_id
		JOIN log AS l ON l.appointment_id = a.appointment_id
		EOQ;
	else $from = <<<EOQ
		FROM entities2egrps AS me
		JOIN participations AS p ON p.students_egrp_id = me.egrp_id
			AND p.participations_version_deleted = 2147483647
		JOIN log AS l ON l.week_id = p.week_id
			AND l.appointment_instance_zid = p.appointment_instance_zid
		JOIN appointments AS a ON a.appointment_id = l.appointment_id
		EOQ;

	// solo: lessons where this is the only group, a group that only occurs
	// in combined lessons is probably not 'his/her' group
	return db_all_assoc(<<<EOQ
		SELECT w.sisy_id, g.entity_id, g.entity_name, g.entity_type,
			MIN(100*w.year + w.week) first_yw, MAX(100*w.year + w.week) last_yw,
			COUNT(DISTINCT w.week_id) n_weeks,
			SUM(l.appointment_state != 'cancelled') n_lessons,
			SUM(l.appointment_state != 'cancelled' AND a.groups NOT LIKE '%,%') n_solo,
			GROUP_CONCAT(DISTINCT NULLIF(a.subjects, '') ORDER BY a.subjects) subjects
		$from
		JOIN weeks AS w ON w.week_id = l.week_id
		JOIN entities2egrps AS ge ON ge.egrp_id = a.groups_egrp_id
		JOIN entities AS g ON g.entity_id = ge.entity_id
		WHERE me.entity_id = ? AND l.rooster_version_deleted = 2147483647
		AND l.appointment_state != 'invalid'
		AND g.entity_type IN ('STAMKLAS', 'LESGROEP')
		GROUP BY w.sisy_id, g.entity_id
		EOQ, $entity_id);
}

function yw($yw) {
	return intdiv($yw, 100).'-'.($yw%100);
}

// table of entity_groups_history(), only for the projects in $allowed
function show_groups_history($rows, $allowed, $as) {
	$sisys = array();
	foreach ($allowed as $z) $sisys[$z['sisy_id']] = $z;
	$now = 100*(int)date('o') + (int)date('W');
	$status_order = array('nu' => 0, 'komt nog' => 1, 'geweest' => 2);

	$list = array();
	foreach ($rows as $r) {
		if (!isset($sisys[$r['sisy_id']])) continue;
		if ($r['last_yw'] < $now) $r['status'] = 'geweest';
		else if ($r['first_yw'] > $now) $r['status'] = 'komt nog';
		else $r['status'] = 'nu';
		$r['sisy'] = $sisys[$r['sisy_id']];
		$list[] = $r;
	}
	usort($list, function ($a, $b) use ($status_order) {
		return $b['sisy']['sisy_year'] <=> $a['sisy']['sisy_year'] ?:
			$status_order[$a['status']] <=> $status_order[$b['status']] ?:
			($a['entity_type'] != 'STAMKLAS') <=> ($b['entity_type'] != 'STAMKLAS') ?:
			strnatcasecmp($a['entity_name'], $b['entity_name']);
	});

	if (!count($list)) { ?>
<p>Niets gevonden in de ingelezen weken.</p>
<?php		return;
	} ?>
<table class="info">
<tr><th>jaar</th><th>groep</th><th>soort</th><th>vakken</th><th>status</th>
<th>eerste week</th><th>laatste week</th><th>weken</th><th>lessen</th></tr>
<?php	foreach ($list as $r) {
		// a student in a group that only occurs in combined lessons
		$combined = ($as == 'student' && $r['n_solo'] == 0); ?>
<tr<?=$combined ? ' class="grijs" title="alleen in gecombineerde lessen"' : ''?>>
<td><?=$r['sisy']['sisy_year']?></td><td><?=glink($r['entity_name'])?></td>
<td><?=$r['entity_type'] == 'STAMKLAS' ? 'stamklas' : 'lesgroep'?></td>
<td><?=str_replace(',', ', ', display_subject((string)$r['subjects']))?></td><td><?=$r['status']?></td>
<td><?=yw($r['first_yw'])?></td><td><?=yw($r['last_yw'])?></td>
<td><?=$r['n_weeks']?></td><td><?=$r['n_lessons']?></td></tr>
<?php	} ?>
</table>
<?php	if ($as == 'student') { ?>
<p class="tiny">Grijs: groepen die alleen voorkomen in lessen samen met andere groepen.</p>
<?php	}
}

// the real groups from Zermelo: for a person the courses (lesgroepen) of which
// he/she is a member, for a group its students and teachers; per project
function show_course_memberships($entity_id, $entity, $allowed, $names) {
	$sisy_ids = array();
	foreach ($allowed as $z) if (courses_seen($z['sisy_id'])) $sisy_ids[$z['sisy_id']] = $z;
	if (!count($sisy_ids)) return;
	$in = implode(',', array_keys($sisy_ids));

	if ($entity['entity_type'] == 'PERSOON') {
		$rows = db_all_assoc(<<<EOQ
			SELECT c.sisy_id, c.group_name, c.subject_code, c.subject_name, c.year_of_education,
				g.entity_name, m.member_role, m.involvement, m.relations,
				( SELECT GROUP_CONCAT(t.entity_name ORDER BY t.entity_name)
					FROM course_members AS tm JOIN entities AS t ON t.entity_id = tm.entity_id
					WHERE tm.course_id = c.course_id AND tm.member_role = 'teacher'
					AND tm.member_version_deleted = 2147483647 ) teachers
			FROM course_members AS m
			JOIN courses AS c ON c.course_id = m.course_id AND m.member_version_deleted = 2147483647
			LEFT JOIN entities AS g ON g.entity_id = c.entity_id
			WHERE m.entity_id = ? AND c.sisy_id IN ( $in )
			ORDER BY c.sisy_id DESC, c.group_name
			EOQ, $entity_id);
		if (!count($rows)) return; ?>
<h3>Groepen volgens Zermelo</h3>
<table class="info">
<tr><th>jaar</th><th>groep</th><th>vak</th><th>als</th><th>docenten</th></tr>
<?php		foreach ($rows as $r) {
			$role = ($r['member_role'] == 'teacher') ? 'docent' : 'leerling';
			if ($r['involvement'] != '' && $r['involvement'] != 'mandatory' && $r['involvement'] != 'regular')
				$role .= ' ('.htmlenc($r['involvement']).')';
			if ($r['relations'] != '') $role .= ', '.htmlenc($r['relations']); ?>
<tr><td><?=$sisy_ids[$r['sisy_id']]['sisy_year']?></td>
<td><?=$r['entity_name'] ? glink($r['entity_name']) : htmlenc($r['group_name'])?></td>
<td><?=display_subject(htmlenc($r['subject_code']))?> <span class="tiny"><?=htmlenc($r['subject_name'])?></span></td>
<td><?=$role?></td><td><?=rlinks((string)$r['teachers'], '', 'display_teacher')?></td></tr>
<?php		} ?>
</table>
<?php		return;
	}

	if (!in_array($entity['entity_type'], array('LESGROEP', 'STAMKLAS'))) return;
	$rows = db_all_assoc(<<<EOQ
		SELECT c.sisy_id, c.subject_code, c.subject_name, m.member_role, m.involvement,
			m.relations, p.entity_id, p.entity_name, u.firstName, u.prefix, u.lastName
		FROM courses AS c
		JOIN course_members AS m ON m.course_id = c.course_id AND m.member_version_deleted = 2147483647
		JOIN entities AS p ON p.entity_id = m.entity_id
		LEFT JOIN users AS u ON u.entity_id = m.entity_id
		WHERE c.entity_id = ? AND c.sisy_id IN ( $in )
		ORDER BY c.sisy_id DESC, m.member_role DESC, p.entity_name
		EOQ, $entity_id);
	if (!count($rows)) return;
	$by = array();
	foreach ($rows as $r) $by[$r['sisy_id']][$r['member_role']][$r['entity_id']] = $r; ?>
<h3>Leden volgens Zermelo</h3>
<?php	foreach ($by as $sisy_id => $roles) { ?>
<p><?=$sisy_ids[$sisy_id]['sisy_year']?>: <?=count(isset($roles['student']) ? $roles['student'] : array())?> leerlingen,
docenten: <?=implode(', ', array_map(function ($t) { return rlink($t['entity_name'], display_teacher($t['entity_name'])); },
	isset($roles['teacher']) ? $roles['teacher'] : array()))?>.</p>
<?php		if (isset($roles['student'])) { ?>
<details><summary>toon leerlingen</summary>
<table class="info">
<tr><th>leerlingnummer</th><?=$names ? '<th>naam</th>' : ''?><th>deelname</th></tr>
<?php			foreach ($roles['student'] as $s) { ?>
<tr><td><?=rlink($s['entity_name'])?></td><?=$names ? '<td>'.full_name($s).'</td>' : ''?>
<td><?=htmlenc($s['involvement'])?></td></tr>
<?php			} ?>
</table>
</details>
<?php		}
		show_course_history($entity_id, $sisy_id, $names);
	}
}

// the versions of a group: per version of the real groups in which the
// students of the group changed, who joined, who left and whose involvement
// changed
function show_course_history($entity_id, $sisy_id, $names) {
	$rows = db_all_assoc(<<<EOQ
		SELECT m.member_version_created, m.member_version_deleted, m.involvement,
			p.entity_id, p.entity_name, u.firstName, u.prefix, u.lastName
		FROM courses AS c
		JOIN course_members AS m ON m.course_id = c.course_id AND m.member_role = 'student'
		JOIN entities AS p ON p.entity_id = m.entity_id
		LEFT JOIN users AS u ON u.entity_id = m.entity_id
		WHERE c.entity_id = ? AND c.sisy_id = ?
		EOQ, $entity_id, $sisy_id);
	$versions = db_all_assoc_rekey(<<<EOQ
		SELECT cversion_id, WKTM(cversion_created) created
		FROM course_versions WHERE sisy_id = ? ORDER BY cversion_id
		EOQ, $sisy_id);
	$number = array();
	$n = 0;
	foreach ($versions as $id => $v) $number[$id] = ++$n;
	$first = count($versions) ? array_keys($versions)[0] : 0;

	$ev = array();	// cversion_id => array('in' => array(entity_id => row), 'out' => ...)
	foreach ($rows as $r) {
		$ev[$r['member_version_created']]['in'][$r['entity_id']] = $r;
		if ($r['member_version_deleted'] != 2147483647)
			$ev[$r['member_version_deleted']]['out'][$r['entity_id']] = $r;
	}
	unset($ev[$first]);	// in the first version everybody 'joined'
	if (!count($ev)) return;
	krsort($ev);
	$person = function ($r) use ($names) {
		return rlink($r['entity_name']).($names ? ' ('.full_name($r).')' : '');
	}; ?>
<details><summary>geschiedenis (<?=count($ev)?> <?=count($ev) == 1 ? 'versie' : 'versies'?> met wijzigingen)</summary>
<table class="info">
<tr><th>versie</th><th>erbij</th><th>eraf</th><th>deelname gewijzigd</th></tr>
<?php	foreach ($ev as $cversion_id => $e) {
		$in = isset($e['in']) ? $e['in'] : array();
		$out = isset($e['out']) ? $e['out'] : array();
		$changed = array();
		foreach (array_intersect_key($in, $out) as $id => $r) {
			$changed[] = $person($r).': '.htmlenc($out[$id]['involvement']).' &rarr; '.htmlenc($r['involvement']);
			unset($in[$id], $out[$id]);
		}
		$v = isset($versions[$cversion_id]) ? 'v'.$number[$cversion_id].' <span class="tiny">'.$versions[$cversion_id]['created'].'</span>' : '?'; ?>
<tr><td><?=$v?></td><td><?=implode(', ', array_map($person, $in))?></td>
<td><?=implode(', ', array_map($person, $out))?></td><td><?=implode(', ', $changed)?></td></tr>
<?php	} ?>
</table>
</details>
<?php
}

function page_entity($entity_id) {
	global $access_info;
	$entity = db_single_row('SELECT * FROM entities WHERE entity_id = ?', $entity_id);
	if (!$entity) fatal("entity $entity_id bestaat niet");

	$zids = db_all_assoc(<<<EOQ
		SELECT z.*, s.*, b.bos_name, p.entity_id parent_id, p.entity_name parent_name
		FROM entity_zids AS z
		JOIN sisys AS s USING (sisy_id)
		LEFT JOIN boss AS b ON b.bos_id = z.bos_id
		LEFT JOIN entities AS p ON p.entity_id = z.parent_entity_id
		WHERE z.entity_id = ?
		ORDER BY s.sisy_year DESC, s.sisy_id DESC
		EOQ, $entity_id);

	// only show entities from roosterprojecten that this user may see
	$allowed = array_filter($zids, function ($z) use ($access_info) {
		return canViewProjectSchedules($access_info, $z); });
	if (count($zids) && !count($allowed)) require_allowed(reset($zids));
	$names = count($allowed) && show_names(reset($allowed));

	$user = ($entity['entity_type'] == 'PERSOON') ?
		db_single_row('SELECT * FROM users WHERE entity_id = ?', $entity_id) : NULL;

	$children = db_all_assoc(<<<EOQ
		SELECT e.entity_id, e.entity_name, e.entity_type, s.sisy_project, s.sisy_year
		FROM entity_zids AS z
		JOIN entities AS e USING (entity_id)
		JOIN sisys AS s USING (sisy_id)
		WHERE z.parent_entity_id = ? AND e.entity_visible
		ORDER BY s.sisy_year DESC, e.entity_type, e.entity_name
		EOQ, $entity_id);

	$type_names = array('PERSOON' => 'persoon', 'LOKAAL' => 'lokaal', 'LESGROEP' => 'lesgroep',
		'VAK' => 'vak', 'CATEGORIE' => 'afdeling', 'STAMKLAS' => 'stamklas');

	html_start($_SERVER['EZ_PORTAL_INSTITUTION'].' - '.$entity['entity_name']);
	header_links(); ?>
<?php	if ($user && $user['isEmployee']) $shown = display_teacher($entity['entity_name']);
	else if (in_array($entity['entity_type'], array('STAMKLAS', 'LESGROEP', 'CATEGORIE')))
		$shown = display_group($entity['entity_name']);
	else $shown = $entity['entity_name']; ?>
<h2><?=$type_names[$entity['entity_type']]?> <?=$shown?></h2>
<p><?=rlink($entity['entity_name'], 'rooster')?><?=$entity['entity_visible'] ? '' : ' (gearchiveerd/verborgen)'?></p>
<?php	if ($user) { ?>
<table class="info">
<?php		if ($names) { ?>
<tr><td>naam</td><td><?=full_name($user)?></td></tr>
<?php		} ?>
<tr><td>soort</td><td><?=implode(', ', array_filter(array(
		$user['isEmployee'] ? 'medewerker' : '', $user['isStudent'] ? 'leerling' : '',
		$user['isFamilyMember'] ? 'ouder/verzorger' : '')))?></td></tr>
<tr><td>rollen</td><td><?=implode(', ', roles($user))?></td></tr>
<?php		if ($user['isStudent']) foreach ($allowed as $z) {
			list($map, $source) = student_stamklassen($z['sisy_id']);
			if (!isset($map[$entity_id])) continue; ?>
<tr><td>stamklas <?=$z['sisy_year']?></td><td><?=rlinks($map[$entity_id], '', 'display_group')?> <span class="tiny">(<?=$source?>)</span></td></tr>
<?php		} ?>
</table>
<?php	} ?>
<h3>Roosterprojecten</h3>
<table class="info">
<tr><th>jaar</th><th>project</th><th>vestiging</th><th>onderdeel van</th><th>Zermelo id</th></tr>
<?php	foreach ($allowed as $z) { ?>
<tr><td><?=$z['sisy_year']?></td><td><?=blink(array('sisy' => $z['sisy_id']), $z['sisy_project'])?></td>
<td><?=$z['bos_name']?></td>
<td><?=$z['parent_id'] ? blink(array('e' => $z['parent_id']), $z['parent_name']) : ''?></td>
<td><?=$z['entity_zid']?></td></tr>
<?php	} ?>
</table>
<?php	if ($user && $user['isEmployee']) { ?>
<h3>Geeft les aan</h3>
<?php		show_groups_history(entity_groups_history($entity_id, 'teacher'), $allowed, 'teacher');
	}
	// the real groups from Zermelo (courses.php)
	show_course_memberships($entity_id, $entity, $allowed, $names);
	if ($user && $user['isStudent']) { ?>
<h3>Groepen (uit het rooster)</h3>
<?php		show_groups_history(entity_groups_history($entity_id, 'student'), $allowed, 'student');
	}
	if (count($children)) { ?>
<h3>Groepen</h3>
<table class="info">
<tr><th>jaar</th><th>project</th><th>groep</th><th>soort</th></tr>
<?php		foreach ($children as $c) { ?>
<tr><td><?=$c['sisy_year']?></td><td><?=$c['sisy_project']?></td>
<td><?=glink($c['entity_name'])?></td><td><?=$type_names[$c['entity_type']]?></td></tr>
<?php		} ?>
</table>
<?php	}
	html_end();
}

if (isset($_GET['sisy'])) page_sisy((int)$_GET['sisy']);
else if (isset($_GET['week'])) page_week((int)$_GET['week']);
else if (isset($_GET['e'])) page_entity((int)$_GET['e']);
else page_overview();

?>
