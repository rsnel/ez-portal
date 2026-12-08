#!/usr/bin/php
<?php
// show or change the configuration in the database (table config)
// usage:
//   setconfig.php                              show all settings (global and per project)
//   setconfig.php KEY                          show one key
//   setconfig.php KEY VALUE                    set a key globally
//   setconfig.php --project SISY_ID KEY VALUE  set a key for one roosterproject
//   setconfig.php --project SISY_ID KEY --remove
//                                              remove the setting of a project (the
//                                              global one is used again)
// a key is set also when it is not in the table yet; keys from
// config_<institution>.php override the database, that is shown too
// (the sisy_ids of the roosterprojecten are on the info page browse.php)
require_once('common.php');

$usage = 'setconfig.php [--project SISY_ID] [KEY [VALUE | --remove]]';

// make sure that all defaults are in the table
config('DATADIR');

$args = array_slice($argv, 1);
$sisy_id = NULL;
if (count($args) >= 2 && $args[0] == '--project') {
	$sisy_id = (int)$args[1];
	$args = array_slice($args, 2);
	if (!config_has_projects()) fatal('settings per project need '.
		'sql/migrations/2026-12-06-config-per-project.sql');
	if (!db_single_field('SELECT sisy_id FROM sisys WHERE sisy_id = ?', $sisy_id))
		fatal("roosterproject sisy_id=$sisy_id does not exist");
}

$where_project = $sisy_id ? 'sisy_id = ?' : (config_has_projects() ? 'sisy_id IS NULL' : 'TRUE');
function project_args($sisy_id, $args) {
	if ($sisy_id) $args[] = $sisy_id;
	return $args;
}

if (count($args) == 2) {
	list($key, $value) = $args;
	if (!array_key_exists($key, $config_defaults))
		fatal("unknown config key $key, known keys: ".implode(', ', array_keys($config_defaults)));
	$exists = db_vsingle_field("SELECT COUNT(*) FROM config WHERE config_key = ? AND $where_project",
		project_args($sisy_id, array($key)));
	if ($value == '--remove') {
		if (!$sisy_id) fatal('only the setting of a project can be removed');
		db_exec('DELETE FROM config WHERE config_key = ? AND sisy_id = ?', $key, $sisy_id);
		echo("$key removed for project $sisy_id, the global value is used\n");
		exit(0);
	}
	if ($exists) db_vexec("UPDATE config SET config_value = ? WHERE config_key = ? AND $where_project",
		project_args($sisy_id, array($value, $key)));
	else if ($sisy_id) db_exec('INSERT INTO config ( sisy_id, config_key, config_value ) VALUES ( ?, ?, ? )',
		$sisy_id, $key, $value);
	else db_exec('INSERT INTO config ( config_key, config_value ) VALUES ( ?, ? )', $key, $value);
	echo("$key = '$value'".($sisy_id ? " for project $sisy_id" : '')."\n");
	if (isset($config[$key])) echo("warning: $key is also set in the config file, ".
		"that value ('{$config[$key]}') is used\n");
	exit(0);
}

if (count($args) > 2) fatal("usage: $usage");

$rows = db_all_assoc('SELECT '.(config_has_projects() ? 'sisy_id' : 'NULL sisy_id').
	', config_key, config_value FROM config ORDER BY config_key, sisy_id');
$found = false;
foreach ($rows as $r) {
	if (count($args) == 1 && $r['config_key'] != $args[0]) continue;
	if ($sisy_id && $r['sisy_id'] != $sisy_id && $r['sisy_id'] !== NULL) continue;
	$found = true;
	// secrets are not shown
	if (strpos($r['config_key'], 'TOKEN') !== false && $r['config_value'] != '')
		$r['config_value'] = substr($r['config_value'], 0, 4).'...';
	echo($r['config_key'].($r['sisy_id'] ? " (project {$r['sisy_id']})" : '').
		" = '{$r['config_value']}'".(isset($config[$r['config_key']]) ?
		" (overridden by the config file: '{$config[$r['config_key']]}')" : '')."\n");
}
if (count($args) == 1 && !$found) fatal("config key {$args[0]} not found");

?>
