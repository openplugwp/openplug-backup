<?php
/**
 * Brings a backup here from the storage of the owner, or from another site that has given a code.
 *
 * It goes in the list, checked, and nothing on the site changes: from there it is restored as the others.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions -- Writes large files; base64 only turns bytes into text.

add_action( 'wp_ajax_openplug_backup_give', __NAMESPACE__ . '\\ajax_give' );
add_action( 'wp_ajax_nopriv_openplug_backup_give', __NAMESPACE__ . '\\ajax_give' );

/**
 * Makes a code with which another site can take one backup from here, for one day.
 *
 * @param string $id Backup ID.
 * @return string|\WP_Error
 */
function make_code( $id ) {
	$key = bin2hex( random_bytes( 32 ) );
	try {
		write_json(
			state_file( 'give' ),
			array(
				'id'    => $id,
				'hash'  => hash( 'sha256', $key ), // Who reads the folder can't use it.
				'until' => time() + DAY_IN_SECONDS,
			)
		);
	} catch ( \Exception $error ) {
		return new \WP_Error( 'folder', wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
	}
	return 'opb1.' . rtrim( strtr( base64_encode( wp_json_encode( array( admin_url( 'admin-ajax.php' ), $id, $key ), JSON_UNESCAPED_SLASHES ) ), '+/', '-_' ), '=' );
}

/**
 * The code that is valid now, without the code itself: nobody can read it again.
 *
 * @return array|null id and until.
 */
function open_code() {
	$give = read_json( state_file( 'give' ) );
	return $give && isset( $give['id'], $give['hash'], $give['until'] ) && $give['until'] > time() && backup( $give['id'] ) ? $give : null;
}

/**
 * Ends the code.
 */
function end_code() {
	is_file( state_file( 'give' ) ) && wp_delete_file( state_file( 'give' ) );
}

/**
 * Reads a code.
 *
 * @param string $code Code.
 * @return string[]|null Address, ID and key.
 */
function read_code( $code ) {
	$code = preg_replace( '/\s+/', '', substr( $code, 0, 4000 ) );
	$data = 0 === strpos( $code, 'opb1.' ) ? json_decode( (string) base64_decode( strtr( substr( $code, 5 ), '-_', '+/' ), true ), true ) : null;
	if ( ! is_array( $data ) || 3 !== count( array_filter( $data, 'is_string' ) ) || ! preg_match( '~^https?://[^\s?#]+/admin-ajax\.php$~D', $data[0] ) || ! preg_match( '/^[a-z0-9-]{8,60}$/D', $data[1] ) || ! preg_match( '/^[0-9a-f]{64}$/D', $data[2] ) ) {
		return null;
	}
	return $data;
}

/**
 * Gives a piece of the backup to who has the code. The code stands for the choice of who runs this site.
 */
function ajax_give() {
	// phpcs:disable WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput -- The key is the proof, and is only compared. The rest is looked for in lists of ours.
	$key  = isset( $_POST['key'] ) && is_string( $_POST['key'] ) ? substr( $_POST['key'], 0, 99 ) : '';
	$part = isset( $_POST['part'] ) && is_string( $_POST['part'] ) ? substr( $_POST['part'], 0, 99 ) : '';
	$from = isset( $_POST['from'] ) ? absint( $_POST['from'] ) : 0;
	// phpcs:enable
	$give   = is_main_site() ? open_code() : null;
	$backup = $give && is_string( $give['hash'] ) && hash_equals( $give['hash'], hash( 'sha256', $key ) ) ? backup( $give['id'] ) : null;
	if ( ! $backup || ( 'manifest.json' !== $part && ! isset( $backup['parts'][ $part ] ) ) ) {
		status_header( 403 );
		exit;
	}
	$text = 'manifest.json' === $part ? wp_json_encode( $backup ) : file_get_contents( folder() . "/{$backup['id']}/$part", false, null, $from, PIECE );
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	nocache_headers();
	header( 'Content-Type: application/octet-stream' );
	header( 'Content-Length: ' . strlen( (string) $text ) );
	echo $text; // phpcs:ignore WordPress.Security.EscapeOutput -- Content of a file.
	exit;
}

/**
 * Starts to bring a backup here.
 *
 * @param array  $from     type (cloud or site) and, for the first, home and id; for the second, url, id and key.
 * @param string $password What it was closed with, if it is not the password of the settings.
 * @return true|\WP_Error
 */
function start_fetch( array $from, $password = '' ) {
	$obstacle = obstacle();
	if ( $obstacle ) {
		return $obstacle;
	}
	if ( backup( $from['id'] ) ) {
		return new \WP_Error( 'there', __( 'This backup is already in the list.', 'openplug-backup' ) );
	}
	if ( 'cloud' === $from['type'] && ! place() ) {
		return new \WP_Error( 'cloud', __( 'Fill in every field of your storage.', 'openplug-backup' ) );
	}
	if ( isset( $from['key'] ) ) {
		$from['key'] = encrypt( $from['key'], 'fetch' ); // The file of the job stays on the disk for a while.
	}
	return begin(
		array(
			'type'     => 'fetch',
			'origin'   => $from['type'],
			'id'       => '',
			'token'    => wp_generate_password( 32, false ),
			'phase'    => 'fetch',
			'from'     => $from,
			'password' => '' === $password ? '' : encrypt( $password, 'fetch' ),
			'started'  => time(),
			'at'       => array(),
			'parts'    => array(),
		)
	);
}

/**
 * Asks where the backup is for a piece of it, also three times: a connection can drop.
 *
 * @param array  $from  See start_fetch().
 * @param string $part  File.
 * @param int    $size  Its size.
 * @param int    $piece Number of the piece, from 0.
 * @return string
 * @throws \Exception When it does not come.
 */
function fetch_piece( array $from, $part, $size, $piece ) {
	for ( $turn = 1; ; $turn++ ) {
		try {
			if ( 'cloud' === $from['type'] ) {
				$place = place();
				if ( ! $place ) {
					throw new Not_There( esc_html__( 'Fill in every field of your storage.', 'openplug-backup' ) );
				}
				return cloud_get( $place, CLOUD . "/{$from['home']}/{$from['id']}/" . piece_name( $part, $size, $piece ) );
			}
			$reply  = wp_remote_post(
				$from['url'],
				array(
					'timeout'             => 60,
					'redirection'         => 0,
					'limit_response_size' => PIECE + MB_IN_BYTES,
					'body'                => array(
						'action' => 'openplug_backup_give',
						'key'    => decrypt( $from['key'], 'fetch' ),
						'part'   => $part,
						'from'   => $piece * PIECE,
					),
				)
			);
			$status = (int) wp_remote_retrieve_response_code( $reply );
			if ( 403 === $status || 400 === $status ) {
				throw new Not_There( esc_html__( 'The other site does not accept this code: it is valid for one day, and only the last one made. Make another one there.', 'openplug-backup' ) );
			}
			if ( 200 !== $status ) {
				/* translators: %s: error. */
				throw new \Exception( esc_html( sprintf( __( 'The other site did not answer (%s). Open it to see whether it works, then try again. If it is closed to other servers, download the backup there and upload it here.', 'openplug-backup' ), is_wp_error( $reply ) ? $reply->get_error_message() : $status ) ) );
			}
			return (string) wp_remote_retrieve_body( $reply );
		} catch ( Not_There $error ) {
			throw $error;
		} catch ( \Exception $error ) {
			if ( $turn > 2 ) {
				throw $error;
			}
			sleep( 2 * $turn );
		}
	}
}

/**
 * Brings some pieces here.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When it can't come, or is not whole.
 */
function fetch_step( $job, $end ) {
	$from = $job['from'];
	if ( '' === $job['id'] ) {
		$data   = json_decode( fetch_piece( $from, 'manifest.json', 0, 0 ), true );
		$backup = clean_manifest( $data );
		if ( $backup && ! empty( $data['lock'] ) ) {
			$key = '';
			foreach ( array( decrypt( $job['password'], 'fetch' ), secret( 'lock' ) ) as $password ) {
				$key = '' === $key ? open_lock( $data['lock'], $password ) : $key;
			}
			if ( '' === $key ) {
				throw new \Exception( esc_html__( 'This copy is closed with a password, and this is not the right one. Press "Bring it here" again and write the password it was made with.', 'openplug-backup' ) );
			}
			$closed      = isset( $data['closed'] ) && is_string( $data['closed'] ) ? (string) base64_decode( $data['closed'], true ) : '';
			$backup      = clean_manifest( json_decode( open_piece( $closed, $key, $backup['id'] ), true ) );
			$job['lock'] = encrypt( bin2hex( $key ), 'fetch' );
		}
		if ( ! $backup || $backup['id'] !== $from['id'] || array_diff_key( $backup['parts'], $backup['sums'] ) || ( isset( $data['piece'] ) && PIECE !== $data['piece'] ) ) {
			throw new \Exception( esc_html__( 'What is there is not a backup that can be brought here.', 'openplug-backup' ) );
		}
		if ( backup( $backup['id'] ) ) {
			throw new \Exception( esc_html__( 'This backup is already in the list.', 'openplug-backup' ) );
		}
		$free = free_space();
		if ( $free && $free < $backup['size'] ) {
			/* translators: 1: size needed, 2: size free. */
			throw new \Exception( esc_html( sprintf( __( 'There is not enough room on the server: this backup needs %1$s and %2$s are free.', 'openplug-backup' ), size_format( $backup['size'], 1 ), size_format( $free, 1 ) ) ) );
		}
		wp_mkdir_p( folder() . '/' . $backup['id'] );
		$job['id']       = $backup['id'];
		$job['manifest'] = $backup;
		$job['at']       = array(
			'part'  => 0,
			'piece' => 0,
			'bytes' => 0,
		);
		return $job; // Written before going on: if something is wrong, this folder goes.
	}
	$backup = $job['manifest'];
	$parts  = array_keys( $backup['parts'] );
	$key    = empty( $job['lock'] ) ? '' : (string) hex2bin( decrypt( $job['lock'], 'fetch' ) );
	$at     = $job['at'];
	if ( isset( $parts[ $at['part'] ] ) ) { // One piece at a time: each is written before the next.
		$part = $parts[ $at['part'] ];
		$size = $backup['parts'][ $part ];
		$text = 0 === $size ? '' : fetch_piece( $from, $part, $size, $at['piece'] );
		$text = '' === $key || 0 === $size ? $text : open_piece( $text, $key, $backup['sums'][ $part ][0] . '|' . $at['piece'] );
		$file = folder() . "/{$backup['id']}/$part";
		// phpcs:disable WordPress.WP.AlternativeFunctions -- One piece of a file of many gigabytes, written in its place.
		$out  = fopen( $file, 'cb' );
		$done = $out && ftruncate( $out, $at['piece'] * PIECE ) && 0 === fseek( $out, $at['piece'] * PIECE ) && strlen( $text ) === fwrite( $out, $text );
		if ( ! $out || ! fclose( $out ) || ! $done ) {
			throw new \Exception( esc_html__( 'The file could not be written. The disk may be full.', 'openplug-backup' ) );
		}
		// phpcs:enable WordPress.WP.AlternativeFunctions
		$at['bytes'] += strlen( $text );
		++$at['piece'];
		if ( $at['piece'] >= pieces_of( $size ) ) {
			clearstatcache( true, $file );
			if ( filesize( $file ) !== $size || hash_file( 'sha256', $file ) !== $backup['sums'][ $part ][0] ) {
				/* translators: %s: file name. */
				throw new \Exception( esc_html( sprintf( __( 'The file %s did not arrive whole. Nothing on the site has changed: try again.', 'openplug-backup' ), $part ) ) );
			}
			$at['piece'] = 0;
			++$at['part'];
		}
		$job['at']       = $at;
		$job['progress'] = 100 * $at['bytes'] / max( 1, $backup['size'] );
		return $job;
	}
	// Marked to stay: being old, the next automatic backup would delete it at once.
	write_json(
		folder() . "/{$backup['id']}/manifest.json",
		array(
			'origin'  => $from['type'],
			'kept'    => true,
			'checked' => time(),
			'bad'     => array(),
			'taken'   => 0,
		) + $backup
	);
	$job['phase'] = 'done';
	return $job;
}
