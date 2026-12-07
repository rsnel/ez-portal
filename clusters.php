<?php
// clusterlijnen: lesgroepen of a department that are scheduled at the same
// times (a student takes one subject per line), inferred from the schedule;
// Zermelo does not give them in the API

// the base slots of a lesgroep: the slots (keys like 'day|period|start')
// that occur in at least half of the weeks in which the lesgroep has lessons;
// $counts: slot => number of weeks with a lesson in that slot, $weeks: the
// number of weeks with lessons
function cluster_base_slots($counts, $weeks) {
	$base = array();
	foreach ($counts as $slot => $n) if ($weeks > 0 && 2*$n >= $weeks) $base[] = $slot;
	sort($base);
	return $base;
}

// group lesgroepen into clusterlijnen
// $groups: name => list of base slots
// $students: name => list of student ids (may be empty if unknown)
// a lesgroep goes on the line whose slots it shares most (at least 60% of its
// own slots), unless it shares more than 10% of its students (or of those of
// the other group, whichever is smaller) with a group already on that line;
// larger groups (more slots) first, they define the slots of a line
// returns a list of lines: array('slots' => slots of the line, 'groups' =>
// name => array('slots' => its slots, 'outside' => its slots not on the line))
function cluster_lines($groups, $students = array()) {
	$names = array_keys($groups);
	usort($names, function ($a, $b) use ($groups) {
		return count($groups[$b]) <=> count($groups[$a]) ?: strnatcasecmp($a, $b);
	});

	$lines = array();
	foreach ($names as $name) {
		$slots = $groups[$name];
		if (!count($slots)) continue;
		$best = NULL;
		$best_ratio = 0;
		foreach ($lines as $i => $line) {
			$ratio = count(array_intersect($slots, $line['slots']))/count($slots);
			if ($ratio < 0.6 || $ratio <= $best_ratio) continue;
			if (cluster_conflict($name, array_keys($line['groups']), $students)) continue;
			$best = $i;
			$best_ratio = $ratio;
		}
		if ($best === NULL) {
			$lines[] = array('slots' => $slots, 'groups' => array());
			$best = count($lines) - 1;
		}
		$lines[$best]['groups'][$name] = array('slots' => $slots,
			'outside' => array_values(array_diff($slots, $lines[$best]['slots'])));
	}

	// lines in the order of their first slot, groups by name
	usort($lines, function ($a, $b) { return strnatcmp($a['slots'][0], $b['slots'][0]); });
	foreach ($lines as &$line) uksort($line['groups'], 'strnatcasecmp');
	return $lines;
}

// do these groups share too many students to be on one line?
function cluster_conflict($name, $others, $students) {
	if (!isset($students[$name]) || !count($students[$name])) return false;
	foreach ($others as $other) {
		if (!isset($students[$other]) || !count($students[$other])) continue;
		$common = count(array_intersect($students[$name], $students[$other]));
		$smaller = min(count($students[$name]), count($students[$other]));
		if ($common > 0.1*$smaller) return true;
	}
	return false;
}

?>
