<?php
/**
 * Moves a site to a new address.
 *
 * It does not touch how a restore works. From the backup of the old site it makes another one, in which the
 * database speaks of this address and of the tables of this site. That one is then restored as any other.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Reads and writes large files.

// A slash as it can be written: alone, after backslashes, or in an address inside another one.
const SLASH = '(?:\\\\*/|%2F)';

/**
 * Whether the database of a backup has to be adapted before it can go here.
 *
 * @param array $backup Backup.
 * @return bool
 */
function needs_move( array $backup ) {
	return untrailingslashit( $backup['url'] ) !== untrailingslashit( get_option( 'home' ) ) || $backup['prefix'] !== $GLOBALS['wpdb']->base_prefix;
}

/**
 * Why the database of a backup can't be adapted to this site.
 *
 * @param array $backup Backup.
 * @return string Nothing when it can.
 */
function move_problem( array $backup ) {
	if ( is_multisite() || $backup['network'] ) {
		return __( 'A network of sites can only go back to its own address, because each of its sites has one.', 'openplug-backup' );
	}
	if ( ! $backup['utc'] || '' === $backup['charset'] || '' === $backup['url'] || ! preg_match( '/^[A-Za-z0-9_]+$/D', $backup['prefix'] ) ) {
		return __( 'This backup was made with an old version, and can only go back to its own address. Make a new one on the old site.', 'openplug-backup' );
	}
	if ( version_compare( $backup['wp'], get_bloginfo( 'version' ), '>' ) ) {
		/* translators: 1: version of WordPress, 2: the same, on this site. */
		return sprintf( __( 'The other site has WordPress %1$s, and this one has %2$s. Update WordPress here first.', 'openplug-backup' ), $backup['wp'], get_bloginfo( 'version' ) );
	}
	return '';
}

/**
 * Starts to move a site here.
 *
 * @param string   $id   Backup of the other site.
 * @param string[] $what Groups to restore, the database among them.
 * @param bool     $save Whether to back up this site as it is now, before.
 * @param bool     $risk  See start_restore().
 * @param bool     $close See start_restore().
 * @return true|\WP_Error
 */
function start_move( $id, array $what, $save, $risk, $close = true ) {
	$obstacle = obstacle();
	$backup   = backup( $id );
	if ( $obstacle ) {
		return $obstacle;
	}
	if ( ! $backup ) {
		return new \WP_Error( 'missing', __( 'This backup is not there any more.', 'openplug-backup' ) );
	}
	if ( '' !== move_problem( $backup ) ) {
		return new \WP_Error( 'move', move_problem( $backup ) );
	}
	if ( missing_parts( $backup ) || array_diff_key( $backup['parts'], $backup['sums'] ) ) {
		return new \WP_Error( 'parts', __( 'Some files of this backup are missing or not whole. Nothing was changed.', 'openplug-backup' ) );
	}
	$free = free_space();
	if ( $free && $free < 2 * $backup['parts']['database.sql.gz'] + 50 * MB_IN_BYTES ) {
		/* translators: %s: size free. */
		return new \WP_Error( 'disk', sprintf( __( 'There is not enough room on the server to prepare the database: %s are free.', 'openplug-backup' ), size_format( $free, 1 ) ) );
	}
	$new = wp_date( 'Y-m-d-His' ) . '-' . random_word( 12 );
	return begin(
		array(
			'type'    => 'move',
			'origin'  => 'manual',
			'id'      => $new,
			'token'   => random_word( 32 ),
			'phase'   => 'convert',
			'from'    => $id,
			'next'    => array(
				'id'   => $new,
				'what' => array_values( array_intersect( $backup['what'], $what ) ),
				'risk' => $risk,
				'close' => $close,
				'who'  => get_current_user_id(),
				'save' => $save,
				'copy' => wp_date( 'Y-m-d-His' ) . '-' . random_word( 12 ),
			),
			'started' => time(),
			'at'      => array(),
			'parts'   => array(),
			'sums'    => array(),
		),
		function () use ( $new, $what, $risk ) {
			$wrong = rescue_problem( $what, $risk );
			if ( ! $wrong ) {
				tidy();
				wp_mkdir_p( folder() . '/' . $new );
			}
			return $wrong;
		}
	);
}

