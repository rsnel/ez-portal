<?php
// router for the php built-in webserver with the stub database, for the
// browser tests (tests/pages_test.py):
//   php -d disable_functions=mysqli_query,mysqli_real_escape_string \
//       -S 127.0.0.1:8765 -t . tests/stub/router.php      (from the repo)
// the date is wednesday 9 december 2026 10:00 (or the environment NOW)
$repo = realpath(dirname(__FILE__).'/../..');
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if ($path == '/' || $path == '') $path = '/index.php';
$file = realpath($repo.$path);
if ($file === false || strpos($file, $repo) !== 0) return false;
if (substr($file, -4) != '.php') return false;	// static files
// the stub db.php before the real one
set_include_path(dirname(__FILE__).PATH_SEPARATOR.get_include_path());
date_default_timezone_set('Europe/Amsterdam');
$_SERVER['EZ_PORTAL_INSTITUTION'] = 'pagetest';
$_SERVER['REQUEST_TIME'] = getenv('NOW') ? (int)getenv('NOW') : mktime(10, 0, 0, 12, 9, 2026);
$_SERVER['PHP_SELF'] = $path;
chdir($repo);
require(dirname(__FILE__).'/fixture.php');
require($file);
