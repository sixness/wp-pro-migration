<?php
/**
 * A resumable job. State lives in a JSON file (not the database), so an import
 * keeps its state while the database itself is being replaced.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Job {

	public $id;
	public $dir;
	public $state = array();

	/** Seconds of work per request before handing control back to the browser. */
	public static function time_budget() {
		return (float) apply_filters( 'wppm_time_budget', 12 );
	}

	public static function create( $type, array $state = array() ) {
		WPPM_Storage::ensure_dirs();
		$job     = new self();
		$job->id = $type . '-' . gmdate( 'YmdHis' ) . '-' . strtolower( wp_generate_password( 10, false ) );
		$job->dir = WPPM_Storage::jobs_dir() . '/' . $job->id;
		if ( ! wp_mkdir_p( $job->dir ) ) {
			return new WP_Error( 'wppm_mkdir', __( 'Cannot create the working folder. Check that wp-content is writable.', 'wp-pro-migration' ) );
		}
		$job->state = array_merge(
			array(
				'type'     => $type,
				'step'     => 'init',
				'progress' => 0,
				'message'  => '',
				'created'  => time(),
				'user'     => get_current_user_id(),
			),
			$state
		);
		$job->save();
		return $job;
	}

	public static function load( $id ) {
		if ( ! is_string( $id ) || ! preg_match( '/^(export|import|upload|fetch)-\d{14}-[a-z0-9]{10}$/', $id ) ) {
			return new WP_Error( 'wppm_job', __( 'Invalid job.', 'wp-pro-migration' ) );
		}
		$job      = new self();
		$job->id  = $id;
		$job->dir = WPPM_Storage::jobs_dir() . '/' . $id;
		$file     = $job->dir . '/state.json';
		if ( ! is_file( $file ) ) {
			return new WP_Error( 'wppm_job', __( 'This job no longer exists. Please start again.', 'wp-pro-migration' ) );
		}
		$data = json_decode( (string) file_get_contents( $file ), true ); // phpcs:ignore
		if ( ! is_array( $data ) ) {
			return new WP_Error( 'wppm_job', __( 'The job state is damaged. Please start again.', 'wp-pro-migration' ) );
		}
		$job->state = $data;
		return $job;
	}

	public function save() {
		$tmp = $this->dir . '/state.json.tmp';
		file_put_contents( $tmp, wp_json_encode( $this->state ) ); // phpcs:ignore
		rename( $tmp, $this->dir . '/state.json' );
	}

	public function path( $file ) {
		return $this->dir . '/' . $file;
	}

	public function log( $line ) {
		@file_put_contents( $this->path( 'log.txt' ), '[' . gmdate( 'H:i:s' ) . '] ' . $line . "\n", FILE_APPEND ); // phpcs:ignore
	}

	public function delete() {
		WPPM_Storage::rrmdir( $this->dir );
	}

	/** What the browser receives after each step. */
	public function public_state() {
		return array(
			'job'      => $this->id,
			'step'     => $this->state['step'],
			'progress' => (int) $this->state['progress'],
			'message'  => (string) $this->state['message'],
			'done'     => 'done' === $this->state['step'],
			'result'   => isset( $this->state['result'] ) ? $this->state['result'] : null,
		);
	}

	/** Runs one slice of whatever this job does. */
	public static function dispatch( WPPM_Job $job ) {
		switch ( $job->state['type'] ) {
			case 'export':
				WPPM_Exporter::step( $job );
				break;
			case 'import':
				WPPM_Importer::step( $job );
				break;
			case 'upload':
			case 'fetch':
				$deadline = microtime( true ) + self::time_budget();
				'upload' === $job->state['type'] ? WPPM_Cloud::step_upload( $job, $deadline ) : WPPM_Cloud::step_fetch( $job, $deadline );
				if ( 'done' !== $job->state['step'] ) {
					$job->save();
				}
				break;
		}
		if ( is_dir( $job->dir ) ) {
			@touch( $job->dir ); // phpcs:ignore -- "last activity" for the background watchdog.
		}
	}

	/** Seconds since this job last made progress. */
	public function idle_seconds() {
		$f = $this->dir . '/state.json';
		clearstatcache( true, $f );
		return is_file( $f ) ? time() - filemtime( $f ) : PHP_INT_MAX;
	}

	public static function raise_limits() {
		if ( function_exists( 'set_time_limit' ) && false === strpos( (string) ini_get( 'disable_functions' ), 'set_time_limit' ) ) {
			@set_time_limit( 0 ); // phpcs:ignore
		}
		if ( function_exists( 'wp_raise_memory_limit' ) ) {
			wp_raise_memory_limit( 'admin' );
		}
		ignore_user_abort( true );
	}
}
