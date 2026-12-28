<?php
/**
 * The page of the backups: how things are, the list, and what each button does.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_backup_now', __NAMESPACE__ . '\\handle_now' );
add_action( 'admin_post_openplug_backup_restore', __NAMESPACE__ . '\\handle_restore' );
add_action( 'admin_post_openplug_backup_cancel', __NAMESPACE__ . '\\handle_cancel' );
add_action( 'admin_post_openplug_backup_delete', __NAMESPACE__ . '\\handle_delete' );
add_action( 'admin_post_openplug_backup_seen', __NAMESPACE__ . '\\handle_seen' );
add_action( 'admin_post_openplug_backup_try', __NAMESPACE__ . '\\handle_try' );
add_action( 'admin_post_openplug_backup_answer', __NAMESPACE__ . '\\handle_answer' );
add_action( 'admin_post_openplug_backup_return', __NAMESPACE__ . '\\handle_return' );
add_action( 'admin_post_openplug_backup_fine', __NAMESPACE__ . '\\handle_fine' );
add_action( 'admin_post_openplug_backup_keep', __NAMESPACE__ . '\\handle_keep' );
add_action( 'admin_post_openplug_backup_undo', __NAMESPACE__ . '\\handle_undo' );
add_action( 'admin_post_openplug_backup_one', __NAMESPACE__ . '\\handle_one' );
add_action( 'admin_post_openplug_backup_rescue', __NAMESPACE__ . '\\handle_rescue' );
add_action( 'admin_post_openplug_backup_download', __NAMESPACE__ . '\\handle_download' );
add_action( 'wp_ajax_openplug_backup_upload', __NAMESPACE__ . '\\ajax_upload' );
add_action( 'wp_ajax_openplug_backup_step', __NAMESPACE__ . '\\ajax_step' );
add_action( 'wp_ajax_nopriv_openplug_backup_step', __NAMESPACE__ . '\\ajax_step' );
add_action( 'wp_ajax_openplug_backup_check', __NAMESPACE__ . '\\ajax_check' );
add_action( 'wp_ajax_nopriv_openplug_backup_check', __NAMESPACE__ . '\\ajax_check' );

/**
 * Prints how things are, then the list.
 */
