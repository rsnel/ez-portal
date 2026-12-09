<?php
// schedules next to each other: one day, a column per teacher, room, group,
// student, ... (like doclok.php of ez-roosterbord), e.g. to find a moment
// at which some colleagues are all free, or a free room
//
//   naast.php?q=snel,woll,kora&wk=50&dy=3
//   naast.php?q=lokalen          all rooms, with a list of free rooms per lesson period
//
// dy: the day (default today if it is in the week, otherwise monday), bw
// and wk like index.php

require_once('common.php');
require_once('html.php');
require_once('schedule.php');

$access_info = get_access_info();
if (!$access_info) {
	header('Location: index.php');
	exit;
}

$bw = (isset($_GET['bw']) && $_GET['bw'] == 'b') ? 'b' : 'w';
$weeks = schedule_weeks();
if (!$weeks) fatal("rooster nog niet ingelezen");
$default_week_id = schedule_default_week_id($weeks);
$default_week = $weeks[$default_week_id]['week'];
$week_id = schedule_week_id($weeks, isset($_GET['wk']) ? $_GET['wk'] : '', $default_week_id);
$safe_week = $weeks[$week_id]['week'];
if (!canViewProjectSchedules($access_info, $weeks[$week_id])) fatal('onvoldoende rechten');
$ctx = schedule_context($weeks, $week_id);
$sisy_id = $ctx['sisy_id'];
$thismonday = $ctx['thismonday'];

$now = $_SERVER['REQUEST_TIME'];
$auto_day = ($now >= $thismonday && $now < $thismonday + 5*24*3600) ? min((int)date('N', $now), 5) : 1;
$dy = (isset($_GET['dy']) && in_array($_GET['dy'], array('1', '2', '3', '4', '5'), true)) ? (int)$_GET['dy'] : $auto_day;

$q = isset($_GET['q']) ? trim($_GET['q']) : '';

// the url of this page for another day or week
function naast_url($d, $wk = NULL) {
	global $q, $bw, $safe_week, $default_week;
	if ($wk === NULL) $wk = $safe_week;
	return '?q='.urlencode($q).'&amp;bw='.$bw.'&amp;wk='.($wk == $default_week ? '' : $wk).'&amp;dy='.$d;
}
// links in the lessons go to the schedule (index.php) of the same week
$link_tail = '&amp;bw='.$bw.'&amp;wk='.($safe_week == $default_week ? '' : $safe_week).'&amp;dy='.$dy.'">';
$link_tail_tail = '';
$link_base = 'index.php';
function index_link($target, $text = NULL) {
	global $link_tail;
	return '<a href="index.php?q='.urlencode($target).$link_tail.($text !== NULL ? $text : htmlenc($target)).'</a>';
}

// the previous and next week of this week
$prev_week = NULL;
$next_week = NULL;
$last = NULL;
foreach ($weeks as $w) {
	if ($last == $safe_week) $next_week = $w['week'];
	if ($w['week'] == $safe_week) $prev_week = $last;
	$last = $w['week'];
}
$prev_href = $dy > 1 ? naast_url($dy - 1) : ($prev_week ? naast_url(5, $prev_week) : NULL);
$next_href = $dy < 5 ? naast_url($dy + 1) : ($next_week ? naast_url(1, $next_week) : NULL);

// the columns: per entity the blocks of the day
$columns = array();
$headers = array();
$notfound = array();
$rooms = false;
if (strtolower($q) == 'lokalen') {
	// all rooms: one query, the lessons are divided over the rooms
	$rooms = true;
	$list = db_all_assoc_rekey(<<<EOQ
		SELECT entity_id, entity_name
		FROM entities
		JOIN entity_zids USING (entity_id)
		WHERE entity_type = 'LOKAAL'
		AND entity_visible
		AND sisy_id = ?
		AND bos_id = ?
		ORDER BY entity_name
		EOQ, $sisy_id, $ctx['bos_id']);
	$ent = array('type' => 'LOKAAL', 'name' => implode(',', $list),
		'id' => implode(',', array_keys($list)), 'multiple' => 1);
	$items = count($list) ? schedule_lessons(schedule_data($ent, $ctx), $bw, $ctx['empty_egrp_id']) : array();
	foreach ($list as $name) {
		schedule_globals(array('type' => 'LOKAAL', 'name' => $name, 'multiple' => 0));
		$blocks = array();
		foreach ($items as $item) if ($item['day'] == $dy &&
				in_array(strtolower($name), explode(',', strtolower($item['les']['f_locations']))))
			$blocks[] = schedule_block($item, $bw) + array('item' => $item);
		$columns[$name] = $blocks;
		$headers[] = index_link($name);
	}
} else foreach (array_unique(array_filter(array_map('trim', explode(',', $q)), 'strlen')) as $name) {
	$ent = schedule_resolve($name);
	if ($ent['type'] === '' || $ent['type'] == '*') {
		$notfound[] = $name;
		continue;
	}
	$items = schedule_lessons(schedule_data($ent, $ctx), $bw, $ctx['empty_egrp_id']);
	schedule_globals($ent);
	$blocks = array();
	foreach ($items as $item) if ($item['day'] == $dy) $blocks[] = schedule_block($item, $bw) + array('item' => $item);
	$columns[$ent['name']] = $blocks;
	if ($ent['type'] == 'PERSOON' && $ent['isWhat']['isEmployee']) $shown = display_teacher($ent['name']);
	else if ($ent['type'] == 'LESGROEP' || $ent['type'] == 'STAMKLAS' || $ent['type'] == 'CATEGORIE') $shown = display_group($ent['name']);
	else if ($ent['type'] == 'VAK') $shown = display_subject($ent['name']);
	else $shown = htmlenc($ent['name']);
	$headers[] = index_link($ent['name'], $shown);
}

