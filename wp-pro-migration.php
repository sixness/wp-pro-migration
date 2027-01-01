<?php
/**
 * Plugin Name:       WP Pro Migration
 * Description:       Backup, migrate and restore a whole WordPress site (database + wp-content) as a standard .zip file. Scheduled backups to Google Drive and Dropbox, no upload size limit, automatic URL / path / table-prefix replacement (serialized-data safe).
 * Version:           1.2.0
 * Last Updated:      2027-01-01
 * Requires at least: 5.6
 * Requires PHP:      7.4
 * Author:            WP Pro Design
 * Plugin URI:        https://github.com/sixness/wp-pro-migration
 * Update URI:        https://github.com/sixness/wp-pro-migration
 * License:           GPL-2.0-or-later
 * Text Domain:       wp-pro-migration
 */

defined( 'ABSPATH' ) || exit;

define( 'WPPM_VERSION', '1.2.0' );
define( 'WPPM_UPDATED', '2027-01-01' );
define( 'WPPM_GITHUB_REPO', 'sixness/wp-pro-migration' );
define( 'WPPM_FILE', __FILE__ );
define( 'WPPM_DIR', plugin_dir_path( __FILE__ ) );
define( 'WPPM_URL', plugin_dir_url( __FILE__ ) );
define( 'WPPM_BASENAME', plugin_basename( __FILE__ ) );

/** Format id written into package.json; bump only on incompatible changes. */
define( 'WPPM_FORMAT', 1 );

/** Placeholder used for the table prefix inside database.sql. */
define( 'WPPM_PREFIX_PLACEHOLDER', '__WPPM_PREFIX__' );

/** Prefix of the staging tables the importer fills before swapping them in. */
define( 'WPPM_TEMP_PREFIX', 'wppmtmp_' );

require_once WPPM_DIR . 'includes/class-wppm-settings.php';
require_once WPPM_DIR . 'includes/class-wppm-storage.php';
require_once WPPM_DIR . 'includes/class-wppm-job.php';
require_once WPPM_DIR . 'includes/class-wppm-zip-writer.php';
require_once WPPM_DIR . 'includes/class-wppm-search-replace.php';
require_once WPPM_DIR . 'includes/class-wppm-db.php';
require_once WPPM_DIR . 'includes/class-wppm-exporter.php';
require_once WPPM_DIR . 'includes/class-wppm-importer.php';
require_once WPPM_DIR . 'includes/class-wppm-maintenance.php';
require_once WPPM_DIR . 'includes/providers/class-wppm-provider.php';
require_once WPPM_DIR . 'includes/providers/class-wppm-gdrive.php';
require_once WPPM_DIR . 'includes/providers/class-wppm-dropbox.php';
require_once WPPM_DIR . 'includes/class-wppm-cloud.php';
require_once WPPM_DIR . 'includes/class-wppm-scheduler.php';
require_once WPPM_DIR . 'includes/class-wppm-admin.php';
require_once WPPM_DIR . 'includes/class-wppm-updater.php';

add_action( 'plugins_loaded', array( 'WPPM_Admin', 'init' ) );
add_action( 'plugins_loaded', array( 'WPPM_Scheduler', 'init' ) );
WPPM_Updater::init();
add_action( 'plugins_loaded', array( 'WPPM_Maintenance', 'init' ) );

if ( defined( 'WP_CLI' ) && WP_CLI ) {
	require_once WPPM_DIR . 'includes/class-wppm-cli.php';
	WP_CLI::add_command( 'pro-migration', 'WPPM_CLI' );
}

register_activation_hook(
	__FILE__,
	function () {
		WPPM_Storage::ensure_dirs();
		WPPM_Scheduler::reschedule();
	}
);
register_deactivation_hook(
	__FILE__,
	function () {
		WPPM_Scheduler::deactivate();
		WPPM_Maintenance::deactivate( 'manual' ); // never leave the site closed after the plugin is switched off
	}
);
