<?php
/**
 * What the page is made of: the first steps and the settings.
 *
 * @package OpenPlug\Backup
 */

namespace OpenPlug\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * The first steps: one page, already filled in. Its button starts the first backup.
 *
 * @return array
 */
function setup_steps() {
	if ( ! is_main_site() ) {
		return array();
	}
	return array(
		'protect' => array(
			'title'  => __( 'Protect this site', 'openplug-backup' ),
			'text'   => esc_html__( 'The choices are already the right ones for a site like yours. Press the button, and the first backup starts at once. Your site stays online.', 'openplug-backup' ),
			'fields' => array(
				'schedule' => array(
					'type'        => 'cards',
					'help'        => '',
					'recommended' => recommended_schedule(),
					'options'     => array(
						'daily'  => array( __( 'Every day', 'openplug-backup' ), __( 'For a shop, or a site that changes often.', 'openplug-backup' ) ),
						'weekly' => array( __( 'Every week', 'openplug-backup' ), __( 'For the other sites.', 'openplug-backup' ) ),
					),
				),
				'where',
				's3_address',
				's3_bucket',
				's3_key',
				's3_secret',
				'dav_address',
				'dav_user',
				'dav_password',
			),
			'more'   => array( 'hour' => array( 'when' => null ) ),
			'save'   => __NAMESPACE__ . '\\save_setup',
			'button' => __( 'Start protecting', 'openplug-backup' ),
			'done'   => __( 'Your site is protected from now on. This is its first backup.', 'openplug-backup' ),
		),
	);
}

/**
 * Starts the first backup. If it can't start, the person is still there and reads why.
 *
 * @param array $values What was chosen.
 * @return array|\WP_Error
 */
function save_setup( array $values ) {
	if ( 'off' !== $values['where'] ) {
		$wrong = cloud_problem( place( $values ) );
		if ( '' !== $wrong ) {
			return new \WP_Error( 'cloud', $wrong );
		}
		is_tried( true );
	}
	$started = start_backup();
	return is_wp_error( $started ) && 'busy' !== $started->get_error_code() ? $started : $values;
}

/**
 * Describes the page.
 *
 * @return array
 */
