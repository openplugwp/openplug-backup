<?php
/**
 * What an AI, or any other program, can do with the plugin. How it is reached is in actions.php.
 *
 * Three things stay with the person, on the page of the plugin: the code to move the site, which opens a whole copy
 * of it, the passwords, and going on with a restore that the plugin itself calls risky.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * The actions of this plugin, besides those every plugin has.
 *
 * @return array[]
 */
function actions() {
	$id   = array(
		'type'        => 'string',
		'pattern'     => '^[a-z0-9-]+$',
		'description' => 'ID of a backup, as given by list-backups.',
	);
	$what = array(
		'type'        => 'array',
		'minItems'    => 1,
		'items'       => array(
			'type' => 'string',
			'enum' => array_keys( group_names() ),
		),
		'description' => 'What to bring back: database (pages, orders, users, settings), uploads (media), plugins, themes, others (the rest of wp-content). Take only what is needed: for a broken plugin or theme there is go-back-from-update or restore-one.',
	);
	$list = array(
		'list-backups'        => array(
			'label'       => __( 'List the backups', 'openplug-backup' ),
			'description' => 'Lists the backups on this server and the copies in the storage of the person, newest first.',
			'returns'     => 'backups: id, created, holds (database, uploads…), bytes, whole (false: do not trust it), tried (when try-backup said that it works, empty when it never did), kept (never deleted by itself), of_this_site; in_storage: id, created, whole; next (when the next automatic one is due, empty when they are off).',
			'run'         => __NAMESPACE__ . '\\act_list',
		),
		'back-up-now'         => array(
			'silent'      => true, // It changes nothing of the site: not in the history.
			'label'       => __( 'Back up now', 'openplug-backup' ),
			'description' => 'Starts a backup of what is chosen in the settings. Do it before a change that matters. The site stays online. Then ask get-progress until done is true.',
			'kind'        => 'change',
			'returns'     => 'done, progress, message.',
			'run'         => static function () {
				$started = start_backup();
				return is_wp_error( $started ) ? $started : tell_progress( step() );
			},
		),
		'get-progress'        => array(
			'silent'      => true, // It changes nothing of the site: not in the history.
			'label'       => __( 'How far the work is', 'openplug-backup' ),
			'description' => 'Goes on for some seconds with the backup or the restore under way, and says how far it is. Repeat it until done is true: without it the work goes on by itself, only more slowly.',
			'kind'        => 'change',
			'returns'     => 'done, progress (out of 100), message, last_backup, last_restore and last_try: ok, message (how the last ones went); question, when a restore waits for answer-restore: the message says why, and broken_pages lists the addresses that give an error.',
			'run'         => static function () {
				return tell_progress( job() ? step() : report( null, true ) );
			},
		),
		'stop-work'           => array(
			'silent'      => true, // It changes nothing of the site: not in the history.
			'label'       => __( 'Stop the backup or the restore', 'openplug-backup' ),
			'description' => 'Stops what is under way. A restore that is stopped puts the site back as it was before.',
			'kind'        => 'change',
			'returns'     => 'done (false when it is still putting things back: ask get-progress), message.',
			'run'         => static function () {
				if ( ! job() ) {
					return array(
						'done'    => true,
						'message' => 'Nothing was under way.',
					);
				}
				$result = stop( microtime( true ) + 10 );
				return array(
					'done'    => null !== $result,
					'message' => null === $result ? 'The site is being put back as it was.' : ( '' === $result ? __( 'It had already finished.', 'openplug-backup' ) : ( 'stopped' === $result ? __( 'Stopped. Nothing on the site has changed.', 'openplug-backup' ) : $result ) ),
				);
			},
		),
		'look-into-backup'    => array(
			'label'       => __( 'What a backup would bring back', 'openplug-backup' ),
			'description' => 'Compares a backup with the site of now: what was added since and would be lost, and the versions of plugins and themes. Read it before a restore, and tell the person.',
			'input'       => array( 'id' => $id ),
			'required'    => array( 'id' ),
			'returns'     => 'id, created, whole, database_would_lose (in words, empty when not known), problem (why the database cannot come back here), items: one (for restore-one), name, in_backup, now (versions, now is empty when it is not on the site).',
			'run'         => __NAMESPACE__ . '\\act_look',
		),
		'restore'             => array(
			'label'       => __( 'Restore a backup', 'openplug-backup' ),
			'silent'      => true, // The history gets its line at the end, in the restored database. See tell_history().
			'description' => 'Brings the site, or a part of it, back to the day of a backup. First it makes a backup of the site as it is now, checks the old one, and at the end checks that the site works: if not, all goes back. When the database is among what is restored, visitors find the site closed until it finishes. To take it back afterwards: go-back-from-restore. After a restore of the database the way in used by this program may not be valid any more. Then ask get-progress until done is true.',
			'kind'        => 'delete',
			'input'       => array(
				'id'   => $id,
				'what' => $what,
			),
			'required'    => array( 'id', 'what' ),
			'warning'     => static function ( $input ) {
				$backup = ready_backup( $input['id'] );
				if ( is_wp_error( $backup ) ) {
					return $backup;
				}
				$names = array_intersect_key( group_names(), array_flip( $input['what'] ) );
				$text  = sprintf( 'These parts of the site go back to %1$s: %2$s.', show_date( $backup['created'] ), implode( ', ', $names ) );
				return in_array( 'database', $input['what'], true ) ? $text . ' ' . losses_text( $backup ) . ' Whoever is logged in may have to log in again.' : $text;
			},
			'returns'     => 'done, progress, message.',
			'run'         => static function ( $input ) {
				$backup = ready_backup( $input['id'] );
				if ( is_wp_error( $backup ) ) {
					return $backup;
				}
				$started = start_restore( $backup['id'], $input['what'], true, false, true, true );
				return is_wp_error( $started ) ? $started : tell_progress( report( job(), false ) );
			},
		),
		'try-backup'          => array(
			'silent'      => true, // It changes nothing of the site.
			'label'       => __( 'Try a backup', 'openplug-backup' ),
			'description' => 'Does everything a restore does except changing the site: reads the backup, makes its tables with other names, takes its files out and checks them, then deletes all of it. The way to know whether a backup works before it is needed. It takes some minutes, and as much room as the site. Then ask get-progress until done is true, and read last_try.',
			'kind'        => 'change',
			'input'       => array( 'id' => $id ),
			'required'    => array( 'id' ),
			'returns'     => 'done, progress, message.',
			'run'         => static function ( $input ) {
				$started = start_try( $input['id'] );
				return is_wp_error( $started ) ? $started : tell_progress( report( job(), false ) );
			},
		),
		'answer-restore'      => array(
			'silent'      => true,
			'label'       => __( 'Say whether the restored site stays', 'openplug-backup' ),
			'description' => 'Only when get-progress gives a question: the site was restored but something in it gives an error. Look at the pages it lists, tell the person, and answer for them. Keeping it deletes what was there before, going back puts all of it in its place again: what was written on the site since the restore is copied first in a backup of the database.',
			'kind'        => 'delete',
			'input'       => array(
				'keep' => array(
					'type'        => 'boolean',
					'description' => 'true: the restored site stays. false: the site goes back as it was before the restore.',
				),
			),
			'required'    => array( 'keep' ),
			'warning'     => static function ( $input ) {
				return $input['keep'] ? 'The restored site stays, with the pages that give an error, and what was there before the restore is deleted from the server. The backup made before it stays in the list.' : going_back_text( (array) job() + array( 'what' => array() ) );
			},
			'returns'     => 'message. Then ask get-progress until done is true.',
			'run'         => static function ( $input ) {
				$said = answer_restore( $input['keep'] );
				return is_wp_error( $said ) ? $said : array( 'message' => $said );
			},
		),
		'go-back-from-restore' => array(
			'silent'      => true,
			'label'       => __( 'Go back to before the last restore', 'openplug-backup' ),
			'description' => 'Puts the site back as it was right before the last restore, from the backup made then. Possible for a week. The site of now is backed up first, so this can be taken back too. Then ask get-progress until done is true.',
			'kind'        => 'delete',
			'warning'     => static function () {
				$before = before_restore();
				if ( ! $before ) {
					return new \WP_Error( 'openplug_not_found', 'There is no restore of the last week to go back from. Older backups are in list-backups. Nothing has changed.', array( 'status' => 404 ) );
				}
				$copy = backup( $before['copy'] );
				return sprintf( 'The site goes back to how it was on %s. ', show_date( $copy['created'] ) ) . ( in_array( 'database', $copy['what'], true ) ? losses_text( $copy ) : '' );
			},
			'returns'     => 'done, progress, message.',
			'run'         => static function () {
				$started = return_restore();
				return is_wp_error( $started ) ? $started : tell_progress( report( job(), false ) );
			},
		),
		'restore-one'         => array(
			'label'       => __( 'Bring back one plugin or theme', 'openplug-backup' ),
			'told'        => __( 'Plugin or theme brought back', 'openplug-backup' ),
			'description' => 'Puts one plugin or theme back to the version it had in a backup. Nothing else changes, and its automatic updates are turned off. The version of now is kept for 30 days: see list-updates and go-back-from-update.',
			'kind'        => 'delete',
			'input'       => array(
				'id'  => $id,
				'one' => array(
					'type'        => 'string',
					'description' => 'As given by look-into-backup, such as plugin:folder/file.php.',
				),
			),
			'required'    => array( 'id', 'one' ),
			'warning'     => static function ( $input ) {
				$backup = backup( $input['id'] );
				$all    = $backup ? version_changes( $backup ) : array();
				return isset( $all[ $input['one'] ] ) ? sprintf( '%1$s goes from version %2$s to version %3$s. If it had changed the database in the meantime, the old version may not understand it.', $all[ $input['one'] ]['name'], '' === $all[ $input['one'] ]['to'] ? '(not on the site)' : $all[ $input['one'] ]['to'], $all[ $input['one'] ]['from'] ) : new \WP_Error( 'openplug_not_found', 'It is not in this backup. Read what there is with look-into-backup. Nothing has changed.', array( 'status' => 404 ) );
			},
			'returns'     => 'done, message.',
			'run'         => static function ( $input ) {
				return change_code( static function () use ( $input ) {
					return restore_one( $input['id'], $input['one'] );
				} );
			},
		),
		'list-updates'        => array(
			'label'       => __( 'Updates one can go back from', 'openplug-backup' ),
			'description' => 'Lists the plugins and themes updated in the last days, whose version of before is kept. The first place to look when the site broke after an update.',
			'returns'     => 'updates: id, kind (plugin or theme), name, from, to, when.',
			'run'         => static function () {
				$list = array();
				foreach ( recent_updates() as $id => $entry ) {
					$list[] = array(
						'id'   => (string) $id,
						'kind' => $entry['kind'],
						'name' => $entry['name'],
						'from' => $entry['from'],
						'to'   => $entry['to'],
						'when' => wp_date( 'Y-m-d H:i', $entry['time'] ),
					);
				}
				return array( 'updates' => $list );
			},
		),
		'go-back-from-update' => array(
			'label'       => __( 'Go back from an update', 'openplug-backup' ),
			'told'        => __( 'Update taken back', 'openplug-backup' ),
			'description' => 'Puts a plugin or theme given by list-updates back to the version it had before. Its automatic updates are turned off.',
			'kind'        => 'delete',
			'input'       => array( 'id' => array( 'type' => 'string' ) ),
			'required'    => array( 'id' ),
			'warning'     => static function ( $input ) {
				$all = recent_updates();
				return isset( $all[ $input['id'] ] ) ? sprintf( '%1$s goes from version %2$s back to version %3$s, which may have problems of security that the new one solved. Files added to its folder by hand may go away with the version of now, which is kept for 30 days or until its next update. Its automatic updates stop until somebody turns them on.', $all[ $input['id'] ]['name'], $all[ $input['id'] ]['to'], $all[ $input['id'] ]['from'] ) : new \WP_Error( 'openplug_not_found', __( 'The version of before is not kept any more.', 'openplug-backup' ), array( 'status' => 404 ) );
			},
			'returns'     => 'done, message.',
			'run'         => static function ( $input ) {
				return change_code( static function () use ( $input ) {
					return undo_update( $input['id'] );
				} );
			},
		),
		'keep-backup'         => array(
			'label'       => __( 'Keep a backup', 'openplug-backup' ),
			'told'        => __( 'Backup kept, or let go', 'openplug-backup' ),
			'description' => 'Marks a backup to stay until somebody deletes it, or lets it go when newer ones take its place.',
			'kind'        => 'change',
			'input'       => array(
				'id'   => $id,
				'keep' => array( 'type' => 'boolean' ),
			),
			'required'    => array( 'id', 'keep' ),
			'returns'     => 'done, and undo.',
			'run'         => static function ( $input ) {
				$done = keep_backup( backup( $input['id'] ), $input['keep'] );
				return is_wp_error( $done ) ? $done : array(
					'done' => true,
					'undo' => array(
						'action' => 'openplug-backup/keep-backup',
						'input'  => array( 'keep' => ! $input['keep'] ) + $input,
					),
				);
			},
		),
		'delete-backup'       => array(
			'label'       => __( 'Delete a backup', 'openplug-backup' ),
			'told'        => __( 'Backup deleted', 'openplug-backup' ),
			'description' => 'Deletes one backup from this server. It is rarely needed: the oldest ones go away by themselves.',
			'kind'        => 'delete',
			'input'       => array( 'id' => $id ),
			'required'    => array( 'id' ),
			'warning'     => static function ( $input ) {
				$backup = backup( $input['id'] );
				if ( ! $backup ) {
					return new \WP_Error( 'openplug_not_found', __( 'This backup is not there any more.', 'openplug-backup' ), array( 'status' => 404 ) );
				}
				return sprintf( 'The backup of %1$s is deleted from the server and cannot come back. %2$d others stay.', show_date( $backup['created'] ), count( backups() ) - 1 );
			},
			'returns'     => 'done.',
			'run'         => static function ( $input ) {
				if ( job() ) {
					return busy();
				}
				if ( ! backup( $input['id'] ) ) {
					return new \WP_Error( 'openplug_not_found', __( 'This backup is not there any more.', 'openplug-backup' ), array( 'status' => 404 ) );
				}
				delete_backup( $input['id'] );
				return array( 'done' => null === backup( $input['id'] ) );
			},
		),
	);
	foreach ( $list as $name => $action ) {
		$list[ $name ]['capability'] = capability();
	}
	return $list;
}

