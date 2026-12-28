<?php
/**
 * Stops a restore at every single operation on files, and checks that the site can always go on or go back.
 *
 * It needs no WordPress: the functions of PHP that touch the disk are replaced by ours, that count them.
 * Usage: php tests/moves.php, or FULL=1 php tests/moves.php to try every pair of accidents and not a few.
 *
 * @package OpenPlug\Backup
 */

// phpcs:disable

namespace {
	define( 'ABSPATH', '/' );
	define( 'MB_IN_BYTES', 1048576 );
	define( 'MINUTE_IN_SECONDS', 60 );
	define( 'WP_CONTENT_DIR', realpath( sys_get_temp_dir() ) . '/openplug-moves-' . getmypid() );
	define( 'WPMU_PLUGIN_DIR', WP_CONTENT_DIR . '/mu-plugins' );
	function validate_file( $path ) { return 0; }
	function __( $text ) { return $text; }
	function esc_html( $text ) { return $text; }
	function esc_html__( $text ) { return $text; }
	function wp_normalize_path( $path ) { return $path; }
	function wp_cache_flush() {}
	function add_action() {}
	function wp_is_writable( $path ) { return is_writable( $path ); }
	function wp_using_ext_object_cache() { return true; }
	function wp_mkdir_p( $path ) { return is_dir( $path ) || @mkdir( $path, 0755, true ); }
	function wp_delete_file( $path ) { @OpenPlug\Backup\unlink( $path ); }
}

namespace OpenPlug\Backup {
	class Killed extends \Error {}
	class Disk {
		public static $left = INF;   // Operations before the accident.
		public static $kill = true;  // The process dies, or that operation is refused.
		public static $done = 0;
		public static $links = true; // Whether the disk knows two names for one file.
		public static $answer = 200; // What the site says when it is asked how it is.
		public static function turn() {
			++self::$done;
			if ( --self::$left >= 0 ) {
				return true;
			}
			if ( self::$kill ) {
				throw new Killed();
			}
			self::$left = INF; // Only once.
			return false;
		}
	}
	const MARK = '.openplug-backups';
	const STATE = WP_CONTENT_DIR . '.json'; // The job, as step() keeps it.
	function state_file() { return STATE; }
	function write_json( $file, $data ) {
		if ( ! Disk::turn() ) {
			throw new \Exception( 'full' );
		}
		\file_put_contents( $file, json_encode( $data ) );
	}
	function write_job( $job ) { write_json( STATE, $job ); } // Its second copy: see safe.php.
	function open_room() { return wp_mkdir_p( waiting_room() ); }
	function remember_added() {} // The same.
	function around_step( $job ) { $job['phase'] = 'clean'; return $job; } // More pages of the site: see safe.php.
	function ask() { return Disk::$answer; }
	function is_plain_database() { return true; }
	function find_temporary() { return array(); }
	function check_files() {} // It needs the ZIP files: see safety.mjs.
	function forget_old_code() {}
	function forget_exchange() {}
	function tie_stay() {} // Of the database: see again.mjs.
	function key() { return 'k'; }
	function folder() { return WP_CONTENT_DIR . '/backups'; }
	// Two folders are on a disk that does not move folders, and to another one files go as copies.
	function rename( $a, $b ) { return ! ( is_dir( $a ) && preg_match( '~plugins/(moved|fresh)$~', "$a" ) ) && Disk::turn() && \rename( $a, $b ); }
	function copy( $a, $b ) { return Disk::turn() && \copy( $a, $b ); }
	function symlink( $a, $b ) { return Disk::turn() && \symlink( $a, $b ); }
	function link( $a, $b ) { return Disk::$links && Disk::turn() && \link( $a, $b ); }
	function unlink( $a ) { return Disk::turn() && \unlink( $a ); }
	function ftruncate( $a, $b ) { return Disk::turn() && \ftruncate( $a, $b ); }
	function fwrite( $a, $b ) { return Disk::turn() ? \fwrite( $a, $b ) : 0; }
	function function_exists( $name ) { return 'link' === $name ? Disk::$links : \function_exists( $name ); }
	function file_put_contents( $a, $b, $c = 0 ) {
		$left = Disk::$left;
		if ( Disk::turn() ) {
			return \file_put_contents( $a, $b, $c );
		}
		return \file_put_contents( $a, substr( $b, 0, 3 ), $c ); // A full disk takes only a part.
	}

	// These need WordPress or the ZIP files. The site is asked in safety.mjs.
	$code = preg_replace( '/^function (ask|check_files|forget_old_code)\(/m', 'function real_$1(', file_get_contents( dirname( __DIR__ ) . '/includes/restore.php' ) );
	require dirname( __DIR__ ) . '/includes/files.php';
	eval( substr( $code, 5 ) );

