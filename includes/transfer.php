<?php
/**
 * Takes a backup out of the server as one file, and brings it back.
 *
 * The file is a plain ZIP that holds the parts of the backup as they are. It is written while it is
 * sent, so it needs no room on the server.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Streams large files.

// What a password adds to a file inside a ZIP: see send_closed().
const CLOSED = 28;

/**
 * Whether this site accepts backups from outside. A backup brings code, as installing a plugin does.
 *
 * @return bool
 */
function can_upload() {
	return current_user_can( capability() ) && wp_is_file_mod_allowed( 'openplug_backup_upload' );
}

/**
 * Where an upload grows, piece after piece.
 *
 * @return string
 */
function upload_file() {
	return folder() . '/upload-' . key() . '-' . site() . '.part';
}

/**
 * Bytes around the parts of a ZIP file, for files of any size.
 *
 * @param string $name   Name inside the ZIP.
 * @param int    $size   Size.
 * @param string $crc    CRC32, in hexadecimal.
 * @param int    $time   Date.
 * @param int    $offset Where it starts in the ZIP.
 * @param bool   $closed Whether it is closed with a password, see send_closed().
 * @return string[] What goes before the file, and its line in the final list.
 */
function zip_entry( $name, $size, $crc, $time, $offset, $closed = false ) {
	$inside = $size + ( $closed ? CLOSED : 0 );
	$large  = $inside >= 0xFFFFFFFF || $offset >= 0xFFFFFFFF;
	$shown  = $large ? 0xFFFFFFFF : $size;
	$date  = getdate( $time );
	$stamp = pack( 'vv', $date['hours'] << 11 | $date['minutes'] << 5 | $date['seconds'] >> 1, max( 0, $date['year'] - 1980 ) << 9 | $date['mon'] << 5 | $date['mday'] );
	$common = $stamp . pack( 'VVVv', $closed ? 0 : hexdec( $crc ), $large ? 0xFFFFFFFF : $inside, $shown, strlen( $name ) );
	$about  = $closed ? pack( 'vvv', 0x9901, 7, 2 ) . 'AE' . pack( 'Cv', 3, 0 ) : ''; // AES with 256 bits, as most programs open it.
	$local  = ( $large ? pack( 'vvPP', 1, 16, $size, $inside ) : '' ) . $about;
	$list   = ( $large ? pack( 'vvPPP', 1, 24, $size, $inside, $offset ) : '' ) . $about;
	$needs  = $closed ? 51 : ( $large ? 45 : 20 );
	$flag   = $closed ? 1 : 0;
	$method = $closed ? 99 : 0;
	return array(
		"PK\x03\x04" . pack( 'vvv', $needs, $flag, $method ) . $common . pack( 'v', strlen( $local ) ) . $name . $local,
		"PK\x01\x02" . pack( 'vvvv', $needs, $needs, $flag, $method ) . $common . pack( 'vvvvVV', strlen( $list ), 0, 0, 0, 0, $large ? 0xFFFFFFFF : $offset ) . $name . $list,
	);
}

/**
 * Sends a file closed with a password, in the way of WinZip: salt, two letters to recognise a wrong
 * password, the content, and the proof that nobody changed it.
 *
 * @param string $path     Path of the file, or nothing.
 * @param string $text     Content, when there is no path.
 * @param string $password Password.
 */
function send_closed( $path, $text, $password ) {
	$salt = random_bytes( 16 );
	$keys = hash_pbkdf2( 'sha1', $password, $salt, 1000, 66, true );
	$sum  = hash_init( 'sha1', HASH_HMAC, substr( $keys, 32, 32 ) );
	$in   = '' === $path ? null : fopen( $path, 'rb' );
	$turn = 1;
	echo $salt . substr( $keys, 64 ); // phpcs:ignore WordPress.Security.EscapeOutput -- Content of a file.
	while ( ! connection_aborted() ) {
		if ( $in ) {
			$text = '';
			while ( strlen( $text ) < 262144 && ! feof( $in ) ) { // Whole, or the next piece would start in the middle of a block.
				$text .= fread( $in, 262144 - strlen( $text ) );
			}
		}
		if ( '' === $text ) {
			break;
		}
		$blocks = (int) ceil( strlen( $text ) / 16 );
		$count  = array();
		for ( $i = 0; $i < $blocks; $i++ ) {
			$count[] = $turn++;
			$count[] = 0;
		}
		$text ^= openssl_encrypt( pack( 'P*', ...$count ), 'aes-256-ecb', substr( $keys, 0, 32 ), OPENSSL_RAW_DATA | OPENSSL_ZERO_PADDING );
		hash_update( $sum, $text );
		echo $text; // phpcs:ignore WordPress.Security.EscapeOutput -- Content of a file.
		flush();
		$text = '';
	}
	if ( connection_aborted() ) {
		exit;
	}
	$in && fclose( $in );
	echo substr( hash_final( $sum, true ), 0, 10 ); // phpcs:ignore WordPress.Security.EscapeOutput -- Content of a file.
}

