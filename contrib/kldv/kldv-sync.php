#!/usr/bin/php
<?php
// kldv-sync.php: fill the kldv database (groups, subjects and people over
// the school years) from the real groups of Zermelo (courses) as ez-portal
// stores them (courses.php: courses, course_members, course_versions)
//
// what goes where in kldv, per school year (years, '2026/2027'):
// - every lesgroep of Zermelo is a grp (grp_home 0) with a grp2subj for its
//   subject; its students are in ppl2grp, its teachers in ppl2grp2subj and
//   the combination grp/subject is in year2grp2subj
// - a stamklas (grp_home 1) has no lessons itself: every course of the
//   stamklas becomes a lesgroep 'stamklas/subject' (1H1/wi) with its own
//   students, so that a student of another klas who takes one subject with
//   this klas is in the right group; the students of the stamklas itself
//   (ppl2grp of 1H1) are those who take at least half of the courses of the
//   klas (the klas where they take the largest part, if there are more);
//   year2grp2subj and ppl2grp2subj of the stamklas itself are removed for
//   this year (they move to the groups 'stamklas/subject')
// - every group is in year2afd2grp with the afdeling of its departmentCode
//   (1ah -> afd_leerjr 1, afd_target 'ah'; afds is extended if needed)
// - people are found by ppl_login (the code in Zermelo: student number or
//   teacher code) and get the names from ez-portal (users)
// - ppl_enter and ppl_exit (unix time, local midnight) follow the versions
//   of the groups in ez-portal: a membership of the first version starts at
//   the start of the school year (1 august), later ones at the day of the
//   version in which they appear; still current ones end at the end of the
//   school year, others on the day of the version in which they ended
//
// groups that already exist in kldv (also with other capitals) are used;
// within the school year the memberships of the groups that come from
// Zermelo are made equal to Zermelo (rows are added, changed or removed);
// running it again changes nothing if nothing changed in Zermelo; groups in
// kldv that are not in Zermelo are left alone, unless --prune
//
// usage: kldv-sync.php --source DSN --target DSN [options]
//   --source DSN        the ez-portal database, e.g.
//                       'mysql:host=localhost;dbname=ezportal;charset=utf8mb4'
//                       (or sqlite:/path/to/file for tests)
//   --target DSN        the kldv database, e.g.
//                       'mysql:host=localhost;dbname=kldv;charset=utf8mb4'
//                       or sqlite:/tmp/kldv.db (see dump2sqlite.php)
//   --source-user U, --target-user U   database users; the passwords come
//                       from the environment: KLDV_SOURCE_PASSWORD and
//                       KLDV_TARGET_PASSWORD
//   --sisy ID           only this roosterproject of ez-portal (sisy_id);
//                       default: all with versions of the groups
//   --tz ZONE           the timezone of the school (Europe/Amsterdam)
//   --dry-run           show what would change, change nothing
//   --prune             also empty the groups of the school year that are
//                       in kldv but not (anymore) in Zermelo
//   -v                  tell every change
//
// works with MariaDB and SQLite (PDO), source and target can each be either

const FOREVER = 2147483647;

function fatal($msg) {
	fwrite(STDERR, "kldv-sync: $msg\n");
	exit(1);
}

function options($argv) {
	$o = array('--tz' => 'Europe/Amsterdam');
	$with_value = array('--source', '--target', '--source-user', '--target-user', '--sisy', '--tz');
	for ($i = 1; $i < count($argv); $i++) {
		$a = $argv[$i];
		if (in_array($a, $with_value)) {
			if (!isset($argv[$i + 1])) fatal("$a needs a value");
			$o[$a] = $argv[++$i];
		} else if (in_array($a, array('--dry-run', '--prune', '-v'))) $o[$a] = true;
		else fatal("unknown option $a (see the start of ".basename(__FILE__).")");
	}
	if (!isset($o['--source']) || !isset($o['--target'])) fatal('--source and --target are needed');
	return $o;
}

function connect($dsn, $user, $password) {
	try {
		$db = new PDO($dsn, $user, $password, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
			PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC));
	} catch (PDOException $e) {
		fatal("can't connect to $dsn: ".$e->getMessage());
	}
	// timestamps in UTC
	if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) == 'mysql') $db->exec("SET time_zone = '+00:00'");
	return $db;
}

