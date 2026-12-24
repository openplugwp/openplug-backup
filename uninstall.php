<?php
/**
 * Removes the settings. The backups stay: deleting the plugin must not delete them.
 *
 * @package OpenPlug\Backup
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require __DIR__ . '/includes/leave.php';

( static function () {
	$key  = get_option( 'openplug_backup_key' );
	$own  = (array) get_option( 'openplug_backup' );
	$name = $key . '-' . substr( md5( DB_NAME . '|' . $GLOBALS['wpdb']->base_prefix ), 0, 8 ); // As in state_file().
	// What a job or an upload stopped halfway left beside the backups.
	foreach ( $key ? array_filter( array( WP_CONTENT_DIR . '/openplug-backups-' . $key, isset( $own['folder'] ) ? $own['folder'] : '' ) ) : array() as $folder ) {
		foreach ( (array) json_decode( is_file( "$folder/updates-$name.json" ) ? (string) file_get_contents( "$folder/updates-$name.json" ) : '', true ) as $entry ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of ours.
			empty( $entry['zip'] ) || wp_delete_file( "$folder/" . basename( $entry['zip'] ) );
		}
		foreach ( array( 'job', 'care', 'away', 'give', 'updates', 'before', 'added', 'sent' ) as $file ) { // Of the copies in the storage only our list goes: they stay, as the backups.
			is_file( "$folder/$file-$name.json" ) && wp_delete_file( "$folder/$file-$name.json" );
			is_file( "$folder/$file-$name.json.tmp" ) && wp_delete_file( "$folder/$file-$name.json.tmp" );
		}
		foreach ( array( "upload-$name.part", "care-$name.lock" ) as $file ) {
			is_file( "$folder/$file" ) && wp_delete_file( "$folder/$file" );
		}
	}
	wp_delete_file( WP_CONTENT_DIR . "/openplug-backups-$key/job.lock" ); // Not in a folder chosen by hand: another site may use it.
	// A restore that was waiting for an answer has it: the site stays as it is. Installed again, the plugin must not ask, and
	// go back to a day that is far by then. What was there before stays where it is, as the tables below.
	$room = WP_CONTENT_DIR . '/openplug-restore-' . $key;
	$job  = $key && is_file( "$room/job.json" ) ? json_decode( (string) file_get_contents( "$room/job.json" ), true ) : null; // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of ours.
	if ( isset( $job['phase'] ) && in_array( $job['phase'], array( 'wait', 'clean' ), true ) && ! is_file( "$room/undo.txt" ) ) {
		wp_delete_file( "$room/job.json" );
		wp_delete_file( "$room/moves.txt" );
	}
	// The folder goes only if there is no backup inside.
	$folder = WP_CONTENT_DIR . '/openplug-backups-' . $key;
	if ( $key && is_dir( $folder ) && ! glob( addcslashes( $folder, '*?[' ) . '/*', GLOB_ONLYDIR ) ) {
		foreach ( array_diff( scandir( $folder ), array( '.', '..' ) ) as $name ) {
			wp_delete_file( "$folder/$name" );
		}
		rmdir( $folder ); // phpcs:ignore WordPress.WP.AlternativeFunctions
	}
	array_map( 'wp_delete_file', (array) glob( WPMU_PLUGIN_DIR . '/*000-openplug-restore.php' ) );
	foreach ( (array) glob( addcslashes( ABSPATH, '*?[' ) . 'openplug-rescue*.php' ) as $file ) {
		if ( false !== strpos( (string) file_get_contents( $file, false, null, 0, 200 ), 'OPBackup: repairs a site that does not open' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of the site.
			wp_delete_file( $file );
		}
	}
	wp_delete_file( WP_CONTENT_DIR . '/.openplug-closed' );
	$guard = WP_CONTENT_DIR . '/db-error.php';
	if ( is_file( $guard ) && false !== strpos( file_get_contents( $guard ), 'Written by OPBackup during a restore' ) ) { // phpcs:ignore WordPress.WP.AlternativeFunctions -- A file of the site.
		wp_delete_file( $guard );
	}
	// New tables that a restore stopped halfway did not use. Those of before may be the only copy: they stay.
	$new = 'openplug_' . strtolower( substr( $key, 0, 8 ) ) . '_' . substr( $name, -8 ) . '_new_'; // As in temporary().
	foreach ( $key ? $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( 'SHOW TABLES LIKE %s', $GLOBALS['wpdb']->esc_like( $new ) . '%' ) ) : array() as $table ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'DROP TABLE IF EXISTS %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}
	$sites = is_multisite() ? get_sites( array( 'fields' => 'ids', 'number' => 0 ) ) : array( 0 );
	foreach ( $sites as $site ) {
		$site && switch_to_blog( $site );
		delete_option( 'openplug_backup' );
		delete_option( 'openplug_backup_key' );
		delete_option( 'openplug_backup_last' );
		delete_option( 'openplug_backup_exchange' );
		wp_clear_scheduled_hook( 'openplug_backup_start' );
		wp_clear_scheduled_hook( 'openplug_backup_step' );
		wp_clear_scheduled_hook( 'openplug_backup_care' );
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->options} WHERE option_name LIKE '\_transient%openplug\_backup\_%'" ); // phpcs:ignore WordPress.DB -- What was typed in a form, or a code nobody looked at.
		$site && restore_current_blog();
	}
} )();
