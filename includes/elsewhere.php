<?php
/**
 * What the page shows and does with the backups that are elsewhere: in the storage of the owner, on another
 * site, or in a file that was downloaded.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_action( 'admin_post_openplug_backup_fetch', __NAMESPACE__ . '\\handle_fetch' );
add_action( 'admin_post_openplug_backup_look', __NAMESPACE__ . '\\handle_look' );
add_action( 'admin_post_openplug_backup_forget', __NAMESPACE__ . '\\handle_forget' );
add_action( 'admin_post_openplug_backup_open', __NAMESPACE__ . '\\handle_open' );
add_action( 'admin_post_openplug_backup_code', __NAMESPACE__ . '\\handle_code' );
add_action( 'admin_post_openplug_backup_uncode', __NAMESPACE__ . '\\handle_uncode' );

/**
 * Copies that are in the storage and not here.
 *
 * @param array[] $list Backups that are here.
 * @return array[]
 */
function only_away( array $list ) {
	$here = wp_list_pluck( $list, 'id' );
	return array_filter(
		away(),
		function ( $entry ) use ( $here ) {
			return ! empty( $entry['whole'] ) && empty( $entry['gone'] ) && ! in_array( $entry['id'], $here, true );
		}
	);
}

/**
 * Whether the password of the settings opens a copy.
 *
 * @param array $entry See away().
 * @return bool
 */
function opens( array $entry ) {
	return '' === $entry['lock'] || ( settings()->get( 'lock_salt' ) === $entry['lock'] && '' !== secret( 'lock' ) );
}

/**
 * Prints the copies that are only in the storage.
 *
 * @param array[] $list Backups that are here.
 */
function render_away( array $list ) {
	$away = only_away( $list );
	if ( ! $away ) {
		return;
	}
	$names   = group_names();
	$columns = array( __( 'Date', 'openplug-backup' ), __( 'Contents', 'openplug-backup' ), __( 'Size', 'openplug-backup' ) );
	/* translators: %s: address of a storage. */
	echo '<h2 class="openplug-list-title">' . esc_html( sprintf( __( 'Only in %s', 'openplug-backup' ), place_name() ) ) . '</h2>';
	echo '<table class="wp-list-table widefat striped"><thead><tr><th scope="col" class="column-primary">' . esc_html( $columns[0] ) . '</th><th scope="col">' . esc_html( $columns[1] ) . '</th><th scope="col">' . esc_html( $columns[2] ) . '</th></tr></thead><tbody>';
	foreach ( $away as $entry ) {
		$date  = show_date( $entry['created'] );
		$what  = array_intersect_key( $names, array_flip( $entry['what'] ) );
		$bring = opens( $entry ) ? action_url( 'fetch', $entry['id'] ) : settings()->url( 'backups', array( 'bring' => $entry['id'] ) );
		echo '<tr><td class="column-primary has-row-actions"><strong>' . esc_html( $date ) . '</strong>';
		echo '' === $entry['lock'] ? '' : '<span class="openplug-tag">' . esc_html__( 'Closed with a password', 'openplug-backup' ) . '</span>';
		echo '<div class="row-actions visible">';
		if ( can_upload() ) {
			echo '<span><a href="' . esc_url( $bring ) . '" aria-label="' . esc_attr( __( 'Bring it here', 'openplug-backup' ) . ': ' . $date ) . '">' . esc_html__( 'Bring it here', 'openplug-backup' ) . '</a> | </span>';
		}
		/* translators: %s: date of the backup. */
		$ask = sprintf( __( 'Delete the backup of %s from your storage? It is not on this server, so it cannot be brought back.', 'openplug-backup' ), $date );
		echo '<span class="delete"><a class="submitdelete" href="' . esc_url( action_url( 'forget', $entry['id'] ) ) . '" data-openplug-confirm="' . esc_attr( $ask ) . '" data-openplug-yes="' . esc_attr__( 'Delete', 'openplug-backup' ) . '" aria-label="' . esc_attr( __( 'Delete', 'openplug-backup' ) . ': ' . $date ) . '">' . esc_html__( 'Delete', 'openplug-backup' ) . '</a></span>';
		echo '</div><button type="button" class="toggle-row"><span class="screen-reader-text">' . esc_html__( 'Show more details', 'openplug-backup' ) . '</span></button></td>';
		echo '<td data-colname="' . esc_attr( $columns[1] ) . '">' . esc_html( count( $what ) === count( $names ) ? __( 'Everything', 'openplug-backup' ) : implode( ', ', $what ) );
		if ( untrailingslashit( $entry['url'] ) !== untrailingslashit( get_option( 'home' ) ) ) {
			/* translators: %s: address of a site. */
			echo '<br>' . esc_html( sprintf( __( 'From another address: %s', 'openplug-backup' ), $entry['url'] ) );
		}
		echo '</td><td data-colname="' . esc_attr( $columns[2] ) . '">' . esc_html( size_format( $entry['size'], 1 ) ) . '</td></tr>';
	}
	echo '</tbody></table>';
}