function q($db, $sql, $args = array()) {
	$st = $db->prepare($sql);
	$st->execute($args);
	return $st;
}

// lowercase ascii, for the normalized names and for comparing names
function normalize($s) {
	$t = @iconv('UTF-8', 'ASCII//TRANSLIT', $s);
	if ($t === false) $t = $s;
	return strtolower(trim(preg_replace('/[^A-Za-z0-9 \-]/', '', $t)));
}
function key_of($s) {
	return mb_strtolower(trim($s), 'UTF-8');
}
function decode($s) {
	return html_entity_decode((string)$s, ENT_QUOTES|ENT_HTML5, 'UTF-8');
}

// merge intervals [enter, exit) that touch or overlap
function merge_intervals($list) {
	usort($list, function ($a, $b) { return $a[0] <=> $b[0]; });
	$out = array();
	foreach ($list as $iv) {
		if ($iv[0] >= $iv[1]) continue;
		$n = count($out);
		if ($n && $iv[0] <= $out[$n - 1][1]) $out[$n - 1][1] = max($out[$n - 1][1], $iv[1]);
		else $out[] = $iv;
	}
	return $out;
}

// the stamklas of every student in a version: per stamklas the number of
// its courses (with students) and per student the number of those courses
// he takes; a student belongs to the klas of which he takes the largest
// part, if that is at least half
function stamklas_of_students($taken, $courses_of_klas) {
	$best = array();
	foreach ($taken as $student => $klassen) foreach ($klassen as $klas => $n) {
		$part = $n/$courses_of_klas[$klas];
		if ($part < 0.5) continue;
		if (!isset($best[$student]) || $part > $best[$student][1] ||
				($part == $best[$student][1] && strcmp($klas, $best[$student][0]) < 0))
			$best[$student] = array($klas, $part);
	}
	return array_map(function ($b) { return $b[0]; }, $best);
}