/**
 * How a job goes, with how the last ones went.
 *
 * @param array $now See report().
 * @return array
 */
function tell_progress( array $now ) {
	$last = last();
	$told = array(
		'done'     => ! empty( $now['done'] ),
		'progress' => (int) $now['progress'],
		'message'  => wp_strip_all_tags( $now['message'] ),
	);
	if ( isset( $now['error'] ) ) {
		$told['error'] = wp_strip_all_tags( $now['error'] );
	}
	$job = job();
	if ( $job && 'wait' === $job['phase'] && ! empty( $job['asks'] ) ) {
		$told['question']     = 'Does the restored site stay like this? Use answer-restore.';
		$told['broken_pages'] = broken_pages( $job );
	}
	foreach ( array( 'backup', 'restore', 'try' ) as $type ) {
		$told[ 'last_' . $type ] = isset( $last[ $type ] ) ? array(
			'ok'      => (bool) $last[ $type ]['ok'],
			'message' => wp_strip_all_tags( $last[ $type ]['message'] ),
		) : null;
	}
	return $told;
}

/**
 * A backup that can be restored from here, or why not.
 *
 * @param string $id ID.
 * @return array|\WP_Error
 */
function ready_backup( $id ) {
	$backup = backup( $id );
	if ( ! $backup ) {
		return new \WP_Error( 'openplug_not_found', __( 'This backup is not there any more.', 'openplug-backup' ) . ' Read those there are with list-backups.', array( 'status' => 404 ) );
	}
	if ( needs_move( $backup ) ) {
		return new \WP_Error( 'openplug_other_site', 'This backup is of a site with another address. The person brings it here from the page of the plugin, where they see what changes. Nothing has changed.', array( 'status' => 409 ) );
	}
	if ( missing_parts( $backup ) ) {
		return new \WP_Error( 'openplug_not_whole', __( 'Some files of this backup are missing or not whole. Nothing was changed.', 'openplug-backup' ), array( 'status' => 409 ) );
	}
	return $backup;
}

