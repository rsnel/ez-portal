#!/usr/bin/php
<?php
// show or change the configuration in the database (table config)
// usage:
//   setconfig.php                 show all keys with their values
//   setconfig.php KEY             show one key
//   setconfig.php KEY VALUE       set a key (also if it is not in the table yet)
// keys from config_<institution>.php override the database, that is shown too
require_once('common.php');

// make sure that all defaults are in the table
config('DATADIR');

$args = array_slice($argv, 1);

if (count($args) == 2) {
	list($key, $value) = $args;
	if (!array_key_exists($key, $config_defaults) &&
			!db_single_field('SELECT COUNT(*) FROM config WHERE config_key = ?', $key))
		fatal("unknown config key $key, known keys: ".implode(', ', array_keys($config_defaults)));
	if (db_single_field('SELECT COUNT(*) FROM config WHERE config_key = ?', $key))
		db_exec('UPDATE config SET config_value = ? WHERE config_key = ?', $value, $key);
	else db_exec('INSERT INTO config ( config_key, config_value ) VALUES ( ?, ? )', $key, $value);
	echo("$key = '$value'\n");
	if (isset($config[$key])) echo("warning: $key is also set in the config file, ".
		"that value ('{$config[$key]}') is used\n");
	exit(0);
}

if (count($args) > 2) fatal('usage: setconfig.php [KEY [VALUE]]');

$rows = db_all_assoc_rekey('SELECT config_key, config_value FROM config ORDER BY config_key');
foreach ($rows as $key => $value) {
	if (count($args) == 1 && $key != $args[0]) continue;
	echo("$key = '$value'".(isset($config[$key]) ? " (overridden by the config file: '{$config[$key]}')" : '')."\n");
}
if (count($args) == 1 && !array_key_exists($args[0], $rows)) fatal("config key {$args[0]} not found");

?>
