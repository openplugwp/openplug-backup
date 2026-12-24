<?php
/**
 * What happens to a backup after it is made: it is read again, to see that it is whole, and a copy goes to
 * the storage of the owner. In small steps, from scheduled tasks, when no backup or restore is running.
 *
 * What is in the storage is written in a file beside the backups, and not in the database: a restore must
 * not make us forget it.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions -- Reads large files.

add_action( 'openplug_backup_care', __NAMESPACE__ . '\\care' );
add_action( 'openplug_backup_done', __NAMESPACE__ . '\\plan_care_now', 5, 0 );

/**
 * Plans the next time.
 *
 * @param int $wait Seconds from now.
 */
function plan_care( $wait ) {
	wp_clear_scheduled_hook( 'openplug_backup_care' );
	wp_schedule_single_event( time() + $wait, 'openplug_backup_care' );
}

/**
 * Plans it for as soon as possible: there is a new backup.
 */
function plan_care_now() {
	if ( is_main_site() ) {
		plan_care( 10 );
	}
}

/**
 * Where the work has arrived.
 *
 * @return array
 */
function care_state() {
	return (array) read_json( state_file( 'care' ) ) + array(
		'id'     => '',
		'what'   => '',
		'part'   => 0,
		'piece'  => 0,
		'fails'  => 0,
		'why'    => '',
		'told'   => false,
		'looked' => 0,
	);
}

/**
 * Writes where the work has arrived.
 *
 * @param array $state State.
 * @throws \Exception When it can't be written.
 */
function save_care( array $state ) {
	write_json( state_file( 'care' ), $state );
}

/**
 * Forgets what went wrong: the storage has changed.
 */
function reset_care() {
	is_file( state_file( 'care' ) ) && wp_delete_file( state_file( 'care' ) );
}

/**
 * Copies in the storage, as we know them, newest first.
 *
 * @param string|null $mark Only of this storage, see place_mark(). Null: of the one in the settings.
 * @return array[] By ID. Those with "whole" are complete, those with "gone" are to be deleted.
 */
function away( $mark = null ) {
	if ( null === $mark ) {
		$place = place();
		$mark  = $place ? place_mark( $place ) : '';
	}
	$list = '' === $mark ? array() : array_filter(
		(array) read_json( state_file( 'away' ) ),
		function ( $entry ) use ( $mark ) {
			return is_array( $entry ) && isset( $entry['mark'], $entry['id'], $entry['home'], $entry['created'], $entry['parts'] ) && $mark === $entry['mark'];
		}
	);
	uasort(
		$list,
		function ( $a, $b ) {
			return $b['created'] <=> $a['created'];
		}
	);
	return $list;
}

/**
 * Writes what we know of one copy in the storage.
 *
 * @param string     $id    Backup ID.
 * @param array|null $entry What changes, or null to forget it.
 * @throws \Exception When it can't be written.
 */
function note_away( $id, $entry ) {
	$list = (array) read_json( state_file( 'away' ) );
	if ( null === $entry ) {
		unset( $list[ $id ] );
	} else {
		$known = isset( $list[ $id ] ) && is_array( $list[ $id ] ) ? $list[ $id ] : array();
		if ( isset( $entry['mark'], $known['mark'] ) && $entry['mark'] !== $known['mark'] ) {
			$known = array(); // Of another storage: that it was whole there says nothing of this one.
		}
		$list[ $id ] = $entry + $known;
	}
	write_json( state_file( 'away' ), $list );
}

/**
 * Looks in the storage for the backups of this site: also those that another installation has sent.
 *
 * @param string $home Folder of another site, see cloud_home(). Empty: of this one.
 * @return int|\WP_Error How many there are.
 */
