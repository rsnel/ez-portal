<?php

require_once('common.php');
require_once('html.php');

$access_info = get_access_info();

if (!$access_info) {
	html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
	Als je toegang hebt tot <a href="https://<?=$_SERVER['EZ_PORTAL_INSTITUTION']?>.zportal.nl/"><?=$_SERVER['EZ_PORTAL_INSTITUTION']?>.zportal.nl</a>, dan kun je daar inloggen en een koppelcode van 12 cijfers aanmaken. Klik op het rechthoekje met het uitgaande pijltje in de rode kolom links op het scherm en klik daarna op 'Koppel App'. De code die je dan krijgt kun je hieronder invullen om het rooster te kunnen raadplegen.

<p>
<form action="req_access_token.php" method="POST" accept-charset="UTF-8">
instelling: <?=$_SERVER['EZ_PORTAL_INSTITUTION']?>
<p><label>code: <input autocomplete="off" type="text" placeholder="*** *** *** ***" name="code"></label>
<p><input type="submit" value="Koppel en plaats toegangscookie">
</form>	
<p>Als de koppeling lukt, dan wordt er een cookie met de naam <code>access_token</code> geplaatst in je browser. Dit cookie zorgt ervoor dat je steeds, zonder inloggen of koppelen, bij het rooster kunt. In de website heb je altijd de mogelijkheid om het cookie te verwijderen. Je gaat vanzelfsprekend akkoord met het plaatsen van dit cookie.
<p>Het roosterbord maakt gebruik van de publieke <a href="https://confluence.zermelo.nl/display/DEV/Introduction">Zermelo API</a> om informatie binnen te halen.
<?php	html_end();
	exit;
}

// sanitize input
if (!isset($_GET['bw']) || ( $_GET['bw'] != 'w' && $_GET['bw'] != 'b' )) $_GET['bw'] = 'w';

$bw = $_GET['bw'];

// now + maandag - vrijdag eind van het 9e uur (16:50 op het ovc)
$offset = $_SERVER['REQUEST_TIME'] + 2*24*60*60 + (10 + 7*60)*60;
$current_week = date('W', $offset);
$current_year = date('o', $offset);

$weeks = db_all_assoc_rekey(<<<EOQ
SELECT week_id, year, week, sisy_id, sisy_school, sisy_project,
	UNIX_TIMESTAMP(monday_timestamp) monday_unix_timestamp, WKTM(week_last_sync) last_sync,
	studentCanViewOwnSchedule, studentCanViewProjectSchedules, studentCanViewProjectNames,
	employeeCanViewOwnSchedule, employeeCanViewProjectSchedules
FROM weeks
JOIN (
	SELECT DISTINCT week_id FROM roosters WHERE rooster_ok = 1
) AS valid USING (week_id)
JOIN sisys USING (sisy_id)
WHERE sisy_archived != 1
ORDER BY year, week
EOQ
);

if (!$weeks) fatal("rooster nog niet ingelezen");

$default_week_id = db_single_field(<<<EOQ
SELECT week_id FROM weeks
JOIN (
	SELECT DISTINCT week_id FROM roosters WHERE rooster_ok = 1
) AS valid USING (week_id)
JOIN sisys USING (sisy_id)
WHERE sisy_archived != 1
AND ( year > ? OR ( year = ? AND week >= ? ) )
ORDER BY year, week
EOQ
, $current_year, $current_year, $current_week);

// if there is no week at this time, then take the newest week that does exist
if (!$default_week_id) $default_week_id = array_key_last($weeks);
$default_week_info = $weeks[$default_week_id];
$default_week = $default_week_info['week'];

if (!isset($_GET['wk'])) $_GET['wk'] = $default_week;

// a week number can occur in more than one schoolInSchoolYear (in the summer,
// or when there are more projects), prefer the one of the default week
$week_id = 0;
foreach ($weeks as $idx => $week) {
	if ($_GET['wk'] == $week['week']) {
		if (!$week_id || $week['sisy_id'] == $default_week_info['sisy_id']) {
			$week_id = $idx;
			$safe_week = $week['week'];
		}
	}
}

if (!$week_id) {
	$safe_week = $default_week;
	$week_id = $default_week_id;
}

