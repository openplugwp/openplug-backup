<?php
/**
 * Runs a backup or a restore in short steps, so that slow hosting can finish it.
 *
 * The state lives in a file, not in the database: a restore replaces the database.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_action( 'openplug_backup_start', __NAMESPACE__ . '\\start_scheduled' );
add_action( 'openplug_backup_step', __NAMESPACE__ . '\\cron_step' );
add_action( 'add_option_openplug_backup', __NAMESPACE__ . '\\plan', 10, 0 );
add_action( 'update_option_openplug_backup', __NAMESPACE__ . '\\plan', 10, 0 );

/**
 * When the next automatic backup is due, from the settings.
 *
 * @param int|null $after Time to start from. Now, if not given.
 * @return int|null
 */
function next_start( $after = null ) {
	$after = null === $after ? time() : $after;
	$often = settings()->get( 'schedule' );
	$day   = ( new \DateTimeImmutable( '@' . $after ) )->setTimezone( wp_timezone() )->setTime( (int) settings()->get( 'hour' ), 0 );
	for ( $i = 0; $i < 63; $i++ ) {
		$date = $day->modify( "+$i day" );
		if ( $date->getTimestamp() > $after && ( 'daily' === $often || ( 'weekly' === $often && (int) $date->format( 'w' ) === (int) settings()->get( 'weekday' ) ) || ( 'monthly' === $often && (int) $date->format( 'j' ) === (int) settings()->get( 'monthday' ) ) ) ) {
			return $date->getTimestamp();
		}
	}
	return null;
}

/**
 * Plans the next automatic backup.
 */
function plan() {
	wp_clear_scheduled_hook( 'openplug_backup_start' );
	$next = is_main_site() ? next_start() : null;
	if ( $next ) {
		wp_schedule_single_event( $next, 'openplug_backup_start' );
	}
}

/**
 * Current job.
 *
 * @return array|null
 */
function job() {
	$job = read_json( state_file( 'job' ) );
	return $job ? $job : saved_job();
}

/**
 * Takes the turn to work: one request at a time.
 *
 * @param bool $wait Whether to wait for the one that is working.
 * @return resource|\WP_Error|null What to keep until the end. Null when another request is working.
 */
function turn( $wait = false ) {
	$file = is_dir( folder() ) ? folder() : ( works_without_folder() ? waiting_room() : '' );
	$file = $file ? fopen( $file . '/job.lock', 'c' ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions
	$busy = 0;
	if ( $file && flock( $file, $wait ? LOCK_EX : LOCK_EX | LOCK_NB, $busy ) ) {
		return $file;
	}
	return $file && $busy ? null : new \WP_Error( 'lock', __( 'The server does not let PHP lock files in the backup folder. Choose a folder on another disk in the settings, or ask your hosting.', 'openplug-backup' ) );
}

/**
 * Plans our tasks again, after the database that held them has been exchanged.
 */
function renew_plan() {
	try {
		wp_cache_flush();
		plan();
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'openplug_backup_step' );
	} catch ( \Throwable $error ) {
		unset( $error ); // Of another plugin. It is planned again also by upgrade().
	}
}

/**
 * Forgets the current job.
 */
function end_job() {
	is_file( second_notes() ) && wp_delete_file( second_notes() ); // The first copy goes last: alone it still says how to go on.
	is_file( closed_mark() ) && wp_delete_file( closed_mark() );
	wp_delete_file( state_file( 'job' ) );
	wp_clear_scheduled_hook( 'openplug_backup_step' );
}

/**
 * Writes a new job and lets it go on by itself.
 *
 * @param array         $job   Job.
 * @param callable|null $first What to do before, once it is sure that nobody else is working. It can answer with an error.
 * @return true|\WP_Error
 */
function begin( array $job, $first = null ) {
	$lock = turn();
	if ( is_wp_error( $lock ) ) {
		return $lock;
	}
	if ( ! $lock || job() ) {
		return busy();
	}
	$wrong = $first ? $first() : null;
	if ( is_wp_error( $wrong ) ) {
		return $wrong;
	}
	try {
		write_job( $job );
	} catch ( \Exception $error ) {
		return new \WP_Error( 'folder', $error->getMessage() );
	}
	if ( ! empty( $job['close'] ) || ! empty( $job['then']['close'] ) || ! empty( $job['next']['close'] ) ) {
		touch( closed_mark() ); // phpcs:ignore WordPress.WP.AlternativeFunctions -- Where it can't be made, the site stays open.
	}
	wp_schedule_single_event( time() + 5, 'openplug_backup_step' );
	return true;
}

/**
 * What to say when there is already a job.
 *
 * @return \WP_Error
 */
function busy() {
	$job = job();
	if ( $job && 'wait' === $job['phase'] && ! empty( $job['asks'] ) ) {
		return new \WP_Error( 'wait', __( 'No backup can be made until somebody says, on the page of OPBackup, whether the restored site stays: some of its pages give an error.', 'openplug-backup' ) );
	}
	if ( $job && 'wait' === $job['phase'] ) {
		return new \WP_Error( 'wait', __( 'No backup can be made until an administrator opens the dashboard: this server could not check that the site works after the last restore.', 'openplug-backup' ) );
	}
	return new \WP_Error( 'busy', __( 'Another backup or restore is running. Wait until it finishes.', 'openplug-backup' ) );
}

/**
 * Why no job can start now.
 *
 * @return \WP_Error|null
 */
function obstacle() {
	if ( ! is_main_site() ) {
		return new \WP_Error( 'site', __( 'A network is backed up and restored whole, from its main site.', 'openplug-backup' ) );
	}
	if ( job() ) {
		return busy();
	}
	if ( ! class_exists( 'ZipArchive' ) ) {
		return new \WP_Error( 'zip', __( 'Your hosting lacks the PHP zip extension. Ask them to turn it on.', 'openplug-backup' ) );
	}
	if ( ! prepare_folder() ) {
		return new \WP_Error( 'folder', __( 'The backup folder cannot be written. Check its permissions, or choose another one in the settings.', 'openplug-backup' ) );
	}
	return null;
}

