<?php
/**
 * Keeps a copy of a plugin or theme right before it is updated, and puts it back if something is wrong with
 * the new version. Only that plugin: the rest of the site does not move.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_filter( 'upgrader_pre_install', __NAMESPACE__ . '\\before_update', 5, 2 );
add_filter( 'upgrader_source_selection', __NAMESPACE__ . '\\before_replace', 90, 4 );
add_filter( 'plugin_row_meta', __NAMESPACE__ . '\\add_way_back', 10, 2 );
add_filter( 'update_plugin_complete_actions', __NAMESPACE__ . '\\offer_way_back', 10, 2 );
add_filter( 'update_theme_complete_actions', __NAMESPACE__ . '\\offer_way_back', 10, 2 );

// For how long the version of before is kept.
const UPDATE_DAYS = 30;

/**
 * Name of a plugin or theme in our list.
 *
 * @param string $kind plugin or theme.
 * @param string $item File of the plugin, or folder of the theme.
 * @return string
 */
function update_id( $kind, $item ) {
	return substr( md5( "$kind:$item" ), 0, 12 );
}

/**
 * Copies that are kept, newest first.
 *
 * @return array[] By ID: kind, item, name, from, time, zip.
 */
function kept_updates() {
	$list = array_filter(
		(array) read_json( state_file( 'updates' ) ),
		function ( $entry ) {
			return is_array( $entry ) && isset( $entry['kind'], $entry['item'], $entry['name'], $entry['from'], $entry['time'], $entry['zip'] );
		}
	);
	uasort(
		$list,
		function ( $a, $b ) {
			return $b['time'] <=> $a['time'];
		}
	);
	return $list;
}

/**
 * Updates that somebody could want to go back from: those whose version is another one now, or that were brought back
 * from a backup.
 *
 * @return array[] As in kept_updates(), with the version of now in "to".
 */
function recent_updates() {
	$list = array();
	foreach ( kept_updates() as $id => $entry ) {
		$now = about_item( $entry['kind'], $entry['item'] );
		if ( $now && ( $now['version'] !== $entry['from'] || ! empty( $entry['one'] ) ) && $entry['time'] > time() - UPDATE_DAYS * DAY_IN_SECONDS ) {
			$list[ $id ] = array( 'to' => $now['version'] ) + $entry;
		}
	}
	return $list;
}

/**
 * Name, version and folder of a plugin or theme.
 *
 * @param string $kind plugin or theme.
 * @param string $item File of the plugin, or folder of the theme.
 * @return array{name:string,version:string,path:string}|null Null when it is not there.
 */
function about_item( $kind, $item ) {
	if ( ! is_string( $item ) || '' === $item || validate_file( $item ) ) {
		return null;
	}
	if ( 'theme' === $kind ) {
		$theme = wp_get_theme( $item );
		return ! $theme->exists() ? null : array(
			'name'    => wp_strip_all_tags( $theme->get( 'Name' ) ),
			'version' => (string) $theme->get( 'Version' ),
			'path'    => wp_normalize_path( $theme->get_stylesheet_directory() ),
		);
	}
	$file = WP_PLUGIN_DIR . '/' . $item;
	if ( ! is_file( $file ) ) {
		return null;
	}
	$data = get_file_data(
		$file,
		array(
			'name'    => 'Plugin Name',
			'version' => 'Version',
		)
	);
	return array(
		'name'    => '' === $data['name'] ? $item : wp_strip_all_tags( $data['name'] ),
		'version' => $data['version'],
		'path'    => wp_normalize_path( dirname( $file ) ),
	);
}

/**
 * WordPress is about to update something.
 *
 * @param mixed $response What the others said. An error stops the update.
 * @param array $about    What is being updated.
 * @return mixed
 */
function before_update( $response, $about ) {
	if ( ! is_wp_error( $response ) && empty( $about['openplug_backup'] ) ) {
		foreach ( array( 'plugin', 'theme' ) as $kind ) {
			empty( $about[ $kind ] ) || keep_version( $kind, $about[ $kind ] );
		}
	}
	return $response;
}

/**
 * Somebody uploads the ZIP of a plugin or theme that is already there.
 *
 * @param mixed  $source   Folder with the new version.
 * @param string $remote   Folder above.
 * @param object $upgrader Who does it.
 * @param array  $about    What is being installed.
 * @return mixed
 */
