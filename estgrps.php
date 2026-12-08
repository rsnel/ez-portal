#!/usr/bin/php
<?php
// estimated basisgroepen ('estgrps'): which students are in which group in
// the basisrooster; sync.php makes them from complete weeks that have only
// a basisrooster (no changes) and couples the best set to every new schedule
// version; with this script you can look at them and redo that by hand
//
// usage:
//   estgrps.php list                    all sets, with the week they were made from
//                                       (or the version of the real groups, courses.php)
//   estgrps.php show ESTGRPS_ID         the groups in a set, and the groups that
//                                       could not be split by department
//   estgrps.php make WEEK_ID [--force]  (re)make the set from the newest participations
//                                       of the week (--force: also if the week is not
//                                       a complete week with only a basisrooster),
//                                       then couple again
//   estgrps.php couple [WEEK_ID]        couple the best set to the newest schedule
//                                       version of the week (default: all weeks)
//   estgrps.php delete ESTGRPS_ID       remove a set (then couple again)
//
// every command runs in one transaction: if it fails, nothing is changed

require_once('common.php');

$usage = 'estgrps.php list | show ESTGRPS_ID | make WEEK_ID [--force] | couple [WEEK_ID] | delete ESTGRPS_ID';

$args = array_slice($argv, 1);
$force = in_array('--force', $args);
$args = array_values(array_diff($args, array('--force')));
if (!count($args)) fatal("usage: $usage");
$command = $args[0];
$arg = isset($args[1]) ? (int)$args[1] : NULL;

function require_arg($arg, $what) {
	global $usage;
	if (!$arg) fatal("$what missing, usage: $usage");
}

function estgrps_list() {
	$sets = db_all_assoc(<<<EOQ
		SELECT estgrps_id, pversion_id, week_id, year, week, sisy_project,
			WKTM(pversion_lastModified) last_modified,
			( SELECT COUNT(*) FROM estgrp2ppl ep WHERE ep.estgrps_id = e.estgrps_id ) n_groups,
			( SELECT COUNT(*) FROM estgrp2bad eb WHERE eb.estgrps_id = e.estgrps_id ) n_bad,
			( SELECT COUNT(*) FROM roosters r WHERE r.estgrps_id = e.estgrps_id ) n_roosters
		FROM estgrps AS e
		JOIN pversions USING (pversion_id)
		JOIN weeks USING (week_id)
		JOIN sisys USING (sisy_id)
		ORDER BY year, week, estgrps_id
		EOQ);
	if (course_versions_exist()) foreach (db_all_assoc(<<<EOQ
		SELECT estgrps_id, cversion_id, sisy_project, WKTM(cversion_created) last_modified,
			( SELECT COUNT(*) FROM course_versions cv2
				WHERE cv2.sisy_id = cv.sisy_id AND cv2.cversion_id <= cv.cversion_id ) version,
			( SELECT COUNT(*) FROM estgrp2ppl ep WHERE ep.estgrps_id = e.estgrps_id ) n_groups,
			( SELECT COUNT(*) FROM roosters r WHERE r.estgrps_id = e.estgrps_id ) n_roosters
		FROM estgrps AS e
		JOIN course_versions AS cv USING (cversion_id)
		JOIN sisys USING (sisy_id)
		ORDER BY cversion_id
		EOQ) as $s) $sets[] = array('estgrps_id' => $s['estgrps_id'], 'year' => 'Zermelo',
			'week' => 'v'.$s['version'], 'week_id' => 0, 'sisy_project' => $s['sisy_project'],
			'last_modified' => $s['last_modified'], 'n_groups' => $s['n_groups'],
			'n_bad' => 0, 'n_roosters' => $s['n_roosters']);
	if (!count($sets)) {
		echo("there are no estimated groups (yet)\n");
		return;
	}
	printf("%-10s %-8s %-8s %-20s %-14s %7s %7s %9s\n", 'estgrps_id', 'week', 'week_id',
		'project', 'participations', 'groups', 'merged', 'roosters');
	foreach ($sets as $s) printf("%-10d %-8s %-8d %-20s %-14s %7d %7d %9d\n",
		$s['estgrps_id'], $s['year'].'-'.$s['week'], $s['week_id'],
		html_entity_decode($s['sisy_project']), $s['last_modified'],
		$s['n_groups'], $s['n_bad'], $s['n_roosters']);
}