/**
 * Starts a backup.
 *
 * @param string $origin manual, auto or restore.
 * @param array  $then   Restore to do right after: id, what and risk.
 * @return true|\WP_Error
 */
function start_backup( $origin = 'manual', array $then = array() ) {
	$obstacle = obstacle();
	if ( $obstacle ) {
		return $obstacle;
	}
	// Before a restore, everything the restore may change.
	$what = $then ? $then['what'] : array_values( array_intersect( array_keys( group_names() ), (array) settings()->get( 'what' ) ) );
	if ( ! $what ) {
		return new \WP_Error( 'what', __( 'Choose what to copy in the settings.', 'openplug-backup' ) );
	}
	$id = wp_date( 'Y-m-d-His' ) . '-' . random_word( 12 );
	return begin(
		backup_job( $id, $what, $origin, $then ),
		function () use ( $id, $then ) {
			$wrong = $then ? rescue_problem( $then['what'], $then['risk'] ) : null;
			if ( ! $wrong ) {
				tidy();
				wp_mkdir_p( folder() . '/' . $id );
			}
			return $wrong;
		}
	);
}

/**
 * Describes a backup to make.
 *
 * @param string   $id     Its ID.
 * @param string[] $what   Groups.
 * @param string   $origin See start_backup().
 * @param array    $then   See start_backup().
 * @param string   $token  Key of the page that follows the job, if it is already open.
 * @return array
 */
function backup_job( $id, array $what, $origin, array $then, $token = '' ) {
	return array(
		'type'    => 'backup',
		'origin'  => $origin,
		'id'      => $id,
		'token'   => $token ? $token : random_word( 32 ),
		'phase'   => in_array( 'database', $what, true ) ? 'database' : 'scan',
		'what'    => $what,
		'then'    => $then,
		'started' => time(),
		'at'      => array(),
		'parts'   => array(),
	);
}

/**
 * Whether the database of a backup can go on this site.
 *
 * @param array $backup Backup.
 * @return string What is wrong, or nothing.
 */
function database_problem( array $backup ) {
	if ( untrailingslashit( $backup['url'] ) !== untrailingslashit( get_option( 'home' ) ) ) {
		/* translators: %s: address of a site. */
		return sprintf( __( 'This database belongs to %s, and has to be adapted to this address first.', 'openplug-backup' ), $backup['url'] );
	}
	if ( $backup['prefix'] !== $GLOBALS['wpdb']->base_prefix ) {
		/* translators: 1: beginning of table names, 2: the same, of this site. */
		return sprintf( __( 'The tables of this database start with "%1$s", and those of this site with "%2$s".', 'openplug-backup' ), $backup['prefix'], $GLOBALS['wpdb']->base_prefix );
	}
	return '';
}

/**
 * Why a restore would have no way to go on if the server stopped it halfway. It tries for real, so only
 * who has the turn to work can ask.
 *
 * @param string[] $what Groups.
 * @param bool     $risk Whether who runs the site wants to restore all the same.
 * @return \WP_Error|null
 */
function rescue_problem( array $what, $risk ) {
	if ( $risk || ! needs_rescue( $what ) ) {
		return null;
	}
	$whole = write_rescue();
	delete_rescue();
	return $whole ? null : new \WP_Error( 'rescue', no_rescue() . ' ' . __( 'Nothing was changed.', 'openplug-backup' ) );
}

/**
 * Starts a restore.
 *
 * @param string   $id   Backup ID.
 * @param string[] $what Groups to restore. "files" means all those with files.
 * @param bool     $save Whether to back up the site as it is now, before.
 * @param bool     $risk  Whether to go on also where nothing could repair the site if the server stopped halfway.
 * @param bool     $close Whether to close the site to visitors while the database is restored.
 * @param bool     $ai    Whether an AI asked for it, for the history.
 * @return true|\WP_Error
 */
function start_restore( $id, array $what, $save = false, $risk = false, $close = true, $ai = false ) {
	$obstacle = obstacle();
	if ( $obstacle ) {
		return $obstacle;
	}
	$backup = backup( $id );
	if ( ! $backup ) {
		return new \WP_Error( 'missing', __( 'This backup is not there any more.', 'openplug-backup' ) );
	}
	if ( in_array( 'files', $what, true ) ) {
		$what = array_merge( $what, array_diff( $backup['what'], array( 'database' ) ) );
	}
	$what = array_values( array_intersect( $backup['what'], $what ) );
	if ( ! $what ) {
		return new \WP_Error( 'what', __( 'Choose at least one thing to restore.', 'openplug-backup' ) );
	}
	if ( in_array( 'database', $what, true ) && database_problem( $backup ) ) {
		return new \WP_Error( 'url', database_problem( $backup ) );
	}
	if ( missing_parts( $backup ) ) {
		return new \WP_Error( 'parts', __( 'Some files of this backup are missing or not whole. Nothing was changed.', 'openplug-backup' ) );
	}
	$then = array(
		'id'    => $id,
		'what'  => $what,
		'risk'  => $risk,
		'close' => $close && in_array( 'database', $what, true ), // Nothing else loses what visitors write.
		'exact' => (bool) added_by( $id ), // It goes back from the last restore: what that one had brought goes away.
		'who'   => get_current_user_id(),
		'by_ai' => $ai,
	);
	if ( $save ) {
		return start_backup( 'restore', $then );
	}
	return begin(
		restore_job( $backup, $then ),
		function () use ( $what, $risk ) {
			$wrong = rescue_problem( $what, $risk );
			$wrong || empty_room();
			return $wrong;
		}
	);
}