/**
 * Puts a file of a backup also in another one, without using its room twice where the disk allows it.
 *
 * @param string $from Path.
 * @param string $to   New path.
 * @return bool
 */
function share_file( $from, $to ) {
	is_file( $to ) && unlink( $to );
	return ( function_exists( 'link' ) && @link( $from, $to ) ) || copy( $from, $to ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Not every disk can.
}

/**
 * Prepares the new backup, some lines of the database at a time.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When something can't be read or written.
 */
function convert_step( $job, $end ) {
	$backup = backup( $job['from'] );
	if ( ! $backup ) {
		throw new \Exception( esc_html__( 'This backup is not there any more.', 'openplug-backup' ) );
	}
	$old = folder() . '/' . $backup['id'];
	$new = folder() . '/' . $job['id'];
	if ( ! in_array( 'database.sql.gz', $job['parts'], true ) ) {
		return convert_database( $job, $backup, $end );
	}
	foreach ( array_diff( array_keys( $backup['parts'] ), $job['parts'] ) as $part ) {
		if ( ! share_file( "$old/$part", "$new/$part" ) || filesize( "$new/$part" ) !== $backup['parts'][ $part ] ) {
			throw new \Exception( esc_html__( 'The file could not be written. The disk may be full.', 'openplug-backup' ) );
		}
		$job['parts'][]       = $part;
		$job['sums'][ $part ] = $backup['sums'][ $part ];
		if ( microtime( true ) > $end ) {
			return $job;
		}
	}
	$parts = array();
	foreach ( $job['parts'] as $part ) {
		$parts[ $part ] = (int) filesize( "$new/$part" );
	}
	write_json(
		$new . '/manifest.json',
		array(
			'id'      => $job['id'],
			'url'     => get_option( 'home' ),
			'core'    => get_option( 'siteurl' ),
			'root'    => untrailingslashit( wp_normalize_path( ABSPATH ) ),
			'prefix'  => $GLOBALS['wpdb']->base_prefix,
			'parts'   => $parts,
			'size'    => array_sum( $parts ),
			'sums'    => $job['sums'],
			'sql'     => $job['sql'],
			'site'    => site(),
			'origin'  => 'moved',
			'kept'    => false,
			'prints'  => array(),
			'checked' => 0,
			'bad'     => array(),
			'taken'   => 0,
			'tried'   => 0,
		) + $backup
	);
	$next = $job['next'];
	if ( $next['save'] ) {
		wp_mkdir_p( folder() . '/' . $next['copy'] );
		return backup_job( $next['copy'], $next['what'], 'restore', array_intersect_key( $next, array_flip( array( 'id', 'what', 'risk', 'close', 'who' ) ) ), $job['token'] );
	}
	return restore_job( backup( $job['id'] ), $next, $job['token'] );
}

/**
 * Writes the database again, with the addresses and the names of the tables of this site.
 *
 * @param array $job    Job.
 * @param array $backup Backup of the other site.
 * @param float $end    When to stop.
 * @return array
 * @throws \Exception When something can't be read or written.
 */
function convert_database( $job, array $backup, $end ) {
	$at     = $job['at'] + array(
		'position' => 0,
		'bytes'    => 0,
		'sql'      => 0,
	);
	$source = folder() . "/{$backup['id']}/database.sql.gz";
	$file   = folder() . "/{$job['id']}/database.sql.gz";
	if ( 0 === $at['position'] && hash_file( 'sha256', $source ) !== $backup['sums']['database.sql.gz'][0] ) {
		/* translators: %s: file name. */
		throw new \Exception( esc_html( sprintf( __( 'The file %s of this backup is damaged. Nothing was changed.', 'openplug-backup' ), 'database.sql.gz' ) ) );
	}
	$raw = fopen( $file, 'c' ); // As in dump_step(): what a killed step wrote goes away.
	$in  = gzopen( $source, 'rb' );
	if ( ! $raw || ! ftruncate( $raw, $at['bytes'] ) || ! fclose( $raw ) || ! $in || -1 === gzseek( $in, $at['position'] ) ) {
		throw new \Exception( esc_html__( 'The backup folder cannot be written.', 'openplug-backup' ) );
	}
	$out   = gzopen( $file, 'ab6' );
	$end   = max( $end, microtime( true ) + 3 );
	$sql   = $at['sql'];
	$words = new_words( $backup );
	$held  = array(); // Large values, whole: they come in pieces, before the row they belong to.
	$over  = false;
	$whole = false;
	while ( $held || microtime( true ) < $end ) {
		$line = gzgets( $in );
		if ( false === $line ) {
			$over = true;
			break;
		}
		$whole = END_MARK === rtrim( $line );
		if ( is_piece( $line ) && preg_match( '/^SET (@openplug_\d+) = /', $line, $found ) && ' = NULL;' !== substr( rtrim( $line ), -8 ) ) {
			$from                = strrpos( $line, '0x' ) + 2;
			$held[ $found[1] ]   = isset( $held[ $found[1] ] ) ? $held[ $found[1] ] : '';
			$held[ $found[1] ]  .= hex2bin( substr( $line, $from, strspn( $line, '0123456789abcdef', $from ) ) );
			continue;
		}
		$text = '';
		foreach ( $held as $name => $value ) {
			// Of a value that is not a text nothing is known.
			$value = strpos( $line, "CONVERT($name USING utf8mb4)" ) ? swap_text( $value, $words ) : $value;
			foreach ( str_split( $value, MB_IN_BYTES ) as $i => $piece ) {
				$text .= "SET $name = " . ( $i ? "CONCAT($name, 0x" . bin2hex( $piece ) . ')' : '0x' . bin2hex( $piece ) ) . ";\n";
			}
		}
		$held  = array();
		$text .= convert_line( $line, $backup, $words );
		write( $out, $text );
		$sql += strlen( $text );
	}
	$position = gztell( $in );
	gzclose( $in );
	close_dump( $out, $file, $sql - $at['sql'] );
	if ( $over && ! $whole ) {
		throw new \Exception( esc_html__( 'The database could not be restored, and nothing was changed: the backup has no complete database.', 'openplug-backup' ) );
	}
	$job['at']       = array(
		'position' => $position,
		'bytes'    => filesize( $file ),
		'sql'      => $sql,
	);
	$job['progress'] = 95 * ( $backup['sql'] ? min( 1, $position / $backup['sql'] ) : 0.5 );
	if ( $over ) {
		$job        = add_part( $job, 'database.sql.gz' );
		$job['sql'] = $sql;
		$job['at']  = array();
	}
	return $job;
}

/**
 * Adapts one line of the database.
 *
 * @param string $line   Line.
 * @param array  $backup Backup of the other site.
 * @param array  $words  See new_words().
 * @return string
 * @throws \Exception When it can't be done.
 */
function convert_line( $line, array $backup, array $words ) {
	global $wpdb;
	if ( ! preg_match( '/^(DROP TABLE IF EXISTS|CREATE TABLE|INSERT INTO) `([^`]+)`/', $line, $found ) || 0 !== strncasecmp( $found[2], $backup['prefix'], strlen( $backup['prefix'] ) ) ) {
		return $line;
	}
	$old   = $backup['prefix'];
	$quote = preg_quote( $old, '~' );
	$table = substr( $found[2], strlen( $old ) );
	$rest  = substr( $line, strlen( $found[0] ) );
	if ( 'CREATE TABLE' === $found[1] ) {
		$rest = preg_replace( "~( REFERENCES `)$quote~i", '${1}' . $wpdb->base_prefix, $rest );
	} elseif ( 'INSERT INTO' === $found[1] ) {
		$rest = swap_values( $rest, $words );
		// Each row begins with its number, and in the texts quotes have a backslash: these can only be whole values.
		if ( 'options' === $table ) {
			$rest = preg_replace_callback(
				"~(\\('?\\d+'?,')(siteurl|home|{$quote}user_roles)(','[^'\\\\]*)?~",
				function ( $row ) use ( $wpdb ) {
					if ( 'siteurl' !== $row[2] && 'home' !== $row[2] ) {
						return $row[1] . $wpdb->base_prefix . 'user_roles' . ( isset( $row[3] ) ? $row[3] : '' );
					}
					return isset( $row[3] ) ? $row[1] . $row[2] . "','" . escape_sql( get_option( $row[2] ) ) : $row[0];
				},
				$rest
			);
		} elseif ( 'usermeta' === $table && $old !== $wpdb->base_prefix ) {
			$rest = preg_replace( "~(\\('?\\d+'?,'?\\d+'?,')$quote~", '${1}' . $wpdb->base_prefix, $rest );
		}
	}
	if ( null === $rest ) {
		throw new \Exception( 'preg: ' . (int) preg_last_error() );
	}
	return $found[1] . ' `' . $wpdb->base_prefix . $table . '`' . $rest;
}

/**
 * Adapts the values of some rows.
 *
 * @param string $rows  Columns and rows, in SQL.
 * @param array  $words See new_words().
 * @return string
 */
function swap_values( $rows, array $words ) {
	if ( ! has_words( $rows, $words ) ) {
		return $rows;
	}
	$out = '';
	$at  = 0;
	$all = strlen( $rows );
	while ( $at < $all ) {
		$open = strpos( $rows, "'", $at );
		if ( false === $open ) {
			break;
		}
		$close = $open + 1; // The quote at the end is the first one without a backslash.
		while ( $close < $all ) {
			$close += strcspn( $rows, "'\\", $close );
			if ( $close >= $all || "'" === $rows[ $close ] ) {
				break;
			}
			$close += 2;
		}
		$value = substr( $rows, $open + 1, $close - $open - 1 );
		$out  .= substr( $rows, $at, $open + 1 - $at ) . ( has_words( $value, $words ) ? escape_sql( swap_text( unescape_sql( $value ), $words ) ) : $value ) . "'";
		$at    = $close + 1;
	}
	return $out . substr( $rows, $at );
}

/**
 * Writes a text as the backup does. The same signs as mysqli_real_escape_string().
 *
 * @param string $text Text.
 * @return string
 */
function escape_sql( $text ) {
	return strtr( $text, array( '\\' => '\\\\', "\0" => '\\0', "\n" => '\\n', "\r" => '\\r', "'" => "\\'", '"' => '\\"', "\x1a" => '\\Z' ) );
}

/**
 * Reads a text written by escape_sql().
 *
 * @param string $text Text.
 * @return string
 */
function unescape_sql( $text ) {
	return strtr( $text, array( '\\\\' => '\\', '\\0' => "\0", '\\n' => "\n", '\\r' => "\r", "\\'" => "'", '\\"' => '"', '\\Z' => "\x1a" ) );
}

/**
 * What to change in the texts: the addresses of the other site, and the folder it was in.
 *
 * @param array $backup Backup of the other site.
 * @return array[] Pattern, and the new address or folder.
 */
function new_words( array $backup ) {
	$words = array();
	$pairs = array( untrailingslashit( $backup['url'] ) => untrailingslashit( get_option( 'home' ) ) );
	if ( '' !== $backup['core'] ) {
		$pairs += array( untrailingslashit( $backup['core'] ) => untrailingslashit( get_option( 'siteurl' ) ) );
	}
	uksort(
		$pairs,
		function ( $a, $b ) {
			return strlen( $b ) <=> strlen( $a ); // The one inside a folder of the other goes first.
		}
	);
	foreach ( $pairs as $old => $new ) {
		$url = wp_parse_url( $old );
		if ( $old === $new || empty( $url['host'] ) ) {
			continue;
		}
		$path = '';
		foreach ( array_filter( explode( '/', isset( $url['path'] ) ? $url['path'] : '' ), 'strlen' ) as $name ) {
			$path .= SLASH . preg_quote( $name, '~' );
		}
		$words[] = array(
			'~(?:(https?)(:|%3A))?(' . SLASH . ')' . SLASH . '(?:www\.)?' . preg_quote( preg_replace( '/^www\./i', '', $url['host'] ), '~' ) . ( isset( $url['port'] ) ? '(?::|%3A)' . (int) $url['port'] : '' ) . $path . '(?![\w-]|\.\w|:\d|%3A\d)~i',
			$new,
		);
	}
	$names = array_values( array_filter( explode( '/', $backup['root'] ), 'strlen' ) );
	$here  = untrailingslashit( wp_normalize_path( ABSPATH ) );
	if ( count( $names ) > 1 && '/' === $backup['root'][0] && $backup['root'] !== $here ) { // A short one could be anything else.
		// In the file of the database, and in JSON, a new line is written with a letter: \n.
		$words[] = array( '~(?:(?<![\w.:-])|(?<=\\\\[nrt]))(' . SLASH . ')' . implode( SLASH, array_map( 'preg_quote', $names, array_fill( 0, count( $names ), '~' ) ) ) . '(?![\w-]|\.\w)~', $here );
	}
	return $words;
}

/**
 * Whether a text has something to change.
 *
 * @param string $text  Text.
 * @param array  $words See new_words().
 * @return bool
 */
function has_words( $text, array $words ) {
	foreach ( $words as $word ) {
		if ( preg_match( $word[0], $text ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Changes a value of the database.
 *
 * Many old sites speak to the database in latin1: there the lists of PHP count the bytes they had before they became
 * UTF-8 in the backup, so a text with accents looks longer than it says. Those are changed as the site reads them.
 *
 * @param string $text  Value, in UTF-8.
 * @param array  $words See new_words().
 * @return string
 */
function swap_text( $text, array $words ) {
	if ( preg_match( '/[\x80-\xff]/', $text ) && preg_match( '/^(?:[aOC]:\d+:|s:\d+:")/', $text ) && has_words( $text, $words ) && ! is_php_list( $text ) ) {
		$bytes = to_latin1( $text );
		if ( null !== $bytes && is_php_list( $bytes ) ) {
			return strtr( swap_words( $bytes, $words ), latin1_signs() );
		}
	}
	return swap_words( $text, $words );
}

/**
 * Whether PHP can open a list as it is written. No object is made.
 *
 * @param string $text Text.
 * @return bool
 */
function is_php_list( $text ) {
	return false !== @unserialize( $text, array( 'allowed_classes' => false ) ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.PHP.DiscouragedPHPFunctions -- Only to see whether it opens.
}

/**
 * The signs that MySQL calls latin1, beyond ASCII: those of Windows, and the five that Windows leaves empty.
 *
 * @return string[] UTF-8, by byte.
 */
function latin1_signs() {
	static $signs = array();
	if ( ! $signs ) {
		for ( $i = 0x80; $i <= 0xff; $i++ ) {
			$signs[ chr( $i ) ] = chr( 0xc0 | $i >> 6 ) . chr( 0x80 | $i & 0x3f );
		}
		$windows = array( 0x80 => '€', 0x82 => '‚', 0x83 => 'ƒ', 0x84 => '„', 0x85 => '…', 0x86 => '†', 0x87 => '‡', 0x88 => 'ˆ', 0x89 => '‰', 0x8a => 'Š', 0x8b => '‹', 0x8c => 'Œ', 0x8e => 'Ž', 0x91 => '‘', 0x92 => '’', 0x93 => '“', 0x94 => '”', 0x95 => '•', 0x96 => '–', 0x97 => '—', 0x98 => '˜', 0x99 => '™', 0x9a => 'š', 0x9b => '›', 0x9c => 'œ', 0x9e => 'ž', 0x9f => 'Ÿ' );
		foreach ( $windows as $byte => $sign ) {
			$signs[ chr( $byte ) ] = $sign;
		}
	}
	return $signs;
}

/**
 * Writes a text in latin1.
 *
 * @param string $text UTF-8.
 * @return string|null Null when some of its signs are not in it.
 */
function to_latin1( $text ) {
	$bytes = strtr( $text, array_flip( latin1_signs() ) );
	return strtr( $bytes, latin1_signs() ) === $text ? $bytes : null;
}

/**
 * Changes a text. Lists kept by PHP say how long each of their texts is: there it is written again.
 *
 * @param string $text  Text.
 * @param array  $words See new_words().
 * @return string
 */
function swap_words( $text, array $words ) {
	if ( ! has_words( $text, $words ) ) {
		return $text;
	}
	$out  = '';
	$done = 0;
	$look = 0;
	while ( preg_match( '/(?<![^;{])s:(\d+):"/', $text, $found, PREG_OFFSET_CAPTURE, $look ) ) {
		$start = $found[0][1];
		$body  = $start + strlen( $found[0][0] );
		$size  = (int) $found[1][0];
		if ( '";' !== substr( $text, $body + $size, 2 ) ) {
			$look = $body; // It only looks like one.
			continue;
		}
		$inside = swap_words( substr( $text, $body, $size ), $words );
		$out   .= swap_plain( substr( $text, $done, $start - $done ), $words ) . 's:' . strlen( $inside ) . ':"' . $inside . '";';
		$done   = $body + $size + 2;
		$look   = $done;
	}
	return $out . swap_plain( substr( $text, $done ), $words );
}

/**
 * Changes a text that is only a text.
 *
 * @param string $text  Text.
 * @param array  $words See new_words().
 * @return string
 * @throws \Exception When it can't be done.
 */
function swap_plain( $text, array $words ) {
	if ( '' === $text || ! $words ) {
		return $text;
	}
	// All at once: what has just been written must not be changed again.
	$marks = array();
	foreach ( $words as $word ) {
		$text = preg_replace_callback(
			$word[0],
			function ( $found ) use ( $word, &$marks ) {
				$is_url  = false !== strpos( $word[1], '://' );
				$slash   = $found[ $is_url ? 3 : 1 ];
				$marks[] = $is_url ? new_address( $word[1], $found[1], $found[2], $slash ) : str_replace( '/', $slash, $word[1] );
				return "\x01openplug" . ( count( $marks ) - 1 ) . "\x01";
			},
			$text
		);
		if ( null === $text ) {
			throw new \Exception( 'preg: ' . (int) preg_last_error() );
		}
	}
	return $marks ? preg_replace_callback(
		"/\x01openplug(\\d+)\x01/",
		function ( $found ) use ( $marks ) {
			return isset( $marks[ (int) $found[1] ] ) ? $marks[ (int) $found[1] ] : $found[0];
		},
		$text
	) : $text;
}

/**
 * Writes the new address in the way the old one was written there.
 *
 * @param string $url    Address.
 * @param string $scheme Scheme of the old one, empty if it had none.
 * @param string $colon  Its colon.
 * @param string $slash  Its slash.
 * @return string
 */
function new_address( $url, $scheme, $colon, $slash ) {
	list( $new, $rest ) = explode( '://', $url, 2 );
	if ( 0 === strcasecmp( $slash, '%2F' ) ) {
		$rest = str_replace( ':', '%3A', $rest );
	}
	return ( '' === $scheme ? '' : $new . $colon ) . $slash . $slash . str_replace( '/', $slash, $rest );
}
