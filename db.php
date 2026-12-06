<?php

if (!($GLOBALS['db'] = mysqli_connect(config('MYSQL_HOST'), config('MYSQL_USERNAME'),
		config('MYSQL_PASSWORD'), config('MYSQL_DBNAME')))) {
	fatal("mysqli_connect (".mysqli_connect_errno()."): ".
			mysqli_connect_error());
}

function fatal_mysqli($function_name) {
	fatal($function_name.' ('.mysqli_errno($GLOBALS['db']).'): '.mysqli_error($GLOBALS['db']));
}

if (!mysqli_set_charset($db, "utf8mb4"))
	fatal_mysqli('mysqli_set_charset');

// GROUP_CONCAT is used to build lists of ids, which must not be truncated
db_direct('SET SESSION group_concat_max_len = 16777216');

// create & execute statement
function db_vce_stmt($query, $args) {
	$refs = array();

	if (!($refs[0] = mysqli_prepare($GLOBALS['db'], $query))) fatal_mysqli('msqli_prepare');
	$refs[1] = '';

	if (mysqli_stmt_param_count($refs[0]) != count($args))
		fatal('prepared statement expects '.mysqli_stmt_param_count($refs[0]).' parameter(s) but gets '.count($args).' parameter(s): '.$query);

	// bind parameters if there are any
	if (count($args)) {
		foreach ($args as &$arg) {
			$refs[] = &$arg;
			$type = gettype($arg);
			switch ($type) {
				case 'boolean':
				case 'integer':
					$refs[1] .= 'i';
					break;
				case 'string':
					$refs[1] .= 's';
					break;
				case 'NULL':
					$refs[1] .= 'i';
					break;
				default:
					fatal('unsupported type ('.$type.') for MySQL query (only integer, boolean, NULL and string supported)');
			}
		}

		if (!call_user_func_array('mysqli_stmt_bind_param', $refs)) fatal_mysqli('mysqli_bind_param');
	}

	if (!mysqli_stmt_execute($refs[0])) fatal_mysqli('mysqli_stmt_execute');

	return $refs[0];
}

function db_ce_stmt($query) {
	// get all arguments, and discard the first
	$args = func_get_args();
	array_shift($args);

	return db_vce_stmt($query, $args);
}

function db_vquery($query, $args) {
	$stmt = db_vce_stmt($query, $args);

	if (!($res = mysqli_stmt_get_result($stmt)))
		fatal_mysqli('mysqli_stmt_get_result');

	if (!mysqli_stmt_close($stmt))
		fatal_mysqli('mysqli_stmt_close');

	return $res;
}

function db_query($query) {
	// get all arguments, and discard the first
	$args = func_get_args();
	array_shift($args);

	return db_vquery($query, $args);

}

function db_direct($query) {
	if (!(mysqli_query($GLOBALS['db'], $query))) fatal_mysqli('mysqli_query');
}

function db_build_assoc($res) {
	$out = array();
	while ($row = mysqli_fetch_assoc($res)) {
		$out[] = $row;
	}

	return $out;
}

function db_vall_assoc($query, $args) {
	return db_build_assoc(db_vquery($query, $args));
}

function db_build_assoc_rekey($res) {

	$out = array();
	while ($row = mysqli_fetch_assoc($res)) {
		$key = array_shift($row);
		if (count($row) == 1) {
			$out[$key] = array_shift($row);
		} else $out[$key] = $row;
	}

	return $out;
}

function db_vall_assoc_rekey($query, $args) {
	return db_build_assoc_rekey(db_vquery($query, $args));
}

function db_all_assoc($query) {
	// get all arguments, and discard the first
	$args = func_get_args();
	array_shift($args);

	return db_vall_assoc($query, $args);
}

function db_all_assoc_rekey($query) {
	// get all arguments, and discard the first
	$args = func_get_args();
	array_shift($args);

	return db_vall_assoc_rekey($query, $args);
}

function db_vsingle_row($query, $args) {
	$res = db_vquery($query.' LIMIT 1', $args);

	$row = mysqli_fetch_assoc($res);

	mysqli_free_result($res);

	return $row;
}

function db_single_row($query) {
	// get all arguments, and discard the first
	$args = func_get_args();
	array_shift($args);

	return db_vsingle_row($query, $args);
}

function db_vsingle_field($query, $args) {
	$row = db_vsingle_row($query, $args);

	if (!is_array($row)) return false; // no row

	if (!count($row)) fatal('first element of result row array not set?!?!?');

	// reset returns the first element of the array
	return reset($row);
}

function db_single_field($query) {
	// get all arguments, and discard the first
	$args = func_get_args();
	array_shift($args);

	return db_vsingle_field($query, $args);
}