/**
 * Changes a plugin or theme, when this site and this person allow it.
 *
 * @param callable $do Does it, and says what was done.
 * @return array|\WP_Error
 */
function change_code( $do ) {
	if ( ! can_undo() || ! wp_is_file_mod_allowed( 'openplug_backup_undo' ) ) {
		return new \WP_Error( 'openplug_not_allowed', __( 'This site does not allow to change plugins and themes from the dashboard.', 'openplug-backup' ), array( 'status' => 403 ) );
	}
	if ( job() ) {
		return busy();
	}
	$done = $do();
	return is_wp_error( $done ) ? $done : array(
		'done'    => true,
		'message' => wp_strip_all_tags( $done ),
	);
}

/**
 * Action: the backups there are.
 *
 * @return array
 */
function act_list() {
	$here = array();
	foreach ( backups() as $backup ) {
		$here[] = array(
			'id'           => $backup['id'],
			'created'      => wp_date( 'Y-m-d H:i', $backup['created'] ),
			'holds'        => $backup['what'],
			'bytes'        => array_sum( $backup['parts'] ),
			'whole'        => ! missing_parts( $backup ),
			'tried'        => $backup['tried'] ? wp_date( 'Y-m-d H:i', $backup['tried'] ) : '',
			'kept'         => ! empty( $backup['kept'] ),
			'of_this_site' => is_mine( $backup ),
		);
	}
	$there = array();
	foreach ( away() as $entry ) {
		if ( empty( $entry['gone'] ) ) {
			$there[] = array(
				'id'      => $entry['id'],
				'created' => wp_date( 'Y-m-d H:i', $entry['created'] ),
				'whole'   => ! empty( $entry['whole'] ),
			);
		}
	}
	$next = next_start();
	return array(
		'backups'    => $here,
		'in_storage' => $there,
		'next'       => $next ? wp_date( 'Y-m-d H:i', $next ) : '',
	);
}

/**
 * Action: what a backup would bring back.
 *
 * @param array $input Input.
 * @return array|\WP_Error
 */
function act_look( array $input ) {
	$backup = backup( $input['id'] );
	if ( ! $backup ) {
		return new \WP_Error( 'openplug_not_found', __( 'This backup is not there any more.', 'openplug-backup' ) . ' Read those there are with list-backups.', array( 'status' => 404 ) );
	}
	$items = array();
	foreach ( version_changes( $backup ) as $one => $about ) {
		$items[] = array(
			'one'       => (string) $one,
			'name'      => $about['name'],
			'in_backup' => $about['from'],
			'now'       => $about['to'],
		);
	}
	return array(
		'id'                  => $backup['id'],
		'created'             => wp_date( 'Y-m-d H:i', $backup['created'] ),
		'whole'               => ! missing_parts( $backup ),
		'database_would_lose' => losses_text( $backup ),
		'problem'             => in_array( 'database', $backup['what'], true ) ? wp_strip_all_tags( (string) database_problem( $backup ) ) : '',
		'items'               => $items,
	);
}
