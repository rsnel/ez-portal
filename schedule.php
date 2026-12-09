<?php
// the schedule of an entity (or more) in a week: the weeks, the versions of
// a week, finding entities, the lessons and how they are shown; shared by
// index.php (the schedule), json.php, ical.php, naast.php and tussenuren.php
//
// needs common.php (it does not include it itself, so that the tests can
// load it with stubs)

// the weeks that can be shown: with a complete schedule, not archived
function schedule_weeks() {
	return db_all_assoc_rekey(<<<EOQ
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
		EOQ);
}

// the week that is shown by default: this week until the end of friday
// (16:50 at the OVC), then the next one; the newest week if there is none
function schedule_default_week_id($weeks) {
	$offset = $_SERVER['REQUEST_TIME'] + 2*24*60*60 + (10 + 7*60)*60;
	$current_week = date('W', $offset);
	$current_year = date('o', $offset);
	$id = db_single_field(<<<EOQ
		SELECT week_id FROM weeks
		JOIN (
			SELECT DISTINCT week_id FROM roosters WHERE rooster_ok = 1
		) AS valid USING (week_id)
		JOIN sisys USING (sisy_id)
		WHERE sisy_archived != 1
		AND ( year > ? OR ( year = ? AND week >= ? ) )
		ORDER BY year, week
		EOQ, $current_year, $current_year, $current_week);
	return $id ? $id : array_key_last($weeks);
}

// the week_id of week number $wk; a week number can occur in more than one
// schoolInSchoolYear (in the summer, or when there are more projects),
// prefer the one of the default week; the default week if it doesn't exist
function schedule_week_id($weeks, $wk, $default_week_id) {
	$week_id = 0;
	foreach ($weeks as $idx => $week) {
		if ($wk == $week['week']) {
			if (!$week_id || $week['sisy_id'] == $weeks[$default_week_id]['sisy_id'])
				$week_id = $idx;
		}
	}
	return $week_id ? $week_id : $default_week_id;
}

// everything about the versions of a week that is needed to show it; also
// selects the settings of the roosterproject (config_project)
function schedule_context($weeks, $week_id) {
	$c = array('week_id' => $week_id, 'week' => $weeks[$week_id]);
	$c['rooster_info'] = db_single_row(<<<EOQ
		SELECT version, WKTM(last_modified) last_modified, rooster_id
		FROM (
			SELECT COUNT(rooster_id) version,
				MAX(rooster_lastModified) last_modified, MAX(rooster_id) rooster_id
			FROM roosters
			WHERE rooster_ok = 1
			AND week_id = ?
		) AS tmp
		EOQ, $week_id);
	if (!$c['rooster_info']) fatal("no rooster info?!?!?!");
	$rooster_id = $c['rooster_info']['rooster_id'];
	$r = db_single_row('SELECT rooster_type, estgrps_id, estgrps_comment FROM roosters WHERE rooster_id = ?',
		$rooster_id);
	$c['rooster_info']['type'] = $r['rooster_type'];
	$c['rooster_version'] = $c['rooster_info']['version'];
	$c['estgrps_id'] = $r['estgrps_id'];
	$c['estgrps_comment'] = $r['estgrps_comment'];
	$c['estgrps_pversion_id'] = db_single_field(<<<EOQ
		SELECT pversion_id
		FROM roosters JOIN estgrps
		USING (estgrps_id)
		WHERE rooster_id = ?
		EOQ, $rooster_id);

	// basisgroepen from a version of the real groups (courses.php)?
	$c['estgrps_cversion_info'] = $c['estgrps_id'] && !$c['estgrps_pversion_id'] &&
		course_versions_exist() ? db_single_row(<<<EOQ
		SELECT WKTM(cv.cversion_created) created,
			( SELECT COUNT(*) FROM course_versions cv2
				WHERE cv2.sisy_id = cv.sisy_id AND cv2.cversion_id <= cv.cversion_id ) version
		FROM estgrps JOIN course_versions AS cv USING (cversion_id)
		WHERE estgrps_id = ?
		EOQ, $c['estgrps_id']) : NULL;

	$c['estgrps_pversion_info'] = db_single_row(<<<EOQ
		SELECT *, WKTM(pversion_lastModified) last_modified
		FROM pversions
		JOIN weeks USING (week_id)
		JOIN (
			SELECT week_id, COUNT(pversion_id) version
			FROM pversions
			GROUP BY week_id
		) AS pversion_version USING (week_id)
		WHERE pversion_id = ?
		EOQ, $c['estgrps_pversion_id']);

	$c['pversion_info'] = db_single_row(<<<EOQ
		SELECT version, WKTM(last_modified) last_modified
		FROM (
			SELECT COUNT(pversion_id) version,
				MAX(pversion_lastModified) last_modified
			FROM pversions
			WHERE pversion_ok = 1
			AND week_id = ?
		) AS tmp
		EOQ, $week_id);
	if (!$c['pversion_info']) fatal("no pversion info?!?!?!");
	$c['participations_version'] = $c['pversion_info']['version'];

	$c['thismonday'] = $weeks[$week_id]['monday_unix_timestamp'];
	$c['sisy_id'] = $weeks[$week_id]['sisy_id'];

	// settings of this roosterproject override the global ones
	config_project($c['sisy_id']);
	$no_bos = db_single_field("SELECT COUNT(bos_id) FROM boss WHERE sisy_id = ?", $c['sisy_id']);
	if ($no_bos != 1) fatal("unsupported value of no brach_of_schools $no_bos, only 1 supported at the moment");
	$c['bos_id'] = db_single_field("SELECT bos_id FROM boss WHERE sisy_id = ?", $c['sisy_id']);
	$c['empty_egrp_id'] = db_single_field("SELECT egrp_id FROM egrps WHERE egrp = ''");
	return $c;
}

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