// what kldv should contain for a roosterproject of ez-portal, from Zermelo:
// array('year' => '2026/2027', 'start', 'end', 'groups' => name => array(
// 'home' => 0/1, 'afd' => '1ah' or NULL, 'subjects' => subject => array(
// 'span' => array(enter, exit), 'teachers' => login => intervals),
// 'students' => login => intervals), 'people' => login => names)
function desired($src, $sisy, $tz) {
	$y = (int)$sisy['sisy_year'];
	$zone = new DateTimeZone($tz);
	$start = (new DateTime("$y-08-01 00:00:00", $zone))->getTimestamp();
	$end = (new DateTime(($y + 1)."-08-01 00:00:00", $zone))->getTimestamp();

	// the versions: the day (local midnight) on which each one starts
	$day = array();
	$versions = q($src, 'SELECT cversion_id, cversion_created FROM course_versions WHERE sisy_id = ? ORDER BY cversion_id',
		array($sisy['sisy_id']))->fetchAll();
	foreach ($versions as $i => $v) {
		$t = new DateTime($v['cversion_created'], new DateTimeZone('UTC'));
		$t->setTimezone($zone);
		$t->setTime(0, 0, 0);
		$day[$v['cversion_id']] = $i == 0 ? $start : min(max($t->getTimestamp(), $start), $end);
	}
	$interval = function ($created, $deleted) use ($day, $end) {
		$enter = isset($day[$created]) ? $day[$created] : NULL;
		if ($enter === NULL) return NULL;
		$exit = ($deleted == FOREVER || !isset($day[$deleted])) ? $end : $day[$deleted];
		return $enter < $exit ? array($enter, $exit) : NULL;
	};

	// the courses with their group (the name of the group in ez-portal, or
	// groupName) and whether it is a stamklas
	$courses = array();
	foreach (q($src, <<<EOQ
		SELECT c.course_id, c.group_name, c.subject_code, c.department_code,
			e.entity_name, e.entity_type
		FROM courses AS c
		LEFT JOIN entities AS e ON e.entity_id = c.entity_id
		WHERE c.sisy_id = ?
		EOQ, array($sisy['sisy_id'])) as $c) {
		$group = $c['entity_name'] !== NULL ? decode($c['entity_name']) : trim($c['group_name']);
		if ($group === '') continue;
		$courses[$c['course_id']] = array('group' => $group, 'subject' => trim($c['subject_code']),
			'afd' => trim($c['department_code']), 'stamklas' => $c['entity_type'] == 'STAMKLAS');
	}

	$out = array('year' => "$y/".($y + 1), 'start' => $start, 'end' => $end, 'groups' => array(), 'people' => array());
	$group = function ($name, $home, $afd) use (&$out) {
		$k = key_of($name);
		if (!isset($out['groups'][$k])) $out['groups'][$k] = array('name' => $name, 'home' => $home,
			'afd' => NULL, 'subjects' => array(), 'students' => array());
		if ($afd !== '' && $out['groups'][$k]['afd'] === NULL) $out['groups'][$k]['afd'] = $afd;
		return $k;
	};

	// all memberships of all versions
	$members = q($src, <<<EOQ
		SELECT m.course_id, m.member_role, m.involvement, m.member_version_created,
			m.member_version_deleted, e.entity_name, u.firstName, u.prefix, u.lastName
		FROM course_members AS m
		JOIN courses AS c ON c.course_id = m.course_id
		JOIN entities AS e ON e.entity_id = m.entity_id
		LEFT JOIN users AS u ON u.entity_id = m.entity_id
		WHERE c.sisy_id = ?
		EOQ, array($sisy['sisy_id']))->fetchAll();

	$in_klas = array();	// for the stamklas: per version id the rows of students
	foreach ($members as $m) {
		if (!isset($courses[$m['course_id']])) continue;
		$c = $courses[$m['course_id']];
		$login = decode($m['entity_name']);
		if (!isset($out['people'][$login])) $out['people'][$login] = array(
			'forename' => decode($m['firstName']), 'prefix' => decode($m['prefix']), 'surname' => decode($m['lastName']));
		$iv = $interval($m['member_version_created'], $m['member_version_deleted']);
		if ($iv === NULL) continue;
		// a stamklas has no lessons: its courses are groups 'stamklas/subject'
		if ($c['stamklas'] && $c['subject'] === '') {
			// a course of the stamklas itself, without a subject: only for the klas
			if ($m['member_role'] == 'student' && $m['involvement'] != 'exemption')
				$in_klas[] = array($c['group'], $m, $login);
			continue;
		}
		$name = $c['stamklas'] ? $c['group'].'/'.$c['subject'] : $c['group'];
		$g = $group($name, 0, $c['afd']);
		if ($c['subject'] !== '' && !isset($out['groups'][$g]['subjects'][$c['subject']]))
			$out['groups'][$g]['subjects'][$c['subject']] = array('span' => NULL, 'teachers' => array());
		if ($m['member_role'] == 'teacher') {
			if ($c['subject'] !== '') $out['groups'][$g]['subjects'][$c['subject']]['teachers'][$login][] = $iv;
		} else if ($m['involvement'] != 'exemption') {
			$out['groups'][$g]['students'][$login][] = $iv;
			if ($c['stamklas']) $in_klas[] = array($c['group'], $m, $login);
		}
		if ($c['subject'] !== '') {
			$span = &$out['groups'][$g]['subjects'][$c['subject']]['span'];
			$span = $span === NULL ? $iv : array(min($span[0], $iv[0]), max($span[1], $iv[1]));
			unset($span);
		}
		if ($c['stamklas']) $group($c['group'], 1, $c['afd']);
	}

	// the students of the stamklassen, per version
	$version_ids = array_keys($day);
	$klas_of = array();	// student => version index => klas
	foreach ($version_ids as $vi => $v) {
		$taken = array();
		$courses_of_klas = array();
		$seen = array();
		foreach ($in_klas as $r) {
			list($klas, $m, $login) = $r;
			if ($m['member_version_created'] > $v || $m['member_version_deleted'] <= $v) continue;
			$seen[$klas][$m['course_id']] = 1;
			$taken[$login][$klas][$m['course_id']] = 1;
		}
		foreach ($seen as $klas => $cs) $courses_of_klas[$klas] = count($cs);
		foreach ($taken as $login => $ks) foreach ($ks as $klas => $cs) $taken[$login][$klas] = count($cs);
		foreach (stamklas_of_students($taken, $courses_of_klas) as $login => $klas) $klas_of[$login][$vi] = $klas;
	}
	foreach ($klas_of as $login => $per_version) {
		foreach ($per_version as $vi => $klas) {
			$enter = $day[$version_ids[$vi]];
			$exit = isset($version_ids[$vi + 1]) ? $day[$version_ids[$vi + 1]] : $end;
			if ($enter < $exit) $out['groups'][key_of($klas)]['students'][$login][] = array($enter, $exit);
		}
	}

	// intervals of the same person in the same group are merged
	foreach ($out['groups'] as &$g) {
		foreach ($g['students'] as &$ivs) $ivs = merge_intervals($ivs);
		unset($ivs);
		foreach ($g['subjects'] as &$s) {
			foreach ($s['teachers'] as &$ivs) $ivs = merge_intervals($ivs);
			unset($ivs);
		}
		unset($s);
	}
	unset($g);
	return $out;
}

