#!/usr/bin/php
<?php
// run with: php tests/test_pairs.php
require_once(dirname(__FILE__).'/../pairs.php');

$failures = 0;

function check($name, $list, $expected) {
	global $failures;
	$rows = array();
	foreach ($list as $r) $rows[] = array('id' => $r[0], 'zid' => $r[1], 'state' => $r[2]);
	$got = compute_pairs($rows);
	ksort($got); ksort($expected);
	if ($got === $expected) echo("ok   $name\n");
	else {
		$failures++;
		echo("FAIL $name\n  expected ".json_encode($expected)."\n  got      ".json_encode($got)."\n");
	}
}

check('single rows have no pairs',
	array(array(1, 100, 'normal'), array(2, 101, 'cancelled')), array());

check('moved lesson: invalid + replacement',
	array(array(1, 100, 'invalid'), array(2, 100, 'normal')), array(1 => 2, 2 => 1));

check('two instances',
	array(array(1, 100, 'invalid'), array(2, 100, 'normal'),
		array(3, 101, 'invalid'), array(4, 101, 'normal')),
	array(1 => 2, 2 => 1, 3 => 4, 4 => 3));

check('split lesson: invalid + two replacements, each id paired once',
	array(array(1, 100, 'invalid'), array(2, 100, 'normal'), array(3, 100, 'normal')),
	array(1 => 2, 2 => 1, 3 => 1));

check('replacement first in log order',
	array(array(5, 100, 'normal'), array(6, 100, 'invalid'), array(7, 100, 'invalid')),
	array(5 => 6, 6 => 5, 7 => 5));

check('three valid rows in one instance: no pairs',
	array(array(1, 100, 'normal'), array(2, 100, 'normal'), array(3, 100, 'new')), array());

check('unsorted input is grouped by instance',
	array(array(1, 100, 'invalid'), array(2, 200, 'normal'), array(3, 100, 'normal')),
	array(1 => 3, 3 => 1));

check('empty', array(), array());

exit($failures ? 1 : 0);
?>
