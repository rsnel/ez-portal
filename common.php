<?php

function canViewProjectSchedules($access_info, $week) {
	if ($access_info['isStudent'] && $week['studentCanViewProjectSchedules']) return 1;
	else if ($access_info['isEmployee'] && $week['employeeCanViewProjectSchedules']) return 1;
	else return 0;
}

function canViewOwnSchedule($access_info, $week) {
	if ($access_info['isStudent'] && $week['studentCanViewOwnSchedule']) return 1;
	else if ($access_info['isEmployee'] && $week['employeeCanViewOwnSchedule']) return 1;
	else return 0;
}

function canViewProjectNames($access_info, $week) {
	if ($access_info['isStudent'] && $week['studentCanViewProjectNames']) return 1;
	else if ($access_info['isEmployee']) return 1;
}

$config_defaults = array(
	'PORTAL' => '?',
	'STRIP_CATEGORIE_OF_STAMKLAS' => 'true',
	'DOCFILTER' => 'TRUE',
	'MAX_LESUUR' => '9',
	'NAMES_BUG' => 'none',
	'TIMEZONE' => 'Europe/Amsterdam',
	'CAPITALIZE' => 'none',
	'RESPECT_HOLIDAYS' => 'true',
	'TEACHERS_UPPERCASE' => 'false',
	'GROUPS_UPPERCASE' => 'false',
	'SUBJECTS_SPELLING' => '',
	'TIME_AXIS_GROUPS' => '',
	'TIME_AXIS_BREAKS' => '10:W,20:K,30:G',
	'HIDE_SUBJECTS' => '',
	'PARTNER_TOKEN' => '',
	'ROOMS_SECONDARY_BRANCHES' => 'true',
	'APPOINTMENT_EXTRA_FIELDS' => 'changeDescription,timeChanged,locationChanged,teacherChanged,groupChanged,locations'
);

class FatalError extends Exception {}

// when this is true, fatal() throws a FatalError instead of exiting,
// update.php uses this to roll back a single week and continue with the next
$fatal_throws = false;

// fatal() is for system errors that should not happen during usage
function fatal($string) {
	static $fatal_count = 0;
	if ($GLOBALS['fatal_throws']) throw new FatalError($string);
	if ($fatal_count > 0) exit(1); // bail out on double error
	$fatal_count++;
        if (php_sapi_name() != 'cli') header('Content-type: text/plain');
        echo("fatal:$string\n");
        exit(1);
}

if (!isset($_SERVER['EZ_PORTAL_INSTITUTION']) || !$_SERVER['EZ_PORTAL_INSTITUTION'])
        fatal('environment variable EZ_PORTAL_INSTITUTION not set');

$config_file = dirname(__FILE__).'/config_'.$_SERVER['EZ_PORTAL_INSTITUTION'].'.php';

if (!file_exists($config_file)) fatal('config file '.$config_file.' does not exist');

require_once($config_file);
require_once('db.php');
require_once('pairs.php');

// does the table config have the column sisy_id (settings per roosterproject,
// sql/migrations/2026-12-06-config-per-project.sql)?
function config_has_projects() {
	static $has = NULL;
	if ($has === NULL) $has = (bool)db_single_field(<<<EOQ
		SELECT COUNT(*) FROM information_schema.columns
		WHERE table_schema = DATABASE() AND table_name = 'config' AND column_name = 'sisy_id'
		EOQ);
	return $has;
}

function get_config() {
	global $config_defaults;

	$config_local = db_all_assoc_rekey("SELECT config_key, config_value FROM config".
		(config_has_projects() ? " WHERE sisy_id IS NULL" : ''));

	foreach ($config_defaults as $key => $value) {
		if (!array_key_exists($key, $config_local)) {
			$config_local[$key] = $value;
			db_exec("INSERT INTO config ( config_key, config_value ) VALUES ( ?, ? )", $key, $value);
		}
	}

	return $config_local;
}

// the roosterproject (sisy_id) whose own settings override the global ones,
// set by the pages once they know which project they show
$config_project_id = NULL;

function config_project($sisy_id) {
	$GLOBALS['config_project_id'] = $sisy_id;
}

// settings of a roosterproject (key => value)
function project_config($sisy_id) {
	static $cache = array();
	if (!config_has_projects()) return array();
	if (!isset($cache[$sisy_id])) $cache[$sisy_id] = db_all_assoc_rekey(
		'SELECT config_key, config_value FROM config WHERE sisy_id = ?', $sisy_id);
	return $cache[$sisy_id];
}

function config($key) {
	global $config, $config_project_id;
	static $config_static;

	// is this key in the static config? these
	// values can be accessed without database access
	// and they can't be overwritten by the database
	if (isset($config[$key])) return $config[$key];

	// a setting of the current roosterproject wins over the global one
	if ($config_project_id) {
		$project = project_config($config_project_id);
		if (array_key_exists($key, $project)) return $project[$key];
	}

	if (!isset($config_static)) $config_static = get_config();

	if (!isset($config_static[$key])) fatal("config key $key not set?!?!");

	return $config_static[$key];
}

if (!is_writable(config('DATADIR')) || !is_readable(config('DATADIR')))
	fatal('datadir '.config('DATADIR').' is not writable or readable');

date_default_timezone_set(config('TIMEZONE'));

// let MariaDB use the same timezone as PHP, this matters for FROM_UNIXTIME(),
// UNIX_TIMESTAMP() and WKTM(); named timezones need the timezone tables
// (mysql_tzinfo_to_sql), if they are not loaded, fall back to the current offset
try {
	$tz_ok = @mysqli_query($GLOBALS['db'], "SET time_zone = '".
		mysqli_real_escape_string($GLOBALS['db'], config('TIMEZONE'))."'");
} catch (mysqli_sql_exception $e) {
	$tz_ok = false;
}
if (!$tz_ok) {
	db_exec('SET time_zone = ?', date('P'));
	if (php_sapi_name() == 'cli') fwrite(STDERR, 'warning: MariaDB timezone tables not loaded, '.
		'using fixed offset '.date('P')." instead of ".config('TIMEZONE')."\n");
}

function vchecksetarray($base, $keys) {
	if (!is_array($base)) return false;
        foreach ($keys as $key) {
                if (!array_key_exists($key, $base)) return false;
        }

        return true;
}

function dereference($array, $key) {
	if (!is_array($array)) fatal('$array is not an array');
	if (!array_key_exists($key, $array)) fatal("key ->$key<- does not exist in \$array");

	$args = func_get_args();
        array_shift($args); array_shift($args);

	if (count($args) == 0) return $array[$key];
	else {
		array_unshift($args, $array[$key]);
		return call_user_func_array('dereference', $args);
	}
}

function htmlenc($string) {
        return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
}

function checksetarray($base) {
	// get args after $base
	$args = func_get_args();
        array_shift($args);

	return vchecksetarray($base, $args);
}

function set_access_token_cookie($expires, $access_token = '') {
	setcookie('access_token', $access_token, $expires,
			dirname($_SERVER['PHP_SELF'].'/'),
			$_SERVER['HTTP_HOST'], true, true);
}

function remove_access_token_cookie() {
	// we invalidate the cookie by setting it's expiration
	// time 1 hour in the past, then the browser should
	// forget the cookie
	set_access_token_cookie(time() - 3600);
}

// use the token of an employee to talk to the portal, try the candidates
// in random order, a token that is refused by the portal is marked as expired
// $exclude: access_ids that must not be used (refused during this run);
// returns the access_id of the token that is used, also in $current_access_id
$current_access_id = NULL;
$current_access_name = NULL;

function set_employee_token($exclude = array()) {
	$not = count($exclude) ? ' AND access_id NOT IN ('.implode(',', array_map('intval', $exclude)).')' : '';
	$candidates = db_all_assoc(<<<EOQ
		SELECT access_id, access_token, entity_name
		FROM users
		JOIN access USING (entity_id)
		JOIN entities USING (entity_id)
		WHERE TIMESTAMPDIFF(HOUR, NOW(), access_expires) >= 1
		AND isEmployee = 1 AND access_limited = 0$not
		EOQ);

	shuffle($candidates);

	foreach ($candidates as $candidate) {
		zportal_set_access_token(dereference($candidate, 'access_token'));

		/* verify if the token still works */
		list($httpcode, $ret) = zportal_request(zportal_url('tokens/~current'));

		if ($httpcode == 401 || $httpcode == 403) {
			echo("token of {$candidate['entity_name']} (access_id={$candidate['access_id']}) ".
				"refused by portal (HTTP $httpcode), marking it as expired\n");
			db_exec('UPDATE access SET access_expires = NOW() WHERE access_id = ?',
				$candidate['access_id']);
			continue;
		}

		if ($httpcode != 200) fatal("got HTTP code $httpcode from portal: $ret");

		$json = json_decode($ret, true);
		$tokeninfo = dereference($json, 'response', 'data', 0);

		// the portal may have extended the validity of the token
		db_exec(<<<EOQ
			UPDATE access SET access_refreshed = NOW(), access_expires = FROM_UNIXTIME(?)
			WHERE access_id = ?
			EOQ, dereference($tokeninfo, 'expires'), $candidate['access_id']);

		echo("using token of {$candidate['entity_name']} (access_id={$candidate['access_id']})\n");
		$GLOBALS['current_access_id'] = $candidate['access_id'];
		$GLOBALS['current_access_name'] = $candidate['entity_name'];
		return $candidate['access_id'];
	}

	fatal("no user available with sufficient permissions to do anything meaningful");
}

function db_get_entity_id($entity_name, $entity_type) {
	if ($entity_type != 'PERSOON' &&
		$entity_type != 'LOKAAL' &&
		$entity_type != 'LESGROEP' &&
		$entity_type != 'STAMKLAS' &&
		$entity_type != 'VAK' &&
		$entity_type != 'CATEGORIE') fatal("invalid value for entity_type ($entity_type)");

	return db_get_id('entity_id', 'entities',
                'entity_name', $entity_name, 'entity_type', $entity_type);
}

// $sisy_zid: the schoolInSchoolYear that was used to find this user,
// the field schoolInSchoolYears is 'unsupported' in the new API
function update_user($userinfo, $sisy_zid = NULL) {
	$entity_name = htmlenc(capitalize(dereference($userinfo, 'code'), 'PERSOON'));

	$entity_id = db_get_entity_id($entity_name, 'PERSOON');

	$sisy_zids = field($userinfo, 'schoolInSchoolYears', array());
	if ($sisy_zid && !in_array($sisy_zid, $sisy_zids)) $sisy_zids[] = $sisy_zid;
	foreach ($sisy_zids as $sisy_zid) {
		$sisy_id = db_get_id('sisy_id', 'sisys', 'sisy_zid', $sisy_zid);
		db_exec('INSERT IGNORE INTO entity_zids ( entity_id, sisy_id ) VALUES ( ?, ? )',
			$entity_id, $sisy_id);
	}

	// archived users are invisible (not in the lists); users that come back
	// (e.g. a removed student, see search_student_on_name()) are visible again
	db_exec('UPDATE entities SET entity_visible = ? WHERE entity_id = ?',
		field($userinfo, 'archived') ? 0 : 1, $entity_id);

	$user_id = db_get_id('user_id', 'users', 'entity_id', $entity_id);

	echo("entity_name=$entity_name, entity_id=$entity_id, user_id=$user_id\n");

	$lastName = dereference($userinfo, 'lastName');
	if (config('NAMES_BUG') == 'ovc') {
		$lastName = (explode(',', $lastName))[0];
	}
	db_exec(<<<EOQ
		UPDATE users SET firstName = ?, prefix = ?, lastName = ?,
			isStudent = ?, isEmployee = ?, isFamilymember = ?,
			isSchoolScheduler = ?, isSchoolLeader = ?, isStudentAdministrator = ?,
			isTeamLeader = ?, isSectionLeader = ?, isMentor = ?,
			isParentTeacherNightScheduler = ?, isDean = ? WHERE user_id = $user_id
		EOQ, htmlenc(dereference($userinfo, 'firstName')),
		htmlenc(dereference($userinfo, 'prefix')), htmlenc($lastName),
		dereference($userinfo, 'isStudent'),
		dereference($userinfo, 'isEmployee'),
		dereference($userinfo, 'isFamilyMember'),
		(int)field($userinfo, 'isSchoolScheduler', 0),
		(int)field($userinfo, 'isSchoolLeader', 0),
		(int)field($userinfo, 'isStudentAdministrator', 0),
		(int)field($userinfo, 'isTeamLeader', 0),
		(int)field($userinfo, 'isSectionLeader', 0),
		(int)field($userinfo, 'isMentor', 0),
		(int)field($userinfo, 'isParentTeacherNightScheduler', 0),
		(int)field($userinfo, 'isDean', 0));
}

function update_users() {
	$sisy_zids = get_valid_sisy_zids();
	// one request per schoolInSchoolYear, so that we know which users
	// belong to it without the (unsupported) field schoolInSchoolYears
	foreach (explode(',', (string)$sisy_zids) as $sisy_zid) {
		if (!$sisy_zid) continue;
		$userinfos = zportal_GET_data('users', 'schoolInSchoolYear', $sisy_zid);
		foreach ($userinfos as $userinfo) update_user($userinfo, (int)$sisy_zid);
	}
}

function update_sisy_function($function) {
	$sisy_zid = dereference($function, 'schoolInSchoolYear');
	$sisy_id = db_get_id('sisy_id', 'sisys', 'sisy_zid', $sisy_zid);

	db_exec(<<<EOQ
UPDATE sisys
SET studentCanViewOwnSchedule = ?,
	studentCanViewProjectSchedules = ?, studentCanViewProjectNames = ?,
	employeeCanViewOwnSchedule = ?, employeeCanViewProjectSchedules = ?
WHERE sisy_id = $sisy_id
EOQ
		, dereference($function, 'studentCanViewOwnSchedule'),
		dereference($function, 'studentCanViewProjectSchedules'),
		dereference($function, 'studentCanViewProjectNames'),
		dereference($function, 'employeeCanViewOwnSchedule'),
		dereference($function, 'employeeCanViewProjectSchedules'));
	
}

