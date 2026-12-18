<?php
/**
 * Paths, protected storage folder and backup listing.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Storage {

	/** Folder (inside wp-content) that holds finished backups and running jobs. */
	const FOLDER = 'wppm-backups';

	public static function backups_dir() {
		return trailingslashit( WP_CONTENT_DIR ) . self::FOLDER;
	}

	public static function jobs_dir() {
		return self::backups_dir() . '/jobs';
	}

	/**
	 * Creates the storage folders and blocks direct web access to them.
	 * Backups are only ever served through the authenticated download handler.
	 */
	public static function ensure_dirs() {
		$dirs = array( self::backups_dir(), self::jobs_dir() );
		foreach ( $dirs as $dir ) {
			if ( ! is_dir( $dir ) ) {
				wp_mkdir_p( $dir );
			}
			self::protect( $dir );
		}
		return is_dir( self::jobs_dir() ) && wp_is_writable( self::jobs_dir() );
	}

	private static function protect( $dir ) {
		$files = array(
			'index.php'  => "<?php\n// Silence is golden.\n",
			'.htaccess'  => "# Apache 2.4\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n# Apache 2.2\n<IfModule !mod_authz_core.c>\nOrder deny,allow\nDeny from all\n</IfModule>\nOptions -Indexes\n",
			'web.config' => "<configuration><system.webServer><authorization><deny users=\"*\" /></authorization></system.webServer></configuration>\n",
		);
		foreach ( $files as $name => $body ) {
			$path = $dir . '/' . $name;
			if ( ! file_exists( $path ) ) {
				@file_put_contents( $path, $body ); // phpcs:ignore
			}
		}
	}

	/** Only plain file names of .zip files in the backups folder are accepted. */
	public static function is_valid_backup_name( $name ) {
		return is_string( $name ) && (bool) preg_match( '/^[A-Za-z0-9._-]+\.zip$/', $name ) && false === strpos( $name, '..' );
	}

	public static function backup_path( $name ) {
		if ( ! self::is_valid_backup_name( $name ) ) {
			return false;
		}
		$path = self::backups_dir() . '/' . $name;
		return is_file( $path ) ? $path : false;
	}

	/**
	 * @return array[] newest first: name, size, time, site (source URL when readable).
	 */
	public static function list_backups() {
		$out  = array();
		$glob = glob( self::backups_dir() . '/*.zip' );
		if ( ! $glob ) {
			return $out;
		}
		foreach ( $glob as $path ) {
			$name = basename( $path );
			if ( ! self::is_valid_backup_name( $name ) ) {
				continue;
			}
			$item = array(
				'name' => $name,
				'size' => (float) self::filesize( $path ),
				'time' => (int) filemtime( $path ),
				'site' => '',
			);
			$meta = self::read_package( $path );
			if ( $meta && ! empty( $meta['home'] ) ) {
				$item['site'] = $meta['home'];
			}
			$out[] = $item;
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);
		return $out;
	}

	/** Reads package.json from a backup archive, or false when it is not one of ours. */
	public static function read_package( $zip_path ) {
		if ( ! class_exists( 'ZipArchive' ) ) {
			return false;
		}
		$zip = new ZipArchive();
		if ( true !== $zip->open( $zip_path ) ) {
			return false;
		}
		$json = $zip->getFromName( 'package.json' );
		$zip->close();
		if ( false === $json ) {
			return false;
		}
		$data = json_decode( $json, true );
		return ( is_array( $data ) && isset( $data['generator'] ) && 'wp-pro-migration' === $data['generator'] ) ? $data : false;
	}

	/** filesize() that stays correct past 2 GB on 32-bit PHP where possible. */
	public static function filesize( $path ) {
		$size = @filesize( $path ); // phpcs:ignore
		if ( false === $size || $size < 0 ) {
			$fp = @fopen( $path, 'rb' ); // phpcs:ignore
			if ( $fp ) {
				fseek( $fp, 0, SEEK_END );
				$size = ftell( $fp );
				fclose( $fp );
			}
		}
		return $size ? $size : 0;
	}

	/** Builds the name of a new backup, e.g. example-com-20261218-131300-a1b2c3.zip */
	public static function new_backup_name( $auto = false ) {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$path = wp_parse_url( home_url(), PHP_URL_PATH );
		$slug = sanitize_title( $host . ( $path ? '-' . $path : '' ) );
		$slug = $slug ? $slug : 'site';
		return $slug . ( $auto ? '-auto' : '' ) . '-' . gmdate( 'Ymd-His' ) . '-' . strtolower( wp_generate_password( 6, false ) ) . '.zip';
	}

	/** Recursively removes a folder inside the jobs directory (never anything else). */
	public static function rrmdir( $dir ) {
		$real_jobs = realpath( self::jobs_dir() );
		$real      = realpath( $dir );
		if ( ! $real || ! $real_jobs || 0 !== strpos( $real, $real_jobs . DIRECTORY_SEPARATOR ) ) {
			return;
		}
		$it = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $real, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $it as $f ) {
			$f->isDir() && ! $f->isLink() ? @rmdir( $f->getPathname() ) : @unlink( $f->getPathname() ); // phpcs:ignore
		}
		@rmdir( $real ); // phpcs:ignore
	}

	/** Deletes abandoned job folders older than a day. */
	public static function cleanup_old_jobs() {
		$dirs = glob( self::jobs_dir() . '/*', GLOB_ONLYDIR );
		if ( ! $dirs ) {
			return;
		}
		foreach ( $dirs as $dir ) {
			if ( filemtime( $dir ) < time() - DAY_IN_SECONDS ) {
				self::rrmdir( $dir );
			}
		}
	}
}
