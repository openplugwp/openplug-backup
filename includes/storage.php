<?php
/**
 * Where backups are kept. Each one is a folder with a manifest, a database dump and some zip files.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// Says that a folder is ours. Other backups never copy it.
const MARK = '.openplug-backups';

/**
 * Random letters and digits. Not with wp_generate_password(): in rescue() WordPress does not have it yet, nor any of the
 * functions of pluggable.php.
 *
 * @param int $length How many, an even number.
 * @return string
 */
function random_word( $length ) {
	return bin2hex( random_bytes( (int) ( $length / 2 ) ) );
}

/**
 * Random text that makes our names impossible to guess.
 *
 * @return string
 */
function key() {
	$key = get_option( 'openplug_backup_key' );
	if ( ! $key ) {
		// Backups left by an earlier installation are found again.
		$found = glob( addcslashes( wp_normalize_path( WP_CONTENT_DIR ), '*?[' ) . '/openplug-backups-*', GLOB_ONLYDIR );
		$key   = $found ? substr( basename( $found[0] ), strlen( 'openplug-backups-' ) ) : random_word( 20 );
		update_option( 'openplug_backup_key', $key, false );
	}
	return $key;
}

/**
 * Folder of the backups.
 *
 * @return string
 */
function folder() {
	$custom = trim( (string) settings()->get( 'folder' ) );
	return '' !== $custom ? untrailingslashit( wp_normalize_path( $custom ) ) : wp_normalize_path( WP_CONTENT_DIR ) . '/openplug-backups-' . key();
}

/**
 * What tells this site from a copy of it on the same server. A copy has the same settings, so also the
 * same folder: without this, each would go on with the work of the other and delete its backups.
 *
 * @return string
 */
function site() {
	return substr( md5( DB_NAME . '|' . $GLOBALS['wpdb']->base_prefix ), 0, 8 );
}

/**
 * Path of one of our working files. In a folder chosen by hand only its name keeps it private.
 *
 * @param string $name Name.
 * @return string
 */
function state_file( $name ) {
	return folder() . "/$name-" . key() . '-' . site() . '.json';
}

/**
 * Creates the folder and closes it to visitors.
 *
 * @return bool Whether it can be written.
 */