// the entities of a search (comma separated, of the same type; lesgroepen
// and stamklassen can be mixed): array('type', 'name', 'id', 'multiple'),
// type '' if the first one is not found, '*' for everything
function schedule_resolve($q) {
	$qs = explode(',', $q);
	if ($qs[0] == '*') return array('type' => '*', 'name' => '*', 'id' => NULL, 'multiple' => 0);
	$result = find_entity(trim($qs[0]));
	if (!$result) return array('type' => '', 'name' => '', 'id' => NULL, 'multiple' => 0);
	$ent = array('type' => $result['entity_type'], 'name' => $result['entity_name'],
		'id' => $result['entity_id'], 'multiple' => 0);
	while (array_shift($qs) && count($qs)) {
		$result = find_entity(trim($qs[0]));
		if ($result && ( $ent['type'] == $result['entity_type'] ||
			( $ent['type'] == 'STAMKLAS' && $result['entity_type'] == 'LESGROEP' ) ||
			( $ent['type'] == 'LESGROEP' && $result['entity_type'] == 'STAMKLAS'))) {
			$ent['id'] .= ','.$result['entity_id'];
			$ent['name'] .= ','.$result['entity_name'];
			$ent['multiple'] = 1;
		}
	}
	// sorted if there are more
	if ($ent['multiple']) {
		$tmp = explode(',', $ent['name']);
		sort($tmp);
		$ent['name'] = implode(',', $tmp);
	}
	return $ent;
}

// the lessons (rows of master_query, by f_id) of the entities of
// schedule_resolve() in the week of $c; sets $ent['isWhat'] (the users row)
// for a PERSOON
function schedule_data(&$ent, $c) {
	$args = array($c['rooster_version'], $c['participations_version'], $c['week_id'], $c['estgrps_id']);
	$ent['isWhat'] = NULL;
	switch ($ent['type']) {
	case 'LESGROEP':
	case 'STAMKLAS':
		$lln = lln_query($ent['id'], $c['rooster_version'], $c['participations_version'],
			$c['week_id'], $c['estgrps_id']);
		// no students: show nothing (master_query without ids shows everything)
		if (!$lln) $lln = '0';
		$data = master_query($lln, 'students', ...$args);
		break;
	case 'CATEGORIE':
		$groups = db_single_field(<<<EOQ
			SELECT GROUP_CONCAT(entity_id)
			FROM entity_zids WHERE sisy_id = ?
			AND bos_id = ? AND parent_entity_id IN ( {$ent['id']} )
			EOQ, $c['sisy_id'], $c['bos_id']);
		if (!$groups) $groups = '0';
		$data = master_query($groups, 'groups', ...$args);
		break;
	case 'LOKAAL':
		$data = master_query($ent['id'], 'locations', ...$args);
		break;
	case 'PERSOON':
		$ent['isWhat'] = db_single_row("SELECT * FROM users WHERE entity_id = ?", (int)$ent['id']);
		$isWhat = $ent['isWhat'];
		if ($isWhat['isFamilyMember'])
			fatal("{$ent['name']} is ouder, dat kan het systeem nog niet aan...");
		if ($isWhat['isEmployee'] && $isWhat['isStudent'])
			fatal("{$ent['name']} is zowel docent als leerling, dat kan het systeem nog niet aan...");
		if ($isWhat['isStudent']) $data = master_query($ent['id'], 'students', ...$args);
		else if ($isWhat['isEmployee']) $data = master_query($ent['id'], 'teachers', ...$args);
		else fatal("{$ent['name']} is geen leerling en geen docent");
		break;
	case 'VAK':
		$data = master_query($ent['id'], 'subjects', ...$args);
		break;
	case '*':
		$data = master_query(NULL, '', ...$args);
		break;
	default:
		fatal('onmogelijk type');
	}
	return db_build_assoc_rekey($data);
}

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