/**
 * Asks for the password of an upload that is closed.
 */
function render_closed() {
	settings()->open_panel( __( 'This backup is closed with a password', 'openplug-backup' ), __( 'The file is on the server. Write the password it was closed with, and it goes in the list.', 'openplug-backup' ), false, 'openplug-closed' );
	settings()->open_form( 'openplug_backup_open' );
	print_password();
	echo '<div class="openplug-body"><p><button type="submit" class="button button-primary">' . esc_html__( 'Open it', 'openplug-backup' ) . '</button> ';
	echo '<button type="submit" class="button" name="drop" value="1" formnovalidate>' . esc_html__( 'Throw the file away', 'openplug-backup' ) . '</button></p></div></form>';
	settings()->close_panel();
}

/**
 * Prints the field for the password of a closed copy.
 */
function print_password() {
	echo '<table class="form-table" role="presentation"><tr><th scope="row"><label for="openplug-password">' . esc_html__( 'Password of the copy', 'openplug-backup' ) . '</label></th><td><input type="password" id="openplug-password" name="password" class="regular-text" autocomplete="off" required></td></tr></table>';
}

/**
 * Asks for the password of a copy in the storage.
 *
 * @param array $entry See away().
 */
function render_bring_closed( array $entry ) {
	/* translators: %s: date and time. */
	settings()->open_panel( sprintf( __( 'Bring here the backup of %s', 'openplug-backup' ), show_date( $entry['created'] ) ), __( 'It was closed with another password than the one in the settings.', 'openplug-backup' ) );
	settings()->open_form( 'openplug_backup_fetch' );
	echo '<input type="hidden" name="id" value="' . esc_attr( $entry['id'] ) . '">';
	print_password();
	echo '<div class="openplug-body"><p><button type="submit" class="button button-primary">' . esc_html__( 'Bring it here', 'openplug-backup' ) . '</button> <a class="button" href="' . esc_url( settings()->url( 'backups' ) ) . '">' . esc_html__( 'Cancel', 'openplug-backup' ) . '</a></p></div></form>';
	settings()->close_panel();
}

/**
 * Prints the ways to bring a backup here: a file, a code of another site, the storage.
 *
 * @param bool $open Whether it starts open.
 */
