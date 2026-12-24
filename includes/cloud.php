<?php
/**
 * Talks to the storage that the owner of the site has chosen: S3 or compatible, or WebDAV.
 *
 * Both are used in the same few ways: write a small file, read it, copy it, delete it, list folders.
 * Large files travel in pieces, so that each request is short and what is stopped goes on from there.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

add_action( 'update_option_openplug_backup', __NAMESPACE__ . '\\try_cloud', 20, 2 );
add_action( 'add_option_openplug_backup', __NAMESPACE__ . '\\try_new_cloud', 20, 2 );

// Folder of all our backups in a storage. Inside there is one for each site.
const CLOUD = 'openplug-backups';

// Size of the pieces in which files travel.
const PIECE = 10485760;

/**
 * An answer that says that something is not there.
 */
class Not_There extends \Exception {} // phpcs:ignore Generic.Files.OneObjectStructurePerFile

/**
 * Where copies go, with what is needed to get in.
 *
 * @param array|null $values Settings, or null for the saved ones. Secrets can be new ones, as clean_secret() leaves them.
 * @return array|null Null when copies stay only on this server, or something is missing.
 */
function place( $values = null ) {
	$values = ( $values ? $values : array() ) + settings()->get();
	$open   = function ( $key ) use ( $values ) {
		$stored = (string) $values[ $key ];
		return 0 === strpos( $stored, 'new:' ) ? substr( $stored, 4 ) : decrypt( $stored, purpose( $values, $key ) );
	};
	if ( 's3' === $values['where'] ) {
		$place = array(
			'type'    => 's3',
			// Some services show the address with the name of the bucket already in front.
			'address' => preg_replace( '~^(https?://)' . preg_quote( $values['s3_bucket'], '~' ) . '\.(?=[^/]*\.)~i', '$1', $values['s3_address'] ),
			'bucket'  => $values['s3_bucket'],
			'user'    => $values['s3_key'],
			'secret'  => $open( 's3_secret' ),
			'region'  => $values['s3_region'] ? $values['s3_region'] : region_of( $values['s3_address'] ),
		);
	} elseif ( 'webdav' === $values['where'] ) {
		$place = array(
			'type'    => 'webdav',
			'address' => $values['dav_address'],
			'bucket'  => '-',
			'user'    => $values['dav_user'],
			'secret'  => $open( 'dav_password' ),
			'region'  => '-',
		);
	} else {
		return null;
	}
	return in_array( '', $place, true ) ? null : $place;
}

/**
 * Whether copies should go somewhere else too, also when something is missing to do it.
 *
 * @return bool
 */
function wants_cloud() {
	return in_array( settings()->get( 'where' ), array( 's3', 'webdav' ), true );
}

/**
 * What tells one storage from another. What is in the old one can't be reached from the new one.
 *
 * @param array $place See place().
 * @return string
 */
function place_mark( array $place ) {
	return substr( md5( "{$place['type']}|{$place['address']}|{$place['bucket']}|{$place['user']}" ), 0, 12 );
}

/**
 * Name of the storage for people.
 *
 * @return string
 */
function place_name() {
	$address = 's3' === settings()->get( 'where' ) ? settings()->get( 's3_address' ) : settings()->get( 'dav_address' );
	return (string) wp_parse_url( (string) $address, PHP_URL_HOST );
}

/**
 * Region of an S3 service, from its address. When it is wrong the service says the right one.
 *
 * @param string $address Address.
 * @return string
 */
function region_of( $address ) {
	$host = (string) wp_parse_url( $address, PHP_URL_HOST );
	if ( preg_match( '/\.r2\.cloudflarestorage\.com$/', $host ) ) {
		return 'auto';
	}
	if ( preg_match( '/(?:^|\.)s3[.-](?:dualstack\.)?([a-z0-9]+-[a-z0-9-]+)\./', $host, $found ) || preg_match( '/^([a-z]{3}\d)\.(?:digitaloceanspaces|your-objectstorage)\.com$/', $host, $found ) ) {
		return $found[1];
	}
	return 'us-east-1';
}

/**
 * Cleans the address of a storage.
 *
 * @param mixed $value Typed.
 * @param mixed $old   The one there is.
 * @return string
 */