// a link to the schedule of $target; $link_base: the page ('' is the page
// itself, naast.php links to index.php)
function make_link($target, $text = NULL) {
	global $link_tail, $link_tail_tail, $link_base;
	return '<a href="'.$link_base.'?q='.urlencode($target).$link_tail.($text?$text:$target).'</a>';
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


// decide for every lesson (row of schedule_data) if and how it is shown:
// a list of items with day (1..5), start and end (seconds since midnight),
// status ('' normal, uitval, extra, verplaatstnaar, gewijzigd,
// verplaatstvan), comment (html), mark ('' or inschrijvinggewijzigd,
// uitgeschreven, ingeschreven: the enrollment in the week differs from the
// basisgroepen) and les (the row)
function schedule_lessons($data, $bw, $empty_egrp_id) {
	foreach ($data as $id => &$row) $row['f_id'] = $id;
	unset($row);
	$basis = ($bw == 'b') ? basis_versions($data) : array();
	$items = array();

	foreach ($data as $id => $les) {
		if ($les['f_d'] < 1 || $les['f_d'] > 5) continue;
		// subjects that are left out of the schedule (config HIDE_SUBJECTS)
		if (subjects_hidden($les['f_subjects'])) continue;
		if ($bw == 'b' && !$les['f_base_match']) continue;

		$same_time = $les['s_id'] && $les['f_d'] == $les['s_d'] && $les['f_t'] == $les['s_t'];

		/* here we decide if and how the lesson is displayed */
		if (show_cancelled($les, $bw)) {
			// deze les is uitgevallen
			$extra = 'uitval';
			$comment = '(uitval)';
		} else if (show_new($les, $bw)) {
			// deze les is extra
			$extra = 'extra';
			$comment = '(extra)';
		} else if (show_replaced($les, $bw) && !$les['s_id']) {
			// vervangen door een les die niet in deze week
			// staat (of die verborgen is)
			$extra = 'verplaatstnaar';
			$comment = '(verplaatst)';
		} else if (show_replaced($les, $bw)) {
			// als de vervangende les zichtbaar is en op dezelfde tijd
			// staat, dan tonen we deze (ongeldige) les niet
			if (isset($data[$les['s_id']]) && $same_time) continue;
			// in andere gevallen: toon de les als verplaatstnaar
			$extra = 'verplaatstnaar';
			$comment = '(naar '.print_diff($les).')';
		} else if (show_replacement($les, $bw)) {
			// de nieuwe les die bij een gewijzigde les hoort: in geel als
			// de oorspronkelijke les in dit rooster hoort en op dezelfde tijd stond
			if (isset($data[$les['s_id']]) && $same_time) {
				$extra = 'gewijzigd';
				$comment = '(was '.print_diff($les).')';
			} else {
				$extra = 'verplaatstvan';
				$comment = '(van '.print_diff($les).')';
			}
		} else if (show_normal($les, $bw, $basis)) {
			$extra = '';
			$comment = '';
		} else continue; // do not show

		// the enrollment mark
		$mark = '';
		if ($bw != 'b' && $les['f_base_students_egrp_id'] != $les['f_week_students_egrp_id']) {
			if ($les['f_base_match'] && $les['f_week_match'] && $les['f_base_students_egrp_id'] != $empty_egrp_id && $les['f_week_students_egrp_id'] != $empty_egrp_id)
				$mark = 'inschrijvinggewijzigd';
			else if (($les['f_base_match'] && !$les['f_week_match']) || $les['f_week_students_egrp_id'] == $empty_egrp_id)
				$mark = 'uitgeschreven';
			else $mark = 'ingeschreven';
		}

		$items[] = array('id' => $id, 'day' => (int)$les['f_d'],
			'start' => (int)$les['f_t'],
			'end' => (int)$les['f_t'] + max((int)$les['f_dur'], 600),
			'status' => $extra, 'comment' => $comment, 'mark' => $mark, 'les' => $les);
	}
	return $items;
}

// the block of a lesson in the grid (see schedule_grid): the lines of the
// lesson (klas/vak or lesgroep, teachers, rooms; what is left out, e.g. the
// teacher in the schedule of that teacher, makes the next lines come up),
// the comment and the enrollment mark
function schedule_lines($les) {
	$line = array(array(), array(), array());
	add_lv($line[0], $les['f_groups'], $les['f_subjects']);
	add($line[1], $les['f_teachers'], '', 'display_teacher');
	add($line[2], $les['f_locations']);
	$lines = array();
	foreach ($line as $items) if (count($items)) $lines[] = implode('/', $items);
	return $lines;
}

// html to plain text (for json and ical)
function plain($html) {
	return trim(html_entity_decode(strip_tags($html), ENT_QUOTES|ENT_HTML5, 'UTF-8'));
}

function schedule_block($item, $bw) {
	$les = $item['les'];
	$lines = schedule_lines($les);

	$title = hhmm($les['f_t']).'-'.hhmm($les['f_t'] + $les['f_dur']);
	if ($bw == 'w' && $les['f_change'] != '') $title .= ' '.$les['f_change'];

	// the comment (uitval, ...) and the enrollment mark at the end of the first line
	$right = '';
	if ($item['mark'] != '') $right .= '<span class="mark '.$item['mark'].'"></span>';
	// the comment may run over several lines: it may break after a comma
	if ($item['comment']) $right .= '<span class="comment">'.str_replace(',', ',<wbr>', $item['comment']).'</span>';

	ob_start(); ?>
<div class="les<?=$right != '' ? ' met-rechts' : ''?>" data-zid="<?=$les['zid']?>">
<div class="links">
<?php	foreach ($lines as $l) { ?>
<div class="regel"><?=$l?></div>
<?php	} ?>
</div>
<?php	if ($right != '') { ?>
<div class="rechts"><?=$right?></div>
<?php	} ?>
<div class="clear"></div></div>
<?php	return array(
		'start' => $item['start'],
		'end' => $item['end'],
		'class' => $item['status'] != '' ? ' '.$item['status'] : '',
		'key' => strtolower($les['f_groups'].'|'.$les['f_subjects']),
		'title' => $title,
		'html' => ob_get_clean());
}

// the schedule as a grid: the time axis of the roosterproject and a column
// for every list of blocks in $columns (the days of the week, or the
// entities of naast.php), with $headers (html) above them; $class: extra
// classes of #rooster
function schedule_grid($columns, $headers, $sisy_id, $class = '') {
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
	foreach ($columns as $list) foreach ($list as $blk) {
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

	foreach ($columns as &$list) layout_lanes($list);
	unset($list);
	ob_start();
?>
<div id="rooster" class="tijden<?=$class?>" style="--kolommen: <?=$ncols?>; --dagen: <?=count($columns)?>">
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
<?php	foreach ($headers as $h) { ?>
<div class="kop"><?=$h?></div>
<?php	} ?>
<div class="tijdas" style="height: <?=$height?>px">
<?=implode("\n", $axis_html)?>
</div>
<?php	foreach ($columns as $list) { ?>
<div class="dag" style="height: <?=$height?>px">
<?php		foreach ($lines as $t) { ?>
<div class="lijn" style="top: <?=px($t - $day_start)?>px"></div>
<?php		}
		foreach ($list as $blk) { ?>
<div class="blok<?=$blk['class']?>" title="<?=htmlenc($blk['title'])?>" style="top: <?=px($blk['start'] - $day_start)?>px; height: <?=px($blk['end'] - $blk['start']) - 1?>px; left: calc(var(--tussenruimte) + <?=$blk['lane']?> * (100% - var(--tussenruimte)) / <?=$blk['lanes']?>); width: calc((100% - var(--tussenruimte)) / <?=$blk['lanes']?> - var(--tussenruimte))">
<?=$blk['html']?></div>
<?php		} ?>
</div>
<?php	} ?>
</div>
<?php
	return ob_get_clean();
}

// the schedule of a week (or of the days in $days) as a grid: the items of
// schedule_lessons() as blocks; the headers link to the day (and back to
// the week) when $day_link is a function day (0 = week) => url
function schedule_week_grid($items, $bw, $sisy_id, $thismonday, $days = array(1, 2, 3, 4, 5), $day_link = NULL) {
	$columns = array();
	$headers = array();
	foreach ($days as $d) $columns[$d] = array();
	foreach ($items as $item) if (isset($columns[$item['day']])) $columns[$item['day']][] = schedule_block($item, $bw);
	foreach ($days as $d) {
		$h = isodayname($d).' '.date("j-n", strtotime('+'.($d - 1).' days', $thismonday));
		if ($day_link) $h = '<a href="'.$day_link(count($days) == 1 ? 0 : $d).'">'.$h.'</a>';
		$headers[] = $h;
	}
	return schedule_grid(array_values($columns), $headers, $sisy_id, count($days) == 1 ? ' eendag' : '');
}
// the members (entity_ids) of the egrps (sets of students) of the lessons
function schedule_egrp_members($data) {
	$egrps = array();
	foreach ($data as $les) {
		$egrps[(int)$les['f_base_students_egrp_id']] = 1;
		$egrps[(int)$les['f_week_students_egrp_id']] = 1;
	}
	unset($egrps[0]);
	if (!count($egrps)) return array();
	$in = implode(',', array_keys($egrps));
	$out = array();
	foreach (db_all_assoc("SELECT egrp_id, GROUP_CONCAT(entity_id) members FROM entities2egrps WHERE egrp_id IN ( $in ) GROUP BY egrp_id") as $r)
		$out[$r['egrp_id']] = array_flip(explode(',', $r['members']));
	return $out;
}

// the lessons of one student out of the lessons of a group of students
// (schedule_data of the group): as if the schedule of only that student
// was asked for
function schedule_student_data($data, $student_id, $members) {
	$out = array();
	foreach ($data as $id => $les) {
		$b = (int)$les['f_base_students_egrp_id'];
		$w = (int)$les['f_week_students_egrp_id'];
		$les['f_base_match'] = (int)isset($members[$b][$student_id]);
		$les['f_week_match'] = (int)isset($members[$w][$student_id]);
		if ($les['f_base_match'] || $les['f_week_match']) $out[$id] = $les;
	}
	return $out;
}

// the lessons that a student really has (items of schedule_lessons): not
// cancelled or moved away, and (in the weekrooster) not unenrolled
function schedule_attended($items) {
	$out = array();
	foreach ($items as $item) {
		if (in_array($item['status'], array('uitval', 'verplaatstnaar'))) continue;
		if ($item['mark'] == 'uitgeschreven') continue;
		$out[] = $item;
	}
	return $out;
}

// the tussenuren of a student per day (1..5): the lesson periods (of the
// time axis) without a lesson between the first and the last lesson of the
// day; the column of the axis is the one that fits the lessons best; without
// a time axis every 40 minutes count as one
function schedule_tussenuren($items, $axis) {
	// the column with the most lessons that start on one of its periods
	$best = NULL;
	$best_hits = -1;
	foreach ($axis['entries'] as $c => $entries) {
		$hits = 0;
		foreach ($items as $item) if (isset($entries[$item['start']])) $hits++;
		if ($hits > $best_hits) { $best = $c; $best_hits = $hits; }
	}
	$periods = array();	// array(start, end) of the lesson periods
	if ($best !== NULL) {
		$starts = array_keys($axis['entries'][$best]);
		foreach ($starts as $i => $start) {
			if (!ctype_digit((string)$axis['entries'][$best][$start])) continue;
			$end = isset($starts[$i + 1]) ? $starts[$i + 1] : $axis['end'];
			if ($end === NULL) $end = $start + 2400;
			$periods[] = array($start, $end);
		}
	}

	$out = array(1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0);
	$days = array();
	foreach ($items as $item) $days[$item['day']][] = array($item['start'], $item['end']);
	foreach ($days as $day => $list) {
		sort($list);
		// merge overlapping lessons
		$merged = array();
		foreach ($list as $iv) {
			if (count($merged) && $iv[0] <= $merged[count($merged) - 1][1])
				$merged[count($merged) - 1][1] = max($merged[count($merged) - 1][1], $iv[1]);
			else $merged[] = $iv;
		}
		for ($i = 1; $i < count($merged); $i++) {
			$from = $merged[$i - 1][1];
			$to = $merged[$i][0];
			if (count($periods)) {
				// a minute of slack: lessons that end a little late or start early
				foreach ($periods as $p) if ($p[0] >= $from - 60 && $p[1] <= $to + 60) $out[$day]++;
			} else $out[$day] += intdiv($to - $from + 120, 2400);
		}
	}
	return $out;
}

// a key in a url (json.php, ical.php) that gives access like the cookie of
// $access_info, for programs and calendars that can't use the cookie:
// <access_id>-<hmac>; it stops working when the access token is removed
function feed_key($access_info) {
	return $access_info['access_id'].'-'.substr(hash_hmac('sha256', 'feed|'.$access_info['access_id'],
		config('PERMALINK_SECRET').$access_info['access_token']), 0, 32);
}

// the access info of the key in the url (feed_key) or else of the cookie
function feed_access_info() {
	if (isset($_GET['key']) && preg_match('/^([0-9]+)-([0-9a-f]{32})$/', $_GET['key'], $m)) {
		$access_info = db_single_row(<<<EOQ
			SELECT * FROM access
			JOIN entities USING (entity_id)
			JOIN users USING (entity_id)
			WHERE access_id = ?
			EOQ, $m[1]);
		if ($access_info && hash_equals(feed_key($access_info), $_GET['key'])) return $access_info;
		return NULL;
	}
	return get_access_info();
}

// the globals that the helpers (add, add_lv, make_link) use for the
// entities of schedule_resolve()
function schedule_globals($ent) {
	global $entity_type, $entity_name, $entity_multiple, $isWhat;
	$entity_type = $ent['type'];
	$entity_name = $ent['name'];
	$entity_multiple = $ent['multiple'];
	$isWhat = isset($ent['isWhat']) ? $ent['isWhat'] : NULL;
}

// the lesson period of a start time in the time axis of the project (the
// first column that has a lesson period starting then), NULL if none
function schedule_period($axis, $start) {
	foreach ($axis['entries'] as $entries)
		if (isset($entries[$start]) && ctype_digit((string)$entries[$start])) return (int)$entries[$start];
	return NULL;
}

// an item of schedule_lessons() as plain data (json.php, ical.php)
function schedule_item_data($item, $thismonday, $axis) {
	$les = $item['les'];
	$list = function ($s) { return $s == '' ? array() : explode(',', $s); };
	$hhmm = function ($t) { return sprintf('%02d:%02d', intdiv($t, 3600), intdiv($t%3600, 60)); };
	return array(
		'date' => date('Y-m-d', strtotime('+'.($item['day'] - 1).' days', $thismonday)),
		'day' => $item['day'],
		'start' => $hhmm($item['start']),
		'end' => $hhmm((int)$les['f_t'] + (int)$les['f_dur']),
		'period' => $les['f_u'] > 0 ? (int)$les['f_u'] : schedule_period($axis, $item['start']),
		'groups' => $list($les['f_groups']),
		'subjects' => $list($les['f_subjects']),
		'teachers' => $list($les['f_teachers']),
		'locations' => $list($les['f_locations']),
		'status' => $item['status'],
		'comment' => plain($item['comment']),
		'change' => (string)$les['f_change'],
		'enrollment' => $item['mark'],
		'summary' => plain(implode(' / ', schedule_lines($les))),
		'zid' => (int)$les['zid'],
		'appointment' => (int)$les['f_azid']);
}
?>
