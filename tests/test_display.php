#!/usr/bin/php
<?php
// run with: php tests/test_display.php
$common = file_get_contents(dirname(__FILE__).'/../common.php');
$index = file_get_contents(dirname(__FILE__).'/../schedule.php');
function htmlenc($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
$config = array('TEACHERS_UPPERCASE' => 'true', 'GROUPS_UPPERCASE' => 'true',
	'SUBJECTS_SPELLING' => 'wisA,wisB,wisC,wisD,wisN,wisT,wisM', 'HIDE_SUBJECTS' => 'teamverg, verg');
function config($k) { global $config; return $config[$k]; }
// stub database: the rows of sql/migrations/2026-12-06-subject_renames.sql
function db_single_field($q) { return 1; }
function db_all_assoc($q) { return array(
	array('subject_from' => 'wism+', 'group_from' => 'wismp', 'subject_to' => 'wism'),
	array('subject_from' => 'wisn+', 'group_from' => 'wisnp', 'subject_to' => 'wisn')); }
foreach (array('display_teacher', 'subject_renames', 'subject_spelling', 'subject_base',
		'group_subject_base', 'split_group', 'display_subject', 'display_group',
		'stored_name_candidates', 'subjects_hidden') as $fn) {
	if (!preg_match('/\nfunction '.$fn.'\(.*?\n}\n/s', $common, $m)) die("$fn not found\n");
	eval($m[0]);
}
preg_match('/\nfunction vakmatch\(.*?\n}\n/s', $index, $m); eval($m[0]);

$failures = 0;
function check($got, $expected, $what) {
	global $failures;
	$g = json_encode($got); $e = json_encode($expected);
	if ($got === $expected) echo("ok   $what -> $g\n");
	else { $failures++; echo("FAIL $what: expected $e, got $g\n"); }
}
check(display_group('1a1'), '1A1', 'stamklas');
check(display_group('1a'), '1A', 'afdeling');
check(display_group('1a.du1'), '1A.du1', 'lesgroep');
check(display_group('4h.wismp3'), '4H.wisM3', 'renamed lesgroep wism+');
check(display_group('5v.wisnp2'), '5V.wisN2', 'renamed lesgroep wisn+');
check(display_group('6v.wisb1'), '6V.wisB1', 'spelling in lesgroep');
check(display_group('6v.wisa+wisb'), '6V.wisA+wisB', 'merged lesgroep');
check(display_group('4h.re1,5v1'), '4H.re1,5V1', 'list');
check(display_group(''), '', 'empty');
check(display_subject('wism+'), 'wisM', 'subject renamed and spelled');
check(display_subject('/wisn+'), '/wisN', 'subject entity');
check(display_subject('wisa,du'), 'wisA,du', 'subject list');
check(display_teacher('snel,kora'), 'SNEL,KORA', 'teachers');
check(stored_name_candidates('4H.wisM3'), array('4H.wismp3'), 'search 4H.wisM3');
check(stored_name_candidates('/wisN'), array('/wisn+'), 'search /wisN');
check(stored_name_candidates('6V1'), array(), 'search 6V1');
check(vakmatch('wisn+', '5v.wisnp1'), true, 'vakmatch renamed');
check(vakmatch('wisb', '6v.wisB1'), true, 'vakmatch case');
check(vakmatch('wisa', '6v.wisb1'), false, 'vakmatch other subject');
check(vakmatch('wi', '3a1'), false, 'vakmatch stamklas');
check(subjects_hidden('teamverg'), true, 'hidden: teamverg');
check(subjects_hidden('TeamVerg'), true, 'hidden: without case');
check(subjects_hidden('teamverg,verg'), true, 'hidden: all subjects hidden');
check(subjects_hidden('teamverg,wisb'), false, 'shown: not all subjects hidden');
check(subjects_hidden('wisb'), false, 'shown: other subject');
check(subjects_hidden(''), false, 'shown: no subject');
$config = array('TEACHERS_UPPERCASE' => 'false', 'GROUPS_UPPERCASE' => 'false', 'SUBJECTS_SPELLING' => '');
// the static caches keep the spelling list, so only the uppercase options change here
check(display_teacher('snel'), 'snel', 'option off (teacher)');
check(substr(display_group('1a.du1'), 0, 2), '1a', 'option off (group prefix)');
exit($failures ? 1 : 0);
?>