// the changes in kldv; counts per kind of change
class Target {
	public $db;
	public $verbose;
	public $count = array();
	private $grp = array(), $subj = array(), $grp2subj = array(), $ppl = array(), $afd = array();

	function __construct($db, $verbose) {
		$this->db = $db;
		$this->verbose = $verbose;
		foreach (q($db, 'SELECT grp_id, grp_name, grp_home FROM grp') as $r)
			$this->grp[key_of($r['grp_name'])] = $r;
		foreach (q($db, 'SELECT subj_id, subj_abbrev FROM subj') as $r)
			$this->subj[key_of($r['subj_abbrev'])] = $r['subj_id'];
		foreach (q($db, 'SELECT grp2subj_id, grp_id, subj_id FROM grp2subj') as $r)
			$this->grp2subj[$r['grp_id'].'|'.$r['subj_id']] = $r['grp2subj_id'];
		foreach (q($db, 'SELECT ppl_id, ppl_login, ppl_active FROM ppl ORDER BY ppl_active') as $r)
			$this->ppl[key_of($r['ppl_login'])] = $r;	// active ones win
		foreach (q($db, 'SELECT afd_id, afd_leerjr, afd_target FROM afds') as $r)
			$this->afd[$r['afd_leerjr'].key_of($r['afd_target'])] = $r['afd_id'];
	}

	function note($kind, $what) {
		$this->count[$kind] = (isset($this->count[$kind]) ? $this->count[$kind] : 0) + 1;
		if ($this->verbose) echo("  $kind: $what\n");
	}

	function insert($sql, $args) {
		q($this->db, $sql, $args);
		return (int)$this->db->lastInsertId();
	}

	function year($long) {
		$id = q($this->db, 'SELECT year_id FROM years WHERE year_long = ?', array($long))->fetchColumn();
		if ($id) return (int)$id;
		$this->note('new year', $long);
		return $this->insert('INSERT INTO years ( year_long ) VALUES ( ? )', array($long));
	}

	function grp($name, $home) {
		$k = key_of($name);
		if (isset($this->grp[$k])) {
			$g = $this->grp[$k];
			if ((int)$g['grp_home'] !== $home) {
				q($this->db, 'UPDATE grp SET grp_home = ? WHERE grp_id = ?', array($home, $g['grp_id']));
				$this->note('grp_home changed', "$name: $home");
				$this->grp[$k]['grp_home'] = $home;
			}
			return (int)$g['grp_id'];
		}
		$id = $this->insert('INSERT INTO grp ( grp_name, grp_home ) VALUES ( ?, ? )', array($name, $home));
		$this->grp[$k] = array('grp_id' => $id, 'grp_name' => $name, 'grp_home' => $home);
		$this->note('new grp', $name);
		return $id;
	}

	function subj($abbrev) {
		$k = key_of($abbrev);
		if (isset($this->subj[$k])) return (int)$this->subj[$k];
		$id = $this->insert('INSERT INTO subj ( subj_abbrev ) VALUES ( ? )', array($abbrev));
		$this->note('new subj', $abbrev);
		return $this->subj[$k] = $id;
	}

