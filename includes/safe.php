<?php
/**
 * What makes a restore safe besides the exchange itself, which is in restore.php:
 *
 * - its notes are kept twice, and one copy is enough to go on or to go back;
 * - while the database is restored the site is closed to visitors, so no order is lost in the meantime;
 * - more pages of the restored site are asked for, and if some do not open a person decides;
 * - for a week one button goes back to how the site was before;
 * - a backup can be tried: everything a restore does, except changing the site.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_action( 'init', __NAMESPACE__ . '\\close_to_visitors', PHP_INT_MIN );
add_action( 'admin_notices', __NAMESPACE__ . '\\say_closed' );
add_action( 'admin_init', __NAMESPACE__ . '\\tell_late' );
add_action( 'rest_api_init', __NAMESPACE__ . '\\tell_late' );
add_filter( 'pre_get_ready_cron_jobs', __NAMESPACE__ . '\\only_our_tasks', PHP_INT_MAX );
add_filter( 'automatic_updater_disabled', __NAMESPACE__ . '\\no_updates_now' );
// The queue of WooCommerce and of others, that does not go through WP-Cron alone.
add_filter( 'action_scheduler_allow_async_request_runner', __NAMESPACE__ . '\\no_queue_now', PHP_INT_MAX );
add_filter( 'action_scheduler_queue_runner_concurrent_batches', __NAMESPACE__ . '\\no_batch_now', PHP_INT_MAX );
add_filter( 'action_scheduler_maximum_execution_time_likely_to_be_exceeded', __NAMESPACE__ . '\\end_batch_now', PHP_INT_MAX );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	add_action( 'action_scheduler_before_execute', __NAMESPACE__ . '\\leave_queue', PHP_INT_MIN );
	foreach ( array( 'cron event run', 'action-scheduler run', 'action-scheduler action run' ) as $command ) {
		\WP_CLI::add_hook( "before_invoke:$command", __NAMESPACE__ . '\\only_ours_in_cli' );
	}
}

// Phases of a restore in which what visitors write would be lost.
const CLOSED_PHASES = array( 'verify', 'import', 'extract', 'place', 'prepare', 'ask', 'swap', 'check', 'last', 'around', 'keep' );

// How long the way back to before a restore is offered.
const BEFORE = 7 * DAY_IN_SECONDS;

/**
 * Where a restore keeps the second copy of its notes: beside the files that wait, on another folder and
 * perhaps on another disk than the first one.
 *
 * @return string
 */
function second_notes() {
	return waiting_room() . '/job.json';
}

/**
 * Makes the waiting room, closed to visitors.
 *
 * @return bool
 */
