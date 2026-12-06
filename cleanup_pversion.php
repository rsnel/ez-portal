#!/usr/bin/php
<?
require_once('common.php');

if (count($argv) != 2) fatal("first argument should be pversion_id");

// release the lock if the process gets terminated
function shutdown_function() {
	lock_release('appointments');
}

register_shutdown_function('shutdown_function');


while (!lock_acquire('appointments', 'cleaning pversions')) {
	echo("lock busy, waiting...\n");
	sleep(3);
}

$pversion = db_single_row("SELECT * FROM pversions WHERE pversion_ok = 0 AND pversion_id = ?", $argv[1]);

if (!$pversion) fatal("pversion not found, first argument should be pversion_id of broken pversion");

$pversion_id = $pversion['pversion_id'];

print_r($pversion);

$week_id = $pversion['week_id'];

$pversion_info = db_single_row("SELECT COUNT(pversion_id) version, MAX(pversion_id) pversion_id FROM pversions WHERE week_id = ?", $week_id);

print_r($pversion_info);

$version = $pversion_info['version'];

if ($pversion_id != $pversion_info['pversion_id']) fatal("pversion_id does not match, this is impossible!");

echo("pversion_id=$pversion_id, week_id=$week_id, version=$version\n");

// clean all rows introduced in this week/version
// undelete all rows deleted in this week/version
// remove entry from pversions
db_exec("DELETE FROM participations WHERE week_id = ? AND participations_version_created = ?", $week_id, $version);
db_exec("UPDATE participations SET participations_version_deleted = 2147483647 WHERE week_id = ? AND participations_version_deleted = ?", $week_id, $version);
db_exec("DELETE FROM pversions WHERE pversion_id = ?", $pversion_id);


// lock release automatically when the script finished

?>
