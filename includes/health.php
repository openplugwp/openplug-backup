<?php
/**
 * Says when backups are not being made, before somebody needs one.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_action( 'init', __NAMESPACE__ . '\\upgrade' );
add_action( 'admin_notices', __NAMESPACE__ . '\\print_notice' );
add_filter( 'site_status_tests', __NAMESPACE__ . '\\add_health_test' );
add_filter( 'openplug_weekly', __NAMESPACE__ . '\\weekly' );

/**
 * Capability needed. A backup holds everything, so in a network it takes a network administrator, on
 * the main site: files and database are the same for all the sites.
 *
 * @return string
 */
function capability() {
	if ( ! is_multisite() ) {
		return 'manage_options';
	}
	return is_main_site() ? 'manage_network_options' : 'do_not_allow';
}

/**
 * Names of the groups.
 *
 * @return array
 */
function group_names() {
	return array(
		'database' => __( 'Database', 'openplug-backup' ),
		'uploads'  => __( 'Media', 'openplug-backup' ),
		'plugins'  => __( 'Plugins', 'openplug-backup' ),
		'themes'   => __( 'Themes', 'openplug-backup' ),
		'others'   => __( 'Other files', 'openplug-backup' ),
	);
}

/**
 * Address of the page. Works outside the dashboard too, unlike that of the settings.
 *
 * @param string $tab Tab.
 * @return string
 */
function page_url( $tab = 'backups' ) {
	return admin_url( 'admin.php?page=openplug-backup&tab=' . $tab );
}

/**
 * Settings and plans of earlier versions. Also from scheduled tasks: after an automatic update, days may
 * pass before somebody opens the dashboard.
 */
function upgrade() {
	if ( ( ! is_admin() && ! wp_doing_cron() ) || ! is_main_site() ) {
		return;
	}
	check_one();
	$saved = get_option( 'openplug_backup' );
	if ( is_array( $saved ) && $saved && ! isset( $saved['tell'] ) ) {
		// It used to be that an address meant a message after every backup, and no address meant none.
		update_option( 'openplug_backup', array( 'tell' => empty( $saved['email'] ) ? 'never' : 'always' ) + $saved );
	}
	// Also when the plan was lost, or was a repeating event of an earlier version.
	$event = wp_get_scheduled_event( 'openplug_backup_start' );
	if ( 'off' !== settings()->get( 'schedule' ) && ( ! $event || $event->schedule ) ) {
		plan();
	}
	// After a restore, the plan is that of the day of the backup.
	if ( ! wp_next_scheduled( 'openplug_backup_care' ) && is_dir( folder() ) ) {
		plan_care( HOUR_IN_SECONDS );
	}
	// WordPress may lose a task when it plans two at the same moment. The work would stay halfway.
	if ( ! wp_next_scheduled( 'openplug_backup_step' ) && job() ) {
		wp_schedule_single_event( time() + MINUTE_IN_SECONDS, 'openplug_backup_step' );
	}
}

/**
 * How often a site like this one should be copied: a shop gets orders every day.
 *
 * @return string daily or weekly.
 */
function recommended_schedule() {
	return class_exists( 'WooCommerce' ) || post_type_exists( 'product' ) || is_multisite() ? 'daily' : 'weekly';
}

/**
 * Something wrong, with the button that solves it.
 *
 * @param string $title  In a few words.
 * @param string $text   What happened and what to do. Plain text.
 * @param string $url    Where the button leads. Empty when it can't be solved from here.
 * @param string $button Its text.
 * @return array
 */
function problem( $title, $text, $url = '', $button = '' ) {
	return array(
		'title'  => $title,
		'text'   => $text,
		'url'    => $url,
		'button' => $button,
	);
}

/**
 * What stands in the way of backups, most serious first.
 *
 * @return array[] See problem().
 */
