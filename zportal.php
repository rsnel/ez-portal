<?php

function fatal_curl() {
	global $ch;
	$errno = curl_errno($ch);
        fatal('cURL error '.$errno.': '.curl_strerror($errno).':'.curl_error($ch));
}

if (!$ch = curl_init()) fatal('error initializing cURL');

if (!curl_setopt($ch, CURLOPT_RETURNTRANSFER, true))
	fatal_curl();

// never hang forever on the portal
if (!curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 30)) fatal_curl();
if (!curl_setopt($ch, CURLOPT_TIMEOUT, 300)) fatal_curl();

function zportal_set_access_token($access_token) {
	global $ch;
	if (!curl_setopt($ch, CURLOPT_USERPWD, 'Bearer:'.$access_token))
		fatal_curl();
}

function zportal_vquery_string($args) {
	$length = count($args);

	if (!$length) return '';
	else if ($length%2) fatal('get_query_string needs complete name=value pairs');

	$query = array();
	$mode = 0;

	foreach ($args as $arg) {
                if ($mode == 0) {
                        $key = urlencode($arg);
                } else if ($mode == 1) {
			if (is_array($arg)) $query[] = $key.'='.urlencode(implode(',', $arg));
			else $query[] = $key.'='.urlencode($arg);
                } else fatal('impossible value for $mode');
                $mode = 1 - $mode;
        }

	return implode('&', $query);
}

function zportal_query_string() {
	return zportal_vquery_string(func_get_args());
}

function zportal_url($command, $query_string = '') {
	$common_url = '.zportal.nl/api/v3/';

	if ($query_string != '') $command .= '?';

	return 'https://'.$_SERVER['EZ_PORTAL_INSTITUTION'].$common_url.$command.$query_string;
}

// do a request, return the HTTP code and the body
function zportal_request($url) {
	global $ch;

	if (!curl_setopt($ch, CURLOPT_URL, $url)) fatal_curl();

	if (($ret = curl_exec($ch)) === false) fatal_curl();

	if (!($httpcode = curl_getinfo($ch, CURLINFO_HTTP_CODE))) fatal_curl();

	return array($httpcode, $ret);
}

function zportal_json($url) {
	list($httpcode, $ret) = zportal_request($url);

	if ($httpcode != 200) fatal("got HTTP code $httpcode from portal: $ret, URL: $url");

	if (($json = json_decode($ret, true)) === NULL) fatal("unable to decode JSON data");

	file_put_contents(config('DATADIR').'cache_'.hash('sha256', $url).'.json', $ret);

	return $json;
}

function zportal_json_cached($url) {
	$filename = config('DATADIR').'cache_'.hash('sha256', $url).'.json';
	if (is_readable($filename) && ($ret = file_get_contents($filename)) !== FALSE) {
		if (($json = json_decode($ret, true)) == NULL) fatal("unable to decode JSON data");
		return $json;
	}

	// return empty response if no cache hit to trigger
	return array ( 'response' => array ( 'data' => array () ) );
}

function zportal_vPOST_json($command, $args) {
	global $ch;

	$query_string = zportal_vquery_string($args);

	$url = zportal_url($command);

	if (!curl_setopt($ch, CURLOPT_POST, true)) fatal_curl();

	if (!curl_setopt($ch, CURLOPT_POSTFIELDS, $query_string))
        	fatal_curl();

	return zportal_json($url);
}

function zportal_vGET_json($command, $args) {
	global $ch;

	$query_string = zportal_vquery_string($args);

	$url = zportal_url($command, $query_string);

	if (!curl_setopt($ch, CURLOPT_HTTPGET, true)) fatal_curl();

	return zportal_json($url);
}

function zportal_vGET_json_cached($command, $args) {
	global $ch;

	$query_string = zportal_vquery_string($args);

	$url = zportal_url($command, $query_string);

	if (!curl_setopt($ch, CURLOPT_HTTPGET, true)) fatal_curl();

	return zportal_json_cached($url);
}

function zportal_vGET_data($command, $args) {
	global $ch;

	$json = zportal_vGET_json($command, $args);

	return dereference($json, 'response', 'data');
}

function zportal_vGET_data_cached($command, $args) {
	global $ch;

	$json = zportal_vGET_json_cached($command, $args);

	return dereference($json, 'response', 'data');
}

function zportal_vGET_row($command, $args) {
	return dereference(zportal_vGET_data($command, $args), 0);
}

function zportal_GET_data($command) {
	global $ch;

	/* get args after $command */
	$args = func_get_args();
        array_shift($args);

	return zportal_vGET_data($command, $args);
}

function zportal_GET_data_cached($command) {
	global $ch;

	/* get args after $command */
	$args = func_get_args();
        array_shift($args);

	return zportal_vGET_data_cached($command, $args);
}

function zportal_GET_row($command) {
	global $ch;

	/* get args after $command */
	$args = func_get_args();
        array_shift($args);

	return zportal_vGET_row($command, $args);
}

function zportal_GET_json($command) {
	global $ch;

	/* get args after $command */
	$args = func_get_args();
        array_shift($args);

	return zportal_vGET_json($command, $args);
}

function zportal_POST_json($command) {
	global $ch;

	/* get args after $command */
	$args = func_get_args();
        array_shift($args);

	return zportal_vPOST_json($command, $args);
}


// the partner token from config PARTNER_TOKEN, without spaces, newlines and
// quotes around it (they are easily copied along with it)
function partner_token() {
	$token = trim(config('PARTNER_TOKEN'), " \t\n\r\0\x0B\"'");
	if ($token == '') fatal('no partner token, set it with ./setconfig.php PARTNER_TOKEN ...');
	return $token;
}

// a short description of the partner token for messages (not the token itself)
function partner_token_hint() {
	$token = partner_token();
	return 'the token in PARTNER_TOKEN starts with '.substr($token, 0, 4).'... and is '.
		strlen($token).' characters long';
}

// requests with the partner token (config PARTNER_TOKEN, see courses.php):
// the new API path /api/ (without v3), the token in an Authorization header,
// a separate cURL handle, so the employee token of the sync is not touched;
// returns array(HTTP code, decoded json or NULL, raw body)
function zportal_partner_request($command, $args) {
	static $pch = NULL;
	$token = partner_token();
	if ($pch === NULL) {
		if (!($pch = curl_init())) fatal('error initializing cURL');
		curl_setopt($pch, CURLOPT_RETURNTRANSFER, true);
		curl_setopt($pch, CURLOPT_CONNECTTIMEOUT, 30);
		curl_setopt($pch, CURLOPT_TIMEOUT, 300);
	}
	curl_setopt($pch, CURLOPT_HTTPHEADER, array('Authorization: Bearer '.$token));
	$query = zportal_vquery_string($args);
	$url = 'https://'.$_SERVER['EZ_PORTAL_INSTITUTION'].'.zportal.nl/api/'.$command.
		($query != '' ? '?'.$query : '');
	curl_setopt($pch, CURLOPT_URL, $url);
	if (($ret = curl_exec($pch)) === false) fatal('cURL error: '.curl_error($pch));
	$httpcode = curl_getinfo($pch, CURLINFO_HTTP_CODE);
	return array($httpcode, json_decode($ret, true), $ret);
}

// the data of a partner request, fatal on an HTTP error
function zportal_partner_GET_data($command, $args) {
	list($httpcode, $json, $ret) = zportal_partner_request($command, $args);
	if ($httpcode != 200) fatal("got HTTP code $httpcode from portal: $ret, endpoint: $command");
	if ($json === NULL) fatal('unable to decode JSON data');
	return dereference($json, 'response', 'data');
}

?>
