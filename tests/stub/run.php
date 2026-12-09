<?php
// run a page of ez-portal with the stub database: php run.php PAGE 'JSON of $_GET'
// (run by tests/pages_test.php from this directory, see there)
date_default_timezone_set('Europe/Amsterdam');
$repo = realpath(dirname(__FILE__).'/../..');
$page = $argv[1];
$_GET = isset($argv[2]) ? json_decode($argv[2], true) : array();
$_COOKIE = array('access_token' => getenv('TOKEN') !== false ? getenv('TOKEN') : 'tok-snel');
$_SERVER['EZ_PORTAL_INSTITUTION'] = 'pagetest';
// wednesday 9 december 2026, 10:00
$_SERVER['REQUEST_TIME'] = getenv('NOW') ? (int)getenv('NOW') : mktime(10, 0, 0, 12, 9, 2026);
$_SERVER['HTTP_HOST'] = 'example.org';
$_SERVER['PHP_SELF'] = '/ovc/'.$page;
require(dirname(__FILE__).'/fixture.php');
require("$repo/$page");
