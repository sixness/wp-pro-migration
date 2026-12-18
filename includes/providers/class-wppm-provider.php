<?php
/**
 * Base class for cloud storage providers (OAuth 2 with refresh tokens).
 */

defined( 'ABSPATH' ) || exit;

abstract class WPPM_Provider {

	abstract public function id();
	abstract public function label();
	/** URL of the provider's developer console, shown in the setup help. */
	abstract public function console_url();
	abstract public function auth_url();
	/** Exchanges the OAuth code; stores refresh_token and account. */
	abstract public function exchange_code( $code );
	abstract protected function refresh_access_token();
	abstract public function revoke();

	/**
	 * Uploads (part of) a local file. Resumable: $st is kept in the job state.
	 *
	 * @return bool true when the upload is complete.
	 */
	abstract public function upload_step( $path, $name, array &$st, $deadline );

	/** @return array[] newest first: id, name, size, time */
	abstract public function list_files();
	abstract public function delete_file( $id );
	/** @return string bytes $from..$to (inclusive) of a remote file. */
	abstract public function download_range( $id, $from, $to );

	public function settings() {
		return WPPM_Settings::cloud( $this->id() );
	}

	public function update( array $data ) {
		WPPM_Settings::save_cloud( $this->id(), $data );
	}

	public function is_configured() {
		$s = $this->settings();
		return ! empty( $s['client_id'] ) && ! empty( $s['client_secret'] );
	}

	public function is_connected() {
		$s = $this->settings();
		return ! empty( $s['refresh_token'] );
	}

	public function account() {
		$s = $this->settings();
		return isset( $s['account'] ) ? $s['account'] : '';
	}

	public static function redirect_uri() {
		return admin_url( 'admin-post.php' );
	}

	public function state() {
		return 'wppm.' . $this->id() . '.' . wp_create_nonce( 'wppm_oauth_' . $this->id() );
	}

	public function disconnect() {
		try {
			$this->revoke();
		} catch ( Exception $e ) {
			// Revoking is best effort.
		}
		delete_transient( 'wppm_token_' . $this->id() );
		$this->update(
			array(
				'refresh_token' => '',
				'account'       => '',
				'folder_id'     => '',
			)
		);
	}

	/** Folder name used on the cloud drive (one folder per site). */
	public function folder_name() {
		$host = wp_parse_url( home_url(), PHP_URL_HOST );
		$path = trim( (string) wp_parse_url( home_url(), PHP_URL_PATH ), '/' );
		return 'WP Pro Migration - ' . $host . ( $path ? '-' . str_replace( '/', '-', $path ) : '' );
	}

	public static function chunk_size() {
		return (int) apply_filters( 'wppm_cloud_chunk_size', 8 * MB_IN_BYTES );
	}

	protected function access_token() {
		$cached = get_transient( 'wppm_token_' . $this->id() );
		if ( $cached ) {
			return $cached;
		}
		if ( ! $this->is_connected() ) {
			/* translators: %s: provider */
			throw new RuntimeException( sprintf( __( '%s is not connected.', 'wp-pro-migration' ), $this->label() ) );
		}
		list( $token, $expires ) = $this->refresh_access_token();
		set_transient( 'wppm_token_' . $this->id(), $token, max( 60, (int) $expires - 120 ) );
		return $token;
	}

	/**
	 * HTTP request helper.
	 *
	 * @return array [ code, body, headers ]
	 */
	protected function http( $method, $url, array $headers = array(), $body = null, $auth = true, $timeout = 120 ) {
		if ( $auth ) {
			$headers['Authorization'] = 'Bearer ' . $this->access_token();
		}
		$args = array(
			'method'  => $method,
			'headers' => $headers,
			'timeout' => $timeout,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$res = wp_remote_request( $url, $args );
		if ( is_wp_error( $res ) ) {
			throw new RuntimeException( $this->label() . ': ' . $res->get_error_message() );
		}
		$code = (int) wp_remote_retrieve_response_code( $res );
		if ( 401 === $code && $auth ) {
			delete_transient( 'wppm_token_' . $this->id() ); // expired: the next call refreshes it.
		}
		return array( $code, (string) wp_remote_retrieve_body( $res ), wp_remote_retrieve_headers( $res ) );
	}

	protected function fail( $what, $code, $body ) {
		$msg = $body;
		$j   = json_decode( $body, true );
		if ( is_array( $j ) ) {
			if ( isset( $j['error']['message'] ) ) {
				$msg = $j['error']['message'];
			} elseif ( isset( $j['error_description'] ) ) {
				$msg = $j['error_description'];
			} elseif ( isset( $j['error_summary'] ) ) {
				$msg = $j['error_summary'];
			} elseif ( isset( $j['error'] ) && is_string( $j['error'] ) ) {
				$msg = $j['error'];
			}
		}
		throw new RuntimeException( sprintf( '%s %s failed (HTTP %d): %s', $this->label(), $what, $code, wp_strip_all_tags( substr( (string) $msg, 0, 300 ) ) ) );
	}

	protected static function read_chunk( $path, $offset, $len ) {
		$fh = fopen( $path, 'rb' ); // phpcs:ignore
		if ( ! $fh ) {
			throw new RuntimeException( 'Cannot read ' . basename( $path ) );
		}
		fseek( $fh, (int) $offset );
		$data = '';
		while ( strlen( $data ) < $len && ! feof( $fh ) ) {
			$part = fread( $fh, $len - strlen( $data ) );
			if ( false === $part || '' === $part ) {
				break;
			}
			$data .= $part;
		}
		fclose( $fh );
		return $data;
	}
}