function problems() {
	$problems = array();
	$settings = __( 'Open the settings', 'openplug-backup' );
	if ( ! class_exists( 'ZipArchive' ) ) {
		$problems[] = problem( __( 'No backup can be made', 'openplug-backup' ), __( 'Your hosting lacks the PHP zip extension, needed to copy files. Ask them to turn it on.', 'openplug-backup' ) );
	}
	if ( ! wp_is_writable( is_dir( folder() ) ? folder() : dirname( folder() ) ) ) {
		$problems[] = problem( __( 'No backup can be made', 'openplug-backup' ), __( 'The backup folder cannot be written. Check its permissions, or choose another one.', 'openplug-backup' ), page_url( 'settings' ) . '#openplug-group-advanced', $settings );
	}
	$job = job();
	if ( ! empty( $job['stuck'] ) ) {
		$problems[] = problem( __( 'A restore did not finish', 'openplug-backup' ), stuck_message( $job ) );
	}
	foreach ( aside() as $path ) {
		/* translators: %s: path of a folder. */
		$problems[] = problem( __( 'A restore did not finish', 'openplug-backup' ), sprintf( __( 'A restore stopped, and some files could not be put back as they were. Those of before are in %s. If something is lacking, copy it back from there. Then delete that folder.', 'openplug-backup' ), $path ) );
	}
	if ( '' !== forgotten_tables() ) {
		$problems[] = problem( __( 'A restore did not finish', 'openplug-backup' ), forgotten_tables() );
	}
	$last = last();
	if ( isset( $last['backup'] ) && ! $last['backup']['ok'] ) {
		$whole      = '' !== $last['backup']['id'] && backup( $last['backup']['id'] );
		$problems[] = problem( $whole ? __( 'The last backup is not whole', 'openplug-backup' ) : __( 'The last backup failed', 'openplug-backup' ), $last['backup']['message'] );
	}
	$next = wp_next_scheduled( 'openplug_backup_start' );
	if ( 'off' !== settings()->get( 'schedule' ) && $next && $next < time() - 6 * HOUR_IN_SECONDS ) {
		/* translators: %s: date and time. */
		$problems[] = problem( __( 'Automatic backups do not start', 'openplug-backup' ), sprintf( __( 'WordPress has not started the backup planned for %s. Its scheduled tasks are not running: ask your hosting to call wp-cron.php regularly.', 'openplug-backup' ), show_date( $next ) ) );
	}
	return $problems;
}

/**
 * How the last restore went, when there is something to say that nobody has read yet: it can end with the
 * page closed.
 *
 * @return array|null See remember().
 */
function restore_news() {
	$last = last();
	$news = isset( $last['restore'] ) ? $last['restore'] : null;
	return ! $news || ! empty( $news['seen'] ) || ( $news['ok'] && '' === $news['message'] ) ? null : $news;
}

/**
 * Title of that news.
 *
 * @param array $news See restore_news().
 * @return string
 */
function restore_title( array $news ) {
	/* translators: %s: date and time. */
	return sprintf( $news['ok'] ? __( 'The restore of %s finished, with something to know.', 'openplug-backup' ) : __( 'The restore of %s failed.', 'openplug-backup' ), show_date( $news['time'] ) );
}

/**
 * Hides that news.
 */
function hide_restore_news() {
	$last = last();
	if ( isset( $last['restore'] ) ) {
		$last['restore']['seen'] = true;
		update_option( 'openplug_backup_last', $last, false );
	}
}

/**
 * What to say of tables of before that nobody could put back, and that are still in the database.
 *
 * @return string Nothing when there are none.
 */
function forgotten_tables() {
	$last = last();
	if ( empty( $last['restore'] ) || $last['restore']['ok'] || job() ) {
		return ''; // Only a restore that failed leaves them.
	}
	try {
		$old = find_temporary( 'old' );
	} catch ( \Exception $error ) {
		return '';
	}
	/* translators: %s: names of tables. */
	return $old ? sprintf( __( 'A restore stopped, and these tables of before could not go back in their place: %s. They may be the only copy of what they hold. When your site is in order, delete them with the database tool of your hosting.', 'openplug-backup' ), implode( ', ', $old ) ) : '';
}

/**
 * What a complete backup would still lack on this site.
 *
 * @return string
 */
function outside() {
	$content = trailingslashit( wp_normalize_path( WP_CONTENT_DIR ) );
	$uploads = wp_get_upload_dir();
	$list    = array();
	foreach ( array( $uploads['basedir'], WP_PLUGIN_DIR ) as $folder ) {
		if ( 0 !== strpos( trailingslashit( wp_normalize_path( $folder ) ), $content ) ) {
			$list[] = $folder;
		}
	}
	if ( ! is_ours( $GLOBALS['wpdb']->users ) ) {
		$list[] = $GLOBALS['wpdb']->users; // Shared with another site, which would go back in time too.
	}
	/* translators: %s: paths. */
	return $list ? sprintf( __( 'Not copied, because it is outside this site: %s.', 'openplug-backup' ), implode( ', ', $list ) ) : '';
}

/**
 * Date and time as the site writes them.
 *
 * @param int $time Time.
 * @return string
 */
function show_date( $time ) {
	return wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $time );
}

/**
 * Tells on the Dashboard that backups are not being made. Our page says it by itself.
 */