function db_vexec($query, $args) {
	$stmt = db_vce_stmt($query, $args);

	if (($affected_rows = mysqli_stmt_affected_rows($stmt)) < 0)
		fatal_mysqli('mysqli_affected_rows');

	mysqli_stmt_close($stmt);

	return $affected_rows;
}

function db_exec($query) {
	$args = func_get_args();
	array_shift($args);

	return db_vexec($query, $args);
}

function db_get_id_new($id_name, $table) {
	$args = func_get_args();
	array_shift($args);
	array_shift($args);

	$argc = count($args);

	if ($argc%2) fatal('number of args to db_get_id after $table must be even');

	// build "INSERT SET ... ON DUPLICATE KEY UPDATE $id_name = LAST_INSERT_ID($id_name) ..."
	// this query leads to holes in the id range ON DUPLICATE KEY,
	// so we try to find the record with a normal SELECT, once that fails, we
	// do the INSERT
	$set = array();
	$values = array();
	for ($i = 0; $i < $argc; $i += 2) {
		$set[] =& $args[$i];
		if (strpos($args[$i], '?') !== false) $values[] =& $args[$i+1];
	}
	
	$where = implode(' AND ', $set);
	$set = implode(', ', $set);
	$double = array_merge($values, $values);
	$id = db_vsingle_field("SELECT $id_name FROM $table WHERE $where", $values);
	if ($id) return $id;

	// while the row was not found, someone else could have inserted it this moment
	// so, we still allow it to exist (and get the id also in that case)
	db_vexec(<<<EOQ
INSERT INTO $table SET $set
ON DUPLICATE KEY UPDATE $id_name = LAST_INSERT_ID($id_name), $set
EOQ
	, $double);

	return db_last_insert_id();
}

function db_get_id($id_name, $table) {
	$args = func_get_args();
	array_shift($args);
	array_shift($args);

	$argc = count($args);

	if ($argc%2) fatal('number of args to db_get_id after $table must be even');

	// build insert and select queries

	$insert = $id_name.' = NULL';
	$select = 'TRUE';
	$values = array();

	for ($i = 0; $i < $argc; $i += 2) {
		$insert .= ', '.$args[$i].' = ?';
		$select .= ' AND '.$args[$i].' = ?';
		$values[] = &$args[$i+1];
	}

	// no LOCK TABLES here: it implicitly commits the running transaction;
	// all writers that could race (sync.php, update.php) hold the
	// 'appointments' lock (see lock_acquire()), and tables where
	// a web request can insert (entities, users, sisys) have a unique key,
	// so INSERT IGNORE + a locking re-read handles the remaining races
	$id = db_vsingle_field('SELECT '.$id_name.' FROM '.$table.' WHERE '.$select, $values);
	if ($id) return $id;

	if (db_vexec('INSERT IGNORE INTO '.$table.' SET '.$insert, $values) == 1)
		return db_last_insert_id();

	// someone else inserted it concurrently, a locking read sees committed rows
	$res = db_vquery('SELECT '.$id_name.' FROM '.$table.' WHERE '.$select.
		' LIMIT 1 LOCK IN SHARE MODE', $values);
	$row = mysqli_fetch_row($res);
	mysqli_free_result($res);
	if (!$row || !$row[0]) fatal("db_get_id: unable to insert or find row in $table");
	$id = $row[0];

	return $id;
}

function db_begin() {
	if (!mysqli_begin_transaction($GLOBALS['db'])) fatal_mysqli('mysqli_begin_transaction');
}

function db_commit() {
	if (!mysqli_commit($GLOBALS['db'])) fatal_mysqli('mysqli_commit');
}

function db_rollback() {
	// may be called after an error, so do not call fatal() here
	@mysqli_rollback($GLOBALS['db']);
}

function db_last_insert_id() {
        return mysqli_insert_id($GLOBALS['db']);
}

function from_unixtime($time) {
	return db_single_field("SELECT FROM_UNIXTIME(?)", $time);
}

function db_dump_result($res, $show_table_names = 0) {
	echo("<table>\n<thead>\n<tr>");

	while (($finfo = $res->fetch_field())) {
		echo('<th>');
		if ($show_table_names) echo($finfo->table.'<br>');
		echo($finfo->name.'</th>');
	}
	echo("</thead>\n<tbody>\n");

	while (($row = mysqli_fetch_array($res, MYSQLI_NUM))) {
		echo('<tr>');
		foreach ($row as $data) {
			if ($data === NULL) echo('<td><i>NULL</i></td>');
			else echo('<td>'.$data.'</td>');
		}
		echo("<tr>\n");
	}
	echo("</tbody>\n");
	echo("</table>\n");

	// reset result, so that it can be traversed again
	mysqli_field_seek($res, 0);
	mysqli_data_seek($res, 0);
}
