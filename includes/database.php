<?php
/**
 * Dumps and restores the database.
 *
 * The dump is plain SQL with one statement per line, so any other tool can read it too.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.DB, PluginCheck.Security.DirectDB, WordPress.WP.AlternativeFunctions -- A backup reads and writes whole tables and streams large files.

// Last line of a dump. Without it the file was cut short, and must not be restored.
const END_MARK = '-- End of the backup';

/**
 * Writes to the dump, or stops: a full disk must not leave a backup that only looks complete.
 *
 * @param resource $out  File.
 * @param string   $text Text.
 * @throws \Exception When not everything is written.
 */
function write( $out, $text ) {
	if ( strlen( $text ) !== gzwrite( $out, $text ) ) {
		throw new \Exception( esc_html__( 'The database file could not be written. The disk may be full.', 'openplug-backup' ) );
	}
}

/**
 * A table name as the server compares it. Some servers don't tell capital letters from small ones.
 *
 * @param string $name Table.
 * @return string
 */
function fold( $name ) {
	static $folds = null;
	if ( null === $folds ) {
		$folds = '0' !== (string) $GLOBALS['wpdb']->get_var( 'SELECT @@lower_case_table_names' );
	}
	return $folds ? strtolower( $name ) : $name;
}

/**
 * Whether a table name starts like those of this site.
 *
 * @param string $name Table.
 * @return bool
 */
function is_ours( $name ) {
	return 0 === strpos( fold( $name ), fold( $GLOBALS['wpdb']->base_prefix ) );
}

/**
 * Tables that belong to another WordPress.
 *
 * It may share the database, with a longer prefix that starts like ours, as wp_ and wp_shop_. A
 * restore would bring that site back in time too. It may have no users of its own, when it shares ours: then it is
 * known by all the other tables of a WordPress. Not with a number, as wp_2_: that is a site of a network, ours.
 * When its prefix does not end with an underscore, as wp_w, wp_wc_orders is ours: surely of that site are only the
 * tables that every WordPress has, and those that we have too with our prefix.
 *
 * @param string[] $list Tables that start like ours.
 * @return string[]
 */
function foreign( array $list ) {
	global $wpdb;
	$names  = array_flip( array_map( __NAMESPACE__ . '\\fold', $list ) );
	$ours   = fold( $wpdb->base_prefix );
	$others = array();
	foreach ( array_keys( $names ) as $table ) {
		$prefix = substr( $table, 0, -strlen( 'options' ) );
		if ( $prefix . 'options' !== $table || $prefix === $ours || ! isset( $names[ $prefix . 'posts' ] ) ) {
			continue;
		}
		$whole = ! preg_match( '/^\d+_$/D', (string) substr( $prefix, strlen( $ours ) ) );
		foreach ( array( 'postmeta', 'comments', 'commentmeta', 'terms', 'term_taxonomy', 'term_relationships' ) as $one ) {
			$whole = $whole && isset( $names[ $prefix . $one ] );
		}
		if ( $whole || isset( $names[ $prefix . 'users' ], $names[ $prefix . 'usermeta' ] ) ) {
			$others[] = $prefix;
		}
	}
	$known = array_merge( $wpdb->tables, $wpdb->global_tables, $wpdb->ms_global_tables );
	return array_values(
		array_filter(
			$list,
			function ( $table ) use ( $others, $known, $names, $ours ) {
				foreach ( $others as $prefix ) {
					$rest = (string) substr( fold( $table ), strlen( $prefix ) );
					if ( 0 === strpos( fold( $table ), $prefix ) && ( '_' === substr( $prefix, -1 ) || in_array( $rest, $known, true ) || isset( $names[ $ours . $rest ] ) ) ) {
						return true;
					}
				}
				return false;
			}
		)
	);
}

/**
 * Tables of this WordPress.
 *
 * @param string[]|null $apart Gets those that start like ours and are not copied: of another WordPress, counters
 *                             that only some databases have, or with a backtick in their name.
 * @return string[]
 * @throws \Exception When the list is not credible: a backup without tables must not look like one.
 */
function tables( &$apart = null ) {
	global $wpdb;
	$list  = array();
	$apart = array();
	foreach ( (array) $wpdb->get_results( 'SHOW FULL TABLES', ARRAY_N ) as $row ) {
		if ( ! is_ours( $row[0] ) ) {
			continue;
		}
		if ( strpos( $row[0], '`' ) ) {
			$apart[] = $row[0];
		} elseif ( in_array( $row[1], array( 'BASE TABLE', 'SYSTEM VERSIONED' ), true ) ) {
			$list[] = $row[0];
		} elseif ( 'SEQUENCE' === $row[1] ) {
			$apart[] = $row[0];
		}
	}
	$foreign = foreign( $list );
	$apart   = array_merge( $apart, $foreign );
	$list    = array_values( array_diff( $list, $foreign ) );
	if ( '' !== $wpdb->last_error || ! in_array( fold( $wpdb->options ), array_map( __NAMESPACE__ . '\\fold', $list ), true ) ) {
		throw new \Exception( esc_html( trim( __( 'The database did not give the list of its tables.', 'openplug-backup' ) . ' ' . $wpdb->last_error ) ) );
	}
	return $list;
}

/**
 * Links from a table to others, as written by SHOW CREATE TABLE. Also the pattern to take them out.
 */
const LINK = '/,\s*(CONSTRAINT `([^`]+)` FOREIGN KEY \([^()]+\) REFERENCES (?:`[^`]+`\.)?`([^`]+)` \([^()]+\)(?: ON (?:DELETE|UPDATE) (?:CASCADE|SET NULL|SET DEFAULT|RESTRICT|NO ACTION))*)/';

/**
 * Sets the connection so that values come and go exactly as they are.
 *
 * @param bool   $utc     Whether dates that depend on the time zone travel in UTC.
 * @param string $charset How texts travel. Empty: as the site does, which on some sites loses letters.
 * @return callable Puts the connection back as it was.
 */
function prepare_connection( $utc, $charset ) {
	global $wpdb;
	$was   = $wpdb->get_row( 'SELECT @@SESSION.sql_mode AS mode, @@SESSION.time_zone AS zone, @@SESSION.collation_connection AS sorted' );
	$names = mysqli_character_set_name( $wpdb->dbh );
	set_connection( $utc, $charset );
	return function () use ( $wpdb, $was, $names ) {
		mysqli_set_charset( $wpdb->dbh, $names );
		if ( $was ) {
			mysqli_query( $wpdb->dbh, "SET foreign_key_checks = 1, sql_mode = '" . mysqli_real_escape_string( $wpdb->dbh, $was->mode ) . "', time_zone = '" . mysqli_real_escape_string( $wpdb->dbh, $was->zone ) . "', collation_connection = '" . mysqli_real_escape_string( $wpdb->dbh, $was->sorted ) . "'" );
		}
		mysqli_query( $wpdb->dbh, 'SET SESSION innodb_strict_mode = DEFAULT' );
	};
}