function clean_address( $value, $old ) {
	$value = is_string( $value ) ? trim( $value ) : '';
	if ( '' === $value ) {
		return '';
	}
	if ( ! preg_match( '~^[a-z]+://~i', $value ) ) {
		$value = 'https://' . $value; // Services often show only the name of the server.
	}
	$url   = untrailingslashit( esc_url_raw( strtok( $value, '?#' ), array( 'https', 'http' ) ) );
	$parts = wp_parse_url( $url );
	if ( ! $url || empty( $parts['host'] ) || isset( $parts['user'] ) ) {
		add_settings_error( 'openplug_backup', 'address', __( 'This is not the address of a storage. It starts with https://', 'openplug-backup' ) );
		return (string) $old;
	}
	// Your password travels in it. On this same machine nobody is in between.
	if ( 'http' === $parts['scheme'] && ! in_array( $parts['host'], array( 'localhost', '127.0.0.1' ), true ) ) {
		add_settings_error( 'openplug_backup', 'address', __( 'The address of the storage has to start with https://, or your password could be read on its way.', 'openplug-backup' ) );
		return (string) $old;
	}
	return $url;
}

/**
 * Folder of a site in the storage, from its address.
 *
 * @return string
 */
function cloud_home() {
	$address = wp_parse_url( home_url( '/' ) );
	$name    = strtolower( $address['host'] . ( isset( $address['port'] ) ? '-' . $address['port'] : '' ) . '-' . ( isset( $address['path'] ) ? $address['path'] : '' ) );
	return trim( preg_replace( '/[^a-z0-9.-]+|-{2,}/', '-', $name ), '-.' );
}

/**
 * Whether a name of a folder of the storage is one that we give.
 *
 * @param string $name Name.
 * @return bool
 */
function is_cloud_name( $name ) {
	return is_string( $name ) && preg_match( '/^[a-z0-9][a-z0-9.-]{0,250}$/D', $name ) && false === strpos( $name, '..' );
}

/**
 * Address of something in the storage.
 *
 * @param array  $place See place().
 * @param string $path  Path.
 * @return string
 */
function cloud_url( array $place, $path ) {
	return $place['address'] . ( 's3' === $place['type'] ? '/' . rawurlencode( $place['bucket'] ) : '' ) . ( '' === $path ? '' : '/' . implode( '/', array_map( 'rawurlencode', explode( '/', $path ) ) ) );
}

/**
 * Asks the storage something.
 *
 * @param array  $place   See place(). Gets the right region, if the service says it.
 * @param string $method  Method.
 * @param string $path    Path.
 * @param string $body    What to send.
 * @param array  $headers Headers, with small letters.
 * @param array  $query   What goes after the question mark.
 * @return array{status:int,body:string,headers:array}
 * @throws \Exception When there is no answer.
 */