function print_notice() {
	$screen = get_current_screen();
	if ( ! $screen || 'dashboard' !== $screen->id || ! current_user_can( capability() ) ) {
		return;
	}
	print_one_news();
	$job      = job();
	$halfway  = aside() || ! empty( $job['stuck'] ) || '' !== forgotten_tables();
	$problems = 'off' === settings()->get( 'schedule' ) && ! $halfway ? array() : problems();
	$news     = restore_news();
	if ( $news ) {
		echo '<div class="notice notice-' . ( $news['ok'] ? 'warning' : 'error' ) . '"><p><strong>' . esc_html( restore_title( $news ) ) . '</strong> ' . esc_html( $news['message'] ) . ' <a href="' . esc_url( page_url() ) . '">' . esc_html__( 'Open Backups', 'openplug-backup' ) . '</a></p></div>';
	}
	if ( $problems ) {
		echo '<div class="notice notice-error"><p><strong>' . ( $halfway ? esc_html__( 'A restore did not finish.', 'openplug-backup' ) : esc_html__( 'Your site is not being backed up.', 'openplug-backup' ) ) . '</strong> ' . esc_html( $problems[0]['text'] ) . ' <a href="' . esc_url( page_url() ) . '">' . esc_html__( 'Open Backups', 'openplug-backup' ) . '</a></p></div>';
	}
}

/**
 * Adds our test to Site Health.
 *
 * @param array $tests Tests.
 * @return array
 */
function add_health_test( $tests ) {
	if ( is_main_site() ) {
		$tests['direct']['openplug_backup'] = array(
			'label' => __( 'Backups', 'openplug-backup' ),
			'test'  => __NAMESPACE__ . '\\health_test',
		);
	}
	return $tests;
}

/**
 * Result for Site Health.
 *
 * @return array
 */
function health_test() {
	$problems = problems();
	$newest   = newest_whole( backups() );
	$recent   = $newest && $newest['created'] > time() - 35 * DAY_IN_SECONDS;
	$news     = restore_news();
	if ( ! $problems && $news && ! $news['ok'] ) {
		$recent = false;
		$label  = __( 'The last restore failed', 'openplug-backup' );
		$text   = esc_html( $news['message'] );
	} elseif ( $problems ) {
		$label = __( 'Backups are not working', 'openplug-backup' );
		$text  = esc_html( $problems[0]['text'] );
	} elseif ( $recent && '' !== care_trouble() ) {
		$recent = false;
		$label  = __( 'The copies don\'t reach your storage', 'openplug-backup' );
		$text   = esc_html( care_trouble() );
	} elseif ( $recent && ! safe_away( backups() ) ) {
		$recent = false;
		$label  = __( 'The backups are only on this server', 'openplug-backup' );
		$text   = esc_html__( 'If the server breaks, the site and its backups go together. Send them to a storage of yours, or download one now and then.', 'openplug-backup' );
	} elseif ( $recent ) {
		$label = __( 'Your site is backed up', 'openplug-backup' );
		/* translators: %s: date and time. */
		$text = esc_html( sprintf( __( 'The last backup was made on %s.', 'openplug-backup' ), show_date( $newest['created'] ) ) );
	} else {
		$label = __( 'Your site has no recent backup', 'openplug-backup' );
		$text  = esc_html__( 'If something breaks, a recent backup is the quickest way back.', 'openplug-backup' );
	}
	return array(
		'label'       => $label,
		'status'      => $problems ? 'critical' : ( $recent ? 'good' : 'recommended' ),
		'badge'       => array(
			'label' => __( 'Security', 'openplug-backup' ),
			'color' => 'blue',
		),
		'description' => '<p>' . $text . '</p>',
		'actions'     => '<a href="' . esc_url( page_url() ) . '">' . esc_html__( 'Open Backups', 'openplug-backup' ) . '</a>',
		'test'        => 'openplug_backup',
	);
}

/**
 * What the weekly summary says of the backups.
 *
 * @param array[] $parts Parts of the summary.
 * @return array[]
 */
function weekly( $parts ) {
	if ( ! is_main_site() ) {
		return $parts;
	}
	$recent = array_filter(
		backups(),
		function ( $backup ) {
			return is_mine( $backup ) && $backup['created'] > time() - WEEK_IN_SECONDS;
		}
	);
	$lines  = array();
	if ( $recent ) {
		/* translators: 1: number of backups, 2: date and time. */
		$lines[] = sprintf( _n( '%1$s backup made. The last one is of %2$s.', '%1$s backups made. The last one is of %2$s.', count( $recent ), 'openplug-backup' ), number_format_i18n( count( $recent ) ), show_date( reset( $recent )['created'] ) );
	} else {
		$lines[] = __( 'No backup was made.', 'openplug-backup' );
	}
	$safe = safe_away( backups() );
	/* translators: %s: date and time. */
	$lines[] = $safe ? sprintf( __( 'The copy away from the server is of %s.', 'openplug-backup' ), show_date( $safe['created'] ) ) : __( 'There is no copy away from the server: if it breaks, the backups go with it.', 'openplug-backup' );
	if ( '' !== care_trouble() ) {
		$lines[] = care_trouble();
	}
	foreach ( problems() as $problem ) {
		$lines[] = $problem['title'] . '. ' . $problem['text'];
	}
	$parts['openplug-backup'] = array(
		'name'       => __( 'Backups', 'openplug-backup' ),
		'url'        => page_url(),
		'capability' => capability(),
		'lines'      => $lines,
	);
	return $parts;
}