function render_backups() {
	$job = job();
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$restore = isset( $_GET['restore'] ) ? backup( sanitize_key( $_GET['restore'] ) ) : null;
	$bring   = isset( $_GET['bring'] ) ? sanitize_key( $_GET['bring'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
	if ( $job && 'wait' === $job['phase'] && ! empty( $job['asks'] ) ) {
		render_question( $job );
	} elseif ( $job ) {
		render_job( $job );
	} elseif ( $restore ) {
		render_restore( $restore );
	} elseif ( $bring && isset( away()[ $bring ] ) && can_upload() ) {
		render_bring_closed( away()[ $bring ] );
	} else {
		$list = backups();
		print_one_news();
		render_result();
		render_before();
		render_status( $list );
		if ( can_upload() && is_closed_upload() ) {
			render_closed();
		}
		render_code();
		render_updates();
		render_list( $list );
		render_away( $list );
		if ( can_upload() ) {
			render_bring( ! $list );
		}
		render_rescue();
	}
}

/**
 * Prints how far the running job is.
 *
 * @param array $job Job.
 */
function render_job( array $job ) {
	$tries    = ! empty( $job['try'] );
	$restores = ! $tries && ( in_array( $job['type'], array( 'restore', 'move' ), true ) || ! empty( $job['then'] ) );
	$now      = report( $job, false );
	wp_enqueue_script( 'openplug-backup-progress', plugins_url( 'includes/progress.js', __DIR__ ), array(), VERSION, true );
	$data = array(
		'url'     => admin_url( 'admin-ajax.php' ),
		'action'  => 'openplug_backup_step',
		'nonce'   => $job['token'],
		'back'    => settings()->url( 'backups', array( 'finished' => $tries ? 'try' : ( $restores ? 'restore' : $job['type'] ) ) ),
		'stopped' => __( 'The server stopped answering. Reload the page to go on.', 'openplug-backup' ),
		'button'  => '#openplug-none',
	);
	if ( $restores ) {
		$title = __( 'Restore in progress', 'openplug-backup' );
		$ask   = __( 'Stop the restore? The site goes back to how it was before.', 'openplug-backup' );
	} elseif ( $tries ) {
		$title = __( 'Trying a backup', 'openplug-backup' );
		$ask   = __( 'Stop? What was prepared is deleted. The site has not changed.', 'openplug-backup' );
	} elseif ( 'fetch' === $job['type'] ) {
		$title = __( 'Bringing a backup here', 'openplug-backup' );
		$ask   = __( 'Stop? What has arrived up to now will be deleted.', 'openplug-backup' );
	} else {
		$title = 'upload' === $job['type'] ? __( 'Upload in progress', 'openplug-backup' ) : __( 'Backup in progress', 'openplug-backup' );
		$ask   = 'upload' === $job['type'] ? __( 'Stop the upload?', 'openplug-backup' ) : __( 'Stop this backup? What has been copied up to now will be deleted.', 'openplug-backup' );
	}
	$intro = __( 'You can leave this page: the work goes on by itself, only more slowly.', 'openplug-backup' );
	if ( $restores && is_closed( $job ) ) {
		$intro .= ' ' . __( 'Visitors find the site closed until it finishes. Don\'t change anything in the dashboard: it would be lost.', 'openplug-backup' );
	}
	settings()->open_panel( $title, $intro );
	echo '<div class="openplug-body"><div data-openplug-job="' . esc_attr( wp_json_encode( $data ) ) . '">';
	echo '<p><progress max="100" value="' . (int) $now['progress'] . '" aria-label="' . esc_attr( $title ) . '"></progress></p><p role="status">' . esc_html( $now['message'] ) . '</p></div>';
	settings()->open_form( 'openplug_backup_cancel' );
	echo '<p><button type="submit" class="button" data-openplug-confirm="' . esc_attr( $ask ) . '" data-openplug-yes="' . esc_attr__( 'Stop', 'openplug-backup' ) . '">' . esc_html__( 'Stop', 'openplug-backup' ) . '</button></p></form></div>';
	settings()->close_panel();
}

/**
 * Asks whether a restored site with some errors stays, or goes back.
 *
 * @param array $job Job.
 */
function render_question( array $job ) {
	$pages = broken_pages( $job );
	settings()->open_panel( __( 'Does the restored site stay like this?', 'openplug-backup' ), isset( $job['note'] ) ? $job['note'] : '' );
	echo '<div class="openplug-body"><p>' . esc_html__( 'Open the site and look. If these pages were already broken before, or you can put them right, keep it. If not, go back: all that was there before the restore is still here.', 'openplug-backup' ) . '</p>';
	$lost = isset( $job['opened'] ) && is_lived_in( $job ) ? added_since( $job['opened'] ) : null;
	if ( $lost && ( $lost['new'] || $lost['changed'] ) ) {
		echo '<p><strong>' . esc_html__( 'The site is open, and something was written on it in the meantime.', 'openplug-backup' ) . '</strong> ' . esc_html__( 'If you go back it is not on the site any more: it stays in a backup of the database, made right before.', 'openplug-backup' ) . '</p>';
	}
	if ( $pages ) {
		echo '<ul class="ul-disc">';
		foreach ( $pages as $url ) {
			echo '<li><a href="' . esc_url( $url ) . '" target="_blank">' . esc_html( $url ) . '</a> (' . esc_html( page_says( $job['around'][ $url ] ) ) . ')</li>';
		}
		echo '</ul>';
	}
	echo '<p><a class="button button-primary" href="' . esc_url( home_url( '/' ) ) . '" target="_blank">' . esc_html__( 'Open the site', 'openplug-backup' ) . '</a> <a class="button" href="' . esc_url( action_url( 'answer', 'keep' ) ) . '" data-openplug-confirm="' . esc_attr__( 'Keep the restored site? What was there before is deleted from the server. The backup made before the restore stays in the list, if you made one.', 'openplug-backup' ) . '" data-openplug-yes="' . esc_attr__( 'Keep it', 'openplug-backup' ) . '">' . esc_html__( 'Keep the restored site', 'openplug-backup' ) . '</a> <a class="button" href="' . esc_url( action_url( 'answer', 'back' ) ) . '" data-openplug-confirm="' . esc_attr( going_back_text( $job ) ) . '" data-openplug-yes="' . esc_attr__( 'Go back', 'openplug-backup' ) . '">' . esc_html__( 'Go back to before', 'openplug-backup' ) . '</a></p></div>';
	settings()->close_panel();
}

/**
 * Offers, for a week after a restore, the way back to the site of before.
 */
function render_before() {
	$before = before_restore();
	if ( ! $before ) {
		return;
	}
	$copy = backup( $before['copy'] );
	$ask  = __( 'Put the site back as it was right before the restore?', 'openplug-backup' ) . ' ' . ( in_array( 'database', $copy['what'], true ) ? losses_text( $copy ) . ' ' : '' ) . __( 'First the site of now is backed up too, so you can change your mind again.', 'openplug-backup' );
	/* translators: 1: date of a backup, 2: time, such as "2 hours". */
	settings()->open_panel( __( 'Is everything in order after the restore?', 'openplug-backup' ), sprintf( __( 'You brought back the backup of %1$s, %2$s ago. Look at your site: if something is missing, go back to how it was.', 'openplug-backup' ), show_date( $before['day'] ), human_time_diff( $before['time'] ) ) );
	echo '<div class="openplug-body"><p><a class="button" href="' . esc_url( action_url( 'return', $copy['id'] ) ) . '" data-openplug-confirm="' . esc_attr( $ask ) . '" data-openplug-yes="' . esc_attr__( 'Go back', 'openplug-backup' ) . '">' . esc_html__( 'Go back to before the restore', 'openplug-backup' ) . '</a> <a class="button" href="' . esc_url( action_url( 'fine', '' ) ) . '">' . esc_html__( 'All in order', 'openplug-backup' ) . '</a></p></div>';
	settings()->close_panel();
}

/**
 * Says how the job that the page was following ended.
 */
function render_result() {
	// phpcs:ignore WordPress.Security.NonceVerification.Recommended
	$type = isset( $_GET['finished'] ) ? sanitize_key( $_GET['finished'] ) : '';
	$last = last();
	if ( restore_news() ) {
		print_restore_news(); // It stays until somebody has read it, also who was not looking.
		if ( 'restore' === $type ) {
			return;
		}
	}
	if ( ! isset( $last[ $type ] ) || $last[ $type ]['time'] < time() - HOUR_IN_SECONDS ) {
		return;
	}
	$good = array(
		'backup'  => place() ? __( 'Backup finished. It is read again now, and a copy goes to your storage.', 'openplug-backup' ) : __( 'Backup finished. Download a copy and keep it away from this server.', 'openplug-backup' ),
		'restore' => __( 'Restore finished. Open your site and check that everything is in order. If you still see old pages, empty the cache of your site.', 'openplug-backup' ),
		'try'     => __( 'This backup works: it can be restored. Your site has not changed.', 'openplug-backup' ),
		'upload'  => __( 'Backup uploaded. You can restore it from the list.', 'openplug-backup' ),
		'fetch'   => __( 'The backup is here, whole. You can restore it from the list.', 'openplug-backup' ),
	);
	$bad  = array(
		'backup'  => '' !== $last[ $type ]['id'] && backup( $last[ $type ]['id'] ) ? __( 'The backup is not whole.', 'openplug-backup' ) : __( 'The backup failed.', 'openplug-backup' ),
		'restore' => __( 'The restore failed.', 'openplug-backup' ),
		'try'     => __( 'This backup could not be prepared to the end. Your site has not changed.', 'openplug-backup' ),
		'upload'  => __( 'The backup was not uploaded.', 'openplug-backup' ),
		'fetch'   => __( 'The backup could not be brought here.', 'openplug-backup' ),
	);
	$backup = 'restore' === $type ? backup( $last[ $type ]['id'] ) : null;
	if ( $backup && 'moved' === $backup['origin'] ) {
		$good['restore'] = __( 'The site is here. Two last things: open Settings > Permalinks and press Save, so that this server knows the addresses of the pages, then look at your site.', 'openplug-backup' );
	}
	if ( $last[ $type ]['ok'] ) {
		// With something to say, it is not all in order.
		echo '<div class="notice notice-' . ( '' === $last[ $type ]['message'] || 'try' === $type ? 'success' : 'warning' ) . ' is-dismissible"><p>' . esc_html( trim( $good[ $type ] . ' ' . $last[ $type ]['message'] ) ) . '</p></div>';
	} else {
		echo '<div class="notice notice-error is-dismissible"><p><strong>' . esc_html( $bad[ $type ] ) . '</strong> ' . esc_html( $last[ $type ]['message'] ) . '</p></div>';
	}
}

/**
 * Says how the last restore went, with a button to say that it has been read.
 */
function print_restore_news() {
	$news = restore_news();
	echo '<div class="notice notice-' . ( $news['ok'] ? 'warning' : 'error' ) . '"><p><strong>' . esc_html( restore_title( $news ) ) . '</strong> ' . esc_html( $news['message'] ) . '</p><p><a class="button" href="' . esc_url( action_url( 'seen', '' ) ) . '">' . esc_html__( 'Hide this message', 'openplug-backup' ) . '</a></p></div>';
}

/**
 * How the backups are, for the top of the page and for Home. The first thing to do is the one that the
 * title is about.
 *
 * @return array state, title, text, number, label, todo.
 */
function overview() {
	$list     = backups();
	$problems = problems();
	$auto     = 'off' !== settings()->get( 'schedule' );
	$newest   = newest_whole( $list );
	$todo     = array();
	$now      = array(
		'state'  => 'good',
		'title'  => __( 'Your site is backed up', 'openplug-backup' ),
		'text'   => __( 'If something goes wrong, press Restore under one of the backups below.', 'openplug-backup' ),
		'number' => number_format_i18n( count( $list ) ),
		'label'  => _n( 'backup', 'backups', count( $list ), 'openplug-backup' ),
	);
	$make     = array(
		'url'    => action_url( 'now', '' ),
		'button' => __( 'Back up now', 'openplug-backup' ),
	);
	if ( settings()->needs_setup() ) {
		$todo[] = array(
			'state'  => 'warning',
			'title'  => __( 'This site is not protected yet', 'openplug-backup' ),
			'text'   => __( 'It takes one minute, and the first backup starts at once.', 'openplug-backup' ),
			'url'    => settings()->url(),
			'button' => __( 'Protect this site', 'openplug-backup' ),
		);
	} elseif ( job() ) {
		$now['state'] = 'off';
		$now['title'] = __( 'Working on a backup or a restore', 'openplug-backup' );
		$now['text']  = '';
	} else {
		foreach ( $problems as $problem ) {
			$todo[] = array( 'state' => 'bad' ) + $problem + array( 'button' => '' );
		}
		if ( ! $newest ) {
			$todo[] = array(
				'state' => $list ? 'warning' : 'bad',
				'title' => $list ? __( 'No backup of the whole site', 'openplug-backup' ) : __( 'No backup yet', 'openplug-backup' ),
				'text'  => $list ? __( 'Those in the list are damaged, or hold only a part of what you chose in the settings. Make a new one.', 'openplug-backup' ) : __( 'Make the first one now. It takes from a few seconds to some minutes, and your site stays online.', 'openplug-backup' ),
			) + $make;
		} elseif ( $newest['created'] < time() - 35 * DAY_IN_SECONDS ) {
			$todo[] = array(
				'state' => 'warning',
				'title' => __( 'Your last backup is more than a month old', 'openplug-backup' ),
				'text'  => __( 'What was added since then would be lost.', 'openplug-backup' ),
			) + $make;
		}
		if ( $list && is_mine( $list[0] ) && $list[0]['bad'] ) {
			$todo[] = array(
				'state' => 'bad',
				'title' => __( 'The last backup is damaged', 'openplug-backup' ),
				'text'  => damaged_text( $list[0] ),
			) + $make;
		}
		if ( '' !== care_trouble() ) {
			$todo[] = array(
				'state'  => 'warning',
				'title'  => __( 'The copies don\'t reach your storage', 'openplug-backup' ),
				'text'   => care_trouble(),
				'url'    => settings()->url( 'settings' ) . '#openplug-group-away',
				'button' => __( 'Open the settings', 'openplug-backup' ),
			);
		}
		if ( $newest && ! wants_cloud() ) {
			$safe = safe_away( $list );
			if ( ! $safe || $safe['created'] < time() - 35 * DAY_IN_SECONDS ) {
				$todo[] = array(
					'state'  => 'warning',
					'title'  => $safe ? __( 'The copy you have elsewhere is old', 'openplug-backup' ) : __( 'Your only copy is on this server', 'openplug-backup' ),
					'text'   => __( 'If the server breaks, or somebody gets into it, the site and its backups go together. Send each backup to a storage of yours by itself.', 'openplug-backup' ),
					'url'    => settings()->url( 'settings' ) . '#openplug-group-away',
					'button' => __( 'Choose the storage', 'openplug-backup' ),
				);
				$todo[] = array(
					'state'  => 'off',
					'title'  => __( 'Or download the last backup yourself', 'openplug-backup' ),
					'text'   => __( 'Keep the file on your computer or on a disk. Once a month is the least.', 'openplug-backup' ),
					'url'    => action_url( 'download', $newest['id'] ),
					'button' => __( 'Download it now', 'openplug-backup' ),
				);
			}
		}
		$tried = max( array_merge( array( 0 ), array_column( $list, 'tried' ) ) );
		if ( $newest && ! needs_move( $newest ) && $tried < time() - 180 * DAY_IN_SECONDS ) {
			$todo[] = array(
				'state'  => 'off',
				'title'  => $tried ? __( 'It is a while since you tried a backup', 'openplug-backup' ) : __( 'Find out whether your backup works', 'openplug-backup' ),
				'text'   => __( 'It is prepared as for a restore, checked and deleted. The site does not change. Twice a year is enough.', 'openplug-backup' ),
				'url'    => action_url( 'try', $newest['id'] ),
				'button' => __( 'Try the last backup', 'openplug-backup' ),
			);
		}
		if ( ! $auto ) {
			$todo[] = array(
				'state'  => 'warning',
				'title'  => __( 'Automatic backups are off', 'openplug-backup' ),
				'text'   => __( 'New backups are made only when you press the button.', 'openplug-backup' ),
				'url'    => settings()->url( 'settings' ) . '#openplug-group-auto',
				'button' => __( 'Turn them on', 'openplug-backup' ),
			);
		}
	}
	if ( $todo && 'off' !== $todo[0]['state'] ) {
		$now['state'] = $todo[0]['state'];
		$now['title'] = $todo[0]['title'];
		$now['text']  = $todo[0]['text'];
	}
	$now['todo'] = $todo;
	return $now;
}

/**
 * Prints whether the site is safe, and the button to make it so.
 *
 * @param array[] $backups Backups.
 */
function render_status( array $backups ) {
	$now     = overview();
	$first   = $now['todo'] && 'good' !== $now['state'] ? $now['todo'][0] : null;
	$planned = 'off' !== settings()->get( 'schedule' ) ? wp_next_scheduled( 'openplug_backup_start' ) : false;
	$newest  = newest_whole( $backups );
	$free    = free_space();
	$safe    = safe_away( $backups );
	$state   = $newest && $newest['checked'] ? __( 'Yes', 'openplug-backup' ) : __( 'Not yet', 'openplug-backup' );
	$facts   = array(
		/* translators: %s: time, such as "2 hours". */
		__( 'Last backup', 'openplug-backup' )           => $newest ? sprintf( __( '%s ago', 'openplug-backup' ), human_time_diff( $newest['created'] ) ) : __( 'None', 'openplug-backup' ),
		__( 'Read again and whole', 'openplug-backup' )  => $newest ? $state : __( 'None', 'openplug-backup' ),
		/* translators: %s: time, such as "2 hours". */
		__( 'Copy away from here', 'openplug-backup' )   => $safe ? sprintf( __( '%s ago', 'openplug-backup' ), human_time_diff( $safe['created'] ) ) : ( place() && $newest && '' === care_trouble() ? __( 'On its way', 'openplug-backup' ) : __( 'None', 'openplug-backup' ) ),
		__( 'Next automatic backup', 'openplug-backup' ) => $planned ? show_date( $planned ) : __( 'Not planned', 'openplug-backup' ),
		__( 'Space used', 'openplug-backup' )            => $backups ? size_format( space_used( $backups ), 1 ) : size_format( 0 ),
	);
	if ( $free ) {
		$facts[ __( 'Free on the server', 'openplug-backup' ) ] = size_format( $free, 1 );
	}
	$make = action_url( 'now', '' );
	settings()->status(
		$now['state'],
		$now['title'],
		esc_html( trim( $now['text'] . ' ' . outside() ) ),
		$facts,
		function () use ( $first, $make ) {
			$other = $first && ! empty( $first['url'] ) && $make !== $first['url'];
			if ( $other ) {
				echo '<a class="button button-primary" href="' . esc_url( $first['url'] ) . '">' . esc_html( $first['button'] ) . '</a> ';
			}
			echo '<a class="button' . ( $other ? '' : ' button-primary' ) . '" href="' . esc_url( $make ) . '">' . esc_html__( 'Back up now', 'openplug-backup' ) . '</a>';
		}
	);
	settings()->todo( $first ? array_slice( $now['todo'], 1 ) : $now['todo'] ); // The first one is above.
}

/**
 * Prints the last updates, each with its way back.
 */
function render_updates() {
	$list = can_undo() ? recent_updates() : array();
	if ( ! $list ) {
		return;
	}
	settings()->open_panel( __( 'Something wrong after an update?', 'openplug-backup' ), __( 'Go back to the version of before. Only that plugin or theme changes, the rest of the site stays as it is.', 'openplug-backup' ), false, 'openplug-updates' );
	echo '<ul class="openplug-todo">';
	foreach ( $list as $id => $entry ) {
		/* translators: 1: name of a plugin or theme, 2: version of now, 3: version of before. */
		$ask = sprintf( __( 'Take %1$s from version %2$s back to %3$s? Files added to its folder by hand may go away with version %2$s, which is kept for 30 days or until the next update: you can go back to it. If the new version changed its data, the old one may not understand them: in that case restore the database too, from a backup made before the update.', 'openplug-backup' ), $entry['name'], $entry['to'], $entry['from'] );
		/* translators: %s: version. */
		$button = sprintf( __( 'Go back to %s', 'openplug-backup' ), $entry['from'] );
		/* translators: 1: version of before, 2: version of now, 3: time, such as "2 hours". */
		$text = sprintf( __( 'From %1$s to %2$s, %3$s ago', 'openplug-backup' ), $entry['from'], $entry['to'], human_time_diff( $entry['time'] ) );
		if ( $entry['from'] === $entry['to'] ) {
			$button = __( 'Go back', 'openplug-backup' );
			/* translators: %s: time, such as "2 hours". */
			$text = sprintf( __( 'Brought back from a backup %s ago', 'openplug-backup' ), human_time_diff( $entry['time'] ) );
			/* translators: %s: name of a plugin or theme. */
			$ask = sprintf( __( 'Put %s back as it was before you brought it back from a backup?', 'openplug-backup' ), $entry['name'] );
		}
		echo '<li><div><strong>' . esc_html( $entry['name'] ) . '</strong><p>' . esc_html( $text ) . '</p></div>';
		echo '<a class="button" href="' . esc_url( action_url( 'undo', $id ) ) . '" data-openplug-confirm="' . esc_attr( $ask ) . '" data-openplug-yes="' . esc_attr( $button ) . '" aria-label="' . esc_attr( $entry['name'] . ': ' . $button ) . '">' . esc_html( $button ) . '</a></li>';
	}
	echo '</ul>';
	settings()->close_panel();
}

/**
 * Address of an action on one backup.
 *
 * @param string $action Action.
 * @param string $id     Backup ID.
 * @param array  $more   Other arguments.
 * @return string
 */
function action_url( $action, $id, array $more = array() ) {
	return wp_nonce_url( add_query_arg( array( 'action' => 'openplug_backup_' . $action, 'id' => $id ) + $more, admin_url( 'admin-post.php' ) ), 'openplug_backup_' . $action );
}

/**
 * Prints the backups.
 *
 * @param array[] $list Backups.
 */
function render_list( array $list ) {
	$names   = group_names();
	$origins = array(
		'auto'    => __( 'Automatic', 'openplug-backup' ),
		'restore' => __( 'Before a restore', 'openplug-backup' ),
		'upload'  => __( 'Uploaded', 'openplug-backup' ),
		'cloud'   => __( 'From your storage', 'openplug-backup' ),
		'site'    => __( 'From another site', 'openplug-backup' ),
		'moved'   => __( 'Adapted to this address', 'openplug-backup' ),
		'back'    => __( 'Before going back', 'openplug-backup' ),
	);
	$away    = away();
	$columns = array( __( 'Date', 'openplug-backup' ), __( 'Contents', 'openplug-backup' ), __( 'Size', 'openplug-backup' ) );
	echo '<h2 class="openplug-list-title">' . esc_html__( 'Your backups', 'openplug-backup' ) . '</h2>';
	if ( ! $list ) {
		settings()->nothing( __( 'Your backups will be listed here', 'openplug-backup' ), __( 'From here you will download them, or bring the site back to how it was.', 'openplug-backup' ) );
		return;
	}
	echo '<table class="wp-list-table widefat striped"><thead><tr><th scope="col" class="column-primary">' . esc_html( $columns[0] ) . '</th><th scope="col">' . esc_html( $columns[1] ) . '</th><th scope="col">' . esc_html( $columns[2] ) . '</th></tr></thead><tbody>';
	foreach ( $list as $backup ) {
		$date    = show_date( $backup['created'] );
		$missing = missing_parts( $backup );
		$what    = array_intersect_key( $names, array_flip( $backup['what'] ) );
		$actions = array();
		if ( ! $missing ) {
			$actions['restore']  = array( settings()->url( 'backups', array( 'restore' => $backup['id'] ) ), __( 'Restore', 'openplug-backup' ), '' );
			if ( ! needs_move( $backup ) || ! in_array( 'database', $backup['what'], true ) ) {
				$actions['try'] = array( action_url( 'try', $backup['id'] ), __( 'Try it', 'openplug-backup' ), __( 'Try this backup? It does everything a restore does, except changing the site: at the end you know whether it works. It takes some minutes, and for that time as much room as the site.', 'openplug-backup' ) );
			}
			$actions['download'] = array( action_url( 'download', $backup['id'] ), __( 'Download', 'openplug-backup' ), '' );
			if ( ! $backup['network'] && in_array( 'database', $backup['what'], true ) ) {
				$actions['move'] = array( action_url( 'code', $backup['id'] ), __( 'Move', 'openplug-backup' ), __( 'Move this site to another address? You get a code to paste on the new site. For one day, who has it can take this backup.', 'openplug-backup' ) );
			}
			$actions['keep']     = array( action_url( 'keep', $backup['id'], array( 'on' => $backup['kept'] ? 0 : 1 ) ), $backup['kept'] ? __( 'Don\'t keep forever', 'openplug-backup' ) : __( 'Always keep', 'openplug-backup' ), '' );
		}
		/* translators: %s: date of the backup. */
		$actions['delete'] = array( action_url( 'delete', $backup['id'] ), __( 'Delete', 'openplug-backup' ), sprintf( __( 'Delete the backup of %s? It cannot be brought back.', 'openplug-backup' ), $date ) );

		echo '<tr><td class="column-primary has-row-actions"><strong>' . esc_html( $date ) . '</strong>';
		if ( isset( $origins[ $backup['origin'] ] ) ) {
			echo '<span class="openplug-tag">' . esc_html( $origins[ $backup['origin'] ] ) . '</span>';
		}
		if ( $backup['kept'] ) {
			echo '<span class="openplug-tag">' . esc_html__( 'Always kept', 'openplug-backup' ) . '</span>';
		}
		if ( ! empty( $away[ $backup['id'] ]['whole'] ) && empty( $away[ $backup['id'] ]['gone'] ) ) {
			echo '<span class="openplug-tag">' . esc_html__( 'Also in your storage', 'openplug-backup' ) . '</span>';
		}
		echo '<div class="row-actions visible">';
		$links = array();
		foreach ( $actions as $name => $action ) {
			$links[] = '<span class="' . esc_attr( $name ) . '"><a href="' . esc_url( $action[0] ) . '"' . ( 'delete' === $name ? ' class="submitdelete"' : '' ) . ( $action[2] ? ' data-openplug-confirm="' . esc_attr( $action[2] ) . '" data-openplug-yes="' . esc_attr( $action[1] ) . '"' : '' ) . ' aria-label="' . esc_attr( $action[1] . ': ' . $date ) . '">' . esc_html( $action[1] ) . '</a></span>';
		}
		echo implode( ' | ', $links ) . '</div><button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'openplug-backup' ) . '</span></button></td>'; // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped above.

		echo '<td data-colname="' . esc_attr( $columns[1] ) . '">' . esc_html( count( $what ) === count( $names ) ? __( 'Everything', 'openplug-backup' ) : implode( ', ', $what ) );
		if ( untrailingslashit( $backup['url'] ) !== untrailingslashit( get_option( 'home' ) ) ) {
			/* translators: %s: address of a site. */
			echo '<br>' . esc_html( sprintf( __( 'From another address: %s', 'openplug-backup' ), $backup['url'] ) );
		}
		if ( $missing ) {
			/* translators: %s: file names. */
			echo '<br><span class="error-message">' . esc_html( sprintf( __( 'Damaged. Missing or not whole: %s', 'openplug-backup' ), implode( ', ', $missing ) ) ) . '</span>';
		}
		if ( ! $missing && $backup['checked'] ) {
			/* translators: %s: date and time. */
			echo '<br><span class="description">' . esc_html( sprintf( __( 'Read again on %s: whole', 'openplug-backup' ), show_date( $backup['checked'] ) ) ) . '</span>';
		}
		if ( ! $missing && $backup['tried'] ) {
			/* translators: %s: date and time. */
			echo '<br><span class="description">' . esc_html( sprintf( __( 'Tried on %s: it can be restored', 'openplug-backup' ), show_date( $backup['tried'] ) ) ) . '</span>';
		}
		if ( $backup['left_all'] ) {
			/* translators: %s: number of files. */
			echo '<details><summary>' . esc_html( sprintf( _n( '%s item could not be read', '%s items could not be read', $backup['left_all'], 'openplug-backup' ), number_format_i18n( $backup['left_all'] ) ) ) . '</summary><code>' . implode( '</code><br><code>', array_map( 'esc_html', array_slice( $backup['left'], 0, 20 ) ) ) . '</code>' . ( $backup['left_all'] > 20 ? '<br>…' : '' ) . '</details>';
		}
		if ( $backup['apart'] ) {
			/* translators: %s: number of tables. */
			echo '<details><summary>' . esc_html( sprintf( _n( '%s table was not copied', '%s tables were not copied', count( $backup['apart'] ), 'openplug-backup' ), number_format_i18n( count( $backup['apart'] ) ) ) ) . '</summary>' . esc_html__( 'They belong to another WordPress in the same database, are counters that only some databases have, or have a name that a backup cannot hold.', 'openplug-backup' ) . '<br><code>' . implode( '</code><br><code>', array_map( 'esc_html', $backup['apart'] ) ) . '</code></details>';
		}
		if ( $backup['loose'] ) {
			/* translators: %s: names of tables. */
			echo '<br>' . esc_html( sprintf( __( 'These tables changed while they were being copied, and some rows may be missing: %s', 'openplug-backup' ), implode( ', ', $backup['loose'] ) ) );
		}
		echo '</td><td data-colname="' . esc_attr( $columns[2] ) . '">' . esc_html( size_format( $backup['size'], 1 ) );
		if ( $backup['same'] ) {
			/* translators: %s: size. */
			echo '<br><span class="description">' . esc_html( sprintf( __( '%s of it had not changed, and took no more room', 'openplug-backup' ), size_format( $backup['same'], 1 ) ) ) . '</span>';
		}
		/* translators: %s: number of files. */
		echo '<details><summary>' . esc_html( sprintf( _n( '%s file', '%s files', count( $backup['parts'] ), 'openplug-backup' ), number_format_i18n( count( $backup['parts'] ) ) ) ) . '</summary>';
		foreach ( $backup['parts'] as $part => $size ) {
			// One by one they would leave open.
			echo settings()->get( 'locked' ) ? esc_html( $part ) : '<a href="' . esc_url( action_url( 'download', $backup['id'], array( 'part' => $part ) ) ) . '">' . esc_html( $part ) . '</a>';
			echo ' (' . esc_html( size_format( $size ) ) . ')<br>';
		}
		echo '</details></td></tr>';
	}
	/* translators: %s: path of a folder. */
	echo '</tbody></table><p class="description">' . wp_kses_post( sprintf( __( 'They are in %s', 'openplug-backup' ), '<code>' . esc_html( folder() ) . '</code>' ) ) . '</p>';
}

/**
 * Prints the form that brings back a downloaded backup.
 */
function render_upload() {
	wp_enqueue_script( 'openplug-backup-upload', plugins_url( 'includes/upload.js', __DIR__ ), array(), VERSION, true );
	$data = array(
		'url'     => admin_url( 'admin-ajax.php' ),
		'nonce'   => wp_create_nonce( 'openplug_backup_upload' ),
		// Below the limit of the server, with some room for the rest of the request.
		'size'    => (int) max( 100 * KB_IN_BYTES, min( 8 * MB_IN_BYTES, wp_max_upload_size() ) * 0.9 ),
		'sending' => __( 'Uploading. Keep this page open.', 'openplug-backup' ),
		'stopped' => __( 'The connection dropped. Try again.', 'openplug-backup' ),
	);
	echo '<div class="openplug-body" data-openplug-upload="' . esc_attr( wp_json_encode( $data ) ) . '"><h3>' . esc_html__( 'From a file', 'openplug-backup' ) . '</h3><p><label for="openplug-upload-file">' . esc_html__( 'The ZIP file that you downloaded from the page of the backups', 'openplug-backup' ) . '</label></p>';
	echo '<p><input type="file" id="openplug-upload-file" accept=".zip"> <button type="button" class="button" disabled>' . esc_html__( 'Upload', 'openplug-backup' ) . '</button></p>';
	echo '<p><progress max="100" value="0" hidden aria-label="' . esc_attr__( 'Upload', 'openplug-backup' ) . '"></progress></p><p role="status"></p></div>';
}

/**
 * Offers the file that repairs a site that does not open.
 */
function render_rescue() {
	settings()->open_panel( __( 'If one day the site does not open', 'openplug-backup' ), __( 'Without the dashboard you could not press Restore. This file does it for you.', 'openplug-backup' ), true, 'openplug-rescue' );
	echo '<div class="openplug-body"><ol><li>' . esc_html__( 'Download the file and keep it on your computer. You can also do it now, before you need it.', 'openplug-backup' ) . '</li><li>' . wp_kses_post( __( 'The day the site does not open, upload it with the file manager of your hosting in the folder of WordPress, where <code>wp-config.php</code> is.', 'openplug-backup' ) ) . '</li><li>' . esc_html( sprintf( /* translators: %s: address of a file. */ __( 'Open it in the browser: its address is %s, with the whole name of the file. From there you go back from an update, or restore a backup.', 'openplug-backup' ), site_url( '/openplug-rescue-….php' ) ) ) . '</li></ol>';
	echo '<p>' . esc_html__( 'Its name is its key: show it to nobody. Once uploaded it works for one day, then deletes itself.', 'openplug-backup' ) . '</p><p><a class="button" href="' . esc_url( action_url( 'rescue', '' ) ) . '">' . esc_html__( 'Download the rescue file', 'openplug-backup' ) . '</a></p></div>';
	settings()->close_panel( true );
}

/**
 * Sends the rescue file, with a name that nobody can guess.
 */
function handle_rescue() {
	settings()->verify( 'openplug_backup_rescue' );
	$file = __DIR__ . '/rescue-page.php';
	start_download( 'openplug-rescue-' . bin2hex( random_bytes( 16 ) ) . '.php', filesize( $file ) );
	send_file( $file );
	exit;
}

/**
 * Asks what to restore.
 *
 * @param array $backup Backup.
 */
function render_restore( array $backup ) {
	$moves   = in_array( 'database', $backup['what'], true ) && needs_move( $backup );
	$problem = $moves ? move_problem( $backup ) : '';
	$texts   = array(
		'database' => __( 'Pages, posts, orders, users and settings go back to that day. What was added later is lost. You may have to log in again, with the password of that day.', 'openplug-backup' ),
		'uploads'  => __( 'Images and files go back to how they were. Those added later stay.', 'openplug-backup' ),
		'plugins'  => __( 'Go back exactly to the versions of that day, without files added to them later. Plugins added later stay.', 'openplug-backup' ),
		'themes'   => __( 'Go back exactly to the versions of that day, without files added to them later. Themes added later stay.', 'openplug-backup' ),
		'others'   => __( 'The rest of wp-content, such as translations.', 'openplug-backup' ),
	);
	$lost    = in_array( 'database', $backup['what'], true ) && ! $moves ? losses_text( $backup ) : '';
	if ( '' !== $lost ) {
		$texts['database'] = $lost . ' ' . __( 'If only the look or a plugin is broken, leave this off and lose nothing. You may have to log in again, with the password of that day.', 'openplug-backup' );
	}
	if ( $moves && ! $problem ) {
		/* translators: 1: address of the other site, 2: address of this site. */
		$texts['database'] = sprintf( __( 'It is of %1$s: its addresses become those of %2$s while it is restored. All that this site has now is replaced. Then log in with a user and a password of the other site.', 'openplug-backup' ), $backup['url'], home_url() );
	}
	/* translators: %s: date of the backup. */
	settings()->open_panel( sprintf( __( 'Restore the backup of %s', 'openplug-backup' ), show_date( $backup['created'] ) ), __( 'Your site goes back to how it was. If it does not work at the end, it is put back by itself.', 'openplug-backup' ) );
	settings()->open_form( 'openplug_backup_restore' );
	echo '<input type="hidden" name="id" value="' . esc_attr( $backup['id'] ) . '"><table class="form-table" role="presentation"><tr><th scope="row">' . esc_html__( 'What to restore', 'openplug-backup' ) . '</th><td><fieldset><legend class="screen-reader-text">' . esc_html__( 'What to restore', 'openplug-backup' ) . '</legend>';
	foreach ( array_intersect_key( group_names(), array_flip( $backup['what'] ) ) as $group => $name ) {
		$off = 'database' === $group && $problem;
		printf(
			'<label><input type="checkbox" name="what[]" value="%s"%s> %s<span class="description">%s</span></label><br>',
			esc_attr( $group ),
			$off ? ' disabled' : ' checked',
			esc_html( $name ),
			esc_html( $off ? $problem : $texts[ $group ] )
		);
	}
	echo '</fieldset></td></tr><tr><th scope="row">' . esc_html__( 'A way back', 'openplug-backup' ) . '</th><td><label><input type="checkbox" name="save" value="1" checked> ' . esc_html__( 'First, back up the site as it is now', 'openplug-backup' ) . '</label><p class="description">' . esc_html__( 'If the result is not what you expected, for a week one button puts the site back as it is now.', 'openplug-backup' ) . '</p></td></tr>';
	if ( in_array( 'database', $backup['what'], true ) && ! $problem ) {
		echo '<tr><th scope="row">' . esc_html__( 'Visitors', 'openplug-backup' ) . '</th><td><label><input type="checkbox" name="close" value="1" checked> ' . esc_html__( 'Close the site while the database is restored', 'openplug-backup' ) . '</label><p class="description">' . esc_html__( 'They find a page that says to come back in a moment. If you leave it open, orders and messages that arrive in those minutes are lost.', 'openplug-backup' ) . '</p></td></tr>';
	}
	if ( needs_rescue( $backup['what'] ) && ! can_rescue() ) {
		echo '<tr><th scope="row">' . esc_html__( 'If the server stops', 'openplug-backup' ) . '</th><td><p>' . esc_html( no_rescue() ) . '</p><label><input type="checkbox" name="risk" value="1"> ' . esc_html__( 'Restore all the same, without that file', 'openplug-backup' ) . '</label><p class="description">' . esc_html__( 'If the server stops while plugins and database change, the site may stay closed until somebody repairs it by hand.', 'openplug-backup' ) . '</p></td></tr>';
	}
	echo '</table>';
	echo '<div class="openplug-body"><p>';
	submit_button( __( 'Restore this backup', 'openplug-backup' ), 'primary', 'submit', false );
	echo ' <a class="button" href="' . esc_url( settings()->url( 'backups' ) ) . '">' . esc_html__( 'Cancel', 'openplug-backup' ) . '</a></p></div></form>';
	settings()->close_panel();
	render_one( $backup );
}

/**
 * The job, for who has its key. The key stands for the session, which a restore may end.
 *
 * @return array|null Null when there is no job. Who has another key is sent away.
 */
function asked_job() {
	$job = job();
	// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only compared. Anybody can call this, and cleaning a very long text takes minutes.
	$key = isset( $_POST['_ajax_nonce'] ) && is_string( $_POST['_ajax_nonce'] ) ? $_POST['_ajax_nonce'] : '';
	if ( $job && ! hash_equals( $job['token'], $key ) ) {
		wp_send_json_error( array( 'done' => false, 'progress' => 0, 'message' => __( 'Reload the page to go on.', 'openplug-backup' ) ), 403 );
	}
	return $job;
}

/**
 * What to say to a page whose job is not there any more: another request, such as a visit, finished it. It may have failed.
 *
 * @return array See report().
 */
function how_it_ended() {
	// phpcs:ignore WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Only compared.
	$token = isset( $_POST['_ajax_nonce'] ) && is_string( $_POST['_ajax_nonce'] ) ? substr( $_POST['_ajax_nonce'], 0, 99 ) : '';
	for ( $i = 0; $i < 10; $i++ ) {
		$i && usleep( 300000 );
		$free = turn(); // Whoever is finishing it may still have to write how it went.
		wp_cache_delete( 'openplug_backup_last', 'options' );
		foreach ( array( 'restore', 'try', 'backup', 'upload', 'fetch' ) as $type ) { // The backup made before a restore has the same token.
			$end = isset( last()[ $type ] ) ? last()[ $type ] : array();
			if ( ! empty( $end['key'] ) && hash_equals( $end['key'], md5( $token ) ) ) {
				return ( $end['ok'] ? array() : array(
					'error'   => $end['message'],
					'message' => $end['message'],
				) ) + report( null, true );
			}
		}
		if ( is_resource( $free ) || is_wp_error( $free ) ) {
			break;
		}
	}
	return array( 'message' => __( 'It has ended. Open the page of the backups to see how it went.', 'openplug-backup' ) ) + report( null, true );
}

/**
 * One step, asked by the page.
 */
function ajax_step() {
	if ( ! asked_job() ) {
		$result = how_it_ended();
		$result['done'] && ! isset( $result['error'] ) ? wp_send_json_success( $result ) : wp_send_json_error( $result );
	}
	$result = step();
	if ( isset( $result['error'] ) || ! empty( $result['waits'] ) ) { // The page leaves on the screen what it says, and stops asking.
		wp_send_json_error( $result );
	}
	wp_send_json_success( $result );
}

/**
 * Answers to a restore that asks whether the site works. See ask().
 */
function ajax_check() {
	$job = asked_job();
	if ( ! $job ) {
		wp_send_json_error( null, 404 );
	}
	forget_old_code(); // As rescue() does, where its file could not be written.
	wp_send_json_success( answer( $job ) );
}

/**
 * Receives a piece of a backup.
 */
function ajax_upload() {
	check_ajax_referer( 'openplug_backup_upload' );
	if ( ! can_upload() ) {
		wp_send_json_error( array( 'message' => __( 'You are not allowed to do this.', 'openplug-backup' ) ), 403 );
	}
	// phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- Path given by PHP, checked by is_uploaded_file().
	$piece  = isset( $_FILES['piece']['tmp_name'] ) && is_string( $_FILES['piece']['tmp_name'] ) ? $_FILES['piece']['tmp_name'] : '';
	$offset = isset( $_POST['offset'] ) ? absint( $_POST['offset'] ) : 0;
	$total  = isset( $_POST['total'] ) ? absint( $_POST['total'] ) : 0;
	if ( '' === $piece || ! $total || ! is_uploaded_file( $piece ) ) {
		wp_send_json_error( array( 'message' => __( 'The server refused a piece of the file. Its upload limit may be too low.', 'openplug-backup' ) ), 400 );
	}
	$job = job();
	if ( $job && 'upload' === $job['type'] ) { // The answer to the last piece was lost.
		wp_send_json_success( array( 'received' => $total, 'go' => settings()->url( 'backups' ) ) );
	}
	$received = receive( $piece, $offset, $total );
	$started  = ! is_wp_error( $received ) && $received === $total ? start_unpack() : null;
	if ( is_wp_error( $started ) && 'password' === $started->get_error_code() ) { // It is all here: the page asks for its password.
		wp_send_json_success(
			array(
				'received' => $received,
				'go'       => settings()->url( 'backups' ) . '#openplug-closed',
			)
		);
	}
	foreach ( array( $received, $started ) as $result ) {
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ) );
		}
	}
	wp_send_json_success(
		array(
			'received' => $received,
			'go'       => $started ? settings()->url( 'backups' ) : '',
		)
	);
}

