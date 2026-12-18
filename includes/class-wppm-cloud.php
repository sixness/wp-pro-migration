<?php
/**
 * Cloud destinations: registry, upload step for jobs, download (fetch) step, retention.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Cloud {

	private static $providers = null;

	/** @return WPPM_Provider[] */
	public static function providers() {
		if ( null === self::$providers ) {
			self::$providers = array(
				'gdrive'  => new WPPM_GDrive(),
				'dropbox' => new WPPM_Dropbox(),
			);
		}
		return self::$providers;
	}

	/** @return WPPM_Provider|null */
	public static function get( $id ) {
		$p = self::providers();
		return isset( $p[ $id ] ) ? $p[ $id ] : null;
	}

	/** @return string[] ids of connected providers */
	public static function connected() {
		$out = array();
		foreach ( self::providers() as $id => $p ) {
			if ( $p->is_connected() ) {
				$out[] = $id;
			}
		}
		return $out;
	}

	public static function filter_dests( $dests ) {
		return array_values( array_intersect( (array) $dests, self::connected() ) );
	}

	/** State that an export job (or a stand-alone upload job) needs for the cloud step. */
	public static function begin_upload( array &$s, $backup_name ) {
		$s['backup']  = $backup_name;
		$s['dest_i']  = 0;
		$s['up']      = array();
		$s['tries']   = 0;
		$s['uploads'] = array();
		$s['step']    = 'cloud';
	}

	/** A job that only uploads an existing backup. */
	public static function start_upload_job( $name, array $dests ) {
		if ( ! WPPM_Storage::backup_path( $name ) ) {
			return new WP_Error( 'wppm_nofile', __( 'Backup file not found.', 'wp-pro-migration' ) );
		}
		$dests = self::filter_dests( $dests );
		if ( ! $dests ) {
			return new WP_Error( 'wppm_nodest', __( 'No connected cloud storage.', 'wp-pro-migration' ) );
		}
		$state = array( 'dests' => $dests );
		self::begin_upload( $state, $name );
		$state['message'] = __( 'Starting upload…', 'wp-pro-migration' );
		return WPPM_Job::create( 'upload', $state );
	}

	/**
	 * Uploads the job's backup to each destination in turn. A destination that keeps
	 * failing is recorded and skipped, so one bad connection never blocks the others.
	 */
	public static function step_upload( WPPM_Job $job, $deadline ) {
		$s     = &$job->state;
		$dests = (array) $s['dests'];
		$path  = WPPM_Storage::backup_path( $s['backup'] );
		if ( ! $path ) {
			throw new RuntimeException( __( 'Backup file not found.', 'wp-pro-migration' ) );
		}
		$size = max( 1, (float) WPPM_Storage::filesize( $path ) );

		while ( $s['dest_i'] < count( $dests ) && microtime( true ) < $deadline ) {
			$id = $dests[ $s['dest_i'] ];
			$p  = self::get( $id );
			try {
				if ( ! $p || ! $p->is_connected() ) {
					throw new RuntimeException( sprintf( __( '%s is not connected.', 'wp-pro-migration' ), $p ? $p->label() : $id ) );
				}
				$done = $p->upload_step( $path, $s['backup'], $s['up'], $deadline );
				$s['tries'] = 0;
				if ( $done ) {
					$s['uploads'][ $id ] = array(
						'ok'    => true,
						'label' => $p->label(),
					);
					$job->log( 'Uploaded to ' . $p->label() );
					$s['dest_i']++;
					$s['up'] = array();
				}
			} catch ( Exception $e ) {
				$s['tries']++;
				$job->log( 'Upload error (' . $id . '): ' . $e->getMessage() );
				if ( $s['tries'] >= 4 ) {
					$s['uploads'][ $id ] = array(
						'ok'    => false,
						'label' => $p ? $p->label() : $id,
						'error' => $e->getMessage(),
					);
					$s['dest_i']++;
					$s['up']    = array();
					$s['tries'] = 0;
				} else {
					if ( 'gdrive' === $id && ! empty( $s['up']['session'] ) ) {
						$s['up']['verify'] = true;
					}
					break; // try again on the next request.
				}
			}
		}

		$done_dests = $s['dest_i'];
		$fraction   = $done_dests < count( $dests ) ? min( 1, ( isset( $s['up']['offset'] ) ? $s['up']['offset'] : 0 ) / $size ) : 0;
		$s['progress'] = 'export' === $s['type'] ? 98 : (int) floor( 100 * ( $done_dests + $fraction ) / max( 1, count( $dests ) ) );
		if ( $done_dests < count( $dests ) ) {
			$p            = self::get( $dests[ $done_dests ] );
			/* translators: 1: provider, 2: percent */
			$s['message'] = sprintf( __( 'Uploading to %1$s: %2$d%%', 'wp-pro-migration' ), $p ? $p->label() : '', (int) floor( 100 * $fraction ) );
			return;
		}

		// All destinations handled.
		if ( ! empty( $s['auto'] ) ) {
			self::apply_retention( $job );
		}
		$errors = array();
		foreach ( $s['uploads'] as $u ) {
			if ( empty( $u['ok'] ) ) {
				$errors[] = $u['label'] . ': ' . $u['error'];
			}
		}
		$local_exists  = (bool) WPPM_Storage::backup_path( $s['backup'] );
		$s['step']     = 'done';
		$s['progress'] = 100;
		$s['message']  = $errors ? __( 'Backup finished with upload errors.', 'wp-pro-migration' ) : __( 'Backup uploaded.', 'wp-pro-migration' );
		$s['result']   = array(
			'name'     => $s['backup'],
			'size'     => size_format( $size, 1 ),
			'download' => $local_exists ? WPPM_Admin::download_url( $s['backup'] ) : '',
			'uploads'  => $s['uploads'],
			'errors'   => $errors,
		);
		$job->delete();
	}

	/** Retention only ever touches backups made by the schedule (their names contain "-auto-"). */
	public static function is_auto( $item ) {
		return false !== strpos( $item['name'], '-auto-' );
	}

	/** Keeps only the newest N backups locally and on each cloud destination. */
	public static function apply_retention( WPPM_Job $job ) {
		$sch = WPPM_Settings::schedule();
		$s   = $job->state;

		$all_ok = ! empty( $s['uploads'] );
		foreach ( (array) $s['uploads'] as $u ) {
			$all_ok = $all_ok && ! empty( $u['ok'] );
		}
		if ( $sch['delete_local'] && $all_ok ) {
			$path = WPPM_Storage::backup_path( $s['backup'] );
			if ( $path ) {
				@unlink( $path ); // phpcs:ignore
				$job->log( 'Deleted local copy after upload.' );
			}
		}

		$keep_local = (int) $sch['keep_local'];
		if ( $keep_local > 0 ) {
			$local = array_values( array_filter( WPPM_Storage::list_backups(), array( __CLASS__, 'is_auto' ) ) );
			foreach ( array_slice( $local, $keep_local ) as $old ) {
				$path = WPPM_Storage::backup_path( $old['name'] );
				if ( $path ) {
					@unlink( $path ); // phpcs:ignore
					$job->log( 'Retention: deleted local ' . $old['name'] );
				}
			}
		}

		$keep_remote = (int) $sch['keep_remote'];
		if ( $keep_remote > 0 ) {
			foreach ( (array) $s['uploads'] as $id => $u ) {
				if ( empty( $u['ok'] ) ) {
					continue;
				}
				try {
					$p     = self::get( $id );
					$files = array_values( array_filter( $p->list_files(), array( __CLASS__, 'is_auto' ) ) );
					foreach ( array_slice( $files, $keep_remote ) as $old ) {
						$p->delete_file( $old['id'] );
						$job->log( 'Retention: deleted ' . $old['name'] . ' on ' . $p->label() );
					}
				} catch ( Exception $e ) {
					$job->log( 'Retention error (' . $id . '): ' . $e->getMessage() );
				}
			}
		}
	}

	/* ------------------------------------------------------------------ */
	/* Fetch: copy a cloud backup to this server's Backups list            */
	/* ------------------------------------------------------------------ */

	public static function start_fetch_job( $provider, $id, $name, $size ) {
		$p = self::get( $provider );
		if ( ! $p || ! $p->is_connected() ) {
			return new WP_Error( 'wppm_nodest', __( 'This cloud storage is not connected.', 'wp-pro-migration' ) );
		}
		$name = sanitize_file_name( $name );
		if ( ! WPPM_Storage::is_valid_backup_name( $name ) ) {
			$name = 'cloud-backup-' . gmdate( 'Ymd-His' ) . '.zip';
		}
		return WPPM_Job::create(
			'fetch',
			array(
				'provider' => $provider,
				'remote'   => (string) $id,
				'name'     => $name,
				'size'     => (int) $size,
				'offset'   => 0,
				'tries'    => 0,
				'step'     => 'fetch',
				'message'  => __( 'Starting download…', 'wp-pro-migration' ),
			)
		);
	}

	public static function step_fetch( WPPM_Job $job, $deadline ) {
		$s     = &$job->state;
		$p     = self::get( $s['provider'] );
		$file  = $job->path( 'fetch.zip' );
		$chunk = WPPM_Provider::chunk_size();

		// Resume exactly where the saved state says.
		$fh = fopen( $file, 'c+b' ); // phpcs:ignore
		ftruncate( $fh, (int) $s['offset'] );
		fseek( $fh, 0, SEEK_END );
		while ( $s['offset'] < $s['size'] && microtime( true ) < $deadline ) {
			$to = min( $s['offset'] + $chunk, $s['size'] ) - 1;
			try {
				$data = $p->download_range( $s['remote'], $s['offset'], $to );
				$s['tries'] = 0;
			} catch ( Exception $e ) {
				if ( ++$s['tries'] >= 4 ) {
					fclose( $fh );
					throw $e;
				}
				$job->log( 'Download retry: ' . $e->getMessage() );
				break;
			}
			if ( '' === $data ) {
				break;
			}
			fwrite( $fh, $data );
			$s['offset'] += strlen( $data );
		}
		fclose( $fh );

		$s['progress'] = (int) floor( 100 * $s['offset'] / max( 1, $s['size'] ) );
		/* translators: 1: done, 2: total */
		$s['message'] = sprintf( __( 'Downloading from %1$s: %2$s of %3$s', 'wp-pro-migration' ), $p->label(), size_format( $s['offset'], 1 ), size_format( $s['size'], 1 ) );
		if ( $s['offset'] >= $s['size'] ) {
			$name = $s['name'];
			$base = substr( $name, 0, -4 );
			$i    = 1;
			while ( file_exists( WPPM_Storage::backups_dir() . '/' . $name ) ) {
				$name = $base . '-' . ( $i++ ) . '.zip';
			}
			if ( ! rename( $file, WPPM_Storage::backups_dir() . '/' . $name ) ) {
				throw new RuntimeException( 'Cannot move the downloaded file into the Backups folder.' );
			}
			$s['step']     = 'done';
			$s['progress'] = 100;
			$s['message']  = __( 'Copied to this server. You can restore it from the Backups tab.', 'wp-pro-migration' );
			$s['result']   = array(
				'name'     => $name,
				'size'     => size_format( $s['size'], 1 ),
				'download' => WPPM_Admin::download_url( $name ),
			);
			$job->delete();
		}
	}
}
