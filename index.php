<?php

require_once('common.php');
require_once('html.php');
require_once('schedule.php');

$access_info = get_access_info();

if (!$access_info) {
	html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
	Als je toegang hebt tot <a href="https://<?=$_SERVER['EZ_PORTAL_INSTITUTION']?>.zportal.nl/"><?=$_SERVER['EZ_PORTAL_INSTITUTION']?>.zportal.nl</a>, dan kun je daar inloggen en een koppelcode van 12 cijfers aanmaken. Klik op het rechthoekje met het uitgaande pijltje in de rode kolom links op het scherm en klik daarna op 'Koppel App'. De code die je dan krijgt kun je hieronder invullen om het rooster te kunnen raadplegen.

<p>
<form action="req_access_token.php" method="POST" accept-charset="UTF-8">
instelling: <?=$_SERVER['EZ_PORTAL_INSTITUTION']?>
<p><label>code: <input autocomplete="off" type="text" placeholder="*** *** *** ***" name="code"></label>
<p><input type="submit" value="Koppel en plaats toegangscookie">
</form>	
<p>Als de koppeling lukt, dan wordt er een cookie met de naam <code>access_token</code> geplaatst in je browser. Dit cookie zorgt ervoor dat je steeds, zonder inloggen of koppelen, bij het rooster kunt. In de website heb je altijd de mogelijkheid om het cookie te verwijderen. Je gaat vanzelfsprekend akkoord met het plaatsen van dit cookie.
<p>Het roosterbord maakt gebruik van de publieke <a href="https://confluence.zermelo.nl/display/DEV/Introduction">Zermelo API</a> om informatie binnen te halen.
<?php	html_end();
	exit;
}

// sanitize input
if (!isset($_GET['bw']) || ( $_GET['bw'] != 'w' && $_GET['bw'] != 'b' )) $_GET['bw'] = 'w';

$bw = $_GET['bw'];

// dy: 1..5 shows one day, 0 the whole week (also on a small screen, where
// js/dag.js otherwise switches to the day view), absent: the whole week
$dy = (isset($_GET['dy']) && in_array($_GET['dy'], array('0', '1', '2', '3', '4', '5'), true)) ?
	(int)$_GET['dy'] : NULL;

$weeks = schedule_weeks();
if (!$weeks) fatal("rooster nog niet ingelezen");

$default_week_id = schedule_default_week_id($weeks);
$default_week_info = $weeks[$default_week_id];
$default_week = $default_week_info['week'];

if (!isset($_GET['wk'])) $_GET['wk'] = $default_week;
$week_id = schedule_week_id($weeks, $_GET['wk'], $default_week_id);
$safe_week = $weeks[$week_id]['week'];