function estgrps_show($estgrps_id) {
	$groups = db_all_assoc(<<<EOQ
		SELECT g.entity_name, g.entity_type, egrp_count, egrp
		FROM estgrp2ppl AS ep
		JOIN entities AS g USING (entity_id)
		JOIN egrps USING (egrp_id)
		WHERE ep.estgrps_id = ?
		ORDER BY g.entity_type DESC, g.entity_name
		EOQ, $estgrps_id);
	if (!count($groups)) fatal("estgrps_id=$estgrps_id has no groups (or does not exist)");

	echo("groups (students):\n");
	foreach ($groups as $g) printf("  %-9s %-24s %4d  %s\n", strtolower($g['entity_type']),
		$g['entity_name'], $g['egrp_count'], $g['egrp']);

	// groups that consist of students of more than one department, they
	// are replaced by a new (merged) group per department
	$bad = db_all_assoc(<<<EOQ
		SELECT old.entity_name old_name, new.entity_name new_name, egrp_count
		FROM estgrp2bad AS eb
		JOIN entities AS old ON old.entity_id = eb.entity_id
		JOIN estgrp2ppl AS ep USING (estgrp2ppl_id)
		JOIN entities AS new ON new.entity_id = ep.entity_id
		JOIN egrps ON egrps.egrp_id = ep.egrp_id
		WHERE eb.estgrps_id = ?
		ORDER BY old.entity_name
		EOQ, $estgrps_id);
	if (count($bad)) {
		echo("\ngroups with students of more than one department (merged):\n");
		foreach ($bad as $b) printf("  %-24s -> %-24s %4d\n",
			$b['old_name'], $b['new_name'], $b['egrp_count']);
	}

	$roosters = db_all_assoc(<<<EOQ
		SELECT rooster_id, year, week, estgrps_comment
		FROM roosters JOIN weeks USING (week_id)
		WHERE estgrps_id = ? ORDER BY year, week, rooster_id
		EOQ, $estgrps_id);
	echo("\nused by ".count($roosters)." schedule version(s)\n");
	foreach ($roosters as $r) if ($r['estgrps_comment'] != '')
		echo("  {$r['year']}-{$r['week']} (rooster_id={$r['rooster_id']}): ".
			html_entity_decode($r['estgrps_comment'])."\n");
}

// couple the best set to the newest complete schedule version of a week
function estgrps_couple_week($week_id) {
	couple_best_estgrps_to_week($week_id);
}

function estgrps_couple($week_id) {
	if ($week_id) {
		estgrps_couple_week($week_id);
		return;
	}
	$weeks = db_all_assoc(<<<EOQ
		SELECT DISTINCT week_id FROM weeks
		JOIN sisys USING (sisy_id)
		JOIN roosters USING (week_id)
		WHERE sisy_archived != 1 AND rooster_ok = 1
		ORDER BY year, week
		EOQ);
	foreach ($weeks as $w) estgrps_couple_week($w['week_id']);
}

function estgrps_make($week_id, $force) {
	$week = db_single_row('SELECT * FROM weeks WHERE week_id = ?', $week_id);
	if (!$week) fatal("week_id=$week_id does not exist");

	$pversion_id = db_single_field(
		'SELECT MAX(pversion_id) FROM pversions WHERE week_id = ? AND pversion_ok = 1', $week_id);
	if (!$pversion_id) fatal("week_id=$week_id has no participations");

	$type = db_single_field(<<<EOQ
		SELECT rooster_type FROM roosters WHERE week_id = ? AND rooster_ok = 1
		ORDER BY rooster_id DESC
		EOQ, $week_id);
	$complete = $week['ma'] && $week['di'] && $week['wo'] && $week['do'] && $week['vr'];
	if (!$force && (!$complete || $type != 'basis'))
		fatal("week_id=$week_id is ".($complete ? '' : 'not complete and ')."has a schedule of ".
			"type '$type', estimated groups are only made from complete weeks with ".
			"only a basisrooster; use --force to do it anyway");

	// an existing set from this participations version is replaced
	$old = db_single_field('SELECT estgrps_id FROM estgrps WHERE pversion_id = ?', $pversion_id);
	if ($old) {
		echo("removing old estgrps_id=$old\n");
		delete_estgrps($old);
	}

	mk_estgrp($pversion_id, $week['sisy_id']);
	$new = db_single_field('SELECT estgrps_id FROM estgrps WHERE pversion_id = ?', $pversion_id);
	echo("made estgrps_id=$new from week_id=$week_id (pversion_id=$pversion_id)\n");

	// the best set may have changed for every week
	estgrps_couple(NULL);
}

$readonly = ($command == 'list' || $command == 'show');

if (!$readonly) {
	lock_acquire_or_wait('appointments', 'estgrps.php '.$command, false);
	db_begin();
}

switch ($command) {
case 'list':
	estgrps_list();
	break;
case 'show':
	require_arg($arg, 'ESTGRPS_ID');
	estgrps_show($arg);
	break;
case 'make':
	require_arg($arg, 'WEEK_ID');
	estgrps_make($arg, $force);
	break;
case 'couple':
	estgrps_couple($arg);
	break;
case 'delete':
	require_arg($arg, 'ESTGRPS_ID');
	if (!db_single_field('SELECT estgrps_id FROM estgrps WHERE estgrps_id = ?', $arg))
		fatal("estgrps_id=$arg does not exist");
	$roosters = delete_estgrps($arg);
	echo("deleted estgrps_id=$arg, it was used by ".count($roosters)." schedule version(s)\n");
	estgrps_couple(NULL);
	break;
default:
	fatal("unknown command $command, usage: $usage");
}

if (!$readonly) {
	db_commit();
	lock_release('appointments');
}

?>
