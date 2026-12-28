<?php
/**
 * OPBackup: repairs a site that does not open.
 *
 * Put this file in the folder of WordPress, where wp-config.php is, and open it in the browser. It starts
 * WordPress with OPBackup alone, without the other plugins and the theme, and lets you go back from an
 * update or restore a backup. It works for one day, then deletes itself.
 *
 * The long name it is downloaded with is its key. With another name, as when it is taken from the folder of the
 * plugin, it asks for the password of the database, which is in wp-config.php.
 *
 * Beside the plugin, where there is no WordPress to start, it does nothing.
 *
 * @package OpenPlug\Backup
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.NoSilencedErrors, WordPress.PHP.IniSet, WordPress.PHP.DevelopmentFunctions, WordPress.Security.NonceVerification, WordPress.Security.ValidatedSanitizedInput, WordPress.Security.EscapeOutput -- WordPress may not be there. Every text is escaped with openplug_rescue_text(), every action needs a key.

// It runs only by itself and beside wp-load.php: opened in the folder of the plugin, or from inside WordPress, it stops.
if ( ! defined( 'ABSPATH' ) ) {
	if ( ! is_file( __DIR__ . '/wp-load.php' ) ) {
		exit;
	}
} else {
	exit;
}

ini_set( 'display_errors', '0' ); // They would show paths. What matters is said below.
header( 'Cache-Control: no-store' );
header( 'X-Robots-Tag: noindex' );
header( 'Referrer-Policy: no-referrer' );
header( 'X-Frame-Options: DENY' );

if ( filectime( __FILE__ ) < time() - 86400 ) {
	@unlink( __FILE__ );
	openplug_rescue_page( 'This file has expired', '<p>It worked for one day, so that nobody else can use it. If you still need it, upload it again.</p>' );
}

/**
 * Makes a text safe to print.
 *
 * @param string $text Text.
 * @return string
 */
function openplug_rescue_text( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Prints the page and ends.
 *
 * @param string $title Title.
 * @param string $html  Content, already escaped.
 * @param bool   $again Whether the page goes on by itself.
 */
function openplug_rescue_page( $title, $html, $again = false ) {
	$GLOBALS['openplug_rescue_done'] = true;
	while ( ob_get_level() ) {
		ob_end_clean();
	}
	headers_sent() || header( 'Content-Type: text/html; charset=utf-8' );
	echo '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width"><meta name="robots" content="noindex">' . ( $again ? '<meta http-equiv="refresh" content="1;url=?go=1">' : '' );
	echo '<title>' . openplug_rescue_text( $title ) . '</title><style>body{max-width:640px;margin:48px auto;padding:0 20px;font:16px/1.6 system-ui,sans-serif;color:#1d2327;background:#f6f7f7}section{margin:24px 0;padding:20px 24px;background:#fff;border:1px solid #dcdcde;border-radius:8px}h1{font-size:26px}h2{margin-top:0;font-size:18px}button,.button{padding:8px 16px;font:inherit;color:#fff;background:#2271b1;border:0;border-radius:4px;cursor:pointer;text-decoration:none}button.quiet{color:#2271b1;background:none;border:1px solid #2271b1}label{display:block;margin:8px 0}small{color:#50575e;display:block}progress{width:100%}input[type=password],select{font:inherit;padding:6px;max-width:100%}</style></head>';
	echo '<body><h1>' . openplug_rescue_text( $title ) . '</h1>' . $html . '</body></html>';
	exit;
}

// If WordPress stops on the way, this says where.
register_shutdown_function(
	function () {
		$error = error_get_last();
		if ( ! empty( $GLOBALS['openplug_rescue_done'] ) || ! $error || ! ( $error['type'] & ( E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR ) ) ) {
			return;
		}
		$file = str_replace( '\\', '/', $error['file'] );
		$help = 'It is part of WordPress or of what it needs. Upload again the folders wp-admin and wp-includes of the same version, from wordpress.org, then open this page again.';
		if ( false !== strpos( $file, '/mu-plugins/' ) ) {
			$help = 'It is a plugin that always runs. Rename that file with the file manager of your hosting, for example adding .off at the end, then open this page again.';
		} elseif ( false !== strpos( $file, '/plugins/openplug-backup/' ) ) {
			$help = 'It is OPBackup itself. Upload its folder again in wp-content/plugins, then open this page again.';
		} elseif ( false !== strpos( $file, '/wp-content/' ) && preg_match( '~/(object-cache|db|advanced-cache|sunrise)\.php$~', $file ) ) {
			$help = 'It is a file that a cache or database plugin added. Rename it with the file manager of your hosting, then open this page again.';
		} elseif ( false !== strpos( $file, 'wp-config.php' ) ) {
			$help = 'It is the file with the settings of WordPress. Undo the last change made to it, then open this page again.';
		}
		openplug_rescue_page( 'WordPress does not start', '<section><p>It stopped in this file:</p><p><code>' . openplug_rescue_text( $file ) . '</code>, line ' . (int) $error['line'] . '</p><p>' . openplug_rescue_text( $help ) . '</p><p><a href="?plain=1">Try without the object cache</a></p></section>' );
	}
);

$openplug_rescue_word = function ( $answer ) {
	return array(
		array(
			'accepted_args' => 1,
			'function'      => function () use ( $answer ) {
				return is_callable( $answer ) ? $answer() : $answer;
			},
		),
	);
};

$openplug_rescue_only = function () {
	return is_file( WP_PLUGIN_DIR . '/openplug-backup/openplug-backup.php' ) ? array( 'openplug-backup/openplug-backup.php' ) : array();
};

// WordPress takes these as if they had been added by a plugin. It starts with OPBackup alone.
$wp_filter = array( // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- Documented: hooks prepared before WordPress.
	'pre_option_active_plugins'               => array( 1 => $openplug_rescue_word( $openplug_rescue_only ) ),
	'pre_site_option_active_sitewide_plugins' => array( 1 => $openplug_rescue_word( function () use ( $openplug_rescue_only ) {
		return array_fill_keys( $openplug_rescue_only(), 1 );
	} ) ),
	'pre_option_template'                     => array( 1 => $openplug_rescue_word( 'openplug-no-theme' ) ),
	'pre_option_stylesheet'                   => array( 1 => $openplug_rescue_word( 'openplug-no-theme' ) ),
	'wp_fatal_error_handler_enabled'          => array( 1 => $openplug_rescue_word( false ) ),
	'enable_maintenance_mode'                 => array( 1 => $openplug_rescue_word( false ) ),
	'enable_loading_advanced_cache_dropin'    => array( 1 => $openplug_rescue_word( false ) ),
);
if ( isset( $_GET['plain'] ) ) {
	$wp_filter['enable_loading_object_cache_dropin'] = array( 1 => $openplug_rescue_word( false ) ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride
}
define( 'DONOTCACHEPAGE', true );
define( 'DISABLE_WP_CRON', true );

require __DIR__ . '/wp-load.php';

if ( ! function_exists( 'OpenPlug\Backup\start_restore' ) || ! function_exists( 'OpenPlug\Backup\undo_update' ) ) {
	openplug_rescue_page( 'OPBackup is not here', '<section><p>Upload its folder in wp-content/plugins, with the name openplug-backup, then open this page again. Your backups are still in wp-content.</p></section>' );
}

OpenPlug\Backup\rescue_page( __FILE__ );