if (!canViewProjectSchedules($access_info, $weeks[$week_id])) {
	if (!canViewOwnSchedule($access_info, $weeks[$week_id])) {
		$img = 'https://i.imgflip.com/3krczb.jpg';
	} else {
		$img = 'https://i.imgflip.com/3krbxe.jpg';
	}
	html_start($_SERVER['EZ_PORTAL_INSTITUTION']); ?>
Je hebt onvoldoende rechten om iets zinnigs te zien op dit roosterbord :(
<p><img src="<?=$img?>">
<?php	html_end();
	exit;
}

$ctx = schedule_context($weeks, $week_id);
$rooster_info = $ctx['rooster_info'];
$rooster_version = $ctx['rooster_version'];
$estgrps_id = $ctx['estgrps_id'];
$estgrps_comment = $ctx['estgrps_comment'];
$estgrps_cversion_info = $ctx['estgrps_cversion_info'];
$estgrps_pversion_info = $ctx['estgrps_pversion_info'];
$pversion_info = $ctx['pversion_info'];
$participations_version = $ctx['participations_version'];
$thismonday = $ctx['thismonday'];
$sisy_id = $ctx['sisy_id'];
$bos_id = $ctx['bos_id'];
$school = $weeks[$week_id]['sisy_school'];
$project = $weeks[$week_id]['sisy_project'];

$week_options = '';
$prev_week = NULL;
$next_week = NULL;
$last_week = NULL;
foreach ($weeks as $week) {
	$week_options .= '<option';
	if ($last_week == $safe_week) $next_week = $week['week'];
	if ($week['week'] == $safe_week) {
		$prev_week = $last_week;
		$week_options .= ' selected';
	}
	$last_week = $week['week'];
	$week_options .= ' value="'.($week['week'] == $default_week?'':$week['week']).'">'.$week['week'].'</option>'."\n";
}

$link_tail_wowk = '&amp;bw='.$bw.'&amp;wk=';
// the day (or the explicit week) is kept when following links
$link_tail_tail = $dy !== NULL ? '&amp;dy='.$dy : '';

if ($safe_week != $default_week) $link_tail = $link_tail_wowk.$safe_week;
else $link_tail = $link_tail_wowk;

$link_tail .= $link_tail_tail.'">';

// show rooster of the owner of the token by default 
if (!isset($_GET['q'])) $_GET['q'] = $access_info['entity_name'];
else $_GET['q'] = trim($_GET['q']);

// the url of this schedule in week $wk (NULL: this week) on day $d (0: the week)
function schedule_url($d, $wk = NULL) {
	global $bw, $safe_week, $default_week;
	if ($wk === NULL) $wk = $safe_week;
	return '?q='.urlencode($_GET['q']).'&amp;bw='.$bw.'&amp;wk='.($wk == $default_week ? '' : $wk).
		'&amp;dy='.$d;
}
$day_link = 'schedule_url';

// the day that is shown on a small screen: today if it is in this week,
// otherwise monday
$today = (int)date('N', $_SERVER['REQUEST_TIME']);
$auto_day = ($_SERVER['REQUEST_TIME'] >= $thismonday && $_SERVER['REQUEST_TIME'] < $thismonday + 5*24*3600) ?
	min($today, 5) : 1;

$student_groups = '';
$ent = schedule_resolve($_GET['q']);
$entity_type = $ent['type'];
$entity_name = $ent['name'];
$entity_id = $ent['id'];
$entity_multiple = $ent['multiple'];
$isWhat = NULL;
if ($entity_type === '') {
	$type = '';
	$res_klas = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'STAMKLAS'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);
	$docfilter = config('DOCFILTER');
	$res_doc = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN users USING (entity_id)
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'PERSOON'
AND isEmployee
AND entity_visible
AND sisy_id = ?
AND $docfilter
ORDER BY entity_name
EOQ
	, $sisy_id);
	$res_lok = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'LOKAAL'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);
	$res_cat = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'CATEGORIE'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);
	$res_vak = db_all_assoc_rekey(<<<EOQ
SELECT entity_id, entity_name
FROM entities 
JOIN entity_zids USING (entity_id)
WHERE entity_type = 'VAK'
AND entity_visible
AND sisy_id = ?
AND bos_id = ?
ORDER BY entity_name
EOQ
	, $sisy_id, $bos_id);
} else {
	$data = schedule_data($ent, $ctx);
	$isWhat = $ent['isWhat'];
	$tussenuren = NULL;	// of one student (see below)

	switch ($entity_type) {
	case 'LESGROEP':
	case 'STAMKLAS':
		if ($entity_multiple) $type = 'groepen '.display_group($entity_name);
		else $type = 'groep '.display_group($entity_name);
		if (!$estgrps_id) {
			$type .= <<<EOT
				 <span class="unknown">door nog ontbrekende informatie worden
				leerling- en groepsroosters mogelijk niet volledig weergegven</span>
				EOT;
		} else if ($estgrps_comment) {
			$type .= <<<EOQ
				 <span class="unknown">$estgrps_comment</span>
				EOQ;
		}
		break;
	case 'CATEGORIE':
		if ($entity_multiple) $type = 'categorie&euml;n '.display_group($entity_name);
		else $type = 'categorie '.display_group($entity_name);
		break;
	case 'LOKAAL':
		if ($entity_multiple) $type = 'lokalen '.$entity_name;
		else $type = 'lokaal '.$entity_name;
		break;
	case 'PERSOON':
		if ($isWhat['isStudent']) {
			if ($entity_multiple) $type = 'leerlingen '.$entity_name;
			else {
				// Jan de Vries (12345): the name for those who may see names in
				// this project; stamklas and groups follow (student_groups_html)
				$full = implode(' ', array_filter(array($isWhat['firstName'],
					$isWhat['prefix'], $isWhat['lastName']), 'strlen'));
				if ($full != '' && canViewProjectNames($access_info, $weeks[$week_id]))
					$type = "$full ($entity_name)";
				else $type = 'leerling '.$entity_name;
			}
			// one student: stamklas and groups right after the name, more: below
			$student_groups = student_groups_html($entity_id, $estgrps_id, $entity_multiple);
			if (!$entity_multiple) {
				$type .= $student_groups;
				$student_groups = '';
				// the number of tussenuren in this week
				$t = array_sum(schedule_tussenuren(schedule_attended(schedule_lessons($data, $bw,
					$ctx['empty_egrp_id'])), project_time_axis($sisy_id)));
				$type .= ' <a class="tussenuren noprint" href="tussenuren.php?q='.urlencode($entity_name).
					'&amp;bw='.$bw.'&amp;wk='.($safe_week == $default_week ? '' : $safe_week).'">('.$t.
					' tussenu'.($t == 1 ? 'ur' : 'ren').')</a>';
			}
			if (!$estgrps_id) {
				$type .= ' <span class="unknown">door nog ontbrekende informatie kunnen '.
					'uitgevallen en vrijgestelde lessen ontbreken</span>';
			} else if ($estgrps_comment) {
				$type .= <<<EOQ
					 <span class="unknown">$estgrps_comment</span>
					EOQ;
			}
		}
		if ($isWhat['isEmployee']) {
			if ($entity_multiple) $type = 'docenten '.display_teacher($entity_name);
			else $type = 'docent '.display_teacher($entity_name);
		}
		break;
	case 'VAK':
		if ($entity_multiple) $type = 'vakken '.display_subject($entity_name);
		else $type = 'vak '.display_subject($entity_name);
		break;
	case '*':
		$type = '*';
		break;
	}
}