/**
 * Does what prepare_connection() says.
 *
 * @param bool   $utc     See there.
 * @param string $charset See there.
 */
function set_connection( $utc, $charset ) {
	global $wpdb;
	if ( '' !== $charset ) {
		mysqli_set_charset( $wpdb->dbh, $charset );
	}
	mysqli_query( $wpdb->dbh, "SET foreign_key_checks = 0, sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" . ( $utc ? ", time_zone = '+00:00'" : '' ) );
	// Tables made when the server was less strict must come back too. Not allowed everywhere: alone, so that the rest is.
	mysqli_query( $wpdb->dbh, 'SET SESSION innodb_strict_mode = 0' );
}

/**
 * Number of the connection. WordPress opens another one by itself when the server closes it, and the
 * new one knows nothing of what was set.
 *
 * @return int
 */
function connection() {
	return mysqli_thread_id( $GLOBALS['wpdb']->dbh );
}

/**
 * A name as it is written in SQL.
 *
 * @param string $name Column.
 * @return string
 */
function quoted( $name ) {
	return '`' . str_replace( '`', '``', $name ) . '`';
}

/**
 * What must be known to copy a table.
 *
 * @param string $table Table.
 * @return array{types:array,computed:array,key:string[],rows:int}|null Null when it is not there any more.
 * @throws \Exception When the database does not answer.
 */
function describe( $table ) {
	global $wpdb;
	$types    = array();
	$computed = array();
	$keys     = array();
	$bad      = array();
	$columns  = $wpdb->get_results( $wpdb->prepare( 'SHOW COLUMNS FROM %i', $table ) );
	if ( ! $columns ) {
		return database_error( $table );
	}
	foreach ( $columns as $column ) {
		$types[ $column->Field ] = strtolower( strtok( $column->Type, '( ' ) );
		if ( preg_match( '/VIRTUAL|STORED|PERSISTENT/i', $column->Extra ) ) {
			$computed[ $column->Field ] = true;
		}
	}
	// The primary key comes first. Without one, another that tells every row from the others does the same.
	foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SHOW INDEX FROM %i WHERE Non_unique = 0', $table ) ) as $part ) {
		$name                      = $part->Column_name;
		$keys[ $part->Key_name ][] = $name;
		// Empty values can repeat, and some types don't compare well.
		if ( 'YES' === $part->Null || ! isset( $types[ $name ] ) || isset( $computed[ $name ] ) || preg_match( '/float|double|real|json/', $types[ $name ] ) ) {
			$bad[ $part->Key_name ] = true;
		}
	}
	$keys = array_diff_key( $keys, $bad );
	// Fewer rows at a time when they are large, to stop in time.
	$status = $wpdb->get_row( $wpdb->prepare( 'SHOW TABLE STATUS LIKE %s', $wpdb->esc_like( $table ) ) );
	$weight = $status ? (int) $status->Avg_row_length : 0;
	$rows   = max( 5, min( 500, (int) ( 8 * MB_IN_BYTES / max( 1, $weight ) ) ) );
	if ( ! $keys ) {
		$rows = PHP_INT_MAX; // Rows added or deleted between two readings move the others: all in one, see dump_step().
	}
	return array(
		'types'    => $types,
		'computed' => $computed,
		'key'      => $keys ? reset( $keys ) : array(),
		'rows'     => $rows,
	);
}

/**
 * Tells a table deleted in the meantime from one that can't be read.
 *
 * @param string $table Table.
 * @return null
 * @throws \Exception When the table is there and can't be read.
 */
function database_error( $table ) {
	global $wpdb;
	if ( 1146 === mysqli_errno( $wpdb->dbh ) ) {
		return null;
	}
	/* translators: 1: table name, 2: database error. */
	throw new \Exception( esc_html( sprintf( __( 'The table %1$s cannot be read: %2$s', 'openplug-backup' ), $table, mysqli_error( $wpdb->dbh ) ? mysqli_error( $wpdb->dbh ) : __( 'unknown error', 'openplug-backup' ) ) ) );
}

/**
 * Whether a type of column holds bytes and not text.
 *
 * @param string $type Type.
 * @return bool
 */
function is_binary( $type ) {
	return (bool) preg_match( '/blob|binary|bit|geometry|point|polygon|linestring|geomcollection|vector/', $type );
}

/**
 * A value as it is written in SQL.
 *
 * @param string|null $value Value.
 * @param string      $type  Type of its column.
 * @return string
 */
function literal( $value, $type ) {
	global $wpdb;
	if ( null === $value ) {
		return 'NULL';
	}
	if ( 'bit' === $type && ctype_digit( $value ) ) {
		return $value; // PHP receives it as a number.
	}
	if ( 'decimal' === $type && is_numeric( $value ) ) {
		return $value; // Between quotes, a long one would be compared without its last digits.
	}
	if ( is_binary( $type ) ) {
		return '' === $value ? "''" : '0x' . bin2hex( $value );
	}
	return "'" . mysqli_real_escape_string( $wpdb->dbh, $value ) . "'";
}

/**
 * Condition for the rows after a given one. Rows added or deleted in the meantime don't move the others.
 *
 * @param string[] $key   Columns of the primary key, see sorted().
 * @param array    $last  Their values in the last row, as they are written in SQL.
 * @return string
 */
function after( array $key, array $last ) {
	$parts = array();
	$equal = '';
	foreach ( $key as $i => $column ) {
		$parts[] = "($equal$column > {$last[ $i ]})";
		$equal  .= "$column = {$last[ $i ]} AND ";
	}
	return "WHERE {$key[0]} >= {$last[0]} AND (" . implode( ' OR ', $parts ) . ')';
}

/**
 * A column of the key as it is compared. Lists of words sort by their number, and compare by their text.
 *
 * @param string $name Column.
 * @param string $type Its type.
 * @return string
 */
function sorted( $name, $type ) {
	return preg_match( '/^(enum|set)$/', $type ) ? '(' . quoted( $name ) . ' + 0)' : quoted( $name );
}

/**
 * Closes a dump, and checks that it is all on the disk: when that is full, PHP does not say it here.
 *
 * @param resource $out    File.
 * @param string   $file   Its path.
 * @param int      $length Bytes written since it was opened, before making them smaller.
 * @throws \Exception When something is lacking.
 */
