#!/usr/bin/php
<?php
// try an endpoint of the Partners API with the partner token (config
// PARTNER_TOKEN), to see if the partner may use it and what it gives
//
// usage: partner_test.php ENDPOINT [NAME VALUE ...]
//   e.g. partner_test.php groupindepartments
//        partner_test.php groupindepartments schoolInSchoolYear 952
//        partner_test.php departmentsofbranches
//
// shows the HTTP code, the number of records, the fields and the first two
// records; names and e-mail addresses are masked, so the output can be shared
require_once('common.php');
require_once('zportal.php');

if ($argc < 2 || $argc % 2) fatal('usage: partner_test.php ENDPOINT [NAME VALUE ...]');
$endpoint = $argv[1];
$args = array_slice($argv, 2);

function mask_personal($data) {
	if (!is_array($data)) return $data;
	foreach ($data as $k => $v) {
		if (in_array($k, array('fullName', 'firstName', 'prefix', 'lastName', 'email', 'displayName'), true))
			$data[$k] = '***';
		else $data[$k] = mask_personal($v);
	}
	return $data;
}

list($code, $json, $ret) = zportal_partner_request($endpoint, $args);
echo("$endpoint".(count($args) ? ' ('.implode(' ', $args).')' : '').": HTTP $code\n");
if ($code != 200) {
	echo(substr($ret, 0, 1000)."\n");
	if ($code == 401) echo('the token is not accepted: '.partner_token_hint()."\n");
	if ($code == 403) echo("the partner has no rights for this endpoint (or this project)\n");
	exit(1);
}
$data = dereference($json, 'response', 'data');
echo(count($data)." records\n");
if (!count($data)) exit(0);
$fields = array();
foreach ($data as $r) if (is_array($r)) $fields += array_flip(array_keys($r));
echo('fields: '.implode(', ', array_keys($fields))."\n");
echo(json_encode(mask_personal(array_slice($data, 0, 2)), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n");
?>