// the arrows: the previous and next day in the day view (over the week
// boundaries), otherwise the previous and next week
if ($dy) {
	$prev_href = $dy > 1 ? schedule_url($dy - 1) : ($prev_week ? schedule_url(5, $prev_week) : NULL);
	$next_href = $dy < 5 ? schedule_url($dy + 1) : ($next_week ? schedule_url(1, $next_week) : NULL);
} else {
	$prev_href = $prev_week ? '?q='.urlencode($_GET['q']).$link_tail_wowk.$prev_week.$link_tail_tail : NULL;
	$next_href = $next_week ? '?q='.urlencode($_GET['q']).$link_tail_wowk.$next_week.$link_tail_tail : NULL;
}

$auto_day_js = ($entity_type !== '' && $dy === NULL) ? $auto_day : 0;
html_start($_SERVER['EZ_PORTAL_INSTITUTION'], <<<EOS
	// the day that js/dag.js shows on a small screen (0: none)
	var autoDay = $auto_day_js;
	$(function(){
		// focus search box (not on a small screen: the keyboard would pop up)
		if (window.matchMedia('(min-width: 701px)').matches) $('#q').focus();
		// autosubmit of a selectbox changes
		$('#select>select').change(function () { $('#select').submit(); });
	});
	EOS); ?>