/**
 * Describes a restore.
 *
 * @param array  $backup Backup.
 * @param array  $then   what: groups. risk, close: see start_restore(). who, by_ai: who asked for it. copy: ID of the backup of the site made before.
 * @param string $token  Key of the page that follows the job, if it is already open.
 * @return array
 */
function restore_job( array $backup, array $then, $token = '' ) {
	return array(
		'type'     => 'restore',
		'origin'   => 'manual',
		'id'       => $backup['id'],
		'token'    => $token ? $token : random_word( 32 ),
		'phase'    => 'verify',
		'what'     => $then['what'],
		'risk'     => ! empty( $then['risk'] ),
		'close'    => ! empty( $then['close'] ),
		'exact'    => ! empty( $then['exact'] ),
		'who'      => isset( $then['who'] ) ? $then['who'] : 0,
		'by_ai'    => ! empty( $then['by_ai'] ),
		'copy'     => isset( $then['copy'] ) ? $then['copy'] : '',
		'started'  => time(),
		'at'       => array(),
		'parts'    => $backup['parts'],
		'sums'     => $backup['sums'],
		'sql'      => $backup['sql'],
		'utc'      => $backup['utc'],
		'charset'  => $backup['charset'],
		'skip'     => $backup['skip'],
		'left'     => $backup['left'],
		'left_all' => $backup['left_all'],
	);
}

/**
 * Starts the automatic backup.
 */
function start_scheduled() {
	plan(); // The next one first, so that no error here can stop the series.
	$job = job();
	if ( $job && ! in_array( $job['phase'], array( 'wait', 'keep' ), true ) && filemtime( state_file( 'job' ) ) < time() - DAY_IN_SECONDS ) {
		try {
			fail( $job, __( 'It has not gone on for a day.', 'openplug-backup' ), INF, true );
		} catch ( \Exception $error ) {
			unset( $error ); // The database refuses something. The job is still there.
		}
	}
	$started = start_backup( 'auto' );
	$wrong   = is_wp_error( $started ) ? $started->get_error_code() : '';
	if ( 'busy' === $wrong || 'wait' === $wrong ) {
		wp_schedule_single_event( time() + HOUR_IN_SECONDS, 'openplug_backup_start' ); // Later, not next month.
	}
	// One that waits for somebody is said, or it could wait forever. Once, and not every hour.
	if ( $wrong && 'busy' !== $wrong && ( 'wait' !== $wrong || ! isset( last()['backup'] ) || last()['backup']['message'] !== $started->get_error_message() ) ) {
		remember( 'backup', 'auto', false, $started->get_error_message() );
	}
}

/**
 * Goes on with the job from WP-Cron, when nobody has the page open.
 */
function cron_step() {
	if ( ! job() ) {
		return;
	}
	// Planned before the work: if this step dies, another one picks up from here.
	wp_schedule_single_event( time() + 2 * MINUTE_IN_SECONDS, 'openplug_backup_step' );
	// Some servers run these tasks only every quarter of an hour: each time must count.
	$stop = time() + ( 'cli' === PHP_SAPI ? 10 * MINUTE_IN_SECONDS : 40 );
	do {
		$result = step();
	} while ( ! $result['done'] && empty( $result['busy'] ) && time() < $stop );
	wp_clear_scheduled_hook( 'openplug_backup_step' );
	if ( job() ) {
		wp_schedule_single_event( time() + ( empty( $result['busy'] ) ? 5 : 2 * MINUTE_IN_SECONDS ), 'openplug_backup_step' );
	}
	if ( silence( true ) && 'cli' !== PHP_SAPI ) {
		exit; // The other tasks of this request belong to the plugins and to the database of before.
	}
}

/**
 * Works for a few seconds.
 *
 * @return array{done:bool,progress:int,message:string,error?:string}
 */