function settings_page() {
	global $wp_locale;
	$hours = array();
	for ( $i = 0; $i < 24; $i++ ) {
		$hours[ $i ] = wp_date( get_option( 'time_format' ), $i * HOUR_IN_SECONDS, new \DateTimeZone( 'UTC' ) );
	}
	$on     = array( 'daily', 'weekly', 'monthly' );
	$groups = group_names();
	return array(
		'name'       => 'OPBackup',
		'title'      => __( 'Backups', 'openplug-backup' ),
		'menu'       => __( 'Backups', 'openplug-backup' ),
		'main'       => array( 79, 'M10 2a8 8 0 0 0-7.700 5.800L1 6.500V12h5.500L4.200 9.700A6 6 0 1 1 6 14.500L4.600 15.900A8 8 0 1 0 10 2zM9 6v5l4 2 .8-1.500L10.800 10V6z' ),
		'intro'      => __( 'Copies of your site, ready to bring it back if something goes wrong.', 'openplug-backup' ),
		'capability' => capability(),
		'overview'   => __NAMESPACE__ . '\\overview',
		'setup'      => setup_steps(),
		'tabs'       => array(
			'backups'  => array(
				'title'  => __( 'Backups', 'openplug-backup' ),
				'render' => __NAMESPACE__ . '\\render_backups',
			),
			'settings' => array(
				'title'    => __( 'Settings', 'openplug-backup' ),
				'sections' => array(
					array(
						'id'     => 'auto',
						'title'  => __( 'Automatic backups', 'openplug-backup' ),
						'text'   => __( 'A new backup at regular times, without having to remember it.', 'openplug-backup' ),
						'fields' => array(
							'schedule' => array(
								'type'    => 'select',
								'label'   => __( 'How often', 'openplug-backup' ),
								'options' => array(
									'off'     => __( 'Never, only when I press the button', 'openplug-backup' ),
									'daily'   => __( 'Every day', 'openplug-backup' ),
									'weekly'  => __( 'Every week', 'openplug-backup' ),
									'monthly' => __( 'Every month', 'openplug-backup' ),
								),
								'help'    => __( 'Every day for a shop or a site that changes often, every week for the others.', 'openplug-backup' ),
							),
							'weekday'  => array(
								'type'    => 'select',
								'label'   => __( 'Day of the week', 'openplug-backup' ),
								'options' => $wp_locale->weekday,
								'when'    => array( 'schedule' => array( 'weekly' ) ),
							),
							'monthday' => array(
								'type'    => 'select',
								'label'   => __( 'Day of the month', 'openplug-backup' ),
								'options' => array_combine( range( 1, 28 ), range( 1, 28 ) ),
								'when'    => array( 'schedule' => array( 'monthly' ) ),
							),
							'hour'     => array(
								'type'    => 'select',
								'label'   => __( 'Time', 'openplug-backup' ),
								'options' => $hours,
								'when'    => array( 'schedule' => $on ),
								'help'    => __( 'Choose an hour with few visitors. The backup starts with the first visit after it.', 'openplug-backup' ),
							),
							'updates'  => array(
								'type'  => 'checkbox',
								'label' => __( 'Before each update', 'openplug-backup' ),
								'text'  => __( 'Keep the version there was of each plugin and theme, to go back if the new one breaks something', 'openplug-backup' ),
								/* translators: %s: number of days. */
								'help'  => sprintf( __( 'Only that plugin goes back, and nothing else. It is kept for %s days.', 'openplug-backup' ), UPDATE_DAYS ),
							),
						),
					),
					array(
						'id'     => 'away',
						'title'  => __( 'A copy away from this server', 'openplug-backup' ),
						'text'   => __( 'A backup on the same server is lost together with the server. Each new one can go by itself to a storage of yours.', 'openplug-backup' ),
						'fields' => cloud_fields(),
					),
					array(
						'id'     => 'lock',
						'title'  => __( 'Password of the copies', 'openplug-backup' ),
						'text'   => __( 'A backup holds all that your site knows, also about your customers. With a password, who finds a copy can\'t read it.', 'openplug-backup' ),
						'fields' => array(
							'locked' => array(
								'local' => true, // Not for another site.
								'type'  => 'checkbox',
								'label' => __( 'Close the copies', 'openplug-backup' ),
								'text'  => __( 'Close with a password the copies that leave this server: those in your storage and those you download', 'openplug-backup' ),
							),
							'lock'   => array(
								'type'     => 'password',
								'label'    => __( 'Password', 'openplug-backup' ),
								'help'     => __( 'At least 10 characters. Write it down somewhere else than on this site: without it nobody can open the copies, not even us. If you change it, the copies already made keep the one of before.', 'openplug-backup' ),
								'sanitize' => __NAMESPACE__ . '\\clean_lock',
								'when'     => array( 'locked' => array( 1 ) ),
							),
						),
					),
					array(
						'title'  => __( 'What to copy', 'openplug-backup' ),
						'text'   => __( 'For automatic backups and for those you start yourself. WordPress itself is not copied: you can always download it again.', 'openplug-backup' ),
						'fields' => array(
							'what' => array(
								'type'    => 'checks',
								'label'   => __( 'Contents', 'openplug-backup' ),
								'options' => array(
									'database' => array( $groups['database'], __( 'Pages, posts, orders, users and settings.', 'openplug-backup' ) ),
									'uploads'  => array( $groups['uploads'], __( 'Images and files you have uploaded. Usually the largest part.', 'openplug-backup' ) ),
									'plugins'  => array( $groups['plugins'], '' ),
									'themes'   => array( $groups['themes'], '' ),
									'others'   => array( $groups['others'], __( 'What else is in wp-content, such as translations.', 'openplug-backup' ) ),
								),
							),
						),
					),
					array(
						'title'  => __( 'How many to keep', 'openplug-backup' ),
						'text'   => __( 'When a new backup is made, the oldest ones beyond this number are deleted.', 'openplug-backup' ),
						'fields' => array(
							'keep' => array(
								'type'  => 'number',
								'label' => __( 'Backups to keep', 'openplug-backup' ),
								'min'   => 1,
								'max'   => 100,
								'help'  => __( 'Those you mark with "Always keep" are not counted and stay until you delete them. Those made before a restore are counted apart: the last two stay. The last backup with everything stays too, if the newer ones hold less.', 'openplug-backup' ),
							),
						),
					),
					array(
						'title'  => __( 'Email', 'openplug-backup' ),
						'text'   => __( 'So you know how it went without opening this page.', 'openplug-backup' ),
						'fields' => array(
							'tell'  => array(
								'type'    => 'radio',
								'label'   => __( 'Write to me', 'openplug-backup' ),
								'options' => array(
									'failed' => __( 'Only when a backup fails', 'openplug-backup' ),
									'always' => __( 'After every backup', 'openplug-backup' ),
									'never'  => __( 'Never', 'openplug-backup' ),
								),
							),
							'email' => array(
								'local'       => true, // Not for another site.
								'type'        => 'email',
								'label'       => __( 'Address', 'openplug-backup' ),
								'placeholder' => Suite::address(),
								'when'        => array( 'tell' => array( 'failed', 'always' ) ),
								'help'        => __( 'Empty: the address that gets the messages of your plugins.', 'openplug-backup' ),
							),
						),
					),
					array(
						'id'     => 'advanced',
						'title'  => __( 'Advanced', 'openplug-backup' ),
						'text'   => __( 'Files to leave out, and the folder on the server. Most sites don\'t need to change them.', 'openplug-backup' ),
						'closed' => true,
						'fields' => array(
							'skip'   => array(
								'type'  => 'lines',
								'label' => __( 'Files to leave out', 'openplug-backup' ),
								'help'  => __( 'One path per line, from wp-content. An asterisk matches any text, as in <code>uploads/videos/*</code>.', 'openplug-backup' ),
							),
							'folder' => array(
								'local'       => true, // Not for another site.
								'type'        => 'text',
								'label'       => __( 'Folder of the backups', 'openplug-backup' ),
								'placeholder' => folder(),
								'help'        => __( 'Best outside the public folder of the site, if your hosting allows it. Backups already made stay in the old folder.', 'openplug-backup' ),
								'sanitize'    => function ( $value, $old ) {
									$value = untrailingslashit( wp_normalize_path( trim( sanitize_text_field( (string) $value ) ) ) );
									$wrong = '' === $value || $value === $old ? '' : folder_problem( $value );
									if ( ! $wrong && $value !== $old && job() ) {
										$wrong = __( 'A backup or a restore is running. Change the folder when it finishes.', 'openplug-backup' );
									}
									if ( $wrong ) {
										add_settings_error( 'openplug_backup', 'folder', $wrong );
										return $old;
									}
									return $value;
								},
							),
						),
					),
				),
			),
		),
	);
}

