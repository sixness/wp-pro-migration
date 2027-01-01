<?php
/**
 * Export job: database dump -> file scan -> zip -> finished backup.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Exporter {

	/** Folders (relative to wp-content) that are never exported. */
	public static function default_excludes() {
		$own = 'plugins/' . dirname( WPPM_BASENAME );
		return apply_filters(
			'wppm_export_excludes',
			array(
				WPPM_Storage::FOLDER,
				$own,
				'cache',
				'upgrade',
				'upgrade-temp-backup',
				'ai1wm-backups',
				'updraft',
				'backups-dup-lite',
				'backups-dup-pro',
				'wpvividbackups',
				'backup-db',
				'backupwordpress',
				'et-cache',
				'wflogs',
				'litespeed',
				'w3tc-config',
				'uploads/wpo-cache',
				'uploads/backup-guard',
				'uploads/cache',
				// Drop-ins belong to the server they were made on (caching, custom DB layers).
				'advanced-cache.php',
				'object-cache.php',
				'db.php',
				'maintenance.php',
				WPPM_Maintenance::PUBLIC,
			)
		);
	}

	public static function start( array $opt ) {
		if ( is_multisite() ) {
			return new WP_Error( 'wppm_ms', __( 'Multisite is not supported yet.', 'wp-pro-migration' ) );
		}
		$clean = array(
			'no_database'   => ! empty( $opt['no_database'] ),
			'no_media'      => ! empty( $opt['no_media'] ),
			'no_themes'     => ! empty( $opt['no_themes'] ),
			'no_plugins'    => ! empty( $opt['no_plugins'] ),
			'no_revisions'  => ! empty( $opt['no_revisions'] ),
			'no_spam'       => ! empty( $opt['no_spam'] ),
			'no_transients' => ! isset( $opt['no_transients'] ) || ! empty( $opt['no_transients'] ),
			'exclude'       => array(),
		);
		if ( ! empty( $opt['exclude'] ) ) {
			foreach ( preg_split( '/[\r\n]+/', (string) $opt['exclude'] ) as $line ) {
				$line = trim( str_replace( '\\', '/', $line ), "/ \t" );
				if ( '' !== $line && false === strpos( $line, '..' ) ) {
					$clean['exclude'][] = $line;
				}
			}
		}
		$job = WPPM_Job::create(
			'export',
			array(
				'opt'     => $clean,
				'dests'   => WPPM_Cloud::filter_dests( isset( $opt['dests'] ) ? $opt['dests'] : array() ),
				'auto'    => ! empty( $opt['auto'] ),
				'step'    => $clean['no_database'] ? 'scan' : 'db',
				'tables'  => $clean['no_database'] ? array() : WPPM_DB::site_tables(),
				't'       => 0,
				'cursor'  => self::new_cursor(),
				'message' => __( 'Starting…', 'wp-pro-migration' ),
			)
		);
		if ( ! is_wp_error( $job ) ) {
			$job->log( 'Export started.' );
		}
		return $job;
	}

	private static function new_cursor() {
		return array(
			'started' => false,
			'last'    => null,
			'offset'  => 0,
			'rows'    => 0,
		);
	}

	/** Runs one slice of work. */
	public static function step( WPPM_Job $job ) {
		$deadline = microtime( true ) + WPPM_Job::time_budget();
		switch ( $job->state['step'] ) {
			case 'db':
				self::step_db( $job, $deadline );
				break;
			case 'scan':
				self::step_scan( $job );
				break;
			case 'archive':
				self::step_archive( $job, $deadline );
				break;
			case 'finalize':
				self::step_finalize( $job );
				break;
			case 'cloud':
				WPPM_Cloud::step_upload( $job, $deadline );
				break;
		}
		if ( 'done' !== $job->state['step'] ) {
			$job->save();
		}
	}

	private static function step_db( WPPM_Job $job, $deadline ) {
		$s      = &$job->state;
		$tables = $s['tables'];
		$fh     = fopen( $job->path( 'database.sql' ), 'c+b' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new RuntimeException( 'Cannot write database.sql' );
		}
		// Drop anything written by a slice that failed before its state was saved (safe retry).
		ftruncate( $fh, isset( $s['sql_bytes'] ) ? (int) $s['sql_bytes'] : 0 );
		fseek( $fh, 0, SEEK_END );
		WPPM_DB::session_setup();
		while ( $s['t'] < count( $tables ) && microtime( true ) < $deadline ) {
			$table = $tables[ $s['t'] ];
			if ( ! $s['cursor']['started'] ) {
				WPPM_DB::write_structure( $fh, $table );
				$s['cursor']['started'] = true;
			}
			if ( WPPM_DB::dump_rows( $fh, $table, $s['cursor'], $s['opt'], $deadline ) ) {
				$job->log( sprintf( 'Table %s: %d rows', $table, $s['cursor']['rows'] ) );
				$s['t']++;
				$s['cursor'] = self::new_cursor();
			}
		}
		fflush( $fh );
		$s['sql_bytes'] = ftell( $fh );
		fclose( $fh );
		$total         = max( 1, count( $tables ) );
		$s['progress'] = (int) floor( 30 * $s['t'] / $total );
		/* translators: 1: done tables, 2: all tables */
		$s['message'] = sprintf( __( 'Exporting database: table %1$d of %2$d', 'wp-pro-migration' ), min( $s['t'] + 1, $total ), $total );
		if ( $s['t'] >= count( $tables ) ) {
			$s['step']    = 'scan';
			$s['message'] = __( 'Database exported. Listing files…', 'wp-pro-migration' );
		}
	}

	private static function step_scan( WPPM_Job $job ) {
		$s        = &$job->state;
		$opt      = $s['opt'];
		$excludes = array_merge( self::default_excludes(), $opt['exclude'] );
		if ( $opt['no_media'] ) {
			$excludes[] = 'uploads';
		}
		if ( $opt['no_themes'] ) {
			$excludes[] = 'themes';
		}
		if ( $opt['no_plugins'] ) {
			$excludes[] = 'plugins';
		}
		$excludes = array_map( 'strtolower', $excludes );

		$root  = untrailingslashit( str_replace( '\\', '/', WP_CONTENT_DIR ) );
		$list  = fopen( $job->path( 'files.txt' ), 'wb' ); // phpcs:ignore
		$count = 0;
		$bytes = 0;

		$dir_it = new RecursiveDirectoryIterator( $root, FilesystemIterator::SKIP_DOTS | FilesystemIterator::UNIX_PATHS );
		$filter = new RecursiveCallbackFilterIterator(
			$dir_it,
			function ( $file ) use ( $root, $excludes ) {
				$rel = strtolower( ltrim( substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) ), '/' ) );
				if ( $file->isLink() ) {
					return false;
				}
				foreach ( $excludes as $ex ) {
					if ( $rel === $ex || 0 === strpos( $rel, $ex . '/' ) ) {
						return false;
					}
				}
				return true;
			}
		);
		$it = new RecursiveIteratorIterator( $filter, RecursiveIteratorIterator::LEAVES_ONLY, RecursiveIteratorIterator::CATCH_GET_CHILD );
		foreach ( $it as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$rel = ltrim( substr( str_replace( '\\', '/', $file->getPathname() ), strlen( $root ) ), '/' );
			if ( false !== strpos( $rel, "\n" ) || false !== strpos( $rel, "\t" ) ) {
				continue;
			}
			$size = (float) $file->getSize();
			fwrite( $list, $rel . "\t" . $size . "\n" );
			$count++;
			$bytes += $size;
		}
		fclose( $list );

		global $wpdb;
		$package = array(
			'generator'      => 'wp-pro-migration',
			'format'         => WPPM_FORMAT,
			'plugin_version' => WPPM_VERSION,
			'created'        => gmdate( 'c' ),
			'siteurl'        => site_url(),
			'home'           => home_url(),
			'abspath'        => untrailingslashit( ABSPATH ),
			'content_dir'    => untrailingslashit( WP_CONTENT_DIR ),
			'prefix'         => $wpdb->prefix,
			'wp_version'     => get_bloginfo( 'version' ),
			'php_version'    => PHP_VERSION,
			'mysql_version'  => $wpdb->db_version(),
			'db_charset'     => $wpdb->charset,
			'multisite'      => is_multisite(),
			'database'       => ! $opt['no_database'],
			'tables'         => count( $s['tables'] ),
			'files'          => $count,
			'bytes'          => $bytes,
			'options'        => $opt,
		);
		file_put_contents( $job->path( 'package.json' ), wp_json_encode( $package, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ) ); // phpcs:ignore

		$s['files_total'] = $count;
		$s['bytes_total'] = $bytes;
		$s['files_done']  = 0;
		$s['bytes_done']  = 0;
		$s['list_pos']    = 0;
		$s['meta_added']  = false;
		$s['step']        = 'archive';
		$s['progress']    = 32;
		/* translators: 1: number of files, 2: size */
		$s['message'] = sprintf( __( 'Found %1$s files (%2$s). Creating the zip…', 'wp-pro-migration' ), number_format_i18n( $count ), size_format( $bytes, 1 ) );
		$job->log( sprintf( 'Scan: %d files, %s', $count, size_format( $bytes, 1 ) ) );
	}

	/** Files at least this big are added over several requests, so no single request runs too long. */
	public static function big_file_bytes() {
		return (int) apply_filters( 'wppm_big_file_bytes', 32 * MB_IN_BYTES );
	}

	private static function step_archive( WPPM_Job $job, $deadline ) {
		$s = &$job->state;
		self::rollback_partial( $job );
		$zip    = new WPPM_Zip_Writer( $job->path( 'archive.zip' ), $job->path( 'cd.jsonl' ) );
		$resume = WPPM_Zip_Writer::can_resume();
		$big    = self::big_file_bytes();
		if ( empty( $s['meta_added'] ) ) {
			$zip->add_string( 'package.json', (string) file_get_contents( $job->path( 'package.json' ) ) ); // phpcs:ignore
			if ( is_file( $job->path( 'database.sql' ) ) ) {
				if ( $resume && WPPM_Storage::filesize( $job->path( 'database.sql' ) ) >= $big ) {
					$s['part'] = array( 'path' => $job->path( 'database.sql' ), 'name' => 'database.sql', 'count' => false );
				} else {
					$zip->add_file( $job->path( 'database.sql' ), 'database.sql' );
				}
			}
			$s['meta_added'] = true;
		}
		$root = untrailingslashit( WP_CONTENT_DIR );
		$list = fopen( $job->path( 'files.txt' ), 'rb' ); // phpcs:ignore
		fseek( $list, (int) $s['list_pos'] );
		while ( microtime( true ) < $deadline ) {
			// A large file in progress: carry on with it.
			if ( ! empty( $s['part'] ) ) {
				$part = $s['part'];
				$done = $zip->add_file_resumable( $part['path'], $part['name'], $part, $deadline );
				if ( false === $done ) {
					$s['part'] = $part;
					break;
				}
				if ( 'skip' === $done ) {
					$job->log( 'Skipped unreadable file: ' . $part['name'] );
				}
				if ( $part['count'] ) {
					$s['files_done']++;
					$s['bytes_done'] += isset( $part['read'] ) ? $part['read'] : 0;
				}
				$s['part'] = null;
				continue;
			}
			$line = fgets( $list );
			if ( false === $line ) {
				break;
			}
			$parts = explode( "\t", rtrim( $line, "\n" ) );
			$rel   = $parts[0];
			$size  = isset( $parts[1] ) ? (float) $parts[1] : 0;
			$s['list_pos'] = ftell( $list );
			if ( $resume && $size >= $big ) {
				$s['part'] = array( 'path' => $root . '/' . $rel, 'name' => 'wp-content/' . $rel, 'count' => true );
				continue;
			}
			$read = $zip->add_file( $root . '/' . $rel, 'wp-content/' . $rel );
			if ( false === $read ) {
				$job->log( 'Skipped unreadable file: ' . $rel );
				$read = 0;
			}
			$s['files_done']++;
			$s['bytes_done'] += $read;
		}
		$eof = empty( $s['part'] ) && ( feof( $list ) || false === fgets( $list ) );
		fclose( $list );
		$zip->close();
		clearstatcache();
		$s['zip_bytes'] = WPPM_Storage::filesize( $job->path( 'archive.zip' ) );
		$s['cd_bytes']  = WPPM_Storage::filesize( $job->path( 'cd.jsonl' ) );

		$total         = max( 1, $s['bytes_total'] );
		$partial       = ! empty( $s['part']['read'] ) ? $s['part']['read'] : 0;
		$s['progress'] = 32 + (int) floor( 66 * min( 1, ( $s['bytes_done'] + $partial ) / $total ) );
		/* translators: 1: files done, 2: all files */
		$s['message'] = sprintf( __( 'Adding files: %1$s of %2$s', 'wp-pro-migration' ), number_format_i18n( $s['files_done'] ), number_format_i18n( $s['files_total'] ) );
		if ( ! empty( $s['part']['size'] ) ) {
			/* translators: 1: file name, 2: done, 3: size */
			$s['message'] .= ' — ' . sprintf( __( '%1$s %2$s of %3$s', 'wp-pro-migration' ), basename( $s['part']['name'] ), size_format( $s['part']['read'], 1 ), size_format( $s['part']['size'], 1 ) );
		}
		if ( $eof ) {
			$s['step']    = 'finalize';
			$s['message'] = __( 'Finishing the zip…', 'wp-pro-migration' );
		}
	}

	/** Cuts the archive back to the last saved state, so a retried slice never duplicates entries. */
	private static function rollback_partial( WPPM_Job $job ) {
		$s = $job->state;
		foreach ( array( 'archive.zip' => 'zip_bytes', 'cd.jsonl' => 'cd_bytes' ) as $file => $key ) {
			$path = $job->path( $file );
			if ( isset( $s[ $key ] ) && is_file( $path ) ) {
				$fh = fopen( $path, 'c+b' ); // phpcs:ignore
				ftruncate( $fh, (int) $s[ $key ] );
				fclose( $fh );
			} elseif ( ! isset( $s[ $key ] ) && is_file( $path ) ) {
				@unlink( $path ); // phpcs:ignore
			}
		}
		clearstatcache();
	}

	private static function step_finalize( WPPM_Job $job ) {
		$s = &$job->state;
		self::rollback_partial( $job );
		$zip = new WPPM_Zip_Writer( $job->path( 'archive.zip' ), $job->path( 'cd.jsonl' ) );
		$zip->finalize( $job->path( 'cd.jsonl' ) );

		$name = WPPM_Storage::new_backup_name( ! empty( $s['auto'] ) );
		$dest = WPPM_Storage::backups_dir() . '/' . $name;
		if ( ! rename( $job->path( 'archive.zip' ), $dest ) ) {
			throw new RuntimeException( 'Cannot move the finished backup into ' . WPPM_Storage::backups_dir() );
		}
		$size = WPPM_Storage::filesize( $dest );
		$job->log( 'Export finished: ' . $name . ' (' . size_format( $size, 1 ) . ')' );

		@unlink( $job->path( 'database.sql' ) ); // phpcs:ignore -- free disk space early.
		@unlink( $job->path( 'files.txt' ) ); // phpcs:ignore

		if ( ! empty( $s['dests'] ) ) {
			WPPM_Cloud::begin_upload( $s, $name );
			$s['progress'] = 98;
			$s['message']  = __( 'Backup created. Uploading to cloud storage…', 'wp-pro-migration' );
			return;
		}
		if ( ! empty( $s['auto'] ) ) {
			$s['uploads'] = array();
			$s['backup']  = $name;
			WPPM_Cloud::apply_retention( $job );
		}
		$s['step']     = 'done';
		$s['progress'] = 100;
		$s['message']  = __( 'Backup is ready.', 'wp-pro-migration' );
		$s['result']   = array(
			'name'     => $name,
			'size'     => size_format( $size, 1 ),
			'download' => WPPM_Admin::download_url( $name ),
			'uploads'  => array(),
			'errors'   => array(),
		);
		$job->delete();
	}
}
