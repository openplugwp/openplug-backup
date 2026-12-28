<?php
/**
 * Plugin Name:       OPBackup
 * Description:       Backups of files and database, read again and sent to your storage, with a restore from the dashboard.
 * Version:           1.1.0
 * Requires at least: 6.4
 * Requires PHP:      7.4
 * Author:            OpenPlugWP
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       openplug-backup
 * Update URI:        https://openplugwp.com/plugins/openplug-backup/
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

const VERSION = '1.1.0';

require_once __DIR__ . '/includes/suite.php';
require_once __DIR__ . '/includes/actions.php';
require_once __DIR__ . '/includes/settings.php';
require_once __DIR__ . '/includes/storage.php';
require_once __DIR__ . '/includes/lock.php';
require_once __DIR__ . '/includes/job.php';
require_once __DIR__ . '/includes/database.php';
require_once __DIR__ . '/includes/files.php';
require_once __DIR__ . '/includes/restore.php';
require_once __DIR__ . '/includes/transfer.php';
require_once __DIR__ . '/includes/cloud.php';
require_once __DIR__ . '/includes/care.php';
require_once __DIR__ . '/includes/fetch.php';
require_once __DIR__ . '/includes/one.php';
require_once __DIR__ . '/includes/updates.php';
require_once __DIR__ . '/includes/compare.php';
require_once __DIR__ . '/includes/rescue-screen.php';
require_once __DIR__ . '/includes/move.php';
require_once __DIR__ . '/includes/address.php';
require_once __DIR__ . '/includes/safe.php';
require_once __DIR__ . '/includes/health.php';

/**
 * Loads what only the dashboard needs, and who asks for it from outside: see actions.php.
 */
function load_admin() {
	require_once __DIR__ . '/includes/setup.php';
	require_once __DIR__ . '/includes/admin.php';
	require_once __DIR__ . '/includes/elsewhere.php';
	require_once __DIR__ . '/includes/abilities.php';
	require_once __DIR__ . '/includes/moves.php';
}
if ( is_admin() ) {
	load_admin();
}

/**
 * Settings of the plugin.
 *
 * @return Settings
 */
function settings() {
	static $settings = null;
	if ( null === $settings ) {
		$settings = new Settings(
			'openplug_backup',
			array(
				'what'         => array( 'database', 'uploads', 'plugins', 'themes', 'others' ),
				'skip'         => array( '*/.git/*', '*.log' ),
				'schedule'     => 'off',
				'hour'         => 3,
				'weekday'      => 1,
				'monthday'     => 1,
				'keep'         => 5,
				'folder'       => '',
				'tell'         => 'failed',
				'email'        => '',
				'updates'      => 1,
				'where'        => 'off',
				's3_address'   => '',
				's3_bucket'    => '',
				's3_key'       => '',
				's3_secret'    => '',
				's3_region'    => '',
				'dav_address'  => '',
				'dav_user'     => '',
				'dav_password' => '',
				'locked'       => 0,
				'lock'         => '',
				'lock_salt'    => '',
			),
			__NAMESPACE__ . '\\settings_page'
		);
	}
	return $settings;
}
settings();

register_activation_hook(
	__FILE__,
	function () {
		if ( is_main_site() && false === get_option( 'openplug_backup' ) && ! get_option( 'openplug_backup_key' ) ) {
			settings()->begin();
			// Chosen in advance in the first steps. Nothing runs until somebody presses the button.
			settings()->update( array( '_draft' => array( 'schedule' => recommended_schedule() ) ) );
		}
		plan();
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		$job = job();
		// A restore halfway puts everything back: without the plugin nobody would. From a sub-site it does nothing.
		// One that waits for the dashboard goes on waiting: the site is in use, and rescue() still loads the plugin.
		( $job && 'wait' === $job['phase'] ) || stop();
		wp_clear_scheduled_hook( 'openplug_backup_start' );
		wp_clear_scheduled_hook( 'openplug_backup_step' );
		wp_clear_scheduled_hook( 'openplug_backup_care' );
	}
);
