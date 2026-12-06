#!/usr/bin/php
<?php

require_once('common.php');
require_once('zportal.php');

// sync.php must not run at the same time (they both create entities, groups, ...)
// --nowait: stop if another sync or update is running (for cron)
$options = cli_options(array('--nowait'), 'update.php [--nowait]');

lock_acquire_or_wait('appointments', 'updating metadata', isset($options['--nowait']));

// set the token of someone that canViewProjectSchedules and canViewProjectNames
set_employee_token();

//update_portal_version();
echo("using portal version ".
	db_single_field("SELECT config_value FROM config WHERE config_key = 'PORTAL'")."\n");

echo("updating schoolsInSchoolYear\n");
update_sisys();
echo("updating branchesOfSchools\n");
update_boss();
echo("updating holidays\n");
update_holidays();
echo("updating users\n");
update_users();
echo("updating categories\n");
update_categories();
echo("updating groups\n");
update_groups();
//recapitalize_lesgroepen();
echo("updating rooms\n");
update_rooms();
echo("updating weeks\n");
update_weeks();
check_doubles();
// the empty group is used by the viewer
db_get_id('egrp_id', 'egrps', 'egrp', '');
lock_release('appointments');
?>
