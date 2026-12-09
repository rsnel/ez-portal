<?php
// the schedule as JSON, for programs, widgets and apps
//
//   json.php?q=snel&wk=50&bw=w&dy=3
//   json.php?weeks                       the weeks that can be asked for
//
// q, wk, bw: like index.php (default: your own schedule, this week, the
// weekrooster); dy=1..5 only that day; access: the cookie, or key=... (the
// key of the persoonlijke link to the calendar, see index.php)
//
// {"week": {"year", "week", "monday", "project"}, "bw", "entity": {"type",
//  "name"}, "versions": {...}, "lessons": [{"date", "day", "start", "end",
//  "period", "groups", "subjects", "teachers", "locations", "status",
//  "comment", "change", "enrollment", "summary", "zid", "appointment"}]}
// status: "" (normal), uitval, extra, verplaatstnaar, gewijzigd, verplaatstvan
// enrollment: "" or inschrijvinggewijzigd, uitgeschreven, ingeschreven

require_once('common.php');
require_once('schedule.php');

function json_out($data, $code = 200) {
	http_response_code($code);
	header('Content-Type: application/json; charset=UTF-8');
	header('Access-Control-Allow-Origin: *');
	echo(json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)."\n");
	exit;
}

$access_info = feed_access_info();
if (!$access_info) json_out(array('error' => 'geen toegang: cookie of key nodig'), 403);

$weeks = schedule_weeks();
if (!$weeks) json_out(array('error' => 'rooster nog niet ingelezen'), 503);

if (isset($_GET['weeks'])) {
	$out = array();
	foreach ($weeks as $w) if (canViewProjectSchedules($access_info, $w))
		$out[] = array('year' => (int)$w['year'], 'week' => (int)$w['week'],
			'monday' => date('Y-m-d', $w['monday_unix_timestamp']), 'project' => $w['sisy_project']);
	json_out(array('weeks' => $out));
}

$bw = (isset($_GET['bw']) && $_GET['bw'] == 'b') ? 'b' : 'w';
$default_week_id = schedule_default_week_id($weeks);
$week_id = schedule_week_id($weeks, isset($_GET['wk']) ? $_GET['wk'] : '', $default_week_id);
if (!canViewProjectSchedules($access_info, $weeks[$week_id]))
	json_out(array('error' => 'onvoldoende rechten'), 403);

$ctx = schedule_context($weeks, $week_id);
$q = isset($_GET['q']) ? trim($_GET['q']) : $access_info['entity_name'];
$ent = schedule_resolve($q);
if ($ent['type'] === '') json_out(array('error' => "\"$q\" niet gevonden"), 404);

$data = schedule_data($ent, $ctx);
schedule_globals($ent);
// links in the comments are not needed
$link_tail = '">';
$axis = project_time_axis($ctx['sisy_id']);

$dy = (isset($_GET['dy']) && in_array($_GET['dy'], array('1', '2', '3', '4', '5'), true)) ? (int)$_GET['dy'] : 0;
$lessons = array();
foreach (schedule_lessons($data, $bw, $ctx['empty_egrp_id']) as $item) {
	if ($dy && $item['day'] != $dy) continue;
	$lessons[] = schedule_item_data($item, $ctx['thismonday'], $axis);
}

$w = $weeks[$week_id];
json_out(array(
	'week' => array('year' => (int)$w['year'], 'week' => (int)$w['week'],
		'monday' => date('Y-m-d', $w['monday_unix_timestamp']), 'project' => $w['sisy_project']),
	'bw' => $bw,
	'entity' => array('type' => $ent['type'], 'name' => $ent['name']),
	'versions' => array('rooster' => (int)$ctx['rooster_version'],
		'rooster_modified' => $ctx['rooster_info']['last_modified'],
		'participations' => (int)$ctx['participations_version'],
		'last_sync' => $w['last_sync']),
	'lessons' => $lessons));
?>
