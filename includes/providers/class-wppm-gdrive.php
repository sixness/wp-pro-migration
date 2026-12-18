<?php
/**
 * Google Drive (scope drive.file: the plugin only sees files it created itself).
 */

defined( 'ABSPATH' ) || exit;

class WPPM_GDrive extends WPPM_Provider {

	const API    = 'https://www.googleapis.com/drive/v3';
	const UPLOAD = 'https://www.googleapis.com/upload/drive/v3/files';
	const TOKEN  = 'https://oauth2.googleapis.com/token';
	const SCOPE  = 'https://www.googleapis.com/auth/drive.file';

	public function id() {
		return 'gdrive';
	}

	public function label() {
		return 'Google Drive';
	}

	public function console_url() {
		return 'https://console.cloud.google.com/apis/credentials';
	}

	public function auth_url() {
		$s = $this->settings();
		return add_query_arg(
			array(
				'client_id'     => rawurlencode( $s['client_id'] ),
				'redirect_uri'  => rawurlencode( self::redirect_uri() ),
				'response_type' => 'code',
				'scope'         => rawurlencode( self::SCOPE ),
				'access_type'   => 'offline',
				'prompt'        => 'consent',
				'state'         => rawurlencode( $this->state() ),
			),
			'https://accounts.google.com/o/oauth2/v2/auth'
		);
	}

	public function exchange_code( $code ) {
		$s = $this->settings();
		list( $http, $body ) = $this->http(
			'POST',
			self::TOKEN,
			array(),
			array(
				'code'          => $code,
				'client_id'     => $s['client_id'],
				'client_secret' => $s['client_secret'],
				'redirect_uri'  => self::redirect_uri(),
				'grant_type'    => 'authorization_code',
			),
			false
		);
		$j = json_decode( $body, true );
		if ( 200 !== $http || empty( $j['refresh_token'] ) ) {
			$this->fail( 'sign-in', $http, $body );
		}
		$this->update(
			array(
				'refresh_token' => $j['refresh_token'],
				'folder_id'     => '',
			)
		);
		set_transient( 'wppm_token_gdrive', $j['access_token'], max( 60, (int) $j['expires_in'] - 120 ) );
		$account = '';
		try {
			list( $c, $b ) = $this->http( 'GET', self::API . '/about?fields=user(emailAddress)' );
			$a             = json_decode( $b, true );
			$account       = isset( $a['user']['emailAddress'] ) ? $a['user']['emailAddress'] : '';
		} catch ( Exception $e ) {
			$account = '';
		}
		$this->update( array( 'account' => $account ) );
	}

	protected function refresh_access_token() {
		$s = $this->settings();
		list( $http, $body ) = $this->http(
			'POST',
			self::TOKEN,
			array(),
			array(
				'client_id'     => $s['client_id'],
				'client_secret' => $s['client_secret'],
				'refresh_token' => $s['refresh_token'],
				'grant_type'    => 'refresh_token',
			),
			false
		);
		$j = json_decode( $body, true );
		if ( 200 !== $http || empty( $j['access_token'] ) ) {
			$this->fail( 'token refresh', $http, $body );
		}
		return array( $j['access_token'], isset( $j['expires_in'] ) ? $j['expires_in'] : 3600 );
	}

	public function revoke() {
		$s = $this->settings();
		if ( ! empty( $s['refresh_token'] ) ) {
			$this->http( 'POST', 'https://oauth2.googleapis.com/revoke', array(), array( 'token' => $s['refresh_token'] ), false, 15 );
		}
	}

	/** Finds or creates this site's folder. */
	private function folder_id() {
		$s = $this->settings();
		if ( ! empty( $s['folder_id'] ) ) {
			list( $c, $b ) = $this->http( 'GET', self::API . '/files/' . rawurlencode( $s['folder_id'] ) . '?fields=id,trashed' );
			$j = json_decode( $b, true );
			if ( 200 === $c && empty( $j['trashed'] ) ) {
				return $s['folder_id'];
			}
		}
		list( $c, $b ) = $this->http(
			'POST',
			self::API . '/files?fields=id',
			array( 'Content-Type' => 'application/json; charset=UTF-8' ),
			wp_json_encode(
				array(
					'name'     => $this->folder_name(),
					'mimeType' => 'application/vnd.google-apps.folder',
				)
			)
		);
		$j = json_decode( $b, true );
		if ( 200 !== $c || empty( $j['id'] ) ) {
			$this->fail( 'create folder', $c, $b );
		}
		$this->update( array( 'folder_id' => $j['id'] ) );
		return $j['id'];
	}

