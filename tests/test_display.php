#!/usr/bin/php
<?php
// run with: php tests/test_display.php
$common = file_get_contents(dirname(__FILE__).'/../common.php');
function htmlenc($s) { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
$upper = 'true';
function config($k) { global $upper; return $upper; }
preg_match('/function display_teacher.*?\n}\n/s', $common, $m); eval($m[0]);
preg_match('/function display_group.*?\n}\n/s', $common, $m); eval($m[0]);

$failures = 0;
function check($got, $expected, $what) {
	global $failures;
	if ($got === $expected) echo("ok   $what -> $got\n");
	else { $failures++; echo("FAIL $what: expected $expected, got $got\n"); }
}
check(display_group('1a1'), '1A1', 'stamklas');
check(display_group('1a'), '1A', 'afdeling');
check(display_group('1a.du1'), '1A.du1', 'lesgroep');
check(display_group('6v.wisa+wisb'), '6V.wisa+wisb', 'merged lesgroep');
check(display_group('4h.re1,5v1'), '4H.re1,5V1', 'list');
check(display_group(''), '', 'empty');
check(display_teacher('snel,kora'), 'SNEL,KORA', 'teachers');
$upper = 'false';
check(display_group('1a.du1'), '1a.du1', 'option off');
check(display_teacher('snel'), 'snel', 'option off (teacher)');
exit($failures ? 1 : 0);
?>