function cloud_request( array &$place, $method, $path, $body = '', array $headers = array(), array $query = array() ) {
	$url = cloud_url( $place, $path );
	ksort( $query );
	$query = implode( '&', array_map(
		function ( $name, $value ) {
			return rawurlencode( $name ) . '=' . rawurlencode( $value );
		},
		array_keys( $query ),
		$query
	) );
	for ( $turn = 0; $turn < 2; $turn++ ) {
		$all   = 's3' === $place['type'] ? sign( $place, $method, $url, $query, $body, $headers ) : $headers + array(
			'authorization' => 'Basic ' . base64_encode( $place['user'] . ':' . $place['secret'] ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As the protocol wants.
		);
		$reply = wp_remote_request(
			$url . ( '' === $query ? '' : '?' . $query ),
			array(
				'method'              => $method,
				'timeout'             => 60,
				'redirection'         => 0, // The password must not go to another server.
				'headers'             => $all + array(
					'content-type'    => 'application/octet-stream',
					'accept-encoding' => 'identity', // Made smaller on its way, its length would not be the one we wrote.
				),
				'body'                => '' === $body ? null : $body,
				'limit_response_size' => PIECE + MB_IN_BYTES,
			)
		);
		if ( is_wp_error( $reply ) ) {
			/* translators: 1: name of a server, 2: error. */
			throw new \Exception( esc_html( sprintf( __( '%1$s did not answer: %2$s', 'openplug-backup' ), (string) wp_parse_url( $place['address'], PHP_URL_HOST ), $reply->get_error_message() ) ) );
		}
		$answer = array(
			'status'  => (int) wp_remote_retrieve_response_code( $reply ),
			'body'    => (string) wp_remote_retrieve_body( $reply ),
			'headers' => array(
				'region' => (string) wp_remote_retrieve_header( $reply, 'x-amz-bucket-region' ),
				'length' => (string) wp_remote_retrieve_header( $reply, 'content-length' ),
			),
		);
		$region = $answer['headers']['region'];
		if ( '' === $region && $answer['status'] >= 300 && preg_match( '~<Region>([a-z0-9-]{2,40})</Region>~', $answer['body'], $found ) ) {
			$region = $found[1];
		}
		if ( 's3' !== $place['type'] || $answer['status'] < 300 || '' === $region || $region === $place['region'] || ! preg_match( '/^[a-z0-9-]{2,40}$/D', $region ) ) {
			break;
		}
		$place['region'] = $region; // The service knows it better.
	}
	return $answer;
}

/**
 * Headers that prove to an S3 service who is asking. Version 4 of its signature.
 *
 * @param array  $place   See place().
 * @param string $method  Method.
 * @param string $url     Address.
 * @param string $query   What goes after the question mark, in order.
 * @param string $body    What is sent. The service refuses it if it changes on its way.
 * @param array  $headers Other headers, with small letters.
 * @return array
 */
function sign( array $place, $method, $url, $query, $body, array $headers ) {
	$parts = wp_parse_url( $url );
	$time  = gmdate( 'Ymd\THis\Z' );
	$scope = substr( $time, 0, 8 ) . '/' . $place['region'] . '/s3/aws4_request';
	$hash  = hash( 'sha256', $body );
	$sent  = $headers + array(
		'content-type'         => 'application/octet-stream',
		'x-amz-content-sha256' => $hash,
		'x-amz-date'           => $time,
	);
	$known = $sent + array( 'host' => $parts['host'] . ( isset( $parts['port'] ) ? ':' . $parts['port'] : '' ) );
	ksort( $known );
	$lines = '';
	foreach ( $known as $name => $value ) {
		$lines .= $name . ':' . trim( $value ) . "\n";
	}
	$names = implode( ';', array_keys( $known ) );
	$text  = "AWS4-HMAC-SHA256\n$time\n$scope\n" . hash( 'sha256', "$method\n{$parts['path']}\n$query\n$lines\n$names\n$hash" );
	$key   = 'AWS4' . $place['secret'];
	foreach ( explode( '/', $scope ) as $piece ) {
		$key = hash_hmac( 'sha256', $piece, $key, true );
	}
	return $sent + array( 'authorization' => "AWS4-HMAC-SHA256 Credential={$place['user']}/$scope, SignedHeaders=$names, Signature=" . hash_hmac( 'sha256', $text, $key ) );
}

/**
 * What an answer that is not good means, and what to do.
 *
 * @param array $place  See place().
 * @param array $answer See cloud_request().
 * @return \Exception
 */
function cloud_error( array $place, array $answer ) {
	$status = $answer['status'];
	$code   = preg_match( '~<Code>(\w+)</Code>~', $answer['body'], $found ) ? $found[1] : '';
	if ( 'NoSuchBucket' === $code ) {
		/* translators: %s: name of a bucket. */
		$text = sprintf( __( 'There is no bucket with the name "%s". Create it in your storage, or correct the name.', 'openplug-backup' ), $place['bucket'] );
	} elseif ( 'InvalidAccessKeyId' === $code ) {
		$text = __( 'Your storage does not know this access key. Copy it again from there.', 'openplug-backup' );
	} elseif ( 'SignatureDoesNotMatch' === $code ) {
		$text = __( 'Your storage did not accept the secret key. Copy it again from there.', 'openplug-backup' );
	} elseif ( 'RequestTimeTooSkewed' === $code ) {
		$text = __( 'The clock of your web server is wrong, and the storage refuses it. Ask your hosting to correct it.', 'openplug-backup' );
	} elseif ( 404 === $status || 409 === $status ) {
		return new Not_There( esc_html__( 'It is not in your storage any more, or the address of the storage is not the right one.', 'openplug-backup' ) );
	} elseif ( 401 === $status || ( 403 === $status && 'webdav' === $place['type'] ) ) {
		$text = __( 'Your storage did not accept the username or the password. Some services want a password made for apps: look in the security settings of your account.', 'openplug-backup' );
	} elseif ( 403 === $status ) {
		$text = __( 'Your storage did not allow it. The key needs to be able to read, write, list and delete in the bucket.', 'openplug-backup' );
	} elseif ( $status >= 300 && $status < 400 ) {
		$text = __( 'Your storage sends to another address. Copy the address again from the page of your service.', 'openplug-backup' );
	} elseif ( 507 === $status || 'QuotaExceeded' === $code ) {
		$text = __( 'Your storage is full. Make room there, or keep fewer backups.', 'openplug-backup' );
	} elseif ( 413 === $status ) {
		$text = __( 'Your storage does not accept files of 10 MB. Ask who runs it to raise the limit.', 'openplug-backup' );
	} else {
		/* translators: %s: number and name of an error. */
		$text = sprintf( __( 'Your storage answered with an error: %s. It may be only for a while.', 'openplug-backup' ), trim( $status . ' ' . $code ) );
	}
	return new \Exception( esc_html( $text ) );
}

/**
 * Writes a file in the storage, and sees that it is whole.
 *
 * @param array  $place See place().
 * @param string $path  Path.
 * @param string $body  Content.
 * @throws \Exception When it is not there.
 */
function cloud_put( array &$place, $path, $body ) {
	$answer = cloud_request( $place, 'PUT', $path, $body );
	if ( $answer['status'] < 200 || $answer['status'] > 299 ) {
		throw cloud_error( $place, $answer ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped there.
	}
	if ( 'webdav' === $place['type'] ) { // An S3 service has compared the content by itself, see sign().
		$answer = cloud_request( $place, 'HEAD', $path );
		if ( 404 === $answer['status'] || ( 200 === $answer['status'] && '' !== $answer['headers']['length'] && (int) $answer['headers']['length'] !== strlen( $body ) ) ) {
			throw new \Exception( esc_html__( 'Your storage did not keep the whole file. It may be full.', 'openplug-backup' ) );
		}
	}
}

/**
 * Reads a file of the storage.
 *
 * @param array  $place See place().
 * @param string $path  Path.
 * @return string
 * @throws \Exception When it can't be read.
 */
function cloud_get( array &$place, $path ) {
	$answer = cloud_request( $place, 'GET', $path );
	if ( 200 !== $answer['status'] ) {
		throw cloud_error( $place, $answer ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped there.
	}
	return $answer['body'];
}

/**
 * Deletes a file of the storage. One that is not there is as good.
 *
 * @param array  $place See place().
 * @param string $path  Path.
 * @throws \Exception When it can't be deleted.
 */
function cloud_delete( array &$place, $path ) {
	$answer = cloud_request( $place, 'DELETE', $path );
	if ( $answer['status'] > 299 && 404 !== $answer['status'] ) {
		throw cloud_error( $place, $answer ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped there.
	}
}

/**
 * Copies a file inside the storage, without sending it again.
 *
 * @param array  $place See place().
 * @param string $from  Path.
 * @param string $to    New path.
 * @return bool Whether the service did it.
 */
function cloud_copy( array &$place, $from, $to ) {
	if ( 's3' === $place['type'] ) {
		$answer = cloud_request( $place, 'PUT', $to, '', array( 'x-amz-copy-source' => wp_parse_url( cloud_url( $place, $from ), PHP_URL_PATH ) ) );
		return 200 === $answer['status'] && false === strpos( $answer['body'], '<Error>' ); // It can fail with a good status.
	}
	$answer = cloud_request(
		$place,
		'COPY',
		$from,
		'',
		array(
			'destination' => cloud_url( $place, $to ),
			'overwrite'   => 'T',
		)
	);
	return in_array( $answer['status'], array( 201, 204 ), true );
}

/**
 * Makes a folder, with those above it. S3 has none: the names of the files are enough.
 *
 * @param array  $place See place().
 * @param string $path  Path.
 * @throws \Exception When it can't be made.
 */
function cloud_folder( array &$place, $path ) {
	$made = '';
	foreach ( 'webdav' === $place['type'] ? explode( '/', $path ) : array() as $name ) {
		$made  .= ( '' === $made ? '' : '/' ) . $name;
		$answer = cloud_request( $place, 'MKCOL', $made );
		if ( ! in_array( $answer['status'], array( 200, 201, 405, 301 ), true ) ) { // 405, and 301 on some: it is there.
			throw cloud_error( $place, $answer ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped there.
		}
	}
}

/**
 * Names of the folders inside a folder.
 *
 * @param array  $place See place().
 * @param string $path  Path.
 * @return string[] Only names that we give, see is_cloud_name().
 * @throws \Exception When it can't be read.
 */
function cloud_list( array &$place, $path ) {
	$names = array();
	if ( 's3' === $place['type'] ) {
		$next = '';
		do {
			$answer = cloud_request(
				$place,
				'GET',
				'',
				'',
				array(),
				array(
					'list-type' => '2',
					'prefix'    => $path . '/',
					'delimiter' => '/',
				) + ( '' === $next ? array() : array( 'continuation-token' => $next ) )
			);
			if ( 200 !== $answer['status'] ) {
				throw cloud_error( $place, $answer ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped there.
			}
			preg_match_all( '~<CommonPrefixes>\s*<Prefix>([^<]+)</Prefix>~', $answer['body'], $found );
			$names = array_merge( $names, $found[1] );
			$next  = preg_match( '~<NextContinuationToken>([^<]+)</NextContinuationToken>~', $answer['body'], $token ) ? html_entity_decode( $token[1] ) : '';
		} while ( '' !== $next && count( $names ) < 5000 );
	} else {
		$answer = cloud_request( $place, 'PROPFIND', $path, '', array( 'depth' => '1' ) );
		if ( 404 === $answer['status'] ) {
			return array();
		}
		if ( 207 !== $answer['status'] ) {
			throw cloud_error( $place, $answer ); // phpcs:ignore WordPress.Security.EscapeOutput -- Escaped there.
		}
		preg_match_all( '~<(?:\w+:)?href[^>]*>([^<]+)</~i', $answer['body'], $found );
		$names = $found[1];
	}
	$clean = array();
	foreach ( $names as $name ) {
		$name = basename( rtrim( rawurldecode( html_entity_decode( $name ) ), '/' ) );
		if ( is_cloud_name( $name ) && basename( $path ) !== $name ) {
			$clean[] = $name;
		}
	}
	return array_values( array_unique( $clean ) );
}

/**
 * Tries a storage for real: writes a small file, reads it, deletes it.
 *
 * @param array|null $place See place().
 * @return string What is wrong, or nothing.
 */
function cloud_problem( $place ) {
	if ( ! $place ) {
		return __( 'Fill in every field of your storage.', 'openplug-backup' );
	}
	$region = $place['region'];
	$text   = 'Written by OPBackup to try this storage. ' . wp_generate_password( 20, false );
	$path   = CLOUD . '/test-' . strtolower( wp_generate_password( 12, false ) ) . '.txt';
	try {
		cloud_folder( $place, CLOUD );
		cloud_put( $place, $path, $text );
		if ( cloud_get( $place, $path ) !== $text ) {
			return __( 'Your storage gave back something else than what was written there.', 'openplug-backup' );
		}
		cloud_delete( $place, $path );
		cloud_list( $place, CLOUD );
	} catch ( \Exception $error ) {
		return wp_specialchars_decode( $error->getMessage(), ENT_QUOTES );
	}
	if ( 's3' === $place['type'] && $region !== $place['region'] ) {
		settings()->update( array( 's3_region' => $place['region'] ) );
	}
	return '';
}

/**
 * Whether the storage has just been tried in this request, by the first steps.
 *
 * @param bool $done Whether to say that it has been.
 * @return bool
 */
function is_tried( $done = false ) {
	static $tried = false;
	$tried = $tried || $done;
	return $tried;
}

/**
 * Tries the storage as soon as somebody changes it, while they are there to read how it went.
 *
 * @param mixed $old Old settings.
 * @param mixed $new New settings.
 */
function try_cloud( $old, $new ) {
	static $busy = false;
	$sure = is_tried();
	$own  = array( 'where', 's3_address', 's3_bucket', 's3_key', 's3_secret', 'dav_address', 'dav_user', 'dav_password' );
	$cut = function ( $values ) use ( $own ) {
		return array_intersect_key( is_array( $values ) ? $values : array(), array_flip( $own ) );
	};
	if ( $busy || ! is_admin() || ! wants_cloud() || $cut( $old ) == $cut( $new ) ) { // phpcs:ignore WordPress.PHP.StrictComparisons, Universal.Operators.StrictComparisons -- In any order.
		return;
	}
	$busy = true;
	if ( ! empty( $old['s3_region'] ) && isset( $old['s3_address'], $new['s3_address'] ) && $old['s3_address'] !== $new['s3_address'] ) {
		settings()->update( array( 's3_region' => '' ) ); // Of the service of before.
	}
	$wrong = $sure ? '' : cloud_problem( place() );
	$busy  = false;
	reset_care();
	if ( '' === $wrong ) {
		look_away();
		plan_care( 5 );
	}
	if ( ! $sure && function_exists( 'add_settings_error' ) ) {
		'' === $wrong
			? add_settings_error( 'openplug_backup', 'cloud', __( 'Settings saved. Your storage works: a test file was written, read and deleted. New backups go there too.', 'openplug-backup' ), 'success' )
			/* translators: %s: what is wrong. */
			: add_settings_error( 'openplug_backup', 'cloud', sprintf( __( 'Settings saved, but copies can\'t go to your storage yet. %s', 'openplug-backup' ), $wrong ), 'error' );
	}
}

/**
 * The same, the first time the settings are written.
 *
 * @param string $name  Option.
 * @param mixed  $value Settings.
 */
function try_new_cloud( $name, $value ) {
	try_cloud( array(), $value );
}