function look_away( $home = '' ) {
	$place = place();
	$home  = '' === $home ? cloud_home() : $home;
	$known = away();
	$found = 0;
	if ( ! $place || ! is_cloud_name( $home ) ) {
		return new \WP_Error( 'cloud', __( 'Fill in every field of your storage.', 'openplug-backup' ) );
	}
	if ( ! prepare_folder() ) {
		return new \WP_Error( 'folder', __( 'The backup folder cannot be written. Check its permissions, or choose another one in the settings.', 'openplug-backup' ) );
	}
	try {
		$names = cloud_list( $place, CLOUD . "/$home" );
		rsort( $names ); // Their names begin with the date.
		$first = true;
		foreach ( $known as $id => $entry ) {
			if ( $home !== $entry['home'] || empty( $entry['whole'] ) || ! empty( $entry['gone'] ) ) {
				continue;
			}
			// Somebody may have emptied the storage. Of the newest one, which says that the site is safe, it is seen better.
			if ( ! in_array( (string) $id, $names, true ) || ( $first && ! is_away( $place, $entry ) ) ) {
				lose_away( $id, $entry );
				unset( $known[ $id ] );
				continue;
			}
			$first = false;
		}
		foreach ( array_slice( $names, 0, 50 ) as $id ) {
			if ( isset( $known[ $id ] ) ) {
				$found += empty( $known[ $id ]['whole'] ) ? 0 : 1;
				continue;
			}
			try {
				$text = cloud_get( $place, CLOUD . "/$home/$id/manifest.json" );
			} catch ( Not_There $error ) {
				continue; // Never finished.
			}
			$data  = json_decode( $text, true );
			$about = clean_manifest( $data );
			if ( $about && $about['id'] === $id ) {
				note_away( $id, away_entry( $about, $place, $home, isset( $data['lock'] ) ? $data['lock'] : null ) + array( 'whole' => true ) + sent_before( $id ) );
				++$found;
			}
		}
	} catch ( \Exception $error ) {
		return new \WP_Error( 'cloud', wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
	}
	return $found;
}

/**
 * Forgets a copy that is not in the storage, but not that this site had sent it. A storage can answer once that it is
 * empty, and the copy be there again tomorrow: then it is still ours, and goes away when its time comes.
 *
 * @param string $id    Backup ID.
 * @param array  $entry See away().
 * @throws \Exception When it can't be written.
 */
function lose_away( $id, array $entry ) {
	if ( ! empty( $entry['sent'] ) ) {
		$sent = array( $id => $entry['sent'] ) + (array) read_json( state_file( 'sent' ) );
		arsort( $sent );
		write_json( state_file( 'sent' ), array_slice( $sent, 0, 500, true ) );
	}
	note_away( $id, null );
}

/**
 * When this site had sent a copy that was found again.
 *
 * @param string $id Backup ID.
 * @return array What to add to what we know of it.
 */
function sent_before( $id ) {
	$sent = read_json( state_file( 'sent' ) );
	return empty( $sent[ $id ] ) ? array() : array( 'sent' => (int) $sent[ $id ] );
}

/**
 * Whether a copy is still in the storage: its manifest, which goes last and leaves first.
 *
 * @param array $place See place().
 * @param array $entry See away().
 * @return bool
 * @throws \Exception When the storage does not say.
 */
function is_away( array $place, array $entry ) {
	try {
		cloud_get( $place, CLOUD . "/{$entry['home']}/{$entry['id']}/manifest.json" );
	} catch ( Not_There $error ) {
		return false;
	}
	return true;
}

/**
 * Looks once a day whether the copies are still in the storage: what is not there any more is sent again, and is not
 * called safe.
 *
 * @param array $state See care_state().
 * @return array
 * @throws \Exception When the storage does not answer.
 */
function look_daily( array $state ) {
	$place = place();
	if ( is_wp_error( look_away() ) ) {
		// Some keys may write and read, and not ask for the list.
		foreach ( away() as $id => $entry ) {
			if ( ! empty( $entry['whole'] ) && empty( $entry['gone'] ) ) {
				if ( is_away( $place, $entry ) ) {
					break;
				}
				lose_away( $id, $entry );
			}
		}
	}
	$state['looked'] = time();
	return $state;
}

/**
 * What must be remembered of a copy in the storage.
 *
 * @param array  $backup Backup.
 * @param array  $place  See place().
 * @param string $home   See cloud_home().
 * @param mixed  $lock   See lock_about(). Null when it is open.
 * @return array
 */
function away_entry( array $backup, array $place, $home, $lock ) {
	return array(
		'id'      => $backup['id'],
		'created' => $backup['created'],
		'size'    => $backup['size'],
		'url'     => $backup['url'],
		'what'    => $backup['what'],
		'origin'  => $backup['origin'],
		'kept'    => $backup['kept'],
		'site'    => $backup['site'],
		'parts'   => $backup['parts'],
		'sums'    => array_map( 'current', $backup['sums'] ),
		'home'    => $home,
		'mark'    => place_mark( $place ),
		'lock'    => isset( $lock['salt'] ) && is_string( $lock['salt'] ) ? $lock['salt'] : '',
	);
}

/**
 * Backup that should go to the storage and is not there: the newest one of the whole site. Those made before a
 * restore, and those that were brought here, stay here.
 *
 * @param array[] $list Backups, newest first.
 * @return array|null
 */
function to_send( array $list ) {
	$away = away();
	foreach ( $list as $backup ) {
		if ( is_mine( $backup ) && in_array( $backup['origin'], array( 'auto', 'manual', 'moved' ), true ) && ! missing_parts( $backup ) && ! array_diff_key( $backup['parts'], $backup['sums'] ) ) {
			return empty( $away[ $backup['id'] ]['whole'] ) && empty( $away[ $backup['id'] ]['gone'] ) ? $backup : null;
		}
	}
	return null;
}

/**
 * What is to be done now.
 *
 * @return array|null What (read, send, drop or look) and the ID of the backup.
 */
function next_care() {
	$list = array_values( array_filter( backups(), __NAMESPACE__ . '\\is_mine' ) );
	$old  = time() - 30 * DAY_IN_SECONDS; // Disks get damaged also later.
	if ( $list && ! $list[0]['checked'] && ! missing_parts( $list[0] ) ) {
		return array( 'read', $list[0]['id'] ); // Before it leaves.
	}
	if ( place() ) {
		$send = to_send( $list );
		if ( $send ) {
			return array( 'send', $send['id'] );
		}
		foreach ( away() as $id => $entry ) {
			if ( ! empty( $entry['gone'] ) || empty( $entry['whole'] ) ) {
				return array( 'drop', $id );
			}
		}
		if ( care_state()['looked'] < time() - DAY_IN_SECONDS + HOUR_IN_SECONDS ) {
			return array( 'look', '' );
		}
	}
	foreach ( $list as $backup ) {
		if ( $backup['checked'] < $old && ! missing_parts( $backup ) ) {
			return array( 'read', $backup['id'] );
		}
	}
	return null;
}

/**
 * Does some of the work. Called by a scheduled task.
 */
function care() {
	if ( ! is_main_site() || ! is_dir( folder() ) ) {
		return;
	}
	plan_care( job() ? 10 * MINUTE_IN_SECONDS : 5 * MINUTE_IN_SECONDS ); // Before the work: if the server stops it, another one goes on.
	$lock = fopen( folder() . '/care-' . key() . '-' . site() . '.lock', 'c' );
	if ( job() || ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
		return; // The backup comes first, and one request at a time is enough.
	}
	ignore_user_abort( true );
	wp_raise_memory_limit( 'admin' );
	$stop  = time() + ( 'cli' === PHP_SAPI ? 10 * MINUTE_IN_SECONDS : 40 );
	$state = care_state();
	$more  = true;
	try {
		while ( $more && time() < $stop && ! job() ) {
			if ( function_exists( 'set_time_limit' ) ) {
				set_time_limit( 180 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions -- For each piece.
			}
			$now = next_care();
			if ( ! $now ) {
				$more  = false;
				$state = array( 'fails' => 0, 'why' => '', 'told' => false, 'id' => '', 'what' => '' ) + $state;
				save_care( $state );
				break;
			}
			if ( $now[1] !== $state['id'] || $now[0] !== $state['what'] ) {
				$state = array(
					'what'  => $now[0],
					'id'    => $now[1],
					'part'  => 0,
					'piece' => 0,
					'ready' => false,
				) + $state;
			}
			$state = call_user_func( array(
				'read' => __NAMESPACE__ . '\\read_again',
				'send' => __NAMESPACE__ . '\\send_some',
				'drop' => __NAMESPACE__ . '\\drop_some',
				'look' => __NAMESPACE__ . '\\look_daily',
			)[ $now[0] ], $state );
			save_care( $state );
		}
		plan_care( $more ? 5 : DAY_IN_SECONDS );
	} catch ( \Throwable $error ) {
		care_failed( $state, wp_specialchars_decode( $error->getMessage(), ENT_QUOTES ) );
	}
	flock( $lock, LOCK_UN );
}

/**
 * Remembers that it did not work, and tries again later: after some minutes, then after some hours.
 *
 * @param array  $state See care_state().
 * @param string $why   What went wrong.
 */
function care_failed( array $state, $why ) {
	$state['fails'] = 1 + $state['fails'];
	$state['why']   = $why;
	plan_care( array( 0, 5, 15, 60, 180 )[ min( 4, $state['fails'] ) ] * MINUTE_IN_SECONDS );
	try {
		if ( '' !== care_trouble( $state ) && empty( $state['told'] ) ) {
			$state['told'] = true;
			save_care( $state ); // First, so that it is said once.
			/* translators: %s: site name. */
			notify( false, null, care_trouble( $state ), __( 'The copies of the backups of %s have stopped', 'openplug-backup' ) );
			return;
		}
		save_care( $state );
	} catch ( \Exception $error ) {
		unset( $error ); // The disk is full: the backups say it.
	}
}

/**
 * What to say when copies don't reach the storage. Not at the first failure: it may be only for a moment.
 *
 * @param array|null $state See care_state().
 * @return string Nothing when all is well.
 */
function care_trouble( $state = null ) {
	if ( ! wants_cloud() ) {
		return '';
	}
	if ( ! place() ) {
		return __( 'The password of your storage is missing, or it cannot be read any more because the keys in wp-config.php have changed. Write it again.', 'openplug-backup' );
	}
	$state = null === $state ? care_state() : $state;
	/* translators: %s: error. */
	return $state['fails'] > 3 ? sprintf( __( 'The backups are made, but the copies don\'t reach your storage. %s It is tried again every few hours.', 'openplug-backup' ), $state['why'] ) : '';
}

/**
 * Reads one file of a backup again, and compares it with what was written that day.
 *
 * @param array $state See care_state().
 * @return array
 * @throws \Exception When how it went can't be written.
 */
function read_again( array $state ) {
	$backup = backup( $state['id'] );
	$parts  = $backup ? array_keys( $backup['parts'] ) : array();
	$bad    = isset( $state['bad'] ) && $state['part'] ? $state['bad'] : array();
	if ( isset( $parts[ $state['part'] ] ) ) {
		$part = $parts[ $state['part'] ];
		$file = folder() . "/{$backup['id']}/$part";
		if ( isset( $backup['sums'][ $part ] ) && is_file( $file ) && hash_file( 'sha256', $file ) !== $backup['sums'][ $part ][0] ) {
			$bad[] = $part;
		}
		++$state['part'];
		$state['bad'] = $bad;
	}
	if ( $backup && $state['part'] >= count( $parts ) ) {
		$done = update_manifest(
			$backup['id'],
			array(
				'checked' => time(),
				'bad'     => $bad,
			)
		);
		if ( ! $done ) {
			throw new \Exception( esc_html__( 'The backup folder cannot be written. The disk may be full.', 'openplug-backup' ) );
		}
		unset( $state['bad'] );
		if ( $bad ) {
			/* translators: %s: site name. */
			notify( false, null, damaged_text( array( 'bad' => $bad ) + $backup ), __( 'A backup of %s is damaged', 'openplug-backup' ) );
		}
	}
	return $state;
}

/**
 * What to say of a backup that is not the one that was made.
 *
 * @param array $backup Backup.
 * @return string
 */
function damaged_text( array $backup ) {
	/* translators: 1: date and time, 2: names of files. */
	return sprintf( __( 'The backup of %1$s was read again, and it is not whole any more: %2$s changed on the disk. Make a new one, and tell your hosting: a disk that loses data can lose the site too.', 'openplug-backup' ), show_date( $backup['created'] ), implode( ', ', $backup['bad'] ) );
}

/**
 * Name of a piece of a file in the storage. One that is not divided keeps its name.
 *
 * @param string $part  File of the backup.
 * @param int    $size  Its size.
 * @param int    $piece Number of the piece, from 0.
 * @return string
 */
function piece_name( $part, $size, $piece ) {
	return pieces_of( $size ) > 1 ? sprintf( '%s.%04d', $part, $piece + 1 ) : $part;
}

/**
 * In how many pieces a file travels.
 *
 * @param int $size Size.
 * @return int
 */
function pieces_of( $size ) {
	return (int) max( 1, ceil( $size / PIECE ) );
}

/**
 * Sends one piece of a backup to the storage. The manifest goes last: without it, a copy is not one.
 *
 * @param array $state See care_state().
 * @return array
 * @throws \Exception When it can't be done.
 */
function send_some( array $state ) {
	$backup   = backup( $state['id'] );
	$place    = place();
	$password = lock_password();
	$salt     = '' === $password ? '' : (string) settings()->get( 'lock_salt' );
	$home     = cloud_home();
	$base     = CLOUD . "/$home/{$backup['id']}";
	$parts    = array_keys( $backup['parts'] );
	if ( empty( $state['ready'] ) || ! isset( $state['salt'] ) || $state['salt'] !== $salt ) {
		// Written before the first piece, so that what is left halfway can be found and deleted.
		note_away( $backup['id'], away_entry( $backup, $place, $home, array( 'salt' => $salt ) ) );
		cloud_folder( $place, $base );
		$state = array(
			'ready' => true,
			'salt'  => $salt,
			'part'  => 0,
			'piece' => 0,
			'copy'  => true,
		) + $state;
	}
	if ( isset( $parts[ $state['part'] ] ) ) {
		$part = $parts[ $state['part'] ];
		$size = $backup['parts'][ $part ];
		$name = piece_name( $part, $size, $state['piece'] );
		$same = $state['copy'] ? same_away( $backup['id'], isset( $backup['sums'][ $part ] ) ? $backup['sums'][ $part ][0] : '', $salt ) : '';
		if ( '' === $same || ! cloud_copy( $place, dirname( $same ) . '/' . piece_name( basename( $same ), $size, $state['piece'] ), "$base/$name" ) ) {
			$state['copy'] = '' === $same; // The service does not do it: no use in asking for every file.
			$text          = file_get_contents( folder() . "/{$backup['id']}/$part", false, null, $state['piece'] * PIECE, PIECE );
			if ( false === $text || strlen( $text ) !== min( PIECE, $size - $state['piece'] * PIECE ) ) {
				/* translators: %s: file name. */
				throw new \Exception( esc_html( sprintf( __( 'The file %s of the backup cannot be read.', 'openplug-backup' ), $part ) ) );
			}
			if ( '' !== $password ) {
				$text = close_piece( $text, lock_key( $password, $salt, ROUNDS ), $backup['sums'][ $part ][0] . '|' . $state['piece'] );
			}
			cloud_put( $place, "$base/$name", $text );
		}
		++$state['piece'];
		if ( $state['piece'] >= pieces_of( $size ) ) {
			$state['piece'] = 0;
			++$state['part'];
		}
		$state['fails'] = 0;
		$state['why']   = '';
		$state['told']  = false;
		return $state;
	}
	$manifest = $backup;
	if ( '' !== $password ) {
		$key      = lock_key( $password, $salt, ROUNDS );
		$manifest = array_intersect_key( $backup, array_flip( array( 'id', 'created', 'url', 'what', 'parts', 'size', 'sums', 'site', 'origin', 'kept' ) ) ) + array(
			'lock'   => lock_about( $password, $salt ),
			'closed' => base64_encode( close_piece( wp_json_encode( $backup ), $key, $backup['id'] ) ), // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Bytes in a text file.
		);
	}
	cloud_put( $place, "$base/manifest.json", wp_json_encode( $manifest + array( 'piece' => PIECE ), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) );
	note_away(
		$backup['id'],
		array(
			'whole' => true,
			'sent'  => time(),
		)
	);
	prune_away();
	return $state;
}

/**
 * Finds the same file in a copy that is already in the storage: media rarely change.
 *
 * @param string $id   Backup being sent.
 * @param string $sum  SHA-256 of the file.
 * @param string $salt How it is closed, see lock_about().
 * @return string Its path, or nothing.
 */
function same_away( $id, $sum, $salt ) {
	foreach ( '' === $sum ? array() : away() as $entry ) {
		if ( $entry['id'] !== $id && ! empty( $entry['whole'] ) && empty( $entry['gone'] ) && $entry['lock'] === $salt ) {
			$part = array_search( $sum, $entry['sums'], true );
			if ( false !== $part ) {
				return CLOUD . "/{$entry['home']}/{$entry['id']}/$part";
			}
		}
	}
	return '';
}

/**
 * Marks the oldest copies of this site in the storage to be deleted: as many stay there as here.
 *
 * @throws \Exception When it can't be written.
 */
function prune_away() {
	$count = max( 1, (int) settings()->get( 'keep' ) );
	foreach ( away() as $id => $entry ) {
		// Never what another site has sent, nor what somebody wants to keep.
		if ( ! empty( $entry['whole'] ) && ! empty( $entry['sent'] ) && empty( $entry['kept'] ) && empty( $entry['gone'] ) && --$count < 0 ) {
			note_away( $id, array( 'gone' => true ) );
		}
	}
}

/**
 * Deletes some files of a copy in the storage. The manifest goes first: from then on it is not a copy.
 *
 * @param array $state See care_state().
 * @return array
 * @throws \Exception When it can't be done.
 */
function drop_some( array $state ) {
	$place = place();
	$entry = away()[ $state['id'] ];
	$base  = CLOUD . "/{$entry['home']}/{$entry['id']}";
	if ( empty( $state['ready'] ) ) {
		cloud_delete( $place, "$base/manifest.json" );
		$state['ready'] = true;
	}
	if ( 'webdav' === $place['type'] ) {
		cloud_delete( $place, $base ); // The folder, with all that is inside.
		note_away( $entry['id'], null );
		return $state;
	}
	$parts = array_keys( $entry['parts'] );
	for ( $i = 0; $i < 20 && isset( $parts[ $state['part'] ] ); $i++ ) {
		$part = $parts[ $state['part'] ];
		cloud_delete( $place, "$base/" . piece_name( $part, $entry['parts'][ $part ], $state['piece'] ) );
		++$state['piece'];
		if ( $state['piece'] >= pieces_of( $entry['parts'][ $part ] ) ) {
			$state['piece'] = 0;
			++$state['part'];
		}
	}
	if ( ! isset( $parts[ $state['part'] ] ) ) {
		note_away( $entry['id'], null );
	}
	return $state;
}

/**
 * The most recent whole backup of this site that would survive the loss of the server.
 *
 * @param array[] $list Backups, newest first.
 * @return array{created:int,how:string}|null
 */
function safe_away( array $list ) {
	$best = null;
	foreach ( away() as $entry ) {
		if ( ! empty( $entry['whole'] ) && empty( $entry['gone'] ) && ( cloud_home() === $entry['home'] ) && ! array_diff( (array) settings()->get( 'what' ), $entry['what'] ) ) {
			$best = array(
				'created' => $entry['created'],
				'how'     => 'cloud',
			);
			break;
		}
	}
	foreach ( $list as $backup ) {
		if ( $backup['taken'] && is_mine( $backup ) && ! array_diff( (array) settings()->get( 'what' ), $backup['what'] ) && ( ! $best || $backup['created'] > $best['created'] ) ) {
			return array(
				'created' => $backup['created'],
				'how'     => 'download',
			);
		}
	}
	return $best;
}