function step() {
	if ( ! is_main_site() ) {
		return report( null, true );
	}
	$lock = turn();
	if ( ! is_resource( $lock ) ) {
		return array( 'busy' => true ) + report( job(), false ); // Another request is on it.
	}
	$job = job();
	if ( $job && has_ended( $job ) ) {
		end_job(); // The site went back while the folder with these notes was missing.
		$job = null;
	}
	if ( ! $job ) {
		return report( null, true );
	}
	ignore_user_abort( true );
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 120 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
	}
	wp_raise_memory_limit( 'admin' );
	$phases = array(
		'database' => __NAMESPACE__ . '\\dump_step',
		'scan'     => __NAMESPACE__ . '\\scan_step',
		'zip'      => __NAMESPACE__ . '\\zip_step',
		'finish'   => __NAMESPACE__ . '\\finish_step',
		'unpack'   => __NAMESPACE__ . '\\unpack_step',
		'fetch'    => __NAMESPACE__ . '\\fetch_step',
		'convert'  => __NAMESPACE__ . '\\convert_step',
		'verify'   => __NAMESPACE__ . '\\verify_step',
		'import'   => __NAMESPACE__ . '\\import_step',
		'extract'  => __NAMESPACE__ . '\\extract_step',
		'prepare'  => __NAMESPACE__ . '\\prepare_step',
		'place'    => __NAMESPACE__ . '\\place_step',
		'ask'      => __NAMESPACE__ . '\\ask_step',
		'swap'     => __NAMESPACE__ . '\\swap_step',
		'check'    => __NAMESPACE__ . '\\check_step',
		'last'     => __NAMESPACE__ . '\\last_step',
		'around'   => __NAMESPACE__ . '\\around_step',
		'tried'    => __NAMESPACE__ . '\\tried_step',
		'clean'    => __NAMESPACE__ . '\\clean_step',
	);
	$end    = microtime( true ) + 10;
	$made   = '';
	if ( 'keep' === $job['phase'] || ( is_lived_in( $job ) && is_going_back( $job ) ) ) {
		return keep_written( $job, $end );
	}
	if ( is_going_back( $job ) ) {
		$why = 'wait' === $job['phase'] ? __( 'You asked to go back, with the file undo.txt.', 'openplug-backup' ) : __( 'The backup folder cannot be written. The disk may be full.', 'openplug-backup' );
		return finish_failed( $job, isset( $job['error'] ) ? $job['error'] : $why, $end );
	}
	if ( 'wait' === $job['phase'] ) {
		return wait_for_dashboard( $job );
	}
	try {
		do {
			// A restore that the server stops goes on from the last file moved: it counts only when it does not advance.
			clearstatcache();
			$moved = is_file( moves_file() ) ? filesize( moves_file() ) : 0;
			if ( $moved > ( isset( $job['journal'] ) ? $job['journal'] : 0 ) ) {
				$job['tries'] = 0;
			}
			$job['journal'] = $moved;
			// Written before the work: a step killed by the server is found with its count.
			$job['tries'] = 1 + ( isset( $job['tries'] ) ? $job['tries'] : 0 );
			if ( $job['tries'] > 5 ) {
				$now = report( $job, false );
				/* translators: %s: what the job was doing. */
				throw new \Exception( esc_html( sprintf( __( 'The server stopped the work five times at the same point: %s. Leave out very large files, or ask your hosting for a longer PHP time limit.', 'openplug-backup' ), $now['message'] ) ) );
			}
			save_job( $job );
			$job          = call_user_func( $phases[ $job['phase'] ], $job, $end );
			$job['tries'] = 0;
			if ( ! empty( $job['made'] ) ) {
				$made = $job['made'];
				unset( $job['made'] );
				break; // What others do with the finished backup comes after its end is written.
			}
			if ( ! empty( $job['pause'] ) ) {
				unset( $job['pause'] );
				break; // The rest is for another request, see last_step().
			}
		} while ( ! in_array( $job['phase'], array( 'done', 'wait' ), true ) && microtime( true ) < $end );
		if ( 'done' !== $job['phase'] ) {
			save_job( $job );
		}
	} catch ( \Throwable $error ) {
		$saved = job(); // A step may have written more than what it was given.
		return finish_failed( $saved ? $saved : $job, wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ), $end );
	}
	if ( 'wait' === $job['phase'] ) {
		return wait_for_dashboard( $job );
	}
	if ( 'done' === $job['phase'] ) {
		end_job();
		$note = isset( $job['note'] ) ? $job['note'] : '';
		if ( ! empty( $job['twice'] ) ) {
			/* translators: %s: number of rows. */
			$note = trim( $note . ' ' . sprintf( _n( '%s row of the database changed while the backup was being made, and was in it twice: the newer one was restored.', '%s rows of the database changed while the backup was being made, and were in it twice: the newer ones were restored.', $job['twice'], 'openplug-backup' ), number_format_i18n( $job['twice'] ) ) );
		}
		if ( 'restore' === $job['type'] && isset( $job['left_all'] ) && $job['left_all'] > count( $job['left'] ) && array_intersect( $job['what'], array( 'plugins', 'themes', 'others' ) ) ) {
			$note = trim( $note . ' ' . __( 'This backup does not say which files could not be read that day, so those that it does not know were left among plugins and themes.', 'openplug-backup' ) );
		}
		if ( ! empty( $job['lacks'] ) ) {
			$note = trim( lacks_note( $job ) . ' ' . $note );
		}
		if ( ! empty( $job['skipped'] ) ) {
			/* translators: %s: file names. */
			$note = trim( $note . ' ' . sprintf( __( 'Not brought back, because this site does not have it now and it may need something your server lacks: %s.', 'openplug-backup' ), implode( ', ', $job['skipped'] ) ) );
		}
		remember( empty( $job['try'] ) ? $job['type'] : 'try', $job['origin'], empty( $job['lacks'] ), $note, $job['id'], $job['token'] );
		if ( 'restore' === $job['type'] && empty( $job['try'] ) ) {
			remember_before( $job );
			tell_history( $job );
		}
	}
	flock( $lock, LOCK_UN );
	if ( $made ) {
		/**
		 * Fires when a backup is complete, for example to copy it to another server.
		 *
		 * @param array  $manifest What the backup holds.
		 * @param string $folder   Folder with its files.
		 */
		tell_others( 'openplug_backup_done', array( backup( $made ), folder() . '/' . $made ), 'backup' );
	}
	if ( 'done' === $job['phase'] && 'restore' === $job['type'] && empty( $job['try'] ) && in_array( 'database', $job['what'], true ) ) {
		/** Fires after the database has been restored. */
		tell_others( 'openplug_backup_restored', array(), 'restore' );
	}
	return report( $job, 'done' === $job['phase'] );
}

/**
 * What to say of a backup without something that it should hold.
 *
 * @param array $job Job.
 * @return string
 */
function lacks_note( array $job ) {
	/* translators: 1: list such as Media, Themes, 2: paths of folders. */
	return sprintf( __( 'The backup was made, but without %1$s: there is nothing that can be read in %2$s. Older backups that have them stay. If this is how it should be, leave them out in the settings.', 'openplug-backup' ), implode( ', ', array_intersect_key( group_names(), $job['lacks'] ) ), implode( ', ', $job['lacks'] ) );
}

/**
 * Writes the job. A restore that only has to tidy up goes on also when this can't be done: what it
 * deletes may be what fills the disk, and it can be done twice.
 *
 * @param array $job Job.
 * @throws \Exception When it can't be written.
 */