function close_dump( $out, $file, $length ) {
	gzclose( $out );
	clearstatcache( true, $file );
	$size = (int) filesize( $file );
	// The last four bytes say how much there is inside.
	$end = $size > 4 ? unpack( 'V', (string) file_get_contents( $file, false, null, $size - 4 ) ) : false;
	if ( $length && ( ! $end || ( $length & 0xFFFFFFFF ) !== $end[1] ) ) {
		throw new \Exception( esc_html__( 'The database file could not be written. The disk may be full.', 'openplug-backup' ) );
	}
}

/**
 * Copies the database, some rows at a time.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When the dump cannot be written, or something cannot be read.
 */
function dump_step( $job, $end ) {
	$at = $job['at'] + array(
		'tables' => null,
		'table'  => 0,
		'last'   => null,
		'offset' => 0,
		'bytes'  => 0,
		'sql'    => 0,
	);
	if ( null === $at['tables'] ) {
		$at['tables'] = tables( $job['apart'] );
	}
	if ( isset( $job['tries'] ) && $job['tries'] > 1 ) {
		$at['pieces'] = $at['table']; // The server stopped us here. Without a key it can only be read in pieces, and checked.
	}
	$file   = folder() . '/' . $job['id'] . '/database.sql.gz';
	$before = $at['sql'];
	// A step that the server killed may have written something: it starts again from where the last whole one ended.
	$raw = fopen( $file, 'c' );
	if ( ! $raw || ! ftruncate( $raw, $at['bytes'] ) || ! fclose( $raw ) ) {
		throw new \Exception( esc_html__( 'The backup folder cannot be written.', 'openplug-backup' ) );
	}
	$out = gzopen( $file, 'ab6' );
	if ( ! $out ) {
		throw new \Exception( esc_html__( 'The backup folder cannot be written.', 'openplug-backup' ) );
	}
	$sql  = $before;
	$put  = function ( $text ) use ( $out, &$sql ) {
		write( $out, $text );
		$sql += strlen( $text );
	};
	$back = prepare_connection( true, 'utf8mb4' );

	$at['connection'] = connection();

	$first = true; // On a slow database, getting here may take all the time: a step always does some work, or it would never end.
	try {
		while ( $at['table'] < count( $at['tables'] ) && ( $first || microtime( true ) < $end ) ) {
			$at    = dump_rows( $at, $put );
			$first = false;
		}
	} finally {
		$back();
	}
	$over = $at['table'] >= count( $at['tables'] );
	if ( $over ) {
		$put( END_MARK . "\n" );
	}
	close_dump( $out, $file, $sql - $before );
	$at['bytes'] = filesize( $file );
	$at['sql']   = $sql;
	if ( ! empty( $at['moved'] ) ) {
		$job['loose'] = $at['moved'];
		/* translators: %s: names of tables. */
		$job['note'] = sprintf( __( 'These tables changed while they were being copied in pieces, and have no key to follow their rows: some may be missing or twice. %s. Make a backup at a quieter time.', 'openplug-backup' ), implode( ', ', $at['moved'] ) );
	}

	$job['at']       = $at;
	$job['progress'] = 30 * $at['table'] / max( 1, count( $at['tables'] ) );
	if ( $over ) {
		$job = add_part( $job, 'database.sql.gz' );

		$job['sql']   = $sql;
		$job['at']    = array();
		$job['phase'] = array_diff( $job['what'], array( 'database' ) ) ? 'scan' : 'finish';
	}
	return $job;
}

/**
 * Copies some rows of one table.
 *
 * @param array    $at  Where the copy has arrived.
 * @param callable $put Writes a text in the dump.
 * @return array Where it has arrived now.
 * @throws \Exception When the table cannot be read.
 */
function dump_rows( array $at, $put ) {
	global $wpdb;
	$table = $at['tables'][ $at['table'] ];
	$about = describe( $table );
	$gone  = null === $about;
	$over  = array(
		'table'  => $at['table'] + 1,
		'last'   => null,
		'offset' => 0,
		'count'  => null,
	) + $at;
	$pieces = ! $gone && ! $about['key'] && isset( $at['pieces'] ) && $at['pieces'] === $at['table'];
	if ( $pieces ) {
		$about['rows'] = 5000;
		$at           += array( 'count' => null );
		$at['count']   = 0 === $at['offset'] ? (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) : $at['count'];
	}
	if ( ! $gone && null === $at['last'] && 0 === $at['offset'] ) {
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $table ), ARRAY_N );
		$gone   = ! $create && null === database_error( $table );
		if ( ! $gone ) {
			$put( "DROP TABLE IF EXISTS `$table`;\n" . preg_replace( '/\s*\n\s*/', ' ', $create[1] ) . ";\n" );
		}
	}
	if ( $gone ) { // Deleted in the meantime.
		return $over;
	}

	// Each column by its name: an asterisk leaves out the hidden ones without a word.
	$types = array_diff_key( $about['types'], $about['computed'] );
	$order = array_keys( $types );
	$names = implode( ', ', array_map( __NAMESPACE__ . '\\quoted', $order ) );
	$cells = array();
	foreach ( $types as $name => $type ) {
		$cells[] = quoted( $name ) . ( 'float' === $type ? ' + 0e0' : '' ); // Alone, it comes with six digits.
	}
	$keys = array();
	foreach ( $about['key'] as $name ) {
		$keys[] = sorted( $name, $types[ $name ] );
	}
	$cells = array_merge( $cells, $keys ); // Where to go on from. It is not written.
	$query = 'SELECT ' . implode( ', ', $cells ) . " FROM `$table` ";
	if ( $keys ) {
		$query .= ( null === $at['last'] ? '' : after( $keys, $at['last'] ) ) . ' ORDER BY ' . implode( ', ', array_map( __NAMESPACE__ . '\\quoted', $about['key'] ) ) . " LIMIT {$about['rows']}";
	} else {
		// Without indexes the rows come always in the order of the table. With one, each time in another.
		$query .= "USE INDEX () LIMIT {$about['rows']} OFFSET " . (int) $at['offset'];
	}
	if ( ! isset( $at['connection'] ) || connection() !== $at['connection'] ) {
		set_connection( true, 'utf8mb4' );
		$at['connection'] = connection();
	}

	// One row at a time in the memory of PHP: many large ones together would not fit.
	$rows   = mysqli_query( $wpdb->dbh, $query, MYSQLI_USE_RESULT );
	$count  = 0;
	$last   = array();
	$values = array();
	$length = 0;
	$flush  = function () use ( &$values, &$length, $put, $table, $names ) {
		if ( $values ) {
			$put( "INSERT INTO `$table` ($names) VALUES " . implode( ',', $values ) . ";\n" );
		}
		$values = array();
		$length = 0;
	};
	try {
		$row = $rows ? mysqli_fetch_row( $rows ) : null;
		while ( $row ) {
			++$count;
			$last  = array_splice( $row, count( $order ) );
			$row   = array_combine( $order, $row );
			$cells = array();
			$large = array();
			// A row can be too long also with many values that are not.
			$limit = array_sum( array_map( 'strlen', array_filter( $row, 'is_string' ) ) ) > MB_IN_BYTES ? 64 * KB_IN_BYTES : MB_IN_BYTES;
			foreach ( $row as $name => $value ) {
				if ( null !== $value && strlen( $value ) > $limit ) {
					$large[ $name ] = '@openplug_' . count( $large );
					$cells[]        = is_binary( $types[ $name ] ) ? $large[ $name ] : "CONVERT({$large[ $name ]} USING utf8mb4)";
				} else {
					$cells[] = literal( $value, $types[ $name ] );
				}
			}
			$large && $flush();
			foreach ( $large as $name => $variable ) {
				// In pieces: written in SQL a value is longer, and databases refuse what is over their limit.
				foreach ( str_split( $row[ $name ], MB_IN_BYTES ) as $i => $piece ) {
					$put( "SET $variable = " . ( $i ? "CONCAT($variable, 0x" . bin2hex( $piece ) . ')' : '0x' . bin2hex( $piece ) ) . ";\n" );
				}
			}
			$values[] = '(' . implode( ',', $cells ) . ')';
			$length  += strlen( end( $values ) );
			if ( $large || $length > 500000 ) {
				$flush();
			}
			foreach ( $large as $variable ) {
				$put( "SET $variable = NULL;\n" );
			}
			$row = mysqli_fetch_row( $rows );
		}
		if ( mysqli_errno( $wpdb->dbh ) ) {
			database_error( $table );
			return $over; // Deleted in the meantime.
		}
	} finally {
		$rows && mysqli_free_result( $rows );
	}
	$flush();
	if ( ! $count || ( ! $about['key'] && $count < $about['rows'] ) ) {
		if ( $pieces && ( $at['offset'] + $count !== $at['count'] || (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $table ) ) !== $at['count'] ) ) {
			$over['moved'][] = $table;
		}
		return $over;
	}
	$at['offset'] += $count;
	if ( $keys ) {
		$at['last'] = array();
		foreach ( $about['key'] as $i => $name ) {
			$at['last'][] = quoted( $name ) === $keys[ $i ] ? literal( $last[ $i ], $types[ $name ] ) : (int) $last[ $i ];
		}
	}
	return $at;
}

