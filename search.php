<?php
// suggestions for the search box of index.php (js/zoek.js): the entities of
// the roosterproject of week wk whose name (or the name of the person)
// contains what is typed after the last comma
//
//   search.php?term=5v&wk=50   -> [{"value": "5v1", "label": "5v1 (klas)"}, ...]
//
// names of students are only searched and shown for those who may see
// names in the roosterproject (canViewProjectNames)

require_once('common.php');
require_once('schedule.php');

header('Content-Type: application/json; charset=UTF-8');

$access_info = get_access_info();
$weeks = $access_info ? schedule_weeks() : NULL;
if (!$weeks) {
	echo('[]');
	exit;
}
$week_id = schedule_week_id($weeks, isset($_GET['wk']) ? $_GET['wk'] : '', schedule_default_week_id($weeks));
$week = $weeks[$week_id];
if (!canViewProjectSchedules($access_info, $week)) {
	echo('[]');
	exit;
}
config_project($week['sisy_id']);

$term = isset($_GET['term']) ? (string)$_GET['term'] : '';
// what is before the last comma stays (more entities: 5v1,5v2)
$pos = strrpos($term, ',');
$before = $pos === false ? '' : substr($term, 0, $pos + 1);
$part = trim($pos === false ? $term : substr($term, $pos + 1));
if ($part === '') {
	echo('[]');
	exit;
}
$names = canViewProjectNames($access_info, $week);

// LIKE with the typed text literally (entity names are stored htmlenc'd)
$like = '%'.addcslashes(htmlenc($part), '%_\\').'%';
$prefix = addcslashes(htmlenc($part), '%_\\').'%';
$name_sql = "CONCAT_WS(' ', u.firstName, NULLIF(u.prefix, ''), u.lastName)";
$rows = db_all_assoc(<<<EOQ
	SELECT e.entity_name, e.entity_type, u.isStudent, u.isEmployee,
		u.firstName, u.prefix, u.lastName
	FROM entities AS e
	JOIN entity_zids AS z ON z.entity_id = e.entity_id AND z.sisy_id = ?
	LEFT JOIN users AS u ON u.entity_id = e.entity_id
	WHERE e.entity_visible
	AND e.entity_type IN ('PERSOON', 'LESGROEP', 'STAMKLAS', 'LOKAAL', 'CATEGORIE', 'VAK')
	AND ( e.entity_name LIKE ? OR ( ( u.isEmployee OR ? ) AND $name_sql LIKE ? ) )
	GROUP BY e.entity_id
	ORDER BY e.entity_name LIKE ? DESC, LENGTH(e.entity_name), e.entity_name
	LIMIT 25
	EOQ, $week['sisy_id'], $like, $names ? 1 : 0, $like, $prefix);

$kinds = array('LESGROEP' => 'lesgroep', 'STAMKLAS' => 'klas', 'LOKAAL' => 'lokaal',
	'CATEGORIE' => 'afdeling', 'VAK' => 'vak');
$out = array();
foreach ($rows as $r) {
	$name = html_entity_decode($r['entity_name'], ENT_QUOTES, 'UTF-8');
	if ($r['entity_type'] == 'PERSOON') {
		$kind = $r['isStudent'] ? 'leerling' : ($r['isEmployee'] ? 'docent' : 'persoon');
		$full = html_entity_decode(implode(' ', array_filter(array($r['firstName'], $r['prefix'],
			$r['lastName']), 'strlen')), ENT_QUOTES, 'UTF-8');
		$shown = $r['isStudent'] ? $name : plain(display_teacher($r['entity_name']));
		$label = ($full != '' && ($names || !$r['isStudent'])) ? "$shown - $full ($kind)" : "$shown ($kind)";
	} else {
		$kind = $kinds[$r['entity_type']];
		if ($r['entity_type'] == 'VAK') $shown = plain(display_subject($r['entity_name']));
		else if ($r['entity_type'] == 'LOKAAL') $shown = $name;
		else $shown = plain(display_group($r['entity_name']));
		$label = "$shown ($kind)";
	}
	$out[] = array('value' => $before.$name, 'label' => $label);
}
echo(json_encode($out, JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES));
?>