function save_job( array $job ) {
	try {
		write_job( $job );
	} catch ( \Exception $error ) {
		if ( 'restore' !== $job['type'] || 'clean' !== $job['phase'] ) {
			throw $error;
		}
	}
}

/**
 * Runs what other plugins do after us. Their errors are not ours: the backup is there all the same.
 *
 * @param string $hook Action.
 * @param array  $args Arguments.
 * @param string $type backup or restore.
 */
function tell_others( $hook, array $args, $type ) {
	try {
		do_action_ref_array( $hook, $args ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Only our two names get here.
	} catch ( \Throwable $error ) {
		$last = last();
		/* translators: %s: error. */
		$last[ $type ]['message'] = sprintf( __( 'Another plugin that works on it stopped with an error: %s', 'openplug-backup' ), $error->getMessage() );
		update_option( 'openplug_backup_last', $last, false );
	}
}

/**
 * Closes a job that cannot go on, and tells the page.
 *
 * @param array  $job     Job.
 * @param string $message What went wrong.
 * @param float  $end     When to stop.
 * @return array See step().
 */
function finish_failed( array $job, $message, $end ) {
	try {
		$message = fail( $job, $message, $end );
	} catch ( \Throwable $error ) {
		$message = null; // The database or the disk do not answer. From here, the next time.
		$stuck   = true;
	}
	if ( null === $message ) {
		$job = job();
		return ( empty( $stuck ) && empty( $job['stuck'] ) ? array() : array(
			'busy'  => true,
			'stuck' => true,
		) ) + report( $job, false );
	}
	return ( '' === $message ? array() : array(
		'error'   => $message,
		'message' => $message,
	) ) + report( null, true );
}

/**
 * Whether a restore is putting everything back. Its file is enough: while a restore waits, somebody can make
 * it by hand to go back, also where the site does not open.
 *
 * @param array $job Job.
 * @return bool
 */
function is_going_back( array $job ) {
	return 'undo' === $job['phase'] || ( 'restore' === $job['type'] && 'clean' !== $job['phase'] && is_file( undo_file() ) );
}

/**
 * Ends a job that cannot go on, and leaves nothing of it. A restore that had begun to change the site
 * puts everything back first. That can take several steps, so it is a phase like the others.
 *
 * @param array  $job     Job.
 * @param string $message What went wrong.
 * @param float  $end     When to stop.
 * @param bool   $give_up Whether to end also with some files that can't be put back. They stay aside.
 * @return string|null What to say, nothing if the restore had already finished, null if there is more to do.
 */
function fail( array $job, $message, $end = INF, $give_up = false ) {
	if ( 'restore' === $job['type'] && 'clean' === $job['phase'] ) {
		return leave_rest( $job, $message );
	}
	if ( 'restore' === $job['type'] ) {
		if ( 'undo' !== $job['phase'] ) {
			// It has moved files, and what says which ones is gone.
			$job['blind'] = ! empty( $job['journal'] ) && ! is_file( moves_file() ) && ! is_file( undo_file() );

			$job = array(
				'phase' => 'undo',
				'error' => $message,
				'moved' => holds_files() || isset( $job['new']['before'] ),
			) + $job;
			try {
				write_job( $job );
			} catch ( \Exception $error ) {
				$end = INF; // No room even for this: all now, or it would not be known.
			}
		}
		$message = $job['error'];
		// The name of this file says it too, where the line above could not be written.
		is_file( moves_file() ) && @rename( moves_file(), undo_file() ); // phpcs:ignore WordPress.PHP.NoSilencedErrors, WordPress.WP.AlternativeFunctions -- undo() says it.
		// The tables first, all at once: until then the site is whole, as in the backup.
		try {
			isset( $job['new']['before'] ) && write_guard( $job );
			$lost = return_tables( $job );
		} catch ( \Exception $error ) {
			$refused = wp_specialchars_decode( $error->getMessage(), ENT_QUOTES );
			if ( ! $give_up ) {
				return wait_for_help( $job, array( __( 'the tables of the database', 'openplug-backup' ) . ' (' . $refused . ')' ) );
			}
			$lost = array(); // At least the files.
		}
		if ( $lost && empty( $job['lost'] ) ) {
			$job['lost'] = $lost;
			write_job( $job );
		}
		$left = undo( $end );
		if ( null === $left ) {
			return null;
		}
		if ( $left && ! $give_up ) {
			return wait_for_help( $job, $left );
		}
		if ( $left ) {
			/* translators: 1: error, 2: path of a folder. */
			$message = sprintf( __( 'The restore stopped, and some files could not be put back as they were. Those of before are in %2$s. The error was: %1$s', 'openplug-backup' ), $message, set_aside() );
		} elseif ( ! empty( $refused ) ) {
			$message .= ' ' . __( 'The files were put back as they were, but not the database.', 'openplug-backup' );
		} elseif ( ! empty( $job['blind'] ) ) {
			$message .= ' ' . __( 'The files could not be put back as they were: the folder that held those of before is not in its place any more. Look in wp-content for one whose name starts with openplug-restore, or restore the backup made before.', 'openplug-backup' );
		} elseif ( ! empty( $job['lost'] ) ) {
			/* translators: %s: names of tables. */
			$message .= ' ' . sprintf( __( 'The site was put back as it was, but not these tables, because their copies had been deleted by another program: %s.', 'openplug-backup' ), implode( ', ', $job['lost'] ) );
		} elseif ( ! empty( $job['moved'] ) ) {
			$message .= ' ' . __( 'The site was put back as it was before the restore.', 'openplug-backup' );
		}
		if ( ! empty( $refused ) ) {
			/* translators: 1: error of the database, 2: beginning of the names of some tables. */
			$message .= ' ' . sprintf( __( 'It refused to change the names of its tables (%1$s). Those of before are still there, with names that start with %2$s: with the database tool of your hosting you can give them their names back.', 'openplug-backup' ), $refused, temporary( 'old' ) );
		}
		if ( ! empty( $job['between'] ) ) {
			$between = backup( $job['between'] );
			/* translators: %s: date and time of a backup. */
			$message .= ' ' . sprintf( __( 'What was written on the restored site in the meantime is in the backup of %s, that holds only the database.', 'openplug-backup' ), show_date( $between ? $between['created'] : time() ) );
		}
		if ( ! empty( $job['moved'] ) ) {
			if ( ! empty_cache( wp_normalize_path( WP_CONTENT_DIR ) . '/cache', $end ) ) {
				return null; // Ready-made pages of the restored site: visitors would go on seeing them.
			}
			forget_old_code();
			empty( $job['asked']['word'] ) || ask( $job, 'word' ); // So that the web server forgets too, see rescue().
		}
		delete_rescue();
	} else {
		discard( $job );
	}
	if ( ! empty( $job['then'] ) ) {
		/* translators: %s: error. */
		$message = sprintf( __( 'The restore did not start, because the site could not be backed up first. %s', 'openplug-backup' ), $message );
	}
	end_job();
	remember( ! empty( $job['try'] ) ? 'try' : ( empty( $job['then'] ) && 'move' !== $job['type'] ? $job['type'] : 'restore' ), $job['origin'], false, $message, $job['id'], $job['token'], empty( $left ) && empty( $refused ) && empty( $job['blind'] ) && empty( $job['lost'] ) );
	// Only now: with half of the waiting room and the job still there, it would seem that the files are in their place.
	if ( 'restore' === $job['type'] && ! holds_files() ) {
		delete_tree( waiting_room(), max( $end, microtime( true ) + 10 ) );
	}
	return $message;
}

/**
 * Leaves a restore halfway back, to try again the next time: a full disk or wrong permissions can be put right.
 *
 * @param array    $job  Job.
 * @param string[] $left What can't be put back.
 * @return null
 * @throws \Exception When it can't be written.
 */
function wait_for_help( array $job, array $left ) {
	$job['stuck'] = array_slice( $left, 0, 5 );
	write_job( $job );
	return null;
}

/**
 * Closes a restore that is in its place and checked, but can't delete what it put aside.
 *
 * @param array  $job     Job.
 * @param string $message Why.
 * @return string|null Null to try again.
 */
function leave_rest( array $job, $message ) {
	if ( $job['tries'] < 5 ) {
		return null;
	}
	wp_delete_file( moves_file() );
	forget_exchange();
	delete_rescue();
	end_job();
	/* translators: %s: error. */
	remember( 'restore', $job['origin'], true, trim( ( isset( $job['note'] ) ? $job['note'] : '' ) . ' ' . sprintf( __( 'Something of before could not be deleted: %s', 'openplug-backup' ), $message ) ), $job['id'], $job['token'] );
	return '';
}

/**
 * Deletes what a backup or an upload has made up to now.
 *
 * @param array $job Job.
 */
function discard( array $job ) {
	if ( '' !== $job['id'] && ! backup( $job['id'] ) ) {
		delete_backup( $job['id'] );
	}
	if ( 'upload' === $job['type'] ) {
		wp_delete_file( upload_file() );
	}
}

/**
 * Stops the job because somebody asked for it.
 *
 * @param float $end When to stop putting things back.
 * @return string|null See fail().
 */
function stop( $end = INF ) {
	if ( ! is_main_site() ) {
		return ''; // The job is of the network.
	}
	$lock = turn( true ); // Waits for the step that is running: it would write its state again.
	$job  = job();
	if ( ! $job ) {
		return '';
	}
	if ( 'restore' === $job['type'] && 'clean' === $job['phase'] && is_resource( $lock ) ) {
		flock( $lock, LOCK_UN ); // Too late: the site is the restored one. The rest is only tidying up.
		do {
			$now = step();
			empty( $now['busy'] ) || usleep( 100000 );
		} while ( job() && microtime( true ) < $end );
		return '';
	}
	if ( INF !== $end && is_resource( $lock ) && ( 'keep' === $job['phase'] || is_lived_in( $job ) ) ) {
		if ( 'keep' !== $job['phase'] ) {
			$job['phase'] = 'keep';
			$job['why']   = __( 'You stopped it.', 'openplug-backup' );
			try {
				write_job( $job );
			} catch ( \Exception $error ) {
				return wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) . ' ' . __( 'The restored site is still in its place.', 'openplug-backup' );
			}
		}
		flock( $lock, LOCK_UN );
		do {
			$now = step(); // See keep_written().
			empty( $now['busy'] ) || usleep( 100000 );
		} while ( job() && empty( $now['waits'] ) && microtime( true ) < $end );
		return job() ? null : ( isset( $now['error'] ) ? $now['error'] : '' );
	}
	if ( 'restore' === $job['type'] ) {
		// With INF nobody will try again, and who presses the button again does not want to wait.
		$why = holds_files() || isset( $job['new']['before'] ) ? __( 'You stopped it.', 'openplug-backup' ) : __( 'You stopped it. Nothing on the site has changed.', 'openplug-backup' );
		return fail( $job, isset( $job['error'] ) ? $job['error'] : $why, $end, INF === $end || ! empty( $job['stuck'] ) );
	}
	discard( $job );
	end_job();
	return 'stopped';
}