function update_sisy($sisyinfo) {
	$sisy_zid = dereference($sisyinfo, 'id');
	$sisy_id = db_get_id('sisy_id', 'sisys', 'sisy_zid', $sisy_zid);

	db_exec(<<<EOQ
UPDATE sisys SET sisy_year = ?, sisy_school = ?, sisy_project = ?, sisy_archived = ? WHERE sisy_id = $sisy_id
EOQ
		, dereference($sisyinfo, 'year'),
		htmlenc((string)field($sisyinfo, 'schoolName', '')),
		htmlenc((string)field($sisyinfo, 'projectName', field($sisyinfo, 'name', ''))),
		dereference($sisyinfo, 'archived'));
	
}

function update_sisys() {
	$functions = zportal_GET_data('schoolfunctionsettings');
	foreach ($functions as $function) {
		update_sisy_function($function);
	}

	$sisyinfos = zportal_GET_data('schoolsinschoolyears');

	foreach ($sisyinfos as $sisyinfo) {
		update_sisy($sisyinfo);
	}
}

function update_holiday($holiday) {
	$holiday_zid = dereference($holiday, 'id');
	$sisy_zid = dereference($holiday, 'schoolInSchoolYear');
	$sisy_id = db_get_id('sisy_id', 'sisys', 'sisy_zid', $sisy_zid);
	$holiday_id = db_get_id('holiday_id', 'holidays', 'holiday_zid', $holiday_zid);

	db_exec(<<<EOQ
		UPDATE holidays
		SET sisy_id = $sisy_id, holiday_name = ?, holiday_start = ?, holiday_end = ?
		WHERE holiday_id = $holiday_id
		EOQ, htmlenc(dereference($holiday, 'name')),
		dereference($holiday, 'start'), dereference($holiday, 'end'));
}

// we will assume that a student or employee has
// access to a sisy when it says so in sisy and
// the sisy is not archived
// (the alternative is to query schoolfunctiontasks,
// but that seems redundant)
function get_valid_sisy_ids($kind = 'employee') {
	return db_single_field(<<<EOQ
		SELECT GROUP_CONCAT(sisy_id)
		FROM sisys
		WHERE sisy_archived = 0
		AND ( {$kind}CanViewProjectSchedules OR {$kind}CanViewOwnSchedule )
		EOQ);
}

function get_valid_sisy_zids($kind = 'employee') {
	return db_single_field(<<<EOQ
		SELECT GROUP_CONCAT(sisy_zid)
		FROM sisys
		WHERE sisy_archived = 0
		AND ( {$kind}CanViewProjectSchedules OR {$kind}CanViewOwnSchedule )
		EOQ);
}

function update_holidays() {
	$holidays = zportal_GET_data('holidays');
	foreach ($holidays as $holiday) {
		update_holiday($holiday);
	}

}

function update_categories() {
	$categories = zportal_GET_data('departmentsofbranches', 'fields',
		'id,code,branchOfSchool,schoolInSchoolYear');
	foreach ($categories as $categorie) {
		$entity_id = db_get_entity_id(capitalize(
			htmlenc(dereference($categorie, 'code')), 'CATEGORIE'), 'CATEGORIE');
		$sisy_id = db_get_id('sisy_id', 'sisys', 'sisy_zid',
			dereference($categorie, 'schoolInSchoolYear'));
		$bos_id = db_get_id('bos_id', 'boss', 'bos_zid',
			dereference($categorie, 'branchOfSchool'));
		if ($sisy_id != db_single_field('SELECT sisy_id FROM boss WHERE bos_id = ?', $bos_id))
			fatal('portal inconsistent!?!?!');

		db_exec(<<<EOQ
			INSERT INTO entity_zids ( entity_id, bos_id, sisy_id, entity_zid )
			VALUES ( ?, ?, ?, ? )
			ON DUPLICATE KEY UPDATE bos_id = ?, entity_zid = ?
			EOQ, $entity_id, $bos_id, $sisy_id, dereference($categorie, 'id'),
			$bos_id, dereference($categorie, 'id'));
	}
}

function update_groups() {
	$groups = zportal_GET_data('groupindepartments');
	foreach ($groups as $group) {
		$isMainGroup = dereference($group, 'isMainGroup');
		if ($isMainGroup && config('STRIP_CATEGORIE_OF_STAMKLAS') == 'true')
			$entity_name = capitalize(htmlenc(dereference($group, 'name')), 'STAMKLAS');
		else $entity_name = capitalize(htmlenc(dereference($group, 'extendedName')), 'LESGROEP');

		$info = db_single_row(<<<EOQ
			SELECT *
			FROM entity_zids
			JOIN entities USING (entity_id)
			WHERE entity_type = 'CATEGORIE' AND entity_zid = ?
			EOQ, dereference($group, 'departmentOfBranch'));
		if (!$info) fatal("categorie ".dereference($group, 'departmentOfBranch')." of $entity_name not found");
		$entity_id = db_get_entity_id($entity_name, $isMainGroup?'STAMKLAS':'LESGROEP');
		db_exec(<<<EOQ
			INSERT INTO entity_zids ( entity_id, parent_entity_id,
				bos_id, sisy_id, entity_zid )
			VALUES ( ?, ?, ?, ?, ? )
			ON DUPLICATE KEY UPDATE parent_entity_id = ?, bos_id = ?, entity_zid = ?
			EOQ, $entity_id, $info['entity_id'], $info['bos_id'],
			$info['sisy_id'], dereference($group, 'id'),
			$info['entity_id'], $info['bos_id'], dereference($group, 'id'));
	}
}

function recapitalize_lesgroepen() {
	$lesgroepen = db_all_assoc_rekey("SELECT * FROM entities WHERE entity_type = 'LESGROEP'");
	foreach ($lesgroepen as $entity_id => $info) {
		//print_r($info);
		//exit;
		echo($info['entity_name']."\n");
		db_exec('UPDATE entities SET entity_name = ? WHERE entity_id = ?',
			capitalize($info['entity_name'], 'LESGROEP'), $entity_id);
	}
}

function update_rooms() {
	$rooms = zportal_GET_data('locationofbranches', 'fields',
		'id,name,branchOfSchool'.(config('ROOMS_SECONDARY_BRANCHES') == 'true' ?
			',secondaryBranches' : ''));

	foreach ($rooms as $room) {
		if (count(field($room, 'secondaryBranches', array()))) {
			if (count(dereference($room, 'secondaryBranches')) == 1 &&
				dereference($room, 'secondaryBranches')[0] ==
					dereference($room, 'branchOfSchool')) {
				// no problem
			} else {
				print_r($room);
				fatal('secondaryBranches is niet ondersteund');
			}
		}
		$bos_id = db_get_id('bos_id', 'boss', 'bos_zid',
			dereference($room, 'branchOfSchool'));
		$sisy_id = db_single_field('SELECT sisy_id FROM boss WHERE bos_id = ?', $bos_id);
		if (!$sisy_id) fatal("sisy_id of bos_id=$bos_id is false?!?!");
		$entity_id = db_get_entity_id(capitalize(htmlenc(
			dereference($room, 'name')), 'LOKAAL'), 'LOKAAL');
		db_exec(<<<EOQ
			INSERT INTO entity_zids
				( entity_id, bos_id, sisy_id, entity_zid )
			VALUES ( ?, ?, ?, ? )
			ON DUPLICATE KEY UPDATE bos_id = ?, entity_zid = ?
			EOQ, $entity_id, $bos_id, $sisy_id, dereference($room, 'id'), $bos_id, dereference($room, 'id'));
	}
}

function update_boss() {
	$boss = zportal_GET_data('branchesofschools');
	foreach ($boss as $bos) {
		$sisy_id = db_get_id('sisy_id', 'sisys',
			'sisy_zid', dereference($bos, 'schoolInSchoolYear'));
		$bos_id = db_get_id('bos_id', 'boss', 'bos_zid', dereference($bos, 'id'));
		db_exec("UPDATE boss SET sisy_id = ?, bos_name = ? WHERE bos_id = ?",
			$sisy_id, htmlenc(dereference($bos, 'name')), $bos_id);
	}
}

/* this function checks if we got a known access_token from the user */
function get_access_info() {
	if (isset($_COOKIE['access_token'])) {
		$access_token = $_COOKIE['access_token'];

		/* do we know this token? */
		$access_info = db_single_row(<<<EOQ
			SELECT * FROM access
			JOIN entities USING (entity_id)
			JOIN users USING (entity_id)
			WHERE access_token = ?
			EOQ, $access_token);

		if ($access_info === NULL) {
			// we don't know this token (anymore), either the user
			// supplied us with a token that we have never seen before
			// or with a token that was deactivated without the
			// corresponding cookie being removed and thusly
			// removed from the database once that was detected

			remove_access_token_cookie();
        	}
		return $access_info;
	} else return NULL;
}

function update_weeks() {
	$sisys = db_all_assoc_rekey('SELECT sisy_id, sisy_year FROM sisys');
	foreach ($sisys as $sisy_id => $sisy_year) {
		if (!$sisy_year) continue;
		update_weeks_of_sisy($sisy_id, $sisy_year);
	}
}

function update_weeks_of_sisy($sisy_id, $startYear) {
	// we assume that sisy_year is the starting calender year of the schoolyear
	// and that the week of the first thursday of august is the first week 
	// of the schoolyear (which will always be in the summer holidays)
	// the last week of a schoolyear is either (whichever comes first)
	// - the week with a weeknumber one below the starting week
	// - the last week that has thursday in july (does this happen?)
	$august = array();

	for ($i = 1; $i <= 7; $i++) {
		$august[$i] = mktime(0, 0, 0, 8, $i, $startYear);
		if (date("N", $august[$i]) == 4) {
			break;
		}
	}

	if (!isset($august[$i])) fatal('impossible');

	//echo("donderdag is op $i augustus, dus in week ".date("W", $august[$i])."\n");
	$thursday = $august[$i];
	$startweek = date("W", $thursday);
	$year = $startYear;
	$weken = array();

	do {
		//echo("year=$year, thursday=$thursday\n");
		if ($year > $startYear && date('n', $thursday) > 7) break;
		if ($year == $startYear && date("W", $thursday) < $startweek) $year++;
		if ($year > $startYear && date("W", $thursday) == $startweek) break;
		$first = strtotime('-3 days', $thursday);
		$last = strtotime('+3 days', $thursday);
		//echo("week ".date("W", $thursday).' in '.$year.' from '.
		//	date('D c', $first).' to '.date('D c', $last)."\n");
		$status = array();
		for ($i = 0; $i < 5; $i++) {
			$dayofweek = strtotime("+$i days", $first);
			$check = date('Ymd', $dayofweek);
			$month = date('n', $dayofweek);
			$vakantie = db_single_field(<<<EOQ
				SELECT GROUP_CONCAT(holiday_name) FROM holidays
				WHERE sisy_id = ? AND holiday_start <= ? AND holiday_end >= ?
				EOQ, $sisy_id, $check, $check);
			if ($vakantie || ($year == $startYear && $month < 8) ||
					($year != $startYear && $month > 7)) {
				$status[$i] = 0;
			} else $status[$i] = 1;
		}
		$weken[] = array (
			'year' => $year, 'week' => date("W", $thursday), 'monday' => $first,
			'ma' => $status[0], 'di' => $status[1], 'wo' => $status[2],
			'do' => $status[3], 'vr' => $status[4]);
		// a week belongs to a schoolInSchoolYear, there can be more than one
		// schoolInSchoolYear in a year (other school, other project)
		$week_id = db_get_id('week_id', 'weeks', 'sisy_id', $sisy_id,
			'year', $year, 'week', (int)date("W", $thursday));
		db_exec(<<<EOQ
			UPDATE weeks SET sisy_id = ?, monday_timestamp = FROM_UNIXTIME(?),
				ma = ?, di = ?, wo = ?, do = ?, vr = ? WHERE week_id = ?
			EOQ, $sisy_id, $first, $status[0], $status[1], $status[2],
			$status[3], $status[4], $week_id);
		$thursday = strtotime('+1 week', $thursday);
	} while(1);
}

function isodayname($day_number) {
	static $days = array ( 1 => 'ma', 2 => 'di', 3 => 'wo', 4 => 'do', 5 => 'vr',
		6 => 'za', 7 => 'zo' );
	return dereference($days, $day_number);
}

function update_portal_version() {
	$version = zportal_get_json('status/version_name');
	db_exec(<<<EOQ
		UPDATE config SET config_value = ? WHERE config_key = 'PORTAL'
		EOQ, $version);
}

