<?php
/**
 * What the rescue file shows once WordPress has started with this plugin alone. See rescue-page.php.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Nobody is logged in: rescue_token() does the same work, and what is sent is only compared or cleaned.

/**
 * Pattern of the name of the file, when that name is the key.
 */
const RESCUE_NAME = '/^openplug-rescue-[0-9a-f]{32}[^\/]*\.php$/D';

/**
 * Proof that a request comes from this page.
 *
 * @param string $file Path of the rescue file.
 * @return string
 */
function rescue_token( $file ) {
	return hash_hmac( 'sha256', 'openplug-rescue|' . basename( $file ) . '|' . filectime( $file ), wp_salt( 'auth' ) . DB_PASSWORD );
}

/**
 * Shows the page, after doing what was asked.
 *
 * @param string $file Path of the rescue file.
 */
function rescue_page( $file ) {
	$token = rescue_token( $file );
	rescue_access( $file, $token );
	$post  = 'POST' === ( isset( $_SERVER['REQUEST_METHOD'] ) ? $_SERVER['REQUEST_METHOD'] : '' );
	$do    = $post && isset( $_POST['do'] ) && is_string( $_POST['do'] ) ? $_POST['do'] : '';
	$note  = '';
	$going = isset( $_GET['go'] );
	if ( $do && ! hash_equals( $token, isset( $_POST['token'] ) && is_string( $_POST['token'] ) ? $_POST['token'] : '' ) ) {
		$do = '';
	}
	if ( 'end' === $do ) {
		wp_delete_file( $file );
		openplug_rescue_page( __( 'All done', 'openplug-backup' ), '<section><p>' . ( is_file( $file ) ? esc_html__( 'The server does not let me delete this file. Delete it yourself, with the file manager of your hosting.', 'openplug-backup' ) : esc_html__( 'This file was deleted.', 'openplug-backup' ) ) . '</p><p><a class="button" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Open the site', 'openplug-backup' ) . '</a></p></section>' );
	}
	if ( ! is_main_site() ) {
		openplug_rescue_page( __( 'Open it from the main site', 'openplug-backup' ), '<section><p>' . esc_html__( 'A network is backed up and restored whole, from its main site.', 'openplug-backup' ) . '</p></section>' );
	}
	if ( 'stop' === $do ) {
		$said = stop( microtime( true ) + 10 );
		$note = null === $said ? '' : __( 'Stopped.', 'openplug-backup' );
	} elseif ( 'keep' === $do ) {
		$said  = answer_restore( true );
		$note  = is_wp_error( $said ) ? $said->get_error_message() : '';
		$going = ! is_wp_error( $said );
	} elseif ( 'undo' === $do && ! job() ) {
		$done = undo_update( isset( $_POST['id'] ) ? sanitize_key( $_POST['id'] ) : '' );
		$note = is_wp_error( $done ) ? $done->get_error_message() : $done;
	} elseif ( 'restore' === $do ) {
		$backup = backup( isset( $_POST['id'] ) ? sanitize_key( $_POST['id'] ) : '' );
		$all    = isset( $_POST['what'] ) && 'all' === $_POST['what'];
		$what   = $backup ? ( $all ? $backup['what'] : array( 'plugins', 'themes' ) ) : array();
		$done   = start_restore( $backup ? $backup['id'] : '', $what, ! empty( $_POST['save'] ), ! empty( $_POST['risk'] ) );
		$note   = is_wp_error( $done ) ? $done->get_error_message() : '';
		$going  = ! is_wp_error( $done );
	}
	if ( job() ) {
		rescue_progress( $token, $going );
	}
	rescue_choices( $token, $note, $going && ! $do );
}

/**
 * Lets in who has the key: it is the name of the file or, with another name, the password of the database.
 *
 * @param string $file  Path of the rescue file.
 * @param string $token See rescue_token().
 */
