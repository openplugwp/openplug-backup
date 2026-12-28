<?php
/**
 * Brings the files of a backup back, checks the site, and can put everything back as it was.
 *
 * The rules that make it safe:
 * - Everything is prepared in a folder of its own, the waiting room. Up to there the site does not change.
 * - Each move is written in a list before it is made, and nothing of before is deleted. Until the phase
 *   "clean" is written, all can go back: files with undo(), tables with return_tables().
 * - "clean" is written only after check_step() has seen that files and database are those of the backup, and
 *   last_step() that the site works. Where the site can't be asked, what was there before waits for an
 *   administrator to open the dashboard: see dashboard_opens().
 * - All that holds code changes in one phase, "swap". Before it, a file that loads before everything else
 *   takes its place: it goes on, or goes back, if the server stops us. See rescue(). What WordPress loads
 *   even earlier, the drop-ins, is taken away first and comes back last.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_action( 'plugins_loaded', __NAMESPACE__ . '\\open_door', 0 );
add_action( 'admin_footer', __NAMESPACE__ . '\\dashboard_opens', PHP_INT_MAX );

// phpcs:disable WordPress.WP.AlternativeFunctions, PluginCheck.CodeAnalysis.WriteFile -- A restore writes in wp-content: it is its job.

// Folders of wp-content with programs. What is inside each goes back exactly as it was, all in one go.
const PROGRAMS = array( 'plugins', 'themes', 'mu-plugins' );

// Name of the file that loads before the plugins. The zeros put it before the others of its folder, see rescue_name().
const RESCUE = '000-openplug-restore.php';

// Files of wp-content that WordPress loads by itself, before or in place of its own. It works without them.
const DROPINS = array( 'advanced-cache.php', 'object-cache.php', 'db.php', 'sunrise.php', 'fatal-error-handler.php', 'db-error.php' );

// Second line of the file of write_guard().
const GUARD = '// Written by OPBackup during a restore, and deleted at its end. It gives a table of before its name back.';

// What the site is asked before and after a restore, see ask().
const QUESTIONS = array( 'word', 'page', 'dashboard' );

/**
 * Where the files of a restore wait until all of them are ready. In wp-content, so that moving them
 * to their place is only a change of name.
 *
 * @return string
 */
function waiting_room() {
	return wp_normalize_path( WP_CONTENT_DIR ) . '/openplug-restore-' . key();
}

/**
 * Where a restore writes each move before making it.
 *
 * @return string
 */
function moves_file() {
	return waiting_room() . '/moves.txt';
}

/**
 * The same file, once the restore is going back. It changes name because that works also on a full disk.
 *
 * @return string
 */
function undo_file() {
	return waiting_room() . '/undo.txt';
}

/**
 * Where a restore writes which files of a live plugin or theme the backup does not know, when it can't
 * replace its folder in one go.
 *
 * @param int $number Its place in the list of what is exchanged.
 * @return string
 */
function extra_file( $number ) {
	return waiting_room() . "/extra-$number.txt";
}

/**
 * Whether the waiting room holds files of the site that are still to be put back.
 *
 * @return bool
 */
function holds_files() {
	clearstatcache();
	return is_file( moves_file() ) || ( is_file( undo_file() ) && filesize( undo_file() ) );
}

/**
 * Moves the waiting room elsewhere, when it may hold the only copy of some files of the site.
 *
 * @return string Its new path.
 */
function set_aside() {
	$to = waiting_room() . '-' . gmdate( 'Ymd-His' );
	return @rename( waiting_room(), $to ) ? $to : waiting_room(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Then it stays where it is.
}

/**
 * Waiting rooms with files that a restore could not put back.
 *
 * @return string[]
 */
function aside() {
	return (array) glob( addcslashes( waiting_room(), '*?[' ) . '-*', GLOB_ONLYDIR );
}

/**
 * Empties the waiting room, unless it holds files of the site that were never put back.
 */
function empty_room() {
	holds_files() ? set_aside() : delete_tree( waiting_room() );
}

/**
 * Files of a zip that a restore brings back.
 *
 * @param \ZipArchive $zip Zip.
 * @param array       $job Job.
 * @return string[] Paths from wp-content, by their number in the zip. Folders end with a slash.
 */
function wanted( $zip, $job ) {
	$names = array();
	$self  = 'plugins/' . basename( dirname( __DIR__ ) ) . '/';
	for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions
		$name = (string) $zip->getNameIndex( $i, \ZipArchive::FL_ENC_RAW );
		// Never outside wp-content, never what was not chosen, and never this plugin while it is running.
		if ( is_safe( rtrim( $name, '/' ) ) && in_array( group_of( $name ), $job['what'], true ) && basename( closed_mark() ) !== $name && 0 !== strpos( $name, $self ) && ! is_rescue( $name ) ) {
			$names[ $i ] = $name;
		}
	}
	return $names;
}

/**
 * Opens a zip of the backup.
 *
 * @param array  $job  Job.
 * @param string $part Its name.
 * @return \ZipArchive
 * @throws \Exception When it cannot be read.
 */
function open_part( $job, $part ) {
	$zip = new \ZipArchive();
	if ( true !== $zip->open( folder() . '/' . $job['id'] . '/' . $part ) ) {
		/* translators: %s: file name. */
		throw new \Exception( esc_html( sprintf( __( '%s cannot be read.', 'openplug-backup' ), $part ) ) );
	}
	return $zip;
}

/**
 * Names of the zips of the backup.
 *
 * @param array $job Job.
 * @return string[]
 */
function zips( $job ) {
	return array_values( preg_grep( '/^files-\d+\.zip$/', array_keys( $job['parts'] ) ) );
}

/**
 * Takes the files of one zip out, aside. The site does not change.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When a zip cannot be read.
 */
function extract_step( $job ) {
	$zips = zips( $job );
	$next = isset( $job['at']['next'] ) ? $job['at']['next'] : 0;
	$room = waiting_room();
	$mask = umask( 0022 ); // The web server must be able to read them, whoever runs this.
	try {
		if ( 0 === $next ) {
			empty_room();
			if ( present( $room ) ) {
				/* translators: %s: path of a folder. */
				throw new \Exception( esc_html( sprintf( __( 'The folder %s, of an earlier restore, cannot be deleted. Delete it, then restore again. Nothing was changed.', 'openplug-backup' ), $room ) ) );
			}
			open_room();
			wp_mkdir_p( $room . '/new' );
		}
		if ( isset( $zips[ $next ] ) ) {
			$job = extract_zip( $job, $zips[ $next ] );
			++$next;
		}
	} finally {
		umask( $mask );
	}
	$job['at']       = array( 'next' => $next );
	$job['progress'] = 50 + 30 * $next / max( 1, count( $zips ) );
	if ( $next >= count( $zips ) ) {
		$job['at']    = array();
		$job['phase'] = empty( $job['try'] ) ? 'place' : 'tried';
	}
	return $job;
}

/**
 * Takes the files of one zip out.
 *
 * @param array  $job  Job.
 * @param string $part Name of the zip.
 * @return array
 * @throws \Exception When something cannot be read or written.
 */
