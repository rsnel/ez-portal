<?php

// compute which log rows belong together, $list contains the valid log rows
// of a week with keys id, zid (appointment_instance_zid) and state,
// returns an array log_id => paired log_id, every log_id appears at most once
// as a key
// - two rows with the same instance are paired with each other
// - with more rows in an instance, the rows that replace (not invalid) are each
//   paired with the first invalid (replaced) row, and every invalid row is paired
//   with the first replacing row
// - an instance with only one row, or with only invalid or only valid rows (if
//   there are more than two) has no pairs
function compute_pairs($list) {
	$instances = array();
	foreach ($list as $row) $instances[$row['zid']][] = $row;

	$pairs = array();
	foreach ($instances as $rows) {
		if (count($rows) < 2) continue;
		if (count($rows) == 2) {
			$pairs[$rows[0]['id']] = $rows[1]['id'];
			$pairs[$rows[1]['id']] = $rows[0]['id'];
			continue;
		}
		$replaced = array();
		$replacing = array();
		foreach ($rows as $row) {
			if ($row['state'] == 'invalid') $replaced[] = $row['id'];
			else $replacing[] = $row['id'];
		}
		if (!count($replaced) || !count($replacing)) continue;
		foreach ($replaced as $id) $pairs[$id] = $replacing[0];
		foreach ($replacing as $id) $pairs[$id] = $replaced[0];
	}

	return $pairs;
}

?>