function open_room() {
	$room = waiting_room();
	if ( ! wp_mkdir_p( $room ) ) {
		return false;
	}
	if ( ! is_file( "$room/.htaccess" ) ) {
		file_put_contents( "$room/.htaccess", "Require all denied\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Beside files that are moved by hand.
		file_put_contents( "$room/index.html", '' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- The same.
	}
	return true;
}

/**
 * Writes the job. A restore writes the second copy first: it can only be newer than the other one, never older,
 * and what it says was written before it was done.
 *
 * @param array $job Job.
 * @throws \Exception When it can't be written.
 */
function write_job( array $job ) {
	if ( 'restore' === $job['type'] && is_dir( waiting_room() ) ) {
		write_json( second_notes(), $job );
	}
	write_json( state_file( 'job' ), $job );
}

/**
 * The notes of a restore, when the first copy is damaged or gone. It is written again from the second.
 *
 * @return array|null
 */
function saved_job() {
	$job = read_json( second_notes() );
	if ( ! isset( $job['type'], $job['phase'], $job['token'], $job['what'] ) || 'restore' !== $job['type'] ) {
		return null;
	}
	if ( is_dir( folder() ) ) {
		try {
			write_json( state_file( 'job' ), $job );
		} catch ( \Exception $error ) {
			unset( $error ); // It works from this copy.
		}
	}
	return $job;
}

/**
 * Whether the folder of the backups has been missing for some minutes while a restore was under way. It may be on
 * a disk that is not there any more: from the waiting room alone the site can be put back.
 *
 * @return bool
 */
function works_without_folder() {
	clearstatcache();
	return ! is_dir( folder() ) && is_file( second_notes() ) && filemtime( second_notes() ) < time() - 5 * MINUTE_IN_SECONDS;
}

/**
 * Whether how a restore ended has already been written. Its notes can come back later, with their disk.
 *
 * @param array $job Job.
 * @return bool
 */
function has_ended( array $job ) {
	$last = last();
	return 'restore' === $job['type'] && empty( $job['try'] ) && ! holds_files() && ! empty( $last['restore']['key'] ) && hash_equals( $last['restore']['key'], md5( $job['token'] ) );
}

/**
 * Empty file that says that the site is closed. Looking for it costs a visit nothing.
 *
 * @return string
 */
function closed_mark() {
	return WP_CONTENT_DIR . '/.openplug-closed';
}

/**
 * Whether a job keeps the site closed to visitors now.
 *
 * @param array|null $job Job.
 * @return bool
 */
function is_closed( $job ) {
	$then = $job && ! empty( $job['then'] ) ? $job['then'] : $job;
	if ( empty( $then['close'] ) || ! empty( $job['stuck'] ) ) {
		return false;
	}
	clearstatcache();
	if ( (int) @filemtime( state_file( 'job' ) ) < time() - HOUR_IN_SECONDS ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors -- Not there is as old.
		return false; // Nobody goes on with it. A site closed for ever would be worse.
	}
	return 'backup' === $job['type'] || ( 'restore' === $job['type'] && in_array( $job['phase'], CLOSED_PHASES, true ) && ( 'keep' === $job['phase'] || ! is_going_back( $job ) ) );
}

/**
 * What our own questions carry to get in while the site is closed.
 *
 * @param array $job Job.
 * @return string
 */
function look_key( array $job ) {
	return hash_hmac( 'sha256', 'look', $job['token'] );
}

/**
 * Asks visitors to wait while the database is restored: what they wrote now, such as an order, would be neither in
 * the site of before nor in the restored one. Who runs the site gets in, and the page to log in stays.
 */
function close_to_visitors() {
	if ( ! is_file( closed_mark() ) || 'cli' === PHP_SAPI || wp_doing_cron() || isset( $GLOBALS['openplug_rescue_only'] ) || 'wp-login.php' === $GLOBALS['pagenow'] ) {
		return;
	}
	$away = is_multisite() && ! is_main_site();
	$away && switch_to_blog( get_main_site_id() ); // Our options are there.
	$job   = job();
	$stays = is_closed( $job );
	$job || wp_delete_file( closed_mark() ); // Left by somebody who deleted the folder of the backups by hand.
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only compared.
	$asks = isset( $_REQUEST['action'] ) && is_string( $_REQUEST['action'] ) ? $_REQUEST['action'] : '';
	$path = isset( $_SERVER['REQUEST_URI'] ) && is_string( $_SERVER['REQUEST_URI'] ) ? rawurldecode( $_SERVER['REQUEST_URI'] ) : '';
	$key  = isset( $_SERVER['HTTP_X_OPENPLUG_LOOK'] ) && is_string( $_SERVER['HTTP_X_OPENPLUG_LOOK'] ) ? $_SERVER['HTTP_X_OPENPLUG_LOOK'] : '';
	// phpcs:enable
	$ai   = (bool) preg_match( '~/(openplug/v1/actions|wp-abilities/v1)(/|\?|&|$)~', $path ); // An AI that follows the restore. WordPress asks who it is only later.
	// With the page of an administrator open, other plugins send themselves work with the same cookies: it would be lost.
	$who  = ( ! wp_doing_ajax() || 0 === strpos( $asks, 'openplug' ) ) && current_user_can( capability() );
	$ours = $stays && ( $ai || $who || ( wp_doing_ajax() && in_array( $asks, array( 'openplug_backup_step', 'openplug_backup_check' ), true ) ) || hash_equals( look_key( $job ), $key ) );
	if ( $stays && ! $ours && (int) filemtime( state_file( 'job' ) ) < time() - 20 ) {
		step(); // Nobody is working on it: who waits makes it go on.
	}
	$away && restore_current_blog();
	if ( ! $stays || $ours ) {
		return;
	}
	nocache_headers();
	header( 'Retry-After: 60' );
	if ( ! isset( $_SERVER['REQUEST_METHOD'] ) || 'POST' !== $_SERVER['REQUEST_METHOD'] ) {
		header( 'Refresh: 15' );
	}
	wp_die( esc_html__( 'This site is closed for some minutes, while it is put back in order. This page opens by itself as soon as it is ready.', 'openplug-backup' ), esc_html__( 'Back in a moment', 'openplug-backup' ), array( 'response' => 503 ) );
}

/**
 * Whether the site is closed right now, asked from any site of a network.
 *
 * @return bool
 */
function waits_now() {
	if ( ! is_file( closed_mark() ) ) {
		return false;
	}
	$away = is_multisite() && ! is_main_site();
	$away && switch_to_blog( get_main_site_id() );
	$waits = is_closed( job() );
	$away && restore_current_blog();
	return $waits;
}

/**
 * Keeps the queue of WooCommerce from starting itself while the site is closed: a payment would be taken, and the
 * database that knows of it would go away.
 *
 * @param bool $may Whether it may start.
 * @return bool
 */
function no_queue_now( $may ) {
	return $may && ! waits_now();
}

/**
 * The same, for who starts it in another way: no room for one more.
 *
 * @param int $many How many can work together.
 * @return int
 */
function no_batch_now( $many ) {
	return waits_now() ? 0 : $many;
}

/**
 * One that was already at work when the site closed stops after the action it is doing.
 *
 * @param bool $ends Whether it has to stop.
 * @return bool
 */
function end_batch_now( $ends ) {
	return $ends || waits_now();
}

/**
 * The same on the command line, where nothing is asked between two actions: this one has not begun, and stays to be done.
 */
function leave_queue() {
	if ( waits_now() ) {
		\WP_CLI::log( 'A backup is being restored: the other tasks wait until it finishes.' );
		exit( 0 ); // Not halt(): who runs the action could take it for a failure of the action.
	}
}

/**
 * While the site is closed, the scheduled tasks of the others wait: what they write would be lost with the database
 * that goes away, and they would not run again. Ours goes on with the restore.
 *
 * @param array[]|null $ready What another plugin has already chosen.
 * @return array[]|null
 */
function only_our_tasks( $ready ) {
	if ( ! waits_now() ) {
		return $ready;
	}
	$mine = array();
	foreach ( (array) _get_cron_array() as $time => $tasks ) {
		if ( $time <= time() && is_array( $tasks ) && isset( $tasks['openplug_backup_step'] ) ) {
			$mine[ $time ] = array( 'openplug_backup_step' => $tasks['openplug_backup_step'] );
		}
	}
	return $mine;
}

/**
 * The same, where the server starts the tasks from the command line.
 */
function only_ours_in_cli() {
	if ( waits_now() ) {
		is_main_site() && cron_step();
		\WP_CLI::log( 'A backup is being restored: the other tasks wait until it finishes.' );
		\WP_CLI::halt( 0 );
	}
}

/**
 * Tells who works in the dashboard not to, while the database is restored.
 */
function say_closed() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( ! is_file( closed_mark() ) || ! is_main_site() || ( isset( $_GET['page'] ) && 'openplug-backup' === $_GET['page'] ) || ! is_closed( job() ) ) {
		return;
	}
	echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'A backup is being restored.', 'openplug-backup' ) . '</strong> ' . esc_html__( 'What you change now is lost. Wait until it finishes: visitors find the site closed in the meantime.', 'openplug-backup' ) . ( current_user_can( capability() ) ? ' <a href="' . esc_url( settings()->url( 'backups' ) ) . '">' . esc_html__( 'See how far it is', 'openplug-backup' ) . '</a>' : '' ) . '</p></div>';
}