/**
 * Keeps how the last job of each type went, and tells who wants to know.
 *
 * @param string $type    backup, restore, try, upload or fetch.
 * @param string $origin  manual, auto or restore.
 * @param bool   $ok      Whether it worked.
 * @param string $message Error.
 * @param string $id      Backup ID.
 * @param string $token   Token of the job.
 * @param bool   $back    Whether what failed left the site as it was.
 */
function remember( $type, $origin, $ok, $message, $id = '', $token = '', $back = false ) {
	$last          = last();
	$last[ $type ] = array(
		'ok'      => $ok,
		'time'    => time(),
		'message' => $message,
		'origin'  => $origin,
		'back'    => $back,
		'id'      => $id,
		'key'     => $token ? md5( $token ) : '', // So that the page that was following it knows how it ended.
	);
	update_option( 'openplug_backup_last', $last, false );
	if ( 'backup' === $type ) {
		notify( $ok, $ok ? backup( $id ) : null, $message );
		if ( ! $ok ) {
			/**
			 * Fires when a backup could not be made.
			 *
			 * @param string $message What went wrong.
			 */
			do_action( 'openplug_backup_failed', $message );
		}
	}
}

/**
 * How the last job of each type went.
 *
 * @return array
 */
function last() {
	return (array) get_option( 'openplug_backup_last', array() );
}

