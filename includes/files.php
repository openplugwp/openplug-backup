<?php
/**
 * Copies the files in wp-content.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, PluginCheck.CodeAnalysis.WriteFile -- Streams large files.

// How many of the files that could not be read a backup lists, one by one.
const LEFT = 2000;

/**
 * Folders of each group, relative to wp-content.
 *
 * @return string[]
 */
function groups() {
	return array(
		'uploads' => 'uploads',
		'plugins' => 'plugins',
		'themes'  => 'themes',
	);
}

/**
 * Group of a file.
 *
 * @param string $path Path from wp-content.
 * @return string
 */
function group_of( $path ) {
	$group = array_search( strtok( $path, '/' ), groups(), true );
	return $group && false !== strpos( trim( $path, '/' ), '/' ) ? $group : 'others';
}

/**
 * Adds a finished file to a backup, with what proves later that it has not changed.
 *
 * @param array  $job  Job.
 * @param string $name File name.
 * @return array
 * @throws \Exception When it cannot be read.
 */
function add_part( array $job, $name ) {
	$file = folder() . "/{$job['id']}/$name";

	$job['parts'][]       = $name;
	$job['sums'][ $name ] = array( hash_file( 'sha256', $file ), hash_file( 'crc32b', $file ) );
	if ( ! $job['sums'][ $name ][0] || ! $job['sums'][ $name ][1] ) {
		/* translators: %s: file name. */
		throw new \Exception( esc_html( sprintf( __( 'The file %s, just written, cannot be read.', 'openplug-backup' ), $name ) ) );
	}
	return $job;
}

/**
 * Lists the files to copy.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When there is no room for the copy.
 */