/**
 * Whether a line of the dump is a piece of a large value, and nothing else.
 *
 * @param string $line Line.
 * @return bool
 */
function is_piece( $line ) {
	if ( ! preg_match( '/^SET @openplug_\d+ = (NULL|0x|CONCAT\(@openplug_\d+, 0x)/', $line, $start ) ) {
		return false;
	}
	$rest = strlen( $start[0] ) + strspn( $line, '0123456789abcdef', strlen( $start[0] ) );
	return ( 'C' === $start[1][0] ? ');' : ';' ) === rtrim( substr( $line, $rest ) );
}

/**
 * Ways of sorting and character sets that only some databases know, in words that all of them do. A
 * backup may come back on a server with another kind of database.
 *
 * @param string $create Statement that makes a table.
 * @return string
 */
function translate_collations( $create ) {
	$create = preg_replace_callback(
		'/(COLLATE[ =])(?:\w+_)?(?:0900|uca1400)_(\w+)/i',
		function ( $found ) {
			return $found[1] . ( preg_match( '/(?:_cs|bin)$/', $found[2] ) ? 'utf8mb4_bin' : 'utf8mb4_unicode_520_ci' );
		},
		$create
	);
	return preg_replace( '/\butf8mb3(?=\b|_)/', 'utf8', $create );
}

/**
 * Runs some statements of the dump on new tables. The live ones change only at the very end, all at once.
 *
 * Links between tables are taken out and put back by finish_tables(): their names must be unique in the
 * database, and here they would still point to the live tables.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When a statement fails.
 */