function before_replace( $source, $remote, $upgrader, $about = array() ) {
	if ( is_string( $source ) && empty( $about['openplug_backup'] ) && isset( $about['type'], $about['action'] ) && 'install' === $about['action'] ) {
		$name = basename( $source );
		if ( 'theme' === $about['type'] ) {
			keep_version( 'theme', $name );
		} elseif ( 'plugin' === $about['type'] && is_dir( WP_PLUGIN_DIR . '/' . $name ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
			$file = \key( get_plugins( '/' . $name ) ); // Of PHP: ours has the same name.
			$file && keep_version( 'plugin', "$name/$file" );
		}
	}
	return $source;
}

/**
 * Copies a plugin or theme as it is now. Whatever goes wrong, the update goes on: an update that closes a hole
 * is worth more than the way back.
 *
 * @param string $kind plugin or theme.
 * @param string $item File of the plugin, or folder of the theme.
 */
function keep_version( $kind, $item ) {
	$entry = settings()->get( 'updates' ) ? copy_version( $kind, $item ) : null;
	$entry && list_version( $entry );
}

/**
 * Makes that copy, without a place in the list yet: see list_version().
 *
 * @param string $kind plugin or theme.
 * @param string $item File of the plugin, or folder of the theme.
 * @return array|null As in kept_updates(). Null when it can't be done.
 */
function copy_version( $kind, $item ) {
	if ( ! is_main_site() || ! class_exists( 'ZipArchive' ) ) {
		return null;
	}
	$about = about_item( $kind, $item );
	// A plugin made of one file alone has no folder of its own. Ours is needed to go back.
	if ( ! $about || ( 'plugin' === $kind && ( '.' === dirname( $item ) || plugin_basename( dirname( __DIR__ ) . '/openplug-backup.php' ) === $item ) ) || is_link( $about['path'] ) || ! prepare_folder() ) {
		return null;
	}
	$zip = 'update-' . update_id( $kind, $item ) . '-' . random_word( 12 ) . '.zip';
	try {
		pack_folder( $about['path'], folder() . '/' . $zip );
	} catch ( \Throwable $error ) {
		wp_delete_file( folder() . '/' . $zip );
		return null;
	}
	return array(
		'kind' => $kind,
		'item' => $item,
		'name' => $about['name'],
		'from' => $about['version'],
		'time' => time(),
		'zip'  => $zip,
	);
}

/**
 * Gives a copy its place in the list, instead of the one of before of the same plugin or theme.
 *
 * @param array $entry See copy_version(). With "one", it can be gone back to also when the version has the same number.
 * @return bool Whether it is there.
 */
function list_version( array $entry ) {
	$id   = update_id( $entry['kind'], $entry['item'] );
	$list = kept_updates();
	$was  = isset( $list[ $id ] ) ? $list[ $id ]['zip'] : '';
	try {
		write_json( state_file( 'updates' ), array( $id => $entry ) + $list );
	} catch ( \Exception $error ) {
		wp_delete_file( folder() . '/' . $entry['zip'] );
		return false;
	}
	$was && $was !== $entry['zip'] && wp_delete_file( folder() . '/' . basename( $was ) );
	tidy_updates();
	return true;
}

/**
 * Puts a folder in a ZIP, as those from which WordPress installs.
 *
 * @param string $path Folder.
 * @param string $file ZIP to write.
 * @throws \Exception When it can't be done.
 */
function pack_folder( $path, $file ) {
	$zip  = new \ZipArchive();
	$base = strlen( dirname( $path ) ) + 1;
	$size = 0;
	if ( true !== $zip->open( $file, \ZipArchive::CREATE | \ZipArchive::OVERWRITE ) ) {
		throw new \Exception( 'It cannot be written.' );
	}
	$files = new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $path, \FilesystemIterator::SKIP_DOTS ) );
	foreach ( $files as $one ) {
		$full = wp_normalize_path( $one->getPathname() );
		if ( $one->isLink() || ! $one->isFile() || is_of_developers( substr( $full, $base - 1 ) ) ) {
			continue;
		}
		$name  = substr( $full, $base );
		$size += $one->getSize();
		$zip->addFile( $full, $name );
		$zip->setCompressionName( $name, is_compressed( $name ) ? \ZipArchive::CM_STORE : \ZipArchive::CM_DEFLATE, 1 ); // Quick: somebody is waiting for the update.
		'\\' === DIRECTORY_SEPARATOR || $zip->setExternalAttributesName( $name, \ZipArchive::OPSYS_UNIX, ( 0100000 | ( $one->getPerms() & 0777 ) ) << 16 );
	}
	$free = free_space();
	if ( ( $free && $free < 2 * $size + 50 * MB_IN_BYTES ) || ! $size ) {
		$zip->unchangeAll();
		throw new \Exception( 'There is no room for it.' );
	}
	if ( ! @$zip->close() ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- The error is handled here.
		throw new \Exception( 'It cannot be written.' );
	}
}

/**
 * Whether a path is among the notes of who writes the code. They can be larger than all the rest, and the site does
 * not use them. Never node_modules: some plugins load files from there.
 *
 * @param string $path Path, with a slash before.
 * @return bool
 */
function is_of_developers( $path ) {
	return (bool) preg_match( '~/(\.git|\.svn)(/|$)~', $path );
}

/**
 * Deletes the copies that are too old to be of use.
 */
function tidy_updates() {
	$list = kept_updates();
	$stay = array();
	foreach ( $list as $id => $entry ) {
		if ( $entry['time'] > time() - UPDATE_DAYS * DAY_IN_SECONDS && about_item( $entry['kind'], $entry['item'] ) ) {
			$stay[ $id ] = $entry;
		} else {
			wp_delete_file( folder() . '/' . basename( $entry['zip'] ) );
		}
	}
	if ( count( $stay ) < count( $list ) ) {
		try {
			write_json( state_file( 'updates' ), $stay );
		} catch ( \Exception $error ) {
			unset( $error ); // The next time.
		}
	}
}