if (!canViewProjectSchedules($access_info, $weeks[$week_id])) {
	if (!canViewOwnSchedule($access_info, $weeks[$week_id])) {
		$img = 'https://i.imgflip.com/3krczb.jpg';
	} else {
		$img = 'https://i.imgflip.com/3krbxe.jpg';
	}
	html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
Je hebt onvoldoende rechten om iets zinnigs te zien op dit roosterbord :(
<p><img src="<?=$img?>">
<?php	html_end();
	exit;
}


//echo("week_id=$week_id\n");
$rooster_info = db_single_row(<<<EOQ
SELECT version, WKTM(last_modified) last_modified, rooster_id
FROM (
	SELECT COUNT(rooster_id) version,
		MAX(rooster_lastModified) last_modified, MAX(rooster_id) rooster_id
	FROM roosters
	WHERE rooster_ok = 1
	AND week_id = ?
) AS tmp
EOQ, $week_id);

$rooster_info['type'] = db_single_field("SELECT rooster_type FROM roosters WHERE rooster_id = ?",
	$rooster_info['rooster_id']);
$estgrps_id = db_single_field("SELECT estgrps_id FROM roosters WHERE rooster_id = ?",
	$rooster_info['rooster_id']);
$estgrps_comment = db_single_field("SELECT estgrps_comment FROM roosters WHERE rooster_id = ?",
	$rooster_info['rooster_id']);
$estgrps_pversion_id = db_single_field(<<<EOQ
	SELECT pversion_id
	FROM roosters JOIN estgrps
	USING (estgrps_id)
	WHERE rooster_id = ?
	EOQ, $rooster_info['rooster_id']);

// basisgroepen from a version of the real groups (courses.php)?
$estgrps_cversion_info = $estgrps_id && !$estgrps_pversion_id && course_versions_exist() ? db_single_row(<<<EOQ
	SELECT WKTM(cv.cversion_created) created,
		( SELECT COUNT(*) FROM course_versions cv2
			WHERE cv2.sisy_id = cv.sisy_id AND cv2.cversion_id <= cv.cversion_id ) version
	FROM estgrps JOIN course_versions AS cv USING (cversion_id)
	WHERE estgrps_id = ?
	EOQ, $estgrps_id) : NULL;

$estgrps_pversion_info = db_single_row(<<<EOQ
	SELECT *, WKTM(pversion_lastModified) last_modified
	FROM pversions
	JOIN weeks USING (week_id)
	JOIN (
		SELECT week_id, COUNT(pversion_id) version
		FROM pversions
		GROUP BY week_id
	) AS pversion_version USING (week_id)
	WHERE pversion_id = ?
	EOQ, $estgrps_pversion_id);

if (!$rooster_info) fatal("no rooster info?!?!?!");
$rooster_version = $rooster_info['version'];

$pversion_info = db_single_row(<<<EOQ
SELECT version, WKTM(last_modified) last_modified
FROM (
	SELECT COUNT(pversion_id) version,
		MAX(pversion_lastModified) last_modified
	FROM pversions
	WHERE pversion_ok = 1
	AND week_id = ?
) AS tmp
EOQ, $week_id);

if (!$pversion_info) fatal("no pversion info?!?!?!");
$participations_version = $pversion_info['version'];

$thismonday = $weeks[$week_id]['monday_unix_timestamp'];
$sisy_id = $weeks[$week_id]['sisy_id'];

// settings of this roosterproject override the global ones
config_project($sisy_id);
$school = $weeks[$week_id]['sisy_school'];
$project = $weeks[$week_id]['sisy_project'];
$no_bos = db_single_field("SELECT COUNT(bos_id) FROM boss WHERE sisy_id = ?", $sisy_id);
if ($no_bos != 1) fatal("unsupported value of no brach_of_schools $no_bos, only 1 supported at the moment");
$bos_id = db_single_field("SELECT bos_id FROM boss WHERE sisy_id = ?", $sisy_id);

$week_options = '';
$prev_week = NULL;
$next_week = NULL;
$last_week = NULL;
foreach ($weeks as $week) {
	$week_options .= '<option';
	if ($last_week == $safe_week) $next_week = $week['week'];
	if ($week['week'] == $safe_week) {
		$prev_week = $last_week;
		$week_options .= ' selected';
	}
	$last_week = $week['week'];
	$week_options .= ' value="'.($week['week'] == $default_week?'':$week['week']).'">'.$week['week'].'</option>'."\n";
}

$link_tail_wowk = '&amp;bw='.$bw.'&amp;wk=';
$link_tail_tail = '';

if ($safe_week != $default_week) $link_tail = $link_tail_wowk.$safe_week;
else $link_tail = $link_tail_wowk;

$link_tail .= $link_tail_tail.'">';

// show rooster of the owner of the token by default 
if (!isset($_GET['q'])) $_GET['q'] = $access_info['entity_name'];
else $_GET['q'] = trim($_GET['q']);

$qs = explode(',', $_GET['q']);

// find an entity by the name that was typed, which can be a name as it is
// shown (renamed subjects, see stored_name_candidates())
function find_entity($name) {
	$result = db_single_row("SELECT * FROM entities WHERE entity_name = ?", $name);
	if ($result) return $result;
	foreach (stored_name_candidates($name) as $alt) {
		$result = db_single_row("SELECT * FROM entities WHERE entity_name = ?", $alt);
		if ($result) return $result;
	}
	return NULL;
}

$student_groups = '';
$result = find_entity($qs[0]);
if ($qs[0] == '*') {
	$entity_type = '*';
	$entity_name = '*';
	$entity_id = NULL;
} else if (!$result) {
	$safe_id = '';
	$entity_type = '';
	$entity_name = '';
	$type = '';
	$res_klas = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'STAMKLAS'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);
	$docfilter = config('DOCFILTER');
	$res_doc = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN users USING (entity_id)
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'PERSOON'
AND isEmployee
AND entity_visible
AND sisy_id = ?
AND $docfilter
ORDER BY entity_name
EOQ
	, $sisy_id);
	$res_lok = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'LOKAAL'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);
	$res_cat = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'CATEGORIE'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);
	$res_vak = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities 
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'VAK'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);

	goto cont;
} else {
	$entity_type = $result['entity_type'];
	$entity_name = $result['entity_name'];
	$entity_id = $result['entity_id'];
}

$entity_multiple = 0;