function import_step( $job, $end ) {
	global $wpdb;
	if ( ! $job['at'] ) {
		$old = find_temporary( 'old' );
		if ( $old ) {
			/* translators: %s: names of tables. */
			throw new \Exception( esc_html( sprintf( __( 'The database holds tables of a restore that could not finish, and they may be the only copy of something: %s. If your site is in order, delete them, for example with the database tool of your hosting, then restore again. Nothing was changed.', 'openplug-backup' ), implode( ', ', $old ) ) ) );
		}
		drop_tables( 'new' ); // Of another restore.
	}
	if ( $job['tries'] > 1 ) {
		drop_tables( 'new' ); // The server killed a step: some rows may be there already.
		$job['new']   = array();
		$job['at']    = array();
		$job['again'] = 1 + ( isset( $job['again'] ) ? $job['again'] : 0 );
		if ( $job['again'] > 5 ) { // From the beginning each time, it would never end.
			throw new \Exception( esc_html__( 'The server stopped the work five times while preparing the database. Ask your hosting for a longer PHP time limit. Nothing was changed.', 'openplug-backup' ) );
		}
	}
	$new = ( isset( $job['new'] ) ? $job['new'] : array() ) + array(
		'names' => array(),
		'links' => array(),
	);
	$at  = $job['at'] + array(
		'position' => 0,
		'whole'    => false,
	);
	$in  = gzopen( folder() . '/' . $job['id'] . '/database.sql.gz', 'rb' );
	if ( ! $in || -1 === gzseek( $in, $at['position'] ) ) {
		throw new \Exception( esc_html__( 'The database file of this backup cannot be read. Nothing was changed.', 'openplug-backup' ) );
	}
	$back    = prepare_connection( ! empty( $job['utc'] ), isset( $job['charset'] ) ? $job['charset'] : '' );
	$end     = max( $end, microtime( true ) + 3 ); // Going back to where it was may take long. It must do some work too.
	$over    = false;
	$message = '';
	$holds   = false; // Whether the connection holds a large value, that the next one would not have.
	while ( $holds || microtime( true ) < $end ) {
		$line = gzgets( $in );
		if ( false === $line ) {
			$over = true;
			break;
		}
		if ( END_MARK === rtrim( $line ) ) {
			$at['whole'] = true;
			continue;
		}
		if ( is_piece( $line ) ) {
			$holds = ' = NULL;' !== substr( rtrim( $line ), -8 );
			// Over its limit the database does not stop: it warns, and the value would be empty.
			if ( ! mysqli_query( $wpdb->dbh, $line ) || mysqli_warning_count( $wpdb->dbh ) ) {
				$message = __( 'this database does not accept values as large as those of the backup (max_allowed_packet)', 'openplug-backup' );
				break;
			}
			continue;
		}
		if ( ! preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `([^`]+)`/', $line, $found ) || ! is_ours( $found[2] ) ) {
			continue;
		}
		if ( ! isset( $new['names'][ $found[2] ] ) ) {
			$new['names'][ $found[2] ] = temporary( 'new' ) . count( $new['names'] );
		}
		$rest = substr( rtrim( $line, ";\r\n" ), strlen( $found[0] ) );
		// Each says only what we write. A second table after the first would be a live one.
		if ( ! preg_match( array( 'DROP TABLE IF EXISTS' => '/^$/D', 'CREATE TABLE' => '/^ \(/', 'INSERT INTO' => '/^ \(`(?:[^`]++|``)++`(?:, `(?:[^`]++|``)++`)*+\) VALUES \(/' )[ $found[1] ], $rest ) ) {
			/* translators: %s: name of a table. */
			$message = sprintf( __( 'what it says of the table %s is not what a backup says', 'openplug-backup' ), $found[2] );
			break;
		}
		if ( 'CREATE TABLE' === $found[1] ) {
			$rest = preg_replace_callback(
				LINK,
				function ( $link ) use ( &$new, $found ) {
					$new['links'][] = array( $found[2], $link[1], $link[2] );
					return '';
				},
				$rest
			);
			$rest = preg_replace( '/,(\s*)CONSTRAINT `[^`]+` CHECK \(/', ',$1CHECK (', $rest ); // The server gives a new name.
		}
		$start = $found[1] . ' `' . $new['names'][ $found[2] ] . '`';
		$ok    = mysqli_query( $wpdb->dbh, $start . $rest );
		if ( ! $ok && 'CREATE TABLE' === $found[1] && in_array( mysqli_errno( $wpdb->dbh ), array( 1115, 1273 ), true ) ) {
			$ok = mysqli_query( $wpdb->dbh, $start . translate_collations( $rest ) );
		}
		if ( ! $ok && 'CREATE TABLE' === $found[1] && in_array( mysqli_errno( $wpdb->dbh ), array( 1031, 1118, 1478 ), true ) ) {
			$ok = mysqli_query( $wpdb->dbh, $start . preg_replace( '/ ROW_FORMAT=\w+/', ' ROW_FORMAT=DYNAMIC', translate_collations( $rest ) ) ); // Its way of storing rows is not accepted any more.
		}
		$error = $ok ? '' : mysqli_error( $wpdb->dbh );
		if ( ! $ok && 'INSERT INTO' === $found[1] && 1062 === mysqli_errno( $wpdb->dbh ) ) {
			$twice = insert_again( $new['names'][ $found[2] ], $rest );
			$ok    = null !== $twice;

			$job['twice'] = (int) $twice + ( isset( $job['twice'] ) ? $job['twice'] : 0 );
		}
		if ( ! $ok ) {
			$message = $error;
			break;
		}
	}
	$at['position'] = gztell( $in );
	gzclose( $in );
	$back();
	$job['at']       = $at;
	$job['new']      = $new;
	$job['progress'] = 10 + 40 * ( empty( $job['sql'] ) ? 0.5 : min( 1, $at['position'] / $job['sql'] ) );
	$names = array_map( __NAMESPACE__ . '\\fold', array_keys( $new['names'] ) );
	if ( '' === $message && $over && ( ! $at['whole'] || ! in_array( fold( $wpdb->options ), $names, true ) || ( is_ours( $wpdb->users ) && ! in_array( fold( $wpdb->users ), $names, true ) ) ) ) {
		$message = __( 'the backup has no complete database', 'openplug-backup' );
	}
	if ( '' !== $message ) {
		drop_tables( 'new' );
		/* translators: %s: error. */
		throw new \Exception( esc_html( sprintf( __( 'The database could not be restored, and nothing was changed: %s.', 'openplug-backup' ), $message ) ) );
	}
	if ( $over ) {
		// Older backups could also hold the tables of another WordPress.
		foreach ( foreign( array_keys( $new['names'] ) ) as $name ) {
			mysqli_query( $wpdb->dbh, "DROP TABLE IF EXISTS `{$new['names'][ $name ]}`" );
			unset( $job['new']['names'][ $name ] );
		}
		try_rename( reset( $job['new']['names'] ) );
		$job['at']    = array();
		$job['phase'] = array_diff( $job['what'], array( 'database' ) ) ? 'extract' : ( empty( $job['try'] ) ? 'ask' : 'tried' );
	}
	return $job;
}

/**
 * Inserts rows when some of their unique values are there already. It happens when a row was deleted and
 * made again during the backup, as WordPress does all the time with what it keeps only for a while: it was
 * copied twice, with two numbers. The later one is the right one.
 *
 * In a table without a key, a row deleted during the backup moved the others, and one could be copied
 * twice. Then only rows that are the same in everything are left out. Any other repeat is an error.
 *
 * @param string $table Table.
 * @param string $rows  Columns and rows, as in the backup.
 * @return int|null How many rows had an older copy, null when they can't be inserted.
 */
function insert_again( $table, $rows ) {
	global $wpdb;
	$same  = temporary( 'new' ) . 'same';
	$wide  = strpos( $rows, ' VALUES ' );
	$list  = trim( substr( $rows, 0, $wide ), ' ()' );
	$both  = array();
	$key   = array();
	$about = describe( $table );
	foreach ( $about ? array_keys( array_diff_key( $about['types'], $about['computed'] ) ) : array() as $column ) {
		$column = quoted( $column );
		$both[] = "BINARY o.$column <=> BINARY n.$column";
	}
	foreach ( $about ? $about['key'] : array() as $column ) {
		$column = quoted( $column );
		$key[]  = "o.$column = n.$column";
	}
	$ask   = function ( $query ) use ( $wpdb ) {
		$answer = mysqli_query( $wpdb->dbh, $query );
		return $answer ? mysqli_num_rows( $answer ) : -1;
	};
	$twice = null;
	if ( mysqli_query( $wpdb->dbh, "CREATE TABLE `$same` LIKE `$table`" ) && mysqli_query( $wpdb->dbh, "INSERT INTO `$same`$rows" ) ) {
		if ( ! $key ) {
			$done  = mysqli_query( $wpdb->dbh, "INSERT IGNORE INTO `$table` ($list) SELECT $list FROM `$same`" );
			$twice = $done && 0 === $ask( "SELECT 1 FROM `$same` n WHERE NOT EXISTS (SELECT 1 FROM `$table` o WHERE " . implode( ' AND ', $both ) . ') LIMIT 1' ) ? 0 : null;
		} elseif ( mysqli_query( $wpdb->dbh, "DELETE n FROM `$same` n JOIN `$table` o ON " . implode( ' AND ', array_merge( $key, $both ) ) ) && 0 === $ask( "SELECT 1 FROM `$same` n JOIN `$table` o ON " . implode( ' AND ', $key ) . ' LIMIT 1' ) ) {
			// The copy goes by the key, so a row with the same one can't have been read twice. By another value it can.
			$count = $ask( "SELECT 1 FROM `$same`" );
			$done  = $count >= 0 && mysqli_query( $wpdb->dbh, "REPLACE INTO `$table` ($list) SELECT $list FROM `$same`" );
			$twice = $done ? mysqli_affected_rows( $wpdb->dbh ) - $count : null;
		}
	}
	mysqli_query( $wpdb->dbh, "DROP TABLE IF EXISTS `$same`" );
	return $twice;
}

/**
 * Prepares all that the exchange of the tables needs. The site does not change.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When the database refuses.
 */
function ready_tables( $job ) {
	global $wpdb;
	$news  = $job['new']['names'];
	$names = array_map( __NAMESPACE__ . '\\fold', array_keys( $news ) );
	$live  = array();
	// How each is called now. None: the backup has a table that the site has not.
	$job['new']['before'] = array();
	foreach ( exchange_state( $job ) as $name => $table ) {
		if ( ! $table['new'] ) {
			throw new \Exception( esc_html( lost_table( $name ) ) );
		}
		$job['new']['before'][ $name ] = $table['live'];
		if ( $table['live'] ) {
			$live[] = "`{$table['live']}` WRITE";
		}
	}
	// Tables that the backup does not know stay, also those without our prefix, and their links must follow the new tables.
	$job['new']['stay'] = array();
	foreach ( (array) $wpdb->get_results( 'SELECT TABLE_NAME, REFERENCED_TABLE_NAME, CONSTRAINT_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE() AND UNIQUE_CONSTRAINT_SCHEMA = DATABASE()', ARRAY_N ) as $link ) {
		if ( ! in_array( fold( $link[1] ), $names, true ) || in_array( fold( $link[0] ), $names, true ) ) {
			continue;
		}
		$create = $wpdb->get_row( $wpdb->prepare( 'SHOW CREATE TABLE %i', $link[0] ), ARRAY_N );
		preg_match_all( LINK, preg_replace( '/\s*\n\s*/', ' ', $create ? $create[1] : '' ), $found, PREG_SET_ORDER );
		foreach ( $found as $one ) {
			if ( $one[2] === $link[2] ) {
				$job['new']['stay'][] = array( $link[0], $one[1], $one[2] );
			}
		}
	}
	// What this plugin knows goes with the new tables: with old settings, automatic backups could stop without a word.
	// With them, a mark that says that the exchange was made.
	foreach ( $news as $name => $new ) {
		if ( fold( $name ) !== fold( $wpdb->options ) ) {
			continue;
		}
		foreach ( array( 'openplug_backup', 'openplug_backup_key', 'openplug_backup_last', 'openplug_backup_exchange' ) as $option ) {
			$value = 'openplug_backup_exchange' === $option ? exchange_mark( $job ) : get_option( $option, null );
			$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $new, $option ) );
			if ( null !== $value && ! $wpdb->query( $wpdb->prepare( "INSERT INTO %i (option_name, option_value, autoload) VALUES (%s, %s, 'no')", $new, $option, maybe_serialize( $value ) ) ) ) {
				/* translators: %s: error. */
				throw new \Exception( esc_html( sprintf( __( 'The database refused the new tables: %s.', 'openplug-backup' ), $wpdb->last_error ) ) );
			}
		}
	}
	keep_sessions( $news );
	// If somebody else keeps a table busy, the wait is now, with the site still whole.
	mysqli_query( $wpdb->dbh, 'SET lock_wait_timeout = 30' );
	$busy = $live && ! mysqli_query( $wpdb->dbh, 'LOCK TABLES ' . implode( ', ', $live ) ) && 1205 === mysqli_errno( $wpdb->dbh );
	mysqli_query( $wpdb->dbh, 'UNLOCK TABLES' );
	mysqli_query( $wpdb->dbh, 'SET lock_wait_timeout = DEFAULT' );
	if ( $busy ) {
		throw new \Exception( esc_html__( 'Something else keeps the database busy, perhaps another backup. Try again later.', 'openplug-backup' ) );
	}
	return $job;
}