// free per lesson period: the columns without a lesson that takes place
// (not cancelled or moved away) during the period; the periods of the first
// column of the time axis
function free_per_period($columns, $sisy_id) {
	$axis = project_time_axis($sisy_id);
	$out = array();
	foreach ($axis['entries'] as $entries) {
		$starts = array_keys($entries);
		foreach ($starts as $i => $start) {
			$label = $entries[$start];
			if (!ctype_digit((string)$label)) continue;
			$end = isset($starts[$i + 1]) ? $starts[$i + 1] : $axis['end'];
			if ($end === NULL) $end = $start + 2400;
			$free = array();
			foreach ($columns as $name => $blocks) {
				$busy = false;
				foreach ($blocks as $b) {
					if (in_array($b['item']['status'], array('uitval', 'verplaatstnaar'))) continue;
					if ($b['start'] < $end && $b['end'] > $start) { $busy = true; break; }
				}
				if (!$busy) $free[] = $name;
			}
			$out[] = array('label' => $label, 'start' => $start, 'end' => $end, 'free' => $free);
		}
		break;	// the first column of the axis
	}
	return $out;
}

$day_name = isodayname($dy).' '.date('j-n', strtotime('+'.($dy - 1).' days', $thismonday));

html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
<div class="noprint">
<form method="GET" accept-charset="UTF-8">
<input type="submit" value="Naast elkaar:">
<input id="naast-q" name="q" size="50" value="<?=htmlenc($q)?>" placeholder="docenten, lokalen, groepen, ... met komma's ertussen, of: lokalen">
<input type="hidden" name="wk" value="<?=$safe_week == $default_week ? '' : $safe_week?>">
<input type="hidden" name="dy" value="<?=$dy?>">
<input type="hidden" name="bw" value="<?=$bw?>">
<?php if (count($notfound)) { ?>
<span class="error">niet gevonden: <?=htmlenc(implode(', ', $notfound))?></span>
<?php } ?>
</form>
<div class="dagen">
<?php if ($prev_href) { ?><a id="vorige" href="<?=$prev_href?>">&lt;</a><?php } else { ?><del>&lt;</del><?php } ?>
<?php for ($d = 1; $d <= 5; $d++) { ?>
<a href="<?=naast_url($d)?>"<?=$d == $dy ? ' class="gekozen"' : ''?>><?=isodayname($d)?></a>
<?php } ?>
<?php if ($next_href) { ?><a id="volgende" href="<?=$next_href?>">&gt;</a><?php } else { ?><del>&gt;</del><?php } ?>
week <?=$safe_week?>,
<a href="?q=<?=urlencode($q)?>&amp;bw=<?=$bw == 'b' ? 'w' : 'b'?>&amp;wk=<?=$safe_week == $default_week ? '' : $safe_week?>&amp;dy=<?=$dy?>"><?=$bw == 'b' ? 'weekrooster' : 'basisrooster'?></a>,
<a href="index.php">terug naar het rooster</a>
</div>
</div>
<p><?=$bw == 'b' ? 'Basisrooster' : 'Weekrooster'?> van <?=$day_name?><?=$rooms ? ', alle lokalen' : ''?>
<?php if (count($columns)) { ?>
<div class="naast-scroll">
<?=schedule_grid(array_values($columns), $headers, $sisy_id, ' naast')?>
</div>
<?php	if ($rooms || count($columns) > 1) { ?>
<p><b>Vrij</b> (zonder les die doorgaat) op <?=$day_name?>:
<table class="vrij">
<?php		foreach (free_per_period($columns, $sisy_id) as $p) { ?>
<tr><td><?=$p['label']?>e uur</td><td><?=hhmm($p['start'])?>-<?=hhmm($p['end'])?></td>
<td><?=count($p['free']) == count($columns) ? 'allemaal' : (count($p['free']) ? implode(', ', array_map('index_link', $p['free'])) : '-')?></td></tr>
<?php		} ?>
</table>
<?php	}
} else { ?>
<p>Geef hierboven docenten, lokalen, groepen of leerlingen op (met komma's ertussen),
of <a href="?q=lokalen&amp;dy=<?=$dy?>">alle lokalen</a>.
<?php }
html_end(); ?>
