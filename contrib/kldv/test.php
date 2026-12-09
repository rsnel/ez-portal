<?php
// tests of kldv-sync.php with SQLite: php contrib/kldv/test.php [DUMP.sql]
//
// the source is a small ez-portal database (two versions of the groups),
// the target an empty kldv database (the tables of tests_schema.sql) and,
// if a dump of the real kldv database is given, also that one (via
// dump2sqlite.php), to see that existing groups are used
$dir = dirname(__FILE__);
require("$dir/kldv-sync.php");
$failures = 0;
function check($ok, $what) {
	global $failures;
	echo(($ok ? 'ok   ' : 'FAIL ').$what."\n");
	if (!$ok) $failures++;
}
function rows($db, $sql, $args = array()) { return q($db, $sql, $args)->fetchAll(); }
function one($db, $sql, $args = array()) { return q($db, $sql, $args)->fetchColumn(); }
$tmp = sys_get_temp_dir().'/kldv-test-'.getmypid().'-'.mt_rand();
mkdir($tmp);

// the source: ez-portal with courses (only the columns that are used)
$src = new PDO("sqlite:$tmp/src.sqlite", NULL, NULL, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
	PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
$src->exec(<<<EOQ
CREATE TABLE sisys (sisy_id INTEGER PRIMARY KEY, sisy_year TEXT, sisy_project TEXT);
CREATE TABLE course_versions (cversion_id INTEGER PRIMARY KEY, sisy_id INTEGER, cversion_created TEXT);
CREATE TABLE courses (course_id INTEGER PRIMARY KEY, sisy_id INTEGER, group_name TEXT, subject_code TEXT,
	department_code TEXT, entity_id INTEGER);
CREATE TABLE course_members (course_member_id INTEGER PRIMARY KEY, course_id INTEGER, entity_id INTEGER,
	member_role TEXT, involvement TEXT, member_version_created INTEGER, member_version_deleted INTEGER);
CREATE TABLE entities (entity_id INTEGER PRIMARY KEY, entity_name TEXT, entity_type TEXT);
CREATE TABLE users (entity_id INTEGER, firstName TEXT, prefix TEXT, lastName TEXT);
INSERT INTO sisys VALUES (2, '2026', 'OVC 2026-2027');
EOQ);
$eid = 0;
$entity = array();
function entity($name, $type, $names = NULL) {
	global $src, $eid, $entity;
	if (isset($entity[$name])) return $entity[$name];
	$eid++;
	q($src, 'INSERT INTO entities VALUES ( ?, ?, ? )', array($eid, $name, $type));
	if ($names) q($src, 'INSERT INTO users VALUES ( ?, ?, ?, ? )', array_merge(array($eid), $names));
	return $entity[$name] = $eid;
}
$cid = 0;
function course($group, $type, $subject, $dept, $teacher, $students, $created = 1, $deleted = FOREVER) {
	global $src, $cid;
	$cid++;
	q($src, 'INSERT INTO courses VALUES ( ?, 2, ?, ?, ?, ? )', array($cid, $group, $subject, $dept, entity($group, $type)));
	if ($teacher) member($cid, $teacher, 'teacher', 'regular', $created, $deleted);
	foreach ($students as $s) member($cid, $s, 'student', 'mandatory', $created, $deleted);
	return $cid;
}
function member($cid, $login, $role, $involvement, $created = 1, $deleted = FOREVER) {
	global $src;
	$names = $role == 'teacher' ? array('T', '', ucfirst($login)) : array("Leer$login", $login == 's1' ? 'van der' : '', 'Ling');
	q($src, 'INSERT INTO course_members ( course_id, entity_id, member_role, involvement, member_version_created, '.
		'member_version_deleted ) VALUES ( ?, ?, ?, ?, ?, ? )', array($cid, entity($login, 'PERSOON', $names),
		$role, $involvement, $created, $deleted));
}
// version 1 on 8 december 2026, version 2 on 15 january 2027 (14:00 local)
q($src, "INSERT INTO course_versions VALUES ( 1, 2, '2026-12-08 17:00:00' ), ( 2, 2, '2027-01-15 13:00:00' )");
$k1 = array('s1', 's2', 's3', 's4');
$ne1 = course('1A1', 'STAMKLAS', 'ne', '1a', 'aa', $k1);
$wi1 = course('1A1', 'STAMKLAS', 'wi', '1a', 'bb', array('s1', 's2', 's3', 's4', 's5'));	// s5 of 1A2
$en1 = course('1A1', 'STAMKLAS', 'en', '1a', 'cc', array('s1', 's2'));
member($en1, 's3', 'student', 'mandatory', 1, 2);	// s3 goes to 1A2 in version 2
member($en1, 's4', 'student', 'exemption');	// an exemption: not in the group
q($src, "UPDATE course_members SET member_version_deleted = 2 WHERE course_id IN ( $ne1, $wi1 ) AND entity_id = ".entity('s3', 'PERSOON'));
course('1A2', 'STAMKLAS', 'ne', '1a', 'aa', array('s5', 's6'));
course('1A2', 'STAMKLAS', 'wi', '1a', 'dd', array('s6'));
foreach (array($cid - 1, $cid) as $c) member($c, 's3', 'student', 'mandatory', 2);
$np = course('5v.wisnp1', 'LESGROEP', 'wisNP', '5v', 'snel', array('s7'));
member($np, 's8', 'student', 'mandatory', 1, 2);	// s8 leaves in version 2
course('2ah.xx9', 'LESGROEP', 'xx', '2ah', 'snel', array('s1'), 2);	// a new group in version 2
course('9z.leeg', NULL, 'zz', '', NULL, array('s2'));	// not coupled to an entity, no afdeling

$zone = new DateTimeZone('Europe/Amsterdam');
$t0 = (new DateTime('2026-08-01', $zone))->getTimestamp();
$t1 = (new DateTime('2027-08-01', $zone))->getTimestamp();
$jan15 = (new DateTime('2027-01-15', $zone))->getTimestamp();

function run($target, $extra = '') {
	global $tmp, $dir;
	exec('php '.escapeshellarg("$dir/kldv-sync.php")." --source sqlite:$tmp/src.sqlite --target ".
		escapeshellarg($target)." $extra 2>&1", $out, $rc);
	return array($rc, implode("\n", $out));
}
function members($db, $grp, $table = 'ppl2grp') {
	$out = array();
	$sql = $table == 'ppl2grp' ?
		'SELECT p.ppl_login, m.ppl_enter, m.ppl_exit FROM ppl2grp m JOIN ppl p USING (ppl_id) JOIN grp g USING (grp_id) WHERE g.grp_name = ?' :
		'SELECT p.ppl_login, m.ppl_enter, m.ppl_exit, s.subj_abbrev FROM ppl2grp2subj m JOIN ppl p USING (ppl_id) JOIN grp2subj gs USING (grp2subj_id) JOIN grp g USING (grp_id) JOIN subj s USING (subj_id) WHERE g.grp_name = ?';
	foreach (rows($db, $sql, array($grp)) as $r) $out[] = implode(' ', $r);
	sort($out);
	return $out;
}

// an empty kldv: the tables without data
$schema = "$dir/kldv-schema.sql";
$targets = array('empty' => "$tmp/empty.sqlite");
exec('php '.escapeshellarg("$dir/dump2sqlite.php").' '.escapeshellarg($schema)." $tmp/empty.sqlite", $o, $rc);
check($rc == 0, 'empty kldv database from kldv-schema.sql');
if (isset($argv[1])) {
	exec('php '.escapeshellarg("$dir/dump2sqlite.php").' '.escapeshellarg($argv[1])." $tmp/real.sqlite", $o, $rc);
	check($rc == 0, 'kldv database from the dump');
	$targets['dump'] = "$tmp/real.sqlite";
}

foreach ($targets as $kind => $file) {
	echo("== $kind\n");
	$db = new PDO("sqlite:$file", NULL, NULL, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
		PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
	$grp_before = one($db, 'SELECT COUNT(*) FROM grp');
	$old_ids = array();
	foreach (array('1A1', '1A2', '5v.wisnp1') as $g) $old_ids[$g] = one($db, 'SELECT grp_id FROM grp WHERE grp_name = ?', array($g));

	list($rc, $out) = run("sqlite:$file", '--dry-run');
	check($rc == 0 && strpos($out, 'dry run') !== false && one($db, 'SELECT COUNT(*) FROM grp') == $grp_before,
		"$kind: --dry-run writes nothing");
	list($rc, $out) = run("sqlite:$file");
	check($rc == 0, "$kind: runs ($rc)".($rc ? "\n$out" : ''));
	echo(preg_replace('/^/m', '     ', $out)."\n");

	$year = one($db, "SELECT year_id FROM years WHERE year_long = '2026/2027'");
	check($year > 0, "$kind: year 2026/2027");
	foreach ($old_ids as $g => $id) if ($id)
		check(one($db, 'SELECT grp_id FROM grp WHERE grp_name = ?', array($g)) == $id, "$kind: existing group $g is used");
	check(one($db, "SELECT grp_home FROM grp WHERE grp_name = '1A1'") == 1 &&
		one($db, "SELECT grp_home FROM grp WHERE grp_name = '1A1/wi'") == '0',
		"$kind: 1A1 is a stamklas, 1A1/wi a lesgroep");
	check(members($db, '1A1') == array("s1 $t0 $t1", "s2 $t0 $t1", "s3 $t0 $jan15", "s4 $t0 $t1"),
		"$kind: students of stamklas 1A1 (s3 leaves on 15 january, not s5) ".json_encode(members($db, '1A1')));
	check(members($db, '1A2') == array("s3 $jan15 $t1", "s5 $t0 $t1", "s6 $t0 $t1"),
		"$kind: students of stamklas 1A2 (s5 takes 1 of 2 courses: half is enough)");
	check(members($db, '1A1/wi') == array("s1 $t0 $t1", "s2 $t0 $t1", "s3 $t0 $jan15", "s4 $t0 $t1", "s5 $t0 $t1"),
		"$kind: 1A1/wi has s5 of 1A2 too");
	check(members($db, '1A1/en') == array("s1 $t0 $t1", "s2 $t0 $t1", "s3 $t0 $jan15"), "$kind: 1A1/en without the exemption of s4");
	check(members($db, '1A1/ne', 'ppl2grp2subj') == array("aa $t0 $t1 ne"), "$kind: teacher of 1A1/ne");
	check(members($db, '1A1', 'ppl2grp2subj') == array() &&
		one($db, 'SELECT COUNT(*) FROM year2grp2subj y JOIN grp2subj USING (grp2subj_id) JOIN grp g USING (grp_id) WHERE y.year_id = ? AND g.grp_name = ?', array($year, '1A1')) == 0,
		"$kind: the stamklas 1A1 itself has no subjects or teachers in this year");
	check(members($db, '5v.wisnp1') == array("s7 $t0 $t1", "s8 $t0 $jan15"), "$kind: s8 leaves 5v.wisnp1");
	check(members($db, '2ah.xx9') == array("s1 $jan15 $t1"), "$kind: new group of version 2");
	$y2s = rows($db, 'SELECT y.grp2subj_enter, y.grp2subj_exit FROM year2grp2subj y JOIN grp2subj USING (grp2subj_id) JOIN grp g USING (grp_id) WHERE y.year_id = ? AND g.grp_name = ?', array($year, '2ah.xx9'));
	check(count($y2s) == 1 && $y2s[0]['grp2subj_enter'] == $jan15 && $y2s[0]['grp2subj_exit'] == $t1, "$kind: year2grp2subj of 2ah.xx9 from 15 january");
	$afd = function ($g) use ($db, $year) {
		$r = rows($db, 'SELECT a.afd_leerjr, a.afd_target FROM year2afd2grp y JOIN afds a USING (afd_id) JOIN grp g USING (grp_id) WHERE y.year_id = ? AND g.grp_name = ?', array($year, $g));
		return count($r) == 1 ? $r[0]['afd_leerjr'].$r[0]['afd_target'] : NULL;
	};
	check($afd('1A1') == '1a' && $afd('1A1/wi') == '1a' && $afd('5v.wisnp1') == '5v' && $afd('2ah.xx9') == '2ah',
		"$kind: afdelingen of the groups");
	check($afd('9z.leeg') === NULL && strpos($out, 'warning: no afdeling for 9z.leeg') !== false, "$kind: no afdeling: warning");
	$p = rows($db, "SELECT * FROM ppl WHERE ppl_login = 's1'");
	check(count($p) == 1 && $p[0]['ppl_prefix'] == 'van der' && $p[0]['ppl_name_normalized'] == 'leers1 van der ling' && $p[0]['ppl_active'] == 1,
		"$kind: person with names");

	list($rc, $out) = run("sqlite:$file");
	check($rc == 0 && strpos($out, 'nothing changed') !== false, "$kind: a second run changes nothing".(strpos($out, 'nothing changed') === false ? "\n$out" : ''));
}
check(true, "(files in $tmp)");
echo("failures: $failures\n");
exit($failures ? 1 : 0);
?>