function rescue_access( $file, $token ) {
	if ( preg_match( RESCUE_NAME, basename( $file ) ) ) {
		return;
	}
	if ( isset( $_COOKIE['openplug_rescue'] ) && is_string( $_COOKIE['openplug_rescue'] ) && hash_equals( $token, $_COOKIE['openplug_rescue'] ) ) {
		return;
	}
	$tries = (int) get_transient( 'openplug_backup_tries' );
	$typed = isset( $_POST['password'] ) && is_string( $_POST['password'] ) ? wp_unslash( $_POST['password'] ) : '';
	$wrong = '';
	if ( '' !== $typed && $tries < 10 ) {
		set_transient( 'openplug_backup_tries', $tries + 1, HOUR_IN_SECONDS );
		if ( '' !== DB_PASSWORD && hash_equals( hash( 'sha256', DB_PASSWORD ), hash( 'sha256', $typed ) ) ) {
			delete_transient( 'openplug_backup_tries' );
			setcookie(
				'openplug_rescue',
				$token,
				array(
					'expires'  => 0,
					'secure'   => is_ssl(),
					'httponly' => true,
					'samesite' => 'Strict',
				)
			);
			return;
		}
		$wrong = '<p><strong>' . esc_html__( 'This is not the password.', 'openplug-backup' ) . '</strong></p>';
	} elseif ( $tries >= 10 ) {
		$wrong = '<p><strong>' . esc_html__( 'Too many wrong passwords. Try again in one hour.', 'openplug-backup' ) . '</strong></p>';
	}
	openplug_rescue_page(
		__( 'Is this site yours?', 'openplug-backup' ),
		'<section>' . $wrong . '<p>' . esc_html__( 'Open the file wp-config.php with the file manager of your hosting, and copy here what is written after DB_PASSWORD, without the quotes.', 'openplug-backup' ) . '</p><form method="post"><label for="password">' . esc_html__( 'Password of the database', 'openplug-backup' ) . '</label><p><input type="password" id="password" name="password" autocomplete="off" required> <button type="submit">' . esc_html__( 'Go on', 'openplug-backup' ) . '</button></p></form></section>'
	);
}

/**
 * Works for some seconds, then says how far it is and goes on.
 *
 * @param string $token See rescue_token().
 * @param bool   $works Whether to work now.
 */
function rescue_progress( $token, $works ) {
	$now = $works ? step() : report( job(), false );
	if ( $works && $now['done'] ) {
		return;
	}
	$waits = ! empty( $now['waits'] ) || ! empty( $now['stuck'] );
	$html  = '<section><p><progress max="100" value="' . (int) $now['progress'] . '"></progress></p><p>' . esc_html( $now['message'] ) . '</p>';
	$html .= $waits || ! $works ? '<p><a class="button" href="?go=1">' . esc_html__( 'Go on', 'openplug-backup' ) . '</a></p>' : '<p><small>' . esc_html__( 'Keep this page open.', 'openplug-backup' ) . '</small></p>';
	$job   = job();
	$asks  = $job && 'wait' === $job['phase'] && ! empty( $job['asks'] );
	$html .= $asks ? rescue_form( $token, 'keep', '', '<button type="submit" class="quiet">' . esc_html__( 'Keep the restored site', 'openplug-backup' ) . '</button>' ) : '';
	$html .= rescue_form( $token, 'stop', '', '<button type="submit" class="quiet">' . ( $asks ? esc_html__( 'Go back to before', 'openplug-backup' ) : esc_html__( 'Stop', 'openplug-backup' ) ) . '</button>' ) . '</section>';
	openplug_rescue_page( __( 'Working', 'openplug-backup' ), $html, $works && ! $waits );
}

/**
 * A form with one button.
 *
 * @param string $token See rescue_token().
 * @param string $todo  What it does.
 * @param string $id    On what.
 * @param string $html  What is inside, already escaped.
 * @return string
 */
function rescue_form( $token, $todo, $id, $html ) {
	return '<form method="post" action="?"><input type="hidden" name="token" value="' . esc_attr( $token ) . '"><input type="hidden" name="do" value="' . esc_attr( $todo ) . '">' . ( '' === $id ? '' : '<input type="hidden" name="id" value="' . esc_attr( $id ) . '">' ) . $html . '</form>';
}

/**
 * Shows what can be done.
 *
 * @param string $token See rescue_token().
 * @param string $note  How the last thing went.
 * @param bool   $ended Whether a restore has just ended.
 */