/**
 * Sends a backup as one ZIP file.
 *
 * @param array  $backup   Backup.
 * @param string $password Password to close it with, if any.
 */
function send_backup( array $backup, $password = '' ) {
	$closed = '' !== $password;
	$folder = folder() . '/' . $backup['id'];
	$pieces = array(); // Text to send, or the path of a file.
	$list   = '';
	$offset = 0;
	$count  = 0;
	foreach ( $backup['parts'] as $name => $size ) {
		if ( ! isset( $backup['sums'][ $name ] ) ) { // An older backup. An upload asks for them.
			$backup['sums'][ $name ] = array( hash_file( 'sha256', "$folder/$name" ), hash_file( 'crc32b', "$folder/$name" ) );
		}
	}
	$text   = wp_json_encode( $backup, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT );
	$files  = array( 'manifest.json' => strlen( $text ) ) + $backup['parts'];
	foreach ( $files as $name => $size ) {
		$path = 'manifest.json' === $name ? '' : "$folder/$name";
		$crc  = $path ? $backup['sums'][ $name ][1] : hash( 'crc32b', $text );

		list( $before, $line ) = zip_entry( $name, $size, $crc, $backup['created'], $offset, $closed );

		$pieces[] = array( $before, '', false );
		$pieces[] = array( $text, $path, $closed );
		$offset  += strlen( $before ) + $size + ( $closed ? CLOSED : 0 );
		$list    .= $line;
		++$count;
	}
	$end = '';
	if ( $offset + strlen( $list ) >= 0xFFFFFFFF ) {
		$end = "PK\x06\x06" . pack( 'PvvVVPPPP', 44, 45, 45, 0, 0, $count, $count, strlen( $list ), $offset ) . "PK\x06\x07" . pack( 'VPV', 0, $offset + strlen( $list ), 1 );
	}
	$end     .= "PK\x05\x06" . pack( 'vvvvVVv', 0, 0, $count, $count, strlen( $list ), min( 0xFFFFFFFF, $offset ), 0 );
	$pieces[] = array( $list . $end, '', false );

	start_download( sanitize_file_name( wp_parse_url( home_url(), PHP_URL_HOST ) . '-' . substr( $backup['id'], 0, 15 ) . '.zip' ), $offset + strlen( $list . $end ) );
	foreach ( $pieces as $piece ) {
		if ( $piece[2] ) {
			send_closed( $piece[1], $piece[0], $password );
		} elseif ( '' === $piece[1] ) {
			echo $piece[0]; // phpcs:ignore WordPress.Security.EscapeOutput -- Content of a file.
		} else {
			send_file( $piece[1] );
		}
	}
}

/**
 * Prepares the browser to receive a file.
 *
 * @param string $name File name.
 * @param int    $size Size.
 */
function start_download( $name, $size ) {
	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 0 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
	}
	ini_set( 'zlib.output_compression', 'Off' ); // phpcs:ignore WordPress.PHP.IniSet, Squiz.PHP.DiscouragedFunctions -- It would change the size.
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	nocache_headers();
	header( 'Content-Type: application/octet-stream' );
	header( 'Content-Disposition: attachment; filename="' . $name . '"' );
	header( 'Content-Length: ' . $size );
	header( 'X-Accel-Buffering: no' );
}

/**
 * Sends a file a little at a time, and stops when nobody receives it.
 *
 * @param string $path Path.
 */
function send_file( $path ) {
	$file = fopen( $path, 'rb' );
	while ( $file && ! feof( $file ) && ! connection_aborted() ) {
		echo fread( $file, MB_IN_BYTES ); // phpcs:ignore WordPress.Security.EscapeOutput -- Content of a file.
		flush();
	}
	if ( connection_aborted() ) {
		exit;
	}
	fclose( $file );
}

