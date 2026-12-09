<?php
// a stub of db.php for the page tests (tests/pages_test.php): every query is
// answered by stub_db($kind, $query, $args) from tests/stub/fixture.php; it
// is found instead of the real db.php because the pages are run with this
// directory as the current directory (include_path '.')

$GLOBALS['db'] = NULL;
// common.php sets the timezone of MariaDB directly (php is run with
// disable_functions for these)
function mysqli_query($db, $q) { return true; }
function mysqli_real_escape_string($db, $s) { return addslashes($s); }

function stub_args($args) { return array_values($args); }
function db_query($query) { $a = func_get_args(); array_shift($a); return stub_db('query', $query, $a); }
function db_vquery($query, $args) { return stub_db('query', $query, $args); }
function db_build_assoc($res) { return array_values($res); }
function db_build_assoc_rekey($res) {
	$out = array();
	foreach ($res as $row) {
		$key = array_shift($row);
		$out[$key] = count($row) == 1 ? array_shift($row) : $row;
	}
	return $out;
}
function db_all_assoc($query) { $a = func_get_args(); array_shift($a); return stub_db('all', $query, $a); }
function db_vall_assoc($query, $args) { return stub_db('all', $query, $args); }
function db_all_assoc_rekey($query) { $a = func_get_args(); array_shift($a); return db_build_assoc_rekey(stub_db('all', $query, $a)); }
function db_vall_assoc_rekey($query, $args) { return db_build_assoc_rekey(stub_db('all', $query, $args)); }
function db_single_row($query) {
	$a = func_get_args(); array_shift($a);
	$r = stub_db('row', $query, $a);
	return $r === NULL ? NULL : $r;
}
function db_vsingle_row($query, $args) { return stub_db('row', $query, $args); }
function db_single_field($query) {
	$a = func_get_args(); array_shift($a);
	return stub_db('field', $query, $a);
}
function db_vsingle_field($query, $args) { return stub_db('field', $query, $args); }
function db_exec($query) { $a = func_get_args(); array_shift($a); stub_db('exec', $query, $a); return 0; }
function db_vexec($query, $args) { stub_db('exec', $query, $args); return 0; }
function db_begin() {}
function db_commit() {}
function db_rollback() {}
function db_last_insert_id() { return 1; }
?>
