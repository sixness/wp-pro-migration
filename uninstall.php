<?php
/**
 * Removes the plugin's settings and scheduled events.
 * Backup files in wp-content/wppm-backups are kept on purpose — delete that folder by hand if you no longer need them.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

foreach ( array( 'wppm_cloud', 'wppm_schedule', 'wppm_last_run', 'wppm_bg_key', 'wppm_bg_job', 'wppm_maint' ) as $wppm_option ) {
	delete_option( $wppm_option );
}
delete_site_transient( 'wppm_github_release' );
delete_transient( 'wppm_token_gdrive' );
delete_transient( 'wppm_token_dropbox' );
wp_clear_scheduled_hook( 'wppm_scheduled_backup' );
wp_clear_scheduled_hook( 'wppm_bg_watchdog' );