	function grp2subj($grp_id, $subj_id) {
		$k = "$grp_id|$subj_id";
		if (isset($this->grp2subj[$k])) return (int)$this->grp2subj[$k];
		$this->note('new grp2subj', $k);
		return $this->grp2subj[$k] = $this->insert('INSERT INTO grp2subj ( grp_id, subj_id ) VALUES ( ?, ? )',
			array($grp_id, $subj_id));
	}

	function afd($code) {
		if (!preg_match('/^\s*([0-9]+)\s*([A-Za-z]+)\s*$/', $code, $m)) return NULL;
		$k = (int)$m[1].key_of($m[2]);
		if (isset($this->afd[$k])) return (int)$this->afd[$k];
		$this->note('new afd', $k);
		return $this->afd[$k] = $this->insert('INSERT INTO afds ( afd_leerjr, afd_target ) VALUES ( ?, ? )',
			array((int)$m[1], strtolower($m[2])));
	}

	function ppl($login, $names) {
		$k = key_of($login);
		$norm = array(normalize($names['forename']), normalize($names['prefix']), normalize($names['surname']));
		if (isset($this->ppl[$k])) {
			$id = (int)$this->ppl[$k]['ppl_id'];
			// in Zermelo, so active again
			if ($this->ppl[$k]['ppl_active'] != 1) {
				q($this->db, 'UPDATE ppl SET ppl_active = 1 WHERE ppl_id = ?', array($id));
				$this->ppl[$k]['ppl_active'] = 1;
				$this->note('ppl active again', $login);
			}
			// names that are known in Zermelo
			if ($names['surname'] != '') {
				$st = q($this->db, 'UPDATE ppl SET ppl_forename = ?, ppl_prefix = ?, ppl_surname = ?, '.
					'ppl_forename_normalized = ?, ppl_prefix_normalized = ?, ppl_surname_normalized = ?, '.
					'ppl_name_normalized = ? WHERE ppl_id = ? AND ( ppl_forename IS NULL OR ppl_forename != ? OR '.
					'ppl_prefix != ? OR ppl_surname IS NULL OR ppl_surname != ? )',
					array($names['forename'], $names['prefix'], $names['surname'], $norm[0], $norm[1], $norm[2],
					implode(' ', array_filter($norm, 'strlen')), $id, $names['forename'], $names['prefix'], $names['surname']));
				if ($st->rowCount()) $this->note('names changed', $login);
			}
			return $id;
		}
		$id = $this->insert('INSERT INTO ppl ( ppl_login, ppl_forename, ppl_prefix, ppl_surname, ppl_active, '.
			'ppl_name_normalized, ppl_forename_normalized, ppl_prefix_normalized, ppl_surname_normalized ) '.
			'VALUES ( ?, ?, ?, ?, 1, ?, ?, ?, ? )', array($login, $names['forename'], $names['prefix'],
			$names['surname'], implode(' ', array_filter($norm, 'strlen')), $norm[0], $norm[1], $norm[2]));
		$this->note('new ppl', $login);
		$this->ppl[$k] = array('ppl_id' => $id, 'ppl_active' => 1);
		return $id;
	}

	// make the rows of $table for $key_col = $key that lie in the school
	// year [start, end) equal to $want (array of array(ppl_id, enter, exit))
	function sync_members($table, $key_col, $key, $want, $start, $end, $what) {
		$id_col = $table.'_id';
		$have = q($this->db, "SELECT $id_col id, ppl_id, ppl_enter, ppl_exit FROM $table ".
			"WHERE $key_col = ? AND ppl_enter < ? AND ppl_exit > ?", array($key, $end, $start))->fetchAll();
		$wanted = array();
		foreach ($want as $w) $wanted[implode('|', $w)] = $w;
		foreach ($have as $h) {
			$k = $h['ppl_id'].'|'.$h['ppl_enter'].'|'.$h['ppl_exit'];
			if (isset($wanted[$k])) unset($wanted[$k]);
			else {
				q($this->db, "DELETE FROM $table WHERE $id_col = ?", array($h['id']));
				$this->note("$table removed", "$what ppl_id={$h['ppl_id']} {$h['ppl_enter']}-{$h['ppl_exit']}");
			}
		}
		foreach ($wanted as $w) {
			q($this->db, "INSERT INTO $table ( ppl_id, $key_col, ppl_enter, ppl_exit ) VALUES ( ?, ?, ?, ? )",
				array($w[0], $key, $w[1], $w[2]));
			$this->note("$table added", "$what ppl_id={$w[0]} {$w[1]}-{$w[2]}");
		}
	}
}

