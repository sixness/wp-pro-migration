<?php
/**
 * Updates from GitHub Releases.
 * Publish a release tagged vX.Y.Z with a wp-pro-migration.zip asset and every
 * site shows "Update now" on the Plugins page.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Updater {

	const CACHE = 'wppm_github_release';
	const SLUG  = 'wp-pro-migration';

	public static function init() {
		// WordPress 5.8+ asks this filter for plugins whose "Update URI" host is github.com.
		add_filter( 'update_plugins_github.com', array( __CLASS__, 'check' ), 10, 3 );
		add_filter( 'plugins_api', array( __CLASS__, 'details' ), 10, 3 );
		add_filter( 'upgrader_source_selection', array( __CLASS__, 'fix_folder' ), 10, 4 );
		add_action( 'upgrader_process_complete', array( __CLASS__, 'flush' ) );
		add_filter( 'plugin_row_meta', array( __CLASS__, 'row_meta' ), 20, 2 );
		add_action( 'admin_init', array( __CLASS__, 'manual_check' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
	}

	/** Latest release info, cached. Returns array( version, package, url, notes, published ) or null. */
	public static function latest( $force = false ) {
		if ( ! $force ) {
			$cached = get_site_transient( self::CACHE );
			if ( is_array( $cached ) ) {
				return empty( $cached['version'] ) ? null : $cached;
			}
		}
		$response = wp_remote_get(
			'https://api.github.com/repos/' . WPPM_GITHUB_REPO . '/releases/latest',
			array(
				'timeout' => 10,
				'headers' => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'WP-Pro-Migration/' . WPPM_VERSION . '; ' . home_url(),
				),
			)
		);
		$data = null;
		if ( ! is_wp_error( $response ) && 200 === (int) wp_remote_retrieve_response_code( $response ) ) {
			$json = json_decode( wp_remote_retrieve_body( $response ), true );
			if ( is_array( $json ) && ! empty( $json['tag_name'] ) && empty( $json['draft'] ) && empty( $json['prerelease'] ) ) {
				$package = '';
				foreach ( (array) ( $json['assets'] ?? array() ) as $asset ) {
					if ( isset( $asset['name'], $asset['browser_download_url'] ) && self::SLUG . '.zip' === $asset['name'] ) {
						$package = $asset['browser_download_url'];
						break;
					}
				}
				if ( $package ) {
					$data = array(
						'version'   => ltrim( (string) $json['tag_name'], 'vV' ),
						'package'   => $package,
						'url'       => (string) ( $json['html_url'] ?? 'https://github.com/' . WPPM_GITHUB_REPO ),
						'notes'     => (string) ( $json['body'] ?? '' ),
						'published' => (string) ( $json['published_at'] ?? '' ),
					);
				}
			}
		}
		// Cache 6 hours on success, 1 hour on failure (GitHub allows 60 anonymous requests/hour).
		set_site_transient( self::CACHE, $data ? $data : array( 'version' => '' ), $data ? 6 * HOUR_IN_SECONDS : HOUR_IN_SECONDS );
		return $data;
	}

	public static function check( $update, $plugin_data, $plugin_file ) {
		if ( WPPM_BASENAME !== $plugin_file ) {
			return $update;
		}
		$release = self::latest();
		if ( ! $release ) {
			return $update;
		}
		return array(
			'id'           => 'https://github.com/' . WPPM_GITHUB_REPO,
			'slug'         => self::SLUG,
			'version'      => $release['version'],
			'url'          => 'https://github.com/' . WPPM_GITHUB_REPO,
			'package'      => $release['package'],
			'requires'     => '5.6',
			'requires_php' => '7.4',
		);
	}

	/** "View details" popup on the Plugins / Updates screens. */
	public static function details( $result, $action, $args ) {
		if ( 'plugin_information' !== $action || empty( $args->slug ) || self::SLUG !== $args->slug ) {
			return $result;
		}
		$release = self::latest();
		$notes   = $release ? $release['notes'] : '';
		return (object) array(
			'name'          => 'WP Pro Migration',
			'slug'          => self::SLUG,
			'version'       => $release ? $release['version'] : WPPM_VERSION,
			'author'        => '<a href="https://github.com/' . esc_attr( WPPM_GITHUB_REPO ) . '">WP Pro Design</a>',
			'homepage'      => 'https://github.com/' . WPPM_GITHUB_REPO,
			'requires'      => '5.6',
			'requires_php'  => '7.4',
			'last_updated'  => $release ? $release['published'] : '',
			'download_link' => $release ? $release['package'] : '',
			'sections'      => array(
				'description' => '<p>Back up, migrate and restore a whole WordPress site as a standard .zip file. Scheduled backups to Google Drive and Dropbox, no upload size limit, automatic URL / path / table-prefix replacement.</p>',
				'changelog'   => $notes ? wpautop( esc_html( $notes ) ) : '<p>See <a href="https://github.com/' . esc_attr( WPPM_GITHUB_REPO ) . '/releases">GitHub Releases</a>.</p>',
			),
		);
	}

	/** Make sure the updated files land in the same folder, whatever the zip's top folder is called. */
	public static function fix_folder( $source, $remote_source, $upgrader, $hook_extra = array() ) {
		global $wp_filesystem;
		if ( empty( $hook_extra['plugin'] ) || WPPM_BASENAME !== $hook_extra['plugin'] || ! $wp_filesystem ) {
			return $source;
		}
		$wanted = trailingslashit( $remote_source ) . self::SLUG . '/';
		if ( untrailingslashit( $source ) === untrailingslashit( $wanted ) ) {
			return $source;
		}
		return $wp_filesystem->move( $source, $wanted, true ) ? $wanted : $source;
	}

	public static function flush() {
		delete_site_transient( self::CACHE );
	}

	/** "Check for updates" link under the plugin name. */
	public static function row_meta( $meta, $file ) {
		if ( WPPM_BASENAME === $file && current_user_can( 'update_plugins' ) ) {
			$url    = wp_nonce_url( admin_url( 'plugins.php?wppm_check_update=1' ), 'wppm_check_update' );
			$meta[] = '<a href="' . esc_url( $url ) . '">Check for updates</a>';
		}
		return $meta;
	}

	public static function manual_check() {
		if ( empty( $_GET['wppm_check_update'] ) || ! current_user_can( 'update_plugins' ) ) { // phpcs:ignore
			return;
		}
		check_admin_referer( 'wppm_check_update' );
		delete_site_transient( self::CACHE );
		delete_site_transient( 'update_plugins' );
		wp_update_plugins();
		wp_safe_redirect( admin_url( 'plugins.php?wppm_checked=1' ) );
		exit;
	}

	public static function notice() {
		if ( empty( $_GET['wppm_checked'] ) ) { // phpcs:ignore
			return;
		}
		$release = self::latest();
		if ( $release && version_compare( $release['version'], WPPM_VERSION, '>' ) ) {
			$msg = 'WP Pro Migration ' . esc_html( $release['version'] ) . ' is available — use "Update now" below.';
		} else {
			$msg = 'WP Pro Migration is up to date (' . esc_html( WPPM_VERSION ) . ').';
		}
		echo '<div class="notice notice-info is-dismissible"><p>' . $msg . '</p></div>'; // phpcs:ignore
	}
}