function generate_pairs($week_id, $rooster_version) {
	// delete all pairings that must be generated or that depend on those being generated
	db_exec(<<<EOQ
		DELETE FROM pairs
		WHERE rooster_version_created >= $rooster_version
		AND week_id = $week_id
		EOQ);
	db_exec(<<<EOQ
		UPDATE pairs SET rooster_version_deleted = 2147483647
		WHERE rooster_version_deleted >= $rooster_version AND week_id = $week_id
		EOQ);

	$list = db_all_assoc_rekey(<<<EOQ
		SELECT log_id id, log_id, appointment_id, appointment_instance_zid zid, appointment_state state
		FROM log
		WHERE rooster_version_created <= $rooster_version AND week_id = $week_id
		AND rooster_version_deleted > $rooster_version
		ORDER BY appointment_instance_zid, log_id
		EOQ);
	foreach ($list as $id => &$row) $row['id'] = $id;
	unset($row);

	// pairs that are valid in this version (so they come from earlier versions)
	$old = db_all_assoc_rekey(<<<EOQ
		SELECT pair_id, log_id, paired_log_id
		FROM pairs
		WHERE rooster_version_created <= $rooster_version
		AND rooster_version_deleted > $rooster_version AND week_id = $week_id
		EOQ);

	$wanted = compute_pairs($list);

	// remove old pairs that are not wanted anymore (or that are double)
	$have = array();
	foreach ($old as $pair_id => $pair) {
		if (isset($wanted[$pair['log_id']]) && !isset($have[$pair['log_id']]) &&
				$wanted[$pair['log_id']] == $pair['paired_log_id']) {
			$have[$pair['log_id']] = 1;
			continue;
		}
		db_exec(<<<EOQ
			UPDATE pairs SET rooster_version_deleted = $rooster_version
			WHERE pair_id = ?
			EOQ, $pair_id);
	}

	// add new pairs
	foreach ($wanted as $log_id => $paired_log_id) {
		if (isset($have[$log_id])) continue;
		echo("pair $log_id -> $paired_log_id\n");
		db_exec(<<<EOQ
			INSERT INTO pairs ( week_id, rooster_version_created, log_id,
				paired_log_id, appointment_id )
			VALUES ( ?, ?, ?, ?, ? )
			EOQ, $week_id, $rooster_version, $log_id, $paired_log_id,
			$list[$paired_log_id]['appointment_id']);
	}
}

// locks are MariaDB user level locks (GET_LOCK), they are bound to the database
// connection, so they are released automatically if the process dies
function lock_name($type) {
	return 'ez-portal:'.config('MYSQL_DBNAME').':'.$type;
}

// command line options of the scripts: returns the options that were given,
// fatal on an unknown option
function cli_options($allowed, $usage) {
	global $argv;
	$given = array();
	foreach (array_slice($argv, 1) as $arg) {
		if (!in_array($arg, $allowed)) fatal("unknown option $arg, usage: $usage");
		$given[$arg] = true;
	}
	return $given;
}

// take the lock, with --nowait: stop (successfully) if someone else has it,
// this is what you want from cron (no piling up of waiting runs)
function lock_acquire_or_wait($type, $string, $nowait) {
	while (!lock_acquire($type, $string)) {
		if ($nowait) {
			echo("lock busy, another sync or update is running, stopping\n");
			exit(0);
		}
		echo("lock busy, waiting...\n");
		sleep(3);
	}
}

function lock_release($type) {
	db_single_field('SELECT RELEASE_LOCK(?)', lock_name($type));
}

function lock_acquire($type, $string) {
	if (db_single_field('SELECT GET_LOCK(?, 0)', lock_name($type)) != 1) return 0;
	echo("lock $type acquired: $string\n");
	return 1;
}

function lock_renew($type, $string) {
	// check that we still hold the lock
	if (db_single_field('SELECT IS_USED_LOCK(?) = CONNECTION_ID()', lock_name($type)) != 1)
		fatal("lock $type is not ours ($string)");
}

// which versions are shown in the basisrooster: per appointment instance
// exactly one version, the one that was there before the week changes:
// - extra appointments (new) are never in the basisrooster
// - if there are replaced (invalid) versions, the oldest of those (lowest
//   appointment id in Zermelo), the newer versions are the changes
// - otherwise the oldest normal or cancelled version (a lesson that is
//   cancelled 'in place' is in the basisrooster as a normal lesson)
// returns an array of log_ids (f_id) as keys
function basis_versions($data) {
	$best = array();
	foreach ($data as $id => $les) {
		if ($les['f_new'] || $les['f_s'] == 'new') continue;
		$rank = ($les['f_s'] == 'invalid') ? 0 : 1;
		$key = array($rank, (int)$les['f_azid']);
		$zid = $les['zid'];
		if (!isset($best[$zid]) || $key < $best[$zid]['key'])
			$best[$zid] = array('key' => $key, 'id' => $id);
	}
	$out = array();
	foreach ($best as $b) $out[$b['id']] = 1;
	return $out;
}

function show_cancelled($les, $bw) {
	if ($bw == 'b') return false;
	else if ($bw == 'w') return $les['f_s'] == 'cancelled';
}

function show_new($les, $bw) {
	if ($bw == 'b') return false;
	else if ($bw == 'w') return $les['f_s'] == 'new';
}

function show_replaced($les, $bw) {
	if ($bw == 'b') return false;
	else if ($bw == 'w') return $les['f_s'] == 'invalid';
}

function show_replacement($les, $bw) {
	if ($bw == 'b') return false;
	else if ($bw == 'w') return $les['f_s'] == 'normal' &&
		$les['s_id'] && $les['f_aid'] != $les['s_aid'];
}

// in the basisrooster, $basis is the result of basis_versions()
function show_normal($les, $bw, $basis = array()) {
	if ($bw == 'w') return true;
	else if ($bw == 'b') return isset($basis[$les['f_id']]);
}

function master_query($entity_ids, $kind, $rooster_version,
		$participations_version, $week_id, $estgrps_id) {
	$match = ', 1 f_base_match, 1 f_week_match';
	if (!$entity_ids) {
		$join = '';
		$where = '';
	} else if ($kind == 'students') {
		if ($estgrps_id) {
			$match = ", BIT_OR( base.entity_id IN ( $entity_ids ) ) f_base_match, BIT_OR( week.entity_id IN ( $entity_ids ) ) f_week_match";
			$join = <<<EOJ
				LEFT JOIN entities2egrps AS base
				ON base.egrp_id = egrps2appointments.egrp_id
				LEFT JOIN entities2egrps AS week
				ON week.egrp_id = valid_participations.students_egrp_id\n
				EOJ;
			$where = " AND ( base.entity_id IN ( $entity_ids ) OR week.entity_id IN ( $entity_ids ) )";

		} else {
			$join = <<<EOJ
				JOIN entities2egrps
				ON entities2egrps.egrp_id = valid_participations.students_egrp_id\n
				EOJ;
			$where = " AND entity_id IN ( $entity_ids )";
		}
	} else if ($kind == 'groups' || $kind == 'subjects' ||
			$kind == 'teachers' || $kind == 'locations') {
			$join = <<<EOJ
				JOIN entities2egrps AS {$kind}2week
				ON {$kind}2week.egrp_id = f_a.{$kind}_egrp_id\n
				EOJ;
		$where = " AND {$kind}2week.entity_id IN ( $entity_ids )";
	} else fatal("impossible value of \$kind");

	if ($estgrps_id) {
		$select_estgrps = ', egrps2appointments.egrp_id f_base_students_egrp_id';
		$join_estgrps = <<<EOJ
			JOIN egrps2appointments ON estgrps_id = $estgrps_id
			AND egrps2appointments.appointment_id = f_a.appointment_id\n
			EOJ;
	} else {
		$join_estgrps = '';
		$select_estgrps = ', valid_participations.students_egrp_id f_base_students_egrp_id';
	}
	return db_query(<<<EOQ
		SELECT f_l.log_id f_id, f_a.appointment_id f_aid,
			f_l.appointment_instance_zid zid, f_l.appointment_zid f_azid,
			f_a.appointment_day f_d, f_a.appointment_timeSlot f_u,
			TIME_TO_SEC(f_a.appointment_time) f_t, f_a.appointment_duration f_dur,
			f_l.appointment_state f_s, f_l.appointment_new f_new,
			f_l.appointment_changed f_changed, f_change.text f_change,
			f_a.groups f_groups, f_a.subjects f_subjects,
			f_a.teachers f_teachers, f_a.locations f_locations$select_estgrps,
			valid_participations.students_egrp_id f_week_students_egrp_id$match,
			pairs.paired_log_id s_id, s_a.appointment_id s_aid, s_a.appointment_day s_d,
			s_a.appointment_timeSlot s_u, TIME_TO_SEC(s_a.appointment_time) s_t,
			s_a.groups s_groups, s_a.subjects s_subjects,
			s_a.teachers s_teachers, s_a.locations s_locations
		FROM log AS f_l
		JOIN appointments AS f_a USING (appointment_id)
		{$join_estgrps}JOIN (
			SELECT week_id, appointment_instance_zid, students_egrp_id
			FROM participations 
			WHERE participations_version_created <= $participations_version
			AND participations_version_deleted > $participations_version
			AND week_id = $week_id
		) AS valid_participations USING (appointment_instance_zid)
		{$join}LEFT JOIN (
			SELECT log_id, paired_log_id, appointment_id FROM pairs
			WHERE rooster_version_created <= $rooster_version
			AND rooster_version_deleted > $rooster_version
			AND week_id = $week_id
		) AS pairs USING (log_id)
		LEFT JOIN appointments AS s_a ON s_a.appointment_id = pairs.appointment_id
		LEFT JOIN texts AS f_change ON f_change.text_id = f_l.change_text_id
		WHERE f_l.week_id = $week_id AND f_l.rooster_version_created <= $rooster_version$where
		AND f_l.rooster_version_deleted > $rooster_version
		GROUP BY f_l.log_id
		ORDER BY f_d, f_t, f_dur,
		CASE f_s WHEN 'cancelled' THEN 0
			WHEN 'invalid' THEN 1 WHEN 'normal' THEN 2 WHEN 'new' THEN 3 END
		EOQ);
}

// the students of groups in a week: those in the participations of the
// week, and those in the basisgroepen coupled to the week (the real groups
// from Zermelo, or the estimated ones), so that a group schedule also works
// when the participations are missing
function lln_query($entity_ids, $rooster_version, $participations_version, $week_id, $estgrps_id = NULL) {
	$base = $estgrps_id ? db_single_field(<<<EOQ
		SELECT GROUP_CONCAT(DISTINCT e2e.entity_id)
		FROM estgrp2ppl AS ep
		JOIN entities2egrps AS e2e ON e2e.egrp_id = ep.egrp_id
		WHERE ep.estgrps_id = ? AND ep.entity_id IN ( $entity_ids )
		EOQ, $estgrps_id) : '';
	$week = db_single_field(<<<EOQ
		SELECT GROUP_CONCAT(DISTINCT log2students.entity_id)
		FROM log
		JOIN appointments USING (appointment_id)
		JOIN entities2egrps AS appointments2groups
		ON appointments2groups.egrp_id = appointments.groups_egrp_id
		JOIN (
			SELECT appointment_instance_zid, students_egrp_id
			FROM participations 
			WHERE participations_version_created <= $participations_version
			AND participations_version_deleted > $participations_version
			AND week_id = $week_id
		) AS valid_participations USING (appointment_instance_zid)
		JOIN entities2egrps AS log2students
		ON log2students.egrp_id = valid_participations.students_egrp_id
		WHERE appointments2groups.entity_id IN ( $entity_ids )
		AND rooster_version_deleted > $rooster_version
		AND rooster_version_created <= $rooster_version AND week_id = $week_id
		EOQ);
	$ids = array_unique(array_filter(array_merge(explode(',', (string)$base), explode(',', (string)$week))));
	return implode(',', $ids);
}

// warn when there are doubly named things
function check_doubles() {
	$doubles = db_all_assoc_rekey(<<<EOQ
		SELECT entity_name, COUNT(entity_id) clash
		FROM entities
		GROUP BY entity_name
		HAVING clash > 1
		EOQ);

	if (count($doubles) > 0) {
		echo("warning, some names appear double in entities list, see here:\n");
		print_r($doubles);
	}
}

function capitalize_none($name, $type) {
	return $name;
}

function capitalize_ovc($name, $type) {
	switch ($type) {
	case 'LOKAAL':
	case 'CATEGORIE':
	case 'STAMKLAS':
		return strtoupper($name);
	case 'PERSOON':
		// ouder of ln
		if (preg_match('/v?\d\d\d\d+/', $name)) return strtolower($name);
		//
		if (strlen($name) == 4) return strtoupper($name);
		return strtolower($name);
	case 'LESGROEP': /* werkt ook voor stamklas, als de categorie er niet aan zit... */
		if (!preg_match('/^(.*)\.(.*?)(\d+)?$/', $name, $matches)) return strtoupper($name);
		if (!isset($matches[3])) $matches[3] = '';
		return strtoupper($matches[1]).'.'.capitalize_ovc($matches[2], 'VAK').$matches[3];
	case 'VAK':
		if (!strcasecmp($name, 'wisA')) return 'wisA';
		else if (!strcasecmp($name, 'wisB')) return 'wisB';
		else if (!strcasecmp($name, 'wisC')) return 'wisC';
		else if (!strcasecmp($name, 'wisD')) return 'wisD';
		else return $name;
	default:
		fatal("unknown type $type for capitalize");
	}
}
	
function capitalize($name, $type) {
	return ('capitalize_'.config('CAPITALIZE'))($name, $type);
}

function capitalize_group($name) {
	return capitalize($name, 'LESGROEP');
}

function capitalize_subject($name) {
	return capitalize($name, 'VAK');
}

// how teacher codes are shown (a single code or a comma separated list), with
// config TEACHERS_UPPERCASE = true: SNEL instead of snel; this changes only
// what is shown, links and searches keep using the stored name
function display_teacher($names) {
	if (config('TEACHERS_UPPERCASE') != 'true') return $names;
	return htmlenc(strtoupper(html_entity_decode($names, ENT_QUOTES, 'UTF-8')));
}

// is a lesson with these subjects (comma separated, as in Zermelo) left out
// of the schedule? config HIDE_SUBJECTS is a comma separated list of subjects
// (e.g. 'teamverg'), compared without case; a lesson is left out if all of its
// subjects are in the list (a lesson without subjects is always shown)
function subjects_hidden($subjects) {
	static $hidden = NULL;
	if ($hidden === NULL) {
		$hidden = array();
		foreach (explode(',', config('HIDE_SUBJECTS')) as $s)
			if (trim($s) !== '') $hidden[strtolower(trim($s))] = true;
	}
	if (!count($hidden) || trim($subjects) === '') return false;
	foreach (explode(',', $subjects) as $s)
		if (!isset($hidden[strtolower(trim($s))])) return false;
	return true;
}

