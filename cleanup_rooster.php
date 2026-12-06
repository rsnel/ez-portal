#!/usr/bin/php
<?php
require_once('common.php');

// update.php cleans up unfinished versions by itself, this script is only
// needed to do it by hand
if (count($argv) != 2) fatal("first argument should be rooster_id of the unfinished last version");

while (!lock_acquire('appointments', 'cleaning up rooster_id='.$argv[1])) {
	echo("lock busy, waiting...\n");
	sleep(3);
}

db_begin();
cleanup_rooster_version((int)$argv[1]);
db_commit();

lock_release('appointments');

?>