/**
 * Keeps WordPress from updating plugins by itself while they are being restored.
 *
 * @param bool $off Whether updates are already off.
 * @return bool
 */
function no_updates_now( $off ) {
	$job = $off || ! is_main_site() ? null : job();
	return $off || ( $job && ( 'restore' === $job['type'] || ! empty( $job['then'] ) ) );
}

/**
 * Tries, on one of the new tables, that the database lets us change names: it is all the exchange does. Better to
 * know it now than after the first plugin has moved.
 *
 * @param string $table One of the new tables.
 * @throws \Exception When it does not.
 */
function try_rename( $table ) {
	try {
		rename_tables( array( "`$table` TO `{$table}_try`" ) );
		rename_tables( array( "`{$table}_try` TO `$table`" ) );
	} catch ( \Exception $error ) {
		drop_tables( 'new' );
		/* translators: %s: error. */
		throw new \Exception( esc_html( sprintf( __( 'The user of the database is not allowed to change the name of a table, and a restore needs it. Ask your hosting to give it all the permissions on this database. Nothing was changed. The database says: %s', 'openplug-backup' ), wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) ) ) );
	}
}

/**
 * Some pages of the restored site, one or two of each kind: what is broken is often only in the shop, or only in
 * the articles.
 *
 * @return string[] Addresses.
 */
