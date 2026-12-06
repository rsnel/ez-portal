#!/usr/bin/php
<?php
require_once('common.php');
require_once('zportal.php');

// --all-weeks: also the weeks before the current week (to catch up once),
//              otherwise only the current week and the weeks after it
// --nowait:    stop if another sync or update is running (for cron)
$options = cli_options(array('--all-weeks', '--nowait'), 'sync.php [--all-weeks] [--nowait]');

lock_acquire_or_wait('appointments', 'updating appointments', isset($options['--nowait']));

set_employee_token();

$weeks = get_weeks_to_update(isset($options['--all-weeks']));

echo('updating appointments in '.count($weeks)." weeks\n");

// every week is updated in its own transaction, if something goes wrong
// in a week, that week is rolled back and we continue with the next one
$fatal_throws = true;
$failed = array();

foreach ($weeks as $week) {
	try {
		db_begin();
		update_appointments_in_week($week);
		db_commit();
	} catch (Throwable $e) {
		db_rollback();
		$failed[] = $week['week_id'];
		echo("ERROR in week {$week['year']}-{$week['week']} (week_id={$week['week_id']}): ".
			$e->getMessage()."\n");
		if (!($e instanceof FatalError)) echo($e->getTraceAsString()."\n");
	}
}

$fatal_throws = false;

lock_release('appointments');

if (count($failed)) fatal('update failed in week_id(s) '.implode(',', $failed));

?>