/**
 * Goes back to the list, with an error if there is one.
 *
 * @param true|\WP_Error $result Result.
 */
function back( $result ) {
	is_wp_error( $result ) ? settings()->finish( 'backups', $result->get_error_message(), 'error' ) : settings()->finish( 'backups' );
}

/**
 * Starts a backup from the button.
 */
function handle_now() {
	settings()->verify( 'openplug_backup_now' );
	back( start_backup() );
}

/**
 * Starts a restore.
 */
function handle_restore() {
	settings()->verify( 'openplug_backup_restore' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$id    = isset( $_POST['id'] ) ? sanitize_key( $_POST['id'] ) : '';
	$what  = isset( $_POST['what'] ) ? array_map( 'sanitize_key', (array) $_POST['what'] ) : array();
	$save  = ! empty( $_POST['save'] );
	$risk  = ! empty( $_POST['risk'] );
	$close = ! empty( $_POST['close'] );
	// phpcs:enable
	$backup = backup( $id );
	back( $backup && in_array( 'database', $what, true ) && needs_move( $backup ) ? start_move( $id, $what, $save, $risk, $close ) : start_restore( $id, $what, $save, $risk, $close ) );
}

/**
 * Tries a backup.
 */
function handle_try() {
	settings()->verify( 'openplug_backup_try' );
	back( start_try( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
}

/**
 * Keeps the restored site, or goes back, when it asked.
 */
function handle_answer() {
	settings()->verify( 'openplug_backup_answer' );
	$said = answer_restore( isset( $_GET['id'] ) && 'keep' === $_GET['id'] ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( is_wp_error( $said ) ) {
		back( $said );
	}
	hide_restore_news(); // Who answered has just read it.
	settings()->finish( 'backups', $said, 'info' );
}

/**
 * Goes back to the site of before the last restore.
 */
function handle_return() {
	settings()->verify( 'openplug_backup_return' );
	back( return_restore( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' ) ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
}

/**
 * Hides the question about the last restore. The backup made before it stays in the list.
 */
function handle_fine() {
	settings()->verify( 'openplug_backup_fine' );
	is_file( state_file( 'before' ) ) && wp_delete_file( state_file( 'before' ) );
	settings()->finish( 'backups' );
}

/**
 * Stops the job.
 */
function handle_cancel() {
	settings()->verify( 'openplug_backup_cancel' );
	$job    = job();
	$result = stop( microtime( true ) + 10 );
	if ( $job && '' === $result ) {
		settings()->finish( 'backups', __( 'It had already finished.', 'openplug-backup' ), 'info' ); // Too late to stop it.
	}
	if ( $job && null !== $result && 'restore' === $job['type'] && empty( $job['try'] ) ) {
		if ( empty( last()['restore']['back'] ) ) {
			settings()->finish( 'backups' ); // Something was left behind: the page says it until it is read.
		}
		hide_restore_news();
		settings()->finish( 'backups', $result, 'info' );
	}
	if ( $job && null !== $result ) {
		settings()->finish( 'backups', __( 'Stopped. Nothing on the site has changed.', 'openplug-backup' ), 'info' );
	}
	settings()->finish( 'backups' ); // If there is more to put back, the page shows how far it is.
}

/**
 * Hides how the last restore went, once somebody has read it.
 */
function handle_seen() {
	settings()->verify( 'openplug_backup_seen' );
	hide_restore_news();
	settings()->finish( 'backups' );
}

/**
 * Brings back one plugin or theme from a backup.
 */
function handle_one() {
	settings()->verify( 'openplug_backup_one' );
	if ( ! can_undo() || ! wp_is_file_mod_allowed( 'openplug_backup_undo' ) ) {
		back( new \WP_Error( 'no', __( 'This site does not allow to change plugins and themes from the dashboard.', 'openplug-backup' ) ) );
	}
	if ( job() ) {
		back( busy() );
	}
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$done = restore_one( isset( $_POST['id'] ) ? sanitize_key( $_POST['id'] ) : '', isset( $_POST['one'] ) ? sanitize_text_field( wp_unslash( $_POST['one'] ) ) : '' );
	// phpcs:enable
	if ( is_wp_error( $done ) ) {
		back( $done );
	}
	History::way();
	settings()->finish( 'backups', $done );
}

/**
 * Goes back from an update.
 */
function handle_undo() {
	settings()->verify( 'openplug_backup_undo' );
	if ( ! can_undo() || ! wp_is_file_mod_allowed( 'openplug_backup_undo' ) ) {
		back( new \WP_Error( 'no', __( 'This site does not allow to change plugins and themes from the dashboard.', 'openplug-backup' ) ) );
	}
	if ( job() ) {
		back( busy() );
	}
	$done = undo_update( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( is_wp_error( $done ) ) {
		back( $done );
	}
	History::way();
	settings()->finish( 'backups', $done );
}

/**
 * Deletes a backup.
 */
function handle_delete() {
	settings()->verify( 'openplug_backup_delete' );
	if ( job() ) {
		settings()->finish( 'backups', __( 'Another backup or restore is running. Wait until it finishes.', 'openplug-backup' ), 'error' );
	}
	delete_backup( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	History::way();
	settings()->finish( 'backups', __( 'Backup deleted.', 'openplug-backup' ) );
}

/**
 * Marks a backup to stay, or not.
 *
 * @param array|null $backup Backup.
 * @param bool       $keep   Whether it stays until somebody deletes it.
 * @return true|\WP_Error
 */
function keep_backup( $backup, $keep ) {
	if ( ! $backup ) {
		return new \WP_Error( 'missing', __( 'This backup is not there any more.', 'openplug-backup' ) );
	}
	try {
		write_json( folder() . "/{$backup['id']}/manifest.json", array( 'kept' => $keep ) + $backup );
	} catch ( \Exception $error ) {
		return new \WP_Error( 'disk', wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
	}
	return true;
}

/**
 * Handles the button that marks a backup to stay, or not.
 */
function handle_keep() {
	settings()->verify( 'openplug_backup_keep' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$backup = backup( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' );
	$keep   = ! empty( $_GET['on'] );
	// phpcs:enable
	$done = keep_backup( $backup, $keep );
	if ( is_wp_error( $done ) ) {
		settings()->finish( 'backups', $done->get_error_message(), 'error' );
	}
	History::way( 'openplug-backup/keep-backup', array( 'id' => $backup['id'], 'keep' => ! $keep ), array(), array( 'backup-' . $backup['id'] => '' ) );
	settings()->finish( 'backups', $keep ? __( 'This backup stays until you delete it.', 'openplug-backup' ) : __( 'This backup will be deleted when newer ones take its place.', 'openplug-backup' ) );
}

/**
 * Sends a backup, or one of its files.
 */
function handle_download() {
	settings()->verify( 'openplug_backup_download' );
	// phpcs:disable WordPress.Security.NonceVerification -- Checked by verify().
	$backup = backup( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' );
	$part   = isset( $_GET['part'] ) ? sanitize_text_field( wp_unslash( $_GET['part'] ) ) : ''; // Only the names in the manifest are accepted, right below.
	// phpcs:enable
	if ( ! $backup || missing_parts( $backup ) || ( '' !== $part && ! isset( $backup['parts'][ $part ] ) ) ) {
		wp_die( esc_html__( 'This file is not there any more.', 'openplug-backup' ), '', array( 'response' => 404 ) );
	}
	if ( '' === $part ) {
		try {
			send_backup( $backup, lock_password() );
		} catch ( \Exception $error ) {
			back( new \WP_Error( 'lock', wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) ) );
		}
		update_manifest( $backup['id'], array( 'taken' => time() ) ); // If who asked for it had gone away, we would not be here.
	} elseif ( settings()->get( 'locked' ) ) {
		back( new \WP_Error( 'lock', __( 'Copies leave this server closed with a password: download the whole backup.', 'openplug-backup' ) ) );
	} else {
		start_download( substr( $backup['id'], 0, 17 ) . '-' . $part, $backup['parts'][ $part ] );
		send_file( folder() . "/{$backup['id']}/$part" );
	}
	exit;
}