function pages_to_see() {
	global $wpdb;
	$found = array();
	foreach ( array( 'woocommerce_shop_page_id', 'woocommerce_cart_page_id', 'woocommerce_checkout_page_id', 'woocommerce_myaccount_page_id', 'page_for_posts' ) as $option ) {
		$id = (int) get_option( $option );
		if ( $id > 0 && 'publish' === $wpdb->get_var( $wpdb->prepare( "SELECT post_status FROM $wpdb->posts WHERE ID = %d AND post_type = 'page'", $id ) ) ) {
			$found[ $id ] = 'page';
		}
	}
	// Without its shop, a product has no page.
	$shop = preg_grep( '~^woocommerce/~', array_merge( (array) get_option( 'active_plugins' ), array_keys( (array) get_site_option( 'active_sitewide_plugins', array() ) ) ) );
	foreach ( $shop ? array( 'page', 'post', 'product' ) : array( 'page', 'post' ) as $type ) {
		foreach ( (array) $wpdb->get_col( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_type = %s AND post_status = 'publish' AND post_password = '' ORDER BY post_modified_gmt DESC LIMIT 2", $type ) ) as $id ) {
			$found[ (int) $id ] = $type;
		}
	}
	$list = array();
	foreach ( $found as $id => $type ) {
		$list[] = home_url( 'page' === $type ? "/?page_id=$id" : ( 'post' === $type ? "/?p=$id" : "/?post_type=$type&p=$id" ) );
	}
	return array_slice( $list, 0, 9 );
}

/**
 * Asks the restored site for some more pages, one at a time, before anything of before is deleted. If one gives an
 * error the site is not put back by itself, because it may have given it before too: a person looks and says.
 *
 * @param array $job Job.
 * @return array
 */
function around_step( $job ) {
	if ( ! isset( $job['around'] ) ) {
		wp_cache_flush();
		$job['around'] = array_fill_keys( pages_to_see(), null );
	}
	foreach ( $job['around'] as $url => $status ) {
		if ( null !== $status && -1 !== $status ) {
			continue;
		}
		$job['around'][ $url ] = 0; // Written before, as in ask_next(): a page that stops the server is not asked again.
		write_job( $job );
		$reply = wp_remote_get(
			add_query_arg( 'openplug-check', time(), $url ),
			array(
				'timeout'   => -1 === $status ? 30 : 10,
				'headers'   => array(
					'Cache-Control'   => 'no-cache',
					'Cookie'          => 'wordpress_logged_in_openplug=1',
					'X-OpenPlug-Look' => look_key( $job ),
				),
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of WordPress.
			)
		);
		// The site has just answered other questions. One page that does not is slow the first time, or broken.
		$now                   = is_cut( $reply ) ? 1 : (int) wp_remote_retrieve_response_code( $reply );
		$job['around'][ $url ] = 0 === $now && -1 !== $status ? -1 : $now;
		return $job;
	}
	$broken = broken_pages( $job );
	if ( $broken ) {
		tie_stay( $job );
		$job['phase']  = 'wait';
		$job['asks']   = true;
		$job['opened'] = time();
		/* translators: %s: number of pages. */
		$job['note'] = sprintf( _n( 'The site was restored and opens, but %s page of those that were tried gives an error.', 'The site was restored and opens, but %s pages of those that were tried give an error.', count( $broken ), 'openplug-backup' ), number_format_i18n( count( $broken ) ) );
	} else {
		$job['phase'] = 'clean';
	}
	write_job( $job ); // After "clean" there is no way back. If it can't be written, everything goes back.
	return $job;
}

/**
 * Pages of the restored site that gave an error, or are not there: they are published, so they should be. Not those
 * that answer as the whole site did before, as where a password is asked for everything.
 *
 * @param array $job Job.
 * @return string[] Addresses.
 */
function broken_pages( array $job ) {
	$before = isset( $job['asked']['page'] ) ? $job['asked']['page'] : 0;
	return array_keys(
		array_filter(
			isset( $job['around'] ) ? $job['around'] : array(),
			function ( $status ) use ( $before ) {
				return null !== $status && ( $status < 2 || ( $status >= 500 && 503 !== $status ) || ( in_array( $status, array( 401, 403, 404, 410 ), true ) && $status !== $before ) );
			}
		)
	);
}

/**
 * How a page answered, in few words.
 *
 * @param int $status See around_step().
 * @return string
 */
function page_says( $status ) {
	return $status > 1 ? (string) $status : ( 1 === $status ? __( 'it stops halfway', 'openplug-backup' ) : __( 'no answer', 'openplug-backup' ) );
}

/**
 * Whether people may have written on the restored site, that waits with its doors open: what goes back is a database
 * where somebody may have left an order.
 *
 * @param array $job Job.
 * @return bool
 */
function is_lived_in( array $job ) {
	return 'restore' === $job['type'] && 'wait' === $job['phase'] && in_array( 'database', $job['what'], true ) && empty( $job['uncopied'] );
}

/**
 * What to say before going back from a restore that waits.
 *
 * @param array $job Job.
 * @return string
 */
function going_back_text( array $job ) {
	$text = __( 'Put the site back as it was before the restore?', 'openplug-backup' );
	if ( ! in_array( 'database', $job['what'], true ) ) {
		return $text;
	}
	$text .= ' ' . added_text( added_since( isset( $job['opened'] ) ? $job['opened'] : $job['started'] ) );
	return trim( $text ) . ' ' . ( empty( $job['uncopied'] )
		? __( 'First the database of now is copied: whatever was written since the restore stays in a backup, but not on the site.', 'openplug-backup' )
		: __( 'What was written since the restore could not be copied: it is lost.', 'openplug-backup' ) );
}

/**
 * Before the site of before comes back, copies the database of the restored one: it has been open, and an order that
 * somebody left must not disappear. It becomes a backup as the others, that stays until somebody deletes it.
 *
 * If it can't be done, who asked is told, and can ask again. Not who asked with a file: they may see no page.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array See step().
 */
function keep_written( array $job, $end ) {
	$why = isset( $job['why'] ) ? $job['why'] : __( 'You asked to go back, with the file undo.txt.', 'openplug-backup' );
	try {
		if ( 'keep' !== $job['phase'] || empty( $job['side'] ) ) {
			$job['phase'] = 'keep';
			$job['close'] = true;
			$job['side']  = array( 'kept' => true ) + backup_job( wp_date( 'Y-m-d-His' ) . '-' . random_word( 12 ), array( 'database' ), 'back', array() );
			write_job( $job );
			touch( closed_mark() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Nobody writes any more. See also rescue().
		}
		wp_mkdir_p( folder() . '/' . $job['side']['id'] );
		do {
			$side          = $job['side'];
			$side['tries'] = 1 + ( isset( $side['tries'] ) ? $side['tries'] : 0 );
			if ( $side['tries'] > 5 ) {
				throw new \Exception( esc_html__( 'the server stopped the work five times.', 'openplug-backup' ) );
			}
			$job['side'] = $side;
			write_job( $job );
			$side          = 'finish' === $side['phase'] ? finish_step( $side ) : dump_step( $side, $end );
			$side['tries'] = 0;
			$job['side']   = $side;
		} while ( 'done' !== $side['phase'] && microtime( true ) < $end );
		if ( 'done' !== $side['phase'] ) {
			write_job( $job );
			return report( $job, false );
		}
	} catch ( \Throwable $error ) {
		if ( ! empty( $job['side']['id'] ) && ! backup( $job['side']['id'] ) ) {
			delete_backup( $job['side']['id'] );
		}
		unset( $job['side'] );
		$job['phase']    = 'wait';
		$job['uncopied'] = true;
		/* translators: %s: error. */
		$text = sprintf( __( 'What was written since the restore could not be copied: %s', 'openplug-backup' ), wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
		if ( is_file( undo_file() ) ) {
			return finish_failed( $job, "$why $text", $end );
		}
		$job['asks'] = true;
		$job['note'] = $text . ' ' . __( 'The restored site is still in its place. If you ask again to go back, it is done without that copy.', 'openplug-backup' );
		is_file( closed_mark() ) && wp_delete_file( closed_mark() );
		try {
			write_job( $job );
		} catch ( \Exception $again ) {
			unset( $again ); // The disk is full. The next step finds "keep", and tries again.
		}
		return array(
			'busy'  => true,
			'waits' => true,
		) + report( $job, false );
	}
	$job['between'] = $side['id'];
	unset( $job['side'] );
	return finish_failed( $job, $why, $end );
}

/**
 * Answers to a restore that waits for a person.
 *
 * @param bool $keep Whether the restored site stays. If not, all goes back as it was before.
 * @return string|\WP_Error What was done.
 */
function answer_restore( $keep ) {
	$job = job();
	if ( ! $job || 'wait' !== $job['phase'] ) {
		return new \WP_Error( 'openplug_not_waiting', __( 'No restore waits for an answer now. Nothing was changed.', 'openplug-backup' ), array( 'status' => 409 ) );
	}
	if ( ! $keep ) {
		$said = stop( microtime( true ) + 10 );
		$job  = null === $said ? job() : null;
		if ( $job && 'wait' === $job['phase'] ) {
			return new \WP_Error( 'openplug_not_copied', isset( $job['note'] ) ? $job['note'] : '', array( 'status' => 500 ) ); // See keep_written().
		}
		return null === $said ? __( 'The site is being put back as it was before the restore.', 'openplug-backup' ) : $said;
	}
	$lock = turn( true );
	$job  = job();
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	if ( $job && 'wait' === $job['phase'] && ! is_going_back( $job ) ) {
		$job['phase'] = 'clean';
		try {
			write_job( $job );
		} catch ( \Exception $error ) {
			return new \WP_Error( 'openplug_disk', wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ), array( 'status' => 500 ) );
		}
	}
	return __( 'The restored site stays.', 'openplug-backup' );
}

/**
 * Keeps, for a week, how to go back to the site of before a restore. In a file: the restored database would not know.
 *
 * @param array $job The restore, finished.
 */
function remember_before( array $job ) {
	$copy   = empty( $job['copy'] ) ? null : backup( $job['copy'] );
	$backup = backup( $job['id'] );
	if ( ! $copy || missing_parts( $copy ) ) {
		foreach ( array( 'before', 'added' ) as $name ) {
			is_file( state_file( $name ) ) && wp_delete_file( state_file( $name ) ); // That of an earlier one would go back too far.
		}
		return;
	}
	try {
		write_json(
			state_file( 'before' ),
			array(
				'copy' => $copy['id'],
				'day'  => $backup ? $backup['created'] : 0,
				'what' => $job['what'],
				'time' => time(),
			)
		);
	} catch ( \Exception $error ) {
		unset( $error ); // The backup made before is in the list all the same.
	}
}

/**
 * Writes what a restore has brought where there was nothing. Who goes back to before it must not find it any more: a
 * plugin of the backup that the site did not have would go on working.
 *
 * @param array $job The restore, about to delete the list of what it moved.
 */
function remember_added( array $job ) {
	$list  = empty( $job['copy'] ) ? false : fopen( moves_file(), 'r' ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- A list of ours.
	$names = array();
	$line  = $list ? fgets( $list ) : false;
	while ( false !== $line ) {
		if ( '+' === $line[0] ) {
			$names[] = rawurlencode( substr( rtrim( $line, "\n" ), 1 ) );
		}
		$line = fgets( $list );
	}
	try {
		write_json(
			state_file( 'added' ),
			array(
				'copy'  => $job['copy'],
				'names' => $names,
			)
		);
	} catch ( \Exception $error ) {
		is_file( state_file( 'added' ) ) && wp_delete_file( state_file( 'added' ) );
	}
}

/**
 * What the last restore had brought, when it is the one that goes back.
 *
 * @param string $copy ID of the backup made before it.
 * @return string[] Paths from wp-content.
 */
function added_by( $copy ) {
	$added = '' === $copy ? null : read_json( state_file( 'added' ) );
	return isset( $added['copy'], $added['names'] ) && $added['copy'] === $copy ? array_map( 'rawurldecode', array_filter( (array) $added['names'], 'is_string' ) ) : array();
}

/**
 * How to go back to before the last restore.
 *
 * @return array|null copy (the backup made before it), day (of the backup that was restored), what, time.
 */
function before_restore() {
	$before = read_json( state_file( 'before' ) );
	if ( ! isset( $before['copy'], $before['day'], $before['what'], $before['time'] ) || $before['time'] < time() - BEFORE ) {
		return null;
	}
	$copy = backup( $before['copy'] );
	return $copy && ! missing_parts( $copy ) ? $before : null;
}

/**
 * Goes back to the site of before the last restore, or of before another one when its copy is given.
 *
 * @param string $copy ID of the backup made before that restore.
 * @return true|\WP_Error
 */
function return_restore( $copy = '' ) {
	$before = before_restore();
	$copy   = $copy ? $copy : ( $before ? $before['copy'] : '' );
	$backup = $copy ? backup( $copy ) : null;
	if ( ! $backup ) {
		return new \WP_Error( 'openplug_not_found', __( 'The backup made before that restore is not there any more. Nothing was changed.', 'openplug-backup' ), array( 'status' => 404 ) );
	}
	return start_restore( $backup['id'], $backup['what'], true );
}

/**
 * Writes a finished restore in the history. In the restored database: that of before knew other changes, which are
 * not on the site any more. When it can't be done now, as in rescue(), where WordPress does not know people yet, it
 * stays to be told: see tell_late().
 *
 * @param array $job Job.
 */
function tell_history( array $job ) {
	if ( ! note_restore( $job ) ) {
		$last = last();

		$last['restore']['untold'] = array_intersect_key( $job, array_flip( array( 'id', 'copy', 'what', 'who', 'by_ai', 'started' ) ) );
		update_option( 'openplug_backup_last', $last, false );
	}
}

/**
 * Writes that line. The way back is not a click: it is a restore too, so it is asked on its own page, that says what
 * would be lost.
 *
 * @param array $job Job.
 * @return bool Whether it is written.
 */
function note_restore( array $job ) {
	if ( ! function_exists( 'wp_set_current_user' ) || ! did_action( 'plugins_loaded' ) ) {
		return false;
	}
	$backup = backup( $job['id'] );
	$who    = get_current_user_id();
	$copy   = empty( $job['copy'] ) ? null : backup( $job['copy'] );
	$done   = 0;
	try {
		wp_set_current_user( empty( $job['who'] ) ? 0 : $job['who'] );
		$done = History::note(
			/* translators: %s: date of the backup. */
			sprintf( __( 'Site brought back to the backup of %s', 'openplug-backup' ), show_date( $backup ? $backup['created'] : $job['started'] ) ),
			$copy ? array(
				'action' => 'openplug-backup/restore',
				'input'  => array(
					'id'   => $copy['id'],
					'what' => $copy['what'],
				),
				'page'   => page_url() . '&restore=' . $copy['id'],
			) : null,
			array(
				'detail' => implode( ', ', array_intersect_key( group_names(), array_flip( $job['what'] ) ) ),
				'url'    => page_url(),
				'on'     => array( 'site' ),
			) + ( empty( $job['by_ai'] ) ? array() : array( 'via' => 'ai' ) ) + ( get_current_user_id() ? array() : array( 'via' => 'OPBackup' ) )
		);
	} catch ( \Throwable $error ) {
		unset( $error ); // The restore is done all the same.
	}
	wp_set_current_user( $who );
	return (bool) $done;
}

/**
 * Writes in the history a restore that ended before it could be done. It is forgotten only once written.
 */
function tell_late() {
	if ( empty( last()['restore']['untold'] ) ) {
		return;
	}
	$lock = turn(); // One request writes it, not two.
	$last = last();
	if ( ! is_resource( $lock ) || empty( $last['restore']['untold'] ) ) {
		return;
	}
	$job   = $last['restore']['untold'];
	$tries = isset( $job['tries'] ) ? $job['tries'] : 0;
	if ( note_restore( $job ) || $tries > 4 ) {
		unset( $last['restore']['untold'] );
	} else {
		$last['restore']['untold']['tries'] = 1 + $tries;
	}
	update_option( 'openplug_backup_last', $last, false );
}

/**
 * Starts to try a backup: it is read, its tables are made with names of ours, its files are taken out and checked,
 * then all of it is deleted. The site does not change.
 *
 * @param string $id Backup ID.
 * @return true|\WP_Error
 */
function start_try( $id ) {
	$obstacle = obstacle();
	if ( $obstacle ) {
		return $obstacle;
	}
	$backup = backup( $id );
	if ( ! $backup ) {
		return new \WP_Error( 'missing', __( 'This backup is not there any more.', 'openplug-backup' ) );
	}
	if ( missing_parts( $backup ) ) {
		return new \WP_Error( 'parts', __( 'Some files of this backup are missing or not whole. Nothing was changed.', 'openplug-backup' ) );
	}
	if ( in_array( 'database', $backup['what'], true ) && needs_move( $backup ) ) {
		return new \WP_Error( 'url', __( 'This backup is of another address. It is checked while it is adapted to this one, when you restore it.', 'openplug-backup' ) );
	}
	return begin(
		array( 'try' => true ) + restore_job(
			$backup,
			array(
				'what' => $backup['what'],
				'risk' => true, // The site does not change: there is nothing to repair.
			)
		),
		function () use ( $backup ) {
			$wrong = rescue_problem( $backup['what'], false ); // A restore would be refused: better to know it now.
			$wrong || empty_room();
			return $wrong;
		}
	);
}

/**
 * Ends the trial of a backup: counts what it would bring back, then deletes what was prepared.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When a table is not there.
 */
function tried_step( $job, $end ) {
	if ( ! isset( $job['tables'] ) ) {
		$job['tables'] = 0;
		foreach ( isset( $job['new']['names'] ) ? exchange_state( $job ) : array() as $name => $table ) {
			if ( ! $table['new'] ) {
				throw new \Exception( esc_html( lost_table( $name ) ) );
			}
			++$job['tables'];
		}
		write_job( $job );
	}
	drop_tables( 'new' );
	if ( ! delete_tree( waiting_room(), $end ) ) {
		return $job;
	}
	update_manifest( $job['id'], array( 'tried' => time() ) );
	$found = array();
	if ( $job['tables'] ) {
		/* translators: %s: number of tables. */
		$found[] = sprintf( _n( '%s table', '%s tables', $job['tables'], 'openplug-backup' ), number_format_i18n( $job['tables'] ) );
	}
	if ( ! empty( $job['files'] ) ) {
		/* translators: %s: number of files. */
		$found[] = sprintf( _n( '%s file', '%s files', $job['files'], 'openplug-backup' ), number_format_i18n( $job['files'] ) );
	}
	/* translators: 1: what was read, such as "31 tables, 4,200 files", 2: time, such as "2 mins". */
	$job['note']  = sprintf( __( 'Read and prepared: %1$s, in %2$s.', 'openplug-backup' ), implode( ', ', $found ), human_time_diff( $job['started'] ) );
	$job['phase'] = 'done';
	return $job;
}