/**
 * What there is of each table of the backup: the live one, the new one that waits, and that of before
 * once it has been put aside. Some servers can die halfway in the exchange, so it is always looked at.
 *
 * @param array $job Job.
 * @return array[] By name. The name of each, or an empty text.
 * @throws \Exception When the database does not answer.
 */
function exchange_state( array $job ) {
	global $wpdb;
	$there = array();
	foreach ( (array) $wpdb->get_col( 'SHOW TABLES' ) as $table ) {
		$there[ fold( $table ) ] = $table;
	}
	if ( '' !== $wpdb->last_error ) {
		throw new \Exception( esc_html( $wpdb->last_error ) );
	}
	$state = array();
	foreach ( $job['new']['names'] as $name => $new ) {
		$names = array(
			'live' => $name,
			'new'  => $new,
			'old'  => str_replace( temporary( 'new' ), temporary( 'old' ), $new ),
		);
		foreach ( $names as $kind => $table ) {
			$state[ $name ][ $kind ] = isset( $there[ fold( $table ) ] ) ? $there[ fold( $table ) ] : '';
		}
	}
	return $state;
}

/**
 * What to say of a table that is not there any more.
 *
 * @param string $name Table.
 * @return string
 */
function lost_table( $name ) {
	/* translators: %s: name of a table. */
	return sprintf( __( 'The new table %s disappeared from the database before it was in its place. Another program may have deleted it.', 'openplug-backup' ), $name );
}

/**
 * Puts the new tables in the place of the live ones, all at once. Those already in place stay there.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When the database refuses, or the live tables are not those of the backup after it.
 */