while (array_shift($qs) && count($qs)) {
	// we hebben extra dingen met komma's
	$result = find_entity(trim($qs[0]));
	if ($result && ( $entity_type == $result['entity_type'] ||
		( $entity_type == 'STAMKLAS' && $result['entity_type'] == 'LESGROEP' ) ||
		( $entity_type == 'LESGROEP' && $result['entity_type'] == 'STAMKLAS'))) { // gevonden
		$entity_id .= ','.$result['entity_id'];
		$entity_name .= ','.$result['entity_name'];
		$entity_multiple = 1;
	}
}

// sorteer de gekozen entities als het er meer zijn
if ($entity_multiple) {
        $tmp = explode(',', $entity_name);
        sort($tmp);
        $entity_name = implode(',', $tmp);
}

switch ($entity_type) {
case 'LESGROEP':
case 'STAMKLAS':
	$lln_entity_ids = lln_query($entity_id, $rooster_version,
		$participations_version, $week_id, $estgrps_id);
	// no students: show nothing (master_query without ids shows everything)
	if (!$lln_entity_ids) $lln_entity_ids = '0';
	$data = master_query($lln_entity_ids, 'students', $rooster_version,
		$participations_version, $week_id, $estgrps_id);
	if ($entity_multiple) $type = 'groepen '.display_group($entity_name);
	else $type = 'groep '.display_group($entity_name);
	if (!$estgrps_id) {
		$type .= <<<EOT
			 <span class="unknown">door nog ontbrekende informatie worden
			leerling- en groepsroosters mogelijk niet volledig weergegven</span>
			EOT;
	} else if ($estgrps_comment) {
		/*$llijst = array();
		foreach (explode(',', $entity_id) as $id) {
			echo("$entity_id\n");
		}*/
		$type .= <<<EOQ
			 <span class="unknown">$estgrps_comment</span>
			EOQ;
	}
	break;
case 'CATEGORIE':
	$group_entity_ids = db_single_field(<<<EOQ
		SELECT GROUP_CONCAT(entity_id)
		FROM entity_zids WHERE sisy_id = ?
		AND bos_id = ? AND parent_entity_id IN ( $entity_id )
		EOQ, $sisy_id, $bos_id);
	if (!$group_entity_ids) $group_entity_ids = '0';
	$data = master_query($group_entity_ids, 'groups', $rooster_version,
		$participations_version, $week_id, $estgrps_id);
	if ($entity_multiple) $type = 'categorie&euml;n '.display_group($entity_name);
	else $type = 'categorie '.display_group($entity_name);
	break;
case 'LOKAAL':
	if ($entity_multiple) $type = 'lokalen '.$entity_name;
	else $type = 'lokaal '.$entity_name;
	$data = master_query($entity_id, 'locations', $rooster_version,
		$participations_version, $week_id, $estgrps_id);
	break;
case 'PERSOON':
	$isWhat = db_single_row("SELECT * FROM users WHERE entity_id = ?", $entity_id);
	if ($isWhat['isFamilyMember'])
		fatal("$entity_name is ouder, dat kan het systeem nog niet aan...");
	if ($isWhat['isEmployee'] && $isWhat['isStudent'])
		fatal("$entity_name is zowel docent als leerling, dat kan het systeem nog niet aan...");
	if ($isWhat['isStudent']) {
		$data = master_query($entity_id, 'students', $rooster_version,
			$participations_version, $week_id, $estgrps_id);
		if ($entity_multiple) $type = 'leerlingen '.$entity_name;
		else {
			// Jan de Vries (12345): the name for those who may see names in
			// this project; stamklas and groups follow (student_groups_html)
			$full = implode(' ', array_filter(array($isWhat['firstName'],
				$isWhat['prefix'], $isWhat['lastName']), 'strlen'));
			if ($full != '' && canViewProjectNames($access_info, $weeks[$week_id]))
				$type = "$full ($entity_name)";
			else $type = 'leerling '.$entity_name;
		}
		// one student: stamklas and groups right after the name, more: below
		$student_groups = student_groups_html($entity_id, $estgrps_id, $entity_multiple);
		if (!$entity_multiple) {
			$type .= $student_groups;
			$student_groups = '';
		}
		if (!$estgrps_id) {
			$type .= ' <span class="unknown">door nog ontbrekende informatie kunnen '.
				'uitgevallen en vrijgestelde lessen ontbreken</span>';
		} else if ($estgrps_comment) {
			$type .= <<<EOQ
				 <span class="unknown">$estgrps_comment</span>
				EOQ;
		}
	}
	if ($isWhat['isEmployee']) {
		$data = master_query($entity_id, 'teachers', $rooster_version,
			$participations_version, $week_id, $estgrps_id);
		if ($entity_multiple) $type = 'docenten '.display_teacher($entity_name);
		else $type = 'docent '.display_teacher($entity_name);
	}
	break;
case 'VAK':
	if ($entity_multiple) $type = 'vakken '.display_subject($entity_name);
	else $type = 'vak '.display_subject($entity_name);
	$data = master_query($entity_id, 'subjects', $rooster_version,
		$participations_version, $week_id, $estgrps_id);
	break;
case '*':
	$type = '*';
	$data = master_query(NULL, '', $rooster_version, $participations_version, $week_id, $estgrps_id);
	break;
default:
	fatal('onmogelijk type');
}

$data = db_build_assoc_rekey($data);

cont:

// per student: the stamklas (link) with the subjects the student has in
// stamklasverband (plain text, from the courses of the stamklas in the
// version of the real groups coupled to the week, not with exemption),
// followed by the lesgroepen (links): 1A1/ak, bi, ne, 1A.du1, 1A.sp1;
// one student: on the line of the heading, more students: a line each
function student_groups_html($entity_ids, $estgrps_id, $multiple) {
	if (!$estgrps_id) return '';
	$stamklas = array();	// student => stamklas => array(subject, ...)
	$groups = array();	// student => array(lesgroep, ...)
	foreach (db_all_assoc(<<<EOQ
		SELECT s.entity_name student, g.entity_name grp, g.entity_type
		FROM estgrp2ppl AS ep
		JOIN entities AS g ON g.entity_id = ep.entity_id
			AND g.entity_type IN ('LESGROEP', 'STAMKLAS')
		JOIN entities2egrps AS e2e ON e2e.egrp_id = ep.egrp_id
		JOIN entities AS s ON s.entity_id = e2e.entity_id
		WHERE ep.estgrps_id = ? AND e2e.entity_id IN ( $entity_ids )
		ORDER BY g.entity_name
		EOQ, $estgrps_id) as $r) {
		if ($r['entity_type'] == 'STAMKLAS') $stamklas[$r['student']][$r['grp']] = array();
		else $groups[$r['student']][] = $r['grp'];
	}

	if (course_versions_exist()) foreach (db_all_assoc(<<<EOQ
		SELECT s.entity_name student, g.entity_name stamklas,
			GROUP_CONCAT(DISTINCT c.subject_code ORDER BY c.subject_code) subjects
		FROM estgrps AS e
		JOIN course_versions AS cv ON cv.cversion_id = e.cversion_id
		JOIN courses AS c ON c.sisy_id = cv.sisy_id AND c.subject_code != ''
		JOIN entities AS g ON g.entity_id = c.entity_id AND g.entity_type = 'STAMKLAS'
		JOIN course_members AS m ON m.course_id = c.course_id
			AND m.member_role = 'student' AND m.involvement != 'exemption'
			AND m.member_version_created <= e.cversion_id
			AND m.member_version_deleted > e.cversion_id
		JOIN entities AS s ON s.entity_id = m.entity_id
		WHERE e.estgrps_id = ? AND m.entity_id IN ( $entity_ids )
		GROUP BY m.entity_id, g.entity_id
		EOQ, $estgrps_id) as $r)
		$stamklas[$r['student']][$r['stamklas']] = explode(',', $r['subjects']);

	$students = array_unique(array_merge(array_keys($stamklas), array_keys($groups)));
	sort($students);
	$out = '';
	foreach ($students as $student) {
		$parts = array();
		if (isset($stamklas[$student])) {
			ksort($stamklas[$student]);
			foreach ($stamklas[$student] as $klas => $subjects)
				$parts[] = make_link($klas, display_group($klas)).(count($subjects) ? '/'.
					implode(', ', array_map(function ($v) {
						return display_subject(htmlenc($v)); }, $subjects)) : '');
		}
		if (isset($groups[$student])) foreach ($groups[$student] as $g)
			$parts[] = make_link($g, display_group($g));
		if ($multiple) $out .= '<div class="lesgroepen">'.make_link($student).': '.implode(', ', $parts).'</div>';
		else $out .= ' <span class="lesgroepen">'.implode(', ', $parts).'</span>';
	}
	return $out;
}

function make_link($target, $text = NULL) {
	global $link_tail, $link_tail_tail;
	return '<a href="?q='.urlencode($target).$link_tail.($text?$text:$target).'</a>';
}

// a comma separated list as it is shown on one line of a lesson
function enccommabr($string) {
	return implode(', ', explode(',', $string));
}

// is the subject $vak part of the name of one of the lesgroepen (comma
// separated)? then it is not shown separately; compared as shown (after
// renaming, without case), so wisn+ matches 5v.wisnp1 if both are renamed to wisn
function vakmatch($vak, $match) {
	$vak = strtolower(subject_base($vak));
	foreach (explode(',', $match) as $group) {
		list($prefix, $subject, $number) = split_group($group);
		if ($subject !== NULL && $number !== '' && strtolower(group_subject_base($subject)) == $vak)
			return true;
	}
	return false;
}


// $display: function that says how the names are shown (display_teacher, ...)
function add(&$info, $name, $void = '', $display = NULL) {
        global $entity_name;
        if ($name == $entity_name) return;
        if ($name == '') {
                if ($void) $info[] = $void;
        } else $info[] = make_link($name, enccommabr($display ? $display($name) : $name));

}

function add_lv(&$info, $lesgroepen, $vak) {
        global $entity_type, $entity_multiple, $isWhat;
        if ($entity_type == 'PERSOON' && !empty($isWhat['isStudent']) && !$entity_multiple) {
                if ($vak != '') $info[] = enccommabr(display_subject($vak));
        } else {
                add($info, $lesgroepen, '', 'display_group');
                // we laten het vak alleen zien als het niet in de naam van de lesgroep zit
                if ($vak != '') {
                        foreach (explode(',', $vak) as $v) {
                                if (!vakmatch($v, $lesgroepen)) {
                                        $info[] = enccommabr(display_subject($vak));
                                        break;
                                }
                        }
                }
        }
}

// pixels per minute in the schedule
// one line of text (15px, see #rooster.tijden in css/style.css) is 10 minutes
define('PX_PER_MINUTE', 1.5);

