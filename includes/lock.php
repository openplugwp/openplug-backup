<?php
/**
 * Passwords: how those of your storage are kept, and how a copy is closed before it leaves the server.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions -- Base64 only turns bytes into text.

add_filter( 'pre_update_option_openplug_backup', __NAMESPACE__ . '\\protect_secrets', 10, 2 );

// How many times the password is worked on before it becomes a key: it slows down who tries them all.
const ROUNDS = 600000;

// Settings that are secrets.
const SECRETS = array( 's3_secret', 'dav_password', 'lock' );

/**
 * What a secret is for. One that is for a server is never sent to another: whoever gets into the dashboard
 * could change the address, and receive it.
 *
 * @param array  $values Settings.
 * @param string $key    One of SECRETS.
 * @return string
 */
function purpose( array $values, $key ) {
	$names = array(
		's3_secret'    => array( 's3_address', 's3_key' ),
		'dav_password' => array( 'dav_address', 'dav_user' ),
		'lock'         => array(),
	);
	$text  = $key;
	foreach ( $names[ $key ] as $name ) {
		$text .= '|' . ( isset( $values[ $name ] ) ? $values[ $name ] : '' );
	}
	return $text;
}

/**
 * Key for what is kept in the settings, from those of wp-config.php.
 *
 * @param string $purpose See purpose().
 * @return string
 */
function secret_key( $purpose ) {
	return hash_hmac( 'sha256', 'openplug-backup|' . $purpose, wp_salt( 'secure_auth' ), true );
}

/**
 * Closes a secret.
 *
 * @param string $text    Text.
 * @param string $purpose See purpose().
 * @return string
 */
function encrypt( $text, $purpose ) {
	$nonce = random_bytes( SODIUM_CRYPTO_SECRETBOX_NONCEBYTES );
	return 'v1:' . base64_encode( $nonce . sodium_crypto_secretbox( $text, $nonce, secret_key( $purpose ) ) );
}

/**
 * Opens a secret.
 *
 * @param mixed  $stored  What is kept.
 * @param string $purpose See purpose().
 * @return string Empty when the keys of wp-config.php are not the same any more, as after moving a site.
 */
function decrypt( $stored, $purpose ) {
	$raw = is_string( $stored ) && 0 === strpos( $stored, 'v1:' ) ? base64_decode( substr( $stored, 3 ), true ) : false;
	if ( ! $raw || strlen( $raw ) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES ) {
		return '';
	}
	$text = sodium_crypto_secretbox_open( substr( $raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), substr( $raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES ), secret_key( $purpose ) );
	return false === $text ? '' : $text;
}

/**
 * One of the secrets, open.
 *
 * @param string $key One of SECRETS.
 * @return string
 */
function secret( $key ) {
	return decrypt( settings()->get( $key ), purpose( settings()->get(), $key ) );
}

/**
 * Cleans a secret typed in a form. An empty field keeps the one there is. protect_secrets() closes it.
 *
 * @param mixed $value Typed.
 * @param mixed $old   The one there is.
 * @return string
 */
function clean_secret( $value, $old ) {
	$value = is_string( $value ) ? trim( $value ) : '';
	return '' === $value || strlen( $value ) > 1000 ? (string) $old : 'new:' . $value;
}

/**
 * Closes the new secrets before the settings are written.
 *
 * @param mixed $values New settings.
 * @param mixed $old    Old settings.
 * @return mixed
 */
function protect_secrets( $values, $old ) {
	foreach ( is_array( $values ) ? SECRETS : array() as $key ) {
		$now = isset( $values[ $key ] ) && is_string( $values[ $key ] ) ? $values[ $key ] : '';
		if ( 0 === strpos( $now, 'new:' ) ) {
			$values[ $key ] = encrypt( substr( $now, 4 ), purpose( $values, $key ) );
			if ( 'lock' === $key ) {
				$values['lock_salt'] = bin2hex( random_bytes( 16 ) );
			}
		} elseif ( '' !== $now && is_array( $old ) && purpose( $values, $key ) !== purpose( $old, $key ) ) {
			$values[ $key ] = '';
			if ( function_exists( 'add_settings_error' ) ) {
				add_settings_error( 'openplug_backup', 'secret', __( 'Settings saved. The address or the user of your storage changed, so the password kept for the old one was deleted. Write it again.', 'openplug-backup' ), 'warning' );
			}
		}
	}
	if ( is_array( $values ) && ! empty( $values['locked'] ) && ( empty( $values['lock'] ) || ! can_lock() ) ) {
		$values['locked'] = 0;
		if ( function_exists( 'add_settings_error' ) ) {
			add_settings_error( 'openplug_backup', 'lock', can_lock() ? __( 'The copies still leave open: choose their password, of at least 10 characters.', 'openplug-backup' ) : __( 'This server cannot close copies with a password: it lacks the PHP openssl extension. Ask your hosting to turn it on.', 'openplug-backup' ) );
		}
	}
	return $values;
}

