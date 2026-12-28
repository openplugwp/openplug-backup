<?php
/**
 * Changes the version of one plugin or theme, and nothing else.
 *
 * The other version is prepared whole in a folder of its own, then the two change places: two changes of name. Before
 * the first, a note says what is about to move. As long as it is there, the version of before is kept, and whoever
 * comes next puts it back if the server stopped us: see check_one(). The note goes only when the site has been seen
 * to work.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, PluginCheck.CodeAnalysis.WriteFile, WordPress.PHP.NoSilencedErrors -- It changes the names of folders in wp-content, and the answers say how it went.

/**
 * Where the two versions wait. In wp-content, so that moving them is only a change of name.
 *
 * @return string
 */
function one_room() {
	return wp_normalize_path( WP_CONTENT_DIR ) . '/openplug-one-' . key();
}

/**
 * Note of what is changing place.
 *
 * @return string
 */
function one_note() {
	return one_room() . '/note.json';
}

/**
 * Puts a version of a plugin or theme in the place of the one there is. If something goes wrong, or with that version
 * the site gives an error that it did not give before, the present one comes back.
 *
 * @param string   $kind plugin or theme.
 * @param string   $item File of the plugin, or folder of the theme.
 * @param string   $from The version that comes.
 * @param callable $fill Puts its files in a folder: gets the folder, and the path they must have inside.
 * @param callable $skip What that version could not hold, see skip_of().
 * @return true|\WP_Error
 */
function put_version( $kind, $item, $from, $fill, $skip ) {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$slug  = 'plugin' === $kind ? dirname( $item ) : $item;
	$about = about_item( $kind, $item );
	$root  = wp_normalize_path( 'plugin' === $kind ? WP_PLUGIN_DIR : ( $about ? dirname( $about['path'] ) : get_theme_root() ) );
	$live  = "$root/$slug";
	$path  = "{$kind}s/$slug";
	$main  = 'plugin' === $kind ? basename( $item ) : 'style.css';
	if ( '.' === $slug || is_link( $live ) ) {
		// What is behind a link may be of other sites too.
		return new \WP_Error( 'link', __( 'This one is not a folder of its own: it is a link to another place on the server, or a file alone. It cannot be changed from here, and nothing was touched.', 'openplug-backup' ) );
	}
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new \WP_Error( 'zip', __( 'Your hosting lacks the PHP zip extension. Ask them to turn it on.', 'openplug-backup' ) );
	}
	$lock = turn( true ); // Until the end: no backup may read half of it, and who finds the note knows that somebody is working.
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	if ( job() ) {
		return busy();
	}
	is_file( one_note() ) && mend_left();
	if ( is_file( one_note() ) ) {
		$note = read_json( one_note() );
		/* translators: %s: folder. */
		return new \WP_Error( 'half', isset( $note['name'] ) ? half_text( $note ) : sprintf( __( 'An earlier change did not finish. Look in the folder %s: it may hold the only copy of a plugin. When all is in its place, delete it.', 'openplug-backup' ), one_room() ) );
	}
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
	}
	ignore_user_abort( true );
	$room = one_room();
	$new  = "$room/new/$path";
	$old  = "$room/old/$path";
	$mask = umask( 0022 ); // The web server must be able to read them, whoever runs this.
	try {
		delete_tree( $room );
		$there = present( $live );
		if ( present( $room ) || ! wp_mkdir_p( "$room/new" ) || ! wp_mkdir_p( dirname( $old ) ) || ! wp_is_writable( $root ) || ( $there && ! wp_is_writable( $live ) ) ) {
			throw new \Exception( esc_html__( 'PHP is not allowed to change this folder. Put that version back with the file manager of your hosting. Nothing was changed.', 'openplug-backup' ) );
		}
		file_put_contents( "$room/.htaccess", "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" );
		file_put_contents( "$room/index.html", '' );
		$fill( "$room/new", $path );
		if ( ! is_file( "$new/$main" ) ) {
			throw new \Exception( esc_html__( 'It is not in this backup: it may have been left out in the settings. Nothing was changed.', 'openplug-backup' ) );
		}
		$stay = array();
		if ( $there ) {
			// The files of a version arrive together. What is newer was put there by somebody. With the same version, all of it.
			$since = $about && $about['version'] === $from ? 0 : (int) @filemtime( "$live/$main" ) + MINUTE_IN_SECONDS;
			$stay  = only_here( $live, $new, $path, $skip, $since );
			keep_modes( $live, $new );
		}
		$before = site_answers();
		$note   = array(
			'kind'  => $kind,
			'name'  => $about ? $about['name'] : $slug,
			'root'  => $root,
			'slug'  => $slug,
			'there' => $there,
			'stay'  => array_map( 'rawurlencode', $stay ), // Any name goes in a JSON file this way.
			'at'    => 'swap',
		);
		write_json( one_note(), $note );
	} catch ( \Throwable $error ) {
		delete_tree( $room );
		return new \WP_Error( 'one', wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
	} finally {
		umask( $mask );
	}

	// Visitors must not meet half a plugin: they find our file, that also puts it right if the server stops us.
	$guard = write_rescue();
	if ( ! $guard && ! isset( $GLOBALS['openplug_rescue_only'] ) && ! is_down( $before ) ) {
		// Nobody would put the version of before back, if the server stopped us. A site that does not open has less to lose.
		@unlink( one_note() );
		delete_tree( $room );
		return new \WP_Error( 'rescue', no_rescue() . ' ' . __( 'Nothing was changed.', 'openplug-backup' ) );
	}
	$pause = ABSPATH . '.maintenance';
	$pause = $guard || present( $pause ) ? '' : $pause;
	$pause && @file_put_contents( $pause, '<?php $upgrading = ' . ( time() - 9 * MINUTE_IN_SECONDS ) . ';' ); // WordPress ignores it after one minute.
	$moved = ( ! $there || @rename( $live, $old ) ) && @rename( $new, $live );
	$whole = $moved && ( ! $there || move_some( $stay, $old, $live ) );
	$pause && @unlink( $pause );
	$works = false;
	if ( $whole ) {
		try {
			write_json( one_note(), array( 'at' => 'look' ) + $note ); // From here the site is open: it has to be seen.
			forget_item( $kind );
			$works = ! is_worse( $before );
		} catch ( \Exception $error ) {
			$whole = false;
		}
	}
	if ( ! $works ) {
		$back = mend_one();
		if ( ! $back ) {
			return new \WP_Error( 'half', half_text( $note ) );
		}
		if ( ! $moved ) {
			return new \WP_Error( 'files', __( 'This server does not let PHP move that folder. Put that version back with the file manager of your hosting. Nothing was changed.', 'openplug-backup' ) );
		}
		return new \WP_Error( 'broken', $whole ? __( 'With that version the site gives an error, so it was taken away again. Everything is as it was before.', 'openplug-backup' ) : __( 'Some files of yours in that folder could not be kept, so that version was taken away again. Everything is as it was before.', 'openplug-backup' ) );
	}
	@unlink( one_note() ); // This is the end of it. The rest is only tidying up.
	delete_tree( $room );
	delete_rescue();
	tell_changed( $kind, $item );
	return true;
}