/**
 * Receives one piece of an upload.
 *
 * @param string $piece  Path of the piece.
 * @param int    $offset Where it goes.
 * @param int    $total  Size of the whole file.
 * @return int|\WP_Error Bytes received up to now.
 */
function receive( $piece, $offset, $total ) {
	if ( job() ) {
		return new \WP_Error( 'busy', __( 'Another backup or restore is running. Wait until it finishes.', 'openplug-backup' ) );
	}
	if ( ! prepare_folder() ) {
		return new \WP_Error( 'folder', __( 'The backup folder cannot be written. Check its permissions, or choose another one in the settings.', 'openplug-backup' ) );
	}
	$free = free_space();
	if ( $free && $free < $total - $offset ) {
		/* translators: 1: size needed, 2: size free. */
		return new \WP_Error( 'disk', sprintf( __( 'There is not enough room on the server: this backup needs %1$s and %2$s are free.', 'openplug-backup' ), size_format( $total, 1 ), size_format( $free, 1 ) ) );
	}
	$file = upload_file();
	$out  = fopen( $file, 'cb' );
	$in   = fopen( $piece, 'rb' );
	$size = (int) filesize( $piece );
	if ( ! $out || ! $in || ! flock( $out, LOCK_EX ) ) {
		return new \WP_Error( 'disk', __( 'The file could not be written. The disk may be full.', 'openplug-backup' ) );
	}
	// Read only now: the same piece may be on its way twice.
	$about = fstat( $out );
	if ( 0 !== $offset && $offset !== $about['size'] ) {
		return $about['size']; // An answer was lost: the page goes on from here.
	}
	ftruncate( $out, $offset );
	fseek( $out, $offset );
	if ( stream_copy_to_stream( $in, $out ) !== $size || ! fflush( $out ) || ! fclose( $out ) ) {
		wp_delete_file( $file );
		return new \WP_Error( 'disk', __( 'The file could not be written. The disk may be full.', 'openplug-backup' ) );
	}
	return $offset + $size;
}

/**
 * Whether there is a whole upload that waits for its password.
 *
 * @return bool
 */
function is_closed_upload() {
	$zip   = new \ZipArchive();
	$about = is_file( upload_file() ) && true === $zip->open( upload_file() ) ? $zip->statName( 'manifest.json' ) : null;
	return $about && ! empty( $about['encryption_method'] );
}

/**
 * Finds the password that opens an upload: the one of the settings, or the one typed.
 *
 * @param string $typed Password.
 * @return string Empty when neither is.
 */
function upload_password( $typed ) {
	$zip = new \ZipArchive();
	if ( true !== $zip->open( upload_file() ) ) {
		return '';
	}
	foreach ( array_filter( array( $typed, secret( 'lock' ) ) ) as $password ) {
		$zip->setPassword( $password );
		if ( is_array( json_decode( (string) $zip->getFromName( 'manifest.json', 5 * MB_IN_BYTES ), true ) ) ) {
			return $password;
		}
	}
	return '';
}

/**
 * Starts to unpack an upload.
 *
 * @param string $password What it is closed with, if it is not the password of the settings.
 * @return true|\WP_Error
 */
function start_unpack( $password = '' ) {
	$obstacle = obstacle();
	if ( $obstacle ) {
		return $obstacle;
	}
	$closed = is_closed_upload();
	if ( $closed ) {
		$password = upload_password( $password );
		if ( '' === $password ) {
			return new \WP_Error( 'password', __( 'This is not the password of this backup. Write the one it was closed with that day.', 'openplug-backup' ) );
		}
	}
	return begin(
		array(
			'type'     => 'upload',
			'origin'   => 'upload',
			'id'       => '',
			'token'    => random_word( 32 ),
			'phase'    => 'unpack',
			'password' => $closed ? encrypt( $password, 'fetch' ) : '',
			'started'  => time(),
			'at'       => array(),
			'parts'    => array(),
		)
	);
}

/**
 * Takes out of an upload the parts of the backup, and nothing else, and checks them.
 *
 * @param array $job Job.
 * @param float $end When to stop.
 * @return array
 * @throws \Exception When it is not a backup, or not a whole one.
 */