/**
 * Cleans the password of the copies.
 *
 * @param mixed $value Typed.
 * @param mixed $old   The one there is.
 * @return string
 */
function clean_lock( $value, $old ) {
	$value = is_string( $value ) ? trim( $value ) : '';
	if ( '' !== $value && strlen( $value ) < 10 ) {
		add_settings_error( 'openplug_backup', 'lock', __( 'The password of the copies was not changed: it needs at least 10 characters.', 'openplug-backup' ) );
		return (string) $old;
	}
	return clean_secret( $value, $old );
}

/**
 * Whether this server can close a copy with a password.
 *
 * @return bool
 */
function can_lock() {
	return function_exists( 'openssl_encrypt' ) && in_array( 'aes-256-gcm', openssl_get_cipher_methods(), true ) && in_array( 'aes-256-ecb', openssl_get_cipher_methods(), true );
}

/**
 * The password of the copies that leave the server.
 *
 * @return string Empty when they leave open.
 * @throws \Exception When they should be closed, and can't. They must not leave open then.
 */
function lock_password() {
	if ( ! settings()->get( 'locked' ) ) {
		return '';
	}
	$password = secret( 'lock' );
	if ( '' === $password || ! can_lock() ) {
		throw new \Exception( esc_html__( 'The password of the copies cannot be read any more, because the keys in wp-config.php have changed. Write it again in the settings.', 'openplug-backup' ) );
	}
	return $password;
}

/**
 * How a copy is closed: what is needed, with the password, to open it.
 *
 * @param string $password Password.
 * @param string $salt     Hexadecimal.
 * @return array{salt:string,rounds:int,check:string}
 */
function lock_about( $password, $salt ) {
	return array(
		'salt'   => $salt,
		'rounds' => ROUNDS,
		'check'  => lock_check( lock_key( $password, $salt, ROUNDS ) ),
	);
}

/**
 * Key made from a password.
 *
 * @param string $password Password.
 * @param string $salt     Hexadecimal.
 * @param int    $rounds   See ROUNDS.
 * @return string
 */
function lock_key( $password, $salt, $rounds ) {
	static $keys = array();
	$name = md5( "$salt|$rounds|$password" );
	if ( ! isset( $keys[ $name ] ) ) { // It takes about half a second, on purpose.
		$keys[ $name ] = hash_pbkdf2( 'sha256', $password, (string) hex2bin( $salt ), $rounds, 32, true );
	}
	return $keys[ $name ];
}

/**
 * A word that says whether a password is the right one, without saying which it is.
 *
 * @param string $key See lock_key().
 * @return string
 */
function lock_check( $key ) {
	return hash_hmac( 'sha256', 'openplug-backup', $key );
}

/**
 * The key of a closed copy, if the password is the right one.
 *
 * @param mixed  $about    See lock_about(), as it came from outside.
 * @param string $password Password.
 * @return string Empty when it is wrong.
 */
function open_lock( $about, $password ) {
	if ( '' === $password || ! can_lock() || ! isset( $about['salt'], $about['rounds'], $about['check'] ) || ! is_string( $about['salt'] ) || ! is_string( $about['check'] ) || ! preg_match( '/^[0-9a-f]{32}$/D', $about['salt'] ) ) {
		return '';
	}
	$key = lock_key( $password, $about['salt'], min( 5000000, max( 1, (int) $about['rounds'] ) ) );
	return hash_equals( lock_check( $key ), $about['check'] ) ? $key : '';
}

/**
 * Closes a piece of a file.
 *
 * @param string $text  Piece.
 * @param string $key   See lock_key().
 * @param string $about What it is. A piece can't be passed for another.
 * @return string
 * @throws \Exception When it can't be done.
 */
function close_piece( $text, $key, $about ) {
	$nonce  = random_bytes( 12 );
	$tag    = '';
	$closed = openssl_encrypt( $text, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $nonce, $tag, $about );
	if ( false === $closed || 16 !== strlen( $tag ) ) {
		throw new \Exception( esc_html__( 'This server could not close the copy with your password, so it was not sent.', 'openplug-backup' ) );
	}
	return $nonce . $tag . $closed;
}

/**
 * Opens a piece.
 *
 * @param string $closed Piece.
 * @param string $key    See lock_key().
 * @param string $about  What it must be.
 * @return string
 * @throws \Exception When it is not that one, or somebody changed it.
 */
function open_piece( $closed, $key, $about ) {
	$text = strlen( $closed ) < 28 ? false : openssl_decrypt( substr( $closed, 28 ), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, substr( $closed, 0, 12 ), substr( $closed, 12, 16 ), $about );
	if ( false === $text ) {
		throw new \Exception( esc_html__( 'A piece of this copy is damaged. Nothing on the site has changed.', 'openplug-backup' ) );
	}
	return $text;
}