// the columns of lesson period numbers in the time axis, from config
// TIME_AXIS_GROUPS: years separated by commas, columns by '|', every column
// with an optional name, e.g. 'O=1,2,3|B=4,5,6' for onderbouw and bovenbouw;
// returns array of arrays of years (empty if not configured), and the names
// in $names (the years, like 1-3, for a column without name)
function time_axis_columns(&$names = NULL) {
	$cols = array();
	$names = array();
	foreach (explode('|', config('TIME_AXIS_GROUPS')) as $col) {
		$name = NULL;
		if (strpos($col, '=') !== false) list($name, $col) = explode('=', $col, 2);
		$years = array();
		foreach (explode(',', $col) as $y) if (trim($y) !== '') $years[] = (int)trim($y);
		if (!count($years)) continue;
		$cols[] = $years;
		$names[] = ($name !== NULL && trim($name) !== '') ? htmlenc(trim($name)) :
			time_axis_column_label($years);
	}
	return $cols;
}

// the header of a column of the time axis: 1-3 for 1,2,3
function time_axis_column_label($years) {
	sort($years);
	if (count($years) > 1 && end($years) - $years[0] == count($years) - 1)
		return $years[0].'-'.end($years);
	return implode(',', $years);
}

// the labels of breaks by their length in minutes, from config TIME_AXIS_BREAKS,
// e.g. '10:W,20:K,30:G'; returns array(seconds => label)
function time_axis_breaks() {
	$breaks = array();
	foreach (explode(',', config('TIME_AXIS_BREAKS')) as $b) {
		$parts = explode(':', $b, 2);
		if (count($parts) == 2 && (int)trim($parts[0]) > 0)
			$breaks[60*(int)trim($parts[0])] = trim($parts[1]);
	}
	return $breaks;
}

// the time axis per column (group of years) of a roosterproject, inferred from
// the lessons of the basisrooster in the newest version of all its weeks, so
// it is the same in every week of the year (also in empty weeks); a lesson
// belongs to a column by the year of its first group (the digits at the start
// of the name: 4h.wismp3 is year 4); $cols = array(NULL): one column for all
// - the start of every lesson period is its most common start time
// - the length of a lesson is the most common length in that column
// - a gap between the end of a period and the start of the next one is a
//   break, labelled by its length (TIME_AXIS_BREAKS: K, G, W); gaps of other
//   lengths are not shown
// returns array(column => array(start => label)), sorted by start, and in
// $end the end of the last lesson period (the end of the school day)
function time_axis_entries($sisy_id, $cols, &$end = NULL) {
	$end = NULL;
	$all = ($cols == array(NULL));
	$year2col = array();
	if (!$all) foreach ($cols as $c => $years) foreach ($years as $y) $year2col[$y] = $c;

	$rows = db_all_assoc(<<<EOQ
		SELECT a.appointment_timeSlot u, TIME_TO_SEC(a.appointment_time) t,
			a.appointment_duration d, a.groups, COUNT(*) n
		FROM weeks AS w
		JOIN log AS l ON l.week_id = w.week_id
		JOIN appointments AS a ON a.appointment_id = l.appointment_id
		WHERE w.sisy_id = ? AND l.rooster_version_deleted = 2147483647
		AND a.appointment_timeSlot > 0
		AND l.appointment_state != 'new' AND NOT l.appointment_new
		AND a.groups != ''
		GROUP BY a.appointment_timeSlot, a.appointment_time, a.appointment_duration, a.groups
		EOQ, $sisy_id);

	$starts = array();	// column => timeSlot => start => count
	$durations = array();	// column => duration => count
	foreach ($rows as $r) {
		if ($all) $c = 0;
		else {
			if (!preg_match('/^(\d+)/', $r['groups'], $m)) continue;
			if (!isset($year2col[(int)$m[1]])) continue;
			$c = $year2col[(int)$m[1]];
		}
		if (!isset($starts[$c][$r['u']][$r['t']])) $starts[$c][$r['u']][$r['t']] = 0;
		$starts[$c][$r['u']][$r['t']] += $r['n'];
		if (!isset($durations[$c][$r['d']])) $durations[$c][$r['d']] = 0;
		$durations[$c][$r['d']] += $r['n'];
	}

	$break_labels = time_axis_breaks();
	$entries = array();
	foreach ($cols as $c => $years) {
		$entries[$c] = array();
		if (!isset($starts[$c])) continue;
		$slots = array();
		foreach ($starts[$c] as $u => $list) {
			arsort($list);
			$slots[$u] = (int)array_key_first($list);
		}
		ksort($slots);
		arsort($durations[$c]);
		$length = (int)array_key_first($durations[$c]);

		$prev_end = NULL;
		foreach ($slots as $u => $start) {
			if ($prev_end !== NULL && $start > $prev_end &&
					isset($break_labels[$start - $prev_end]))
				$entries[$c][$prev_end] = $break_labels[$start - $prev_end];
			$entries[$c][$start] = (string)$u;
			$prev_end = $start + $length;
		}
		if ($prev_end !== NULL && ($end === NULL || $prev_end > $end)) $end = $prev_end;
		ksort($entries[$c]);
	}
	return $entries;
}

// the time axis of a roosterproject: array('labels' => column headers,
// 'entries' => column => array(start => label), 'end' => end of the school
// day in seconds or NULL); uses the settings of the
// current project (config_project()); the result is stored in the table
// time_axes (sql/migrations/2026-12-06-time_axes.sql) for these settings,
// $recompute forces a new computation (sync.php does that after every run)
function project_time_axis($sisy_id, $recompute = false) {
	$cols = time_axis_columns($labels);
	if (!count($cols)) $labels = array('');
	if (!count($cols)) $cols = array(NULL);
	$hash = md5(json_encode(array($cols, config('TIME_AXIS_BREAKS'))));

	$stored = db_single_field(<<<EOQ
		SELECT COUNT(*) FROM information_schema.tables
		WHERE table_schema = DATABASE() AND table_name = 'time_axes'
		EOQ);
	if ($stored && !$recompute) {
		$json = db_single_field('SELECT axis FROM time_axes WHERE sisy_id = ? AND config_hash = ?',
			$sisy_id, $hash);
		if ($json) {
			$stored_axis = json_decode($json, true);
			if (isset($stored_axis['entries'])) return array('labels' => $labels,
				'entries' => $stored_axis['entries'], 'end' => $stored_axis['end']);
		}
	}

	$entries = time_axis_entries($sisy_id, $cols, $end);
	$json = json_encode(array('entries' => $entries, 'end' => $end));
	if ($stored) {
		// axes computed with other settings are not needed anymore
		db_exec('DELETE FROM time_axes WHERE sisy_id = ? AND config_hash != ?', $sisy_id, $hash);
		db_exec(<<<EOQ
			INSERT INTO time_axes ( sisy_id, config_hash, axis ) VALUES ( ?, ?, ? )
			ON DUPLICATE KEY UPDATE axis = ?, time_axis_computed = NOW()
			EOQ, $sisy_id, $hash, $json, $json);
	}
	return array('labels' => $labels, 'entries' => $entries, 'end' => $end);
}

// renames of subjects for display, from the table subject_renames:
// subject_from (the subject as it is in Zermelo, e.g. wism+), group_from
// (how the subject is written in the names of lesgroepen, e.g. wismp in
// 4h.wismp3, may be NULL) and subject_to (how both are shown, e.g. wism);
// returns array('subject' => from => to, 'group' => from => to, 'reverse' =>
// lowercase to => array(subject_from, group_from)), all keys in lower case
function subject_renames() {
	static $renames = NULL;
	if ($renames !== NULL) return $renames;
	$renames = array('subject' => array(), 'group' => array(), 'reverse' => array());
	// the table is optional (sql/migrations/2026-12-06-subject_renames.sql)
	if (!db_single_field(<<<EOQ
		SELECT COUNT(*) FROM information_schema.tables
		WHERE table_schema = DATABASE() AND table_name = 'subject_renames'
		EOQ)) return $renames;
	foreach (db_all_assoc('SELECT subject_from, group_from, subject_to FROM subject_renames') as $r) {
		$renames['subject'][strtolower($r['subject_from'])] = $r['subject_to'];
		if ($r['group_from'] != '') $renames['group'][strtolower($r['group_from'])] = $r['subject_to'];
		$renames['reverse'][strtolower($r['subject_to'])] = array($r['subject_from'], $r['group_from']);
	}
	return $renames;
}

// the spelling of a subject from config SUBJECTS_SPELLING, a comma separated
// list like 'wisA,wisB,wisT': a subject that equals one of them (ignoring case)
// is written like that
function subject_spelling($subject) {
	static $spelling = NULL;
	if ($spelling === NULL) {
		$spelling = array();
		foreach (explode(',', config('SUBJECTS_SPELLING')) as $s)
			if (trim($s) != '') $spelling[strtolower(trim($s))] = trim($s);
	}
	$key = strtolower($subject);
	return isset($spelling[$key]) ? $spelling[$key] : $subject;
}

// the subject as it is shown, without spelling (for comparing)
function subject_base($subject) {
	$renames = subject_renames();
	$key = strtolower($subject);
	return isset($renames['subject'][$key]) ? $renames['subject'][$key] : $subject;
}

// the subject part of a lesgroep name as it is shown, without spelling;
// merged lesgroepen (wisa+wisb) are done part by part
function group_subject_base($part) {
	$renames = subject_renames();
	$key = strtolower($part);
	if (isset($renames['group'][$key])) return $renames['group'][$key];
	if (strpos($part, '+') !== false && strlen($part) > 1 && substr($part, -1) != '+')
		return implode('+', array_map('group_subject_base', explode('+', $part)));
	return $part;
}

// split a group name in prefix, subject part and number: 4h.wismp3 gives
// array('4h', 'wismp', '3'); a name without a dot gives array(name, NULL, '')
function split_group($name) {
	$dot = strpos($name, '.');
	if ($dot === false) return array($name, NULL, '');
	preg_match('/^(.*?)(\d*)$/', substr($name, $dot + 1), $m);
	return array(substr($name, 0, $dot), $m[1], $m[2]);
}

// how subjects are shown (a single subject or a comma separated list, with or
// without the leading '/' of subject entities): renamed (subject_renames) and
// spelled (SUBJECTS_SPELLING); only what is shown changes, see display_teacher()
function display_subject($names) {
	$out = array();
	foreach (explode(',', html_entity_decode($names, ENT_QUOTES, 'UTF-8')) as $name) {
		$slash = (substr($name, 0, 1) == '/') ? '/' : '';
		if ($slash) $name = substr($name, 1);
		$out[] = $slash.subject_spelling(subject_base($name));
	}
	return htmlenc(implode(',', $out));
}

// how stamklassen (1A1), lesgroepen (1A.du1) and afdelingen (1A) are shown,
// a single name or a comma separated list; with config GROUPS_UPPERCASE = true
// the part before the first dot is shown in capitals; the subject after the
// dot is renamed (subject_renames, group_from) and spelled (SUBJECTS_SPELLING);
// only what is shown changes, like display_teacher()
function display_group($names) {
	$upper = (config('GROUPS_UPPERCASE') == 'true');
	$out = array();
	foreach (explode(',', html_entity_decode($names, ENT_QUOTES, 'UTF-8')) as $name) {
		list($prefix, $subject, $number) = split_group($name);
		if ($upper) $prefix = strtoupper($prefix);
		if ($subject === NULL) $out[] = $prefix;
		else $out[] = $prefix.'.'.implode('+', array_map('subject_spelling',
			explode('+', group_subject_base($subject)))).$number;
	}
	return htmlenc(implode(',', $out));
}

// the stored names that a name typed by the user (as it is shown) can mean,
// so that '4H.wism3' finds 4h.wismp3 and '/wism' finds /wism+ (the database
// compares without case, so only renames matter here)
function stored_name_candidates($q) {
	$renames = subject_renames();
	$out = array();
	if (substr($q, 0, 1) == '/') {
		$key = strtolower(substr($q, 1));
		if (isset($renames['reverse'][$key])) $out[] = '/'.$renames['reverse'][$key][0];
		return $out;
	}
	list($prefix, $subject, $number) = split_group($q);
	if ($subject !== NULL && isset($renames['reverse'][strtolower($subject)]) &&
			$renames['reverse'][strtolower($subject)][1] != '')
		$out[] = $prefix.'.'.$renames['reverse'][strtolower($subject)][1].$number;
	return $out;
}

function capitalize_teacher($name) {
	return capitalize($name, 'PERSOON');
}

function capitalize_location($name) {
	return capitalize($name, 'LOKAAL');
}

function search_on_zid($entity_zid, $type) {
	if ($type == 'location') $where = " AND entity_type = 'LOKAAL'";
	else if ($type == 'group')
	       	$where = " AND ( entity_type = 'STAMKLAS' OR entity_type = 'LESGROEP' )";
	else fatal("impossible request to search_on_zid");

	$out = db_single_field("SELECT entity_name FROM entities JOIN entity_zids USING (entity_id) WHERE entity_zid = ?$where", $entity_zid);
	if (!$out) fatal("entity with entity_zid = $entity_zid of type $type not found");
	return $out;
}

function search_location_on_zid($entity_zid) {
	return search_on_zid($entity_zid, 'location');
}

function search_group_on_zid($entity_zid) {
	return search_on_zid($entity_zid, 'group');
}

function search_teacher($entity_name) {
	return db_get_entity_id(capitalize_teacher($entity_name), 'PERSOON');
}

function search_subject($entity_name) {
	return db_get_entity_id('/'.capitalize_subject($entity_name), 'VAK');
}

