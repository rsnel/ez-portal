<?php
// the schedule as an iCalendar feed, to subscribe to in a calendar app
//
//   ical.php?key=...            your own schedule
//   ical.php?key=...&q=5v1      the schedule of something else
//
// the key (see feed_key() in schedule.php) is in the link on the schedule
// page, because a calendar app can't use the cookie; the feed has the
// weekrooster of the weeks from two weeks ago, as far as they are known;
// uitval and lessons that were moved away are in the feed as cancelled

require_once('common.php');
require_once('schedule.php');

$access_info = feed_access_info();
if (!$access_info) {
	http_response_code(403);
	header('Content-Type: text/plain; charset=UTF-8');
	echo("geen toegang: de key in de link klopt niet (meer)\n");
	exit;
}

// text in iCalendar: escape \ ; , and newlines; lines are folded at 75 octets
function ical_text($s) {
	return str_replace(array('\\', ';', ',', "\n"), array('\\\\', '\\;', '\\,', '\\n'), $s);
}
function ical_line($s) {
	$out = '';
	while (strlen($s) > 75) {
		// don't cut a UTF-8 character
		$n = 75;
		while ($n > 0 && (ord($s[$n]) & 0xC0) == 0x80) $n--;
		$out .= substr($s, 0, $n)."\r\n ";
		$s = substr($s, $n);
	}
	return $out.$s."\r\n";
}
// a time in the timezone of the school as UTC
function ical_time($date, $hhmm) {
	$t = new DateTime("$date $hhmm", new DateTimeZone(config('TIMEZONE')));
	$t->setTimezone(new DateTimeZone('UTC'));
	return $t->format('Ymd\THis\Z');
}

$weeks = schedule_weeks();
$q = isset($_GET['q']) ? trim($_GET['q']) : $access_info['entity_name'];
$from = $_SERVER['REQUEST_TIME'] - 14*24*3600;

$events = '';
$name = $q;
foreach ($weeks as $week_id => $w) {
	if ($w['monday_unix_timestamp'] + 7*24*3600 < $from) continue;
	if (!canViewProjectSchedules($access_info, $w)) continue;
	$ctx = schedule_context($weeks, $week_id);
	$ent = schedule_resolve($q);
	if ($ent['type'] === '' || $ent['type'] == '*') continue;
	$name = $ent['name'];
	$data = schedule_data($ent, $ctx);
	schedule_globals($ent);
	$link_tail = '">';
	$axis = project_time_axis($ctx['sisy_id']);
	foreach (schedule_lessons($data, 'w', $ctx['empty_egrp_id']) as $item) {
		$l = schedule_item_data($item, $ctx['thismonday'], $axis);
		$cancelled = in_array($l['status'], array('uitval', 'verplaatstnaar'));
		$summary = $l['summary'];
		if ($summary == '') $summary = implode(',', $l['subjects']);
		if ($cancelled) $summary = ($l['status'] == 'uitval' ? 'Uitval' : 'Verplaatst').': '.$summary;
		$description = array();
		if ($l['period']) $description[] = $l['period'].'e uur';
		if ($l['comment'] != '') $description[] = $l['comment'];
		if ($l['change'] != '') $description[] = $l['change'];
		$events .= "BEGIN:VEVENT\r\n".
			ical_line('UID:'.$l['appointment'].'-'.$l['zid'].'-'.$item['id'].'@'.$_SERVER['EZ_PORTAL_INSTITUTION'].'.ez-portal').
			'DTSTAMP:'.gmdate('Ymd\THis\Z')."\r\n".
			'DTSTART:'.ical_time($l['date'], $l['start'])."\r\n".
			'DTEND:'.ical_time($l['date'], $l['end'])."\r\n".
			ical_line('SUMMARY:'.ical_text($summary)).
			(count($l['locations']) ? ical_line('LOCATION:'.ical_text(implode(', ', $l['locations']))) : '').
			(count($description) ? ical_line('DESCRIPTION:'.ical_text(implode("\n", $description))) : '').
			($cancelled ? "STATUS:CANCELLED\r\n" : '').
			"END:VEVENT\r\n";
	}
}

header('Content-Type: text/calendar; charset=UTF-8');
header('Content-Disposition: inline; filename="rooster.ics"');
echo("BEGIN:VCALENDAR\r\nVERSION:2.0\r\nPRODID:-//ez-portal//rooster//NL\r\nCALSCALE:GREGORIAN\r\n".
	ical_line('X-WR-CALNAME:'.ical_text("Rooster $name")).
	"X-PUBLISHED-TTL:PT1H\r\nREFRESH-INTERVAL;VALUE=DURATION:PT1H\r\n".
	$events."END:VCALENDAR\r\n");
?>
