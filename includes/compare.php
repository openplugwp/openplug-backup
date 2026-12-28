<?php
/**
 * What changed since a backup: what a restore would lose, and which plugins and themes have another version.
 * One of them alone can go back, without a restore.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins and themes that are here now, to be written in a backup.
 *
 * @return array[] See clean_versions().
 */
function versions_now() {
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$list = array();
	foreach ( get_plugins() as $file => $data ) {
		if ( '.' !== dirname( $file ) ) {
			$list['plugins'][ $file ] = array( wp_strip_all_tags( $data['Name'] ), $data['Version'] );
		}
	}
	foreach ( wp_get_themes() as $name => $theme ) {
		$list['themes'][ $name ] = array( wp_strip_all_tags( $theme->get( 'Name' ) ), (string) $theme->get( 'Version' ) );
	}
	return $list;
}

/**
 * Counts what was added to the database after a backup.
 *
 * @param array $backup Backup.
 * @return array|null See added_since().
 */
function losses( array $backup ) {
	return is_mine( $backup ) ? added_since( $backup['created'] ) : null;
}

/**
 * Counts what was added to the database after a time.
 *
 * @param int $time Time.
 * @return array{new:int[],changed:int}|null Names of things => how many. Null when it can't be known.
 */
function added_since( $time ) {
	global $wpdb;
	if ( is_multisite() ) {
		return null;
	}
	$gmt   = gmdate( 'Y-m-d H:i:s', $time );
	$local = wp_date( 'Y-m-d H:i:s', $time );
	$new   = array();
	// phpcs:disable WordPress.DB.DirectDatabaseQuery -- Numbers of now, asked once.
	$orders = $wpdb->prefix . 'wc_orders';
	$apart  = 'yes' === get_option( 'woocommerce_custom_orders_table_enabled' ) && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $orders ) ) ) === $orders;
	if ( $apart ) {
		$new[ __( 'Orders', 'openplug-backup' ) ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE date_created_gmt > %s AND type = 'shop_order' AND status NOT IN ('trash', 'auto-draft', 'wc-checkout-draft')", $orders, $gmt ) );
	}
	$types = get_post_types( array( 'show_ui' => true ), 'objects' );
	unset( $types['wp_block'], $types['wp_navigation'], $types['wp_global_styles'] );
	if ( $apart ) {
		unset( $types['shop_order'] );
	}
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_type, COUNT(*) AS many FROM $wpdb->posts WHERE post_date > %s AND post_status NOT IN ('auto-draft', 'trash', 'future', 'wc-checkout-draft') GROUP BY post_type", $local ), OBJECT_K );
	foreach ( $types as $type => $about ) {
		if ( ! empty( $rows[ $type ] ) ) {
			$new[ 'shop_order' === $type ? __( 'Orders', 'openplug-backup' ) : $about->labels->name ] = (int) $rows[ $type ]->many;
		}
	}
	$new[ __( 'Comments', 'openplug-backup' ) ] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->comments WHERE comment_date_gmt > %s AND comment_type IN ('', 'comment', 'review') AND comment_approved IN ('0', '1')", $gmt ) );
	$new[ __( 'Users', 'openplug-backup' ) ]    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->users WHERE user_registered > %s", $gmt ) );

	$known   = $types ? implode( "', '", array_map( 'esc_sql', array_keys( $types ) ) ) : 'post';
	$changed = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_modified > %s AND post_date <= %s AND post_status NOT IN ('auto-draft', 'trash') AND post_type IN ('$known')", $local, $local ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Names cleaned above.
	// phpcs:enable
	return array(
		'new'     => array_filter( $new ),
		'changed' => $changed,
	);
}

/**
 * Says what a restore of the database would lose.
 *
 * @param array $backup Backup.
 * @return string Nothing when it is not known.
 */
function losses_text( array $backup ) {
	return added_text( losses( $backup ) );
}

/**
 * The same, for what was counted.
 *
 * @param array|null $lost See added_since().
 * @return string Nothing when it is not known.
 */