// names are only unique per entity_type (a room and a group can both be
// called '#uit'), so always look up a name together with its type(s)
function search_on_name_typed($entity_name, $types) {
	$out = db_single_field("SELECT entity_id FROM entities WHERE entity_name = ? ".
		"AND FIND_IN_SET(entity_type, ?)", $entity_name, $types);
	if (!$out) fatal("entity with name $entity_name and type $types not found");
	return $out;
}

function search_group_on_name($entity_name) {
	return search_on_name_typed($entity_name, 'STAMKLAS,LESGROEP');
}

function search_location_on_name($entity_name) {
	return search_on_name_typed($entity_name, 'LOKAAL');
}

// a student in the appointments that is not (or no longer) in the users of
// Zermelo (e.g. removed from the school): kept as an invisible PERSOON (not
// in the lists, no names) instead of failing the update; update_user()
// makes him visible again if he comes back
function search_student_on_name($entity_name) {
	$id = db_single_field("SELECT entity_id FROM entities WHERE entity_name = ? AND entity_type = 'PERSOON'",
		$entity_name);
	if ($id) return $id;
	$id = db_get_entity_id($entity_name, 'PERSOON');
	db_exec('UPDATE entities SET entity_visible = 0 WHERE entity_id = ?', $id);
	$user_id = db_get_id('user_id', 'users', 'entity_id', $id);
	db_exec(<<<EOQ
		UPDATE users SET firstName = '', prefix = '', lastName = '', isStudent = 1, isEmployee = 0,
			isFamilyMember = 0, isSchoolScheduler = 0, isSchoolLeader = 0, isStudentAdministrator = 0,
			isTeamLeader = 0, isSectionLeader = 0, isMentor = 0, isParentTeacherNightScheduler = 0,
			isDean = 0
		WHERE user_id = ?
		EOQ, $user_id);
	echo("student $entity_name is not in the users of Zermelo: kept as an invisible user (entity_id=$id)\n");
	return $id;
}

function db_get_text_id($text) {
	if ($text === NULL) $text = '';
	return db_get_id('text_id', 'texts', 'text', $text);
}

function db_get_egrp_id($entities, $search_func) {
	$egrp_id = db_get_id('egrp_id', 'egrps', 'egrp', $entities);

	$count = 0;
	if ($entities) foreach (array_map($search_func, explode(',', $entities)) as $entity_id) {
		$count++;
		db_exec('INSERT IGNORE INTO entities2egrps ( entity_id, egrp_id ) VALUES ( ?, ? )',
                        $entity_id, $egrp_id);
	}

	db_exec('UPDATE egrps SET egrp_count = ? WHERE egrp_id = ?', $count, $egrp_id);

	return $egrp_id;
}
 
function functionalsort($array) {
	sort($array);
	return $array;
}

function get_weeks_to_update($past = false) {
	if (!$past) {
		// now + maandag - vrijdag eind van het 9e uur (16:50 op het ovc)
		$offset = $_SERVER['REQUEST_TIME'] + 2*24*60*60 + (10 + 7*60)*60;
		$current_week = date('W', $offset);
		$current_year = date('o', $offset);
		$future = " AND ( year > $current_year OR ( year = $current_year AND week >= $current_week ) )";
	} else $future = '';
	if (config('RESPECT_HOLIDAYS') == 'true') {
		$respect_holidays = ' AND ( ma OR di OR wo OR do OR vr )';
	} else $respect_holidays = '';

	return db_all_assoc(<<<EOQ
		SELECT week_id, year, week, sisy_id, sisy_project, sisy_zid,
			UNIX_TIMESTAMP(monday_timestamp) monday_unix_timestamp,
			ma, di, wo, do, vr
		FROM weeks
		JOIN sisys USING (sisy_id)
		WHERE sisy_archived != 1 AND employeeCanViewProjectSchedules = 1$future$respect_holidays
		ORDER BY year, week, sisy_id
		EOQ);
}

function schedule_open($rooster_id) {
	$rooster_ok = $rooster_id?db_single_field(
		'SELECT rooster_ok FROM roosters WHERE rooster_id = ?', $rooster_id):1;
	return !$rooster_ok;
}

function participations_open($pversion_id) {
	$participations_ok = $pversion_id?db_single_field(
		'SELECT pversion_ok FROM pversions WHERE pversion_id = ?', $pversion_id):1;
	return !$participations_ok;
}

// this function will fail if the 'appointments' lock is not held
function update_appointments_in_week($week) {
	lock_renew('appointments', 'updating appointments in '.$week['sisy_project'].' '.
		$week['week'].' (week_id='.$week['week_id'].')');

	// we need these fields from the API
	$fields = array(
		'id', 'appointmentInstance', 'startTimeSlot', 'endTimeSlot', 'start',
		'end', 'branchOfSchool', 'type', 'subjects', 'teachers', 'groupsInDepartments',
		'locationsOfBranch', 'cancelled', 'valid', 'new', 'hidden', 'created', 'students',
		'lastModified', 'appointmentLastModified', 'schedulerRemark');
	// fields that describe the change, they are documented as supported, but
	// if the portal refuses one of them, it can be removed in the config table
	foreach (explode(',', config('APPOINTMENT_EXTRA_FIELDS')) as $extra)
		if (trim($extra) != '') $fields[] = trim($extra);

	$start = $week['monday_unix_timestamp'];
	$end = $start + 7*24*60*60;

	$week_last_sync = time(); // record the time that the sync started

	// an unfinished last version can only be left behind by a run from before
	// we used transactions, clean it up so that it can be done again
	cleanup_unfinished_rooster_version($week['week_id']);
	cleanup_unfinished_pversion($week['week_id']);

	$roosters = db_all_assoc_rekey(<<<EOQ
		SELECT rooster_id, UNIX_TIMESTAMP(rooster_lastModified) lastModified, rooster_ok ok
		FROM roosters
		WHERE week_id = ?
		ORDER BY rooster_id
		EOQ, $week['week_id']);

	$pversions = db_all_assoc_rekey(<<<EOQ
		SELECT pversion_id, UNIX_TIMESTAMP(pversion_lastModified) lastModified, pversion_ok ok
		FROM pversions
		WHERE week_id = ?
		ORDER BY pversion_id
		EOQ, $week['week_id']);

	$rooster_id = 0;
	$rooster_version = 0;
	$last_ok_rooster_version = 0;
	$rooster_versions = array();
	$rooster_modifiedSince = NULL;
	foreach ($roosters as $id => $rooster) {
		$rooster_version++;
		if ($last_ok_rooster_version + 1 == $rooster_version && $rooster['ok']) {
			$last_ok_rooster_version++;
			$rooster_modifiedSince = $rooster['lastModified'];
			$rooster_id = $id;
		}
		$rooster_versions[$rooster_version] = $id;
	}

	if ($last_ok_rooster_version != $rooster_version) {
		fatal("rooster broken..., last_ok_rooster_version ($last_ok_rooster_version) != ".
			"rooster_version ($rooster_version) (week_id={$week['week_id']}, rooster_id={$rooster_versions[$rooster_version]})");
		// all roosters after the bad one must be removed in reverse (log_id DESC)
		// order, and an update must be started from the last good version
		// this can happen if the update is interrupted (but then only the last version
		// will be not ok)
	}

	// every version must have changed something: a log row created or deleted
	// (a version can consist of only hidden appointments, then it only deletes)
	$highest_version_in_log = db_single_field(<<<EOQ
		SELECT GREATEST(IFNULL(MAX(rooster_version_created), 0),
			IFNULL(MAX(NULLIF(rooster_version_deleted, 2147483647)), 0))
		FROM log WHERE week_id = ?
		EOQ, $week['week_id']);

	if ($highest_version_in_log != $rooster_version) {
		fatal("highest version found in log is $highest_version_in_log, ".
			"while the current version of the schedule is $rooster_version (week_id={$week['week_id']})");
	}

	$pversion_id = 0;
	$participations_version = 0;
	$last_ok_participations_version = 0;
	$participations_versions= array();
	$participations_modifiedSince = NULL;
	foreach ($pversions as $id => $pversion) {
		$participations_version++;
		if ($last_ok_participations_version +1 == $participations_version && $pversion['ok']) {
			$last_ok_participations_version++;
			$participations_modifiedSince = $pversion['lastModified'];
			$pversion_id = $id;
		}
		$participations_versions[$participations_version] = $id;
	}
	
	if ($last_ok_participations_version != $participations_version) {
		fatal("participations broken..., last_ok_participations_version ".
			"($last_ok_participations_version) != ".
			"participations_version ($participations_version) (week_id={$week['week_id']}, pversion_id={$participations_versions[$participations_version]})");
	}

	$highest_version_in_participations = db_single_field(
		'SELECT MAX(participations_version_created) FROM participations WHERE week_id = ?',
		$week['week_id']);

	if ($highest_version_in_participations != $participations_version) {
		fatal("highest version found in participations is ".
			"$highest_version_in_participations, while the current version of the ".
			"participations is $participations_version (week_id={$week['week_id']})");
	}

	// both are the highest lastModified that we have seen in a previous run
	// (pversion_lastModified is lastModified, rooster_lastModified is
	// appointmentLastModified), everything up to the highest one has been seen
	$modifiedSince = max($participations_modifiedSince, $rooster_modifiedSince);

	// request data, always ask the portal (the response is still written
	// to DATADIR by zportal_json(), but it is not read back: a cached
	// response would hide changes made after it was stored)
	$args = array( 'includeHidden', 'true', 'start', $start, 'end', $end,
		'fields', $fields, 'schoolInSchoolYear', $week['sisy_zid'] );
	if ($modifiedSince) {
		$args[] = 'modifiedSince';
		$args[] = $modifiedSince;
	}
	$json = zportal_vGET_data('appointments', $args);

	// merge appointments in week starts with the current $rooster_version
	// rooster_version and rooster_id are passed by reference!
	merge_appointments_in_week($json, $rooster_version, $week['week_id'],
		$rooster_id, $participations_version, $pversion_id);

	$schedule_open = schedule_open($rooster_id);
	$participations_open = participations_open($pversion_id);

	if ($schedule_open) {
		// we need to make pairs, because there is a new schedule version
		generate_pairs($week['week_id'], $rooster_version);

		// check what type of schedule we have
		$type = get_rooster_type($week['week_id'], $rooster_version);

		// and store it
		db_exec('UPDATE roosters SET rooster_type = ? WHERE rooster_id = ?',
			$type, $rooster_id);

	}

	// if new paticipations and week is complete, and rooster type is basis, generate groups
	if ($participations_open && $week['ma'] && $week['di'] &&
			$week['wo'] && $week['do'] && $week['vr']) {
		$type = db_single_field('SELECT rooster_type FROM roosters WHERE rooster_id = ?',
			$rooster_id);
		if ($type == 'basis') {
			// estimating groups is a heuristic, if it fails, the
			// schedule itself must still be stored
			db_direct('SAVEPOINT mk_estgrp');
			try {
				mk_estgrp($pversion_id, $week['sisy_id']);
			} catch (Throwable $e) {
				db_direct('ROLLBACK TO SAVEPOINT mk_estgrp');
				echo('warning: estimating groups failed in week_id='.
					$week['week_id'].': '.$e->getMessage()."\n");
			}
		}
	}

	if ($schedule_open) {
		$estgrps_id = find_optimal_estgrp_for_week($week['week_id']);
		if ($estgrps_id) {
			db_direct('SAVEPOINT couple_estgrps');
			try {
				couple_estgrps_to_rooster($rooster_id, $estgrps_id, true);
			} catch (Throwable $e) {
				db_direct('ROLLBACK TO SAVEPOINT couple_estgrps');
				echo('warning: coupling groups failed in week_id='.
					$week['week_id'].': '.$e->getMessage()."\n");
			}
		}
	}

	if (!$schedule_open && !$participations_open) {
		// no updates to schedule and participations
		db_exec('UPDATE weeks SET week_last_sync = FROM_UNIXTIME( ? ) WHERE week_id = ?',
			$week_last_sync, $week['week_id']);
	} else if (!$participations_open && $schedule_open) {
		// only update to schedule
		db_exec(<<<EOQ
			UPDATE roosters JOIN weeks USING (week_id)
			SET rooster_ok = 1, week_last_sync = FROM_UNIXTIME( ? )
			WHERE rooster_id = ?
			EOQ, $week_last_sync, $rooster_id);
	} else if ($participations_open && !$schedule_open) {
		// only update to participations
		db_exec(<<<EOQ
			UPDATE pversions JOIN weeks USING (week_id)
			SET pversion_ok = 1, week_last_sync = FROM_UNIXTIME( ? )
			WHERE pversion_id = ?
			EOQ, $week_last_sync, $pversion_id);
	} else { // both have been updated
		db_exec(<<<EOQ
			UPDATE weeks
			JOIN pversions USING (week_id)
			JOIN roosters USING (week_id)
			SET pversion_ok = 1, rooster_ok = 1, week_last_sync = FROM_UNIXTIME( ? )
			WHERE pversion_id = ? AND rooster_id = ?
			EOQ, $week_last_sync, $pversion_id, $rooster_id);
	}
}