/**
 * What is asked of a storage.
 *
 * @return array
 */
function cloud_fields() {
	$s3     = array( 'where' => array( 's3' ) );
	$dav    = array( 'where' => array( 'webdav' ) );
	$secret = __( 'Kept encrypted, and used only with this address.', 'openplug-backup' );
	return array(
		'where'        => array(
			'local'   => true, // Not for another site.
			'type'    => 'cards',
			'label'   => __( 'Where to keep a copy', 'openplug-backup' ),
			'options' => array(
				'off'    => array( __( 'Only on this server', 'openplug-backup' ), __( 'You download one yourself now and then.', 'openplug-backup' ) ),
				's3'     => array( __( 'S3 storage', 'openplug-backup' ), __( 'Amazon S3, and the many services that work in the same way.', 'openplug-backup' ) ),
				'webdav' => array( __( 'WebDAV', 'openplug-backup' ), __( 'Nextcloud, a NAS, and many online disks.', 'openplug-backup' ) ),
			),
		),
		's3_address'   => array(
			'local'       => true,
			'type'        => 'text',
			'label'       => __( 'Address of the service', 'openplug-backup' ),
			'placeholder' => 'https://s3.eu-west-1.amazonaws.com', // phpcs:ignore PluginCheck.CodeAnalysis.Offloading.OffloadedContent -- An example written in a field.
			'help'        => __( 'Your service calls it "endpoint".', 'openplug-backup' ),
			'sanitize'    => __NAMESPACE__ . '\\clean_address',
			'when'        => $s3,
		),
		's3_bucket'    => array(
			'local'    => true,
			'type'     => 'text',
			'label'    => __( 'Name of the bucket', 'openplug-backup' ),
			'help'     => __( 'Better one only for backups, and private.', 'openplug-backup' ),
			'sanitize' => function ( $value, $old ) {
				$value = is_string( $value ) ? trim( $value ) : '';
				if ( '' !== $value && ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]{1,254}$/D', $value ) ) {
					add_settings_error( 'openplug_backup', 'bucket', __( 'This is not the name of a bucket: it has only letters, numbers, points and hyphens.', 'openplug-backup' ) );
					return (string) $old;
				}
				return $value;
			},
			'when'     => $s3,
		),
		's3_key'       => array(
			'local' => true,
			'type'  => 'text',
			'label' => __( 'Access key', 'openplug-backup' ),
			'when'  => $s3,
		),
		's3_secret'    => array(
			'type'     => 'password',
			'label'    => __( 'Secret key', 'openplug-backup' ),
			'help'     => $secret,
			'sanitize' => __NAMESPACE__ . '\\clean_secret',
			'when'     => $s3,
		),
		'dav_address'  => array(
			'local'       => true,
			'type'        => 'text',
			'label'       => __( 'WebDAV address', 'openplug-backup' ),
			'placeholder' => 'https://cloud.example.com/remote.php/dav/files/name',
			'help'        => __( 'It is in the settings of your storage. A folder for the backups is made inside.', 'openplug-backup' ),
			'sanitize'    => __NAMESPACE__ . '\\clean_address',
			'when'        => $dav,
		),
		'dav_user'     => array(
			'local' => true,
			'type'  => 'text',
			'label' => __( 'Username', 'openplug-backup' ),
			'when'  => $dav,
		),
		'dav_password' => array(
			'type'     => 'password',
			'label'    => __( 'Password', 'openplug-backup' ),
			'help'     => __( 'If your storage can make a password only for apps, use that one.', 'openplug-backup' ) . ' ' . $secret,
			'sanitize' => __NAMESPACE__ . '\\clean_secret',
			'when'     => $dav,
		),
	);
}