	$root  = WP_CONTENT_DIR;
	$live  = array( 'plugins/one/a' => 'now', 'plugins/one/mine' => 'now', 'plugins/one/in/mine' => 'now', 'plugins/one/x.log' => 'now', 'plugins/later/a' => 'now', 'plugins/moved/a' => 'now', 'plugins/moved/b' => 'now', 'plugins/moved/x.log' => 'now', 'plugins/moved/in/y.log' => 'now', 'data/1' => 'now', 'data/in/mine' => 'now', 'plugins/hello.php' => 'now', 'uploads/1' => 'now', 'uploads/in/2' => 'now', 'uploads/mine' => 'now', 'data/a.jpg' => 'now', 'index.php' => 'now', 'object-cache.php' => 'now', 'advanced-cache.php' => 'now' );
	$past  = array( 'plugins/one/a' => 'old', 'plugins/one/b' => 'old', 'plugins/two/a' => 'old', 'plugins/moved/a' => 'old', 'plugins/moved/c' => 'old', 'plugins/fresh/a' => 'old', 'plugins/fresh/in/b' => 'old', 'plugins/hello.php' => 'old', 'uploads/1' => 'old', 'uploads/in/2' => 'old', 'uploads/in/3' => 'old', 'data/1' => 'old', 'data/a.jpg' => 'old', 'uploads/in/x.php' => 'old', 'index.php' => 'old', 'object-cache.php' => 'old', 'db-error.php' => 'old' );
	$write = function ( $folder, $files ) {
		foreach ( $files as $name => $text ) {
			wp_mkdir_p( dirname( "$folder/$name" ) );
			\file_put_contents( "$folder/$name", $text );
		}
	};
	$read  = function () use ( $root ) {
		$list = array();
		foreach ( new \RecursiveIteratorIterator( new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ) ) as $file ) {
			$name = substr( $file->getPathname(), strlen( $root ) + 1 );
			if ( ! preg_match( '~^openplug-restore-|^mu-plugins/(000-openplug-restore\.php|\.openplug-part)$~', $name ) ) { // The second goes with the job.
				$list[ $name ] = \file_get_contents( $file->getPathname() );
			}
		}
		ksort( $list );
		return $list;
	};
	// The site as it is now, and the waiting room as extract_step() leaves it.
	$begin = function () use ( $root, $live, $past, $write ) {
		Disk::$left = INF;
		delete_tree( $root );
		$write( $root, $live );
		$write( waiting_room() . '/new', $past );
		write_json( STATE, array( 'what' => array( 'uploads', 'plugins', 'others' ), 'phase' => 'place', 'at' => array(), 'skip' => array( '*.log' ), 'started' => time() ) );
		Disk::$done = 0;
	};
	// Goes on from what is written, as step() does, up to a phase.
	$move  = function ( $until = 'clean' ) {
		do {
			$job = json_decode( \file_get_contents( STATE ), true );
			if ( $until === $job['phase'] ) {
				return;
			}
			write_json( STATE, call_user_func( __NAMESPACE__ . '\\' . $job['phase'] . '_step', $job, INF ) );
		} while ( true );
	};
	ksort( $live );
	// Of the live plugins stays only what the backup had left out. Media and data added later stay.
	$whole = array_diff_key( array_merge( $live, $past ), array_flip( array( 'plugins/one/mine', 'plugins/one/in/mine', 'plugins/moved/b' ) ) );
	ksort( $whole );
	$tests = 0;
	$pace  = getenv( 'FULL' ) ? 1 : 24;
	$wrong = array();
	$check = function ( $what, $ok ) use ( &$tests, &$wrong ) {
		++$tests;
		$ok || $wrong[] = $what;
	};
	// With some code of before and some of the backup, only our file loads before it: a drop-in could stop the site.
	$code  = function ( $list ) {
		return array_filter( $list, function ( $name ) { return is_code( $name ) || 0 === strpos( $name, 'plugins/' ); }, ARRAY_FILTER_USE_KEY );
	};
	$alone = function () use ( $code, $read, $live, $whole ) {
		$now  = $code( $read() );
		$last = array_flip( DROPINS );
		foreach ( array( $live, $whole ) as $one ) {
			if ( array_diff_key( $now, $last ) === array_diff_key( $code( $one ), $last ) ) {
				return true;
			}
		}
		return rescue_files() && ! array_intersect_key( $now, $last );
	};
	foreach ( array( true, false ) as Disk::$links ) {
		$kind = Disk::$links ? 'links' : 'no links';
		$begin();
		$move();
		$all = Disk::$done;
		$check( "$kind: a restore", $read() === $whole );
		foreach ( array( true, false ) as Disk::$kill ) {
			for ( $i = 0; $i < $all; $i++ ) {
				$how = $kind . ( Disk::$kill ? ', killed at ' : ', refused at ' ) . $i;
				// Go on. Something refused can also stop the restore: then who runs it goes back.
				$begin();
				Disk::$left = $i;
				$stopped    = false;
				try {
					$move();
				} catch ( \Throwable $error ) {
					$stopped = true;
				}
				Disk::$left = INF;
				$halfway    = $stopped && is_file( moves_file() );
				if ( Disk::$kill ) {
					$check( "$how, a visit can go on", $alone() );
					$move();
				}
				if ( Disk::$kill || ! $stopped ) {
					$check( "$how, goes on", $read() === $whole );
				}
				if ( ! $halfway ) {
					continue; // Finished.
				}
				// Go on, stopped again at each operation, and only then go back.
				for ( $j = $i % $pace; Disk::$kill && $j < 200; $j += $pace ) {
					$begin();
					$over = false;
					foreach ( array( $i, $j ) as Disk::$left ) {
						try {
							$move();
							$over = true;
						} catch ( Killed $error ) {
							continue;
						}
					}
					Disk::$left = INF;
					if ( $over || ! is_file( moves_file() ) ) {
						break;
					}
					undo();
					$check( "$how, goes on, killed at $j, goes back", $read() === $live );
				}
				// Go back, stopped again at each operation.
				for ( $j = $i % $pace; $j < 200; $j += $pace ) {
					$begin();
					Disk::$left = $i;
					try {
						$move();
					} catch ( \Throwable $error ) {
						Disk::$left = INF;
					}
					$kill       = Disk::$kill;
					Disk::$kill = true;
					Disk::$left = $j;
					$over       = false;
					try {
						$over = array() === undo();
					} catch ( Killed $error ) {
						Disk::$left = INF;
						$check( "$how, goes back, killed at $j, a visit can go on", $alone() );
						undo( 0 );
						undo();
					}
					Disk::$left = INF;
					Disk::$kill = $kill;
					$check( "$how, goes back, killed at $j", $read() === $live && ! holds_files() );
					if ( $over ) {
						break;
					}
				}
				// Go back, with one operation refused: the rest is not left behind, and what lacks comes the next time.
				for ( $j = $i % $pace; $j < 200; $j += $pace ) {
					$begin();
					Disk::$left = $i;
					try {
						$move();
					} catch ( \Throwable $error ) {
						Disk::$left = INF;
					}
					$kill       = Disk::$kill;
					Disk::$kill = false;
					Disk::$left = $j;
					$left       = undo();
					$over       = INF !== Disk::$left;
					Disk::$left = INF;
					Disk::$kill = $kill;
					$missing    = array(); // Nothing at all if it was refused before the first one: not even begun.
					foreach ( is_file( moves_file() ) ? array() : array_diff_assoc( $live, $read() ) as $name => $text ) {
						$missing[ strtok( $name, '/' ) . '/' . strtok( '/' ) ] = true;
					}
					$check( "$how, goes back, refused at $j", ( ! $missing || ( $left && 1 === count( $missing ) ) ) && array() === undo() && $read() === $live && ! holds_files() );
					if ( $over ) {
						break;
					}
				}
			}
		}
	}
	// After the check there is only one way: on.
	Disk::$links = true;
	Disk::$kill  = true;
	for ( $i = 0; $i < 500; $i++ ) {
		$begin();
		$move();
		\file_put_contents( waiting_room() . '/old/plugins/one/late.log', 'late' ); // Written during the exchange.
		\file_put_contents( waiting_room() . '/old/plugins/one/late.php', 'late' );
		Disk::$left = $i;
		$over       = true;
		try {
			$move( 'done' );
		} catch ( Killed $error ) {
			$over = false;
		}
		Disk::$left = INF;
		$move( 'done' );
		$late = $whole + array( 'plugins/one/late.log' => 'late' );
		ksort( $late );
		$check( "tidying up, killed at $i", $read() === $late && ! is_dir( waiting_room() ) && ! rescue_files() && ! is_file( "$root/mu-plugins/.openplug-part" ) );
		if ( $over ) {
			break;
		}
	}
	// Where the site can't be asked, all of before is still there, and can go back.
	Disk::$left   = INF;
	Disk::$answer = 0;
	$begin();
	$move( 'wait' );
	$check( 'not checked, it waits', $read() === $whole );
	undo();
	$check( 'not checked, it goes back', $read() === $live && ! holds_files() );
	Disk::$left = INF;
	delete_tree( $root );
	\unlink( STATE );
	echo $tests, ' ', count( $wrong ), ' ', implode( '; ', array_slice( $wrong, 0, 8 ) );
}