<p><div class="noprint" style="float: left">
<form id="search" method="GET" name="search" accept-charset="UTF-8">
<input type="submit" value="Zoek:">
<input id="q" placeholder="llnr, groep, /vak, afk, lok, categorie of *" size="40" name="q"><?php if ($_GET['q'] != '') { if ($entity_type === '') echo(' <span class="error">Zoekterm "'.htmlenc($_GET['q']).'" niet gevonden.</span>'); else echo(' of kijk in de '.make_link('', 'lijst').', '.
	'<a href="naast.php?q='.urlencode($entity_type == '*' ? 'lokalen' : $_GET['q']).'&amp;bw='.$bw.'&amp;wk='.
	($safe_week == $default_week ? '' : $safe_week).($dy ? '&amp;dy='.$dy : '').'" title="roosters per dag naast elkaar, ook: alle lokalen">naast elkaar</a>'.
	(in_array($entity_type, array('STAMKLAS', 'LESGROEP', 'CATEGORIE')) || ($entity_type == 'PERSOON' && !empty($isWhat['isStudent'])) ?
		', <a href="matrix.php?q='.urlencode($_GET['q']).'&amp;wk='.($safe_week == $default_week ? '' : $safe_week).'" title="welke docent geeft welke leerling welk vak">matrix</a>, '.
		'<a href="tussenuren.php?q='.urlencode($_GET['q']).'&amp;bw='.$bw.'&amp;wk='.($safe_week == $default_week ? '' : $safe_week).'" title="tussenuren per leerling">tussenuren</a>' : '').'.'); } ?>
