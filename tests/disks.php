<?php
/**
 * A restore that goes on or goes back on real disks: plugins on a disk of their own, and a disk that gets full.
 *
 * Not called by test.mjs, because it needs disks to try on. With Docker, from the folder of the plugin:
 *   docker run --rm -v "$PWD:/p:ro" --tmpfs /site:size=3m --tmpfs /site/plugins:size=3m php:7.4-cli php /p/tests/disks.php /site
 *
 * @package OpenPlug\Backup
 */

// phpcs:disable

namespace {
	define( 'ABSPATH', '/' );
	define( 'MB_IN_BYTES', 1048576 );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'WP_CONTENT_DIR', $argv[1] );
	define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
	function validate_file( $path ) { return 0; }
	function __( $text ) { return $text; }
	function esc_html( $text ) { return $text; }
	function esc_html__( $text ) { return $text; }
	function wp_normalize_path( $path ) { return $path; }
	function add_action() {}
	function wp_is_writable( $path ) { return is_writable( $path ); }
	function wp_using_ext_object_cache() { return true; }
	function wp_mkdir_p( $path ) { return is_dir( $path ) || @mkdir( $path, 0755, true ); }
	function wp_delete_file( $path ) { @unlink( $path ); }
}

namespace OpenPlug\Backup {
	const MARK = '.openplug-backups';
	function key() { return 'k'; }
	function folder() { return WP_CONTENT_DIR . '/backups'; }
	function state_file() { return ''; }
	function write_json() {}
	function find_temporary() { return array(); }
	require dirname( __DIR__ ) . '/includes/files.php';
	$code = preg_replace( '/^function (ask|check_files|forget_old_code)\(/m', 'function real_$1(', file_get_contents( dirname( __DIR__ ) . '/includes/restore.php' ) );
	function write_job() {} // See safe.php.
	function open_room() { return wp_mkdir_p( waiting_room() ); }
	function remember_added() {} // The same.
	function around_step( $job ) { $job['phase'] = 'clean'; return $job; } // More pages of the site: see safe.php.
	function ask() { return 200; }
	function is_plain_database() { return true; }
	function check_files() {}
	function forget_old_code() {}
	eval( substr( $code, 5 ) );

	$root  = WP_CONTENT_DIR;
	$now   = array( 'plugins/aaa/a' => 'now', 'plugins/aaa/x.log' => 'now', 'plugins/aaa/extra' => 'now', 'plugins/zzz/a' => 'now', 'uploads/1' => 'now', 'uploads/2' => 'now', 'object-cache.php' => 'now' );
	$old   = array( 'plugins/aaa/a' => 'old', 'plugins/fresh/a' => 'old', 'plugins/fresh/in/a' => 'old', 'plugins/zzz/a' => 'old', 'uploads/1' => 'old', 'uploads/2' => 'old', 'uploads/3' => 'old', 'object-cache.php' => 'old' );
	$write = function ( $folder, $files ) {
		foreach ( $files as $name => $text ) {
			wp_mkdir_p( dirname( "$folder/$name" ) );
			file_put_contents( "$folder/$name", $text );
		}
	};
	$read  = function () use ( $root ) {
		$list = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$name = substr( $file->getPathname(), strlen( $root ) + 1 );
			if ( ! preg_match( '~^(openplug-restore-|mu-plugins/|fill)|/fill$~', $name ) ) {
				$list[ $name ] = file_get_contents( $file->getPathname() );
			}
		}
		ksort( $list );
		return $list;
	};
	ksort( $now );
	$whole = array_diff_key( $old + $now, array( 'plugins/aaa/extra' => 1 ) );
	ksort( $whole );
	$wrong = 0;
	$say   = function ( $what, $ok ) use ( &$wrong ) {
		echo $ok ? 'ok   ' : 'FAIL ', $what, "\n";
		$wrong += $ok ? 0 : 1;
	};
	wp_mkdir_p( "$root/plugins" );
	echo stat( $root )['dev'] === stat( "$root/plugins" )['dev'] ? "one disk\n" : "plugins on another disk\n";
	foreach ( array( 'with room', 'full' ) as $how ) {
		foreach ( names_in( $root ) as $name ) {
			foreach ( 'plugins' === $name ? names_in( "$root/$name" ) : array( '' ) as $child ) {
				delete_tree( "$root/$name/$child" );
			}
		}
		$write( $root, $now );
		$write( waiting_room() . '/new', $old );
		$job = array( 'what' => array( 'uploads', 'plugins' ), 'phase' => 'place', 'at' => array(), 'skip' => array( '*.log' ), 'started' => time() );
		while ( 'clean' !== $job['phase'] ) {
			$job = call_user_func( __NAMESPACE__ . '\\' . $job['phase'] . '_step', $job, INF );
		}
		$say( "$how: restored", $read() === $whole );
		foreach ( 'full' === $how ? array( $root, "$root/plugins" ) : array() as $disk ) {
			$fill = fopen( "$disk/fill", 'w' );
			foreach ( array( 65536, 4096, 1 ) as $size ) {
				while ( @fwrite( $fill, str_repeat( 'x', $size ) ) === $size );
			}
			fclose( $fill );
			clearstatcache();
			$say( 'no room at all on ' . $disk, ! @file_put_contents( "$disk/fill2", str_repeat( 'x', 9999 ) ) );
			@unlink( "$disk/fill2" );
		}
		$left = undo();
		if ( $left ) {
			echo '     to try again: ', implode( ', ', $left ), "\n";
			foreach ( $left as $name ) {
				$say( "$name is not lost", array( 'now' ) === array_unique( array_filter( array( @file_get_contents( waiting_room() . "/kept/$name" ), $read()[ $name ] ?? '' ) ) ) );
			}
			@unlink( "$root/fill" );
			@unlink( "$root/plugins/fill" );
			$left = undo();
		}
		$say( "$how: all as before", array() === $left && $read() === $now );
		if ( $read() !== $now ) {
			print_r( array( $left, $read() ) );
		}
	}
	exit( $wrong ? 1 : 0 );
}