function rescue_choices( $token, $note, $ended ) {
	$html = '';
	$last = last();
	if ( $ended && isset( $last['restore'] ) ) {
		$note = trim( ( $last['restore']['ok'] ? __( 'The backup was restored.', 'openplug-backup' ) : __( 'The restore failed.', 'openplug-backup' ) ) . ' ' . $last['restore']['message'] );
	}
	if ( '' !== $note ) {
		$html .= '<section role="status"><p><strong>' . esc_html( $note ) . '</strong></p><p><a class="button" href="' . esc_url( home_url( '/' ) ) . '">' . esc_html__( 'Open the site', 'openplug-backup' ) . '</a></p></section>';
	}
	$updates = recent_updates();
	if ( $updates ) {
		$html .= '<section><h2>' . esc_html__( 'Did it start after an update?', 'openplug-backup' ) . '</h2><p>' . esc_html__( 'Go back from the last one, then see whether the site opens. Pages, orders and images stay as they are, and the version of now is kept too, if there is room for it.', 'openplug-backup' ) . '</p>';
		foreach ( $updates as $id => $entry ) {
			/* translators: 1: name of a plugin or theme, 2: version of now, 3: time, such as "2 hours". */
			$text  = sprintf( __( '%1$s, changed to %2$s %3$s ago', 'openplug-backup' ), $entry['name'], $entry['to'], human_time_diff( $entry['time'] ) );
			$html .= rescue_form( $token, 'undo', $id, '<p>' . esc_html( $text ) . '<br><button type="submit" class="quiet">' . esc_html( sprintf( /* translators: %s: version. */ __( 'Go back to %s', 'openplug-backup' ), $entry['from'] ) ) . '</button></p>' );
		}
		$html .= '</section>';
	}
	$list = array_filter(
		backups(),
		function ( $backup ) {
			return ! missing_parts( $backup ) && '' === database_problem( $backup ) && array_intersect( $backup['what'], array( 'plugins', 'themes', 'database' ) );
		}
	);
	$html .= '<section><h2>' . esc_html__( 'Bring the site back to a backup', 'openplug-backup' ) . '</h2>';
	if ( $list ) {
		$inside = '<label>' . esc_html__( 'Which one', 'openplug-backup' ) . ' <select name="id">';
		foreach ( $list as $backup ) {
			$inside .= '<option value="' . esc_attr( $backup['id'] ) . '">' . esc_html( show_date( $backup['created'] ) ) . '</option>';
		}
		$inside .= '</select></label>';
		$inside .= '<label><input type="radio" name="what" value="code" checked> ' . esc_html__( 'Only plugins and themes', 'openplug-backup' ) . '<small>' . esc_html__( 'Try this first: pages, orders and images stay as they are now.', 'openplug-backup' ) . '</small></label>';
		$inside .= '<label><input type="radio" name="what" value="all"> ' . esc_html__( 'Everything, the database too', 'openplug-backup' ) . '<small>' . esc_html__( 'What was added to the site after that day is lost.', 'openplug-backup' ) . '</small></label>';
		$inside .= '<label><input type="checkbox" name="save" value="1" checked> ' . esc_html__( 'First, back up the site as it is now', 'openplug-backup' ) . '</label>';
		if ( ! can_rescue() ) {
			$inside .= '<label><input type="checkbox" name="risk" value="1"> ' . esc_html__( 'Restore all the same, without that file', 'openplug-backup' ) . '<small>' . esc_html( no_rescue() ) . '</small></label>';
		}
		$html .= rescue_form( $token, 'restore', '', $inside . '<p><button type="submit">' . esc_html__( 'Restore', 'openplug-backup' ) . '</button></p>' );
	} else {
		$html .= '<p>' . esc_html__( 'There is no whole backup of this site on this server. If you have one elsewhere, ask your hosting to bring the site back, or install WordPress again and upload the backup there.', 'openplug-backup' ) . '</p>';
	}
	$html .= '</section><section><h2>' . esc_html__( 'When the site opens again', 'openplug-backup' ) . '</h2><p>' . esc_html__( 'Delete this file: it deletes itself after one day in any case.', 'openplug-backup' ) . '</p>' . rescue_form( $token, 'end', '', '<button type="submit" class="quiet">' . esc_html__( 'I have finished, delete it', 'openplug-backup' ) . '</button>' ) . '</section>';
	openplug_rescue_page( __( 'Repair this site', 'openplug-backup' ), $html );
}
