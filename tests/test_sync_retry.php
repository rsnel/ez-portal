#!/usr/bin/php
<?php
// run with: php tests/test_sync_retry.php
// the week loop of sync.php with stubs: tokens that get 403 are replaced by
// another token, and marked access_limited only if another token works
class FatalError extends Exception {}
$src = file_get_contents(dirname(__FILE__).'/../sync.php');
$a = strpos($src, "foreach (\$weeks as \$week) {\n\t\$refused");
$b = strpos($src, "// weeks that were synced before estimated groups");
$loop = substr($src, $a, $b - $a);

function db_begin() {}
function db_commit() {}
function db_rollback() {}
function db_exec($q, $id) { global $limited; $limited[] = $id; }
$tokens = array();	// access_id => true if it may see the whole school
function set_employee_token($exclude = array()) {
	global $tokens, $current_access_id, $current_access_name;
	foreach ($tokens as $id => $ok) if (!in_array($id, $exclude)) {
		$current_access_id = $id; $current_access_name = "user$id"; return $id;
	}
	throw new FatalError('no user available');
}
function update_appointments_in_week($week) {
	global $tokens, $current_access_id;
	if (!$tokens[$current_access_id]) throw new FatalError('got HTTP code 403 from portal: ...');
}

$failures = 0;
function run($t, $first, $what, $exp_failed, $exp_limited) {
	global $tokens, $current_access_id, $current_access_name, $limited, $failures, $loop;
	$tokens = $t; $limited = array(); $failed = array();
	$current_access_id = $first; $current_access_name = "user$first";
	$weeks = array(array('year' => 2026, 'week' => 50, 'week_id' => 1), array('year' => 2026, 'week' => 51, 'week_id' => 2));
	ob_start(); eval($loop); ob_end_clean();
	$ok = ($failed === $exp_failed && $limited === $exp_limited);
	if (!$ok) $failures++;
	echo(($ok ? 'ok   ' : 'FAIL ')."$what: failed weeks ".json_encode($failed).", marked limited ".json_encode($limited)."\n");
}
run(array(10 => false, 11 => true), 10, 'limited token first, then a good one', array(), array(10));
run(array(10 => true, 11 => true), 10, 'good token', array(), array());
run(array(10 => false, 11 => false), 10, 'all tokens refused: nothing marked', array(1, 2), array());
run(array(10 => false, 11 => false, 12 => true), 10, 'two limited tokens before a good one', array(), array(10, 11));
exit($failures ? 1 : 0);
?>