/**
 * Progress for the page.
 *
 * @param array|null $job  Job.
 * @param bool       $done Whether it is finished.
 * @return array
 */
function report( $job, $done ) {
	$messages = array(
		'database' => __( 'Copying the database', 'openplug-backup' ),
		'scan'     => __( 'Listing the files', 'openplug-backup' ),
		'zip'      => __( 'Copying the files', 'openplug-backup' ),
		'finish'   => __( 'Finishing', 'openplug-backup' ),
		'unpack'   => __( 'Checking the uploaded backup', 'openplug-backup' ),
		'fetch'    => __( 'Bringing the backup here', 'openplug-backup' ),
		'convert'  => __( 'Adapting the backup to this address. Nothing has been changed yet', 'openplug-backup' ),
		'verify'   => __( 'Checking the backup. Nothing has been changed yet', 'openplug-backup' ),
		'import'   => __( 'Preparing the database. Nothing has been changed yet', 'openplug-backup' ),
		'extract'  => __( 'Preparing the files. Nothing has been changed yet', 'openplug-backup' ),
		'place'    => __( 'Restoring media and other files', 'openplug-backup' ),
		'prepare'  => __( 'Preparing plugins and themes', 'openplug-backup' ),
		'ask'      => __( 'Preparing plugins and themes', 'openplug-backup' ),
		'swap'     => __( 'Restoring the site', 'openplug-backup' ),
		'check'    => __( 'Checking that the restored site works', 'openplug-backup' ),
		'last'     => __( 'Checking that the restored site works', 'openplug-backup' ),
		'around'   => __( 'Opening some pages of the restored site', 'openplug-backup' ),
		'tried'    => __( 'Deleting what was prepared to try it', 'openplug-backup' ),
		'wait'     => wait_message( $job ),
		'keep'     => __( 'Copying what was written since the restore. Then the site goes back as it was before', 'openplug-backup' ),
		'undo'     => __( 'Putting the site back as it was before the restore', 'openplug-backup' ),
		'clean'    => __( 'Your site is restored. Tidying up', 'openplug-backup' ),
		'done'     => __( 'Finished.', 'openplug-backup' ),
	);
	if ( $done || ! $job ) {
		return array(
			'done'     => true,
			'progress' => 100,
			'message'  => $messages['done'],
		);
	}
	$message = $messages[ $job['phase'] ];
	if ( 'zip' === $job['phase'] && ! empty( $job['at']['total'] ) ) {
		/* translators: 1: files copied, 2: files in all. */
		$message = sprintf( __( 'Copying the files: %1$s of %2$s', 'openplug-backup' ), number_format_i18n( $job['at']['done'] ), number_format_i18n( $job['at']['total'] ) );
	}
	if ( ! empty( $job['then'] ) ) {
		/* translators: %s: what is being done. */
		$message = sprintf( __( 'First, a backup of the site as it is now. %s', 'openplug-backup' ), $message );
	}
	if ( ! empty( $job['stuck'] ) ) {
		$message = stuck_message( $job );
	}
	return array(
		'done'     => false,
		'progress' => isset( $job['progress'] ) ? (int) $job['progress'] : 0,
		'message'  => $message,
	);
}

/**
 * What to do when a restore could not be checked.
 *
 * @param array|null $job Job.
 * @return string
 */
function wait_message( $job ) {
	if ( ! empty( $job['asks'] ) ) {
		/* translators: 1: what is wrong, 2: path of a folder. */
		return sprintf( __( '%1$s Look at the site, then say on the page of OPBackup whether it stays like this or goes back as it was before the restore. Until then nothing of before is deleted, and no backup is made. If the dashboard does not open, make an empty file with the name undo.txt in the folder %2$s and open the site again: everything goes back.', 'openplug-backup' ), isset( $job['note'] ) ? $job['note'] : '', waiting_room() );
	}
	/* translators: 1: what could not be checked, 2: path of a folder. */
	return sprintf( __( '%1$s Open the dashboard in another window: if it opens, the restore ends. Until then what was there before stays, and no backup is made. If it does not open, make an empty file with the name undo.txt in the folder %2$s and open the site again: everything goes back as it was before the restore.', 'openplug-backup' ), isset( $job['note'] ) ? $job['note'] : '', waiting_room() );
}

/**
 * What to do when some files can't be put back.
 *
 * @param array $job Job.
 * @return string
 */
function stuck_message( array $job ) {
	/* translators: %s: paths of files. */
	return sprintf( __( 'The restore stopped, and these can\'t be put back as they were: %s. Check the permissions of their folders and the free space: it tries again every few minutes. If you press Stop it gives up, and keeps those of before in a folder.', 'openplug-backup' ), implode( ', ', $job['stuck'] ) );
}

/**
 * Closes a backup: manifest, old backups, and the restore that was waiting for it.
 *
 * @param array $job Job.
 * @return array
 * @throws \Exception When the manifest cannot be written.
 */
