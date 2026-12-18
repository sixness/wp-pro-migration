<?php
/**
 * WP-CLI commands — handy for very large sites or servers with short timeouts.
 *
 *   wp pro-migration export [--no-media] [--no-themes] [--no-plugins] [--no-database] [--no-revisions] [--no-spam]
 *   wp pro-migration import <file.zip|backup-name.zip> [--replace=old|new] [--yes]
 *   wp pro-migration list
 *   wp pro-migration run-schedule        (a scheduled backup right now, with uploads and retention)
 *   wp pro-migration upload <backup.zip> --to=gdrive|dropbox
 */

defined( 'ABSPATH' ) || exit;

class WPPM_CLI {

	/**
	 * Creates a backup .zip of this site.
	 *
	 * ## OPTIONS
	 * [--no-media]
	 * [--no-themes]
	 * [--no-plugins]
	 * [--no-database]
	 * [--no-revisions]
	 * [--no-spam]
	 * [--exclude=<paths>]
	 * : Comma-separated paths relative to wp-content.
	 */
	public function export( $args, $assoc ) {
		WPPM_Job::raise_limits();
		$opt = array(
			'no_media'      => isset( $assoc['no-media'] ),
			'no_themes'     => isset( $assoc['no-themes'] ),
			'no_plugins'    => isset( $assoc['no-plugins'] ),
			'no_database'   => isset( $assoc['no-database'] ),
			'no_revisions'  => isset( $assoc['no-revisions'] ),
			'no_spam'       => isset( $assoc['no-spam'] ),
			'no_transients' => true,
			'exclude'       => isset( $assoc['exclude'] ) ? str_replace( ',', "\n", $assoc['exclude'] ) : '',
		);
		$job = WPPM_Exporter::start( $opt );
		if ( is_wp_error( $job ) ) {
			WP_CLI::error( $job->get_error_message() );
		}
		$this->loop( $job, array( 'WPPM_Exporter', 'step' ) );
		$r = $job->state['result'];
		WP_CLI::success( 'Backup created: ' . WPPM_Storage::backups_dir() . '/' . $r['name'] . ' (' . $r['size'] . ')' );
	}

	/**
	 * Imports a backup into this site (replaces the database and wp-content files).
	 *
	 * ## OPTIONS
	 * <file>
	 * : Path to a .zip, or the name of a backup in the Backups list.
	 * [--replace=<pairs>]
	 * : Extra replacements, "old|new", several separated by comma.
	 * [--yes]
	 * : Do not ask for confirmation.
	 */
	public function import( $args, $assoc ) {
		WPPM_Job::raise_limits();
		WP_CLI::confirm( 'This replaces the database and overwrites files in wp-content. Continue?', $assoc );
		$replace = isset( $assoc['replace'] ) ? str_replace( ',', "\n", $assoc['replace'] ) : '';
		$job     = WPPM_Storage::backup_path( basename( $args[0] ) ) && ! is_file( $args[0] )
			? WPPM_Importer::start( 'backup', array( 'name' => basename( $args[0] ), 'replace' => $replace ) )
			: WPPM_Importer::start( 'file', array( 'path' => $args[0], 'replace' => $replace ) );
		if ( is_wp_error( $job ) ) {
			WP_CLI::error( $job->get_error_message() );
		}
		$this->loop( $job, array( 'WPPM_Importer', 'step' ) );
		WP_CLI::success( 'Import complete. Log in with an account from the imported site.' );
	}

	/**
	 * Lists backups.
	 *
	 * @subcommand list
	 */
	public function list_( $args, $assoc ) {
		$rows = array();
		foreach ( WPPM_Storage::list_backups() as $b ) {
			$rows[] = array(
				'name' => $b['name'],
				'site' => $b['site'],
				'date' => gmdate( 'Y-m-d H:i', $b['time'] ),
				'size' => size_format( $b['size'], 1 ),
			);
		}
		WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'site', 'date', 'size' ) );
	}

	/**
	 * Runs the scheduled backup now (export + cloud upload + retention), in the foreground.
	 *
	 * @subcommand run-schedule
	 */
	public function run_schedule( $args, $assoc ) {
		WPPM_Job::raise_limits();
		$s   = WPPM_Settings::schedule();
		$job = WPPM_Exporter::start( array_merge( $s['opt'], array( 'dests' => $s['dests'], 'auto' => true ) ) );
		if ( is_wp_error( $job ) ) {
			WP_CLI::error( $job->get_error_message() );
		}
		$this->loop( $job, array( 'WPPM_Job', 'dispatch' ) );
		$r = $job->state['result'];
		foreach ( (array) $r['uploads'] as $u ) {
			$u['ok'] ? WP_CLI::log( $u['label'] . ': OK' ) : WP_CLI::warning( $u['label'] . ': ' . $u['error'] );
		}
		WP_CLI::success( 'Backup: ' . $r['name'] . ' (' . $r['size'] . ')' );
	}

	/**
	 * Uploads an existing backup to cloud storage.
	 *
	 * ## OPTIONS
	 * <name>
	 * : Backup file name from `wp pro-migration list`.
	 * --to=<provider>
	 * : gdrive or dropbox (comma-separated for both).
	 */
	public function upload( $args, $assoc ) {
		WPPM_Job::raise_limits();
		$job = WPPM_Cloud::start_upload_job( basename( $args[0] ), explode( ',', $assoc['to'] ) );
		if ( is_wp_error( $job ) ) {
			WP_CLI::error( $job->get_error_message() );
		}
		$this->loop( $job, array( 'WPPM_Job', 'dispatch' ) );
		foreach ( (array) $job->state['result']['uploads'] as $u ) {
			$u['ok'] ? WP_CLI::success( $u['label'] . ': OK' ) : WP_CLI::error( $u['label'] . ': ' . $u['error'], false );
		}
	}

	private function loop( WPPM_Job $job, $step ) {
		$last = '';
		while ( 'done' !== $job->state['step'] ) {
			try {
				call_user_func( $step, $job );
			} catch ( Throwable $e ) {
				if ( 'import' === $job->state['type'] ) {
					WPPM_Importer::cancel( $job );
				}
				WP_CLI::error( $e->getMessage() );
			}
			if ( $job->state['message'] !== $last ) {
				$last = $job->state['message'];
				WP_CLI::log( sprintf( '[%3d%%] %s', $job->state['progress'], $last ) );
			}
		}
	}
}
