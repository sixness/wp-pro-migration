<?php
/**
 * Admin page, AJAX endpoints and the protected download handler.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Admin {

	const CAP  = 'manage_options';
	const SLUG = 'wp-pro-migration';

	public static function init() {
		if ( ! is_admin() ) {
			return;
		}
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'assets' ) );
		add_action( 'admin_post_wppm_download', array( __CLASS__, 'download' ) );
		add_action( 'admin_post_wppm_save_schedule', array( __CLASS__, 'save_schedule' ) );
		add_action( 'admin_post_wppm_save_maintenance', array( __CLASS__, 'save_maintenance' ) );
		add_action( 'admin_post_wppm_cloud_connect', array( __CLASS__, 'cloud_connect' ) );
		add_action( 'admin_post_wppm_cloud_disconnect', array( __CLASS__, 'cloud_disconnect' ) );
		add_action( 'admin_post', array( __CLASS__, 'oauth_callback' ) ); // OAuth redirect URI = admin-post.php
		add_filter( 'plugin_action_links_' . WPPM_BASENAME, array( __CLASS__, 'action_links' ) );

		$ajax = array( 'export_start', 'import_start', 'upload_chunk', 'step', 'cancel', 'delete_backup', 'backups', 'run_now', 'bg_status', 'cloud_list', 'cloud_delete', 'upload_start', 'fetch_start' );
		foreach ( $ajax as $a ) {
			add_action( 'wp_ajax_wppm_' . $a, array( __CLASS__, 'ajax_' . $a ) );
		}
	}

	public static function menu() {
		add_menu_page(
			__( 'WP Pro Migration', 'wp-pro-migration' ),
			__( 'Pro Migration', 'wp-pro-migration' ),
			self::CAP,
			self::SLUG,
			array( __CLASS__, 'render' ),
			'dashicons-migrate',
			76
		);
	}

	public static function action_links( $links ) {
		array_unshift( $links, '<a href="' . esc_url( admin_url( 'admin.php?page=' . self::SLUG ) ) . '">' . esc_html__( 'Backups', 'wp-pro-migration' ) . '</a>' );
		return $links;
	}

	public static function assets( $hook ) {
		if ( 'toplevel_page_' . self::SLUG !== $hook ) {
			return;
		}
		wp_enqueue_style( 'wppm-admin', WPPM_URL . 'assets/admin.css', array(), WPPM_VERSION );
		wp_enqueue_media();
		wp_enqueue_script( 'wppm-admin', WPPM_URL . 'assets/admin.js', array(), WPPM_VERSION, true );
		wp_localize_script(
			'wppm-admin',
			'WPPM',
			array(
				'ajax'      => admin_url( 'admin-ajax.php' ),
				'nonce'     => wp_create_nonce( 'wppm' ),
				'chunk'     => self::chunk_size(),
				'home'      => home_url(),
				'bgRunning' => (bool) WPPM_Scheduler::running_job(),
				'i18n'      => array(
					'confirmImport'  => __( "Importing will REPLACE this site's database and overwrite files in wp-content with the backup.\n\nYou will be logged out and must log in with a username and password from the backup.\n\nContinue?", 'wp-pro-migration' ),
					'confirmDelete'  => __( 'Delete this backup file permanently?', 'wp-pro-migration' ),
					'confirmCancel'  => __( 'Cancel this job?', 'wp-pro-migration' ),
					'notZip'         => __( 'Please choose a .zip file created by WP Pro Migration.', 'wp-pro-migration' ),
					'download'       => __( 'Download .zip', 'wp-pro-migration' ),
					'close'          => __( 'Close', 'wp-pro-migration' ),
					'retry'          => __( 'Retry', 'wp-pro-migration' ),
					'cancel'         => __( 'Cancel', 'wp-pro-migration' ),
					'login'          => __( 'Log in', 'wp-pro-migration' ),
					'error'          => __( 'Something went wrong:', 'wp-pro-migration' ),
					'network'        => __( 'Network or server error (HTTP %s). You can retry.', 'wp-pro-migration' ),
					'importDone'     => __( 'Import complete. Log in again with an account from the imported site, then open Settings → Permalinks and click Save to refresh links.', 'wp-pro-migration' ),
					'importDoneFiles'=> __( 'Files restored.', 'wp-pro-migration' ),
					'exportDone'     => __( 'Your backup is ready:', 'wp-pro-migration' ),
					'uploadedTo'     => __( 'Uploaded to:', 'wp-pro-migration' ),
					'uploadFailed'   => __( 'Upload problems:', 'wp-pro-migration' ),
					'fetchDone'      => __( 'Copied to this server:', 'wp-pro-migration' ),
					'confirmCloudDelete' => __( 'Delete this backup from cloud storage permanently?', 'wp-pro-migration' ),
					'loading'        => __( 'Loading…', 'wp-pro-migration' ),
					'noCloudFiles'   => __( 'No backups in this cloud storage yet.', 'wp-pro-migration' ),
					'copyToServer'   => __( 'Copy to server', 'wp-pro-migration' ),
					'delete'         => __( 'Delete', 'wp-pro-migration' ),
					'running'        => __( 'Background backup running', 'wp-pro-migration' ),
					'copied'         => __( 'Copied!', 'wp-pro-migration' ),
				),
			)
		);
	}

	/** Upload chunk size that fits under this server's upload_max_filesize / post_max_size. */
	/**
	 * Upload chunk size that fits this server. Reads PHP's own limits rather than
	 * wp_max_upload_size(), which plugins and hosts can filter upwards.
	 */
	public static function chunk_size() {
		$limits = array_filter(
			array(
				wp_convert_hr_to_bytes( (string) ini_get( 'upload_max_filesize' ) ),
				wp_convert_hr_to_bytes( (string) ini_get( 'post_max_size' ) ),
			)
		);
		$max  = $limits ? min( $limits ) : 2 * MB_IN_BYTES;
		$size = (int) floor( $max * 0.75 ) - 64 * KB_IN_BYTES; // room for the other form fields.
		return (int) apply_filters( 'wppm_upload_chunk_size', max( 256 * KB_IN_BYTES, min( 8 * MB_IN_BYTES, $size ) ) );
	}

	public static function download_url( $name ) {
		return add_query_arg(
			array(
				'action'   => 'wppm_download',
				'file'     => rawurlencode( $name ),
				'_wpnonce' => wp_create_nonce( 'wppm_download' ),
			),
			admin_url( 'admin-post.php' )
		);
	}

	/* ------------------------------------------------------------------ */
	/* Page                                                                */
	/* ------------------------------------------------------------------ */

	public static function render() {
		if ( ! current_user_can( self::CAP ) ) {
			return;
		}
		$ok_dirs = WPPM_Storage::ensure_dirs();
		WPPM_Storage::cleanup_old_jobs();
		$free = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false; // phpcs:ignore
		?>
		<div class="wrap wppm">
			<h1 class="wppm-title"><span class="dashicons dashicons-migrate"></span> <?php esc_html_e( 'WP Pro Migration', 'wp-pro-migration' ); ?></h1>

			<?php if ( is_multisite() ) : ?>
				<div class="notice notice-error"><p><?php esc_html_e( 'Multisite is not supported yet.', 'wp-pro-migration' ); ?></p></div>
			<?php endif; ?>
			<?php if ( ! $ok_dirs ) : ?>
				<div class="notice notice-error"><p><?php echo esc_html( sprintf( __( 'Cannot write to %s. Please make wp-content writable.', 'wp-pro-migration' ), WPPM_Storage::backups_dir() ) ); ?></p></div>
			<?php endif; ?>
			<?php self::notices(); ?>
			<?php if ( ! class_exists( 'ZipArchive' ) ) : ?>
				<div class="notice notice-warning"><p><?php esc_html_e( 'The PHP zip extension is missing: you can create backups, but importing needs it.', 'wp-pro-migration' ); ?></p></div>
			<?php endif; ?>

			<nav class="wppm-tabs">
				<a href="#export" class="wppm-tab is-active" data-tab="export"><span class="dashicons dashicons-upload"></span> <?php esc_html_e( 'Export / Backup', 'wp-pro-migration' ); ?></a>
				<a href="#import" class="wppm-tab" data-tab="import"><span class="dashicons dashicons-download"></span> <?php esc_html_e( 'Import / Migrate', 'wp-pro-migration' ); ?></a>
				<a href="#backups" class="wppm-tab" data-tab="backups"><span class="dashicons dashicons-archive"></span> <?php esc_html_e( 'Backups', 'wp-pro-migration' ); ?></a>
				<a href="#schedule" class="wppm-tab" data-tab="schedule"><span class="dashicons dashicons-clock"></span> <?php esc_html_e( 'Schedule & Cloud', 'wp-pro-migration' ); ?></a>
				<a href="#maintenance" class="wppm-tab" data-tab="maintenance"><span class="dashicons dashicons-hammer"></span> <?php esc_html_e( 'Maintenance page', 'wp-pro-migration' ); ?></a>
			</nav>

			<section class="wppm-panel is-active" data-panel="export">
				<div class="wppm-card">
					<h2><?php esc_html_e( 'Create a backup of this site', 'wp-pro-migration' ); ?></h2>
					<p class="description"><?php esc_html_e( 'Database and wp-content (themes, plugins, uploads) are packed into one standard .zip. Download it, or import it on another site to migrate.', 'wp-pro-migration' ); ?></p>
					<form id="wppm-export-form">
						<details class="wppm-adv">
							<summary><?php esc_html_e( 'Advanced options', 'wp-pro-migration' ); ?></summary>
							<div class="wppm-grid">
								<label><input type="checkbox" name="no_media" value="1"> <?php esc_html_e( 'Do not export media library (uploads)', 'wp-pro-migration' ); ?></label>
								<label><input type="checkbox" name="no_themes" value="1"> <?php esc_html_e( 'Do not export themes', 'wp-pro-migration' ); ?></label>
								<label><input type="checkbox" name="no_plugins" value="1"> <?php esc_html_e( 'Do not export plugins', 'wp-pro-migration' ); ?></label>
								<label><input type="checkbox" name="no_database" value="1"> <?php esc_html_e( 'Do not export database (files only)', 'wp-pro-migration' ); ?></label>
								<label><input type="checkbox" name="no_revisions" value="1"> <?php esc_html_e( 'Do not export post revisions', 'wp-pro-migration' ); ?></label>
								<label><input type="checkbox" name="no_spam" value="1"> <?php esc_html_e( 'Do not export spam / trashed comments', 'wp-pro-migration' ); ?></label>
								<label><input type="checkbox" name="no_transients" value="1" checked> <?php esc_html_e( 'Do not export transients (temporary cache)', 'wp-pro-migration' ); ?></label>
							</div>
							<label class="wppm-block"><?php esc_html_e( 'Also exclude these folders/files (one per line, relative to wp-content):', 'wp-pro-migration' ); ?>
								<textarea name="exclude" rows="3" placeholder="uploads/big-videos&#10;plugins/some-plugin/logs"></textarea>
							</label>
						</details>
						<?php $connected = WPPM_Cloud::connected(); ?>
						<?php if ( $connected ) : ?>
							<p class="wppm-dests"><strong><?php esc_html_e( 'Also upload to:', 'wp-pro-migration' ); ?></strong>
								<?php foreach ( $connected as $pid ) : ?>
									<label><input type="checkbox" name="dests[]" value="<?php echo esc_attr( $pid ); ?>"> <?php echo esc_html( WPPM_Cloud::get( $pid )->label() ); ?></label>
								<?php endforeach; ?>
							</p>
						<?php endif; ?>
						<p><button type="submit" class="button button-primary button-hero"><?php esc_html_e( 'Create backup (.zip)', 'wp-pro-migration' ); ?></button></p>
					</form>
				</div>
			</section>

			<section class="wppm-panel" data-panel="import">
				<div class="wppm-card">
					<h2><?php esc_html_e( 'Import a backup into this site', 'wp-pro-migration' ); ?></h2>
					<div class="wppm-warn"><?php esc_html_e( 'This replaces the database of this site and overwrites matching files in wp-content. URLs, file paths and the table prefix are converted to this site automatically. Make a backup of this site first if you may need it.', 'wp-pro-migration' ); ?></div>
					<label class="wppm-drop" id="wppm-drop">
						<input type="file" id="wppm-file" accept=".zip,application/zip">
						<span class="dashicons dashicons-cloud-upload"></span>
						<strong><?php esc_html_e( 'Drop a .zip here or click to choose', 'wp-pro-migration' ); ?></strong>
						<small><?php echo esc_html( sprintf( __( 'No size limit — the file is uploaded in %s pieces.', 'wp-pro-migration' ), size_format( self::chunk_size() ) ) ); ?></small>
						<em id="wppm-file-name"></em>
					</label>
					<details class="wppm-adv">
						<summary><?php esc_html_e( 'Extra find & replace (optional)', 'wp-pro-migration' ); ?></summary>
						<label class="wppm-block"><?php esc_html_e( 'One per line as old|new. The site URL and paths are already replaced automatically.', 'wp-pro-migration' ); ?>
							<textarea id="wppm-replace" rows="3" placeholder="info@old-domain.com|info@new-domain.com"></textarea>
						</label>
					</details>
					<p><button type="button" class="button button-primary button-hero" id="wppm-import-btn" disabled><?php esc_html_e( 'Import', 'wp-pro-migration' ); ?></button></p>
				</div>
			</section>

			<section class="wppm-panel" data-panel="backups">
				<div class="wppm-card">
					<h2><?php esc_html_e( 'Backups on this server', 'wp-pro-migration' ); ?></h2>
					<div id="wppm-backups"><?php self::backups_table(); ?></div>
				</div>
			</section>

			<section class="wppm-panel" data-panel="schedule">
				<?php self::render_schedule(); ?>
			</section>

			<section class="wppm-panel" data-panel="maintenance">
				<?php self::render_maintenance(); ?>
			</section>

			<div class="wppm-modal" id="wppm-modal" hidden>
				<div class="wppm-modal-box">
					<h2 id="wppm-modal-title"></h2>
					<div class="wppm-bar"><span id="wppm-bar-fill"></span></div>
					<p class="wppm-msg" id="wppm-msg"></p>
					<div id="wppm-result"></div>
					<p class="wppm-actions" id="wppm-actions"></p>
				</div>
			</div>

			<p class="wppm-info">
				<?php
				echo esc_html(
					sprintf(
						/* translators: 1: upload limit, 2: memory, 3: free disk */
						__( 'Version %5$s · Last updated %6$s · Server: upload limit %1$s · memory %2$s · free disk %3$s · PHP %4$s', 'wp-pro-migration' ),
						size_format( wp_max_upload_size() ),
						ini_get( 'memory_limit' ),
						$free ? size_format( $free, 1 ) : '?',
						PHP_VERSION,
						WPPM_VERSION,
						wp_date( 'j M Y', strtotime( WPPM_UPDATED . ' 12:00:00' ) )
					)
				);
				?>
			</p>
		</div>
		<?php
	}

	public static function backups_table() {
		$items = WPPM_Storage::list_backups();
		if ( ! $items ) {
			echo '<p class="wppm-empty">' . esc_html__( 'No backups yet. Create one in the Export tab.', 'wp-pro-migration' ) . '</p>';
			return;
		}
		$connected = WPPM_Cloud::connected();
		echo '<table class="widefat striped wppm-table"><thead><tr><th>' . esc_html__( 'File', 'wp-pro-migration' ) . '</th><th>' . esc_html__( 'Site', 'wp-pro-migration' ) . '</th><th>' . esc_html__( 'Date', 'wp-pro-migration' ) . '</th><th>' . esc_html__( 'Size', 'wp-pro-migration' ) . '</th><th></th></tr></thead><tbody>';
		foreach ( $items as $b ) {
			$up = '';
			foreach ( $connected as $pid ) {
				$up .= sprintf(
					' <button type="button" class="button wppm-upload" data-name="%1$s" data-dest="%2$s" title="%3$s"><span class="dashicons dashicons-cloud-upload"></span> %4$s</button>',
					esc_attr( $b['name'] ),
					esc_attr( $pid ),
					esc_attr( sprintf( __( 'Upload to %s', 'wp-pro-migration' ), WPPM_Cloud::get( $pid )->label() ) ),
					esc_html( 'gdrive' === $pid ? 'Drive' : WPPM_Cloud::get( $pid )->label() )
				);
			}
			printf(
				'<tr><td><code>%1$s</code></td><td>%2$s</td><td>%3$s</td><td>%4$s</td><td class="wppm-row-actions"><a class="button button-primary" href="%5$s"><span class="dashicons dashicons-download"></span> %6$s</a> <button type="button" class="button wppm-restore" data-name="%1$s">%7$s</button>%9$s <button type="button" class="button-link-delete button-link wppm-delete" data-name="%1$s">%8$s</button></td></tr>',
				esc_html( $b['name'] ),
				esc_html( $b['site'] ),
				esc_html( wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $b['time'] ) ),
				esc_html( size_format( $b['size'], 1 ) ),
				esc_url( self::download_url( $b['name'] ) ),
				esc_html__( 'Download .zip', 'wp-pro-migration' ),
				esc_html__( 'Restore', 'wp-pro-migration' ),
				esc_html__( 'Delete', 'wp-pro-migration' ),
				$up // phpcs:ignore -- escaped above.
			);
		}
		echo '</tbody></table>';
	}

	/* ------------------------------------------------------------------ */
	/* AJAX                                                                */
	/* ------------------------------------------------------------------ */

	private static function guard() {
		if ( ! check_ajax_referer( 'wppm', 'nonce', false ) || ! current_user_can( self::CAP ) ) {
			wp_send_json_error( array( 'message' => __( 'Your session has expired. Reload the page.', 'wp-pro-migration' ) ), 403 );
		}
		WPPM_Job::raise_limits();
		self::report_fatal_errors();
	}

	/**
	 * If PHP dies during one of our requests (time limit, memory, a broken file), answer with
	 * the real error as JSON instead of WordPress's generic "critical error" page.
	 */
	private static function report_fatal_errors() {
		add_filter( 'wp_should_handle_php_error', '__return_false' );
		register_shutdown_function(
			function () {
				$e = error_get_last();
				if ( ! $e || ! in_array( $e['type'], array( E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR, E_USER_ERROR ), true ) ) {
					return;
				}
				while ( ob_get_level() ) {
					ob_end_clean();
				}
				$msg = $e['message'];
				if ( false !== stripos( $msg, 'Maximum execution time' ) ) {
					$msg .= ' — ' . __( 'The server stopped the request. Click Retry: the job continues where it stopped.', 'wp-pro-migration' );
				} elseif ( false !== stripos( $msg, 'Allowed memory size' ) ) {
					$msg .= ' — ' . __( 'PHP ran out of memory. Raise memory_limit (e.g. 512M) and click Retry.', 'wp-pro-migration' );
				}
				if ( ! headers_sent() ) {
					status_header( 500 );
					header( 'Content-Type: application/json; charset=utf-8' );
				}
				echo wp_json_encode(
					array(
						'success' => false,
						'data'    => array( 'message' => 'PHP: ' . $msg . ' (' . str_replace( ABSPATH, '', $e['file'] ) . ':' . $e['line'] . ')' ),
					)
				);
			}
		);
	}

	private static function job_or_die() {
		$job = WPPM_Job::load( isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : '' ); // phpcs:ignore
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		return $job;
	}

	private static function respond( $job ) {
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( $job->public_state() );
	}

	public static function ajax_export_start() {
		self::guard();
		$opt = array();
		foreach ( array( 'no_media', 'no_themes', 'no_plugins', 'no_database', 'no_revisions', 'no_spam', 'no_transients' ) as $k ) {
			$opt[ $k ] = ! empty( $_POST[ $k ] ); // phpcs:ignore
		}
		$opt['dests'] = isset( $_POST['dests'] ) ? array_map( 'sanitize_key', explode( ',', sanitize_text_field( wp_unslash( $_POST['dests'] ) ) ) ) : array(); // phpcs:ignore
		$opt['exclude'] = isset( $_POST['exclude'] ) ? sanitize_textarea_field( wp_unslash( $_POST['exclude'] ) ) : ''; // phpcs:ignore
		try {
			self::respond( WPPM_Exporter::start( $opt ) );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	public static function ajax_import_start() {
		self::guard();
		$source = isset( $_POST['source'] ) && 'backup' === $_POST['source'] ? 'backup' : 'upload'; // phpcs:ignore
		$args   = array(
			'name'    => isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '', // phpcs:ignore
			'size'    => isset( $_POST['size'] ) ? (float) $_POST['size'] : 0, // phpcs:ignore
			'replace' => isset( $_POST['replace'] ) ? wp_unslash( $_POST['replace'] ) : '', // phpcs:ignore -- free text, only used as search/replace strings.
		);
		self::respond( WPPM_Importer::start( $source, $args ) );
	}

	public static function ajax_upload_chunk() {
		self::guard();
		$job = self::job_or_die();
		if ( empty( $_FILES['chunk']['tmp_name'] ) || ! is_uploaded_file( $_FILES['chunk']['tmp_name'] ) ) { // phpcs:ignore
			$err = isset( $_FILES['chunk']['error'] ) ? (int) $_FILES['chunk']['error'] : -1; // phpcs:ignore
			wp_send_json_error(
				array(
					'code'    => 'chunk_rejected',
					/* translators: 1: PHP upload error code, 2: upload_max_filesize, 3: post_max_size */
					'message' => sprintf( __( 'The server rejected the upload chunk (PHP upload error %1$d; upload_max_filesize %2$s, post_max_size %3$s).', 'wp-pro-migration' ), $err, ini_get( 'upload_max_filesize' ), ini_get( 'post_max_size' ) ),
				)
			);
		}
		try {
			$r = WPPM_Importer::receive_chunk( $job, isset( $_POST['offset'] ) ? (float) $_POST['offset'] : -1, $_FILES['chunk']['tmp_name'] ); // phpcs:ignore
			wp_send_json_success( array_merge( $job->public_state(), $r ) );
		} catch ( Throwable $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
	}

	public static function ajax_step() {
		self::guard();
		$job = self::job_or_die();
		try {
			WPPM_Job::dispatch( $job );
			wp_send_json_success( $job->public_state() );
		} catch ( Throwable $e ) {
			$job->log( 'ERROR: ' . $e->getMessage() );
			wp_send_json_error( array( 'message' => $e->getMessage(), 'job' => $job->id ) );
		}
	}

	public static function ajax_cancel() {
		self::guard();
		$job = self::job_or_die();
		if ( get_option( WPPM_Settings::BG_JOB ) === $job->id ) {
			delete_option( WPPM_Settings::BG_JOB );
			wp_clear_scheduled_hook( WPPM_Scheduler::WATCHDOG );
		}
		WPPM_Importer::cancel( $job );
		wp_send_json_success();
	}

	public static function ajax_delete_backup() {
		self::guard();
		$path = WPPM_Storage::backup_path( isset( $_POST['name'] ) ? sanitize_file_name( wp_unslash( $_POST['name'] ) ) : '' ); // phpcs:ignore
		if ( ! $path || ! @unlink( $path ) ) { // phpcs:ignore
			wp_send_json_error( array( 'message' => __( 'Could not delete the file.', 'wp-pro-migration' ) ) );
		}
		ob_start();
		self::backups_table();
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	public static function ajax_backups() {
		self::guard();
		ob_start();
		self::backups_table();
		wp_send_json_success( array( 'html' => ob_get_clean() ) );
	}

	/* ------------------------------------------------------------------ */
	/* Download (streams the file; the folder itself is not web-accessible) */
	/* ------------------------------------------------------------------ */

	public static function download() {
		if ( ! current_user_can( self::CAP ) || ! wp_verify_nonce( isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '', 'wppm_download' ) ) { // phpcs:ignore
			wp_die( esc_html__( 'This download link has expired. Go back and click Download again.', 'wp-pro-migration' ), 403 );
		}
		$name = isset( $_GET['file'] ) ? sanitize_file_name( rawurldecode( wp_unslash( $_GET['file'] ) ) ) : ''; // phpcs:ignore
		$path = WPPM_Storage::backup_path( $name );
		if ( ! $path ) {
			wp_die( esc_html__( 'Backup file not found.', 'wp-pro-migration' ), 404 );
		}
		WPPM_Job::raise_limits();
		while ( ob_get_level() ) {
			ob_end_clean();
		}
		$size  = (float) WPPM_Storage::filesize( $path );
		$start = 0;
		$end   = $size - 1;
		$range = isset( $_SERVER['HTTP_RANGE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['HTTP_RANGE'] ) ) : '';
		if ( $range && preg_match( '/bytes=(\d*)-(\d*)/', $range, $m ) ) {
			$start = '' === $m[1] ? max( 0, $size - (float) $m[2] ) : (float) $m[1];
			$end   = ( '' === $m[1] || '' === $m[2] ) ? $size - 1 : min( (float) $m[2], $size - 1 );
			if ( $start > $end ) {
				status_header( 416 );
				header( 'Content-Range: bytes */' . $size );
				exit;
			}
			status_header( 206 );
			header( 'Content-Range: bytes ' . $start . '-' . $end . '/' . $size );
		}
		nocache_headers();
		header( 'Content-Type: application/zip' );
		header( 'Content-Disposition: attachment; filename="' . $name . '"' );
		header( 'Content-Length: ' . ( $end - $start + 1 ) );
		header( 'Accept-Ranges: bytes' );
		header( 'X-Content-Type-Options: nosniff' );

		$fp = fopen( $path, 'rb' ); // phpcs:ignore
		fseek( $fp, (int) $start );
		$left = $end - $start + 1;
		while ( $left > 0 && ! feof( $fp ) && ! connection_aborted() ) {
			$buf = fread( $fp, (int) min( 1048576, $left ) );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			echo $buf; // phpcs:ignore -- binary file stream.
			$left -= strlen( $buf );
			flush();
		}
		fclose( $fp );
		exit;
	}

	/* ------------------------------------------------------------------ */
	/* Schedule & Cloud                                                    */
	/* ------------------------------------------------------------------ */

	private static function page_url( $tab = 'schedule' ) {
		return admin_url( 'admin.php?page=' . self::SLUG ) . '#' . $tab;
	}

	private static function notice( $type, $msg ) {
		set_transient( 'wppm_notice_' . get_current_user_id(), array( $type, $msg ), 120 );
	}

	private static function notices() {
		$n = get_transient( 'wppm_notice_' . get_current_user_id() );
		if ( $n ) {
			delete_transient( 'wppm_notice_' . get_current_user_id() );
			printf( '<div class="notice notice-%1$s is-dismissible"><p>%2$s</p></div>', esc_attr( $n[0] ), esc_html( $n[1] ) );
		}
	}

	private static function render_schedule() {
		$s         = WPPM_Settings::schedule();
		$connected = WPPM_Cloud::connected();
		$st        = WPPM_Scheduler::status();
		$last      = $st['last'];
		$fmt       = get_option( 'date_format' ) . ' ' . get_option( 'time_format' );
		$days      = array( __( 'Sunday' ), __( 'Monday' ), __( 'Tuesday' ), __( 'Wednesday' ), __( 'Thursday' ), __( 'Friday' ), __( 'Saturday' ) ); // phpcs:ignore -- core strings.
		?>
		<div class="wppm-card">
			<h2><?php esc_html_e( 'Automatic backups', 'wp-pro-migration' ); ?></h2>
			<div class="wppm-status">
				<div>
					<span class="wppm-label"><?php esc_html_e( 'Next backup', 'wp-pro-migration' ); ?></span>
					<strong><?php echo $st['next'] ? esc_html( wp_date( $fmt, $st['next'] ) ) : esc_html__( 'Not scheduled', 'wp-pro-migration' ); ?></strong>
				</div>
				<div>
					<span class="wppm-label"><?php esc_html_e( 'Last backup', 'wp-pro-migration' ); ?></span>
					<?php if ( $last ) : ?>
						<strong class="wppm-st-<?php echo esc_attr( $last['status'] ); ?>"><?php echo esc_html( wp_date( $fmt, $last['time'] ) . ' — ' . ( 'ok' === $last['status'] ? __( 'Success', 'wp-pro-migration' ) : ( 'warning' === $last['status'] ? __( 'Finished with warnings', 'wp-pro-migration' ) : __( 'Failed', 'wp-pro-migration' ) ) ) ); ?></strong>
						<?php if ( 'ok' !== $last['status'] ) : ?><small class="wppm-last-msg"><?php echo esc_html( $last['message'] ); ?></small><?php endif; ?>
					<?php else : ?>
						<strong><?php esc_html_e( 'Never', 'wp-pro-migration' ); ?></strong>
					<?php endif; ?>
				</div>
				<div class="wppm-status-run">
					<button type="button" class="button button-primary" id="wppm-run-now"><?php esc_html_e( 'Run backup now', 'wp-pro-migration' ); ?></button>
				</div>
			</div>
			<div id="wppm-bg" class="wppm-bg" hidden>
				<div class="wppm-bar"><span id="wppm-bg-fill"></span></div>
				<p><span id="wppm-bg-msg"></span> <button type="button" class="button-link" id="wppm-bg-cancel"><?php esc_html_e( 'Cancel', 'wp-pro-migration' ); ?></button></p>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wppm-schedule-form">
				<input type="hidden" name="action" value="wppm_save_schedule">
				<?php wp_nonce_field( 'wppm_save_schedule' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Schedule', 'wp-pro-migration' ); ?></th>
						<td>
							<label class="wppm-switch"><input type="checkbox" name="enabled" value="1" <?php checked( $s['enabled'] ); ?>> <?php esc_html_e( 'Make backups automatically', 'wp-pro-migration' ); ?></label>
							<p class="wppm-inline">
								<select name="frequency" id="wppm-frequency">
									<option value="twicedaily" <?php selected( $s['frequency'], 'twicedaily' ); ?>><?php esc_html_e( 'Twice a day', 'wp-pro-migration' ); ?></option>
									<option value="daily" <?php selected( $s['frequency'], 'daily' ); ?>><?php esc_html_e( 'Every day', 'wp-pro-migration' ); ?></option>
									<option value="weekly" <?php selected( $s['frequency'], 'weekly' ); ?>><?php esc_html_e( 'Every week', 'wp-pro-migration' ); ?></option>
									<option value="monthly" <?php selected( $s['frequency'], 'monthly' ); ?>><?php esc_html_e( 'Every month', 'wp-pro-migration' ); ?></option>
								</select>
								<span class="wppm-when-weekly"><?php esc_html_e( 'on', 'wp-pro-migration' ); ?>
									<select name="weekday">
										<?php foreach ( $days as $i => $d ) : ?>
											<option value="<?php echo (int) $i; ?>" <?php selected( (int) $s['weekday'], $i ); ?>><?php echo esc_html( $d ); ?></option>
										<?php endforeach; ?>
									</select>
								</span>
								<span class="wppm-when-monthly"><?php esc_html_e( 'on day', 'wp-pro-migration' ); ?>
									<input type="number" name="monthday" min="1" max="28" value="<?php echo (int) $s['monthday']; ?>" class="small-text">
								</span>
								<?php esc_html_e( 'at', 'wp-pro-migration' ); ?>
								<input type="time" name="time" value="<?php echo esc_attr( $s['time'] ); ?>">
							</p>
							<p class="description"><?php echo esc_html( sprintf( __( 'Time zone: %s (Settings → General). Pick a quiet time of night.', 'wp-pro-migration' ), wp_timezone_string() ) ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Send to', 'wp-pro-migration' ); ?></th>
						<td>
							<?php foreach ( WPPM_Cloud::providers() as $pid => $p ) : ?>
								<label class="wppm-dest-opt <?php echo $p->is_connected() ? '' : 'is-off'; ?>"><input type="checkbox" name="dests[]" value="<?php echo esc_attr( $pid ); ?>" <?php checked( in_array( $pid, (array) $s['dests'], true ) && $p->is_connected() ); ?> <?php disabled( ! $p->is_connected() ); ?>> <?php echo esc_html( $p->label() ); ?><?php echo $p->is_connected() ? '' : ' <em>(' . esc_html__( 'not connected', 'wp-pro-migration' ) . ')</em>'; ?></label>
							<?php endforeach; ?>
							<p class="description"><?php esc_html_e( 'A copy is always kept on this server too (see the Backups tab), unless you choose below to delete it after upload.', 'wp-pro-migration' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Keep', 'wp-pro-migration' ); ?></th>
						<td>
							<p class="wppm-inline"><input type="number" name="keep_local" min="0" max="999" value="<?php echo (int) $s['keep_local']; ?>" class="small-text"> <?php esc_html_e( 'newest automatic backups on this server', 'wp-pro-migration' ); ?></p>
							<p class="wppm-inline"><input type="number" name="keep_remote" min="0" max="999" value="<?php echo (int) $s['keep_remote']; ?>" class="small-text"> <?php esc_html_e( 'newest automatic backups in each cloud storage', 'wp-pro-migration' ); ?></p>
							<label><input type="checkbox" name="delete_local" value="1" <?php checked( $s['delete_local'] ); ?>> <?php esc_html_e( 'Delete the copy on this server after a successful upload (saves disk space)', 'wp-pro-migration' ); ?></label>
							<p class="description"><?php esc_html_e( '0 = keep all. Older automatic backups are deleted after each run; backups you made by hand are never deleted.', 'wp-pro-migration' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Contents', 'wp-pro-migration' ); ?></th>
						<td class="wppm-grid wppm-grid-tight">
							<?php
							$labels = array(
								'no_media'      => __( 'Skip media library (uploads)', 'wp-pro-migration' ),
								'no_themes'     => __( 'Skip themes', 'wp-pro-migration' ),
								'no_plugins'    => __( 'Skip plugins', 'wp-pro-migration' ),
								'no_database'   => __( 'Skip database', 'wp-pro-migration' ),
								'no_revisions'  => __( 'Skip post revisions', 'wp-pro-migration' ),
								'no_spam'       => __( 'Skip spam / trashed comments', 'wp-pro-migration' ),
								'no_transients' => __( 'Skip transients', 'wp-pro-migration' ),
							);
							foreach ( $labels as $k => $l ) {
								printf( '<label><input type="checkbox" name="opt[%1$s]" value="1" %2$s> %3$s</label>', esc_attr( $k ), checked( ! empty( $s['opt'][ $k ] ), true, false ), esc_html( $l ) );
							}
							?>
							<label class="wppm-block"><?php esc_html_e( 'Also exclude (one per line, relative to wp-content):', 'wp-pro-migration' ); ?>
								<textarea name="opt[exclude]" rows="2"><?php echo esc_textarea( $s['opt']['exclude'] ); ?></textarea>
							</label>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Email me', 'wp-pro-migration' ); ?></th>
						<td class="wppm-inline">
							<select name="notify">
								<option value="fail" <?php selected( $s['notify'], 'fail' ); ?>><?php esc_html_e( 'Only when something goes wrong', 'wp-pro-migration' ); ?></option>
								<option value="always" <?php selected( $s['notify'], 'always' ); ?>><?php esc_html_e( 'After every backup', 'wp-pro-migration' ); ?></option>
								<option value="never" <?php selected( $s['notify'], 'never' ); ?>><?php esc_html_e( 'Never', 'wp-pro-migration' ); ?></option>
							</select>
							<input type="email" name="email" value="<?php echo esc_attr( $s['email'] ); ?>" placeholder="<?php echo esc_attr( get_option( 'admin_email' ) ); ?>" class="regular-text">
						</td>
					</tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save schedule', 'wp-pro-migration' ); ?></button></p>
				<p class="description wppm-cron-note">
					<?php esc_html_e( 'Schedules use WP-Cron, which runs when someone visits the site. On low-traffic sites, ask your host to add a real cron job that opens wp-cron.php every 5–15 minutes, e.g.:', 'wp-pro-migration' ); ?>
					<code>*/10 * * * * wget -q -O /dev/null "<?php echo esc_html( site_url( 'wp-cron.php?doing_wp_cron' ) ); ?>"</code>
				</p>
			</form>
		</div>

		<div class="wppm-card wppm-cloud">
			<h2><?php esc_html_e( 'Cloud storage', 'wp-pro-migration' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Connect with your own Google / Dropbox developer app (free, about 5 minutes, done once). Your files go straight from this server to your account; nothing passes through any third party.', 'wp-pro-migration' ); ?></p>
			<?php foreach ( WPPM_Cloud::providers() as $pid => $p ) : ?>
				<?php self::render_provider( $p ); ?>
			<?php endforeach; ?>
		</div>
		<?php
	}

	private static function render_provider( WPPM_Provider $p ) {
		$cfg = $p->settings();
		$pid = $p->id();
		?>
		<div class="wppm-provider wppm-provider-<?php echo esc_attr( $pid ); ?>">
			<h3>
				<span class="dashicons <?php echo 'gdrive' === $pid ? 'dashicons-google' : 'dashicons-cloud'; ?>"></span>
				<?php echo esc_html( $p->label() ); ?>
				<?php if ( $p->is_connected() ) : ?>
					<span class="wppm-badge is-on"><?php esc_html_e( 'Connected', 'wp-pro-migration' ); ?></span>
				<?php else : ?>
					<span class="wppm-badge"><?php esc_html_e( 'Not connected', 'wp-pro-migration' ); ?></span>
				<?php endif; ?>
			</h3>

			<?php if ( $p->is_connected() ) : ?>
				<p>
					<?php if ( $p->account() ) : ?><?php echo esc_html( sprintf( __( 'Account: %s', 'wp-pro-migration' ), $p->account() ) ); ?> · <?php endif; ?>
					<?php echo esc_html( sprintf( __( 'Folder: %s', 'wp-pro-migration' ), ( 'dropbox' === $pid ? 'Apps/…/' : '' ) . $p->folder_name() ) ); ?>
				</p>
				<div class="wppm-provider-actions">
					<button type="button" class="button wppm-cloud-list" data-provider="<?php echo esc_attr( $pid ); ?>"><?php esc_html_e( 'Show backups in the cloud', 'wp-pro-migration' ); ?></button>
					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wppm-inline-form">
						<input type="hidden" name="action" value="wppm_cloud_disconnect">
						<input type="hidden" name="provider" value="<?php echo esc_attr( $pid ); ?>">
						<?php wp_nonce_field( 'wppm_cloud_' . $pid ); ?>
						<button type="submit" class="button-link button-link-delete"><?php esc_html_e( 'Disconnect', 'wp-pro-migration' ); ?></button>
					</form>
				</div>
				<div class="wppm-cloud-files" id="wppm-cloud-files-<?php echo esc_attr( $pid ); ?>"></div>
			<?php else : ?>
				<details class="wppm-adv">
					<summary><?php esc_html_e( 'How to get the keys', 'wp-pro-migration' ); ?></summary>
					<?php if ( 'gdrive' === $pid ) : ?>
						<ol>
							<li><?php printf( esc_html__( 'Open %s, create a project (or choose one).', 'wp-pro-migration' ), '<a href="https://console.cloud.google.com/" target="_blank" rel="noopener">Google Cloud Console</a>' ); ?></li>
							<li><?php esc_html_e( 'APIs & Services → Library → search "Google Drive API" → Enable.', 'wp-pro-migration' ); ?></li>
							<li><?php esc_html_e( 'OAuth consent screen (Google Auth Platform): User type External, fill in app name and your email. Under Audience click "Publish app" — otherwise Google disconnects you after 7 days.', 'wp-pro-migration' ); ?></li>
							<li><?php esc_html_e( 'Credentials (Clients) → Create OAuth client ID → Web application → under Authorized redirect URIs paste the address below.', 'wp-pro-migration' ); ?></li>
							<li><?php esc_html_e( 'Copy the Client ID and Client secret into the boxes below and click Connect.', 'wp-pro-migration' ); ?></li>
						</ol>
					<?php else : ?>
						<ol>
							<li><?php printf( esc_html__( 'Open %s → Create app → Scoped access → App folder → give it a name.', 'wp-pro-migration' ), '<a href="https://www.dropbox.com/developers/apps" target="_blank" rel="noopener">Dropbox App Console</a>' ); ?></li>
							<li><?php esc_html_e( 'Permissions tab: tick files.metadata.read, files.content.write, files.content.read and account_info.read → Submit.', 'wp-pro-migration' ); ?></li>
							<li><?php esc_html_e( 'Settings tab: under Redirect URIs add the address below (it must start with https://).', 'wp-pro-migration' ); ?></li>
							<li><?php esc_html_e( 'Copy the App key and App secret into the boxes below and click Connect.', 'wp-pro-migration' ); ?></li>
						</ol>
					<?php endif; ?>
				</details>
				<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="wppm-connect">
					<input type="hidden" name="action" value="wppm_cloud_connect">
					<input type="hidden" name="provider" value="<?php echo esc_attr( $pid ); ?>">
					<?php wp_nonce_field( 'wppm_cloud_' . $pid ); ?>
					<label><?php esc_html_e( 'Redirect URI', 'wp-pro-migration' ); ?>
						<span class="wppm-copy"><input type="text" readonly value="<?php echo esc_attr( WPPM_Provider::redirect_uri() ); ?>" class="large-text code" onfocus="this.select()"><button type="button" class="button wppm-copy-btn"><?php esc_html_e( 'Copy', 'wp-pro-migration' ); ?></button></span>
					</label>
					<label><?php echo esc_html( 'gdrive' === $pid ? __( 'Client ID', 'wp-pro-migration' ) : __( 'App key', 'wp-pro-migration' ) ); ?>
						<input type="text" name="client_id" value="<?php echo esc_attr( isset( $cfg['client_id'] ) ? $cfg['client_id'] : '' ); ?>" class="large-text code" autocomplete="off" required>
					</label>
					<label><?php echo esc_html( 'gdrive' === $pid ? __( 'Client secret', 'wp-pro-migration' ) : __( 'App secret', 'wp-pro-migration' ) ); ?>
						<input type="password" name="client_secret" value="" placeholder="<?php echo ! empty( $cfg['client_secret'] ) ? esc_attr__( '(saved — leave empty to keep)', 'wp-pro-migration' ) : ''; ?>" class="large-text code" autocomplete="new-password" <?php echo empty( $cfg['client_secret'] ) ? 'required' : ''; ?>>
					</label>
					<p><button type="submit" class="button button-primary"><?php echo esc_html( sprintf( __( 'Connect %s', 'wp-pro-migration' ), $p->label() ) ); ?></button></p>
				</form>
			<?php endif; ?>
		</div>
		<?php
	}

	public static function save_schedule() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'wppm_save_schedule' ) ) {
			wp_die( 'Forbidden', 403 );
		}
		$in  = wp_unslash( $_POST ); // phpcs:ignore
		$d   = WPPM_Settings::schedule_defaults();
		$opt = array();
		foreach ( array_keys( $d['opt'] ) as $k ) {
			$opt[ $k ] = 'exclude' === $k ? sanitize_textarea_field( isset( $in['opt']['exclude'] ) ? $in['opt']['exclude'] : '' ) : ! empty( $in['opt'][ $k ] );
		}
		$s = array(
			'enabled'      => ! empty( $in['enabled'] ),
			'frequency'    => in_array( $in['frequency'] ?? '', array( 'twicedaily', 'daily', 'weekly', 'monthly' ), true ) ? $in['frequency'] : 'daily',
			'time'         => preg_match( '/^\d{1,2}:\d{2}$/', $in['time'] ?? '' ) ? $in['time'] : '02:00',
			'weekday'      => max( 0, min( 6, (int) ( $in['weekday'] ?? 0 ) ) ),
			'monthday'     => max( 1, min( 28, (int) ( $in['monthday'] ?? 1 ) ) ),
			'opt'          => $opt,
			'dests'        => array_values( array_intersect( array_map( 'sanitize_key', (array) ( $in['dests'] ?? array() ) ), array_keys( WPPM_Cloud::providers() ) ) ),
			'keep_local'   => max( 0, (int) ( $in['keep_local'] ?? 3 ) ),
			'keep_remote'  => max( 0, (int) ( $in['keep_remote'] ?? 10 ) ),
			'delete_local' => ! empty( $in['delete_local'] ),
			'notify'       => in_array( $in['notify'] ?? '', array( 'fail', 'always', 'never' ), true ) ? $in['notify'] : 'fail',
			'email'        => sanitize_email( $in['email'] ?? '' ),
		);
		WPPM_Settings::save_schedule( $s );
		WPPM_Scheduler::reschedule();
		$next = WPPM_Scheduler::next_scheduled();
		self::notice(
			'success',
			$s['enabled'] && $next
				/* translators: %s: date */
				? sprintf( __( 'Schedule saved. Next backup: %s', 'wp-pro-migration' ), wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $next ) )
				: __( 'Settings saved. Automatic backups are off.', 'wp-pro-migration' )
		);
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function cloud_connect() {
		$pid = isset( $_POST['provider'] ) ? sanitize_key( $_POST['provider'] ) : ''; // phpcs:ignore
		$p   = WPPM_Cloud::get( $pid );
		if ( ! $p || ! current_user_can( self::CAP ) || ! check_admin_referer( 'wppm_cloud_' . $pid ) ) {
			wp_die( 'Forbidden', 403 );
		}
		$data = array( 'client_id' => trim( sanitize_text_field( wp_unslash( $_POST['client_id'] ?? '' ) ) ) ); // phpcs:ignore
		$secret = trim( sanitize_text_field( wp_unslash( $_POST['client_secret'] ?? '' ) ) ); // phpcs:ignore
		if ( '' !== $secret ) {
			$data['client_secret'] = $secret;
		}
		$p->update( $data );
		if ( ! $p->is_configured() ) {
			self::notice( 'error', __( 'Please fill in both keys.', 'wp-pro-migration' ) );
			wp_safe_redirect( self::page_url() );
			exit;
		}
		wp_redirect( $p->auth_url() ); // phpcs:ignore -- external OAuth page.
		exit;
	}

	public static function cloud_disconnect() {
		$pid = isset( $_POST['provider'] ) ? sanitize_key( $_POST['provider'] ) : ''; // phpcs:ignore
		$p   = WPPM_Cloud::get( $pid );
		if ( ! $p || ! current_user_can( self::CAP ) || ! check_admin_referer( 'wppm_cloud_' . $pid ) ) {
			wp_die( 'Forbidden', 403 );
		}
		$p->disconnect();
		/* translators: %s: provider */
		self::notice( 'success', sprintf( __( '%s disconnected. Backups already in the cloud were not touched.', 'wp-pro-migration' ), $p->label() ) );
		wp_safe_redirect( self::page_url() );
		exit;
	}

	/** OAuth redirect target: wp-admin/admin-post.php?code=…&state=wppm.<provider>.<nonce> */
	public static function oauth_callback() {
		$state = isset( $_GET['state'] ) ? sanitize_text_field( wp_unslash( $_GET['state'] ) ) : ''; // phpcs:ignore
		if ( 0 !== strpos( $state, 'wppm.' ) ) {
			return; // not ours.
		}
		$parts = explode( '.', $state, 3 );
		$p     = WPPM_Cloud::get( $parts[1] ?? '' );
		if ( ! $p || ! current_user_can( self::CAP ) || ! wp_verify_nonce( $parts[2] ?? '', 'wppm_oauth_' . $p->id() ) ) {
			wp_die( esc_html__( 'This sign-in link has expired. Go back and click Connect again.', 'wp-pro-migration' ), 403 );
		}
		if ( ! empty( $_GET['error'] ) ) { // phpcs:ignore
			/* translators: 1: provider, 2: error */
			self::notice( 'error', sprintf( __( '%1$s did not allow the connection: %2$s', 'wp-pro-migration' ), $p->label(), sanitize_text_field( wp_unslash( $_GET['error_description'] ?? $_GET['error'] ) ) ) ); // phpcs:ignore
		} else {
			try {
				$p->exchange_code( sanitize_text_field( wp_unslash( $_GET['code'] ?? '' ) ) ); // phpcs:ignore
				/* translators: %s: provider */
				self::notice( 'success', sprintf( __( '%s connected. You can now choose it under "Send to".', 'wp-pro-migration' ), $p->label() ) );
			} catch ( Exception $e ) {
				self::notice( 'error', $e->getMessage() );
			}
		}
		wp_safe_redirect( self::page_url() );
		exit;
	}

	public static function ajax_run_now() {
		self::guard();
		$job = WPPM_Scheduler::start();
		if ( is_wp_error( $job ) ) {
			wp_send_json_error( array( 'message' => $job->get_error_message() ) );
		}
		wp_send_json_success( $job->public_state() );
	}

	public static function ajax_bg_status() {
		self::guard();
		$st = WPPM_Scheduler::status();
		// If self-requests are blocked, the open admin page helps the job along.
		if ( $st['running'] ) {
			$job = WPPM_Job::load( $st['running']['job'] );
			if ( ! is_wp_error( $job ) && $job->idle_seconds() >= 20 ) {
				WPPM_Scheduler::run_slices( $job->id, 0 );
				$st = WPPM_Scheduler::status();
			}
		}
		wp_send_json_success( $st );
	}

	private static function provider_or_die() {
		$p = WPPM_Cloud::get( isset( $_POST['provider'] ) ? sanitize_key( $_POST['provider'] ) : '' ); // phpcs:ignore
		if ( ! $p || ! $p->is_connected() ) {
			wp_send_json_error( array( 'message' => __( 'This cloud storage is not connected.', 'wp-pro-migration' ) ) );
		}
		return $p;
	}

	public static function ajax_cloud_list() {
		self::guard();
		$p = self::provider_or_die();
		try {
			$files = $p->list_files();
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
		$out = array();
		foreach ( $files as $f ) {
			$out[] = array(
				'id'   => $f['id'],
				'name' => $f['name'],
				'size' => size_format( $f['size'], 1 ),
				'bytes'=> $f['size'],
				'date' => wp_date( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $f['time'] ),
			);
		}
		wp_send_json_success( array( 'files' => $out ) );
	}

	public static function ajax_cloud_delete() {
		self::guard();
		$p = self::provider_or_die();
		try {
			$p->delete_file( sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) ) ); // phpcs:ignore
		} catch ( Exception $e ) {
			wp_send_json_error( array( 'message' => $e->getMessage() ) );
		}
		wp_send_json_success();
	}

	public static function ajax_upload_start() {
		self::guard();
		$name  = sanitize_file_name( wp_unslash( $_POST['name'] ?? '' ) ); // phpcs:ignore
		$dests = array( sanitize_key( $_POST['dest'] ?? '' ) ); // phpcs:ignore
		self::respond( WPPM_Cloud::start_upload_job( $name, $dests ) );
	}

	public static function ajax_fetch_start() {
		self::guard();
		$p = self::provider_or_die();
		self::respond(
			WPPM_Cloud::start_fetch_job(
				$p->id(),
				sanitize_text_field( wp_unslash( $_POST['id'] ?? '' ) ), // phpcs:ignore
				sanitize_file_name( wp_unslash( $_POST['name'] ?? '' ) ), // phpcs:ignore
				(int) ( $_POST['size'] ?? 0 ) // phpcs:ignore
			)
		);
	}

	/* ------------------------------------------------------------------ */
	/* Maintenance page                                                    */
	/* ------------------------------------------------------------------ */

	private static function render_maintenance() {
		$m    = WPPM_Maintenance::get();
		$site = WPPM_Maintenance::site_info();
		$on   = WPPM_Maintenance::is_on();
		$text = function ( $key, $label, $auto = '', $type = 'text', $help = '' ) use ( $m ) {
			printf(
				'<tr><th><label for="wppm-m-%1$s">%2$s</label></th><td><input type="%5$s" id="wppm-m-%1$s" name="m[%1$s]" value="%3$s" placeholder="%4$s" class="regular-text">%6$s</td></tr>',
				esc_attr( $key ),
				esc_html( $label ),
				esc_attr( $m[ $key ] ),
				esc_attr( $auto ),
				esc_attr( $type ),
				$help ? '<p class="description">' . esc_html( $help ) . '</p>' : ''
			);
		};
		$image = function ( $key, $label, $auto ) use ( $m ) {
			$val = '' !== $m[ $key ] ? $m[ $key ] : $auto;
			printf(
				'<tr><th>%1$s</th><td><div class="wppm-img"><span class="wppm-img-prev" style="%2$s"></span><input type="url" name="m[%3$s]" value="%4$s" placeholder="%5$s" class="regular-text code"> <button type="button" class="button wppm-media" data-target="m[%3$s]">%6$s</button></div>%7$s</td></tr>',
				esc_html( $label ),
				$val ? 'background-image:url(' . esc_url( $val ) . ')' : '',
				esc_attr( $key ),
				esc_attr( $m[ $key ] ),
				esc_attr( $auto ),
				esc_html__( 'Choose image', 'wp-pro-migration' ),
				$auto ? '<p class="description">' . esc_html__( 'Empty = use the image from Site Info.', 'wp-pro-migration' ) . '</p>' : ''
			);
		};
		?>
		<div class="wppm-card">
			<h2><?php esc_html_e( 'Maintenance page', 'wp-pro-migration' ); ?></h2>
			<p class="description"><?php esc_html_e( 'Visitors see this page while a backup is being imported, and whenever maintenance mode is on. It is saved as a ready-made page, so it keeps showing even while the database is being replaced. Logged-in users still see the website.', 'wp-pro-migration' ); ?></p>
			<div class="wppm-status">
				<div>
					<span class="wppm-label"><?php esc_html_e( 'Status', 'wp-pro-migration' ); ?></span>
					<strong class="<?php echo $on ? 'wppm-st-error' : 'wppm-st-ok'; ?>"><?php echo $on ? esc_html__( 'Visitors see the maintenance page', 'wp-pro-migration' ) : esc_html__( 'Website is open', 'wp-pro-migration' ); ?></strong>
				</div>
				<div>
					<span class="wppm-label"><?php esc_html_e( 'Site Info', 'wp-pro-migration' ); ?></span>
					<strong><?php echo $site['from'] ? esc_html( $site['from'] ) : esc_html__( 'Not found — using the fields below and the WordPress site name / logo', 'wp-pro-migration' ); ?></strong>
				</div>
				<div class="wppm-status-run">
					<a class="button" target="_blank" href="<?php echo esc_url( add_query_arg( 'wppm_maintenance_preview', '1', home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Preview maintenance', 'wp-pro-migration' ); ?></a>
					<a class="button" target="_blank" href="<?php echo esc_url( add_query_arg( 'wppm_coming_soon_preview', '1', home_url( '/' ) ) ); ?>"><?php esc_html_e( 'Preview coming soon', 'wp-pro-migration' ); ?></a>
				</div>
			</div>

			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="wppm_save_maintenance">
				<?php wp_nonce_field( 'wppm_save_maintenance' ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th><?php esc_html_e( 'Maintenance mode', 'wp-pro-migration' ); ?></th>
						<td>
							<label class="wppm-switch"><input type="checkbox" name="m[manual]" value="1" <?php checked( $m['manual'] ); ?>> <?php esc_html_e( 'Show the maintenance page to visitors now', 'wp-pro-migration' ); ?></label>
							<p class="description"><?php esc_html_e( 'During an import it turns on and off by itself — no need to tick this.', 'wp-pro-migration' ); ?></p>
						</td>
					</tr>
					<tr>
						<th><?php esc_html_e( 'Coming soon', 'wp-pro-migration' ); ?></th>
						<td>
							<select name="m[home]">
								<option value="off" <?php selected( $m['home'], 'off' ); ?>><?php esc_html_e( 'Off', 'wp-pro-migration' ); ?></option>
								<option value="auto" <?php selected( $m['home'], 'auto' ); ?>><?php esc_html_e( 'Automatic — while the Home page is still empty', 'wp-pro-migration' ); ?></option>
								<option value="always" <?php selected( $m['home'], 'always' ); ?>><?php esc_html_e( 'Always — whole website, until switched off', 'wp-pro-migration' ); ?></option>
							</select>
							<p class="description">
								<?php esc_html_e( 'Automatic shows the Coming soon page in place of a Home page that has no content yet (an Elementor page without widgets, an empty page, or only the sample post), and stops by itself once content is added. Don\'t use Automatic when Home is built by the theme or an Elementor Pro theme template.', 'wp-pro-migration' ); ?>
								<br><strong><?php echo esc_html( WPPM_Maintenance::home_is_empty() ? __( 'This site\'s Home page is empty right now.', 'wp-pro-migration' ) : __( 'This site\'s Home page has content.', 'wp-pro-migration' ) ); ?></strong>
							</p>
						</td>
					</tr>
				</table>

				<h3><?php esc_html_e( 'Text', 'wp-pro-migration' ); ?></h3>
				<table class="form-table" role="presentation">
					<?php $text( 'heading', __( 'Maintenance heading', 'wp-pro-migration' ) ); ?>
					<tr><th><label for="wppm-m-message"><?php esc_html_e( 'Maintenance message', 'wp-pro-migration' ); ?></label></th><td><textarea id="wppm-m-message" name="m[message]" rows="3" class="large-text"><?php echo esc_textarea( $m['message'] ); ?></textarea></td></tr>
					<?php $text( 'cs_heading', __( 'Coming soon heading', 'wp-pro-migration' ) ); ?>
					<tr><th><label for="wppm-m-cs_message"><?php esc_html_e( 'Coming soon message', 'wp-pro-migration' ); ?></label></th><td><textarea id="wppm-m-cs_message" name="m[cs_message]" rows="3" class="large-text"><?php echo esc_textarea( $m['cs_message'] ); ?></textarea></td></tr>
					<?php $text( 'until', __( 'Back online / launch at', 'wp-pro-migration' ), '', 'datetime-local', __( 'Shows a countdown (days, hours, minutes, seconds). Empty = no countdown. Time zone: ', 'wp-pro-migration' ) . wp_timezone_string() ); ?>
					<?php $text( 'count_label', __( 'Countdown label (maintenance)', 'wp-pro-migration' ) ); ?>
					<?php $text( 'cs_count', __( 'Countdown label (coming soon)', 'wp-pro-migration' ) ); ?>
					<?php $text( 'contact_label', __( 'Contact label', 'wp-pro-migration' ) ); ?>
					<?php $text( 'follow_label', __( 'Social label', 'wp-pro-migration' ) ); ?>
				</table>

				<h3><?php esc_html_e( 'Hotel / website details', 'wp-pro-migration' ); ?></h3>
				<p class="description"><?php esc_html_e( 'Leave a box empty to use Site Info (the grey text shows what it has). Type something to use your own value instead.', 'wp-pro-migration' ); ?></p>
				<table class="form-table" role="presentation">
					<?php $text( 'name', __( 'Name', 'wp-pro-migration' ), $site['name'] ); ?>
					<?php $image( 'logo', __( 'Logo', 'wp-pro-migration' ), $site['logo'] ); ?>
					<?php $image( 'bg', __( 'Background image', 'wp-pro-migration' ), $site['bg'] ); ?>
					<?php $text( 'phone', __( 'Phone', 'wp-pro-migration' ), $site['phone'] ); ?>
					<?php $text( 'email', __( 'Email', 'wp-pro-migration' ), $site['email'] ); ?>
					<?php $text( 'line', __( 'LINE', 'wp-pro-migration' ), $site['line'] ); ?>
					<?php $text( 'booking', __( 'Booking link', 'wp-pro-migration' ), $site['booking'] ); ?>
					<tr><th><label for="wppm-m-socials"><?php esc_html_e( 'Social links', 'wp-pro-migration' ); ?></label></th><td><textarea id="wppm-m-socials" name="m[socials]" rows="4" class="large-text code" placeholder="<?php echo esc_attr( implode( "\n", $site['socials'] ) ); ?>"><?php echo esc_textarea( $m['socials'] ); ?></textarea><p class="description"><?php esc_html_e( 'One link per line (Facebook, Instagram, TikTok, YouTube, TripAdvisor, LINE…). Icons are picked automatically.', 'wp-pro-migration' ); ?></p></td></tr>
					<tr><th><?php esc_html_e( 'Show contact buttons', 'wp-pro-migration' ); ?></th><td><label><input type="checkbox" name="m[show_contact]" value="1" <?php checked( $m['show_contact'] ); ?>> <?php esc_html_e( 'Phone, email, LINE and booking link', 'wp-pro-migration' ); ?></label></td></tr>
					<tr><th><label for="wppm-m-accent"><?php esc_html_e( 'Accent colour', 'wp-pro-migration' ); ?></label></th><td><input type="color" id="wppm-m-accent" name="m[accent]" value="<?php echo esc_attr( $m['accent'] ); ?>"></td></tr>
				</table>
				<p><button type="submit" class="button button-primary"><?php esc_html_e( 'Save', 'wp-pro-migration' ); ?></button></p>
			</form>
		</div>
		<?php
	}

	public static function save_maintenance() {
		if ( ! current_user_can( self::CAP ) || ! check_admin_referer( 'wppm_save_maintenance' ) ) {
			wp_die( 'Forbidden', 403 );
		}
		$in  = isset( $_POST['m'] ) && is_array( $_POST['m'] ) ? wp_unslash( $_POST['m'] ) : array(); // phpcs:ignore
		$d   = WPPM_Maintenance::defaults();
		$out = array();
		foreach ( $d as $k => $def ) {
			if ( is_bool( $def ) ) {
				$out[ $k ] = ! empty( $in[ $k ] );
			} elseif ( in_array( $k, array( 'message', 'cs_message', 'socials' ), true ) ) {
				$out[ $k ] = sanitize_textarea_field( isset( $in[ $k ] ) ? $in[ $k ] : '' );
			} elseif ( in_array( $k, array( 'logo', 'bg', 'booking' ), true ) ) {
				$out[ $k ] = esc_url_raw( trim( isset( $in[ $k ] ) ? $in[ $k ] : '' ) );
			} elseif ( 'accent' === $k ) {
				$out[ $k ] = sanitize_hex_color( isset( $in[ $k ] ) ? $in[ $k ] : '' ) ? sanitize_hex_color( $in[ $k ] ) : $def;
			} elseif ( 'home' === $k ) {
				$out[ $k ] = in_array( $in[ $k ] ?? '', array( 'off', 'auto', 'always' ), true ) ? $in[ $k ] : 'off';
			} else {
				$out[ $k ] = sanitize_text_field( isset( $in[ $k ] ) ? $in[ $k ] : '' );
			}
		}
		foreach ( array( 'heading', 'cs_heading' ) as $k ) {
			if ( '' === $out[ $k ] ) {
				$out[ $k ] = $d[ $k ];
			}
		}
		WPPM_Maintenance::save( $out );
		WPPM_Maintenance::sync_manual();
		self::notice( 'success', $out['manual'] ? __( 'Saved. Maintenance mode is ON — visitors now see the maintenance page.', 'wp-pro-migration' ) : __( 'Saved.', 'wp-pro-migration' ) );
		wp_safe_redirect( self::page_url( 'maintenance' ) );
		exit;
	}
}