function extract_zip( $job, $part ) {
	$new   = waiting_room() . '/new';
	$zip   = open_part( $job, $part );
	$names = wanted( $zip, $job );
	$sizes = array();
	$sums  = array();
	$seen  = array();
	foreach ( $names as $i => $name ) {
		// Without these the site works. With those of another server it may not.
		if ( in_array( $name, array( 'object-cache.php', 'db.php', 'advanced-cache.php', 'sunrise.php' ), true ) && ! file_exists( WP_CONTENT_DIR . '/' . $name ) ) {
			$job['skipped'][ $name ] = $name;
			unset( $names[ $i ] );
			continue;
		}
		$about       = $zip->statIndex( $i );
		$sizes[ $i ] = $about ? (int) $about['size'] : 0;
		$sums[ $i ]  = $about ? sprintf( '%08x', $about['crc'] & 0xffffffff ) : '';
	}
	// What they take once out, and not what they take in the zip: a full disk stops the whole site.
	$size = array_sum( $sizes );
	$free = free_space_in( WP_CONTENT_DIR );
	if ( $free && $free < $size + 20 * MB_IN_BYTES ) {
		/* translators: 1: size needed, 2: size free. */
		throw new \Exception( esc_html( sprintf( __( 'There is not enough room on the server to prepare the files: at least %1$s more are needed and %2$s are free. Nothing was changed.', 'openplug-backup' ), size_format( $size, 1 ), size_format( $free, 1 ) ) ) );
	}
	foreach ( $names as $i => $name ) {
		$mode = mode_in( $zip, $i );
		if ( '/' === substr( $name, -1 ) ) {
			wp_mkdir_p( "$new/$name" );
			give_mode( rtrim( $name, '/' ), $mode );
			continue;
		}
		// By hand, and never more than it says: a ZIP that lies on its sizes would fill the disk.
		$in   = $zip->getStream( (string) $zip->getNameIndex( $i ) );
		$out  = $in && wp_mkdir_p( dirname( "$new/$name" ) ) ? @fopen( "$new/$name", 'w' ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- The error is handled right below.
		$done = $out ? stream_copy_to_stream( $in, $out, $sizes[ $i ] + 1 ) : false;
		$out && fclose( $out );
		clearstatcache( true, "$new/$name" );
		if ( $done > $sizes[ $i ] ) {
			/* translators: 1: path of a file, 2: name of a ZIP file. */
			throw new \Exception( esc_html( sprintf( __( '%1$s in %2$s is larger than it says: this backup is damaged. Nothing was changed.', 'openplug-backup' ), $name, $part ) ) );
		}
		if ( $done !== $sizes[ $i ] || filesize( "$new/$name" ) !== $done ) {
			/* translators: 1: path of a file, 2: name of a ZIP file. */
			throw new \Exception( esc_html( sprintf( __( '%1$s, from %2$s, could not be written whole in wp-content. Check its permissions and the free space. Nothing was changed.', 'openplug-backup' ), $name, $part ) ) );
		}
		// Read again from the disk: what goes in its place is what the backup holds, byte by byte.
		if ( hash_file( 'crc32b', "$new/$name" ) !== $sums[ $i ] ) {
			/* translators: 1: path of a file, 2: name of a ZIP file. */
			throw new \Exception( esc_html( sprintf( __( '%1$s, from %2$s, is not the same once written: the backup or the disk of the server is damaged. Nothing was changed.', 'openplug-backup' ), $name, $part ) ) );
		}
		$job['files'] = 1 + ( isset( $job['files'] ) ? $job['files'] : 0 );
		give_mode( $name, $mode );
		$wrong = no_way( $name, $seen );
		if ( $wrong ) {
			throw new \Exception( esc_html( $wrong . ' ' . __( 'Nothing was changed.', 'openplug-backup' ) ) );
		}
	}
	$zip->close();
	return $job;
}

/**
 * Gives a file taken out of a zip its permissions: never more than it had that day, nor than it has now.
 * What was closed to others, as a file with a password, stays closed.
 *
 * @param string $name Path from wp-content.
 * @param int    $was  Permissions of that day, 0 when the backup does not know.
 */
function give_mode( $name, $was ) {
	set_mode( waiting_room() . '/new/' . $name, WP_CONTENT_DIR . '/' . $name, $was );
}

/**
 * Permissions that a ZIP remembers of a file.
 *
 * @param \ZipArchive $zip ZIP.
 * @param int         $i   Number of the file.
 * @return int 0 when it does not know.
 */
function mode_in( $zip, $i ) {
	return $zip->getExternalAttributesIndex( $i, $system, $mode ) && \ZipArchive::OPSYS_UNIX === $system ? ( $mode >> 16 ) & 0777 : 0;
}

/**
 * The same, for any file.
 *
 * @param string $new  Path of the file taken out.
 * @param string $live Path of the one that is on the site.
 * @param int    $was  See give_mode().
 */
function set_mode( $new, $live, $was ) {
	$mode = is_dir( $new ) || $was & 0100 ? 0755 : 0644;
	$own  = fileowner( $new );
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- Not possible everywhere.
	$there = @fileowner( $live );
	// Who runs this may not be the web server, which must go on reading them.
	if ( $was && ( $own === $there || fileowner( WP_CONTENT_DIR ) === $own ) ) {
		$mode &= $was;
	}
	if ( $own === $there ) {
		$mode &= @fileperms( $live ) | ( is_dir( $new ) ? 0 : 0111 );
	}
	@chmod( $new, $mode | ( is_dir( $new ) ? 0700 : 0600 ) );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
}

/**
 * Why a file of the backup could not go in its place. Asked before anything moves.
 *
 * @param string $name Path from wp-content. It is already in the waiting room.
 * @param array  $seen What was found of each folder, for the next time.
 * @return string Nothing when it can.
 */
function no_way( $name, array &$seen ) {
	$root   = wp_normalize_path( WP_CONTENT_DIR );
	$live   = "$root/$name";
	$folder = dirname( $live );
	$parts  = explode( '/', $name );
	if ( count( $parts ) > 2 && in_array( $parts[0], PROGRAMS, true ) ) {
		$unit = "$root/$parts[0]/$parts[1]";
		if ( ! isset( $seen["whole $unit"] ) ) {
			$seen["whole $unit"] = is_dir( $unit ) && ! is_link( $unit ) && wp_is_writable( dirname( $unit ) ) && wp_is_writable( $unit );
		}
		if ( $seen["whole $unit"] ) {
			return ''; // Its folder is replaced whole, whatever is inside.
		}
	}
	if ( ! isset( $seen[ $folder ] ) ) {
		$near = $folder;
		while ( ! present( $near ) && dirname( $near ) !== $near ) {
			$near = dirname( $near );
		}
		$seen[ $folder ] = array( $near, is_dir( $near ), wp_is_writable( $near ) );
	}
	list( $near, $is_folder, $is_open ) = $seen[ $folder ];
	if ( ! $is_folder ) {
		/* translators: %s: path. */
		return sprintf( __( 'In the backup %s is a folder, and on the site it is now a file. Give that file another name, then restore again.', 'openplug-backup' ), $near );
	}
	if ( is_dir( $live ) && ! is_link( $live ) ) {
		/* translators: %s: path. */
		return sprintf( __( 'In the backup %s is a file, and on the site it is now a folder. Give that folder another name, then restore again.', 'openplug-backup' ), $live );
	}
	if ( ! $is_open && ! same_content( waiting_room() . "/new/$name", $live ) ) {
		/* translators: %s: path of a folder. */
		return sprintf( __( 'PHP is not allowed to write in the folder %s. Change its permissions, or ask your hosting, then restore again.', 'openplug-backup' ), $near );
	}
	return '';
}

/**
 * Puts media and other data in their place, file by file: they may be very many. What the site has added
 * in the meantime stays. What can hold code waits for swap_step(): only there somebody goes on if the
 * server stops us.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 */
function place_step( $job, $end ) {
	$new = waiting_room() . '/new';

	$job['progress'] = 85;
	foreach ( names_in( $new ) as $name ) {
		if ( is_dir( "$new/$name" ) && ! in_array( $name, PROGRAMS, true ) && ! place_files( $name, $end, true ) ) {
			return $job;
		}
	}
	$job['phase'] = 'prepare';
	return $job;
}

/**
 * Whether a file must change together with the plugins. Out of media, whatever is not a picture or an
 * archive: what a program reads can stop it as much as its code.
 *
 * @param string $name Path from wp-content.
 * @return bool
 */
function is_code( $name ) {
	return preg_match( '/\.(php\d*|phtml|inc)$/i', $name ) || ( 'others' === group_of( $name ) && ! is_compressed( $name ) );
}

/**
 * Lists the plugins, the themes and the single files that are left, and completes each folder with what
 * must stay of the live one. The live ones do not change.
 *
 * A plugin is replaced whole, in an instant: with half of its files old and half new, the site would
 * stop working, and the restore with it. So of the live one only what the backup could not hold stays.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When wp-content cannot be written.
 */
function prepare_step( $job, $end ) {
	$root = wp_normalize_path( WP_CONTENT_DIR );
	$new  = waiting_room() . '/new';
	$skip = skip_of( $job );
	if ( ! isset( $job['units'] ) ) {
		$job['units'] = array();
		foreach ( array_diff( names_in( $new ), DROPINS ) as $name ) {
			if ( is_dir( "$new/$name" ) && ! in_array( $name, PROGRAMS, true ) ) {
				$job['units'][] = array( $name, 'rest' ); // Media and data are in their place, but not what is_code() left.
				continue;
			}
			foreach ( is_dir( "$new/$name" ) ? names_in( "$new/$name" ) : array( '' ) as $child ) {
				$path           = '' === $child ? $name : "$name/$child";
				$job['units'][] = array( $path, is_dir( "$new/$path" ) ? 'folder' : 'files' );
			}
		}
	}
	$next  = isset( $job['at']['next'] ) ? $job['at']['next'] : 0;
	$first = true; // Each step does at least one, or it could never end.
	while ( isset( $job['units'][ $next ] ) && ( $first || microtime( true ) < $end ) ) {
		list( $name, $how ) = $job['units'][ $next ];
		if ( 'rest' !== $how && ( is_link( "$root/$name" ) || 0 === strpos( folder() . '/', "$root/$name/" ) ) ) {
			$how = 'files'; // This folder can't be moved, so its files are, one by one.
		}
		$how = 'folder' === $how ? complete( $name, $skip, $end ) : $how;
		if ( null === $how ) {
			break; // What is already there is not brought again: it goes on from here.
		}
		if ( 'files' === $how && is_dir( "$new/$name" ) ) {
			list_extra( $next, $name, $skip );
		}
		$job['units'][ $next ][1] = $how;
		++$next;
		$first = false;
	}
	$job['at']       = array( 'next' => $next );
	$job['progress'] = 90 + 3 * $next / max( 1, count( $job['units'] ) );
	if ( $next >= count( $job['units'] ) ) {
		$job['at']    = array();
		$job['phase'] = 'ask';
	}
	return $job;
}

/**
 * Brings in a new plugin what must stay of the live one.
 *
 * @param string   $name Path from wp-content.
 * @param callable $skip See skip_of().
 * @param float    $end  When to stop.
 * @return string|null "folder" when it can go in its place, "files" when it can't be done. Null when there is more to do.
 */
function complete( $name, $skip, $end ) {
	$root = wp_normalize_path( WP_CONTENT_DIR );
	$new  = waiting_room() . '/new';
	$stop = 0;
	foreach ( only_in( "$root/$name", "$new/$name", $name, $skip ) as $path => $stays ) {
		if ( ! $stays ) {
			continue;
		}
		if ( ! carry( "$root/$path", "$new/$path" ) ) {
			return 'files';
		}
		// Only finding the first one may take all the time, so from there it always works for a while.
		$stop = $stop ? $stop : max( $end, microtime( true ) + 5 );
		if ( microtime( true ) > $stop ) {
			return null;
		}
	}
	return 'folder';
}

/**
 * Lists the files of a live plugin that the backup does not know. All in one go, before the first one
 * moves: after that, it could not be told any more.
 *
 * @param int      $number Its place in the list of what is exchanged.
 * @param string   $name   Path from wp-content.
 * @param callable $skip   See skip_of().
 * @throws \Exception When it cannot be written.
 */
function list_extra( $number, $name, $skip ) {
	$file = extra_file( $number );
	if ( is_file( $file ) ) {
		return;
	}
	$list  = fopen( "$file.tmp", 'w' );
	$whole = (bool) $list;
	foreach ( $list ? only_in( wp_normalize_path( WP_CONTENT_DIR ) . "/$name", waiting_room() . "/new/$name", $name, $skip ) : array() as $path => $stays ) {
		$whole = $whole && ( $stays || strlen( $path ) + 1 === fwrite( $list, "$path\n" ) );
	}
	if ( ! $whole || ! fclose( $list ) || ! rename( "$file.tmp", $file ) ) {
		throw new \Exception( esc_html__( 'wp-content cannot be written. The disk may be full.', 'openplug-backup' ) );
	}
}

/**
 * What a backup does not hold of plugins and themes: left out by hand, or not readable that day.
 *
 * @param array $job Job.
 * @return callable Says it of a path from wp-content, with a slash before.
 */
function skip_of( array $job ) {
	$skip  = skip_pattern( isset( $job['skip'] ) ? $job['skip'] : (array) settings()->get( 'skip' ) );
	$left  = array_flip( isset( $job['left'] ) ? $job['left'] : array() );
	$whole = count( $left ) >= ( isset( $job['left_all'] ) ? $job['left_all'] : 0 );
	return function ( $path ) use ( $skip, $left, $whole ) {
		// Without the whole list of what could not be read, anything could be one of them.
		return ! $whole || isset( $left[ ltrim( $path, '/' ) ] ) || is_left_out( $path, $skip );
	};
}

/**
 * What a folder has and another one has not.
 *
 * @param string        $from  Folder.
 * @param string        $to    The other one.
 * @param string        $name  Its path from wp-content.
 * @param callable|null $skip  What backups leave out, see skip_of(). Null: all of this folder.
 * @param int           $since If given, also what is newer than in the other one, if there it has not changed since this time.
 * @return \Generator Paths from wp-content, and whether each must stay, because the backup could not hold it.
 */
function only_in( $from, $to, $name, $skip, $since = 0 ) {
	foreach ( names_in( $from ) as $child ) {
		$one    = "$from/$child";
		$two    = "$to/$child";
		$path   = "$name/$child";
		$stays  = null === $skip || $skip( "/$path" );
		$folder = is_dir( $one ) && ! is_link( $one ) && is_readable( $one );
		if ( ! present( $two ) || ( $since && ! $folder && is_newer( $one, $two, $since ) ) ) {
			if ( $stays || ! $folder ) {
				yield $path => $stays || is_link( $one ) || ! is_readable( $one ) || ! is_safe( $path );
			}
		}
		if ( $folder ) {
			yield from only_in( $one, $two, $path, $stays ? null : $skip, $since );
		}
	}
}

/**
 * Whether a file has been written after its copy was made, and the copy has not been touched since.
 *
 * @param string $one   Path.
 * @param string $two   Path of its copy.
 * @param int    $since Time from which only the copy was in use.
 * @return bool
 */
function is_newer( $one, $two, $since ) {
	if ( ! is_file( $one ) || ! is_file( $two ) || filemtime( $two ) >= $since || same_file( $one, $two ) ) {
		return false;
	}
	$later = filemtime( $one ) - filemtime( $two );
	return $later > 0 || filesize( $one ) !== filesize( $two ) || ( 0 === $later && filemtime( $one ) > $since - MINUTE_IN_SECONDS && ! same_content( $one, $two ) );
}

/**
 * Brings one thing from a folder to another, without copying its content when possible.
 *
 * @param string $from Path.
 * @param string $to   New path.
 * @return bool
 */
function carry( $from, $to ) {
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- What can't be done this way is done file by file.
	if ( ! wp_mkdir_p( dirname( $to ) ) ) {
		return false;
	}
	if ( is_link( $from ) ) {
		return @symlink( readlink( $from ), $to );
	}
	if ( is_dir( $from ) ) {
		return is_readable( $from ) && @mkdir( $to, fileperms( $from ) & 0777 );
	}
	if ( function_exists( 'link' ) && @link( $from, $to ) ) {
		return true;
	}
	$part = dirname( $to ) . '/.openplug-part'; // A copy stopped halfway must not be taken for the file.
	$done = @copy( $from, $part ) && @chmod( $part, fileperms( $from ) & 0777 ) && @touch( $part, filemtime( $from ) ) && @rename( $part, $to );
	$done || @unlink( $part );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
	return $done;
}

/**
 * Names inside a folder.
 *
 * @param string $folder Path.
 * @return string[]
 */
function names_in( $folder ) {
	$names = is_dir( $folder ) ? @scandir( $folder ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Some folders may be closed to PHP.
	return $names ? array_values( array_diff( $names, array( '.', '..' ) ) ) : array();
}

/**
 * Whether there is something at a path, also a link that leads nowhere.
 *
 * @param string $path Path.
 * @return bool
 */
function present( $path ) {
	return is_link( $path ) || file_exists( $path );
}

/**
 * Whether two paths are two names of the same file.
 *
 * @param string $one Path.
 * @param string $two Path.
 * @return bool
 */
function same_file( $one, $two ) {
	clearstatcache();
	if ( is_link( $one ) || is_link( $two ) || ! is_file( $one ) || ! is_file( $two ) ) {
		return false;
	}
	$a = stat( $one );
	$b = stat( $two );
	return $a && $b && $a['ino'] && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev'];
}

/**
 * Whether two files hold the same.
 *
 * @param string $one Path.
 * @param string $two Path.
 * @return bool
 */
function same_content( $one, $two ) {
	return is_file( $one ) && is_file( $two ) && is_readable( $two ) && filesize( $one ) === filesize( $two ) && md5_file( $one ) === md5_file( $two );
}

/**
 * Adds a line to one of our lists.
 *
 * @param string $file Path.
 * @param string $line Line.
 * @throws \Exception When it cannot be written.
 */
function append( $file, $line ) {
	if ( strlen( $line ) !== file_put_contents( $file, $line, FILE_APPEND ) ) {
		throw new \Exception( esc_html__( 'wp-content cannot be written. The disk may be full.', 'openplug-backup' ) );
	}
}

/**
 * Writes a move before it is made, so that it can be undone even if the server stops us in between.
 *
 * @param string $how  "-" a folder goes in old, "=" a file goes in kept, "+" there was nothing, ">" the one that was there had gone in kept before.
 * @param string $name Path from wp-content.
 * @throws \Exception When it cannot be written.
 */
function note( $how, $name ) {
	wp_mkdir_p( waiting_room() . '/gone' ); // Needed to go back, when there may be no room to make it.
	append( moves_file(), "$how$name\n" );
}

/**
 * Puts one file in its place, and keeps the one that was there.
 *
 * @param string $name Path from wp-content.
 * @throws \Exception When it cannot be written.
 */
function place_file( $name ) {
	$room = waiting_room();
	$live = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
	$kept = "$room/kept/$name";
	$part = "$room/part/$name"; // Where it stops on its way: on another disk a move is a copy.
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- Errors are handled right here.
	if ( same_file( "$room/new/$name", $live ) ) {
		@unlink( "$room/new/$name" ); // Brought by carry(): the live one is the right one.
		return;
	}
	if ( ! wp_is_writable( dirname( $live ) ) && same_content( "$room/new/$name", $live ) ) {
		@unlink( "$room/new/$name" ); // In a closed folder, but there is nothing to change.
		return;
	}
	$ok = wp_mkdir_p( dirname( $live ) ) && wp_mkdir_p( dirname( $kept ) ) && wp_mkdir_p( dirname( $part ) ) && ( is_link( $live ) || ! is_dir( $live ) );
	if ( $ok && ! present( $kept ) ) {
		if ( ! present( $live ) && present( $part ) ) {
			$ok = @rename( $part, $kept ); // The server had stopped us here.
		} elseif ( ! present( $live ) ) {
			note( '+', $name );
		} else {
			note( '=', $name );
			// Two names for the same file, so that it never lacks. Where that is not possible, it is moved.
			$ok = ( ! is_link( $live ) && function_exists( 'link' ) && @link( $live, $kept ) ) || ( @rename( $live, $part ) && @rename( $part, $kept ) );
		}
	}
	if ( ! $ok || ! @rename( "$room/new/$name", $live ) ) {
		/* translators: %s: path of a file. */
		throw new \Exception( esc_html( sprintf( __( 'The file %s could not be written. Check the permissions of its folder, then restore again.', 'openplug-backup' ), $live ) ) );
	}
	// phpcs:enable WordPress.PHP.NoSilencedErrors
}

/**
 * Puts aside a file of a plugin or theme that the backup does not know.
 *
 * @param string $name Path from wp-content.
 * @throws \Exception When it cannot be moved.
 */
function remove_file( $name ) {
	$room = waiting_room();
	$live = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
	if ( present( "$room/kept/$name" ) ) {
		return;
	}
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- Errors are handled right here.
	wp_mkdir_p( dirname( "$room/kept/$name" ) );
	wp_mkdir_p( dirname( "$room/part/$name" ) );
	if ( present( $live ) ) {
		note( '=', $name );
		@rename( $live, "$room/part/$name" );
	}
	if ( present( $live ) || ( present( "$room/part/$name" ) && ! @rename( "$room/part/$name", "$room/kept/$name" ) ) ) {
		/* translators: %s: path of a file. */
		throw new \Exception( esc_html( sprintf( __( 'The file %s could not be moved. Check the permissions of its folder, then restore again.', 'openplug-backup' ), $live ) ) );
	}
	// phpcs:enable WordPress.PHP.NoSilencedErrors
}

/**
 * Whether something that an earlier restore has brought can go away with it.
 *
 * @param string   $name Path from wp-content.
 * @param string[] $what Groups that are being restored.
 * @return bool Never this plugin while it is running, nor its backups.
 */
function is_ours_to_take( $name, array $what ) {
	$live = wp_normalize_path( WP_CONTENT_DIR ) . "/$name/";
	return is_safe( $name ) && in_array( group_of( $name ), $what, true ) && ! is_rescue( $name ) && 0 !== strpos( wp_normalize_path( __DIR__ ), $live ) && 0 !== strpos( folder() . '/', $live );
}

/**
 * Puts aside a file or a whole folder. If this restore goes back, it comes back too.
 *
 * @param string $name Path from wp-content.
 * @throws \Exception When it cannot be moved.
 */
function remove_unit( $name ) {
	$live = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
	$old  = waiting_room() . '/old/' . $name;
	if ( ! is_dir( $live ) || is_link( $live ) ) {
		remove_file( $name );
		return;
	}
	if ( ! present( $old ) ) {
		wp_mkdir_p( dirname( $old ) );
		note( '-', $name );
		if ( @rename( $live, $old ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- If not, file by file.
			return;
		}
	}
	foreach ( names_in( $live ) as $child ) {
		remove_unit( "$name/$child" );
	}
	@rmdir( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Empty, or it stays.
}

/**
 * Puts the files of a folder in their place one by one. What is moved is not there the next time, so it can stop and go on.
 *
 * @param string $name Path from wp-content.
 * @param float  $end  When to stop.
 * @param bool   $calm Whether to leave there what can hold code.
 * @return bool Whether it finished.
 */
function place_files( $name, $end, $calm = false ) {
	$from = waiting_room() . '/new/' . $name;
	$live = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
	if ( ! is_dir( $from ) || is_link( $from ) ) {
		present( $from ) && ! ( $calm && is_code( $name ) ) && place_file( $name );
		return true;
	}
	$names = names_in( $from );
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- What is left goes at the end.
	if ( ! $names && ! present( $live ) && wp_mkdir_p( $live ) ) {
		@chmod( $live, fileperms( $from ) & 0777 ); // It was empty that day too.
	}
	foreach ( $names as $child ) {
		if ( microtime( true ) > $end || ! place_files( "$name/$child", $end, $calm ) ) {
			return false;
		}
	}
	@rmdir( $from );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
	return true;
}

/**
 * Puts a whole folder in its place in an instant.
 *
 * @param string $name Path from wp-content.
 * @return bool False when folders can't be moved here, as on some kinds of disk. Then nothing has changed.
 */
function place_folder( $name ) {
	$new  = waiting_room() . '/new/' . $name;
	$old  = waiting_room() . '/old/' . $name;
	$live = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
	if ( ! present( $new ) ) {
		return true; // The server had stopped us right after.
	}
	wp_mkdir_p( dirname( $old ) );
	wp_mkdir_p( dirname( $live ) );
	if ( ! present( $old ) ) {
		note( present( $live ) ? '-' : '+', $name );
	}
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- The answer says it.
	if ( present( $live ) && ! @rename( $live, $old ) ) {
		return false;
	}
	if ( @rename( $new, $live ) ) {
		return true;
	}
	present( $old ) && @rename( $old, $live );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
	return false;
}

/**
 * Takes away what WordPress loads before rescue(): with other plugins under it, it could stop the site
 * where nobody can go on. All of it is ready to come back with put_last().
 *
 * @param string[] $names Names of drop-ins.
 * @throws \Exception When one can't be moved.
 */
function put_aside( array $names ) {
	$room = waiting_room();
	$root = wp_normalize_path( WP_CONTENT_DIR );
	foreach ( $names as $name ) {
		$live = "$root/$name";
		if ( is_guard( $live ) ) {
			continue;
		}
		if ( present( $live ) && present( "$room/kept/$name" ) ) {
			wp_delete_file( $live ); // A program that was running has just written it again.
		}
		if ( present( $live ) && 'db.php' === $name && ! is_plain_database() ) {
			continue; // Without it, nobody would find the database.
		}
		if ( present( $live ) && ! present( "$room/new/$name" ) && ! carry( $live, "$room/new/$name" ) ) {
			throw new \Exception( esc_html__( 'wp-content cannot be written. The disk may be full.', 'openplug-backup' ) );
		}
		if ( present( $live ) || present( "$room/part/$name" ) ) {
			remove_file( $name );
		}
	}
}

/**
 * Whether there are drop-ins that wait to come back.
 *
 * @return bool
 */
function has_last() {
	foreach ( DROPINS as $name ) {
		if ( present( waiting_room() . "/new/$name" ) ) {
			return true;
		}
	}
	return false;
}

/**
 * Puts the drop-ins in their place: those of the backup, or those of before when it has none.
 *
 * @throws \Exception When one can't be moved.
 */
function put_last() {
	$room = waiting_room();
	$root = wp_normalize_path( WP_CONTENT_DIR );
	foreach ( DROPINS as $name ) {
		if ( ! present( "$room/new/$name" ) ) {
			continue;
		}
		if ( is_guard( "$root/$name" ) ) {
			wp_delete_file( "$root/$name" );
		}
		if ( ! present( "$room/kept/$name" ) ) {
			place_file( $name );
			continue;
		}
		note( '>', $name );
		if ( ! @rename( "$room/new/$name", "$root/$name" ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Handled right here.
			/* translators: %s: path of a file. */
			throw new \Exception( esc_html( sprintf( __( 'The file %s could not be written. Check the permissions of its folder, then restore again.', 'openplug-backup' ), "$root/$name" ) ) );
		}
	}
}

/**
 * Takes away at once the drop-ins just put in their place, when the site does not work with them: the
 * next request could not even start. undo() does the rest.
 */
function take_away() {
	$room = waiting_room();
	wp_mkdir_p( "$room/gone" );
	foreach ( DROPINS as $name ) {
		$live = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
		if ( present( $live ) && present( "$room/kept/$name" ) ) {
			@rename( $live, "$room/gone/" . uniqid( '', true ) ) || wp_delete_file( $live ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- One or the other.
		}
	}
}

/**
 * Asks the site how it is before it changes, to know later what is new.
 *
 * @param array $job Job.
 * @return array
 */
function ask_step( $job ) {
	if ( ! ask_next( $job, 'asked' ) ) {
		$job['phase'] = 'swap';
	}
	return $job;
}

/**
 * Asks the site one of the QUESTIONS. Those without an answer are asked again, up to three times: a busy
 * server can lose one. Only when the first two are both lost, it is not insisted.
 *
 * @param array  $job  Job. Gets the answer.
 * @param string $list Where the answers go: "asked" before the exchange, "seen" after it.
 * @return bool Whether something was asked. If not, there is nothing left to ask.
 */
function ask_next( array &$job, $list ) {
	$answers = isset( $job[ $list ] ) ? $job[ $list ] : array();
	for ( $turn = isset( $job['turn'] ) ? $job['turn'] : 0; $turn < 9; $turn++ ) {
		if ( $turn > 1 && ! array_filter( $answers ) ) {
			break;
		}
		$what = QUESTIONS[ $turn % 3 ];
		if ( empty( $answers[ $what ] ) ) {
			// Written before: where the site can't ask itself, waiting may take longer than the server allows.
			$job['turn']          = $turn + 1;
			$job[ $list ][ $what ] = 0;
			write_job( $job );
			$job[ $list ][ $what ] = ask( $job, $what );
			return true;
		}
	}
	unset( $job['turn'] );
	return false;
}

/**
 * Puts plugins, themes, all that can hold code and the database in their place, in one go. If something
 * refuses, fail() puts everything back.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When something refuses.
 */
function swap_step( $job ) {
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- Nothing must stop it here.
	}
	$database = in_array( 'database', $job['what'], true );
	$units    = isset( $job['units'] ) ? $job['units'] : array();
	if ( $database && ! find_temporary( 'old' ) ) {
		$job = ready_tables( $job ); // All that takes time, before the first plugin moves.
	}
	if ( $units && ! is_dir( waiting_room() . '/new' ) && ! holds_files() ) {
		throw new \Exception( esc_html__( 'The files prepared for the restore are not there any more. Nothing was changed.', 'openplug-backup' ) );
	}
	open_room(); // For the second copy of the notes, also when only the database is restored.
	$job['since'] = isset( $job['since'] ) ? $job['since'] : time();
	write_job( $job );
	if ( needs_rescue( $job['what'] ) && ! write_rescue() && empty( $job['risk'] ) ) {
		throw new \Exception( esc_html( no_rescue() ) );
	}
	foreach ( empty( $job['exact'] ) ? array() : added_by( $job['id'] ) as $name ) {
		is_ours_to_take( $name, $job['what'] ) && remove_unit( $name );
	}
	put_aside( $units && rescue_files() ? DROPINS : array( 'db-error.php' ) ); // They stay where there is nothing to load before them.
	foreach ( $units as $i => $unit ) {
		if ( 'folder' === $unit[1] && ! place_folder( $unit[0] ) ) {
			// Written before the first file: with some files moved, the folder must not be moved the next time.
			list_extra( $i, $unit[0], skip_of( $job ) );
			$job['units'][ $i ][1] = 'files';
			write_job( $job );
		}
		if ( 'folder' !== $job['units'][ $i ][1] ) {
			place_files( $unit[0], INF );
			$list = is_file( extra_file( $i ) ) ? fopen( extra_file( $i ), 'r' ) : false;
			$path = $list ? fgets( $list ) : false;
			while ( false !== $path ) {
				remove_file( rtrim( $path, "\n" ) );
				$path = fgets( $list );
			}
		}
	}
	check_files( $job );
	if ( $database ) {
		write_guard( $job );
		$job = exchange_tables( $job );
		silence();
		renew_plan();
	}
	forget_old_code();
	$job['phase']    = 'check';
	$job['progress'] = 95;
	return $job;
}

/**
 * Keeps the plugins of before, still in the memory of this request, from writing in the restored database
 * when it ends.
 *
 * @param bool $asks Only to ask whether it has been done.
 * @return bool
 */
function silence( $asks = false ) {
	static $done = false;
	if ( ! $asks ) {
		$done = true;
		remove_all_actions( 'shutdown' );
		add_action( 'shutdown', 'wp_ob_end_flush_all', 1 ); // Of WordPress.
	}
	return $done;
}

/**
 * Checks that plugins, themes and single files are those of the backup, one by one. Of media and other
 * data each move has been checked, and from then on the site may have changed them.
 *
 * @param array $job Job.
 * @throws \Exception When one is not.
 */
function check_files( $job ) {
	clearstatcache();
	foreach ( zips( $job ) as $part ) {
		$zip = open_part( $job, $part );
		foreach ( wanted( $zip, $job ) as $i => $name ) {
			if ( isset( $job['skipped'][ $name ] ) || in_array( $name, DROPINS, true ) || '/' === substr( $name, -1 ) || ( strpos( $name, '/' ) && ! in_array( strtok( $name, '/' ), PROGRAMS, true ) ) ) {
				continue;
			}
			$live  = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
			$about = $zip->statIndex( $i );
			if ( ! is_file( $live ) || filesize( $live ) !== $about['size'] ) {
				/* translators: %s: path of a file. */
				throw new \Exception( esc_html( sprintf( __( 'After the restore, the file %s was not the one of the backup.', 'openplug-backup' ), $live ) ) );
			}
		}
		$zip->close();
	}
}

/**
 * Makes PHP and WordPress forget what they remember of before.
 */
function forget_old_code() {
	if ( function_exists( 'opcache_reset' ) ) {
		@opcache_reset(); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Not allowed on some servers.
	}
	wp_cache_flush();
}

/**
 * Asks the site one thing, as a visitor would:
 * - word: something that needs WordPress, all its plugins and the database.
 * - page: its first page, that needs the theme too.
 * - dashboard: our own page, as an administrator sees it. From there a restore can be undone.
 *
 * @param array  $job  Job.
 * @param string $what One of QUESTIONS.
 * @return int Status: 200 is good, 0 is no answer at all, 1 an answer that is not the right one, or not whole.
 */
function ask( array $job, $what ) {
	$options = array(
		'timeout'   => 10, // Some servers stop everything after 30 seconds.
		// Like somebody logged in, to whom caches give no ready-made page.
		'headers'   => array(
			'Cache-Control' => 'no-cache',
			'Cookie'        => 'wordpress_logged_in_openplug=1',
		),
		'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of WordPress.
	);

	$options['headers']['X-OpenPlug-Look'] = look_key( $job ); // The site may be closed to visitors.
	if ( 'word' === $what ) {
		$options['body'] = array(
			'action'      => 'openplug_backup_check',
			'_ajax_nonce' => $job['token'],
		);
		$reply           = wp_remote_post( admin_url( 'admin-ajax.php' ), $options );
	} elseif ( 'page' === $what ) {
		$reply = wp_remote_get( add_query_arg( 'openplug-check', time(), home_url( '/' ) ), $options );
	} else {
		$job['door'] = bin2hex( random_bytes( 24 ) );
		write_job( $job );
		$options['redirection'] = 0;
		$options['headers']     = array( 'X-OpenPlug-Door' => $job['door'] ) + $options['headers'];
		$reply                  = wp_remote_get( page_url(), $options );
		unset( $job['door'] );
		write_job( $job );
	}
	$status = (int) wp_remote_retrieve_response_code( $reply );
	$text   = wp_remote_retrieve_body( $reply );
	$whole  = 'word' === $what ? false !== strpos( $text, answer( $job ) ) : false !== stripos( $text, '</html' ); // An error can cut it.
	if ( 'dashboard' === $what ) {
		// There WordPress puts its page of the error after the half that was already sent, and closes it well.
		$whole = $whole && false !== strpos( $text, 'id="wpfooter"' ) && false === strpos( $text, 'class="wp-die-message"' );
	}
	return 200 === $status && ! $whole ? 1 : $status;
}

/**
 * The word that ask() waits for: only who reads the same database can say it.
 *
 * @param array $job Job.
 * @return string
 */
function answer( array $job ) {
	return md5( $job['token'] . '|' . live_mark() );
}

/**
 * Checks that the restored site works, before anything of before is deleted. One question at a time, and
 * what comes out is written: a server that stops everything after some seconds must not make it start again.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When the site does not work.
 */
function check_step( $job ) {
	if ( in_array( 'database', $job['what'], true ) && ! is_exchanged( $job ) ) {
		throw new \Exception( esc_html__( 'After the restore, the database was not the one of the backup.', 'openplug-backup' ) );
	}
	$wrong = look( $job );
	if ( null === $wrong ) {
		return $job;
	}
	if ( '' !== $wrong && ! has_last() ) {
		return look_again( $job, $wrong );
	}
	$job['phase'] = 'last'; // If something is wrong, it may be the drop-ins that lack: last_step() asks again with them.
	return $job;
}

/**
 * Asks the restored site one thing, and says how it is.
 *
 * @param array $job Job. Gets the answer.
 * @return string|null What is wrong, nothing if all is well, null when there is more to ask.
 */
function look( array &$job ) {
	$wrong = wrong_answer( $job );
	if ( '' === $wrong && ask_next( $job, 'seen' ) ) {
		return null;
	}
	return wrong_answer( $job );
}

/**
 * Prepares to look at the site another time: PHP may need some moments to notice the new files.
 *
 * @param array  $job   Job.
 * @param string $wrong What was wrong.
 * @return array
 * @throws \Exception With what was wrong, the third time.
 */
function look_again( array $job, $wrong ) {
	$job['round'] = 1 + ( isset( $job['round'] ) ? $job['round'] : 0 );
	if ( $job['round'] > 2 ) {
		throw new \Exception( esc_html( $wrong ) );
	}
	sleep( 3 );
	unset( $job['seen'], $job['turn'] );
	return $job;
}

/**
 * What the answers of the restored site say against it. An error is always bad news, unless the site was
 * known to give one before. No answer is, if there was one before and it was asked three times.
 *
 * @param array $job Job.
 * @return string Nothing when all is well, or not known.
 */
function wrong_answer( array $job ) {
	foreach ( isset( $job['seen'] ) ? $job['seen'] : array() as $what => $now ) {
		$before = isset( $job['asked'][ $what ] ) ? $job['asked'][ $what ] : 0;
		if ( 0 === $now && isset( $job['turn'] ) ) {
			continue; // It will be asked again.
		}
		if ( is_failure( $what, $now ) && ( 200 === $before || ( $now >= 500 && ( $before < 500 || 503 === $before ) ) ) ) {
			return failure( $what, $now );
		}
	}
	return '';
}

/**
 * Whether the restored site has been seen to work, whole.
 *
 * @param array $job Job.
 * @return bool
 */
function is_seen( array $job ) {
	return isset( $job['seen'] ) && array_fill_keys( QUESTIONS, 200 ) == $job['seen']; // phpcs:ignore WordPress.PHP.StrictComparisons, Universal.Operators.StrictComparisons -- In any order.
}

/**
 * What to say when that is not sure.
 *
 * @param array $job Job.
 * @return string
 */
function doubt( array $job ) {
	$seen = ( isset( $job['seen'] ) ? $job['seen'] : array() ) + array_fill_keys( QUESTIONS, 0 );
	if ( max( $seen ) >= 500 ) {
		/* translators: %s: number of an error, such as 500. */
		return sprintf( __( 'Files and database are those of the backup, but the site answers with an error (%s). Open it and look.', 'openplug-backup' ), max( $seen ) );
	}
	if ( 200 !== $seen['word'] || 200 !== $seen['page'] ) {
		return __( 'Files and database are those of the backup, but this server could not check that the pages open: look at them yourself.', 'openplug-backup' );
	}
	return __( 'The site answers, but this server could not check the dashboard: look at its pages yourself.', 'openplug-backup' );
}

/**
 * Whether an answer says that the site does not work.
 *
 * @param string $what   What was asked, see ask().
 * @param int    $status The answer.
 * @return bool
 */
function is_failure( $what, $status ) {
	return 0 === $status || ( 1 === $status && 'word' !== $what ) || ( $status >= 500 && 503 !== $status ); // 503 is a site closed on purpose.
}

/**
 * What to say when the restored site does not work.
 *
 * @param string $what   What was asked, see ask().
 * @param int    $status The answer.
 * @return string
 */
function failure( $what, $status ) {
	$status = $status > 1 ? $status : __( 'no whole answer', 'openplug-backup' );
	if ( 'dashboard' === $what ) {
		/* translators: %s: number of an error, such as 500. */
		return sprintf( __( 'With what comes from the backup, the dashboard did not open any more (%s). It may need something that this server lacks, or a part of the backup that you did not choose.', 'openplug-backup' ), $status );
	}
	/* translators: %s: number of an error, such as 500. */
	return sprintf( __( 'With what comes from the backup, the site did not work any more (%s). It may need something that this server lacks, or a part of the backup that you did not choose.', 'openplug-backup' ), $status );
}

/**
 * Puts the drop-ins in their place, sees that the site works with them too, and closes the way back. In
 * one go: with one that does not work, no other request could start.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When the site does not work with them.
 */
function last_step( $job ) {
	if ( ! empty( $job['last'] ) || has_last() ) {
		if ( empty( $job['last'] ) ) {
			$job['last'] = true;
			unset( $job['seen'], $job['turn'], $job['round'] ); // Without them, it was another site.
			write_job( $job );
		}
		put_last();
		forget_old_code();
		do {
			$wrong = look( $job );
			if ( $wrong ) {
				try {
					// Without any answer it does not insist: the server could stop us with a site that does not start.
					$job = look_again( array_filter( $job['seen'] ) ? $job : array( 'round' => 9 ) + $job, $wrong );
				} catch ( \Exception $error ) {
					take_away();
					throw $error;
				}
			}
		} while ( '' !== $wrong );
	}
	if ( is_seen( $job ) ) {
		$job['phase'] = 'around';
		// Where pages are kept in the memory of another program, only who loads its drop-in can empty it.
		$job['pause'] = ! empty( $job['last'] ) && 'cli' !== PHP_SAPI && ! wp_using_ext_object_cache() && is_file( WP_CONTENT_DIR . '/object-cache.php' );
	} else {
		tie_stay( $job );
		$job['phase']  = 'wait';
		$job['opened'] = time();
		$job['note']   = doubt( $job );
		$job['asks']   = max( isset( $job['seen'] ) ? $job['seen'] + array( 0 ) : array( 0 ) ) >= 500; // The dashboard that opens is no proof that the site does.
	}
	write_job( $job );
	return $job;
}

/**
 * Leaves the restored site as it is, with all of before still aside, until dashboard_opens() or until
 * somebody asks to go back.
 *
 * @param array $job Job.
 * @return array See step().
 */
function wait_for_dashboard( array $job ) {
	if ( empty( $job['fresh'] ) && ( wp_using_ext_object_cache() || ! is_file( WP_CONTENT_DIR . '/object-cache.php' ) ) ) {
		wp_cache_flush(); // Once, by who loads that file: what it remembers is of before.
		$job['fresh'] = true;
		write_job( $job );
	}
	return array(
		'busy'  => true,
		'waits' => true,
	) + report( $job, false );
}

/**
 * Closes the way back of a restore that could not be checked: an administrator has just got a page of the
 * dashboard, down to its end.
 */
function dashboard_opens() {
	$job = job();
	if ( ! $job || 'wait' !== $job['phase'] || ! empty( $job['asks'] ) || ! current_user_can( capability() ) ) {
		return;
	}
	$lock = turn( true );
	$job  = job();
	if ( ! is_resource( $lock ) || ! $job || 'wait' !== $job['phase'] || is_going_back( $job ) ) {
		return;
	}
	$job['phase'] = 'clean';
	try {
		write_job( $job );
	} catch ( \Exception $error ) {
		unset( $error ); // The next page tries again.
	}
}

/**
 * Lets who asks for the dashboard in ask() in, as an administrator: only our page, only to look, and only
 * with a key that nobody else has seen and that lives as long as the question.
 */
function open_door() {
	$key  = isset( $_SERVER['HTTP_X_OPENPLUG_DOOR'] ) && is_string( $_SERVER['HTTP_X_OPENPLUG_DOOR'] ) ? $_SERVER['HTTP_X_OPENPLUG_DOOR'] : ''; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Only compared.
	$path = isset( $_SERVER['SCRIPT_NAME'] ) ? basename( sanitize_text_field( wp_unslash( $_SERVER['SCRIPT_NAME'] ) ) ) : '';
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( '' === $key || ! is_admin() || ! is_main_site() || 'admin.php' !== $path || ! isset( $_GET['page'], $_SERVER['REQUEST_METHOD'] ) || 'openplug-backup' !== $_GET['page'] || 'GET' !== $_SERVER['REQUEST_METHOD'] ) {
		return;
	}
	$job = job();
	if ( empty( $job['door'] ) || ! in_array( $job['phase'], array( 'ask', 'check', 'last' ), true ) || ! hash_equals( $job['door'], $key ) ) {
		return;
	}
	forget_old_code();
	$user = an_administrator();
	if ( ! $user ) {
		return;
	}
	$until   = time() + MINUTE_IN_SECONDS;
	$session = \WP_Session_Tokens::get_instance( $user );
	$token   = $session->create( $until );
	foreach ( array(
		AUTH_COOKIE        => 'auth',
		SECURE_AUTH_COOKIE => 'secure_auth',
		LOGGED_IN_COOKIE   => 'logged_in',
	) as $name => $scheme ) {
		$_COOKIE[ $name ] = wp_generate_auth_cookie( $user, $until, $scheme, $token );
	}
	register_shutdown_function( array( $session, 'destroy' ), $token );
}

/**
 * Somebody who can open our page.
 *
 * @return int 0 when there is nobody.
 */
function an_administrator() {
	foreach ( is_multisite() ? get_super_admins() : array() as $name ) {
		$user = get_user_by( 'login', $name );
		if ( $user ) {
			return $user->ID;
		}
	}
	$list = is_multisite() ? array() : get_users(
		array(
			'role'   => 'administrator',
			'number' => 1,
			'fields' => 'ID',
		)
	);
	return $list ? (int) $list[0] : 0;
}

/**
 * Whether a name is that of the file that WordPress loads before the plugins.
 *
 * @param string $name Path.
 * @return bool
 */
function is_rescue( $name ) {
	return (bool) preg_match( '~(^|/)[ !]*' . preg_quote( RESCUE, '~' ) . '$~D', $name );
}

/**
 * Files of ours in the folder of the must-use plugins. They are there only from the exchange to its end.
 *
 * @return string[] Paths.
 */
function rescue_files() {
	$folder = wp_normalize_path( WPMU_PLUGIN_DIR );
	$files  = array();
	foreach ( array_filter( names_in( $folder ), __NAMESPACE__ . '\\is_rescue' ) as $name ) {
		$files[] = "$folder/$name";
	}
	return $files;
}

/**
 * A name that WordPress loads before all the others of that folder, those of the backup too.
 *
 * @return string Nothing when there is none.
 */
function rescue_name() {
	$others = preg_grep( '/\.php$/', array_merge( names_in( WPMU_PLUGIN_DIR ), names_in( waiting_room() . '/new/mu-plugins' ) ) );
	$others = array_filter(
		$others,
		function ( $name ) {
			return ! is_rescue( $name );
		}
	);
	sort( $others, SORT_STRING );
	foreach ( array( '', '!', ' ', '  ', '     ', str_repeat( ' ', 40 ) ) as $before ) {
		if ( ! $others || strcmp( $before . RESCUE, $others[0] ) < 0 ) {
			return $before . RESCUE;
		}
	}
	return '';
}

/**
 * Whether a restore of these groups can stop the site if it is left halfway.
 *
 * @param string[] $what Groups.
 * @return bool
 */
function needs_rescue( array $what ) {
	return (bool) array_diff( $what, array( 'uploads' ) );
}

/**
 * Writes the file that WordPress loads before the plugins. If the server stops us between plugins and
 * database, the site may not even start, and nobody could go on.
 *
 * @return bool Whether it is there, whole.
 */
function write_rescue() {
	$main   = var_export( wp_normalize_path( dirname( __DIR__ ) ) . '/openplug-backup.php', true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- It writes PHP.
	$text   = "<?php\n// Written by OPBackup during a restore, and deleted at its end. If the server stops it halfway, this goes on.\nif ( defined( 'ABSPATH' ) && is_file( $main ) ) {\n\trequire_once $main;\n\t\\OpenPlug\\Backup\\rescue();\n}\n";
	$folder = wp_normalize_path( WPMU_PLUGIN_DIR );
	$name   = rescue_name();
	$part   = "$folder/.openplug-part"; // Never half a file in its place: it would stop the site.
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- The answer says it.
	if ( '' === $name || ! wp_mkdir_p( $folder ) ) {
		return false;
	}
	if ( strlen( $text ) !== @file_put_contents( $part, $text ) || ! @chmod( $part, 0644 ) || ! @rename( $part, "$folder/$name" ) ) {
		@unlink( $part );
	}
	// phpcs:enable WordPress.PHP.NoSilencedErrors
	clearstatcache();
	return is_file( "$folder/$name" ) && file_get_contents( "$folder/$name" ) === $text;
}

/**
 * Whether that file can be written, by what the permissions say. rescue_problem() tries for real.
 *
 * @return bool
 */
function can_rescue() {
	$folder = wp_normalize_path( WPMU_PLUGIN_DIR );
	return wp_is_writable( is_dir( $folder ) ? $folder : dirname( $folder ) );
}

/**
 * What to say when that file can't be written.
 *
 * @return string
 */
function no_rescue() {
	/* translators: %s: path of a folder. */
	return sprintf( __( 'PHP is not allowed to write in %s. A restore puts a small file there while plugins and database change: if the server stops halfway, that file repairs the site. Change the permissions of the folder, or ask your hosting.', 'openplug-backup' ), wp_normalize_path( WPMU_PLUGIN_DIR ) );
}

/**
 * Deletes that file, its folder if there is nothing else in it, and the one of write_guard().
 */
function delete_rescue() {
	array_map( 'wp_delete_file', rescue_files() );
	foreach ( array( WPMU_PLUGIN_DIR, WP_CONTENT_DIR ) as $folder ) {
		is_file( "$folder/.openplug-part" ) && wp_delete_file( "$folder/.openplug-part" ); // One that was never finished.
	}
	rescue_files() || @rmdir( WPMU_PLUGIN_DIR ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- Not empty: it stays.
	if ( is_guard( WP_CONTENT_DIR . '/db-error.php' ) ) {
		wp_delete_file( WP_CONTENT_DIR . '/db-error.php' );
	}
}

/**
 * Writes the page that WordPress shows when it does not find its tables. Some servers can die halfway in
 * the exchange, between the two names of the options: then WordPress ends before rescue(), and only this
 * page can give the table of before its name back. The next visit does the rest. Elsewhere it does nothing.
 *
 * @param array $job Job.
 */
function write_guard( array $job ) {
	$file = WP_CONTENT_DIR . '/db-error.php';
	if ( present( $file ) && ! is_guard( $file ) ) {
		return; // Of the site. While we work, it is only there when it could not be moved.
	}
	$list = var_export( array_values( guard_queries( $job ) ), true ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- It writes PHP.
	$text = "<?php\n" . GUARD . "\nif ( defined( 'ABSPATH' ) && ! empty( \$GLOBALS['wpdb']->dbh ) ) {\n\tforeach ( $list as \$query ) {\n\t\ttry {\n\t\t\tmysqli_query( \$GLOBALS['wpdb']->dbh, \$query );\n\t\t} catch ( Throwable \$error ) {\n\t\t\tunset( \$error ); // Its name is taken, as it must be.\n\t\t}\n\t}\n}\n"
		. "if ( ! headers_sent() ) {\n\theader( 'Retry-After: 5' );\n\theader( 'Refresh: 5' );\n\thttp_response_code( 503 );\n}\necho 'This site is being restored. Open this page again in a moment.';\n";
	$part = WP_CONTENT_DIR . '/.openplug-part';
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- Where it can't be written, it goes on without: it is needed on few servers.
	if ( strlen( $text ) === @file_put_contents( $part, $text ) ) {
		@chmod( $part, 0644 );
		@rename( $part, $file );
	}
	present( $part ) && @unlink( $part );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
}

/**
 * Whether a file is the one of write_guard().
 *
 * @param string $file Path.
 * @return bool
 */
function is_guard( $file ) {
	return 'db-error.php' === basename( $file ) && is_file( $file ) && false !== strpos( (string) file_get_contents( $file, false, null, 0, 400 ), GUARD );
}

/**
 * Whether it is certain that no restore is left to finish. No job is not enough: its folder may be closed for
 * a moment, or on a disk that is not there yet, and its file may be damaged.
 *
 * @return bool
 */
function is_over() {
	return is_file( folder() . '/' . MARK ) && ! present( state_file( 'job' ) ) && ! holds_files() && ! is_file( one_note() );
}

/**
 * Goes on with a restore that the server stopped in the middle of the exchange, before the plugins
 * load: with some old and some new, they could stop the site. Who comes while another request works on
 * it is asked to wait, for the same reason. See write_rescue().
 */
function rescue() {
	$away = is_multisite() && ! is_main_site();
	$away && switch_to_blog( get_main_site_id() ); // Our options are there.
	$halt = check_one(); // One plugin alone, see one.php.
	$job  = job();
	$ours = function ( $job ) {
		return $job && ( in_array( $job['phase'], array( 'swap', 'check', 'last', 'around', 'undo', 'keep' ), true ) || is_going_back( $job ) || ( 'wait' === $job['phase'] && empty( $job['fresh'] ) ) );
	};
	if ( $ours( $job ) && empty( $job['stuck'] ) ) {
		forget_old_code(); // The restore may run elsewhere, as on the command line, and can't do it for the web server.
	}
	while ( $ours( $job ) ) {
		$was = $job['phase'];
		$now = step();
		$job = job();
		if ( ! empty( $now['busy'] ) ) {
			// While the site is being checked, who asks must see it. So when it waits, if this request did not bring it there.
			$halt = $halt || ( $job && ! in_array( $job['phase'], array( 'check', 'last', 'around', 'wait' ), true ) && empty( $now['stuck'] ) ) || ( ! empty( $now['waits'] ) && 'wait' !== $was );
			break;
		}
		$halt = true; // It has changed the files under this request, that may remember some of before.
	}
	if ( ! $job && is_over() ) {
		delete_rescue();
	} elseif ( ! $job && holds_files() ) {
		$halt = true; // What says how to go on can't be read now. With files of before and of the backup, the site must not start.
		$lost = ' ' . __( 'If this lasts for more than some minutes, who runs the site has to look at the folder of the backups: it may be closed to PHP, or on a disk that is not there.', 'openplug-backup' );
	}
	// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only compared. ajax_step() asks for the key.
	if ( $job && 'wait' === $job['phase'] && wp_doing_ajax() && isset( $_POST['action'] ) && 'openplug_backup_step' === $_POST['action'] ) {
		ajax_step(); // Here, because the restored plugins may not work, and who follows the restore must know what to do.
	}
	$away && restore_current_blog();
	if ( $halt && 'cli' !== PHP_SAPI ) {
		nocache_headers();
		header( 'Retry-After: 5' );
		if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
			header( 'Refresh: 5' ); // Of a form it would lose what was written.
		}
		wp_die( esc_html( __( 'This site is being restored. Open this page again in a moment.', 'openplug-backup' ) . ( isset( $lost ) ? $lost : '' ) ), '', array( 'response' => 503 ) );
	}
}

/**
 * Puts back what a restore had moved, from the last move to the first. It reads only what is in the
 * waiting room, and crosses out each move once undone, so it can stop anywhere and go on. What cannot
 * be put back does not stop the rest, and is tried again the next time.
 *
 * @param float $end When to stop.
 * @return string[]|null What could not be put back. Null when there is more to do.
 */
function undo( $end = INF ) {
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- Errors are handled right here.
	if ( is_file( moves_file() ) && ! @rename( moves_file(), undo_file() ) ) {
		return array( moves_file() );
	}
	if ( ! holds_files() ) {
		return array();
	}
	if ( ! delete_tree( waiting_room() . '/new', $end ) ) { // Not needed any more, and there may be no room to go back.
		return null;
	}
	$log = @fopen( undo_file(), 'r+' );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
	if ( ! $log ) {
		return array( undo_file() );
	}
	$left = array();
	$at   = fstat( $log )['size'];
	while ( $at > 0 ) {
		// Longer than any path. The last line lacks its end if the disk was full: that move was never made.
		$from  = max( 0, $at - 10000 );
		$block = (string) stream_get_contents( $log, $at - $from, $from );
		$start = strrpos( substr( $block, 0, -1 ), "\n" );
		$start = false === $start ? 0 : $start + 1;
		$at    = $from + $start;
		if ( "\n" !== substr( $block, -1 ) || ' ' === $block[ $start ] ) {
			continue;
		}
		$name = substr( $block, $start + 1, -1 );
		if ( undo_move( $block[ $start ], $name ) ) {
			fseek( $log, $at );
			fwrite( $log, ' ' ); // In place, that works also on a full disk. If not, the next time it finds nothing to do.
		} else {
			$left[] = $name;
		}
		if ( $at && microtime( true ) > $end ) {
			fclose( $log );
			return null;
		}
	}
	$left || ftruncate( $log, 0 ); // Empty, it stays with the room: it says that this restore went back.
	fclose( $log );
	return $left;
}

/**
 * Undoes one move.
 *
 * @param string $how  See note().
 * @param string $name Path from wp-content.
 * @return bool Whether all is as before.
 */
function undo_move( $how, $name ) {
	$room = waiting_room();
	$live = wp_normalize_path( WP_CONTENT_DIR ) . '/' . $name;
	$was  = '';
	if ( '-' === $how ) {
		$was = "$room/old/$name";
	} elseif ( '=' === $how ) {
		$was = "$room/kept/$name";
		if ( ! present( $was ) && ! present( $live ) ) {
			$was = "$room/part/$name";
		}
	} elseif ( '>' === $how && ! present( "$room/kept/$name" ) && ! present( "$room/part/$name" ) ) {
		return true; // The one of before is already back.
	}
	if ( $was && ! present( $was ) ) {
		return true; // It had not been moved yet, or it is already back.
	}
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- Errors are handled right here.
	if ( $was && same_file( $was, $live ) ) {
		@unlink( $was ); // The new one never took its place: this is only a second name.
		return true;
	}
	if ( present( $live ) && '=' !== $how ) {
		// Where it can't be moved, because it is on another disk or this one is full, it is deleted: the backup has it.
		@rename( $live, $room . '/gone/' . uniqid( '', true ) ) || delete_tree( $live );
		if ( present( $live ) ) {
			return false;
		}
	}
	return ! $was || ( wp_mkdir_p( dirname( $live ) ) && @rename( $was, $live ) );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
}

/**
 * Deletes what a restore put aside. The site is already the restored one, and has been checked.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 */
function clean_step( $job, $end ) {
	if ( is_file( moves_file() ) ) {
		remember_added( $job );
		wp_delete_file( moves_file() );
	}
	if ( in_array( 'database', $job['what'], true ) && empty( $job['tied'] ) ) {
		$job         = finish_tables( $job );
		$job['tied'] = true;
	}
	// What was written in the live folders while they were being exchanged, among what backups leave out.
	$next = isset( $job['at']['next'] ) ? $job['at']['next'] : 0;
	$old  = waiting_room() . '/old';
	$live = wp_normalize_path( WP_CONTENT_DIR );
	$skip = skip_of( $job );
	while ( isset( $job['units'][ $next ] ) && microtime( true ) < $end ) {
		$name = $job['units'][ $next ][0];
		foreach ( is_dir( "$old/$name" ) && is_dir( "$live/$name" ) ? only_in( "$old/$name", "$live/$name", $name, $skip, isset( $job['since'] ) ? $job['since'] : $job['started'] ) : array() as $path => $stays ) {
			$stays && carry( "$old/$path", "$live/$path" );
		}
		++$next;
	}
	$job['at'] = array( 'next' => $next );
	if ( isset( $job['units'][ $next ] ) ) {
		return $job;
	}
	// Once more: a request that was running during the exchange may have kept something of before.
	wp_cache_flush();
	if ( delete_tree( waiting_room(), $end ) && empty_cache( $live . '/cache', $end ) ) {
		if ( present( waiting_room() ) ) {
			/* translators: %s: path of a folder. */
			$job['note'] = trim( ( isset( $job['note'] ) ? $job['note'] : '' ) . ' ' . sprintf( __( 'What was there before the restore is in %s, and PHP is not allowed to delete it. Delete that folder yourself.', 'openplug-backup' ), waiting_room() ) );
		}
		forget_exchange();
		delete_rescue();
		$job['phase'] = 'done';
	}
	return $job;
}

/**
 * Deletes the ready-made pages of before the restore, or visitors would go on seeing them. PHP files
 * stay: there may be settings of a cache plugin.
 *
 * @param string $path Path.
 * @param float  $end  When to stop.
 * @return bool Whether it finished.
 */
function empty_cache( $path, $end ) {
	foreach ( is_link( $path ) ? array() : names_in( $path ) as $name ) {
		if ( microtime( true ) > $end ) {
			return false;
		}
		if ( is_dir( "$path/$name" ) ) {
			if ( ! empty_cache( "$path/$name", $end ) ) {
				return false;
			}
		} elseif ( ! preg_match( '/^\.|\.php$/', $name ) ) {
			@unlink( "$path/$name" ); // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Someone else may delete it at the same time.
		}
	}
	return true;
}

/**
 * Deletes a folder with everything inside. Of a link it deletes the link, not what it leads to.
 *
 * @param string $path Path.
 * @param float  $end  When to stop.
 * @return bool Whether it finished.
 */
function delete_tree( $path, $end = INF ) {
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- What can't be deleted must not stop the rest.
	if ( is_link( $path ) || is_file( $path ) ) {
		@unlink( $path );
		return true;
	}
	if ( is_dir( $path ) && ! ( is_writable( $path ) && is_readable( $path ) ) ) { // Some plugins close their folders.
		@chmod( $path, 0700 );
	}
	foreach ( names_in( $path ) as $name ) {
		if ( microtime( true ) > $end || ! delete_tree( "$path/$name", $end ) ) {
			return false;
		}
	}
	@rmdir( $path );
	// phpcs:enable WordPress.PHP.NoSilencedErrors
	return true;
}