function added_text( $lost ) {
	if ( ! $lost ) {
		return '';
	}
	$list = array();
	foreach ( $lost['new'] as $name => $many ) {
		/* translators: 1: name of a type of content, such as Pages, 2: how many. */
		$list[] = sprintf( __( '%1$s: %2$s', 'openplug-backup' ), $name, number_format_i18n( $many ) );
	}
	$text = $list
		/* translators: %s: list such as "Orders: 14, Pages: 2". */
		? sprintf( __( 'You lose what was added since then. %s.', 'openplug-backup' ), implode( ', ', $list ) )
		: __( 'No page, order, comment or user was added since then.', 'openplug-backup' );
	if ( $lost['changed'] ) {
		/* translators: %s: number of pages and other contents. */
		$text .= ' ' . sprintf( _n( '%s content changed since then goes back to how it was.', '%s contents changed since then go back to how they were.', $lost['changed'], 'openplug-backup' ), number_format_i18n( $lost['changed'] ) );
	}
	return $text;
}

/**
 * Plugins and themes of a backup, with the version of that day and the one of now.
 *
 * @param array $backup Backup.
 * @return array[] kind:item => name, from (of that day) and to (of now, empty when it is not here).
 */
function version_changes( array $backup ) {
	$list = array();
	foreach ( $backup['versions'] as $group => $items ) {
		foreach ( in_array( $group, $backup['what'], true ) ? $items : array() as $item => $about ) {
			$kind = rtrim( $group, 's' );
			$now  = about_item( $kind, (string) $item );

			$list[ "$kind:$item" ] = array(
				'name' => $about[0],
				'from' => $about[1],
				'to'   => $now ? $now['version'] : '',
			);
		}
	}
	return $list;
}

/**
 * Prints the choice of one plugin or theme to bring back alone.
 *
 * @param array $backup Backup.
 */
function render_one( array $backup ) {
	$list = can_undo() ? version_changes( $backup ) : array();
	if ( ! $list ) {
		return;
	}
	uasort(
		$list,
		function ( $a, $b ) { // Those that changed first.
			return array( $a['from'] === $a['to'], $a['name'] ) <=> array( $b['from'] === $b['to'], $b['name'] );
		}
	);
	settings()->open_panel( __( 'Only one plugin or theme', 'openplug-backup' ), __( 'If the trouble is in one of them, bring back only that one. Pages, orders and all the rest stay as they are now.', 'openplug-backup' ) );
	settings()->open_form( 'openplug_backup_one' );
	echo '<div class="openplug-body"><input type="hidden" name="id" value="' . esc_attr( $backup['id'] ) . '"><p><label for="openplug-one">' . esc_html__( 'Which one', 'openplug-backup' ) . '</label></p><p><select id="openplug-one" name="one">';
	foreach ( $list as $key => $about ) {
		if ( '' === $about['to'] ) {
			/* translators: %s: version. */
			$note = sprintf( __( '%s, not here now', 'openplug-backup' ), $about['from'] );
		} elseif ( $about['from'] === $about['to'] ) {
			/* translators: %s: version. */
			$note = sprintf( __( '%s, the same as now', 'openplug-backup' ), $about['from'] );
		} else {
			/* translators: 1: version of that day, 2: version of now. */
			$note = sprintf( __( '%1$s, now %2$s', 'openplug-backup' ), $about['from'], $about['to'] );
		}
		echo '<option value="' . esc_attr( $key ) . '">' . esc_html( $about['name'] . ' (' . $note . ')' ) . '</option>';
	}
	echo '</select> <button type="submit" class="button" data-openplug-confirm="' . esc_attr__( 'Bring this one back to how it was that day? Files added to its folder by hand may go away with the version of now, which is kept for 30 days or until its next update: you can go back to it. If a newer version changed its data, the old one may not understand them.', 'openplug-backup' ) . '" data-openplug-yes="' . esc_attr__( 'Bring it back', 'openplug-backup' ) . '">' . esc_html__( 'Bring it back', 'openplug-backup' ) . '</button></p></div></form>';
	settings()->close_panel();
}

/**
 * Takes one plugin or theme out of a backup, and puts it in its place. The version of now is kept, as before an update.
 *
 * @param string $id  Backup ID.
 * @param string $one As in version_changes().
 * @return string|\WP_Error What was done.
 */