// remove the last (unfinished) version of the schedule of a week:
// delete all rows introduced in this version, undelete all rows
// deleted in this version and remove the version itself
function cleanup_rooster_version($rooster_id) {
	$rooster = db_single_row('SELECT * FROM roosters WHERE rooster_id = ?', $rooster_id);
	if (!$rooster) fatal("rooster_id=$rooster_id not found");
	if ($rooster['rooster_ok']) fatal("rooster_id=$rooster_id is ok, refusing to clean it up");

	$week_id = $rooster['week_id'];
	$info = db_single_row(<<<EOQ
		SELECT COUNT(rooster_id) version, MAX(rooster_id) rooster_id
		FROM roosters WHERE week_id = ?
		EOQ, $week_id);
	if ($info['rooster_id'] != $rooster_id)
		fatal("rooster_id=$rooster_id is not the last version of week_id=$week_id");
	$version = $info['version'];

	echo("cleaning up unfinished schedule version $version (rooster_id=$rooster_id, week_id=$week_id)\n");

	db_exec('DELETE FROM log WHERE week_id = ? AND rooster_version_created = ?', $week_id, $version);
	db_exec(<<<EOQ
		UPDATE log SET rooster_version_deleted = 2147483647
		WHERE week_id = ? AND rooster_version_deleted = ?
		EOQ, $week_id, $version);
	db_exec('DELETE FROM pairs WHERE week_id = ? AND rooster_version_created = ?', $week_id, $version);
	db_exec(<<<EOQ
		UPDATE pairs SET rooster_version_deleted = 2147483647
		WHERE week_id = ? AND rooster_version_deleted = ?
		EOQ, $week_id, $version);
	db_exec('DELETE FROM roosters WHERE rooster_id = ?', $rooster_id);
}

function cleanup_pversion($pversion_id) {
	$pversion = db_single_row('SELECT * FROM pversions WHERE pversion_id = ?', $pversion_id);
	if (!$pversion) fatal("pversion_id=$pversion_id not found");
	if ($pversion['pversion_ok']) fatal("pversion_id=$pversion_id is ok, refusing to clean it up");

	$week_id = $pversion['week_id'];
	$info = db_single_row(<<<EOQ
		SELECT COUNT(pversion_id) version, MAX(pversion_id) pversion_id
		FROM pversions WHERE week_id = ?
		EOQ, $week_id);
	if ($info['pversion_id'] != $pversion_id)
		fatal("pversion_id=$pversion_id is not the last version of week_id=$week_id");
	$version = $info['version'];

	echo("cleaning up unfinished participations version $version (pversion_id=$pversion_id, week_id=$week_id)\n");

	db_exec(<<<EOQ
		DELETE FROM participations
		WHERE week_id = ? AND participations_version_created = ?
		EOQ, $week_id, $version);
	db_exec(<<<EOQ
		UPDATE participations SET participations_version_deleted = 2147483647
		WHERE week_id = ? AND participations_version_deleted = ?
		EOQ, $week_id, $version);

	// estimated groups made from this version
	$estgrps_id = db_single_field('SELECT estgrps_id FROM estgrps WHERE pversion_id = ?', $pversion_id);
	if ($estgrps_id) delete_estgrps($estgrps_id);

	db_exec('DELETE FROM pversions WHERE pversion_id = ?', $pversion_id);
}

// remove a set of estimated groups and everything made from it, the
// schedule versions that used it get no estimated groups (estgrps_id NULL)
// returns the rooster_ids that used it
function delete_estgrps($estgrps_id) {
	$rooster_ids = db_single_field(
		'SELECT GROUP_CONCAT(rooster_id) FROM roosters WHERE estgrps_id = ?', $estgrps_id);
	db_exec("UPDATE roosters SET estgrps_id = NULL, estgrps_comment = '' WHERE estgrps_id = ?",
		$estgrps_id);
	db_exec('DELETE FROM egrps2appointments WHERE estgrps_id = ?', $estgrps_id);
	db_exec('DELETE FROM estgrp2bad WHERE estgrps_id = ?', $estgrps_id);
	db_exec('DELETE FROM estgrp2ppl WHERE estgrps_id = ?', $estgrps_id);
	db_exec('DELETE FROM estgrps WHERE estgrps_id = ?', $estgrps_id);
	return $rooster_ids ? explode(',', $rooster_ids) : array();
}

function cleanup_unfinished_rooster_version($week_id) {
	$last = db_single_row(<<<EOQ
		SELECT rooster_id, rooster_ok FROM roosters WHERE week_id = ?
		ORDER BY rooster_id DESC
		EOQ, $week_id);
	if ($last && !$last['rooster_ok']) cleanup_rooster_version($last['rooster_id']);
}

function cleanup_unfinished_pversion($week_id) {
	$last = db_single_row(<<<EOQ
		SELECT pversion_id, pversion_ok FROM pversions WHERE week_id = ?
		ORDER BY pversion_id DESC
		EOQ, $week_id);
	if ($last && !$last['pversion_ok']) cleanup_pversion($last['pversion_id']);
}

// do the tables of the versioned real groups (courses.php) exist?
function course_versions_exist() {
	static $exist = NULL;
	if ($exist === NULL) $exist = (bool)db_single_field(<<<EOQ
		SELECT COUNT(*) FROM information_schema.columns
		WHERE table_schema = DATABASE() AND table_name = 'estgrps' AND column_name = 'cversion_id'
		EOQ);
	return $exist;
}

// the version number (1, 2, ...) of a version of the real groups in its
// project (in the tables the cversion_id itself is used)
function course_version_number($cversion_id) {
	return db_single_field(<<<EOQ
		SELECT COUNT(*) FROM course_versions
		WHERE sisy_id = ( SELECT sisy_id FROM course_versions WHERE cversion_id = ? )
		AND cversion_id <= ?
		EOQ, $cversion_id, $cversion_id);
}

// couple the best estimated groups to every week of the project whose
// newest schedule has other ones (after a new version of the real groups)
function recouple_estgrps_of_sisy($sisy_id) {
	$weeks = db_all_assoc(<<<EOQ
		SELECT r.week_id, r.estgrps_id
		FROM roosters AS r
		JOIN (
			SELECT week_id, MAX(rooster_id) rooster_id
			FROM roosters WHERE rooster_ok = 1 GROUP BY week_id
		) AS newest USING (week_id, rooster_id)
		JOIN weeks AS w ON w.week_id = r.week_id
		WHERE w.sisy_id = ?
		ORDER BY w.year, w.week
		EOQ, $sisy_id);
	$count = 0;
	foreach ($weeks as $w) {
		$best = find_optimal_estgrp_for_week($w['week_id']);
		if (!$best || $best == $w['estgrps_id']) continue;
		db_begin();
		couple_best_estgrps_to_week($w['week_id']);
		db_commit();
		$count++;
	}
	return $count;
}

// make a set of 'estimated' groups from a version of the real groups: for
// every group (lesgroep or stamklas) its students in that version (not those
// with an exemption); returns the estgrps_id
function mk_course_estgrps($cversion_id) {
	$version = course_version_number($cversion_id);
	if (!$version) fatal("cversion_id=$cversion_id does not exist");
	$sisy_id = db_single_field('SELECT sisy_id FROM course_versions WHERE cversion_id = ?', $cversion_id);

	$old = db_single_field('SELECT estgrps_id FROM estgrps WHERE cversion_id = ?', $cversion_id);
	if ($old) delete_estgrps($old);

	db_exec('INSERT INTO estgrps ( pversion_id, cversion_id ) VALUES ( NULL, ? )', $cversion_id);
	$estgrps_id = db_last_insert_id();

	$groups = db_all_assoc(<<<EOQ
		SELECT c.entity_id, GROUP_CONCAT(DISTINCT p.entity_name) students
		FROM courses AS c
		JOIN course_members AS m ON m.course_id = c.course_id
		JOIN entities AS p ON p.entity_id = m.entity_id
		WHERE c.sisy_id = ? AND c.entity_id IS NOT NULL
		AND m.member_role = 'student' AND m.involvement != 'exemption'
		AND m.member_version_created <= ? AND m.member_version_deleted > ?
		GROUP BY c.entity_id
		EOQ, $sisy_id, $cversion_id, $cversion_id);
	foreach ($groups as $g) {
		$students = explode(',', $g['students']);
		$egrp_id = db_get_egrp_id(implode(',', functionalsort($students)), 'search_student_on_name');
		db_exec('INSERT INTO estgrp2ppl ( estgrps_id, entity_id, egrp_id ) VALUES ( ?, ?, ? )',
			$estgrps_id, $g['entity_id'], $egrp_id);
	}
	echo("made estgrps_id=$estgrps_id from version $version of the real groups (".count($groups)." groups)\n");
	return $estgrps_id;
}

// find the estimated groups (made from a complete 'basis' week) that
// are most suitable for this week: the most recent ones at or before this week
// in the same schoolInSchoolYear, if there are none, the first ones after it
// couple the best set of estimated groups to the newest complete schedule
// version of a week, returns true if something was coupled
function couple_best_estgrps_to_week($week_id) {
	$rooster_id = db_single_field(
		'SELECT MAX(rooster_id) FROM roosters WHERE week_id = ? AND rooster_ok = 1', $week_id);
	if (!$rooster_id) return false;
	$estgrps_id = find_optimal_estgrp_for_week($week_id);
	if (!$estgrps_id) {
		echo("week_id=$week_id: no estimated groups available\n");
		return false;
	}
	echo("week_id=$week_id: coupling estgrps_id=$estgrps_id to rooster_id=$rooster_id\n");
	couple_estgrps_to_rooster($rooster_id, $estgrps_id);
	return true;
}

// weeks of non-archived projects whose newest complete schedule version has
// no estimated groups, while there are estimated groups in the project
// (e.g. because they were made later, from a week after it)
function weeks_without_estgrps() {
	$real_groups = course_versions_exist() ? <<<EOQ
		OR EXISTS (
			SELECT 1 FROM estgrps
			JOIN course_versions AS cv USING (cversion_id)
			WHERE cv.sisy_id = w.sisy_id
		)
		EOQ : '';
	return db_all_assoc(<<<EOQ
		SELECT r.week_id
		FROM roosters AS r
		JOIN (
			SELECT week_id, MAX(rooster_id) rooster_id
			FROM roosters WHERE rooster_ok = 1 GROUP BY week_id
		) AS newest USING (week_id, rooster_id)
		JOIN weeks AS w ON w.week_id = r.week_id
		JOIN sisys AS s ON s.sisy_id = w.sisy_id
		WHERE r.estgrps_id IS NULL AND s.sisy_archived != 1
		AND ( EXISTS (
			SELECT 1 FROM estgrps
			JOIN pversions USING (pversion_id)
			JOIN weeks AS w2 USING (week_id)
			WHERE w2.sisy_id = w.sisy_id
		)$real_groups )
		ORDER BY w.year, w.week
		EOQ);
}

function find_optimal_estgrp_for_week($week_id) {
	$info = db_single_row("SELECT sisy_id, year, week FROM weeks WHERE week_id = ?", $week_id);
	if (!$info || !$info['year'] || !$info['week']) fatal("week week_id=$week_id is broken");
	$yw = 100*$info['year'] + $info['week'];

	// the real groups from Zermelo (courses.php) win: the version that was
	// valid at the end of the week (friday), or the first one for weeks
	// before the first version
	if (course_versions_exist()) {
		$real = db_single_field(<<<EOQ
			SELECT e.estgrps_id
			FROM estgrps AS e
			JOIN course_versions AS cv USING (cversion_id)
			JOIN weeks AS w ON w.week_id = ?
			WHERE cv.sisy_id = w.sisy_id
			AND cv.cversion_created < w.monday_timestamp + INTERVAL 5 DAY
			ORDER BY cv.cversion_id DESC
			EOQ, $week_id);
		if (!$real) $real = db_single_field(<<<EOQ
			SELECT e.estgrps_id
			FROM estgrps AS e
			JOIN course_versions AS cv USING (cversion_id)
			WHERE cv.sisy_id = ?
			ORDER BY cv.cversion_id
			EOQ, $info['sisy_id']);
		if ($real) return $real;
	}

	return db_single_field(<<<EOQ
		SELECT estgrps_id
		FROM estgrps
		JOIN pversions USING (pversion_id)
		JOIN weeks USING (week_id)
		WHERE sisy_id = ? AND ma = 1 AND di = 1 AND wo = 1 AND do = 1 AND vr = 1
		ORDER BY 100*year + week <= ? DESC, ABS(100*year + week - ?), estgrps_id DESC
		EOQ, $info['sisy_id'], $yw, $yw);
}

function merge_appointments_in_week($json, &$rooster_version, $week_id,
		&$rooster_id, &$pversions_version, &$pversion_id) {
	lock_renew('appointments', 'merge '.count($json).' appointments as version '.
		$rooster_version.' in week_id='.$week_id);

	foreach ($json as $a) {
		merge_appointment_in_week($a, $rooster_version, $week_id,
			$rooster_id, $pversions_version, $pversion_id);
	}
}

function get_appointment_id($a) {
	$groupsInDepartments = dereference($a, 'groupsInDepartments');
	$locationsOfBranch = field($a, 'locationsOfBranch');

	$groups = count($groupsInDepartments)?implode(',',
		functionalsort(array_map('search_group_on_zid', $groupsInDepartments))):'';

	$subjects = implode(',',array_map('capitalize_subject',
		functionalsort(dereference($a, 'subjects'))));

	// locationsOfBranch is 'unsupported' in the new API, locations (names) is not
	if ($locationsOfBranch !== NULL) $locations = count($locationsOfBranch)?implode(',',
		functionalsort(array_map('search_location_on_zid', $locationsOfBranch))):'';
	else $locations = implode(',', functionalsort(array_map(function ($name) {
			return capitalize(htmlenc($name), 'LOKAAL'); }, field($a, 'locations', array()))));

	$teachers = implode(',',array_map('capitalize_teacher',
		functionalsort(dereference($a, 'teachers'))));

	$bos_id = db_get_id('bos_id', 'boss', 'bos_zid',
		dereference($a, 'branchOfSchool'));

	$groups_egrp_id = db_get_egrp_id($groups, 'search_group_on_name');
	$subjects_egrp_id = db_get_egrp_id($subjects, 'search_subject');
	$teachers_egrp_id = db_get_egrp_id($teachers, 'search_teacher');
	$locations_egrp_id = db_get_egrp_id($locations, 'search_location_on_name');

	$type_text_id = db_get_text_id(dereference($a, 'type'));
	$schedulerRemark_text_id = db_get_text_id(dereference($a, 'schedulerRemark'));

	$timeSlot = dereference($a, 'startTimeSlot');
	if (!$timeSlot || $timeSlot != dereference($a, 'endTimeSlot')) $timeSlot = 0;

	$start = dereference($a, 'start');
	$duration = dereference($a, 'end') - $start;

	return db_get_id_new('appointment_id', 'appointments',
		"bos_id = $bos_id", NULL,
		"type_text_id = $type_text_id", NULL,
		"groups_egrp_id = $groups_egrp_id", NULL,
		"subjects_egrp_id = $subjects_egrp_id", NULL,
		"teachers_egrp_id = $teachers_egrp_id", NULL,
		"locations_egrp_id = $locations_egrp_id", NULL,
		'groups = ?', $groups,
		'subjects = ?', $subjects,
		'teachers = ?', $teachers,
		'locations = ?', $locations,
		// day and time in PHP's timezone (not the database's) and the time as
		// a TIME string, so that the SELECT in db_get_id_new() can match it
		'appointment_day = ?', (int)date('N', $start),
		'appointment_time = ?', date('H:i:s', $start),
		'appointment_timeSlot = ?', $timeSlot,
		'appointment_duration = ?', $duration,
		"schedulerRemark_text_id = $schedulerRemark_text_id", NULL);
}