function scan_step( $job ) {
	$root   = wp_normalize_path( WP_CONTENT_DIR );
	$list   = fopen( folder() . '/' . $job['id'] . '/files.txt', 'w' );
	$total  = 0;
	$bytes  = 0;
	$left   = array();
	$missed = 0;
	$counts = array();
	$groups = groups();
	if ( ! $list ) {
		throw new \Exception( esc_html__( 'The backup folder cannot be written.', 'openplug-backup' ) );
	}
	$job['skip'] = array_values( array_filter( (array) settings()->get( 'skip' ), 'is_string' ) );
	$skip        = skip_pattern( $job['skip'] );
	$never       = array( $root . '/cache', $root . '/upgrade', $root . '/upgrade-temp-backup' );

	// Files that PHP can't read and links to other places are not copied, and the backup says so.
	$miss = function ( $path ) use ( &$left, &$missed ) {
		++$missed;
		if ( count( $left ) < LEFT && preg_match( '//u', $path ) ) { // Otherwise its name could not be written in the manifest.
			$left[] = ltrim( $path, '/' );
		}
	};
	$put  = function ( $line ) use ( $list, &$total ) {
		if ( strlen( $line ) + 1 !== fwrite( $list, "$line\n" ) ) {
			throw new \Exception( esc_html__( 'The backup folder cannot be written. The disk may be full.', 'openplug-backup' ) );
		}
		++$total;
	};
	$walk = function ( $path ) use ( &$walk, $root, $groups, $put, $skip, &$never, $miss, &$total, &$bytes ) {
		$before = $total;
		$names = @scandir( $path ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Some folders may be closed to PHP.
		if ( false === $names ) {
			$miss( substr( $path, strlen( $root ) ) );
			return;
		}
		foreach ( array_diff( $names, array( '.', '..' ) ) as $name ) {
			$full = $path . '/' . $name;
			$relative = substr( $full, strlen( $root ) );
			if ( in_array( $full, $never, true ) || is_left_out( $relative, $skip ) ) {
				continue;
			}
			if ( ! can_hold( $relative ) ) {
				$miss( $relative );
			} elseif ( is_dir( $full ) ) {
				$walk( $full );
			} elseif ( is_file( $full ) ) {
				$put( ltrim( $relative, '/' ) );
				$bytes += (int) filesize( $full ) * ( is_compressed( $name ) ? 1 : 0.3 );
			}
		}
		// Of a folder with files inside, their paths are enough. Not of an empty one, nor of one closed to others.
		$folder = ltrim( substr( $path, strlen( $root ) ), '/' );
		if ( '' !== $folder && ! in_array( $folder, $groups, true ) && ( $before === $total || 0055 !== ( fileperms( $path ) & 0055 ) ) ) {
			$put( "$folder/" );
		}
	};
	$job['lacks'] = array();
	foreach ( $groups as $group => $folder ) {
		if ( ! in_array( $group, $job['what'], true ) ) {
			continue;
		}
		$before = $total;
		if ( is_dir( "$root/$folder" ) ) {
			$walk( "$root/$folder" );
		}
		$counts[ $group ] = $total - $before;
		if ( ! $counts[ $group ] && ! names_in( "$root/$folder" ) && ( ( is_dir( "$root/$folder" ) && ! is_readable( "$root/$folder" ) ) || had_files( $group ) ) ) {
			$job['lacks'][ $group ] = "$root/$folder"; // As when a disk is not there: a backup without them must not pass for a whole one.
		}
	}
	if ( in_array( 'others', $job['what'], true ) ) {
		foreach ( $groups as $folder ) {
			$never[] = "$root/$folder";
		}
		$walk( $root );
	}
	fclose( $list );
	$base        = base_backup( $job['what'] );
	$job['base'] = $base ? $base['id'] : '';
	foreach ( $base ? $base['prints'] : array() as $part => $about ) {
		$bytes -= $about[1] < time() - 30 * DAY_IN_SECONDS ? 0 : $base['parts'][ $part ]; // Most of it is used again.
	}
	$free = free_space();
	if ( $free && $free < max( $bytes, 20 * MB_IN_BYTES ) ) {
		/* translators: 1: size needed, 2: size free. */
		throw new \Exception( esc_html( sprintf( __( 'There is not enough room on the server: the files need about %1$s and %2$s are free. Delete old backups or leave something out.', 'openplug-backup' ), size_format( max( $bytes, 20 * MB_IN_BYTES ), 1 ), size_format( $free, 1 ) ) ) );
	}
	$job['left']     = $left;
	$job['left_all'] = $missed;
	$job['counts']   = $counts;
	$job['phase']    = $total ? 'zip' : 'finish';
	$job['at']       = array(
		'position' => 0,
		'done'     => 0,
		'total'    => $total,
	);
	return $job;
}

/**
 * Whether a group that is empty today is expected to hold files.
 *
 * @param string $group Group.
 * @return bool
 */
function had_files( $group ) {
	global $wpdb;
	foreach ( backups() as $backup ) {
		if ( is_mine( $backup ) && in_array( $group, $backup['what'], true ) && isset( $backup['counts'][ $group ] ) ) {
			return $backup['counts'][ $group ] > 0;
		}
	}
	// Media can be in another folder, or on another server. Here they should be there, if this is their folder.
	return 'uploads' === $group && ! is_dir( WP_CONTENT_DIR . '/uploads' ) && wp_normalize_path( wp_get_upload_dir()['basedir'] ) === wp_normalize_path( WP_CONTENT_DIR ) . '/uploads'
		&& $wpdb->get_var( "SELECT ID FROM $wpdb->posts WHERE post_type = 'attachment' LIMIT 1" ); // phpcs:ignore WordPress.DB -- Once for each backup.
}

/**
 * What was left out by hand, as one pattern.
 *
 * @param string[] $list As written in the settings.
 * @return string Empty when there is nothing.
 */
function skip_pattern( array $list ) {
	foreach ( $list as $i => $pattern ) {
		$pattern    = preg_match( '~^[/*]~', $pattern ) ? $pattern : '/' . $pattern;
		$list[ $i ] = str_replace( '\*', '.*', preg_quote( $pattern, '~' ) );
	}
	return $list ? '~^(?:' . implode( '|', $list ) . ')$~i' : '';
}

/**
 * Whether backups leave something out on purpose: our folders, and what was left out by hand.
 *
 * @param string $path Path from wp-content, with a slash before.
 * @param string $skip See skip_pattern().
 * @return bool
 */
function is_left_out( $path, $skip ) {
	$full = wp_normalize_path( WP_CONTENT_DIR ) . $path;
	return folder() === $full || preg_match( '~/(openplug-(backups|restore|one)-[^/]*|\.openplug-(part|closed))$~', $path ) || is_rescue( $path ) || is_guard( $full ) || is_file( $full . '/' . MARK ) || ( $skip && ( preg_match( $skip, $path ) || ( is_dir( $full ) && preg_match( $skip, $path . '/' ) ) ) );
}

/**
 * Whether a backup can hold something: not links to other places, nor what PHP can't read.
 *
 * @param string $path Path from wp-content, with a slash before.
 * @return bool
 */
function can_hold( $path ) {
	$full = wp_normalize_path( WP_CONTENT_DIR ) . $path;
	return ! is_link( $full ) && is_readable( $full ) && is_safe( ltrim( $path, '/' ) );
}

/**
 * Whether a path can go in a backup and come back: always inside wp-content, and with one meaning only.
 *
 * @param string $name Path from wp-content.
 * @return bool
 */
function is_safe( $name ) {
	return '' !== $name && 0 === validate_file( $name ) && '/' !== $name[0] && false === strpbrk( $name, "\\\n" ) && ! preg_match( '~(^|/)\.{0,2}/|(^|/)\.\.?$~D', $name );
}

/**
 * Whether making a file smaller would be a waste of time.
 *
 * @param string $name File name.
 * @return bool
 */
function is_compressed( $name ) {
	return (bool) preg_match( '/\.(jpe?g|png|gif|webp|avif|heic|mp4|m4v|mov|webm|mp3|m4a|ogg|zip|gz|br|rar|7z|woff2?|pdf|docx|xlsx|pptx)$/i', $name );
}

/**
 * The backup whose files can be used again: the last one that holds as much as the one being made.
 *
 * @param string[] $what Groups.
 * @return array|null
 */
function base_backup( array $what ) {
	foreach ( function_exists( 'link' ) ? backups() : array() as $backup ) {
		if ( is_mine( $backup ) && $backup['prints'] && ! array_diff( $what, $backup['what'] ) && ! missing_parts( $backup ) ) {
			return $backup;
		}
	}
	return null;
}

/**
 * Uses again a ZIP of the last backup, when the files inside are the same as now. The disk keeps it once and
 * both backups have it whole: each can be restored, downloaded or deleted without the other.
 *
 * After a month it is made anew, so that a disk that loses data does not spoil them all.
 *
 * @param array  $job   Job.
 * @param string $name  Name of the new ZIP.
 * @param string $print What tells whether its files have changed: names, sizes, dates and permissions.
 * @return array|null The job with its new part, or null when it must be made.
 */
function reuse_part( array $job, $name, $print ) {
	static $bases = array();
	$id = isset( $job['base'] ) ? $job['base'] : '';
	if ( '' === $id ) {
		return null;
	}
	$bases[ $id ] = isset( $bases[ $id ] ) ? $bases[ $id ] : backup( $id );
	foreach ( $bases[ $id ] ? $bases[ $id ]['prints'] : array() as $part => $about ) {
		if ( $about[0] !== $print || $about[1] < time() - 30 * DAY_IN_SECONDS || ! isset( $bases[ $id ]['sums'][ $part ] ) ) {
			continue;
		}
		$file = folder() . "/{$job['id']}/$name";
		if ( ! @link( folder() . "/$id/$part", $file ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Not every disk can.
			return null;
		}
		$with = add_part( $job, $name ); // It reads it all: what is damaged is not passed on.
		if ( $with['sums'][ $name ] === $bases[ $id ]['sums'][ $part ] ) {
			$with['prints'][ $name ] = $about;
			$with['same']            = filesize( $file ) + ( isset( $job['same'] ) ? $job['same'] : 0 );
			return $with;
		}
		unlink( $file );
	}
	return null;
}

/**
 * Makes one zip file. A new one each time: adding to a large zip means writing it all again.
 *
 * @param array $job Job.
 * @param float $end When to stop adding.
 * @return array
 * @throws \Exception When the zip cannot be written.
 */
function zip_step( $job, $end ) {
	$folder = folder() . '/' . $job['id'];
	$root   = wp_normalize_path( WP_CONTENT_DIR );
	$list   = fopen( "$folder/files.txt", 'r' );
	$from   = $job['at'];
	$number = count( preg_grep( '/^files-/', $job['parts'] ) ) + 1;
	$name   = sprintf( 'files-%04d.zip', $number );
	if ( ! $list ) {
		throw new \Exception( esc_html__( 'The backup folder cannot be written.', 'openplug-backup' ) );
	}
	fseek( $list, $job['at']['position'] );
	$found = array();
	$bytes = 0;
	$print = '';
	$last  = 0;
	// The real work happens in close(), so the limit is on size and number, not on time.
	while ( $bytes < 40 * MB_IN_BYTES && count( $found ) < 2000 ) {
		$line = fgets( $list );
		if ( false === $line ) {
			break;
		}
		$line = rtrim( $line, "\n" );
		++$job['at']['done'];
		$full = "$root/$line";
		if ( '/' === substr( $line, -1 ) ? ! is_dir( $full ) : ! ( is_file( $full ) && is_readable( $full ) ) ) {
			continue;
		}
		$found[] = $line;
		$about   = stat( $full );
		if ( '/' === substr( $line, -1 ) ) {
			$print .= $line . '|' . $about['mode'] . "\n";
		} else {
			$bytes += (int) $about['size'];
			$print .= $line . '|' . $about['mode'] . '|' . $about['size'] . '|' . $about['mtime'] . '|' . $about['ctime'] . "\n";
			$last   = max( $last, $about['ctime'] );
		}
		// A new file must not move all those after it to another ZIP: where one ends depends also on the names.
		if ( ( $bytes > 8 * MB_IN_BYTES || count( $found ) > 500 ) && 0 === crc32( $line ) % 32 ) {
			break;
		}
	}
	$print = hash( 'sha256', $print );
	is_file( "$folder/$name" ) && unlink( "$folder/$name" ); // Of a step killed by the server. It may be a file that two backups share.
	$same  = $found ? reuse_part( $job, $name, $print ) : null;
	$zip   = new \ZipArchive();
	$added = 0;
	if ( ! $same && true !== $zip->open( "$folder/$name", \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
		throw new \Exception( esc_html__( 'The backup folder cannot be written.', 'openplug-backup' ) );
	}
	foreach ( $same ? array() : $found as $line ) {
		if ( '/' === substr( $line, -1 ) ) {
			if ( $zip->addEmptyDir( rtrim( $line, '/' ) ) ) {
				'\\' === DIRECTORY_SEPARATOR || $zip->setExternalAttributesName( $line, \ZipArchive::OPSYS_UNIX, ( 040000 | ( fileperms( "$root/$line" ) & 0777 ) ) << 16 );
				++$added;
			}
			continue;
		}
		if ( $zip->addFile( "$root/$line", $line ) ) {
			if ( is_compressed( $line ) ) {
				$zip->setCompressionName( $line, \ZipArchive::CM_STORE );
			}
			if ( '\\' !== DIRECTORY_SEPARATOR ) { // Some plugins bring programs, and some files are closed to others.
				$zip->setExternalAttributesName( $line, \ZipArchive::OPSYS_UNIX, ( 0100000 | ( fileperms( "$root/$line" ) & 0777 ) ) << 16 );
			}
			++$added;
		}
	}
	$job['at']['position'] = ftell( $list );
	$over                  = feof( $list ) || $job['at']['done'] >= $job['at']['total'];
	fclose( $list );
	if ( $same ) {
		$job = array( 'at' => array( 'again' => false ) + $job['at'] ) + $same; // Its place in the list is known only now.
	} elseif ( $added ) {
		$closed = @$zip->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- The error is handled right below.
		if ( ! $closed && empty( $from['again'] ) ) {
			// A file deleted in the meantime is enough. It is not in the list the second time.
			$job['at'] = array( 'again' => true ) + $from;
			return $job;
		}
		if ( ! $closed ) {
			throw new \Exception( esc_html__( 'A zip file could not be written. The disk may be full.', 'openplug-backup' ) );
		}
		$job = add_part( $job, $name );

		// One changed in this very moment could change again without a new date.
		$job['prints'][ $name ] = array( $last < time() - 5 ? $print : hash( 'sha256', random_bytes( 32 ) ), time() );
		$job['at']['again']     = false;
	} else {
		$zip->unchangeAll();
		@$zip->close(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- An empty zip has nothing to write.
	}
	$job['progress'] = 30 + 65 * $job['at']['done'] / max( 1, $job['at']['total'] );
	if ( $over ) {
		$job['phase'] = 'finish';
	}
	return $job;
}
