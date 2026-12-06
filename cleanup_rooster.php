#!/usr/bin/php
<?
require_once('common.php');

if (count($argv) != 2) fatal("first argument should be rooster_id");

// release the lock if the process gets terminated
function shutdown_function() {
	lock_release('appointments');
}

register_shutdown_function('shutdown_function');


while (!lock_acquire('appointments', 'cleaning rooster')) {
	echo("lock busy, waiting...\n");
	sleep(3);
}

$rooster = db_single_row("SELECT * FROM roosters WHERE rooster_ok = 0 AND rooster_id = ?", $argv[1]);

if (!$rooster) fatal("rooster not found, first argument should be rooster_id of broken version");

$rooster_id = $rooster['rooster_id'];

print_r($rooster);

$week_id = $rooster['week_id'];

$rooster_info = db_single_row("SELECT COUNT(rooster_id) version, MAX(rooster_id) rooster_id FROM roosters WHERE week_id = ?", $week_id);

print_r($rooster_info);

$version = $rooster_info['version'];

if ($rooster_id != $rooster_info['rooster_id']) fatal("rooster_id does not match, this is impossible!");

echo("rooster_id=$rooster_id, week_id=$week_id, version=$version\n");

// clean all rows introduced in this week/version
// undelete all rows deleted in this week/version
// remove entry from roosters
db_exec("DELETE FROM log WHERE week_id = ? AND rooster_version_created = ?", $week_id, $version);
db_exec("UPDATE log SET rooster_version_deleted = 2147483647 WHERE week_id = ? AND rooster_version_deleted = ?", $week_id, $version);
db_exec("DELETE FROM roosters WHERE rooster_id = ?", $rooster_id);


// lock release automatically when the script finished

?>