function sync_project($src, $t, $sisy, $o) {
	$d = desired($src, $sisy, $o['--tz']);
	$year_id = $t->year($d['year']);
	echo("{$sisy['sisy_project']} -> {$d['year']} (year_id $year_id): ".count($d['groups'])." groups, ".
		count($d['people'])." people\n");

	$ppl = array();
	foreach ($d['people'] as $login => $names) $ppl[$login] = $t->ppl($login, $names);

	$managed = array();	// grp_id => 1
	$afd_of_year = array();
	foreach (q($t->db, 'SELECT grp_id, afd_id FROM year2afd2grp WHERE year_id = ?', array($year_id)) as $r)
		$afd_of_year[$r['grp_id']] = $r['afd_id'];

	foreach ($d['groups'] as $g) {
		$grp_id = $t->grp($g['name'], $g['home']);
		$managed[$grp_id] = 1;

		// the afdeling
		$afd_id = $g['afd'] !== NULL ? $t->afd($g['afd']) : NULL;
		if ($afd_id === NULL) {
			if (!isset($afd_of_year[$grp_id])) echo("  warning: no afdeling for {$g['name']}\n");
		} else if (!isset($afd_of_year[$grp_id])) {
			q($t->db, 'INSERT INTO year2afd2grp ( year_id, afd_id, grp_id ) VALUES ( ?, ?, ? )',
				array($year_id, $afd_id, $grp_id));
			$t->note('year2afd2grp added', $g['name']);
		} else if ($afd_of_year[$grp_id] != $afd_id) {
			q($t->db, 'UPDATE year2afd2grp SET afd_id = ? WHERE year_id = ? AND grp_id = ?',
				array($afd_id, $year_id, $grp_id));
			$t->note('year2afd2grp changed', $g['name']);
		}

		// students
		$want = array();
		foreach ($g['students'] as $login => $ivs) foreach ($ivs as $iv) $want[] = array($ppl[$login], $iv[0], $iv[1]);
		$t->sync_members('ppl2grp', 'grp_id', $grp_id, $want, $d['start'], $d['end'], $g['name']);

		// subjects in this year, with their teachers; other subjects of the
		// group (e.g. of a stamklas) are not in this year anymore
		$wanted_g2s = array();
		foreach ($g['subjects'] as $subject => $s) {
			$g2s = $t->grp2subj($grp_id, $t->subj($subject));
			$wanted_g2s[$g2s] = 1;
			$span = $s['span'] !== NULL ? $s['span'] : array($d['start'], $d['end']);
			$y = q($t->db, 'SELECT year2grp2subj_id, grp2subj_enter, grp2subj_exit FROM year2grp2subj WHERE year_id = ? AND grp2subj_id = ?',
				array($year_id, $g2s))->fetch();
			if (!$y) {
				q($t->db, 'INSERT INTO year2grp2subj ( year_id, grp2subj_id, grp2subj_enter, grp2subj_exit ) VALUES ( ?, ?, ?, ? )',
					array($year_id, $g2s, $span[0], $span[1]));
				$t->note('year2grp2subj added', "{$g['name']} $subject");
			} else if ($y['grp2subj_enter'] != $span[0] || $y['grp2subj_exit'] != $span[1]) {
				q($t->db, 'UPDATE year2grp2subj SET grp2subj_enter = ?, grp2subj_exit = ? WHERE year2grp2subj_id = ?',
					array($span[0], $span[1], $y['year2grp2subj_id']));
				$t->note('year2grp2subj changed', "{$g['name']} $subject");
			}
			$want = array();
			foreach ($s['teachers'] as $login => $ivs) foreach ($ivs as $iv) $want[] = array($ppl[$login], $iv[0], $iv[1]);
			$t->sync_members('ppl2grp2subj', 'grp2subj_id', $g2s, $want, $d['start'], $d['end'], "{$g['name']} $subject");
		}
		remove_other_subjects($t, $year_id, $grp_id, $wanted_g2s, $d, $g['name']);
	}

	// groups of this year in kldv that are not in Zermelo
	$others = array();
	foreach ($afd_of_year as $grp_id => $afd_id) if (!isset($managed[$grp_id])) $others[] = $grp_id;
	if (count($others)) {
		if (isset($o['--prune'])) {
			foreach ($others as $grp_id) {
				$t->sync_members('ppl2grp', 'grp_id', $grp_id, array(), $d['start'], $d['end'], "grp_id=$grp_id");
				remove_other_subjects($t, $year_id, $grp_id, array(), $d, "grp_id=$grp_id");
				q($t->db, 'DELETE FROM year2afd2grp WHERE year_id = ? AND grp_id = ?', array($year_id, $grp_id));
				$t->note('year2afd2grp removed', "grp_id=$grp_id");
			}
		} else echo('  '.count($others)." groups of this year are not in Zermelo (left alone, see --prune)\n");
	}
}