function unpack_step( $job, $end ) {
	$zip = new \ZipArchive();
	if ( true !== $zip->open( upload_file() ) ) {
		throw new \Exception( esc_html__( 'This file is not a backup downloaded from OPBackup, or it is not whole.', 'openplug-backup' ) );
	}
	$closed = ! empty( $job['password'] );
	$closed && $zip->setPassword( decrypt( $job['password'], 'fetch' ) );
	if ( '' === $job['id'] ) {
		// Some browsers open what they download. Zipped again, everything is inside a folder.
		$inside = '';
		for ( $i = 0; $i < min( 1000, $zip->numFiles ); $i++ ) { // phpcs:ignore WordPress.NamingConventions
			if ( preg_match( '~^([^/]+/)manifest\.json$~D', (string) $zip->getNameIndex( $i ), $found ) ) {
				$inside = $found[1];
			}
		}
		$inside   = false === $zip->locateName( 'manifest.json' ) ? $inside : '';
		$about    = $zip->statName( $inside . 'manifest.json' );
		$manifest = $about && $about['size'] < 5 * MB_IN_BYTES ? clean_manifest( json_decode( (string) $zip->getFromName( $inside . 'manifest.json' ), true ) ) : null;
		if ( ! $manifest || array_diff_key( $manifest['parts'], $manifest['sums'] ) ) {
			throw new \Exception( esc_html__( 'This file is not a backup downloaded from OPBackup.', 'openplug-backup' ) );
		}
		if ( is_file( folder() . "/{$manifest['id']}/manifest.json" ) ) {
			throw new \Exception( esc_html__( 'This backup is already in the list.', 'openplug-backup' ) );
		}
		$free = free_space();
		if ( $free && $free < $manifest['size'] ) {
			/* translators: 1: size needed, 2: size free. */
			throw new \Exception( esc_html( sprintf( __( 'There is not enough room on the server: this backup needs %1$s and %2$s are free.', 'openplug-backup' ), size_format( $manifest['size'], 1 ), size_format( $free, 1 ) ) ) );
		}
		wp_mkdir_p( folder() . '/' . $manifest['id'] );
		$job['id']       = $manifest['id'];
		$job['manifest'] = $manifest;
		$job['inside']   = $inside;
		return $job; // Written before going on: if a part is wrong, this folder goes.
	}
	$manifest = $job['manifest'];
	$folder   = folder() . '/' . $manifest['id'];
	$parts    = array_keys( $manifest['parts'] );
	$next     = isset( $job['at']['next'] ) ? $job['at']['next'] : 0;
	while ( isset( $parts[ $next ] ) && microtime( true ) < $end ) {
		$part = $parts[ $next ];
		$size = $manifest['parts'][ $part ];
		// Never more than the manifest says: a small ZIP can hold an endless file.
		if ( $closed ) { // Some versions of PHP forget the password when they read little by little.
			$about = $zip->statName( $part );
			$whole = $about && $about['size'] === $size && $zip->extractTo( $folder, $part );
		} else {
			$in    = $zip->getStream( $job['inside'] . $part );
			$out   = fopen( "$folder/$part", 'wb' );
			$whole = $in && $out && stream_copy_to_stream( $in, $out, $size + 1 ) === $size && fclose( $out );
		}
		if ( ! $whole || hash_file( 'sha256', "$folder/$part" ) !== $manifest['sums'][ $part ][0] ) {
			/* translators: %s: file name. */
			throw new \Exception( esc_html( sprintf( __( '%s is damaged or missing in this file. Download the backup again, then upload it.', 'openplug-backup' ), $part ) ) );
		}
		++$next;
	}
	$zip->close();
	$job['at']       = array( 'next' => $next );
	$job['progress'] = 100 * $next / max( 1, count( $parts ) );
	if ( $next >= count( $parts ) ) {
		// Marked to stay: being old, the next automatic backup would delete it at once.
		write_json(
			$folder . '/manifest.json',
			array(
				'origin'  => 'upload',
				'kept'    => true,
				'checked' => time(),
				'bad'     => array(),
				'taken'   => time(), // Somebody has it elsewhere.
			) + $manifest
		);
		wp_delete_file( upload_file() );
		$job['phase'] = 'done';
	}
	return $job;
}