	public function upload_step( $path, $name, array &$st, $deadline ) {
		$size  = (int) WPPM_Storage::filesize( $path );
		$chunk = self::chunk_size();
		$chunk = max( 262144, $chunk - ( $chunk % 262144 ) ); // Drive needs multiples of 256 KB.

		if ( empty( $st['session'] ) ) {
			list( $c, $b, $h ) = $this->http(
				'POST',
				self::UPLOAD . '?uploadType=resumable&fields=id',
				array(
					'Content-Type'            => 'application/json; charset=UTF-8',
					'X-Upload-Content-Type'   => 'application/zip',
					'X-Upload-Content-Length' => (string) $size,
				),
				wp_json_encode(
					array(
						'name'    => $name,
						'parents' => array( $this->folder_id() ),
					)
				)
			);
			if ( 200 !== $c || empty( $h['location'] ) ) {
				$this->fail( 'upload start', $c, $b );
			}
			$st['session'] = is_array( $h['location'] ) ? $h['location'][0] : $h['location'];
			$st['offset']  = 0;
			$st['verify']  = false;
		}

		if ( ! empty( $st['verify'] ) ) {
			// After an error: ask Drive how much it already has.
			list( $c, $b, $h ) = $this->http( 'PUT', $st['session'], array( 'Content-Range' => 'bytes */' . $size ), '' );
			if ( 200 === $c || 201 === $c ) {
				$j            = json_decode( $b, true );
				$st['remote'] = isset( $j['id'] ) ? $j['id'] : '';
				return true;
			}
			if ( 404 === $c || 410 === $c ) {
				$st = array(); // session expired: start over.
				return false;
			}
			$st['offset'] = ( 308 === $c && ! empty( $h['range'] ) && preg_match( '/-(\d+)$/', $h['range'], $m ) ) ? (int) $m[1] + 1 : 0;
			$st['verify'] = false;
		}

		while ( microtime( true ) < $deadline ) {
			$len  = (int) min( $chunk, $size - $st['offset'] );
			$data = $len > 0 ? self::read_chunk( $path, $st['offset'], $len ) : '';
			$end  = $st['offset'] + strlen( $data ) - 1;
			$st['verify'] = true; // if this request dies, check status first next time.
			list( $c, $b, $h ) = $this->http(
				'PUT',
				$st['session'],
				array(
					'Content-Range' => $size > 0 ? 'bytes ' . $st['offset'] . '-' . $end . '/' . $size : 'bytes */0',
				),
				$data,
				true,
				300
			);
			if ( 200 === $c || 201 === $c ) {
				$j            = json_decode( $b, true );
				$st['remote'] = isset( $j['id'] ) ? $j['id'] : '';
				$st['offset'] = $size;
				$st['verify'] = false;
				return true;
			}
			if ( 308 !== $c ) {
				if ( 404 === $c || 410 === $c ) {
					$st = array();
					return false;
				}
				$this->fail( 'upload', $c, $b );
			}
			$st['offset'] = ( ! empty( $h['range'] ) && preg_match( '/-(\d+)$/', $h['range'], $m ) ) ? (int) $m[1] + 1 : 0;
			$st['verify'] = false;
		}
		return false;
	}

	public function list_files() {
		$s = $this->settings();
		if ( empty( $s['folder_id'] ) ) {
			return array();
		}
		$q   = "'" . $s['folder_id'] . "' in parents and trashed = false";
		$url = add_query_arg(
			array(
				'q'        => rawurlencode( $q ),
				'fields'   => rawurlencode( 'files(id,name,size,createdTime)' ),
				'orderBy'  => rawurlencode( 'createdTime desc' ),
				'pageSize' => 200,
			),
			self::API . '/files'
		);
		list( $c, $b ) = $this->http( 'GET', $url );
		if ( 200 !== $c ) {
			$this->fail( 'list', $c, $b );
		}
		$j   = json_decode( $b, true );
		$out = array();
		foreach ( (array) ( isset( $j['files'] ) ? $j['files'] : array() ) as $f ) {
			if ( '.zip' !== substr( $f['name'], -4 ) ) {
				continue;
			}
			$out[] = array(
				'id'   => $f['id'],
				'name' => $f['name'],
				'size' => isset( $f['size'] ) ? (float) $f['size'] : 0,
				'time' => strtotime( $f['createdTime'] ),
			);
		}
		return $out;
	}

	public function delete_file( $id ) {
		list( $c, $b ) = $this->http( 'DELETE', self::API . '/files/' . rawurlencode( $id ) );
		if ( 204 !== $c && 200 !== $c && 404 !== $c ) {
			$this->fail( 'delete', $c, $b );
		}
	}

	public function download_range( $id, $from, $to ) {
		list( $c, $b ) = $this->http( 'GET', self::API . '/files/' . rawurlencode( $id ) . '?alt=media', array( 'Range' => 'bytes=' . $from . '-' . $to ), null, true, 300 );
		if ( 206 !== $c && 200 !== $c ) {
			$this->fail( 'download', $c, $b );
		}
		return 200 === $c ? substr( $b, (int) $from, (int) ( $to - $from + 1 ) ) : $b;
	}
}