/**
 * Goes back from an update. The automatic updates of that plugin stop, or it would come again this night.
 *
 * @param string $id See update_id().
 * @return string|\WP_Error What was done.
 */
function undo_update( $id ) {
	$list = kept_updates();
	if ( ! isset( $list[ $id ] ) ) {
		return new \WP_Error( 'gone', __( 'The version of before is not kept any more.', 'openplug-backup' ) );
	}
	$entry = $list[ $id ];
	$about = about_item( $entry['kind'], $entry['item'] );
	$copy  = $about ? copy_version( $entry['kind'], $entry['item'] ) : null; // Somebody may have changed it, or added files.
	// From the rescue file the site does not open: there the way back is worth more than the copy.
	if ( $about && ! $copy && ! is_link( $about['path'] ) && ! isset( $GLOBALS['openplug_rescue_only'] ) ) {
		return new \WP_Error( 'copy', __( 'The version of now could not be copied first, so nothing was changed. The disk may be full.', 'openplug-backup' ) );
	}
	$done = put_version(
		$entry['kind'],
		$entry['item'],
		$entry['from'],
		function ( $to, $path ) use ( $entry ) {
			$zip   = new \ZipArchive();
			$names = array();
			if ( true !== $zip->open( folder() . '/' . basename( $entry['zip'] ) ) ) {
				throw new \Exception( esc_html__( 'The copy of that version is not there any more.', 'openplug-backup' ) );
			}
			for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions
				$name = (string) $zip->getNameIndex( $i );
				if ( is_safe( rtrim( $name, '/' ) ) ) {
					$names[ $i ] = $name;
				}
			}
			$about = about_item( $entry['kind'], $entry['item'] );
			take_out( $zip, $names, $to . '/' . dirname( $path ), $about ? dirname( $about['path'] ) : WP_PLUGIN_DIR );
		},
		__NAMESPACE__ . '\\is_of_developers'
	);
	if ( is_wp_error( $done ) ) {
		$copy && wp_delete_file( folder() . '/' . $copy['zip'] );
		return $done;
	}
	$kept = $copy && list_version( array( 'one' => true ) + $copy );
	/* translators: 1: name of a plugin or theme, 2: version. */
	$text  = sprintf( __( '%1$s is back at version %2$s. Open your site and see whether it works now.', 'openplug-backup' ), $entry['name'], $entry['from'] );
	$text .= ' ' . ( $kept ? __( 'The version that was there is kept for 30 days, or until its next update: you can go back to it from this page.', 'openplug-backup' ) : __( 'The version that was there could not be kept: the disk may be full.', 'openplug-backup' ) );
	return hold_updates( $entry['kind'], $entry['item'] ) ? $text . ' ' . __( 'Its automatic updates are off now: turn them on again when a version without the problem is out.', 'openplug-backup' ) : $text;
}

/**
 * Turns off the automatic updates of one plugin or theme.
 *
 * @param string $kind plugin or theme.
 * @param string $item File of the plugin, or folder of the theme.
 * @return bool Whether they were on.
 */
function hold_updates( $kind, $item ) {
	$list = (array) get_site_option( "auto_update_{$kind}s", array() );
	if ( ! in_array( $item, $list, true ) ) {
		return false;
	}
	update_site_option( "auto_update_{$kind}s", array_values( array_diff( $list, array( $item ) ) ) );
	return true;
}

/**
 * Whether who is looking can go back from updates.
 *
 * @return bool
 */
function can_undo() {
	return is_main_site() && current_user_can( capability() ) && current_user_can( 'update_plugins' ) && current_user_can( 'update_themes' );
}

/**
 * Adds the way back beside the plugin, in the list of the plugins.
 *
 * @param string[] $links Links.
 * @param string   $file  File of the plugin.
 * @return string[]
 */
function add_way_back( $links, $file ) {
	static $list = null;
	if ( null === $list ) {
		$list = can_undo() ? recent_updates() : array();
	}
	$id = update_id( 'plugin', $file );
	if ( isset( $list[ $id ] ) ) {
		$links[] = way_back( $list[ $id ] );
	}
	return $links;
}

/**
 * Adds the way back to what WordPress offers after an update.
 *
 * @param string[] $links Links.
 * @param string   $item  What was updated.
 * @return string[]
 */
function offer_way_back( $links, $item ) {
	$kind = doing_filter( 'update_theme_complete_actions' ) ? 'theme' : 'plugin';
	$list = can_undo() ? recent_updates() : array();
	$id   = update_id( $kind, $item );
	if ( isset( $list[ $id ] ) ) {
		$links['openplug_backup'] = way_back( $list[ $id ] );
	}
	return $links;
}

/**
 * Link to the way back.
 *
 * @param array $entry See recent_updates().
 * @return string
 */
function way_back( array $entry ) {
	/* translators: %s: version. */
	return '<a href="' . esc_url( page_url() . '#openplug-updates' ) . '">' . esc_html( sprintf( __( 'Something wrong? Go back to %s', 'openplug-backup' ), $entry['from'] ) ) . '</a>';
}