// compare the stored version of an appointment with the new one, both
// are arrays with the keys of $props (see merge_appointment_in_week())
function appointment_equal($old, $new) {
	foreach ($new as $key => $value) {
		if ((string)$old[$key] !== (string)$value) {
			echo("appointment {$old['appointment_zid']}: $key changed from ".
				"'{$old[$key]}' to '$value'\n");
			return 0;
		}
	}
	return 1; // nothing has changed
}

// get a field of an appointment that may not be available (some fields
// are 'unsupported' in the new API, or not requested), with a default
function field($a, $key, $default = NULL) {
	return array_key_exists($key, $a) ? $a[$key] : $default;
}

// is this appointment version an extra appointment (not in the basisrooster)?
// the API docs say 'new' should not be used anymore, so if it is not in the
// response, we fall back to the change information: an appointment version
// that has a change description, but where nothing changed compared to an
// original (time, location, teacher, group) is an extra appointment
// (see check_new.php to compare this with 'new' on real data)
function appointment_is_new($a) {
	if (array_key_exists('new', $a)) return $a['new'] ? 1 : 0;
	if (!field($a, 'valid', true) || field($a, 'cancelled', false)) return 0;
	if (field($a, 'changeDescription', '') == '') return 0;
	if (field($a, 'timeChanged') || field($a, 'locationChanged') ||
		field($a, 'teacherChanged') || field($a, 'groupChanged')) return 0;
	return 1;
}

// the change flags of an appointment version as a comma separated list
// (stored in a SET column)
function appointment_changed($a) {
	$changed = array();
	foreach (array('time', 'location', 'teacher', 'group') as $what)
		if (field($a, $what.'Changed')) $changed[] = $what;
	return implode(',', $changed);
}

function open_new_schedule_version_if_needed($week_id, &$rooster_id, &$rooster_version) {
	/* open a new schedule version if needed */
	if (schedule_open($rooster_id)) return;
	$lastModified = db_single_field('SELECT rooster_lastModified FROM roosters WHERE rooster_id = ?',
		$rooster_id);
	db_exec(<<<EOQ
		INSERT INTO roosters ( week_id, rooster_lastModified )
		VALUES ( ?, ? )
		EOQ, $week_id, $lastModified);
	$rooster_id = db_last_insert_id();
	$rooster_version++;
	echo("opened new schedule version $rooster_version at rooster_id = $rooster_id\n");
}

function open_new_participations_version_if_needed($week_id,
		&$pversion_id, &$participations_version) {
	/* open a new schedule version if needed */
	if (participations_open($pversion_id)) return;
	$lastModified = db_single_field(
		'SELECT pversion_lastModified FROM pversions WHERE pversion_id = ?', $pversion_id);
	db_exec(<<<EOQ
		INSERT INTO pversions ( week_id, pversion_lastModified )
		VALUES ( ?, ? )
		EOQ, $week_id, $lastModified);
	$pversion_id = db_last_insert_id();
	$participations_version++;
	echo("opened new participations version $participations_version ".
		"at pversion_id = $pversion_id\n");
}

function merge_appointment_in_week($a, &$rooster_version, $week_id, &$rooster_id,
		&$participations_version, &$pversion_id) {
	lock_renew('appointments', 'merge appointment as version '.$rooster_version.
		' in week_id='.$week_id);
	echo("id=".dereference($a, 'id').' instance='.dereference($a, 'appointmentInstance').
		' lastModified='.dereference($a, 'lastModified').' created='.
		dereference($a, 'created').' hidden='.dereference($a, 'hidden')."\n");

	/* first handle the appointment */
	$zid = dereference($a, 'id');
	$hidden = dereference($a, 'hidden');
	$appointment_lastModified = dereference($a, 'appointmentLastModified');

	// let's see if we already have this appointment
	$old_appointment = db_single_row(<<<EOQ
		SELECT log_id, rooster_version_created, appointment_id, appointment_instance_zid,
			appointment_zid, appointment_state, appointment_new,
			appointment_changed, change_text_id,
			UNIX_TIMESTAMP(appointment_created) appointment_created,
			UNIX_TIMESTAMP(appointment_lastModified) appointment_lastModified
		FROM log
		WHERE week_id = $week_id AND rooster_version_created <= $rooster_version
		AND rooster_version_deleted > $rooster_version AND appointment_zid = ?
		EOQ, $zid);

	if (!$hidden) {
		$instance_zid = dereference($a, 'appointmentInstance');
		$appointment_id = get_appointment_id($a);
		$created = dereference($a, 'created');
		$valid = dereference($a, 'valid');
		$cancelled = dereference($a, 'cancelled');
		$new = appointment_is_new($a);

		// the state says how the version must be shown, 'new' is also stored
		// separately, because an extra appointment can be cancelled or replaced
		if (!$valid) $state = 'invalid';
		else if ($cancelled) $state = 'cancelled';
		else if ($new) $state = 'new';
		else $state = 'normal';

		$props = array(
			'appointment_created' => $created,
			'appointment_id' => $appointment_id,
			'appointment_instance_zid' => $instance_zid,
			'appointment_state' => $state,
			'appointment_new' => $new,
			'appointment_changed' => appointment_changed($a),
			'change_text_id' => db_get_text_id(field($a, 'changeDescription', '')),
			'appointment_lastModified' => $appointment_lastModified);

		// if the old appointment exists and is unchanged, do nothing
		$prev_log_id = false;
		if ($old_appointment && !appointment_equal($old_appointment, $props)) {
			$prev_log_id = $old_appointment['log_id'];
		} else if (!$old_appointment) {
			$prev_log_id = NULL;
		}

		if ($prev_log_id !== false) {
			/* now we must write something to the new version of the schedule */
			open_new_schedule_version_if_needed($week_id, $rooster_id, $rooster_version);

			if ($prev_log_id) db_exec(<<<EOQ
				UPDATE log SET rooster_version_deleted = $rooster_version
				WHERE log_id = $prev_log_id
				EOQ);

			db_exec(<<<EOQ
				INSERT INTO log ( week_id, rooster_version_created, appointment_id,
					appointment_zid, appointment_instance_zid, appointment_state,
					appointment_new, appointment_changed, change_text_id,
					appointment_created, appointment_lastModified )
				VALUES ( ?, ?, ?, ?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?) )
				EOQ, $week_id, $rooster_version, $appointment_id, $zid,
				$instance_zid, $state, $new, $props['appointment_changed'],
				$props['change_text_id'], $created, $appointment_lastModified);
		}
		//else {
		//	echo("no change in appointment, do nothing, maybe some participations later\n");
		//}
	} else if ($old_appointment) {
		// we must hide an appointment, we do that like this
		open_new_schedule_version_if_needed($week_id, $rooster_id, $rooster_version);

		db_exec(<<<EOQ
			UPDATE log SET rooster_version_deleted = $rooster_version
			WHERE log_id = {$old_appointment['log_id']}
			EOQ);

	} 

	db_exec(<<<EOQ
		UPDATE roosters
		SET rooster_lastModified = FROM_UNIXTIME(?)
		WHERE rooster_id = $rooster_id AND rooster_lastModified < FROM_UNIXTIME(?)
		EOQ, $appointment_lastModified, $appointment_lastModified);

	// we don't care about hidden appointments after this, but we do
	// record that we've seen them (for modifiedSince)
	if ($hidden) {
		db_exec(<<<EOQ
			UPDATE pversions
			SET pversion_lastModified = FROM_UNIXTIME(?)
			WHERE pversion_id = ? AND pversion_lastModified < FROM_UNIXTIME(?)
			EOQ, dereference($a, 'lastModified'), $pversion_id, dereference($a, 'lastModified'));
		return;
	}

	/* now handle the participation */
	$participation_lastModified = dereference($a, 'lastModified');

	$students = implode(',', functionalsort(dereference($a, 'students')));
	$students_egrp_id = db_get_egrp_id($students, 'search_student_on_name');

	// do we already have participation data?
	$old_participation = db_single_row(<<<EOQ
		SELECT participation_id, participations_version_created, students_egrp_id
		FROM participations
		WHERE week_id = $week_id AND appointment_instance_zid = ?
		AND participations_version_created <= $participations_version
		AND participations_version_deleted > $participations_version
		EOQ, $instance_zid);
	
	if ($old_participation) {
		if (participations_open($pversion_id) && $old_participation['participations_version_created'] == $participations_version) {
			if ($students_egrp_id != $old_participation['students_egrp_id'])
				fatal("weird?!?! participation in same instance_zid is different ".
					"in same run");
		} else if ($students_egrp_id != $old_participation['students_egrp_id'])  {
			echo("overwrite obsolete participation\n");
			open_new_participations_version_if_needed($week_id,
				$pversion_id, $participations_version);
			db_exec(<<<EOQ
				UPDATE participations
				SET participations_version_deleted = $participations_version
				WHERE participation_id = {$old_participation['participation_id']}
				EOQ);
			db_exec(<<<EOQ
				INSERT INTO participations ( week_id, participation_lastModified,
					participations_version_created,
					appointment_instance_zid, students_egrp_id )
				VALUES ( ?, FROM_UNIXTIME(?), ?, ?, ? )
				EOQ, $week_id, $participation_lastModified, $participations_version,
				$instance_zid, $students_egrp_id);
		} // participation data didn't change, do nothing
	} else {
		open_new_participations_version_if_needed($week_id,
			$pversion_id, $participations_version);
		db_exec(<<<EOQ
			INSERT INTO participations ( week_id, participation_lastModified,
				participations_version_created, appointment_instance_zid,
				students_egrp_id )
			VALUES ( ?, FROM_UNIXTIME(?), ?, ?, ? )
			EOQ, $week_id, $participation_lastModified, $participations_version,
			$instance_zid, $students_egrp_id);
	}

	db_exec(<<<EOQ
		UPDATE pversions
		SET pversion_lastModified = FROM_UNIXTIME(?)
		WHERE pversion_id = ? AND pversion_lastModified < FROM_UNIXTIME(?)
		EOQ, $participation_lastModified, $pversion_id, $participation_lastModified);
}

function get_rooster_type($week_id, $rooster_version) {
	//echo("week_id=$week_id, rooster_version=$rooster_version\n");
	$bool = db_single_field(<<<EOQ
		SELECT BIT_OR(appointment_state != 'normal' OR appointment_new)
		FROM log
		WHERE week_id = ? AND rooster_version_created <= ? AND rooster_version_deleted > ?
		EOQ, $week_id, $rooster_version, $rooster_version);
	if ($bool) return 'week';
	else return 'basis';
}

function mk_estgrp($pversion_id, $sisy_id) {
	$pversion_info = db_single_row(<<<EOQ
		SELECT week_id, COUNT(pversion_id) participations_version, MAX(pversion_id) last_pversion_id
		FROM pversions
		JOIN weeks USING (week_id)
		WHERE sisy_id = ?
		AND week_id = ( SELECT week_id FROM pversions WHERE pversion_id = ? )
		EOQ, $sisy_id, $pversion_id);
	// this is called while the newest version is still open (not ok), that is
	// fine, because the whole update of the week is one transaction
	if (!$pversion_info['week_id'] || $pversion_info['last_pversion_id'] != $pversion_id)
		fatal("something wrong with pversion_id=$pversion_id");

	print_r($pversion_info);

	db_exec('INSERT INTO estgrps ( pversion_id ) VALUES ( ? )', $pversion_id);
	$estgrps_id = db_last_insert_id();

	$week_id = $pversion_info['week_id'];
	$participations_version = $pversion_info['participations_version'];
	echo("source: week_id = $week_id, participations_version = $participations_version\n");

	$boss_infos = db_all_assoc_rekey(<<<EOQ
		SELECT * FROM boss
		JOIN sisys USING (sisy_id)
		WHERE sisy_id = ?
		EOQ, $sisy_id);

	if (count($boss_infos) == 0) fatal("geen branchofschool gevonden in sisy_id=$sisy_id\n");

	foreach ($boss_infos as $boss) {
		echo("estimiating groups in:\n");
		print_r($boss);
		mk_estgrp_in_bos($estgrps_id, $week_id,
			$participations_version, $boss['bos_id'], $sisy_id);

	}
}