/**
 * Tells the others that a plugin or theme has changed, as WordPress does after an update: caches empty themselves.
 *
 * @param string $kind plugin or theme.
 * @param string $item File of the plugin, or folder of the theme.
 */
function tell_changed( $kind, $item ) {
	try {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/misc.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		$about = array(
			'openplug_backup' => true,
			$kind             => $item,
			$kind . 's'       => array( $item ),
			'type'            => $kind,
			'action'          => 'update',
		);
		do_action( 'upgrader_process_complete', new \WP_Upgrader( new \Automatic_Upgrader_Skin() ), $about ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of WordPress.
	} catch ( \Throwable $error ) {
		unset( $error ); // Of another plugin. The version is in its place all the same.
	}
}

/**
 * Makes WordPress and PHP forget the version that they remember.
 *
 * @param string $kind plugin or theme.
 */
function forget_item( $kind ) {
	if ( 'theme' === $kind ) {
		wp_clean_themes_cache();
	} elseif ( function_exists( 'wp_clean_plugins_cache' ) ) { // Not yet, before the plugins load.
		wp_clean_plugins_cache();
	} else {
		wp_cache_delete( 'plugins', 'plugins' );
	}
	forget_old_code();
}

/**
 * Puts back the version of before, as the note says. It can stop anywhere, and be asked again. Only who has the turn
 * to work can ask.
 *
 * @return bool Whether all is as it was. If not, the note stays.
 */
function mend_one() {
	clearstatcache();
	$note = read_json( one_note() );
	if ( ! isset( $note['kind'], $note['root'], $note['slug'], $note['there'], $note['stay'] ) ) {
		return true;
	}
	$room  = one_room();
	$live  = "{$note['root']}/{$note['slug']}";
	$new   = "$room/new/{$note['kind']}s/{$note['slug']}";
	$old   = "$room/old/{$note['kind']}s/{$note['slug']}";
	$away  = function () use ( $room, $live ) {
		present( $live ) && ! @rename( $live, "$room/" . uniqid( 'gone-', true ) ) && delete_tree( $live );
		return ! present( $live );
	};
	$whole = true;
	if ( present( $old ) ) {
		// First what had gone in the new one goes back where it was: nothing that is only there may be deleted.
		$whole = ( ! present( $live ) || move_some( array_map( 'rawurldecode', $note['stay'] ), $live, $old ) ) && $away() && @rename( $old, $live );
	} elseif ( ! $note['there'] && ! present( $new ) ) {
		$whole = $away();
	}
	forget_item( $note['kind'] );
	if ( $whole ) {
		@unlink( one_note() );
		delete_tree( $room );
		delete_rescue();
	}
	return $whole;
}

/**
 * Puts right what the server left halfway, and keeps a word for who runs the site.
 */
function mend_left() {
	$note = read_json( one_note() );
	if ( ! isset( $note['name'] ) || ( ! empty( $note['stuck'] ) && $note['stuck'] > time() - 5 * MINUTE_IN_SECONDS ) ) {
		return;
	}
	if ( mend_one() ) {
		/* translators: %s: name of a plugin or theme. */
		$text = sprintf( __( 'The server stopped while another version of %s was being put in its place. The one that was there before is back.', 'openplug-backup' ), $note['name'] );
	} else {
		$text = half_text( $note );
		try {
			write_json( one_note(), array( 'stuck' => time() ) + $note );
		} catch ( \Exception $error ) {
			unset( $error ); // It is tried again at once, that's all.
		}
	}
	remember( 'one', 'manual', false, $text );
}

/**
 * What to say when the version of before could not go back in its place.
 *
 * @param array $note See put_version().
 * @return string
 */
function half_text( array $note ) {
	/* translators: 1: name of a plugin or theme, 2: folder. */
	return sprintf( __( 'Another version of %1$s was being put in its place, and the one of before could not go back by itself. It is whole in the folder %2$s: put it back with the file manager of your hosting.', 'openplug-backup' ), $note['name'], one_room() . "/old/{$note['kind']}s/{$note['slug']}" );
}

/**
 * Looks whether a plugin or theme was left halfway, and puts it right when nobody is working on it any more.
 *
 * @return bool Whether who asks has to wait: right now it is changing place.
 */
function check_one() {
	if ( ! is_file( one_note() ) ) {
		return false;
	}
	$lock = turn();
	if ( is_resource( $lock ) ) {
		mend_left();
		return false;
	}
	$note = read_json( one_note() );
	// Who changes the files may be the command line, that can't empty the memory of the web server. This request can.
	if ( isset( $note['at'], $_GET['openplug-check'] ) && 'look' === $note['at'] && function_exists( 'opcache_reset' ) ) { // phpcs:ignore WordPress.Security.NonceVerification -- Only for the seconds of the check, see is_worse().
		@opcache_reset(); // Not allowed on some servers.
	}
	return null === $lock && isset( $note['at'] ) && 'look' !== $note['at'] && empty( $note['stuck'] );
}

/**
 * Says, once, what mend_left() has to say.
 */
function print_one_news() {
	$last = last();
	if ( ! empty( $last['one']['message'] ) && current_user_can( capability() ) ) {
		echo '<div class="notice notice-warning"><p>' . esc_html( $last['one']['message'] ) . '</p></div>';
		if ( ! is_file( one_note() ) ) {
			unset( $last['one'] );
			update_option( 'openplug_backup_last', $last, false );
		}
	}
}

/**
 * What only the present version has and must stay: what the other one could not hold (links, files that PHP can't
 * read, what was left out on purpose), and what was put there later.
 *
 * @param string   $live  Folder of the present version.
 * @param string   $new   Folder of the other one.
 * @param string   $name  Path from wp-content.
 * @param callable $skip  What was left out, see skip_of().
 * @param int      $since Files written after this time were put there by somebody.
 * @return string[] Paths inside the folder, a folder before what is in it.
 */
function only_here( $live, $new, $name, $skip, $since ) {
	$list = array();
	foreach ( is_dir( $live ) ? only_in( $live, $new, $name, $skip ) : array() as $path => $stays ) {
		$one = substr( $path, strlen( $name ) + 1 );
		if ( $stays || (int) @filemtime( "$live/$one" ) > $since ) {
			$list[] = $one;
		}
	}
	return $list;
}

/**
 * Gives the folders of a version the permissions that they have now. For the files see set_mode().
 *
 * @param string $live Folder of the present version.
 * @param string $new  Folder of the other one.
 */
function keep_modes( $live, $new ) {
	if ( is_link( $live ) || ! is_dir( $live ) || ! is_dir( $new ) ) {
		return;
	}
	foreach ( names_in( $new ) as $name ) {
		keep_modes( "$live/$name", "$new/$name" );
	}
	@chmod( $new, ( fileperms( $live ) & 0777 ) | 0700 );
}

/**
 * Takes some files out of a ZIP, with their permissions.
 *
 * @param \ZipArchive $zip   ZIP, open.
 * @param string[]    $names Names inside it, by their number.
 * @param string      $to    Folder.
 * @param string      $live  Folder where the same files are now.
 * @throws \Exception When they can't be written.
 */
function take_out( $zip, array $names, $to, $live ) {
	$size = 0;
	foreach ( $names as $i => $name ) {
		$about = $zip->statIndex( $i );
		$size += $about ? $about['size'] : 0;
	}
	$free = free_space_in( WP_CONTENT_DIR );
	if ( ( $free && $free < $size + 20 * MB_IN_BYTES ) || ! wp_mkdir_p( $to ) || ! $zip->extractTo( $to, array_values( $names ) ) ) {
		throw new \Exception( esc_html__( 'The files could not be written. The disk may be full. Nothing was changed.', 'openplug-backup' ) );
	}
	foreach ( $names as $i => $name ) {
		set_mode( "$to/$name", "$live/$name", mode_in( $zip, $i ) );
	}
}

/**
 * Moves some files from a folder to another one. One that is in neither has gone by itself, as those that a plugin
 * writes only while it works: there is nothing to keep.
 *
 * @param string[] $list See only_here().
 * @param string   $from Folder.
 * @param string   $to   Folder.
 * @return bool Whether all are there.
 */
function move_some( array $list, $from, $to ) {
	$whole = true;
	clearstatcache();
	foreach ( $list as $path ) {
		if ( ! present( "$from/$path" ) || present( "$to/$path" ) ) {
			continue; // Gone, or it went with its folder.
		}
		if ( ( wp_mkdir_p( dirname( "$to/$path" ) ) && @rename( "$from/$path", "$to/$path" ) ) || carry( "$from/$path", "$to/$path" ) ) {
			continue;
		}
		clearstatcache();
		$whole = $whole && ! present( "$from/$path" ); // Gone right now.
	}
	return $whole;
}

/**
 * What the site answers to a visitor and to a program: two doors that open all the plugins and the theme.
 *
 * @return int[] Statuses, 0 for no answer, 1 for a page that stops halfway.
 */
function site_answers() {
	$list = array();
	foreach ( array( home_url( '/' ), admin_url( 'admin-ajax.php' ), wp_login_url() ) as $i => $url ) {
		$reply  = wp_remote_get(
			add_query_arg( 'openplug-check', time(), $url ),
			array(
				'timeout'   => 10,
				'headers'   => array(
					'Cache-Control' => 'no-cache',
					'Cookie'        => 'wordpress_logged_in_openplug=1',
				),
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of WordPress.
			)
		);
		$status = (int) wp_remote_retrieve_response_code( $reply );
		$list[] = 1 !== $i && is_cut( $reply ) ? 1 : $status;
		if ( ! $status ) {
			break; // A site that can't ask itself: no use in waiting again.
		}
	}
	return $list;
}

/**
 * Whether a page stops halfway: an error can cut it after it has said that all is well.
 *
 * @param array|\WP_Error $reply Answer.
 * @return bool
 */
function is_cut( $reply ) {
	$type = (string) wp_remote_retrieve_header( $reply, 'content-type' );
	return 200 === (int) wp_remote_retrieve_response_code( $reply ) && ( '' === $type || false !== stripos( $type, 'html' ) ) && false === stripos( wp_remote_retrieve_body( $reply ), '</html' );
}

/**
 * Whether the site does not open already. Not what its first page says: one that is "coming soon" gives an error on
 * purpose. The other two doors do not.
 *
 * @param int[] $answers See site_answers().
 * @return bool
 */
function is_down( array $answers ) {
	foreach ( array_slice( $answers, 1 ) as $status ) {
		if ( $status >= 500 && 503 !== $status ) {
			return true;
		}
	}
	return false;
}

/**
 * Whether an answer is an error, or no answer.
 *
 * @param int $status See site_answers().
 * @return bool
 */
function is_bad( $status ) {
	return $status >= 500 || $status < 2;
}

/**
 * Whether the site gives an error that it did not give before, or does not answer any more.
 *
 * @param int[] $before See site_answers().
 * @return bool
 */
function is_worse( array $before ) {
	if ( ! array_filter( $before ) ) {
		return false; // Nothing to compare with.
	}
	// The web server may go on for some seconds with the files that it remembers. So the first answer does not count, good
	// or bad: that question only makes it forget them, see check_one(). A bad answer is asked again, a good one is enough.
	site_answers();
	for ( $time = 0; $time < 2; $time++ ) {
		sleep( 3 );
		$worse = false;
		foreach ( site_answers() as $i => $status ) {
			$worse = $worse || ( is_bad( $status ) && isset( $before[ $i ] ) && $before[ $i ] > 1 && $before[ $i ] < 500 );
		}
		if ( ! $worse ) {
			return false;
		}
	}
	return true;
}
