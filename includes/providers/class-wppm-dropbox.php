<?php
/**
 * Dropbox (use an "App folder" app: backups go to Apps/<app name>/<site folder>).
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Dropbox extends WPPM_Provider {

	const API     = 'https://api.dropboxapi.com';
	const CONTENT = 'https://content.dropboxapi.com';

	public function id() {
		return 'dropbox';
	}

	public function label() {
		return 'Dropbox';
	}

	public function console_url() {
		return 'https://www.dropbox.com/developers/apps';
	}

	public function auth_url() {
		$s = $this->settings();
		return add_query_arg(
			array(
				'client_id'         => rawurlencode( $s['client_id'] ),
				'redirect_uri'      => rawurlencode( self::redirect_uri() ),
				'response_type'     => 'code',
				'token_access_type' => 'offline',
				'state'             => rawurlencode( $this->state() ),
			),
			'https://www.dropbox.com/oauth2/authorize'
		);
	}

	public function exchange_code( $code ) {
		$s = $this->settings();
		list( $http, $body ) = $this->http(
			'POST',
			self::API . '/oauth2/token',
			array(),
			array(
				'code'          => $code,
				'grant_type'    => 'authorization_code',
				'redirect_uri'  => self::redirect_uri(),
				'client_id'     => $s['client_id'],
				'client_secret' => $s['client_secret'],
			),
			false
		);
		$j = json_decode( $body, true );
		if ( 200 !== $http || empty( $j['refresh_token'] ) ) {
			$this->fail( 'sign-in', $http, $body );
		}
		$this->update( array( 'refresh_token' => $j['refresh_token'] ) );
		set_transient( 'wppm_token_dropbox', $j['access_token'], max( 60, (int) $j['expires_in'] - 120 ) );
		$account = '';
		try {
			list( $c, $b ) = $this->rpc_raw( '/2/users/get_current_account', null );
			$a             = json_decode( $b, true );
			$account       = isset( $a['email'] ) ? $a['email'] : '';
		} catch ( Exception $e ) {
			$account = '';
		}
		$this->update( array( 'account' => $account ) );
	}

	protected function refresh_access_token() {
		$s = $this->settings();
		list( $http, $body ) = $this->http(
			'POST',
			self::API . '/oauth2/token',
			array(),
			array(
				'grant_type'    => 'refresh_token',
				'refresh_token' => $s['refresh_token'],
				'client_id'     => $s['client_id'],
				'client_secret' => $s['client_secret'],
			),
			false
		);
		$j = json_decode( $body, true );
		if ( 200 !== $http || empty( $j['access_token'] ) ) {
			$this->fail( 'token refresh', $http, $body );
		}
		return array( $j['access_token'], isset( $j['expires_in'] ) ? $j['expires_in'] : 14400 );
	}

	public function revoke() {
		if ( $this->is_connected() ) {
			$this->rpc_raw( '/2/auth/token/revoke', null );
		}
	}

	/** Dropbox-API-Arg must be ASCII: json_encode escapes non-ASCII characters by default. */
	private static function arg( $data ) {
		return json_encode( $data, JSON_UNESCAPED_SLASHES ); // phpcs:ignore
	}

	private function rpc_raw( $endpoint, $args ) {
		return $this->http( 'POST', self::API . $endpoint, array( 'Content-Type' => 'application/json' ), null === $args ? 'null' : wp_json_encode( $args ) );
	}

	private function rpc( $endpoint, $args, $what ) {
		list( $c, $b ) = $this->rpc_raw( $endpoint, $args );
		if ( 200 !== $c ) {
			$this->fail( $what, $c, $b );
		}
		return json_decode( $b, true );
	}

	private function folder() {
		return '/' . $this->folder_name();
	}

	public function upload_step( $path, $name, array &$st, $deadline ) {
		$size  = (int) WPPM_Storage::filesize( $path );
		$chunk = self::chunk_size();
		$chunk = max( 4 * MB_IN_BYTES, $chunk - ( $chunk % ( 4 * MB_IN_BYTES ) ) );

		if ( empty( $st['session'] ) ) {
			list( $c, $b ) = $this->http(
				'POST',
				self::CONTENT . '/2/files/upload_session/start',
				array(
					'Content-Type'    => 'application/octet-stream',
					'Dropbox-API-Arg' => self::arg( array( 'close' => false ) ),
				),
				''
			);
			$j = json_decode( $b, true );
			if ( 200 !== $c || empty( $j['session_id'] ) ) {
				$this->fail( 'upload start', $c, $b );
			}
			$st['session'] = $j['session_id'];
			$st['offset']  = 0;
		}

		while ( microtime( true ) < $deadline ) {
			if ( $st['offset'] >= $size ) {
				$commit = array(
					'cursor' => array(
						'session_id' => $st['session'],
						'offset'     => (int) $st['offset'],
					),
					'commit' => array(
						'path'       => $this->folder() . '/' . $name,
						'mode'       => 'add',
						'autorename' => true,
						'mute'       => true,
					),
				);
				list( $c, $b ) = $this->http(
					'POST',
					self::CONTENT . '/2/files/upload_session/finish',
					array(
						'Content-Type'    => 'application/octet-stream',
						'Dropbox-API-Arg' => self::arg( $commit ),
					),
					''
				);
				if ( 200 !== $c ) {
					$this->fail( 'upload finish', $c, $b );
				}
				$j            = json_decode( $b, true );
				$st['remote'] = isset( $j['id'] ) ? $j['id'] : '';
				return true;
			}
			$len  = (int) min( $chunk, $size - $st['offset'] );
			$data = self::read_chunk( $path, $st['offset'], $len );
			list( $c, $b ) = $this->http(
				'POST',
				self::CONTENT . '/2/files/upload_session/append_v2',
				array(
					'Content-Type'    => 'application/octet-stream',
					'Dropbox-API-Arg' => self::arg(
						array(
							'cursor' => array(
								'session_id' => $st['session'],
								'offset'     => (int) $st['offset'],
							),
							'close'  => false,
						)
					),
				),
				$data,
				true,
				300
			);
			if ( 200 === $c ) {
				$st['offset'] += strlen( $data );
				continue;
			}
			$j = json_decode( $b, true );
			if ( isset( $j['error']['correct_offset'] ) ) {
				$st['offset'] = (int) $j['error']['correct_offset']; // resync after a lost response.
				continue;
			}
			if ( isset( $j['error_summary'] ) && false !== strpos( $j['error_summary'], 'not_found' ) ) {
				$st = array(); // session expired (sessions last 7 days).
				return false;
			}
			$this->fail( 'upload', $c, $b );
		}
		return false;
	}

	public function list_files() {
		list( $c, $b ) = $this->rpc_raw( '/2/files/list_folder', array( 'path' => $this->folder() ) );
		if ( 409 === $c ) {
			return array(); // folder not created yet.
		}
		if ( 200 !== $c ) {
			$this->fail( 'list', $c, $b );
		}
		$j       = json_decode( $b, true );
		$entries = isset( $j['entries'] ) ? $j['entries'] : array();
		while ( ! empty( $j['has_more'] ) ) {
			$j       = $this->rpc( '/2/files/list_folder/continue', array( 'cursor' => $j['cursor'] ), 'list' );
			$entries = array_merge( $entries, isset( $j['entries'] ) ? $j['entries'] : array() );
		}
		$out = array();
		foreach ( $entries as $e ) {
			if ( 'file' !== $e['.tag'] || '.zip' !== substr( $e['name'], -4 ) ) {
				continue;
			}
			$out[] = array(
				'id'   => $e['id'],
				'name' => $e['name'],
				'size' => (float) $e['size'],
				'time' => strtotime( $e['server_modified'] ),
			);
		}
		usort(
			$out,
			function ( $a, $b ) {
				return $b['time'] - $a['time'];
			}
		);
		return $out;
	}

	public function delete_file( $id ) {
		list( $c, $b ) = $this->rpc_raw( '/2/files/delete_v2', array( 'path' => $id ) );
		if ( 200 !== $c && 409 !== $c ) {
			$this->fail( 'delete', $c, $b );
		}
	}

	public function download_range( $id, $from, $to ) {
		list( $c, $b ) = $this->http(
			'POST',
			self::CONTENT . '/2/files/download',
			array(
				'Content-Type'    => 'text/plain; charset=dropbox-cors-hack',
				'Dropbox-API-Arg' => self::arg( array( 'path' => $id ) ),
				'Range'           => 'bytes=' . $from . '-' . $to,
			),
			'',
			true,
			300
		);
		if ( 206 !== $c && 200 !== $c ) {
			$this->fail( 'download', $c, $b );
		}
		return 200 === $c ? substr( $b, (int) $from, (int) ( $to - $from + 1 ) ) : $b;
	}
}