function mk_estgrp_in_bos($estgrps_id, $week_id, $participations_version, $bos_id, $sisy_id) {
	echo("estgrp_id=$estgrps_id, week_id=$week_id, ".
		"participations_version=$participations_version, bos_id=$bos_id, sisy_id=$sisy_id\n");

	$groups = db_all_assoc_rekey(<<<EOQ
		SELECT entities.entity_id, entities.entity_name,
			entities.entity_type, parent_entity_id,
			categories.entity_name categorie_name
		FROM entity_zids
		JOIN entities USING (entity_id)
		JOIN entities AS categories ON categories.entity_id = parent_entity_id
		WHERE sisy_id = ? AND bos_id = ?
		AND ( entities.entity_type = 'STAMKLAS' OR entities.entity_type = 'LESGROEP' )
		AND entities.entity_visible = 1
		EOQ, $sisy_id, $bos_id);

	$students = array();
	$students2category = array();
	foreach ($groups as $entity_id => $entity_info) {
		echo("researching {$entity_info['entity_name']}\n");
		//$students[$entity_id]
		$info = db_single_row(<<<EOQ
			SELECT groups2egrps.entity_id, GROUP_CONCAT(DISTINCT student.entity_name
				ORDER BY student.entity_name) AS lln, egrp_count,
				GROUP_CONCAT(DISTINCT CONCAT(category.entity_name, ',',
					grp.entity_name) SEPARATOR ';') aux,
				groups.egrp, groups.egrp_id
			FROM participations
			JOIN log USING (week_id, appointment_instance_zid)
			JOIN appointments USING (appointment_id)
			JOIN egrps AS groups ON groups.egrp_id = groups_egrp_id
			JOIN entities2egrps AS groups2egrps USING (egrp_id)
			JOIN entities2egrps AS aux2egrps USING (egrp_id)
			JOIN entities AS grp ON grp.entity_id = aux2egrps.entity_id
			JOIN entity_zids ON appointments.bos_id = entity_zids.bos_id
			AND entity_zids.sisy_id = $sisy_id AND entity_zids.entity_id = grp.entity_id
			JOIN entities AS category ON entity_zids.parent_entity_id = category.entity_id
			JOIN entities2egrps AS students ON students.egrp_id = students_egrp_id
			JOIN entities AS student ON student.entity_id = students.entity_id
			WHERE week_id = $week_id AND appointments.bos_id = $bos_id
			AND log.rooster_version_deleted = 2147483647
			AND participations_version_created <= $participations_version
			AND participations_version_deleted > $participations_version
			AND groups2egrps.entity_id = $entity_id AND egrp_count >= 1
			GROUP BY groups.egrp_id
			EOQ);

		if (!$info) continue;

		$aux = explode(';', $info['aux']);
		$new_aux = array();
		foreach ($aux as $stuff) {
			$stuff = explode(',', $stuff);
			if (!isset($new_aux[$stuff[0]])) $new_aux[$stuff[0]] = array();
			$new_aux[$stuff[0]][] = $stuff[1];
		}
		$info['aux'] = $new_aux;
		$students[$entity_id] = $info;

		$categories = db_single_field(<<<EOQ
			SELECT GROUP_CONCAT(DISTINCT entity_name)
			FROM egrps
			JOIN entities2egrps USING (egrp_id)
			JOIN entity_zids USING (entity_id)
			JOIN entities ON entities.entity_id = entity_zids.parent_entity_id
			WHERE egrp_id = {$info['egrp_id']} AND bos_id = ? AND sisy_id = ?
			EOQ, $bos_id, $sisy_id);

		if ($categories == '') continue;

		$categories = explode(',', $categories);
		if (count($categories) > 1) continue;
		$category = $categories[0];

		if (!$info['lln']) continue;

		if ($entity_info['entity_type'] == 'STAMKLAS') $addition = 10;
		else $addition = 1;

		foreach (explode(',', $info['lln']) as $ll) {
			if (isset($students2category[$ll])) {
				if (!isset($students2category[$ll][$category])) {
					$students2category[$ll][$category] = $addition;
				} else $students2category[$ll][$category] += $addition;
			} else {
				$students2category[$ll] = array();
				$students2category[$ll][$category] = $addition;
			}
		}
	}

	foreach ($students2category as $student => $categories) {
		$keys = array_keys($categories);
		if (count($keys) == 1) $students2category[$student] = $keys[0];
		else {
			$max = max($categories);
			$students2category[$student] = array_search($max, $categories);
		}
	}

	//print_r($students2category);
	// first: do all the simple cases
	foreach ($students as $entity_id => $info) {
		if ($info['egrp_count'] > 1) continue;
		echo("group {$info['egrp']} success in first round\n");
		$egrp_id = db_get_egrp_id($info['lln'], 'search_student_on_name');
		db_exec(<<<EOQ
			INSERT INTO estgrp2ppl ( estgrps_id, entity_id, egrp_id )
			VALUES ( $estgrps_id, $entity_id, $egrp_id )
			EOQ);
		unset($students[$entity_id]);
	}

	echo("resterend\n");

	foreach ($students as $entity_id => $info) {
		// put students in all groups corresponding with their category
		//echo("entity_id=$entity_id\n");
		//print_r($info);
		//print_r($groups[$entity_id]);
		$cat = $groups[$entity_id]['categorie_name'];
		if (!isset($info['aux'][$cat]) || count($info['aux'][$cat]) > 1) continue;
		//exit;
		if (!$info['lln']) continue;
		$list = array();
		foreach (explode(',', $info['lln']) as $ll) {
			if (isset($students2category[$ll]) &&
					$students2category[$ll] == $groups[$entity_id]['categorie_name']) {
				$list[] = $ll;
			}
		}
		$list = implode(',', functionalsort($list));
		$egrp_id = db_get_egrp_id($list, 'search_student_on_name');
		db_exec(<<<EOQ
			INSERT INTO estgrp2ppl ( estgrps_id, entity_id, egrp_id )
			VALUES ( $estgrps_id, $entity_id, $egrp_id )
			EOQ);

		unset($students[$entity_id]);
	}

	echo("resterend\n");
	foreach ($students as $entity_id => $info) {
		echo("entity_id=$entity_id\n");
		if (!$info['lln']) continue;
		print_r($info);
		print_r($groups[$entity_id]);
		if (!isset($info['aux'][$groups[$entity_id]['categorie_name']])) continue;
		$todeal = $info['aux'][$groups[$entity_id]['categorie_name']];
		print_r($todeal);
		$infos = array();
		foreach ($todeal as $idx => $name) {
			echo("name=$name\n");
			if (!preg_match('/(.+)\.(.+)/', $name, $infos[$idx])) 
				fatal("unhappy group has no dot");
		}
		print_r($infos);
		$newname = $infos[0][1];
		$separator = '.';
		foreach ($infos as $match) {
			$newname .= $separator.$match[2];
			$separator = '+';
		}
		echo($newname."\n");
		$list = array();
		foreach (explode(',', $info['lln']) as $ll) {
			if (isset($students2category[$ll]) &&
					$students2category[$ll] == $groups[$entity_id]['categorie_name']) {
				$list[] = $ll;
			}
		}
		$old_entity_id = $entity_id;
		$entity_id = db_get_entity_id($newname, 'LESGROEP');
		$list = implode(',', functionalsort($list));
		$egrp_id = db_get_egrp_id($list, 'search_student_on_name');
		$estgrp2ppl_id = db_get_id('estgrp2ppl_id', 'estgrp2ppl', 'estgrps_id', $estgrps_id,
			'entity_id', $entity_id, 'egrp_id', $egrp_id);
		
		db_exec(<<<EOQ
			INSERT INTO estgrp2bad ( estgrps_id, entity_id, estgrp2ppl_id )
			VALUES ( $estgrps_id, $old_entity_id, $estgrp2ppl_id )
			EOQ);
		/*
		db_exec(<<<EOQ
			INSERT IGNORE INTO estgrp2ppl ( estgrps_id, entity_id, egrp_id )
			VALUES ( $estgrps_id, $entity_id, $egrp_id )
			EOQ);
		 */
	}
}

function couple_estgrps_to_rooster($rooster_id, $estgrps_id, $allow_unfinalized_rooster = false) {
	$estgrps = db_single_row("SELECT * FROM estgrps LEFT JOIN pversions USING (pversion_id) WHERE estgrps_id = ?", $estgrps_id);
	if (!$estgrps) fatal("unknown etsgrps");
	$rooster = db_single_row('SELECT * FROM roosters WHERE rooster_id = ?', $rooster_id);
	if (!$rooster) fatal("unknown rooster");

	// groups from the real groups (courses.php) have no participations of a
	// week: the students of every appointment come from estgrp2ppl only
	$real = ($estgrps['pversion_id'] === NULL);

	if (!$real) $participations_version_info = db_single_row(<<<EOQ
		SELECT COUNT(pversion_id) version, BIT_AND(pversion_ok) ok
		FROM pversions WHERE pversion_id <= ? AND week_id = {$estgrps['week_id']}
		EOQ, $estgrps['pversion_id']);
	if (!$real) {
		if ($participations_version_info['version'] == 0) fatal("pversion not found");
		$participations_version = $participations_version_info['version'];
		if (!$participations_version_info['ok'] && !$allow_unfinalized_rooster)
			fatal("pversion broken");
	}

	$rooster_version_info = db_single_row(<<<EOQ
		SELECT COUNT(rooster_id) version, BIT_AND(rooster_ok) ok
		FROM roosters WHERE rooster_id <= ? AND week_id = {$rooster['week_id']}
		EOQ, $rooster_id);

	if ($rooster_version_info['version'] == 0) fatal("rooster not found");
	$rooster_version = $rooster_version_info['version'];
	if (!$rooster_version_info['ok'] && !$allow_unfinalized_rooster) fatal('rooster broken');

	$groupsstudents = $real ? array() : db_all_assoc_rekey(<<<EOQ
		SELECT groups_egrp_id, students_egrp_id FROM participations
		JOIN log USING (appointment_instance_zid, week_id)
		JOIN appointments USING (appointment_id)
		WHERE log.rooster_version_deleted = 2147483647
		AND participations_version_created <= $participations_version
		AND participations_version_deleted > $participations_version
		AND week_id = {$estgrps['week_id']}
		EOQ);

	//print_r($groupsstudents);
	// now link this information to all appointments in rooster_id 

	$empty_egrp_id = db_get_id('egrp_id', 'egrps', 'egrp', '');


	$appointments = db_all_assoc(<<<EOQ
		SELECT * FROM log
		JOIN appointments USING (appointment_id)
		WHERE rooster_version_created <= $rooster_version
		AND rooster_version_deleted > $rooster_version
		AND week_id = {$rooster['week_id']}
		EOQ);

	$missing = array();
	$made = array();	// groups_egrp_id => students egrp_id (made once per coupling)
	foreach ($appointments as $appointment) {
		if (isset($made[$appointment['groups_egrp_id']])) {
			db_exec(<<<EOQ
				INSERT IGNORE INTO egrps2appointments
					( estgrps_id, appointment_id, egrp_id )
				VALUES ( ?, ?, ? )
				EOQ, $estgrps_id, $appointment['appointment_id'],
				$made[$appointment['groups_egrp_id']]);
		} else if (isset($groupsstudents[$appointment['groups_egrp_id']])) {
			db_exec(<<<EOQ
				INSERT IGNORE INTO egrps2appointments
					( estgrps_id, appointment_id, egrp_id )
				VALUES ( ?, ?, ? )
				EOQ, $estgrps_id,
				$appointment['appointment_id'],
				$groupsstudents[$appointment['groups_egrp_id']]);
		} else {
			//echo($appointment['groups_egrp_id'].' '.$appointment['groups']."\n");
			// no, so we have to create the group ourselves
			$groups = db_single_field(<<<EOQ
				SELECT GROUP_CONCAT(entity_id) FROM entities2egrps WHERE egrp_id = ?
				EOQ, $appointment['groups_egrp_id']);
			// appointments without groups (meetings, activities): no students
			$groups = $groups ? explode(',', $groups) : array();
			$students = array();
			foreach ($groups as $group) {
				$lln = db_single_field(<<<EOQ
					SELECT egrp
					FROM estgrp2ppl
					JOIN egrps USING (egrp_id)
					WHERE estgrps_id = ? AND entity_id = ?
					EOQ, $estgrps_id, $group);
				if ($lln === NULL || $lln === false) {
					$group_name = db_single_field("SELECT entity_name FROM entities WHERE entity_id = ?", $group);
					if (!isset($missing[$group_name]))
						echo("group $group_name not found\n");
					$missing[$group_name] = 1;
					continue;
				}
				if ($lln) foreach (explode(',', $lln) as $ll) {
					$students[$ll] = 1;
				}
			}	
			if (count($students) == 0) {
				/* storing empty group, because we don't have any data */
				$made[$appointment['groups_egrp_id']] = $empty_egrp_id;
				db_exec(<<<EOQ
					INSERT IGNORE INTO egrps2appointments
						( estgrps_id, appointment_id, egrp_id )
					VALUES ( ?, ?, ? )
					EOQ, $estgrps_id,
					$appointment['appointment_id'], $empty_egrp_id);
			} else {
				$lln = array();
				foreach ($students as $ll => $value) {
					$lln[] = $ll;
				}
				$lln = implode(',', functionalsort($lln));
				$egrp_id = db_get_egrp_id($lln, 'search_student_on_name');
				$made[$appointment['groups_egrp_id']] = $egrp_id;
				db_exec(<<<EOQ
					INSERT IGNORE INTO egrps2appointments
						( estgrps_id, appointment_id, egrp_id )
					VALUES ( ?, ?, ? )
					EOQ, $estgrps_id,
					$appointment['appointment_id'], $egrp_id);
			}
		}
	}
	$missing = array_keys($missing);
	//print_r($missing);
	$missing = implode(',', functionalsort($missing));
	if ($missing) $missing = 'Informatie over de groepen '.$missing.' is niet beschikbaar.';
	//echo("rooster_id=$rooster_id\n");
	db_exec('UPDATE roosters SET estgrps_id = ?, estgrps_comment = ? WHERE rooster_id = ?',
		$estgrps_id, $missing, $rooster_id);
	//print_r($appointments);
	//echo("empty_egrp_id=$empty_egrp_id\n");
	
}
?>