<input type="hidden" name="bw" value="<?=$bw?>">
<?php if ($default_week == $safe_week) { ?>
<input type="hidden" name="wk" value="">
<?php } else { ?>
<input type="hidden" name="wk" value="<?=$safe_week?>">
<?php } ?>
</form>
</div>
<div class="noprint" style="float:right">
<form id="select" method="GET" name="basisweek" accept-charset="UTF-8">
<?php if ($prev_href) { ?>
<a id="vorige" href="<?=$prev_href?>">&lt;</a>
<?php } else { ?>
<del>&lt;</del>
<?php } ?>
<select autocomplete="off" name="wk">
<?=$week_options?>
</select>
<?php if ($next_href) { ?>
<a id="volgende" href="<?=$next_href?>">&gt;</a>
<?php } else { ?>
<del>&gt;</del>
<?php } ?>
<select autocomplete="off" name="bw">
<option <?=($bw == 'b')?'selected ':''?>value="b">basisrooster</option>
<?php if ($rooster_info['type'] == 'week') { ?>
<option <?=($bw == 'w')?'selected ':''?>value="w">weekrooster</option>
<?php } else { ?>
<option disabled>weekrooster</option>
<?php } ?>
</select>
<input name="q" type="hidden" value="<?=htmlenc($_GET['q'])?>">
<?php if ($dy !== NULL) { ?>
<input name="dy" type="hidden" value="<?=$dy?>">
<?php } ?>
</form>
</div>
<div style="clear: both">
<?php //if (isset($_GET['debug'])) db_dump_result($data); ?>
</div>
<?php if ($entity_type === '') { ?>
<p>Selecteer hieronder een klas, docent, lokaal, vak of afdeling:
<p>Klassen:
<?php foreach ($res_klas as $entity_name) { echo(' '.make_link($entity_name, display_group($entity_name))); }; ?>
<p>Docenten:
<?php foreach ($res_doc as $entity_name) { echo(' '.make_link($entity_name, display_teacher($entity_name))); }; ?>
<p>Lokalen:
<?php foreach ($res_lok as $entity_name) { echo(' '.make_link($entity_name)); }; ?>
<!--<p>Vakken:
<?php foreach ($res_vak as $entity_name) { echo(' '.make_link($entity_name, substr($entity_name, 1))); }; ?>-->
<p>Lokalen naast elkaar, met de vrije lokalen per uur: <a href="naast.php?q=lokalen">alle lokalen</a>
<p>Afdelingen:
<?php foreach ($res_cat as $entity_name) { echo(' '.make_link($entity_name, display_group($entity_name))); }; ?><p>
<?php
} else {
	?><p><?php
	if ($entity_type == 'LESGROEP' || $entity_type == 'STAMKLAS') { ?>
<form method="GET" name="leerling" accept-charset="UTF-8">
<input type="hidden" name="bw" value="<?=$bw?>">
<?php		if ($default_week == $safe_week) { ?>
<input type="hidden" name="wk" value="">
<?php 		} else { ?>
<input type="hidden" name="wk" value="<?=$safe_week?>">
<?php 		} ?>
<?php 	}
	if ($_GET['q']) {
		if ($bw == 'b') echo('Basisrooster');
		else echo('Weekrooster');
		?> van <?=$type?><?php
		if ($student_groups != '') echo($student_groups);
	} 
	if ($entity_type == 'LESGROEP' || $entity_type == 'STAMKLAS') { ?>
</form>
<?php	}

?>
<?php
	// the lessons as blocks on their real times, the whole week or one day
	$items = schedule_lessons($data, $bw, $ctx['empty_egrp_id']);
	// the days of the week as links (the headers of the columns link too)
	if ($_GET['q'] != '') { ?>
<div class="noprint dagen">
<?php	for ($d = 1; $d <= 5; $d++) { ?>
<a href="<?=schedule_url($d)?>"<?=$d === $dy ? ' class="gekozen"' : ''?>><?=isodayname($d)?></a>
<?php	} ?>
<a href="<?=schedule_url(0)?>"<?=!$dy ? ' class="gekozen"' : ''?>>week</a>
</div>
<?php	}
	echo(schedule_week_grid($items, $bw, $sisy_id, $thismonday, $dy ? array($dy) : array(1, 2, 3, 4, 5), $day_link));
?>
<?php if ($bw == 'w') { ?>
<div class="noprint small">Kleurcodes en symbolen:
<span class="legenda uitval">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;uitval,
<span class="legenda gewijzigd">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;gewijzigd,
<span class="legenda extra">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;nieuw,
<span class="legenda verplaatstvan">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;verplaatst van,
<span class="legenda verplaatstnaar">&nbsp;&nbsp;&nbsp;&nbsp;</span>&nbsp;verplaatst naar,
<span class="legenda inschrijvinggewijzigd"></span>&nbsp;inschrijving gewijzigd,
<span class="legenda uitgeschreven"></span>&nbsp;uitgeschreven,
<span class="legenda ingeschreven"></span>&nbsp;ingeschreven.
</div>
<?php }
}
?>
<span id="updateinfo">
Rooster v<?=$rooster_version?>/<?=$rooster_info['last_modified']?>,
<?php if ($estgrps_cversion_info) { ?>
basisgroepen uit Zermelo v<?=$estgrps_cversion_info['version']?>/<?=$estgrps_cversion_info['created']?>,
<?php } else if ($estgrps_id) { ?>
basisgroepen uit week <?=$estgrps_pversion_info['week']?>/v<?=$estgrps_pversion_info['version']?>/<?=$estgrps_pversion_info['last_modified']?>,
<?php } else { ?>
<span class="unknown">geen basisgroepen gekoppeld</span>,
<?php } ?>
deelnames v<?=$participations_version?>/<?=$pversion_info['last_modified']?>,
laatste synchronisatie <?=$weeks[$week_id]['last_sync']?>.
<a href="browse.php">[info: roosterprojecten, weken, groepen, docenten, lokalen]</a>,
<a href="forget_access_token.php">[cookie van <?=$access_info['entity_name']?> verwijderen]</a>,
<?php $hash = md5(config('PERMALINK_SECRET').$access_info['access_token']); ?> persoonlijke link:
<a href="permalink.php?access_id=<?=$access_info['access_id']?>&amp;hash=<?=$hash?>">ez-portal.nl/ovc</a><?php
// the schedule that is shown as a feed for a calendar app (iCal) and as
// JSON, with the key of this cookie (see feed_key() in schedule.php)
$feed_base = 'https://'.$_SERVER['HTTP_HOST'].rtrim(dirname($_SERVER['PHP_SELF']), '/').'/';
$feed_q = ($entity_type !== '' && $_GET['q'] != $access_info['entity_name']) ? '&amp;q='.urlencode($_GET['q']) : '';
$feed_key = feed_key($access_info); ?>,
<a href="<?=$feed_base?>ical.php?key=<?=$feed_key.$feed_q?>" title="link om dit rooster in je agenda-app te abonneren (geheim houden: geeft toegang tot het rooster)">[agenda]</a>,
<a href="<?=$feed_base?>json.php?key=<?=$feed_key.$feed_q?>&amp;wk=<?=$safe_week == $default_week ? '' : $safe_week?>&amp;bw=<?=$bw?>">[json]</a>
</span>
<?php html_end(); ?>