function restore_one( $id, $one ) {
	$backup = backup( $id );
	$list   = $backup ? version_changes( $backup ) : array();
	if ( ! isset( $list[ $one ] ) ) {
		return new \WP_Error( 'missing', __( 'This backup is not there any more.', 'openplug-backup' ) );
	}
	list( $kind, $item ) = explode( ':', $one, 2 );

	if ( function_exists( 'set_time_limit' ) ) {
		set_time_limit( 300 ); // phpcs:ignore Squiz.PHP.DiscouragedFunctions
	}
	$about = about_item( $kind, $item );
	$alone = is_kept_alone( $kind, $item, $about );
	$copy  = $about && ! $alone ? copy_version( $kind, $item ) : null;
	if ( $about && ! $alone && ! $copy ) {
		return new \WP_Error( 'copy', __( 'The version of now could not be copied first, so nothing was changed. The disk may be full.', 'openplug-backup' ) );
	}
	$done = put_version(
		$kind,
		$item,
		$list[ $one ]['from'],
		function ( $to, $path ) use ( $backup ) {
			foreach ( preg_grep( '/^files-.*\.zip$/', array_keys( $backup['parts'] ) ) as $part ) {
				take_folder( $backup, $part, $path, $to );
			}
		},
		skip_of( $backup )
	);
	if ( $copy && is_wp_error( $done ) ) {
		wp_delete_file( folder() . '/' . $copy['zip'] );
	} elseif ( $copy ) {
		$copy = list_version( array( 'one' => true ) + $copy );
	}
	if ( is_wp_error( $done ) ) {
		return $done;
	}
	/* translators: 1: name of a plugin or theme, 2: version. */
	$text = sprintf( __( '%1$s is back at version %2$s. Open your site and see whether it works now.', 'openplug-backup' ), $list[ $one ]['name'], $list[ $one ]['from'] );
	$text .= $copy ? ' ' . __( 'The version that was there is kept for 30 days, or until its next update: you can go back to it from this page.', 'openplug-backup' ) : '';
	return hold_updates( $kind, $item ) ? $text . ' ' . __( 'Its automatic updates are off now: turn them on again when a version without the problem is out.', 'openplug-backup' ) : $text;
}

/**
 * Takes a folder out of one ZIP of a backup.
 *
 * @param array  $backup Backup.
 * @param string $part   Name of the ZIP.
 * @param string $path   Folder, from wp-content.
 * @param string $to     Where to put it.
 * @throws \Exception When it can't be read.
 */
function take_folder( array $backup, $part, $path, $to ) {
	$file  = folder() . "/{$backup['id']}/$part";
	$zip   = new \ZipArchive();
	$names = array();
	if ( true !== $zip->open( $file ) ) {
		/* translators: %s: file name. */
		throw new \Exception( esc_html( sprintf( __( 'The file %s of the backup cannot be read.', 'openplug-backup' ), $part ) ) );
	}
	for ( $i = 0; $i < $zip->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions
		$name = (string) $zip->getNameIndex( $i );
		if ( 0 === strpos( $name, "$path/" ) && '/' !== substr( $name, -1 ) && is_safe( $name ) ) {
			$names[ $i ] = $name;
		}
	}
	if ( ! $names ) {
		return;
	}
	if ( isset( $backup['sums'][ $part ] ) && hash_file( 'sha256', $file ) !== $backup['sums'][ $part ][0] ) {
		/* translators: %s: file name. */
		throw new \Exception( esc_html( sprintf( __( 'The file %s of this backup is damaged. Nothing was changed.', 'openplug-backup' ), $part ) ) );
	}
	take_out( $zip, $names, $to, wp_normalize_path( WP_CONTENT_DIR ) );
}

/**
 * Whether no copy of a plugin or theme is made before it changes: ours, or one that put_version() refuses.
 *
 * @param string     $kind  plugin or theme.
 * @param string     $item  File of the plugin, or folder of the theme.
 * @param array|null $about See about_item().
 * @return bool
 */
function is_kept_alone( $kind, $item, $about ) {
	return 'plugin' === $kind && ( '.' === dirname( $item ) || plugin_basename( dirname( __DIR__ ) . '/openplug-backup.php' ) === $item ) || ( $about && is_link( $about['path'] ) );
}
