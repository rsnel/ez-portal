#!/usr/bin/php
<?php
// dump2sqlite.php: make an SQLite database from a phpMyAdmin dump of the
// kldv database (MariaDB), to try kldv-sync.php locally
//
// usage: dump2sqlite.php DUMP.sql DB.sqlite
//
// the tables get their columns, primary keys (AUTO_INCREMENT becomes
// INTEGER PRIMARY KEY) and unique keys; text columns compare without
// regard to case (COLLATE NOCASE), like the _ci collations of MariaDB
if ($argc != 3) {
	fwrite(STDERR, "usage: dump2sqlite.php DUMP.sql DB.sqlite\n");
	exit(1);
}
$sql = file_get_contents($argv[1]);
if ($sql === false) exit(1);
if (file_exists($argv[2])) unlink($argv[2]);
$db = new PDO('sqlite:'.$argv[2], NULL, NULL, array(PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION));

// keys: ALTER TABLE `t` ADD PRIMARY KEY (`c`), ADD UNIQUE KEY `k` (`a`,`b`), ...
$primary = array();
$unique = array();
preg_match_all('/ALTER TABLE `(\w+)`\n(  ADD .*?);\n/s', $sql, $alters, PREG_SET_ORDER);
foreach ($alters as $a) {
	if (preg_match('/ADD PRIMARY KEY \(`(\w+)`\)/', $a[2], $m)) $primary[$a[1]] = $m[1];
	preg_match_all('/ADD UNIQUE KEY `\w+` \(([^)]*)\)/', $a[2], $us);
	foreach ($us[1] as $u) $unique[$a[1]][] = str_replace('`', '', $u);
}

preg_match_all('/CREATE TABLE `(\w+)` \((.*?)\n\) ENGINE/s', $sql, $tables, PREG_SET_ORDER);
foreach ($tables as $t) {
	$cols = array();
	foreach (explode("\n", trim($t[2])) as $line) {
		if (!preg_match('/^\s*`(\w+)` (\w+)(.*?),?$/', $line, $m)) continue;
		$type = in_array($m[2], array('int', 'bigint', 'tinyint', 'smallint')) ? 'INTEGER' :
			($m[2] == 'timestamp' ? 'TEXT' : 'TEXT COLLATE NOCASE');
		$def = '';
		if (preg_match('/DEFAULT (\'[^\']*\'|[0-9]+|NULL)/', $m[3], $d)) $def = ' DEFAULT '.$d[1];
		if (isset($primary[$t[1]]) && $primary[$t[1]] == $m[1]) $cols[] = "{$m[1]} INTEGER PRIMARY KEY AUTOINCREMENT";
		else $cols[] = "{$m[1]} $type".(strpos($m[3], 'NOT NULL') !== false ? ' NOT NULL' : '').$def;
	}
	$db->exec("CREATE TABLE {$t[1]} (".implode(', ', $cols).')');
	if (isset($unique[$t[1]])) foreach ($unique[$t[1]] as $i => $u)
		$db->exec("CREATE UNIQUE INDEX {$t[1]}_u$i ON {$t[1]} ($u)");
}

// the data
$db->beginTransaction();
preg_match_all('/INSERT INTO `(\w+)` \(([^)]*)\) VALUES\n(.*?);\n/s', $sql, $inserts, PREG_SET_ORDER);
$rows = 0;
foreach ($inserts as $ins) {
	// MySQL escapes \' and \\ in strings, SQL(ite) doubles the quote
	$values = preg_replace_callback("/'((?:[^'\\\\]|\\\\.)*)'/s", function ($m) {
		return "'".str_replace("'", "''", stripcslashes($m[1]))."'";
	}, $ins[3]);
	$db->exec('INSERT INTO '.$ins[1].' ('.str_replace('`', '', $ins[2]).') VALUES '.$values);
	$rows += substr_count($ins[3], "),\n(") + 1;
}
// indexes for the queries of kldv-sync.php
foreach (array('ppl2grp (grp_id)', 'ppl2grp2subj (grp2subj_id)', 'year2grp2subj (year_id, grp2subj_id)',
		'year2afd2grp (year_id)') as $i => $ix) $db->exec("CREATE INDEX ix$i ON $ix");
$db->commit();
echo(count($tables)." tables, about $rows rows\n");
?>
