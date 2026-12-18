<?php
/**
 * Append-only, resumable ZIP writer (ZIP64 aware).
 *
 * ZipArchive rewrites the whole archive every time it is closed, which makes
 * adding files over many short requests very slow for big sites. This writer
 * only ever appends: each request opens the archive, appends some entries and
 * keeps their central-directory records in a side file. finalize() writes the
 * central directory at the end, producing a standard .zip that any unzip tool,
 * Windows, macOS or ZipArchive can open.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Zip_Writer {

	const MAX32 = 0xFFFFFFFF;

	/** Extensions that are already compressed: stored as-is to save CPU time. */
	private static $store_ext = array(
		'jpg', 'jpeg', 'png', 'gif', 'webp', 'avif', 'heic', 'ico',
		'mp4', 'm4v', 'mov', 'webm', 'mkv', 'avi', 'mp3', 'm4a', 'ogg', 'oga', 'wav', 'flac',
		'zip', 'gz', 'tgz', 'bz2', 'xz', '7z', 'rar', 'wpress', 'jar',
		'woff', 'woff2', 'pdf', 'docx', 'xlsx', 'pptx', 'odt', 'ods', 'epub',
	);

	private $zip_path;
	private $fp;
	private $cd;
	private $can_deflate;

	public function __construct( $zip_path, $cd_path ) {
		$this->zip_path    = $zip_path;
		$this->fp          = fopen( $zip_path, 'c+b' ); // phpcs:ignore
		$this->cd          = fopen( $cd_path, 'ab' ); // phpcs:ignore
		$this->can_deflate = function_exists( 'deflate_init' );
		if ( ! $this->fp || ! $this->cd ) {
			throw new RuntimeException( 'Cannot open the archive for writing: ' . $zip_path );
		}
		fseek( $this->fp, 0, SEEK_END );
	}

	public function close() {
		if ( $this->fp ) {
			fflush( $this->fp );
			fclose( $this->fp );
			$this->fp = null;
		}
		if ( $this->cd ) {
			fclose( $this->cd );
			$this->cd = null;
		}
	}

	public function size() {
		return ftell( $this->fp );
	}

	/**
	 * Adds a file from disk.
	 *
	 * @return int|false bytes read from the source, or false when it can't be read.
	 */
	public function add_file( $disk_path, $name ) {
		$src = @fopen( $disk_path, 'rb' ); // phpcs:ignore
		if ( ! $src ) {
			return false;
		}
		$size   = (float) @filesize( $disk_path ); // phpcs:ignore
		$mtime  = (int) @filemtime( $disk_path ); // phpcs:ignore
		$ext    = strtolower( pathinfo( $name, PATHINFO_EXTENSION ) );
		$method = ( $this->can_deflate && $size > 64 && ! in_array( $ext, self::$store_ext, true ) ) ? 8 : 0;
		$read   = $this->write_entry( $name, $method, $mtime, $size, $src );
		fclose( $src );
		return $read;
	}

	/** Adds an entry from a string. */
	public function add_string( $name, $data ) {
		$src = fopen( 'php://temp', 'w+b' );
		fwrite( $src, $data );
		rewind( $src );
		$read = $this->write_entry( $name, $this->can_deflate ? 8 : 0, time(), strlen( $data ), $src );
		fclose( $src );
		return $read;
	}

	/** True when a large file can be added over several requests (needs a serializable hash context, PHP 8+). */
	public static function can_resume() {
		return PHP_VERSION_ID >= 80000;
	}

	/**
	 * Adds a large file in pieces across requests (stored, not compressed).
	 * $p keeps the progress and must be saved in the job state between calls.
	 *
	 * @return bool|string true when finished, false when more remains, 'skip' if unreadable.
	 */
	public function add_file_resumable( $disk_path, $name, array &$p, $deadline ) {
		$name = ltrim( str_replace( '\\', '/', $name ), '/' );
		if ( empty( $p['started'] ) ) {
			if ( ! is_readable( $disk_path ) ) {
				return 'skip';
			}
			$p['size']   = (int) @filesize( $disk_path ); // phpcs:ignore
			$p['offset'] = ftell( $this->fp );
			$p['zip64']  = ( $p['size'] >= 0xFFFF0000 || $p['offset'] >= self::MAX32 );
			list( $p['dtime'], $p['ddate'] ) = self::dos_time( (int) @filemtime( $disk_path ) ); // phpcs:ignore
			$this->write_local_header( $name, 0, $p['dtime'], $p['ddate'], $p['zip64'] );
			$p['read']    = 0;
			$p['hash']    = base64_encode( serialize( hash_init( 'crc32b' ) ) );
			$p['started'] = true;
		}
		$hash = unserialize( base64_decode( $p['hash'] ) ); // phpcs:ignore -- our own HashContext.
		$src  = @fopen( $disk_path, 'rb' ); // phpcs:ignore
		if ( ! $src ) {
			throw new RuntimeException( 'Cannot read ' . $name );
		}
		fseek( $src, (int) $p['read'] );
		$eof = false;
		while ( microtime( true ) < $deadline ) {
			$buf = fread( $src, 4194304 );
			if ( false === $buf || '' === $buf ) {
				$eof = true;
				break;
			}
			fwrite( $this->fp, $buf );
			hash_update( $hash, $buf );
			$p['read'] += strlen( $buf );
		}
		fclose( $src );
		if ( ! $eof ) {
			$p['hash'] = base64_encode( serialize( $hash ) );
			return false;
		}
		$crc = unpack( 'N', hash_final( $hash, true ) );
		$this->finish_entry( $name, 0, $p['dtime'], $p['ddate'], $crc[1], $p['read'], $p['read'], $p['offset'], $p['zip64'] );
		return true;
	}

	private function write_local_header( $name, $method, $dtime, $ddate, $zip64 ) {
		$extra = $zip64 ? pack( 'vvPP', 0x0001, 16, 0, 0 ) : '';
		fwrite(
			$this->fp,
			pack( 'VvvvvvVVVvv', 0x04034b50, $zip64 ? 45 : 20, 0x0008 | 0x0800, $method, $dtime, $ddate, 0, $zip64 ? self::MAX32 : 0, $zip64 ? self::MAX32 : 0, strlen( $name ), strlen( $extra ) ) . $name . $extra
		);
	}

	private function finish_entry( $name, $method, $dtime, $ddate, $crc, $csize, $usize, $offset, $zip64 ) {
		if ( $zip64 ) {
			fwrite( $this->fp, pack( 'VVPP', 0x08074b50, $crc, $csize, $usize ) );
		} else {
			fwrite( $this->fp, pack( 'VVVV', 0x08074b50, $crc, $csize, $usize ) );
		}
		fwrite( $this->cd, wp_json_encode( array( $name, $method, $dtime, $ddate, $crc, $csize, $usize, $offset, $zip64 ? 1 : 0 ) ) . "\n" );
	}

	private function write_entry( $name, $method, $mtime, $size_hint, $src ) {
		$name   = ltrim( str_replace( '\\', '/', $name ), '/' );
		$offset = ftell( $this->fp );
		$zip64  = ( $size_hint >= 0xFFFF0000 || $offset >= self::MAX32 );
		list( $dtime, $ddate ) = self::dos_time( $mtime );
		$flags = 0x0008 | 0x0800; // data descriptor follows + UTF-8 file name

		$extra = $zip64 ? pack( 'vvPP', 0x0001, 16, 0, 0 ) : '';
		$head  = pack(
			'VvvvvvVVVvv',
			0x04034b50,
			$zip64 ? 45 : 20,
			$flags,
			$method,
			$dtime,
			$ddate,
			0,
			$zip64 ? self::MAX32 : 0,
			$zip64 ? self::MAX32 : 0,
			strlen( $name ),
			strlen( $extra )
		);
		fwrite( $this->fp, $head . $name . $extra );

		$hash  = hash_init( 'crc32b' );
		$ctx   = 8 === $method ? deflate_init( ZLIB_ENCODING_RAW, array( 'level' => 6 ) ) : null;
		$usize = 0;
		$csize = 0;
		while ( ! feof( $src ) ) {
			$buf = fread( $src, 1048576 );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			$usize += strlen( $buf );
			hash_update( $hash, $buf );
			$out = $ctx ? deflate_add( $ctx, $buf, ZLIB_NO_FLUSH ) : $buf;
			if ( '' !== $out ) {
				fwrite( $this->fp, $out );
				$csize += strlen( $out );
			}
		}
		if ( $ctx ) {
			$out = deflate_add( $ctx, '', ZLIB_FINISH );
			fwrite( $this->fp, $out );
			$csize += strlen( $out );
		}
		$crc = unpack( 'N', hash_final( $hash, true ) );
		$crc = $crc[1];

		if ( $zip64 ) {
			fwrite( $this->fp, pack( 'VVPP', 0x08074b50, $crc, $csize, $usize ) );
		} else {
			fwrite( $this->fp, pack( 'VVVV', 0x08074b50, $crc, $csize, $usize ) );
		}

		fwrite(
			$this->cd,
			wp_json_encode(
				array( $name, $method, $dtime, $ddate, $crc, $csize, $usize, $offset, $zip64 ? 1 : 0 )
			) . "\n"
		);
		return $usize;
	}

	/** Writes the central directory and end records. The writer is closed afterwards. */
	public function finalize( $cd_path ) {
		fclose( $this->cd );
		$this->cd = null;

		$cd_start = ftell( $this->fp );
		$count    = 0;
		$in       = fopen( $cd_path, 'rb' ); // phpcs:ignore
		while ( $in && ( $line = fgets( $in ) ) !== false ) { // phpcs:ignore
			$e = json_decode( $line, true );
			if ( ! is_array( $e ) ) {
				continue;
			}
			list( $name, $method, $dtime, $ddate, $crc, $csize, $usize, $offset, $zip64 ) = $e;
			$big_size = $zip64 || $csize >= self::MAX32 || $usize >= self::MAX32;
			$big_off  = $offset >= self::MAX32;
			$extra    = '';
			if ( $big_size || $big_off ) {
				$data = ( $big_size ? pack( 'PP', $usize, $csize ) : '' ) . ( $big_off ? pack( 'P', $offset ) : '' );
				$extra = pack( 'vv', 0x0001, strlen( $data ) ) . $data;
			}
			$need = ( $big_size || $big_off || $zip64 ) ? 45 : 20;
			fwrite(
				$this->fp,
				pack(
					'VvvvvvvVVVvvvvvVV',
					0x02014b50,
					( 3 << 8 ) | $need, // made by: UNIX
					$need,
					0x0008 | 0x0800,
					$method,
					$dtime,
					$ddate,
					$crc,
					$big_size ? self::MAX32 : $csize,
					$big_size ? self::MAX32 : $usize,
					strlen( $name ),
					strlen( $extra ),
					0,
					0,
					0,
					0x81A40000, // -rw-r--r--
					$big_off ? self::MAX32 : $offset
				) . $name . $extra
			);
			$count++;
		}
		if ( $in ) {
			fclose( $in );
		}
		$cd_end  = ftell( $this->fp );
		$cd_size = $cd_end - $cd_start;

		if ( $count >= 0xFFFF || $cd_size >= self::MAX32 || $cd_start >= self::MAX32 ) {
			// ZIP64 end of central directory record + locator.
			fwrite( $this->fp, pack( 'VPvvVVPPPP', 0x06064b50, 44, 45, 45, 0, 0, $count, $count, $cd_size, $cd_start ) );
			fwrite( $this->fp, pack( 'VVPV', 0x07064b50, 0, $cd_end, 1 ) );
			fwrite( $this->fp, pack( 'VvvvvVVv', 0x06054b50, 0, 0, 0xFFFF, 0xFFFF, self::MAX32, self::MAX32, 0 ) );
		} else {
			fwrite( $this->fp, pack( 'VvvvvVVv', 0x06054b50, 0, 0, $count, $count, $cd_size, $cd_start, 0 ) );
		}
		$this->close();
		return $count;
	}

	private static function dos_time( $ts ) {
		$ts = $ts > 315532800 ? $ts : 315532800; // DOS time starts in 1980.
		$d  = getdate( $ts );
		return array(
			( $d['hours'] << 11 ) | ( $d['minutes'] << 5 ) | ( $d['seconds'] >> 1 ),
			( ( $d['year'] - 1980 ) << 9 ) | ( $d['mon'] << 5 ) | $d['mday'],
		);
	}
}