function prepare_folder() {
	$folder = folder();
	$new    = ! is_dir( $folder );
	if ( ! wp_mkdir_p( $folder ) || ! wp_is_writable( $folder ) ) {
		return false;
	}
	// Closed to other accounts of the server too. One chosen by hand may be read by who copies it elsewhere.
	if ( $new || 0 === strpos( $folder, wp_normalize_path( WP_CONTENT_DIR ) . '/openplug-backups-' ) ) {
		@chmod( $folder, 0700 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- Not possible everywhere.
	}
	$guards = array(
		MARK         => '',
		'index.html' => '',
		'.htaccess'  => "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n",
		'web.config' => '<configuration><system.webServer><security><authorization><remove users="*" roles="" verbs="" /></authorization></security></system.webServer></configuration>',
	);
	foreach ( $guards as $name => $content ) {
		if ( ! is_file( "$folder/$name" ) ) {
			file_put_contents( "$folder/$name", $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions
		}
	}
	return true;
}

/**
 * Whether backups can go in a folder. We close it to visitors, so it can't be one with other things inside.
 *
 * @param string $folder Full path.
 * @return string What is wrong, or nothing.
 */
function folder_problem( $folder ) {
	// phpcs:disable WordPress.PHP.NoSilencedErrors -- The server may not allow PHP to look there.
	if ( ! path_is_absolute( $folder ) || preg_match( '~(^|/)\.\.?(/|$)~', $folder ) ) {
		return __( 'Write the full path of the folder, from the root of the server.', 'openplug-backup' );
	}
	if ( ! @is_dir( $folder ) ) {
		return @is_dir( dirname( $folder ) ) && wp_is_writable( dirname( $folder ) ) ? '' : __( 'This folder does not exist, and PHP is not allowed to create it.', 'openplug-backup' );
	}
	if ( ! wp_is_writable( $folder ) ) {
		return __( 'PHP is not allowed to write in this folder.', 'openplug-backup' );
	}
	$inside = array_diff( (array) @scandir( $folder ), array( '.', '..' ) );
	// phpcs:enable
	$ours   = is_file( "$folder/" . MARK );
	foreach ( $ours ? array() : (array) glob( addcslashes( $folder, '*?[' ) . '/*/manifest.json' ) as $file ) {
		$data = clean_manifest( read_json( $file ) );
		$ours = $ours || ( $data && basename( dirname( $file ) ) === $data['id'] );
	}
	if ( $inside && ! $ours ) {
		return __( 'This folder holds other files, and backups close their folder to visitors. Choose an empty one, or one that does not exist yet.', 'openplug-backup' );
	}
	return '';
}

/**
 * Reads a JSON file.
 *
 * @param string $file Path.
 * @return array|null
 */
function read_json( $file ) {
	$data = is_file( $file ) ? json_decode( (string) file_get_contents( $file ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions
	return is_array( $data ) ? $data : null;
}

/**
 * Writes a JSON file in one go.
 *
 * @param string $file Path.
 * @param array  $data Data.
 * @throws \Exception When it cannot be written whole.
 */
function write_json( $file, array $data ) {
	// phpcs:disable WordPress.WP.AlternativeFunctions
	$text = wp_json_encode( $data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE );
	$out  = fopen( $file . '.tmp', 'w' );
	$done = $out && strlen( $text ) === fwrite( $out, $text );
	$done && function_exists( 'fsync' ) && fsync( $out ); // On the disk before it takes its name: a power loss must not leave it empty.
	if ( ! $out || ! fclose( $out ) || ! $done || ! rename( $file . '.tmp', $file ) ) {
		throw new \Exception( esc_html__( 'The backup folder cannot be written. The disk may be full.', 'openplug-backup' ) );
	}
	// phpcs:enable
}

/**
 * What a backup says about itself, with nothing we don't expect: it may come from an uploaded file.
 *
 * @param array|null $data Content of manifest.json.
 * @return array|null
 */
function clean_manifest( $data ) {
	if ( ! is_array( $data ) || ! isset( $data['id'], $data['created'], $data['parts'] ) || ! is_string( $data['id'] ) || ! preg_match( '/^[a-z0-9-]{8,60}$/D', $data['id'] ) || ! is_array( $data['parts'] ) || ! $data['parts'] ) {
		return null;
	}
	$text  = function ( $name ) use ( $data ) {
		return isset( $data[ $name ] ) && is_string( $data[ $name ] ) ? sanitize_text_field( $data[ $name ] ) : '';
	};
	$parts = array();
	$sums  = array();
	foreach ( $data['parts'] as $name => $size ) {
		if ( ! preg_match( '/^(database\.sql\.gz|files-\d{4,6}\.zip)$/D', (string) $name ) || ! is_int( $size ) || $size < 0 ) {
			return null;
		}
		$parts[ $name ] = $size;
		if ( isset( $data['sums'][ $name ][0], $data['sums'][ $name ][1] ) && preg_match( '/^[0-9a-f]{64} [0-9a-f]{8}$/D', $data['sums'][ $name ][0] . ' ' . $data['sums'][ $name ][1] ) ) {
			$sums[ $name ] = array( $data['sums'][ $name ][0], $data['sums'][ $name ][1] );
		}
	}
	$origin = $text( 'origin' );
	return array(
		'id'       => $data['id'],
		'created'  => (int) $data['created'],
		'url'      => $text( 'url' ),
		'prefix'   => $text( 'prefix' ),
		'wp'       => $text( 'wp' ),
		'what'     => array_values( array_intersect( array( 'database', 'uploads', 'plugins', 'themes', 'others' ), isset( $data['what'] ) ? (array) $data['what'] : array() ) ),
		'parts'    => $parts,
		'size'     => (int) array_sum( $parts ),
		'sums'     => $sums,
		'sql'      => isset( $data['sql'] ) ? (int) $data['sql'] : 0,
		'utc'      => ! empty( $data['utc'] ),
		'charset'  => 'utf8mb4' === $text( 'charset' ) ? 'utf8mb4' : '',
		'site'     => $text( 'site' ),
		'origin'   => in_array( $origin, array( 'auto', 'restore', 'upload', 'cloud', 'site', 'moved', 'back' ), true ) ? $origin : 'manual',
		'kept'     => ! empty( $data['kept'] ),
		'left'     => array_slice( array_values( array_filter( isset( $data['left'] ) ? (array) $data['left'] : array(), 'is_string' ) ), 0, LEFT ), // As they are, to find them again.
		'left_all' => isset( $data['left_all'] ) ? (int) $data['left_all'] : 0,
		'skip'     => isset( $data['skip'] ) && is_array( $data['skip'] ) ? array_values( array_filter( $data['skip'], 'is_string' ) ) : null,
		'counts'   => array_map( 'intval', array_intersect_key( isset( $data['counts'] ) ? (array) $data['counts'] : array(), groups() ) ),
		'apart'    => array_slice( array_values( array_filter( isset( $data['apart'] ) ? (array) $data['apart'] : array(), 'is_string' ) ), 0, 200 ),
		'loose'    => array_slice( array_values( array_filter( isset( $data['loose'] ) ? (array) $data['loose'] : array(), 'is_string' ) ), 0, 200 ),
		'order'    => isset( $data['order'] ) ? (int) $data['order'] : 0,
		'network'  => ! empty( $data['network'] ),
		'root'     => $text( 'root' ),
		'core'     => $text( 'core' ),
		'versions' => clean_versions( isset( $data['versions'] ) ? $data['versions'] : null ),
		'prints'   => clean_prints( isset( $data['prints'] ) ? $data['prints'] : null, $parts ),
		'same'     => isset( $data['same'] ) ? max( 0, (int) $data['same'] ) : 0,
		'checked'  => isset( $data['checked'] ) ? (int) $data['checked'] : 0,
		'bad'      => isset( $data['bad'] ) ? array_values( array_intersect( array_keys( $parts ), array_filter( (array) $data['bad'], 'is_string' ) ) ) : array(),
		'taken'    => isset( $data['taken'] ) ? (int) $data['taken'] : 0,
		'tried'    => isset( $data['tried'] ) ? (int) $data['tried'] : 0,
	);
}

/**
 * Which plugins and themes a backup holds, with their versions.
 *
 * @param mixed $data As written in a manifest.
 * @return array[] plugins and themes: file or folder => name and version. Empty when the backup does not say.
 */
function clean_versions( $data ) {
	$clean = array();
	foreach ( array( 'plugins', 'themes' ) as $kind ) {
		foreach ( is_array( $data ) && isset( $data[ $kind ] ) && is_array( $data[ $kind ] ) ? array_slice( $data[ $kind ], 0, 1000 ) : array() as $item => $about ) {
			if ( is_safe( (string) $item ) && isset( $about[0], $about[1] ) && is_string( $about[0] ) && is_string( $about[1] ) ) {
				$clean[ $kind ][ $item ] = array( sanitize_text_field( $about[0] ), sanitize_text_field( $about[1] ) );
			}
		}
	}
	return $clean;
}

/**
 * What tells whether the files inside a ZIP have changed since. See print_of().
 *
 * @param mixed $data  As written in a manifest.
 * @param int[] $parts Files of the backup.
 * @return array[] Name of the ZIP => what is inside, and when it was made.
 */
function clean_prints( $data, array $parts ) {
	$clean = array();
	foreach ( is_array( $data ) ? array_intersect_key( $data, $parts ) : array() as $name => $about ) {
		if ( isset( $about[0], $about[1] ) && is_string( $about[0] ) && preg_match( '/^[0-9a-f]{64}$/D', $about[0] ) ) {
			$clean[ $name ] = array( $about[0], (int) $about[1] );
		}
	}
	return $clean;
}

/**
 * Writes something more in the manifest of a backup.
 *
 * @param string $id      Backup ID.
 * @param array  $changes New values.
 * @return bool Whether it is written.
 */
function update_manifest( $id, array $changes ) {
	$backup = backup( $id ); // Read again: another request may have written in it.
	if ( ! $backup ) {
		return false;
	}
	try {
		write_json( folder() . "/$id/manifest.json", $changes + $backup );
	} catch ( \Exception $error ) {
		return false; // The backup is as good as before.
	}
	return true;
}

/**
 * Finished backups, newest first.
 *
 * @return array[]
 */
function backups() {
	$list = array();
	foreach ( (array) glob( addcslashes( folder(), '*?[' ) . '/*/manifest.json' ) as $file ) {
		$data = clean_manifest( read_json( $file ) );
		if ( $data && basename( dirname( $file ) ) === $data['id'] ) {
			$list[] = $data;
		}
	}
	usort(
		$list,
		function ( $a, $b ) {
			return array( $b['created'], $b['order'], $b['id'] ) <=> array( $a['created'], $a['order'], $a['id'] ); // Two can have the same second.
		}
	);
	return $list;
}

/**
 * One finished backup.
 *
 * @param string $id Backup ID.
 * @return array|null
 */
function backup( $id ) {
	$data = preg_match( '/^[a-z0-9-]+$/D', $id ) ? clean_manifest( read_json( folder() . "/$id/manifest.json" ) ) : null;
	return $data && $data['id'] === $id ? $data : null;
}

/**
 * Files of a backup that are not there, or not whole.
 *
 * @param array $backup Backup.
 * @return string[]
 */
function missing_parts( array $backup ) {
	$missing = array();
	foreach ( $backup['parts'] as $part => $size ) {
		$file = folder() . "/{$backup['id']}/$part";
		if ( ! is_file( $file ) || filesize( $file ) !== $size || in_array( $part, $backup['bad'], true ) ) { // Bad: see read_again().
			$missing[] = $part;
		}
	}
	return $missing;
}

/**
 * Deletes a backup.
 *
 * @param string $id Backup ID.
 */
function delete_backup( $id ) {
	if ( ! preg_match( '/^[a-z0-9-]+$/D', $id ) || ! is_dir( folder() . '/' . $id ) ) {
		return;
	}
	// The manifest first: if we are stopped halfway, what is left is not taken for a backup.
	wp_delete_file( folder() . "/$id/manifest.json" );
	foreach ( (array) scandir( folder() . '/' . $id ) as $name ) {
		if ( '.' !== $name && '..' !== $name ) {
			wp_delete_file( folder() . "/$id/$name" );
		}
	}
	rmdir( folder() . '/' . $id ); // phpcs:ignore WordPress.WP.AlternativeFunctions
}

/**
 * The newest whole backup of this site with everything the settings ask for. One of the themes only, made
 * before a restore, does not make a site safe, nor does an uploaded one of another site.
 *
 * @param array[] $list Backups, newest first.
 * @return array|null
 */
function newest_whole( array $list ) {
	foreach ( $list as $backup ) {
		if ( is_mine( $backup ) && untrailingslashit( get_option( 'home' ) ) === untrailingslashit( $backup['url'] ) && ! array_diff( (array) settings()->get( 'what' ), $backup['what'] ) && ! missing_parts( $backup ) ) {
			return $backup;
		}
	}
	return null;
}

/**
 * Whether a backup was made by this site, and not by another one that uses the same folder.
 *
 * @param array $backup Backup.
 * @return bool
 */
function is_mine( array $backup ) {
	return '' !== $backup['site'] ? site() === $backup['site'] : untrailingslashit( get_option( 'home' ) ) === untrailingslashit( $backup['url'] );
}

/**
 * Deletes the oldest backups beyond the number to keep, but not those marked to stay. Those made
 * before a restore may hold only a part of the site: they are counted apart, and the last two stay.
 * One with something that no newer whole one has stays too: when the settings ask for less than before,
 * the last copy of the rest must not go away.
 *
 * @param string[] $needed Backups just made, or about to be used.
 */
function prune( array $needed ) {
	$before = before_restore();
	$needed = array_merge( $needed, $before ? array( $before['copy'] ) : array() ); // The way back of the last restore.
	$newer  = array();
	$counts = array(
		'restore' => 2,
		'other'   => max( 1, (int) settings()->get( 'keep' ) ),
	);
	foreach ( backups() as $backup ) {
		if ( ! is_mine( $backup ) ) {
			continue;
		}
		$only = true;
		foreach ( $newer as $what ) {
			$only = $only && array_diff( $backup['what'], $what );
		}
		if ( ! missing_parts( $backup ) ) {
			$newer[] = $backup['what'];
		}
		if ( $backup['kept'] ) {
			continue;
		}
		$type = in_array( $backup['origin'], array( 'restore', 'back' ), true ) ? 'restore' : 'other';
		if ( --$counts[ $type ] < 0 && ! $only && ! in_array( $backup['id'], $needed, true ) ) {
			delete_backup( $backup['id'] );
		}
	}
}

/**
 * Deletes what interrupted jobs left: folders without a manifest and uploads nobody finished.
 */
function tidy() {
	$folder = addcslashes( folder(), '*?[' );
	foreach ( (array) glob( $folder . '/*-*', GLOB_ONLYDIR ) as $path ) {
		// Only names that we give, and nothing recent.
		if ( preg_match( '/^\d{4}-\d\d-\d\d-\d{6}-[a-z0-9]{6,12}$/D', basename( $path ) ) && ! is_file( "$path/manifest.json" ) && filemtime( $path ) < time() - DAY_IN_SECONDS ) {
			delete_backup( basename( $path ) );
		}
	}
	$upload = upload_file();
	if ( is_file( $upload ) && filemtime( $upload ) < time() - DAY_IN_SECONDS ) {
		wp_delete_file( $upload );
	}
	tidy_updates();
	foreach ( (array) glob( addcslashes( ABSPATH, '*?[' ) . 'openplug-rescue*.php' ) as $path ) { // One that nobody opened again.
		filectime( $path ) < time() - DAY_IN_SECONDS && is_our_rescue( $path ) && wp_delete_file( $path );
	}
	is_file( one_note() ) && mend_left();
	is_file( one_note() ) || delete_tree( one_room() );
	if ( is_dir( waiting_room() ) ) {
		empty_room();
	}
	try {
		drop_tables( 'new' ); // Nobody is restoring: these are a copy that a lost connection left.
	} catch ( \Exception $error ) {
		unset( $error ); // The next time.
	}
}

/**
 * Room that some backups take on the disk. A file that two of them share is counted once.
 *
 * @param array[] $list Backups.
 * @return int
 */
function space_used( array $list ) {
	$seen = array();
	foreach ( $list as $backup ) {
		foreach ( $backup['parts'] as $part => $size ) {
			$path  = folder() . "/{$backup['id']}/$part";
			$inode = isset( $backup['prints'][ $part ] ) && is_file( $path ) ? fileinode( $path ) : 0;

			$seen[ $inode ? "$inode" : $path ] = $size;
		}
	}
	return array_sum( $seen );
}

/**
 * Whether a file beside WordPress is our rescue file. See rescue-page.php.
 *
 * @param string $path Path.
 * @return bool
 */
function is_our_rescue( $path ) {
	return false !== strpos( (string) file_get_contents( $path, false, null, 0, 200 ), 'OPBackup: repairs a site that does not open' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of the site.
}

/**
 * Free space where backups go.
 *
 * @return float|false Bytes, or false when the server does not say.
 */
function free_space() {
	return free_space_in( is_dir( folder() ) ? folder() : WP_CONTENT_DIR );
}

/**
 * Free space where a folder is.
 *
 * @param string $folder Path.
 * @return float|false Bytes, or false when the server does not say.
 */
function free_space_in( $folder ) {
	return function_exists( 'disk_free_space' ) ? @disk_free_space( $folder ) : false; // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Often not allowed.
}