function px($seconds) {
	return (int)round($seconds/60*PX_PER_MINUTE);
}

function hhmm($seconds) {
	return sprintf('%d:%02d', intdiv((int)$seconds, 3600), intdiv((int)$seconds%3600, 60));
}

// give every block in a day a lane (column): blocks that overlap in time
// are placed next to each other, all blocks in a group of overlapping
// blocks get the same width; related blocks (same 'key': groups and
// subjects) are kept in the same lane when possible
function layout_lanes(&$list) {
	usort($list, function ($a, $b) {
		return $a['start'] <=> $b['start'] ?: $b['end'] <=> $a['end'];
	});

	// first pass: groups of overlapping blocks and the number of lanes
	// needed in every group (the maximum number of simultaneous blocks)
	$groups = array();
	$group_end = -1;
	foreach ($list as $i => $blk) {
		if ($blk['start'] >= $group_end) $groups[] = array();
		$groups[count($groups) - 1][] = $i;
		$group_end = max($group_end, $blk['end']);
	}

	// second pass: assign lanes; at the start of a block at most lanes - 1
	// lanes are occupied, so there is always a free lane < lanes, and we
	// may pick the preferred one if it is free
	$preferred = array(); // key => lane where it was last placed
	foreach ($groups as $group) {
		$events = array();
		foreach ($group as $i) {
			$events[] = array($list[$i]['start'], 1);
			$events[] = array($list[$i]['end'], -1);
		}
		usort($events, function ($a, $b) { return $a[0] <=> $b[0] ?: $a[1] <=> $b[1]; });
		$lanes = 0; $active = 0;
		foreach ($events as $e) $lanes = max($lanes, $active += $e[1]);

		$lane_end = array_fill(0, $lanes, -1);
		foreach ($group as $i) {
			$blk = $list[$i];
			$lane = NULL;
			if (isset($preferred[$blk['key']])) {
				$p = $preferred[$blk['key']];
				if ($p < $lanes && $lane_end[$p] <= $blk['start']) $lane = $p;
			}
			if ($lane === NULL) for ($l = 0; $l < $lanes; $l++)
				if ($lane_end[$l] <= $blk['start']) { $lane = $l; break; }
			$lane_end[$lane] = $blk['end'];
			$preferred[$blk['key']] = $lane;
			$list[$i]['lane'] = $lane;
			$list[$i]['lanes'] = $lanes;
		}
	}
}

function print_diff($row) {
	$output = array();
	if ($row['f_d'] != $row['s_d'] || $row['f_u'] != $row['s_u'] || $row['f_t'] != $row['s_t']) {
		$when = isodayname($row['s_d']);
		// the lesson period if that says enough, otherwise the time
		if ($row['s_u'] > 0 && ($row['s_u'] != $row['f_u'] || $row['s_t'] == $row['f_t']))
			$when .= $row['s_u'];
		else $when .= ' '.hhmm($row['s_t']);
		$output[] = $when;
	}
        if ($row['f_groups'] != $row['s_groups'] && $row['s_groups'] != '') $output[] = make_link($row['s_groups'], display_group($row['s_groups']));
        if ($row['f_subjects'] != $row['s_subjects'] && $row['s_subjects'] != '') {
                if ($row['s_subjects'] != '' && !vakmatch($row['s_subjects'], $row['s_groups'])) $output[] = display_subject($row['s_subjects']);
        }
        if ($row['f_teachers'] != $row['s_teachers']) {
                if ($row['s_teachers'] != '') $output[] = make_link($row['s_teachers'], display_teacher($row['s_teachers']));//, NULL, $row[DAG2]);
                else $output[] = '<span class="unknown">DOC?</span>';
        }
        if ($row['f_locations'] != $row['s_locations']) {
                if ($row['s_locations'] != '') $output[] = make_link($row['s_locations']); //, NULL, $row[DAG2]);
                else $output[] = '<span class="unknown">LOK?</span>';
        }
        return implode('/', $output);
}

$empty_egrp_id = db_single_field("SELECT egrp_id FROM egrps WHERE egrp = ''");

html_start($_SERVER['EZ_PORTAL_INSTITUTION'], <<<EOS
	$(function(){
		// focus search box
		$('#q').focus();
		// autosubmit of a selectbox changes
		$('#select>select').change(function () { $('#select').submit(); });
	});
	EOS); ?>
