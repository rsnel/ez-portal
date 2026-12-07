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

// not every employee may see the schedules of the whole school: the portal
// answers 403 ('U heeft niet voldoende rechten om te zoeken op ... start');
// then the week is tried again with the token of another employee; if that
// works, the refused token is marked access_limited, so that it is not used
// anymore; if all tokens are refused, nothing is marked (then it is not the
// token) and the week fails
foreach ($weeks as $week) {
	$refused = array();	// access_id => name, refused in this week
	while (true) {
		try {
			db_begin();
			update_appointments_in_week($week);
			db_commit();
			foreach ($refused as $id => $name) {
				echo("token of $name (access_id=$id) has insufficient rights, ".
					"marking it access_limited\n");
				db_exec('UPDATE access SET access_limited = 1 WHERE access_id = ?', $id);
			}
			break;
		} catch (Throwable $e) {
			db_rollback();
			if ($e instanceof FatalError && strpos($e->getMessage(), 'HTTP code 403') !== false &&
					count($refused) < 5) {
				$refused[$current_access_id] = $current_access_name;
				echo("week {$week['year']}-{$week['week']}: token of $current_access_name ".
					"(access_id=$current_access_id) refused (403), trying another token\n");
				try {
					set_employee_token(array_keys($refused));
					continue;
				} catch (Throwable $e2) {
					echo("no other token available\n");
				}
			}
			$failed[] = $week['week_id'];
			echo("ERROR in week {$week['year']}-{$week['week']} (week_id={$week['week_id']}): ".
				$e->getMessage()."\n");
			if (!($e instanceof FatalError)) echo($e->getTraceAsString()."\n");
			break;
		}
	}
}

// weeks that were synced before estimated groups existed (they are made
// from a complete week with only a basisrooster, maybe a later one)
foreach (weeks_without_estgrps() as $w) {
	try {
		db_begin();
		couple_best_estgrps_to_week($w['week_id']);
		db_commit();
	} catch (Throwable $e) {
		db_rollback();
		echo("warning: coupling estimated groups failed in week_id={$w['week_id']}: ".
			$e->getMessage()."\n");
	}
}

// the time axis of every roosterproject that was synced (with its own settings)
$synced_sisys = array();
foreach ($weeks as $week) $synced_sisys[$week['sisy_id']] = true;
foreach (array_keys($synced_sisys) as $sisy_id) {
	try {
		config_project($sisy_id);
		project_time_axis($sisy_id, true);
	} catch (Throwable $e) {
		echo("warning: computing the time axis of sisy_id=$sisy_id failed: ".$e->getMessage()."\n");
	}
}
config_project(NULL);

$fatal_throws = false;

lock_release('appointments');

if (count($failed)) fatal('update failed in week_id(s) '.implode(',', $failed));

?>