function finish_step( $job ) {
	$folder = folder() . '/' . $job['id'];
	foreach ( array_diff( names_in( $folder ), $job['parts'] ) as $name ) {
		wp_delete_file( "$folder/$name" ); // The list, and what a step killed by the server left.
	}
	$parts = array();
	foreach ( $job['parts'] as $part ) {
		$parts[ $part ] = (int) filesize( "$folder/$part" );
	}
	if ( ! $parts ) {
		throw new \Exception( esc_html__( 'There was nothing to copy. Check what you left out in the settings.', 'openplug-backup' ) );
	}
	$manifest = array(
		'id'       => $job['id'],
		'created'  => $job['started'],
		'url'      => get_option( 'home' ),
		'prefix'   => $GLOBALS['wpdb']->base_prefix,
		'wp'       => get_bloginfo( 'version' ),
		'what'     => array_values( array_diff( $job['what'], array_keys( isset( $job['lacks'] ) ? $job['lacks'] : array() ) ) ),
		'parts'    => $parts,
		'size'     => array_sum( $parts ),
		'sums'     => $job['sums'],
		'sql'      => isset( $job['sql'] ) ? $job['sql'] : 0,
		'utc'      => true,
		'charset'  => 'utf8mb4',
		'site'     => site(),
		'origin'   => $job['origin'],
		'kept'     => ! empty( $job['kept'] ),
		'left'     => isset( $job['left'] ) ? $job['left'] : array(),
		'left_all' => isset( $job['left_all'] ) ? $job['left_all'] : 0,
		'skip'     => isset( $job['skip'] ) ? $job['skip'] : array(),
		'counts'   => isset( $job['counts'] ) ? $job['counts'] : array(),
		'apart'    => isset( $job['apart'] ) ? $job['apart'] : array(),
		'loose'    => isset( $job['loose'] ) ? $job['loose'] : array(),
		'order'    => (int) ( microtime( true ) * 1000 ),
		'network'  => is_multisite(),
		'root'     => untrailingslashit( wp_normalize_path( ABSPATH ) ),
		'core'     => get_option( 'siteurl' ),
		'versions' => versions_now(),
		'prints'   => isset( $job['prints'] ) ? $job['prints'] : array(),
		'same'     => isset( $job['same'] ) ? $job['same'] : 0,
	);
	write_json( $folder . '/manifest.json', $manifest );
	prune( $job['then'] ? array( $job['id'], $job['then']['id'] ) : array( $job['id'] ) );

	$wanted = $job['then'] ? backup( $job['then']['id'] ) : null;
	if ( $job['then'] && ! $wanted ) {
		throw new \Exception( esc_html__( 'This backup is not there any more.', 'openplug-backup' ) );
	}
	if ( $wanted ) {
		remember( 'backup', $job['origin'], empty( $job['lacks'] ), empty( $job['lacks'] ) ? '' : lacks_note( $job ), $job['id'], $job['token'] );
		return array( 'made' => $job['id'] ) + restore_job( $wanted, array( 'copy' => $job['id'] ) + $job['then'], $job['token'] );
	}
	$job['made']  = $job['id'];
	$job['phase'] = 'done';
	return $job;
}

/**
 * Checks that the files of a backup are the ones that were made, before anything is changed.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When a file is not whole.
 */
function verify_step( $job, $end ) {
	$parts = array_keys( $job['parts'] );
	$next  = isset( $job['at']['next'] ) ? $job['at']['next'] : 0;
	while ( isset( $parts[ $next ] ) && microtime( true ) < $end ) {
		$part = $parts[ $next ];
		$file = folder() . "/{$job['id']}/$part";
		// Older backups only know the size.
		if ( ! is_file( $file ) || filesize( $file ) !== $job['parts'][ $part ] || ( isset( $job['sums'][ $part ] ) && hash_file( 'sha256', $file ) !== $job['sums'][ $part ][0] ) ) {
			/* translators: %s: file name. */
			throw new \Exception( esc_html( sprintf( __( 'The file %s of this backup is damaged. Nothing was changed.', 'openplug-backup' ), $part ) ) );
		}
		++$next;
	}
	$job['at']       = array( 'next' => $next );
	$job['progress'] = 10 * $next / max( 1, count( $parts ) );
	if ( $next >= count( $parts ) ) {
		$job['at']    = array();
		$job['phase'] = in_array( 'database', $job['what'], true ) ? 'import' : 'extract';
	}
	return $job;
}

/**
 * Writes to the address in the settings.
 *
 * @param bool       $ok     Whether the backup worked.
 * @param array|null $backup The backup, if it worked.
 * @param string     $error  What went wrong.
 * @param string     $title  What to say in place of "Backup of … failed". %s is the name of the site.
 */
function notify( $ok, $backup, $error, $title = '' ) {
	$tell = settings()->get( 'tell' );
	if ( 'never' === $tell || ( $ok && 'always' !== $tell ) ) {
		return;
	}
	$to   = settings()->get( 'email' );
	$site = wp_specialchars_decode( get_bloginfo( 'name' ), ENT_QUOTES );
	/* translators: %s: site name. */
	$subject = $ok ? sprintf( __( 'Backup of %s finished', 'openplug-backup' ), $site ) : sprintf( '' === $title ? __( 'Backup of %s failed', 'openplug-backup' ) : $title, $site );
	$text    = $ok
		/* translators: 1: list such as Database, Media, 2: size. */
		? sprintf( __( 'What was copied: %1$s. Size: %2$s.', 'openplug-backup' ), implode( ', ', array_intersect_key( group_names(), array_flip( $backup['what'] ) ) ), size_format( $backup['size'], 1 ) )
		: $error;
	wp_mail( $to ? $to : Suite::address(), $subject, $text . "\n\n" . page_url() );
}