<p><div class="noprint" style="float: left">
<form id="search" method="GET" name="search" accept-charset="UTF-8">
<input type="submit" value="Zoek:">
<input id="q" placeholder="llnr, groep, /vak, afk, lok, categorie of *" size="40" name="q"><?php if ($_GET['q'] != '') { if ($entity_type === '') echo(' <span class="error">Zoekterm "'.htmlenc($_GET['q']).'" niet gevonden.</span>'); else echo(' of kijk in de '.make_link('', 'lijst').'.'); } ?>
<input type="hidden" name="bw" value="<?=$bw?>">
<?php if ($default_week == $safe_week) { ?>
<input type="hidden" name="wk" value="">
<?php } else { ?>
<input type="hidden" name="wk" value="<?=$safe_week?>">
<?php } ?>
</form>
</div>
<div class="noprint" style="float:right">
<form id="select" method="GET" name="basisweek" accept-charset="UTF-8">
<?php if ($prev_week) { ?>
<a href="?q=<?=urlencode($_GET['q']).$link_tail_wowk.$prev_week.$link_tail_tail?>">&lt;</a>
<?php } else { ?>
<del>&lt;</del>
<?php } ?>
<select autocomplete="off" name="wk">
<?=$week_options?>
</select>
<?php if ($next_week) { ?>
<a href="?q=<?=urlencode($_GET['q']).$link_tail_wowk.$next_week.$link_tail_tail?>">&gt;</a>
<?php } else { ?>
<del>&gt;</del>
<?php } ?>
<select autocomplete="off" name="bw">
<option <?=($bw == 'b')?'selected ':''?>value="b">basisrooster</option>
<?php if ($rooster_info['type'] == 'week') { ?>
<option <?=($bw == 'w')?'selected ':''?>value="w">weekrooster</option>
<?php } else { ?>
<option disabled>weekrooster</option>
<?php } ?>
</select>
<input name="q" type="hidden" value="<?=htmlenc($_GET['q'])?>">
</form>
</div>
<div style="clear: both">
<?php //if (isset($_GET['debug'])) db_dump_result($data); ?>
</div>
<?php if ($entity_type === '') { ?>
<p>Selecteer hieronder een klas, docent, lokaal, vak of afdeling:
<p>Klassen:
<?php foreach ($res_klas as $entity_name) { echo(' '.make_link($entity_name, display_group($entity_name))); }; ?>
<p>Docenten:
<?php foreach ($res_doc as $entity_name) { echo(' '.make_link($entity_name, display_teacher($entity_name))); }; ?>
<p>Lokalen:
<?php foreach ($res_lok as $entity_name) { echo(' '.make_link($entity_name)); }; ?>
<!--<p>Vakken:
<?php foreach ($res_vak as $entity_name) { echo(' '.make_link($entity_name, substr($entity_name, 1))); }; ?>-->
<p>Afdelingen:
<?php foreach ($res_cat as $entity_name) { echo(' '.make_link($entity_name, display_group($entity_name))); }; ?><p>
<?php
} else {
	?><p><?php
	if ($entity_type == 'LESGROEP' || $entity_type == 'STAMKLAS') { ?>
<form method="GET" name="leerling" accept-charset="UTF-8">
<input type="hidden" name="bw" value="<?=$bw?>">
<?php		if ($default_week == $safe_week) { ?>
<input type="hidden" name="wk" value="">
<?php 		} else { ?>
<input type="hidden" name="wk" value="<?=$safe_week?>">
<?php 		} ?>
<?php 	}
	if ($_GET['q']) {
		if ($bw == 'b') echo('Basisrooster');
		else echo('Weekrooster');
		?> van <?=$type?><?php
		if ($student_groups != '') echo($student_groups);
	} 
	if ($entity_type == 'LESGROEP' || $entity_type == 'STAMKLAS') { ?>
</form>
<?php	}

?>
<?php
	// decide for every version if and how it is shown, the result is
	// a list of blocks per day, that are placed on their real times
	foreach ($data as $id => &$row) $row['f_id'] = $id;
	unset($row);
	$basis = ($bw == 'b') ? basis_versions($data) : array();
	$blocks = array(1 => array(), 2 => array(), 3 => array(), 4 => array(), 5 => array());

	foreach ($data as $id => $les) {
		if ($les['f_d'] < 1 || $les['f_d'] > 5) continue;
		// subjects that are left out of the schedule (config HIDE_SUBJECTS)
		if (subjects_hidden($les['f_subjects'])) continue;
		if ($bw == 'b' && !$les['f_base_match']) continue;

		$same_time = $les['s_id'] && $les['f_d'] == $les['s_d'] && $les['f_t'] == $les['s_t'];

		/* here we decide if and how the lesson is displayed */
		if (show_cancelled($les, $bw)) {
			// deze les is uitgevallen
			$extra = ' uitval';
			$comment = '(uitval)';
		} else if (show_new($les, $bw)) {
			// deze les is extra
			$extra = ' extra';
			$comment = '(extra)';
		} else if (show_replaced($les, $bw) && !$les['s_id']) {
			// vervangen door een les die niet in deze week
			// staat (of die verborgen is)
			$extra = ' verplaatstnaar';
			$comment = '(verplaatst)';
		} else if (show_replaced($les, $bw)) {
			// als de vervangende les zichtbaar is en op dezelfde tijd
			// staat, dan tonen we deze (ongeldige) les niet
			if (isset($data[$les['s_id']]) && $same_time) continue;
			// in andere gevallen: toon de les als verplaatstnaar
			$extra = ' verplaatstnaar';
			$comment = '(naar '.print_diff($les).')';
		} else if (show_replacement($les, $bw)) {
			// de nieuwe les die bij een gewijzigde les hoort: in geel als
			// de oorspronkelijke les in dit rooster hoort en op dezelfde tijd stond
			if (isset($data[$les['s_id']]) && $same_time) {
				$extra = ' gewijzigd';
				$comment = '(was '.print_diff($les).')';
			} else {
				$extra = ' verplaatstvan';
				$comment = '(van '.print_diff($les).')';
			}
		} else if (show_normal($les, $bw, $basis)) {
			$extra = '';
			$comment = '';
		} else continue; // do not show

		// the lines of the lesson: klas/vak or lesgroep, teachers, rooms; what is
		// left out (e.g. the teacher in the schedule of that teacher) makes the
		// next lines come up
		$line = array(array(), array(), array());
		add_lv($line[0], $les['f_groups'], $les['f_subjects']);
		add($line[1], $les['f_teachers'], '', 'display_teacher');
		add($line[2], $les['f_locations']);
		$lines = array();
		foreach ($line as $items) if (count($items)) $lines[] = implode('/', $items);

		$title = hhmm($les['f_t']).'-'.hhmm($les['f_t'] + $les['f_dur']);
		if ($bw == 'w' && $les['f_change'] != '') $title .= ' '.$les['f_change'];

		// the comment (uitval, ...) and the enrollment mark at the end of the first line
		$right = '';
		if ($bw != 'b' && $les['f_base_students_egrp_id'] != $les['f_week_students_egrp_id']) {
			if ($les['f_base_match'] && $les['f_week_match'] && $les['f_base_students_egrp_id'] != $empty_egrp_id && $les['f_week_students_egrp_id'] != $empty_egrp_id)
				$right .= '<span class="mark inschrijvinggewijzigd"></span>';
			else if (($les['f_base_match'] && !$les['f_week_match']) || $les['f_week_students_egrp_id'] == $empty_egrp_id)
				$right .= '<span class="mark uitgeschreven"></span>';
			else $right .= '<span class="mark ingeschreven"></span>';
		}
		// the comment may run over several lines: it may break after a comma
		if ($comment) $right .= '<span class="comment">'.str_replace(',', ',<wbr>', $comment).'</span>';

		ob_start(); ?>
<div class="les<?=$right != '' ? ' met-rechts' : ''?>" data-zid="<?=$les['zid']?>">
<div class="links">
<?php		foreach ($lines as $l) { ?>
<div class="regel"><?=$l?></div>
<?php		} ?>
</div>
<?php		if ($right != '') { ?>
<div class="rechts"><?=$right?></div>
<?php		} ?>
<div class="clear"></div></div>
<?php		$blocks[$les['f_d']][] = array(
			'start' => (int)$les['f_t'],
			'end' => (int)$les['f_t'] + max((int)$les['f_dur'], 600),
			'class' => $extra,
			'key' => strtolower($les['f_groups'].'|'.$les['f_subjects']),
			'title' => $title,
			'html' => ob_get_clean());
	}

	// the time axis: a column with start times and one or more columns with
	// the lesson periods and breaks (one per group of years, config
	// TIME_AXIS_GROUPS), the same for every week of the roosterproject
	$project_axis = project_time_axis($sisy_id);
	$axis_labels = $project_axis['labels'];
	$axis_entries = $project_axis['entries'];
	$ncols = count($axis_labels);

	// per start time: the label (lesson period or break) in every column
	$axis = array();
	foreach ($axis_entries as $c => $entries)
		foreach ($entries as $start => $label) $axis[$start][$c] = $label;
	ksort($axis);

	// vertical range: from the earliest to the latest thing on the screen
	$day_start = NULL;
	$day_end = NULL;
	foreach ($blocks as $day => $list) foreach ($list as $blk) {
		if ($day_start === NULL || $blk['start'] < $day_start) $day_start = $blk['start'];
		if ($day_end === NULL || $blk['end'] > $day_end) $day_end = $blk['end'];
	}
	// the end of the school day (end of the last lesson period) is on the
	// axis too, with only a time
	$day_end_axis = $project_axis['end'];
	if ($day_end_axis !== NULL && !isset($axis[$day_end_axis])) $axis[$day_end_axis] = array();
	foreach ($axis as $start => $nrs) {
		if ($day_start === NULL || $start < $day_start) $day_start = $start;
		if ($day_end === NULL || $start > $day_end) $day_end = $start;
	}
	if ($day_start === NULL) { $day_start = 8*3600; $day_end = 16*3600; }
	// a little space above the first and below the last line, so that the
	// labels (centered on their line) fit
	$day_start = 300*floor(($day_start - 300)/300);
	$day_end = 300*ceil(($day_end + 300)/300);
	$height = px($day_end - $day_start);

	// time lines: at every start time, or every hour if there are none
	$lines = array_keys($axis);
	if (!count($lines)) for ($t = 3600*ceil($day_start/3600); $t < $day_end; $t += 3600) $lines[] = $t;

	// the times of the time axis: on their lines
	$axis_html = array();
	foreach ($lines as $t)
		$axis_html[] = '<div class="tijdlabel tijd" style="top: '.px($t - $day_start).'px">'.
			hhmm($t).'</div>';

	// the lesson periods and breaks: in the middle of the time they label
	// (until the next entry in the same column, or the end of the day);
	// adjacent columns with the same label at the same time are joined (and
	// so centered between the columns, under the '/' of the header)
	$axis_end = ($day_end_axis !== NULL) ? $day_end_axis : $day_end;
	$col_starts = array();
	foreach ($axis_entries as $c => $entries) $col_starts[$c] = array_keys($entries);
	$span_end = function ($c, $t) use ($col_starts, $axis_end) {
		foreach ($col_starts[$c] as $s) if ($s > $t) return $s;
		return $axis_end;
	};
	foreach ($axis as $t => $labels_at_t) {
		$c = 0;
		while ($c < $ncols) {
			$u = isset($labels_at_t[$c]) ? $labels_at_t[$c] : NULL;
			$span = 1;
			while ($u !== NULL && $c + $span < $ncols && isset($labels_at_t[$c + $span]) &&
				$labels_at_t[$c + $span] === $u) $span++;
			if ($u !== NULL) {
				$end = $span_end($c, $t);
				for ($k = 1; $k < $span; $k++) $end = min($end, $span_end($c + $k, $t));
				// a rectangle from the start to the end of the period or break
				// (1px room around it, like the lessons), the label in the middle;
				// all rectangles are one column wide, a shared one is centered
				// between its columns (under the '/')
				$axis_html[] = '<div class="tijdvak'.(ctype_digit($u) ? '' : ' pauze').
					'" style="top: '.px($t - $day_start).'px; height: '.(px($end - $t) - 1).
					'px; left: calc(var(--tijd) + '.($c + ($span - 1)/2).
					' * var(--uur) + 1px); width: calc(var(--uur) - 2px)"></div>';
				// breaks (K, G, W) look different from lesson periods
				$axis_html[] = '<div class="tijdlabel uur'.(ctype_digit($u) ? '' : ' pauze').
					'" style="top: '.px(($t + $end)/2 - $day_start).
					'px; left: calc(var(--tijd) + '.$c.' * var(--uur)); width: calc('.$span.
					' * var(--uur))">'.$u.'</div>';
			}
			$c += $span;
		}
	}

	foreach ($blocks as $day => &$list) layout_lanes($list);
	unset($list);
?>
<div id="rooster" class="tijden" style="--kolommen: <?=$ncols?>">
<div class="kop as">
<span style="left: calc(var(--tijd) / 2)">tijd</span>
<?php	// the names of the columns (O/B): every name centered above its column,
	// a '/' between two columns (above the labels that they share)
	foreach ($axis_labels as $c => $label) { ?>
<span style="left: calc(var(--tijd) + <?=$c?>.5 * var(--uur))"><?=$label?></span>
<?php		if ($c + 1 < count($axis_labels)) { ?>
<span style="left: calc(var(--tijd) + <?=$c + 1?> * var(--uur))">/</span>
<?php		}
	} ?>
</div>
<?php	for ($j = 1; $j <= 5; $j++) { ?>
<div class="kop"><?=isodayname($j)?> <?=date("j-n", strtotime('+'.($j - 1).' days', $thismonday))?></div>
<?php	} ?>
<div class="tijdas" style="height: <?=$height?>px">
<?=implode("\n", $axis_html)?>
</div>
<?php	for ($j = 1; $j <= 5; $j++) { ?>
<div class="dag" style="height: <?=$height?>px">
<?php		foreach ($lines as $t) { ?>
<div class="lijn" style="top: <?=px($t - $day_start)?>px"></div>
<?php		}
		foreach ($blocks[$j] as $blk) { ?>
<div class="blok<?=$blk['class']?>" title="<?=htmlenc($blk['title'])?>" style="top: <?=px($blk['start'] - $day_start)?>px; height: <?=px($blk['end'] - $blk['start']) - 1?>px; left: calc(var(--tussenruimte) + <?=$blk['lane']?> * (100% - var(--tussenruimte)) / <?=$blk['lanes']?>); width: calc((100% - var(--tussenruimte)) / <?=$blk['lanes']?> - var(--tussenruimte))">
<?=$blk['html']?></div>
<?php		} ?>
</div>
<?php	} ?>
</div>
<?php if ($bw == 'w') { ?>
<div class="noprint small">Kleurcodes en symbolen:
<span class="legenda uitval">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;uitval,
<span class="legenda gewijzigd">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;gewijzigd,
<span class="legenda extra">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;nieuw,
<span class="legenda verplaatstvan">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;verplaatst van,
<span class="legenda verplaatstnaar">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;verplaatst naar,
<span class="legenda inschrijvinggewijzigd"></span>&nbsp;inschrijving gewijzigd,
<span class="legenda uitgeschreven"></span>&nbsp;uitgeschreven,
<span class="legenda ingeschreven"></span>&nbsp;ingeschreven.
</div>
<?php }
}
?>
<span id="updateinfo">
Rooster v<?=$rooster_version?>/<?=$rooster_info['last_modified']?>,
<?php if ($estgrps_cversion_info) { ?>
basisgroepen uit Zermelo v<?=$estgrps_cversion_info['version']?>/<?=$estgrps_cversion_info['created']?>,
<?php } else if ($estgrps_id) { ?>
basisgroepen uit week <?=$estgrps_pversion_info['week']?>/v<?=$estgrps_pversion_info['version']?>/<?=$estgrps_pversion_info['last_modified']?>,
<?php } else { ?>
<span class="unknown">geen basisgroepen gekoppeld</span>,
<?php } ?>
deelnames v<?=$participations_version?>/<?=$pversion_info['last_modified']?>,
laatste synchronisatie <?=$weeks[$week_id]['last_sync']?>.
<a href="browse.php">[info: roosterprojecten, weken, groepen, docenten, lokalen]</a>,
<a href="forget_access_token.php">[cookie van <?=$access_info['entity_name']?> verwijderen]</a>,
<?php $hash = md5(config('PERMALINK_SECRET').$access_info['access_token']); ?> persoonlijke link:
<a href="permalink.php?access_id=<?=$access_info['access_id']?>&amp;hash=<?=$hash?>">ez-portal.nl/ovc</a>
</span>
<?php html_end(); ?>
