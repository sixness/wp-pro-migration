<?php
/**
 * Import job: upload (in chunks) -> prepare -> database into staging tables ->
 * search & replace -> extract files -> swap tables in.
 *
 * Nothing in the live database changes until the very last step, so a failed
 * or cancelled import leaves the current site's database intact.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Importer {

	public static function maintenance_flag() {
		return WPPM_Storage::backups_dir() . '/maintenance.flag';
	}

	/** Visitors see a 503 page while an import is running (admins can still browse). */
	public static function maybe_maintenance() {
		$flag = self::maintenance_flag();
		if ( ! is_file( $flag ) ) {
			return;
		}
		if ( filemtime( $flag ) < time() - HOUR_IN_SECONDS ) {
			@unlink( $flag ); // phpcs:ignore
			return;
		}
		if ( current_user_can( 'manage_options' ) ) {
			return;
		}
		wp_die(
			esc_html__( 'This site is being updated. Please check back in a few minutes.', 'wp-pro-migration' ),
			esc_html__( 'Maintenance', 'wp-pro-migration' ),
			array( 'response' => 503 )
		);
	}

	/**
	 * @param string $source 'upload' or 'backup'.
	 * @param array  $args   upload: size, filename. backup: name. Both: replace (text, "old|new" per line).
	 */
	public static function start( $source, array $args ) {
		if ( is_multisite() ) {
			return new WP_Error( 'wppm_ms', __( 'Multisite is not supported yet.', 'wp-pro-migration' ) );
		}
		if ( ! class_exists( 'ZipArchive' ) ) {
			return new WP_Error( 'wppm_zip', __( 'The PHP zip extension (ZipArchive) is required to import. Ask your host to enable it.', 'wp-pro-migration' ) );
		}
		$state = array(
			'source'  => $source,
			'custom'  => self::parse_custom_pairs( isset( $args['replace'] ) ? $args['replace'] : '' ),
			'message' => __( 'Starting…', 'wp-pro-migration' ),
		);
		if ( 'file' === $source && defined( 'WP_CLI' ) && WP_CLI ) {
			$path = isset( $args['path'] ) ? realpath( $args['path'] ) : false;
			if ( ! $path || ! is_file( $path ) ) {
				return new WP_Error( 'wppm_nofile', __( 'Backup file not found.', 'wp-pro-migration' ) );
			}
			$state['zip']  = $path;
			$state['step'] = 'prepare';
		} elseif ( 'backup' === $source ) {
			$path = WPPM_Storage::backup_path( isset( $args['name'] ) ? $args['name'] : '' );
			if ( ! $path ) {
				return new WP_Error( 'wppm_nofile', __( 'Backup file not found.', 'wp-pro-migration' ) );
			}
			$state['zip']  = $path;
			$state['step'] = 'prepare';
		} else {
			$size = isset( $args['size'] ) ? (float) $args['size'] : 0;
			if ( $size <= 0 ) {
				return new WP_Error( 'wppm_size', __( 'Empty file.', 'wp-pro-migration' ) );
			}
			$free = function_exists( 'disk_free_space' ) ? @disk_free_space( WP_CONTENT_DIR ) : false; // phpcs:ignore
			if ( $free && $free < $size * 2.2 ) {
				/* translators: %s: needed space */
				return new WP_Error( 'wppm_space', sprintf( __( 'Not enough disk space. About %s free space is needed.', 'wp-pro-migration' ), size_format( $size * 2.2, 1 ) ) );
			}
			$state['upload_size'] = $size;
			$state['step']        = 'upload';
		}
		$job = WPPM_Job::create( 'import', $state );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		if ( 'upload' === $source ) {
			$job->state['zip'] = $job->path( 'upload.zip' );
			touch( $job->state['zip'] );
			$job->save();
		}
		return $job;
	}

	/** Lines like "old text|new text" or "old text => new text". */
	private static function parse_custom_pairs( $text ) {
		$out = array();
		foreach ( preg_split( '/[\r\n]+/', (string) $text ) as $line ) {
			$parts = preg_split( '/\s*(?:\|| => )\s*/', trim( $line ), 2 );
			if ( 2 === count( $parts ) && '' !== $parts[0] ) {
				$out[ $parts[0] ] = $parts[1];
			}
		}
		return $out;
	}

	/** Appends one uploaded chunk. */
	public static function receive_chunk( WPPM_Job $job, $offset, $tmp_file ) {
		$s = &$job->state;
		if ( 'upload' !== $s['step'] ) {
			throw new RuntimeException( 'This job is not waiting for an upload.' );
		}
		clearstatcache( true, $s['zip'] );
		$have = (float) WPPM_Storage::filesize( $s['zip'] );
		if ( (float) $offset !== $have ) {
			// Out of sync (e.g. a retried chunk): tell the browser where to continue.
			return array( 'resume' => $have );
		}
		$in  = fopen( $tmp_file, 'rb' ); // phpcs:ignore
		$out = fopen( $s['zip'], 'ab' ); // phpcs:ignore
		if ( ! $in || ! $out ) {
			throw new RuntimeException( 'Cannot store the uploaded chunk.' );
		}
		stream_copy_to_stream( $in, $out );
		fclose( $in );
		fclose( $out );
		clearstatcache( true, $s['zip'] );
		$have          = (float) WPPM_Storage::filesize( $s['zip'] );
		$s['progress'] = (int) floor( 20 * min( 1, $have / max( 1, $s['upload_size'] ) ) );
		/* translators: 1: uploaded, 2: total */
		$s['message'] = sprintf( __( 'Uploading: %1$s of %2$s', 'wp-pro-migration' ), size_format( $have, 1 ), size_format( $s['upload_size'], 1 ) );
		if ( $have >= $s['upload_size'] ) {
			$s['step']    = 'prepare';
			$s['message'] = __( 'Upload complete. Checking the backup…', 'wp-pro-migration' );
		}
		$job->save();
		return array( 'resume' => $have );
	}

	public static function step( WPPM_Job $job ) {
		$deadline = microtime( true ) + WPPM_Job::time_budget();
		switch ( $job->state['step'] ) {
			case 'prepare':
				self::step_prepare( $job );
				break;
			case 'db':
				self::step_db( $job, $deadline );
				break;
			case 'replace':
				self::step_replace( $job, $deadline );
				break;
			case 'files':
				self::step_files( $job, $deadline );
				break;
			case 'finalize':
				self::step_finalize( $job );
				break;
		}
		if ( 'done' !== $job->state['step'] ) {
			$job->save();
		}
	}

	private static function open_zip( $path ) {
		$zip = new ZipArchive();
		$res = $zip->open( $path );
		if ( true !== $res ) {
			/* translators: %s: error code */
			throw new RuntimeException( sprintf( __( 'This file is not a valid zip archive (error %s). It may be incomplete — try uploading it again.', 'wp-pro-migration' ), $res ) );
		}
		return $zip;
	}

	private static function step_prepare( WPPM_Job $job ) {
		global $wpdb;
		$s   = &$job->state;
		$zip = self::open_zip( $s['zip'] );
		$pkg = json_decode( (string) $zip->getFromName( 'package.json' ), true );
		if ( ! is_array( $pkg ) || ! isset( $pkg['generator'] ) || 'wp-pro-migration' !== $pkg['generator'] ) {
			$zip->close();
			throw new RuntimeException( __( 'This zip was not created by WP Pro Migration (package.json is missing).', 'wp-pro-migration' ) );
		}
		if ( (int) $pkg['format'] > WPPM_FORMAT ) {
			$zip->close();
			throw new RuntimeException( __( 'This backup was made by a newer version of WP Pro Migration. Please update the plugin first.', 'wp-pro-migration' ) );
		}

		$has_db = ! empty( $pkg['database'] ) && false !== $zip->locateName( 'database.sql' );
		if ( $has_db ) {
			$in  = $zip->getStream( 'database.sql' );
			$out = fopen( $job->path( 'database.sql' ), 'wb' ); // phpcs:ignore
			if ( ! $in || ! $out ) {
				throw new RuntimeException( 'Cannot extract database.sql' );
			}
			stream_copy_to_stream( $in, $out );
			fclose( $in );
			fclose( $out );
		}
		$s['entries'] = $zip->numFiles;
		$zip->close();

		// What to replace: source site -> this site.
		$pairs = WPPM_Search_Replace::build_pairs(
			array(
				array( $pkg['siteurl'], site_url() ),
				array( $pkg['home'], home_url() ),
			),
			array(
				array( $pkg['content_dir'], untrailingslashit( WP_CONTENT_DIR ) ),
				array( $pkg['abspath'], untrailingslashit( ABSPATH ) ),
			)
		);
		$s['pairs']      = array_merge( $pairs, $s['custom'] );
		$s['pkg']        = $pkg;
		$s['has_db']     = $has_db;
		$s['new_prefix'] = $wpdb->prefix;
		$s['keep']       = array(
			'plugin'  => WPPM_BASENAME,
			'options' => array(),
		);
		// This site's own cloud connections and schedule stay as they are after the import.
		foreach ( WPPM_Settings::preserved_options() as $opt_name ) {
			$raw = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $opt_name ) ); // phpcs:ignore
			if ( null !== $raw ) {
				$s['keep']['options'][ $opt_name ] = $raw;
			}
		}

		file_put_contents( self::maintenance_flag(), (string) time() ); // phpcs:ignore

		if ( $has_db ) {
			WPPM_DB::drop_temp_tables();
			$s['collation'] = WPPM_DB::supported_collations();
			$s['db_pos']    = 0;
			$s['db_size']   = WPPM_Storage::filesize( $job->path( 'database.sql' ) );
			$s['step']      = 'db';
		} else {
			$s['i']    = 0;
			$s['step'] = 'files';
		}
		$s['progress'] = 22;
		/* translators: %s: source site address */
		$s['message'] = sprintf( __( 'Backup of %s found. Importing…', 'wp-pro-migration' ), $pkg['home'] );
		$job->log( 'Import from ' . $pkg['home'] . ' (' . $pkg['created'] . ')' );
	}

	private static function step_db( WPPM_Job $job, $deadline ) {
		$s  = &$job->state;
		$fh = fopen( $job->path( 'database.sql' ), 'rb' ); // phpcs:ignore
		fseek( $fh, (int) $s['db_pos'] );
		WPPM_DB::session_setup();
		while ( microtime( true ) < $deadline ) {
			$line = fgets( $fh );
			if ( false === $line ) {
				break;
			}
			WPPM_DB::run_dump_statement( $line, $s['collation'] );
			$s['db_pos'] = ftell( $fh );
		}
		$done = feof( $fh ) || $s['db_pos'] >= $s['db_size'];
		fclose( $fh );
		$s['progress'] = 22 + (int) floor( 33 * min( 1, $s['db_pos'] / max( 1, $s['db_size'] ) ) );
		/* translators: %d: percent */
		$s['message'] = sprintf( __( 'Importing database: %d%%', 'wp-pro-migration' ), (int) floor( 100 * min( 1, $s['db_pos'] / max( 1, $s['db_size'] ) ) ) );
		if ( $done ) {
			$s['tables']  = WPPM_DB::temp_tables();
			$s['t']       = 0;
			$s['cursor']  = self::new_cursor();
			$s['changed'] = 0;
			$s['step']    = 'replace';
			$s['message'] = __( 'Updating URLs and paths…', 'wp-pro-migration' );
			$job->log( 'Database imported into ' . count( $s['tables'] ) . ' staging tables.' );
		}
	}

	private static function new_cursor() {
		return array(
			'last'    => null,
			'offset'  => 0,
			'changed' => 0,
		);
	}

	private static function step_replace( WPPM_Job $job, $deadline ) {
		$s  = &$job->state;
		$sr = new WPPM_Search_Replace( $s['pairs'] );
		if ( ! $sr->is_empty() ) {
			while ( $s['t'] < count( $s['tables'] ) && microtime( true ) < $deadline ) {
				$table = $s['tables'][ $s['t'] ];
				if ( WPPM_DB::replace_in_table( $table, $sr, $s['cursor'], $deadline ) ) {
					$s['changed'] += $s['cursor']['changed'];
					$s['t']++;
					$s['cursor'] = self::new_cursor();
				}
			}
		} else {
			$s['t'] = count( $s['tables'] );
		}
		$total         = max( 1, count( $s['tables'] ) );
		$s['progress'] = 55 + (int) floor( 10 * $s['t'] / $total );
		/* translators: 1: table, 2: tables */
		$s['message'] = sprintf( __( 'Updating URLs and paths: table %1$d of %2$d', 'wp-pro-migration' ), min( $s['t'] + 1, $total ), $total );
		if ( $s['t'] >= count( $s['tables'] ) ) {
			WPPM_DB::fix_prefix_keys( $s['pkg']['prefix'], $s['new_prefix'] );
			$job->log( 'Search & replace changed ' . $s['changed'] . ' rows.' );
			$s['i']       = 0;
			$s['step']    = 'files';
			$s['message'] = __( 'Restoring files…', 'wp-pro-migration' );
		}
	}

	/** Paths (relative to wp-content) that an import must never overwrite. */
	private static function protected_paths() {
		return array(
			strtolower( WPPM_Storage::FOLDER ),
			strtolower( 'plugins/' . dirname( WPPM_BASENAME ) ),
			// Server-specific drop-ins: restoring another server's cache/DB drop-in can take the site down.
			'advanced-cache.php',
			'object-cache.php',
			'db.php',
		);
	}

	private static function step_files( WPPM_Job $job, $deadline ) {
		$s       = &$job->state;
		$zip     = self::open_zip( $s['zip'] );
		$root    = untrailingslashit( WP_CONTENT_DIR );
		$protect = self::protected_paths();
		$n       = $zip->numFiles;
		$first = true; // always make some progress, even on a slow request.
		while ( $s['i'] < $n && ( $first || microtime( true ) < $deadline ) ) {
			$first = false;
			$i     = $s['i']++;
			$name = $zip->getNameIndex( $i );
			if ( false === $name || 0 !== strpos( $name, 'wp-content/' ) || '/' === substr( $name, -1 ) ) {
				continue;
			}
			$rel = substr( $name, strlen( 'wp-content/' ) );
			if ( '' === $rel || false !== strpos( $rel, "\0" ) || preg_match( '#(^|/)\.\.(/|$)#', $rel ) || preg_match( '#^([a-z]:|/)#i', $rel ) ) {
				$job->log( 'Skipped unsafe path: ' . $name );
				continue;
			}
			$lower = strtolower( $rel );
			foreach ( $protect as $p ) {
				if ( $lower === $p || 0 === strpos( $lower, $p . '/' ) ) {
					continue 2;
				}
			}
			$target = $root . '/' . $rel;
			$dir    = dirname( $target );
			if ( ! is_dir( $dir ) && ! wp_mkdir_p( $dir ) ) {
				$job->log( 'Cannot create folder: ' . $dir );
				continue;
			}
			$from = isset( $s['foff'] ) ? (int) $s['foff'] : 0;
			$in   = $zip->getStream( $name );
			$out  = @fopen( $target, $from > 0 ? 'c+b' : 'wb' ); // phpcs:ignore
			if ( ! $in || ! $out ) {
				$job->log( 'Cannot write: ' . $rel );
				if ( $in ) {
					fclose( $in );
				}
				$s['foff'] = 0;
				continue;
			}
			$stat  = $zip->statIndex( $i );
			$total = $stat ? (int) $stat['size'] : -1;
			if ( $from > 0 ) {
				// Resume a large file: skip what earlier requests already wrote.
				ftruncate( $out, $from );
				fseek( $out, 0, SEEK_END );
				$skip = $from;
				while ( $skip > 0 ) {
					$chunk = stream_get_contents( $in, (int) min( 8388608, $skip ) );
					if ( false === $chunk || '' === $chunk ) {
						break;
					}
					$skip -= strlen( $chunk );
				}
			}
			$written  = $from;
			$finished = false;
			while ( true ) {
				$copied = (int) stream_copy_to_stream( $in, $out, 8388608 );
				$written += $copied;
				if ( 0 === $copied || ( $total >= 0 && $written >= $total ) ) {
					$finished = true;
					break;
				}
				if ( microtime( true ) >= $deadline ) {
					break;
				}
			}
			fclose( $in );
			fclose( $out );
			if ( ! $finished ) {
				$s['foff'] = $written; // continue this file on the next request.
				$s['i']    = $i;
				break;
			}
			$s['foff'] = 0;
			if ( $stat && ! empty( $stat['mtime'] ) ) {
				@touch( $target, $stat['mtime'] ); // phpcs:ignore
			}
		}
		$zip->close();
		$s['progress'] = 65 + (int) floor( 30 * $s['i'] / max( 1, $n ) );
		/* translators: 1: done, 2: total */
		$s['message'] = sprintf( __( 'Restoring files: %1$s of %2$s', 'wp-pro-migration' ), number_format_i18n( $s['i'] ), number_format_i18n( $n ) );
		if ( $s['i'] >= $n ) {
			$s['step']    = 'finalize';
			$s['message'] = __( 'Switching to the imported database…', 'wp-pro-migration' );
		}
	}

	private static function step_finalize( WPPM_Job $job ) {
		global $wpdb;
		$s = &$job->state;

		if ( ! empty( $s['has_db'] ) ) {
			$swapped = WPPM_DB::swap_tables();
			$job->log( 'Swapped ' . $swapped . ' tables.' );

			// Keep this plugin active on the imported site, and let WordPress rebuild permalinks.
			$raw     = $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'active_plugins'" ); // phpcs:ignore
			$active  = is_serialized( $raw ) ? @unserialize( $raw, array( 'allowed_classes' => false ) ) : array(); // phpcs:ignore
			$active  = is_array( $active ) ? $active : array();
			if ( ! in_array( $s['keep']['plugin'], $active, true ) ) {
				$active[] = $s['keep']['plugin'];
				sort( $active );
				$value = serialize( array_values( $active ) ); // phpcs:ignore
				if ( null === $raw ) {
					$wpdb->insert( $wpdb->options, array( 'option_name' => 'active_plugins', 'option_value' => $value, 'autoload' => 'yes' ) );
				} else {
					$wpdb->update( $wpdb->options, array( 'option_value' => $value ), array( 'option_name' => 'active_plugins' ) );
				}
			}
			$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name = 'rewrite_rules'" ); // phpcs:ignore
			$names = array_merge( WPPM_Settings::preserved_options(), array( WPPM_Settings::BG_JOB ) );
			foreach ( $names as $opt_name ) {
				$wpdb->delete( $wpdb->options, array( 'option_name' => $opt_name ) );
			}
			foreach ( (array) $s['keep']['options'] as $opt_name => $raw ) {
				$wpdb->insert( $wpdb->options, array( 'option_name' => $opt_name, 'option_value' => $raw, 'autoload' => 'no' ) );
			}
			wp_cache_flush();
			wp_clear_scheduled_hook( WPPM_Scheduler::WATCHDOG );
			WPPM_Scheduler::reschedule();
		}

		@unlink( self::maintenance_flag() ); // phpcs:ignore
		$s['step']     = 'done';
		$s['progress'] = 100;
		$s['message']  = __( 'Import complete.', 'wp-pro-migration' );
		$s['result']   = array(
			'has_db' => ! empty( $s['has_db'] ),
			'login'  => wp_login_url(),
			'from'   => $s['pkg']['home'],
		);
		$job->log( 'Import finished.' );
		$job->delete(); // also removes an uploaded zip; backups in the list are kept.
	}

	/** Cancels a job and cleans up staging tables and the maintenance flag. */
	public static function cancel( WPPM_Job $job ) {
		if ( 'import' === $job->state['type'] ) {
			if ( in_array( $job->state['step'], array( 'db', 'replace', 'files', 'finalize', 'error' ), true ) ) {
				try {
					WPPM_DB::drop_temp_tables();
				} catch ( Exception $e ) {
					$job->log( $e->getMessage() );
				}
			}
			@unlink( self::maintenance_flag() ); // phpcs:ignore
		}
		$job->delete();
	}
}
