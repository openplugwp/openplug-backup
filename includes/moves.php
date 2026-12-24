<?php
/**
 * What comes here from other plugins. The page that does it is in move.php.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Plugins that make backups.
 *
 * @return array[] See sdk/INTERFACE.md.
 */
function moves() {
	return Move::same(
		array(
			'UpdraftPlus' => array( 'updraftplus/updraftplus.php' ),
			'BackWPup' => array( 'backwpup/backwpup.php', 'backwpup-pro/backwpup.php' ),
			'WPvivid' => array( 'wpvivid-backuprestore/wpvivid-backuprestore.php' ),
			'Backuply' => array( 'backuply/backuply.php' ),
			'Duplicator' => array( 'duplicator/duplicator.php', 'duplicator-pro/duplicator-pro.php' ),
		),
		__( 'Its backups can only be restored with it: keep them, and the plugin, until you have some made here.', 'openplug-backup' )
	);
}
