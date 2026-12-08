#!/usr/bin/php
<?php
// try an endpoint of the Partners API with the partner token (config
// PARTNER_TOKEN), to see if the partner may use it and what it gives
//
// usage: partner_test.php ENDPOINT [NAME VALUE ...]
//   e.g. partner_test.php groupindepartments      (every project of the partner)
//        partner_test.php groupindepartments schoolInSchoolYear 952
//        partner_test.php departmentsofbranches
//        partner_test.php groupindepartments fields id,name
//
// the partner API wants fields=... with every GET: for the endpoints that
// sync.php uses the fields it needs are added if they are not given
// shows the HTTP code, the number of records, the fields and the first two
// records; names and e-mail addresses are masked, so the output can be shared
require_once('common.php');
require_once('zportal.php');

if ($argc < 2 || $argc % 2) fatal('usage: partner_test.php ENDPOINT [NAME VALUE ...]');
$endpoint = $argv[1];
$args = array_slice($argv, 2);

$default_fields = array(
	'groupindepartments' => 'id,name,extendedName,isMainGroup,departmentOfBranch,schoolInSchoolYear',
	'departmentsofbranches' => 'id,code,branchOfSchool,schoolInSchoolYear',
	'branchesofschools' => 'id,schoolInSchoolYear,branch,name',
	'courses' => 'id,groupName,subjectCode,departmentCode,branchCode');
$has_fields = false;
for ($i = 0; $i < count($args); $i += 2) if ($args[$i] == 'fields') $has_fields = true;
if (!$has_fields && isset($default_fields[$endpoint])) {
	$args[] = 'fields';
	$args[] = $default_fields[$endpoint];
}

function mask_personal($data) {
	if (!is_array($data)) return $data;
	foreach ($data as $k => $v) {
		if (in_array($k, array('fullName', 'firstName', 'prefix', 'lastName', 'email', 'displayName'), true))
			$data[$k] = '***';
		else $data[$k] = mask_personal($v);
	}
	return $data;
}

// every request (but partners/~me) needs schoolInSchoolYear=...: if it is
// not given, try every roosterproject of the partner
$has_sisy = false;
for ($i = 0; $i < count($args); $i += 2) if ($args[$i] == 'schoolInSchoolYear') $has_sisy = true;
$runs = array($args);
if (!$has_sisy && $endpoint != 'partners/~me') {
	list($code, $json, $ret) = zportal_partner_request('partners/~me', array());
	if ($code != 200) fatal("partners/~me gave HTTP $code: $ret");
	$runs = array();
	foreach (dereference($json, 'response', 'data', 0, 'schoolInSchoolYears') as $sisy)
		$runs[] = array_merge($args, array('schoolInSchoolYear', $sisy['id']));
}

$failed = 0;
foreach ($runs as $args) {
	list($code, $json, $ret) = zportal_partner_request($endpoint, $args);
	echo("$endpoint".(count($args) ? ' ('.implode(' ', $args).')' : '').": HTTP $code\n");
	if ($code != 200) {
		echo(substr($ret, 0, 1000)."\n");
		if ($code == 401) echo('the token is not accepted: '.partner_token_hint()."\n");
		$failed++;
		continue;
	}
	$data = dereference($json, 'response', 'data');
	echo(count($data)." records\n");
	if (!count($data)) continue;
	$fields = array();
	foreach ($data as $r) if (is_array($r)) $fields += array_flip(array_keys($r));
	echo('fields: '.implode(', ', array_keys($fields))."\n");
	echo(json_encode(mask_personal(array_slice($data, 0, 2)), JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)."\n");
}
exit($failed ? 1 : 0);
?>