function exchange_tables( $job ) {
	$renames = array();
	foreach ( exchange_state( $job ) as $name => $table ) {
		if ( $table['new'] ) {
			// From the same look at the database: since ready_tables() somebody may have made one, or deleted it.
			if ( ! $table['old'] ) {
				$job['new']['before'][ $name ] = $table['live'];
			}
			if ( $table['live'] ) {
				$renames[] = "`{$table['live']}` TO `" . ( $table['old'] ? $table['new'] . '_late' : str_replace( temporary( 'new' ), temporary( 'old' ), $table['new'] ) ) . '`';
			}
			$renames[] = "`{$table['new']}` TO `$name`";
		} elseif ( ! $table['live'] || ( ! $table['old'] && $job['new']['before'][ $name ] ) ) {
			throw new \Exception( esc_html( lost_table( $name ) ) );
		}
	}
	write_job( $job ); // What to put back, before it moves.
	rename_tables( $renames );
	if ( ! is_exchanged( $job ) ) {
		throw new \Exception( esc_html__( 'After the restore, the database was not the one of the backup.', 'openplug-backup' ) );
	}
	return $job;
}

/**
 * What gives the tables that WordPress needs to start their name of before back, if a server that died in
 * the middle of the exchange left them without one. Where the name is taken, the database refuses.
 *
 * @param array $job Job.
 * @return string[]
 */
function guard_queries( array $job ) {
	global $wpdb;
	$needed  = array_map( __NAMESPACE__ . '\\fold', array_filter( array( $wpdb->options, $wpdb->blogs, $wpdb->blogmeta, $wpdb->site, $wpdb->sitemeta ) ) );
	$queries = array();
	foreach ( $job['new']['names'] as $name => $new ) {
		if ( in_array( fold( $name ), $needed, true ) ) {
			$queries[] = 'RENAME TABLE `' . str_replace( temporary( 'new' ), temporary( 'old' ), $new ) . "` TO `$name`";
		}
	}
	return $queries;
}

/**
 * Whether the database of this site can be found with wp-config.php alone, without the file db.php that
 * WordPress would load in place of its own.
 *
 * @return bool
 */
function is_plain_database() {
	global $wpdb;
	$to    = $wpdb->parse_db_host( DB_HOST );
	$plain = mysqli_init();
	$key   = null;
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- No answer is an answer.
	try {
		if ( $to && $plain && @mysqli_real_connect( $plain, $to[3] ? "[$to[0]]" : $to[0], DB_USER, DB_PASSWORD, DB_NAME, (int) $to[1], (string) $to[2], defined( 'MYSQL_CLIENT_FLAGS' ) ? MYSQL_CLIENT_FLAGS : 0 ) ) {
			$found = @mysqli_query( $plain, "SELECT option_value FROM `$wpdb->options` WHERE option_name = 'openplug_backup_key'" );
			$key   = $found ? mysqli_fetch_row( $found ) : null;
			mysqli_close( $plain );
		}
	} catch ( \Throwable $error ) {
		$key = null;
	}
	// phpcs:enable WordPress.PHP.NoSilencedErrors
	return $key && key() === $key[0];
}

/**
 * Changes the names of some tables, all or none.
 *
 * @param string[] $renames Each as "`one` TO `other`".
 * @throws \Exception When the database refuses.
 */
function rename_tables( array $renames ) {
	global $wpdb;
	if ( ! $renames ) {
		return;
	}
	mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 0, lock_wait_timeout = 5' );
	$done  = mysqli_query( $wpdb->dbh, 'RENAME TABLE ' . implode( ', ', $renames ) );
	$error = mysqli_error( $wpdb->dbh );
	mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 1, lock_wait_timeout = DEFAULT' );
	if ( ! $done ) {
		/* translators: %s: error. */
		throw new \Exception( esc_html( sprintf( __( 'The database refused the new tables: %s.', 'openplug-backup' ), $error ) ) );
	}
}

/**
 * What the new options hold, and the live ones only after the exchange.
 *
 * @param array $job Job.
 * @return string
 */
function exchange_mark( array $job ) {
	return $job['id'] . ' ' . $job['started'];
}

/**
 * That mark, as the live options have it now. Asked to the database: a cache could remember another one.
 *
 * @return string
 * @throws \Exception When the database does not answer.
 */
function live_mark() {
	global $wpdb;
	$mark = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM %i WHERE option_name = 'openplug_backup_exchange'", $wpdb->options ) );
	if ( '' !== $wpdb->last_error ) {
		throw new \Exception( esc_html( $wpdb->last_error ) );
	}
	return (string) $mark;
}

/**
 * Whether the live tables are those of the backup: a proof, and not only that no new table is left.
 *
 * @param array $job Job.
 * @return bool
 * @throws \Exception When the database does not answer.
 */
function is_exchanged( array $job ) {
	return exchange_mark( $job ) === live_mark();
}

/**
 * Takes that mark away, once nobody needs it.
 */
function forget_exchange() {
	global $wpdb;
	$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE option_name = 'openplug_backup_exchange'", $wpdb->options ) );
}

/**
 * Ties the tables that the backup does not know to those that have now the name they ask for. After an exchange the
 * database still ties them to the tables that went away: while a restore waits for an answer the site is open, and
 * would refuse the lines of a new order. It can be asked again, and does nothing where the tie is right.
 *
 * @param array $job Job.
 * @return string[] Tables still tied to one that is about to go away, because the database refused.
 */
function tie_stay( array $job ) {
	global $wpdb;
	if ( empty( $job['new']['stay'] ) ) {
		return array();
	}
	$look = function () use ( $wpdb ) {
		$now = array();
		foreach ( (array) $wpdb->get_results( 'SELECT TABLE_NAME, CONSTRAINT_NAME, REFERENCED_TABLE_NAME FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()', ARRAY_N ) as $link ) {
			$now[ fold( $link[0] ) . ' ' . $link[1] ] = fold( $link[2] );
		}
		return $now;
	};
	$now  = $look();
	mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 0, lock_wait_timeout = 5' );
	foreach ( $job['new']['stay'] as $link ) {
		$is = fold( $link[0] ) . ' ' . $link[2];
		if ( preg_match( LINK, ',' . $link[1], $to ) && isset( $now[ $is ] ) && fold( $to[3] ) === $now[ $is ] ) {
			continue;
		}
		isset( $now[ $is ] ) && mysqli_query( $wpdb->dbh, "ALTER TABLE `{$link[0]}` DROP FOREIGN KEY `{$link[2]}`" );
		mysqli_query( $wpdb->dbh, "ALTER TABLE `{$link[0]}` ADD {$link[1]}" ); // If it is refused, finish_tables() tries again, and says so.
	}
	mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 1, lock_wait_timeout = DEFAULT' );
	$now  = $look();
	$left = array();
	foreach ( $job['new']['stay'] as $link ) {
		$is = fold( $link[0] ) . ' ' . $link[2];
		if ( isset( $now[ $is ] ) && 0 === strpos( $now[ $is ], fold( temporary( 'new' ) ) ) ) {
			$left[] = $link[0];
		}
	}
	return $left;
}