function render_bring( $open ) {
	settings()->open_panel( __( 'Bring a backup here', 'openplug-backup' ), __( 'After reinstalling WordPress, or to move a site to this address. It goes in the list, and nothing on the site changes until you restore it.', 'openplug-backup' ), ! $open, 'openplug-bring' );
	render_upload();
	settings()->open_form( 'openplug_backup_fetch' );
	echo '<div class="openplug-body"><h3>' . esc_html__( 'From another site', 'openplug-backup' ) . '</h3><p><label for="openplug-code">' . wp_kses_post( __( 'On the old site, with OPBackup, press <strong>Move</strong> under a backup. It gives you a code: paste it here.', 'openplug-backup' ) ) . '</label></p>';
	echo '<p><textarea id="openplug-code" name="code" rows="3" class="large-text code" autocomplete="off" spellcheck="false" required></textarea></p><p><button type="submit" class="button">' . esc_html__( 'Bring it here', 'openplug-backup' ) . '</button></p></div></form>';
	echo '<div class="openplug-body"><h3>' . esc_html__( 'From your storage', 'openplug-backup' ) . '</h3>';
	if ( place() ) {
		$homes = get_transient( 'openplug_backup_homes' );
		/* translators: %s: address of a storage. */
		echo '<p>' . esc_html( sprintf( __( 'The backups that %s holds are shown in this page. If one is lacking, look again.', 'openplug-backup' ), place_name() ) ) . '</p><p><a class="button" href="' . esc_url( action_url( 'look', '' ) ) . '">' . esc_html__( 'Look in the storage', 'openplug-backup' ) . '</a></p>';
		if ( is_array( $homes ) && $homes ) {
			echo '<p>' . esc_html__( 'It holds backups of other sites too. Show those of:', 'openplug-backup' ) . '</p><ul>';
			foreach ( $homes as $home ) {
				echo '<li><a href="' . esc_url( action_url( 'look', '', array( 'home' => $home ) ) ) . '">' . esc_html( $home ) . '</a></li>';
			}
			echo '</ul>';
		}
	} else {
		echo '<p>' . esc_html__( 'If your backups go to a storage of yours, connect it here too: they will be shown in this page.', 'openplug-backup' ) . '</p><p><a class="button" href="' . esc_url( settings()->url( 'settings' ) . '#openplug-group-away' ) . '">' . esc_html__( 'Connect the storage', 'openplug-backup' ) . '</a></p>';
	}
	echo '</div>';
	settings()->close_panel( ! $open );
}

/**
 * Shows the code that lets another site take a backup. Only once, to who asked for it.
 */
function render_code() {
	$give = open_code();
	$name = 'openplug_backup_code_' . get_current_user_id();
	$code = decrypt( get_transient( $name ), 'code' );
	delete_transient( $name );
	if ( ! $give ) {
		return;
	}
	$backup = backup( $give['id'] );
	/* translators: %s: date and time. */
	settings()->open_panel( __( 'A code to move this site', 'openplug-backup' ), sprintf( __( 'Until %s, who has the code can take one backup of this site, with everything inside.', 'openplug-backup' ), show_date( $give['until'] ) ), false, 'openplug-code-made' );
	echo '<div class="openplug-body">';
	if ( '' !== $code ) {
		echo '<ol><li>' . esc_html__( 'Install WordPress at the new address, then OPBackup.', 'openplug-backup' ) . '</li><li>' . esc_html__( 'There, open Backups, then "Bring a backup here", and paste this code:', 'openplug-backup' ) . '<p>';
		settings()->copy( $code, __( 'Copy the code', 'openplug-backup' ) );
		echo '</p></li><li>' . esc_html__( 'When the backup is in its list, press Restore. This site stays as it is.', 'openplug-backup' ) . '</li></ol><p>' . esc_html__( 'Send it to nobody: it is like the keys of the site. It is shown only now.', 'openplug-backup' ) . '</p>';
	} else {
		/* translators: %s: date and time. */
		echo '<p>' . esc_html( sprintf( __( 'It is for the backup of %s. It was shown when it was made: if you lost it, press Move again.', 'openplug-backup' ), show_date( $backup['created'] ) ) ) . '</p>';
	}
	echo '<p><a class="button" href="' . esc_url( action_url( 'uncode', '' ) ) . '">' . esc_html__( 'End the code now', 'openplug-backup' ) . '</a></p></div>';
	settings()->close_panel();
}

/**
 * Starts to bring a backup here, from the storage or with a code.
 */
function handle_fetch() {
	settings()->verify( 'openplug_backup_fetch' );
	if ( ! can_upload() ) {
		back( new \WP_Error( 'no', __( 'This site does not accept new code from the dashboard, so no backup can be brought here.', 'openplug-backup' ) ) );
	}
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked by verify(). A password is kept as it is, the code is read by read_code().
	$id       = isset( $_REQUEST['id'] ) ? sanitize_key( $_REQUEST['id'] ) : '';
	$code     = isset( $_POST['code'] ) && is_string( $_POST['code'] ) ? wp_unslash( $_POST['code'] ) : '';
	$password = isset( $_POST['password'] ) && is_string( $_POST['password'] ) ? trim( wp_unslash( $_POST['password'] ) ) : '';
	// phpcs:enable
	if ( '' !== $code ) {
		$data = read_code( $code );
		if ( ! $data ) {
			back( new \WP_Error( 'code', __( 'This is not a whole code. On the old site press Move again, then Copy, and paste it here.', 'openplug-backup' ) ) );
		}
		back(
			start_fetch(
				array(
					'type' => 'site',
					'url'  => $data[0],
					'id'   => $data[1],
					'key'  => $data[2],
				)
			)
		);
	}
	$entry = isset( away()[ $id ] ) ? away()[ $id ] : null;
	if ( ! $entry ) {
		back( new \WP_Error( 'away', __( 'This backup is not in your storage any more.', 'openplug-backup' ) ) );
	}
	back(
		start_fetch(
			array(
				'type' => 'cloud',
				'home' => $entry['home'],
				'id'   => $id,
			),
			$password
		)
	);
}