// the subjects of a group in this year that are not in $wanted_g2s: out of
// year2grp2subj, and their teachers out of ppl2grp2subj (in this year)
function remove_other_subjects($t, $year_id, $grp_id, $wanted_g2s, $d, $what) {
	foreach (q($t->db, 'SELECT y.year2grp2subj_id, y.grp2subj_id FROM year2grp2subj AS y '.
			'JOIN grp2subj AS gs ON gs.grp2subj_id = y.grp2subj_id WHERE y.year_id = ? AND gs.grp_id = ?',
			array($year_id, $grp_id))->fetchAll() as $r) {
		if (isset($wanted_g2s[$r['grp2subj_id']])) continue;
		q($t->db, 'DELETE FROM year2grp2subj WHERE year2grp2subj_id = ?', array($r['year2grp2subj_id']));
		$t->note('year2grp2subj removed', "$what grp2subj_id={$r['grp2subj_id']}");
		$t->sync_members('ppl2grp2subj', 'grp2subj_id', $r['grp2subj_id'], array(), $d['start'], $d['end'], $what);
	}
}

if (realpath($_SERVER['SCRIPT_FILENAME']) == realpath(__FILE__)) {
	$o = options($argv);
	$src = connect($o['--source'], isset($o['--source-user']) ? $o['--source-user'] : NULL,
		getenv('KLDV_SOURCE_PASSWORD') !== false ? getenv('KLDV_SOURCE_PASSWORD') : NULL);
	$dst = connect($o['--target'], isset($o['--target-user']) ? $o['--target-user'] : NULL,
		getenv('KLDV_TARGET_PASSWORD') !== false ? getenv('KLDV_TARGET_PASSWORD') : NULL);

	$sql = 'SELECT s.sisy_id, s.sisy_year, s.sisy_project FROM sisys AS s WHERE EXISTS ( '.
		'SELECT 1 FROM course_versions AS cv WHERE cv.sisy_id = s.sisy_id )';
	$args = array();
	if (isset($o['--sisy'])) {
		$sql .= ' AND s.sisy_id = ?';
		$args[] = (int)$o['--sisy'];
	}
	$sisys = q($src, $sql.' ORDER BY s.sisy_year', $args)->fetchAll();
	if (!count($sisys)) fatal('no roosterproject with versions of the groups in the source (run courses.php)');

	$t = new Target($dst, isset($o['-v']));
	$dst->beginTransaction();
	foreach ($sisys as $sisy) sync_project($src, $t, $sisy, $o);
	ksort($t->count);
	foreach ($t->count as $kind => $n) echo("$kind: $n\n");
	if (!count($t->count)) echo("nothing changed\n");
	if (isset($o['--dry-run'])) {
		$dst->rollBack();
		echo("dry run: nothing written\n");
	} else $dst->commit();
}
?>