/**
 * Deletes the tables of before, and ties the new ones to the others. Those of before go first: names
 * of links are unique in the database.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When the database does not answer.
 */
function finish_tables( $job ) {
	global $wpdb;
	drop_tables( 'old' );
	$left = find_temporary( 'old' );
	if ( $left ) {
		/* translators: %s: names of tables. */
		$job['note'] = trim( ( isset( $job['note'] ) ? $job['note'] : '' ) . ' ' . sprintf( __( 'These tables of before could not be deleted: %s. Delete them with the database tool of your hosting, or the next restore of the database will not start.', 'openplug-backup' ), implode( ', ', $left ) ) );
	}
	$loose = array();
	mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 0' );
	foreach ( array_merge( $job['new']['links'], $job['new']['stay'] ) as $link ) {
		if ( ! isset( $job['new']['names'][ $link[0] ] ) && ! in_array( $link, $job['new']['stay'], true ) ) {
			continue; // Of a table of another WordPress, see import_step().
		}
		mysqli_query( $wpdb->dbh, "ALTER TABLE `{$link[0]}` DROP FOREIGN KEY `{$link[2]}`" ); // Of the table of before, or made by a step that was stopped.
		if ( ! mysqli_query( $wpdb->dbh, "ALTER TABLE `{$link[0]}` ADD {$link[1]}" ) ) {
			$loose[] = $link[0];
		}
	}
	mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 1' );
	if ( $loose ) {
		/* translators: %s: names of tables. */
		$job['note'] = trim( ( isset( $job['note'] ) ? $job['note'] : '' ) . ' ' . sprintf( __( 'All the data is there, but the database refused some links between tables (foreign keys) of: %s.', 'openplug-backup' ), implode( ', ', array_unique( $loose ) ) ) );
	}
	return $job;
}

/**
 * Puts the tables back as they were, also when the server died halfway in the exchange, and only then
 * drops the new ones.
 *
 * @param array $job Job.
 * @return string[] Tables that can't go back, because somebody deleted those of before.
 * @throws \Exception When the database refuses. Nothing is deleted then.
 */
function return_tables( array $job ) {
	$lost = array();
	if ( isset( $job['new']['before'] ) ) {
		$state   = exchange_state( $job );
		$begun   = array_filter( array_column( $state, 'old' ) ) || is_exchanged( $job );
		$renames = array();
		foreach ( $begun ? $state : array() as $name => $table ) {
			$before = $job['new']['before'][ $name ];
			if ( $table['old'] || ( ! $before && ! $table['new'] ) ) {
				if ( $table['live'] ) {
					// With the new one still waiting, this one was made by somebody in the middle of the exchange.
					$renames[] = "`{$table['live']}` TO `" . $job['new']['names'][ $name ] . ( $table['new'] ? '_late' : '' ) . '`';
				}
				if ( $table['old'] ) {
					$renames[] = "`{$table['old']}` TO `" . ( $before ? $before : $name ) . '`';
				}
			} elseif ( ! $table['new'] ) {
				$lost[] = $name;
			}
		}
		rename_tables( $renames );
		$renames && wp_cache_flush();
		$tied = tie_stay( $job );
		if ( $tied ) {
			/* translators: %s: names of tables. */
			throw new \Exception( esc_html( sprintf( __( 'something else keeps these tables busy: %s', 'openplug-backup' ), implode( ', ', array_unique( $tied ) ) ) ) ); // It is tried again: the table they are tied to must not go before.
		}
	}
	drop_tables( 'new' );
	return $lost;
}

/**
 * Who is logged in stays so, and nobody else: a session closed after the backup, perhaps because it was
 * stolen, must not open again.
 *
 * @param string[] $news New tables, by name.
 * @throws \Exception When the database refuses.
 */
function keep_sessions( array $news ) {
	global $wpdb;
	$names = array();
	foreach ( $news as $name => $new ) {
		$names[ fold( $name ) ] = $new;
	}
	if ( ! isset( $names[ fold( $wpdb->usermeta ) ] ) ) {
		return;
	}
	$meta = $names[ fold( $wpdb->usermeta ) ];
	if ( false === $wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE meta_key = 'session_tokens'", $meta ) ) ) {
		throw new \Exception( esc_html( $wpdb->last_error ) );
	}
	if ( isset( $names[ fold( $wpdb->users ) ] ) ) {
		$wpdb->query( $wpdb->prepare( "INSERT INTO %i (user_id, meta_key, meta_value) SELECT m.user_id, m.meta_key, m.meta_value FROM %i m JOIN %i l ON l.ID = m.user_id JOIN %i n ON n.ID = l.ID AND BINARY n.user_login = BINARY l.user_login WHERE m.meta_key = 'session_tokens'", $meta, $wpdb->usermeta, $wpdb->users, $names[ fold( $wpdb->users ) ] ) );
	}
}

/**
 * Beginning of the names of our temporary tables. Not that of the site, or they would end up in its
 * backups, and with a piece of the key and the name of the site, because another one, also a copy of this, may
 * use the same database.
 *
 * @param string $type new or old.
 * @return string
 */
function temporary( $type ) {
	return 'openplug_' . strtolower( substr( key(), 0, 8 ) ) . '_' . site() . "_{$type}_";
}

/**
 * Our temporary tables.
 *
 * @param string $type new or old.
 * @return string[]
 * @throws \Exception When the database does not answer.
 */
function find_temporary( $type ) {
	global $wpdb;
	$found = $wpdb->get_col( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( temporary( $type ) ) . '%' ) );
	if ( '' !== $wpdb->last_error ) {
		throw new \Exception( esc_html( $wpdb->last_error ) ); // No answer is not the same as no tables.
	}
	return $found;
}

/**
 * Drops our temporary tables. One of before may be a view, if the site had one in the place of a table of the
 * backup. The third time is for those left by a lost connection: find_temporary() opens another one.
 *
 * @param string $type new or old.
 * @throws \Exception When the database does not answer.
 */
function drop_tables( $type ) {
	global $wpdb;
	foreach ( array( 'TABLE', 'VIEW', 'TABLE' ) as $kind ) {
		$list = find_temporary( $type );
		mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 0' );
		foreach ( $list as $name ) {
			mysqli_query( $wpdb->dbh, "DROP $kind IF EXISTS `$name`" );
		}
		mysqli_query( $wpdb->dbh, 'SET foreign_key_checks = 1' );
	}
}