/**
 * Looks in the storage, for the backups of this site or of another one.
 */
function handle_look() {
	settings()->verify( 'openplug_backup_look' );
	$home  = isset( $_GET['home'] ) ? sanitize_text_field( wp_unslash( $_GET['home'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	$found = look_away( $home );
	$place = place();
	if ( is_wp_error( $found ) ) {
		back( $found );
	}
	try {
		set_transient( 'openplug_backup_homes', array_slice( array_values( array_diff( cloud_list( $place, CLOUD ), array( cloud_home() ) ) ), 0, 100 ), HOUR_IN_SECONDS );
	} catch ( \Exception $error ) {
		unset( $error ); // Those of this site were found.
	}
	/* translators: %s: number of backups. */
	settings()->finish( 'backups', $found ? sprintf( _n( '%s backup found in your storage.', '%s backups found in your storage.', $found, 'openplug-backup' ), number_format_i18n( $found ) ) : __( 'There is no backup of this site in your storage yet.', 'openplug-backup' ), $found ? 'success' : 'info' );
}

/**
 * Deletes a copy from the storage.
 */
function handle_forget() {
	settings()->verify( 'openplug_backup_forget' );
	$id = isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( isset( away()[ $id ] ) ) {
		try {
			note_away( $id, array( 'gone' => true ) );
		} catch ( \Exception $error ) {
			back( new \WP_Error( 'disk', wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) ) );
		}
		plan_care( 0 );
	}
	settings()->finish( 'backups', __( 'It will be deleted from your storage within some minutes.', 'openplug-backup' ) );
}

/**
 * Opens an upload that is closed with a password, or throws it away.
 */
function handle_open() {
	settings()->verify( 'openplug_backup_open' );
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- Checked by verify(). A password is kept as it is.
	$password = isset( $_POST['password'] ) && is_string( $_POST['password'] ) ? trim( wp_unslash( $_POST['password'] ) ) : '';
	$drop     = ! empty( $_POST['drop'] );
	// phpcs:enable
	if ( $drop && ! job() ) {
		wp_delete_file( upload_file() );
		settings()->finish( 'backups', __( 'The file was deleted.', 'openplug-backup' ) );
	}
	can_upload() && is_file( upload_file() ) ? back( start_unpack( $password ) ) : back( new \WP_Error( 'file', __( 'The file is not there any more. Upload it again.', 'openplug-backup' ) ) );
}

/**
 * Makes a code to move the site.
 */
function handle_code() {
	settings()->verify( 'openplug_backup_code' );
	$backup = backup( isset( $_GET['id'] ) ? sanitize_key( $_GET['id'] ) : '' ); // phpcs:ignore WordPress.Security.NonceVerification -- Checked by verify().
	if ( ! $backup || missing_parts( $backup ) || array_diff_key( $backup['parts'], $backup['sums'] ) ) {
		back( new \WP_Error( 'missing', __( 'This backup is not whole. Make a new one, and use that.', 'openplug-backup' ) ) );
	}
	$code = make_code( $backup['id'] );
	if ( is_wp_error( $code ) ) {
		back( $code );
	}
	set_transient( 'openplug_backup_code_' . get_current_user_id(), encrypt( $code, 'code' ), 5 * MINUTE_IN_SECONDS );
	settings()->finish( 'backups' );
}

/**
 * Ends the code.
 */
function handle_uncode() {
	settings()->verify( 'openplug_backup_uncode' );
	end_code();
	settings()->finish( 'backups', __( 'The code does not work any more.', 'openplug-backup' ) );
}
