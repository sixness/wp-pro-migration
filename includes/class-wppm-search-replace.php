<?php
/**
 * Serialized-data safe search & replace.
 *
 * Serialized PHP values store string lengths (s:12:"..."), so a plain text
 * replace corrupts them. This class walks the serialized format token by token
 * and rebuilds it with corrected lengths. It never calls unserialize(), so it
 * is safe with objects from plugins that are not installed and cannot trigger
 * PHP object injection.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Search_Replace {

	/** @var array search => replace, applied in one pass with strtr (longest match wins). */
	private $pairs = array();

	public function __construct( array $pairs ) {
		foreach ( $pairs as $from => $to ) {
			$from = (string) $from;
			if ( '' !== $from && $from !== (string) $to ) {
				$this->pairs[ $from ] = (string) $to;
			}
		}
	}

	public function is_empty() {
		return empty( $this->pairs );
	}

	public function pairs() {
		return $this->pairs;
	}

	/** Shortest strings that any match must contain, used to pre-filter rows in SQL. */
	public function needles() {
		return array_keys( $this->pairs );
	}

	/**
	 * Builds the replacement list for a move from one site to another.
	 *
	 * @param array $urls  list of [old, new] URL pairs (siteurl, home).
	 * @param array $paths list of [old, new] filesystem path pairs.
	 */
	public static function build_pairs( array $urls, array $paths = array() ) {
		$pairs = array();
		foreach ( $urls as $u ) {
			$old = untrailingslashit( (string) $u[0] );
			$new = untrailingslashit( (string) $u[1] );
			if ( '' === $old || $old === $new ) {
				continue;
			}
			$pairs[ $old ] = $new;
			$pairs[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
			$pairs[ rawurlencode( $old ) ]            = rawurlencode( $new );
			$pairs[ urlencode( $old ) ]               = urlencode( $new ); // phpcs:ignore

			// Protocol-relative and other-scheme leftovers: //old.com/path -> //new.com/path.
			$old_rel = preg_replace( '#^https?:#i', '', $old );
			$new_rel = preg_replace( '#^https?:#i', '', $new );
			if ( 0 === strpos( $old_rel, '//' ) && $old_rel !== $new_rel ) {
				$scheme_new = preg_match( '#^(https?):#i', $new, $m ) ? strtolower( $m[1] ) . ':' : '';
				// Any scheme of the old URL becomes the new URL with its scheme.
				$pairs[ 'http:' . $old_rel ]  = $scheme_new . $new_rel;
				$pairs[ 'https:' . $old_rel ] = $scheme_new . $new_rel;
				$pairs[ 'http:' . str_replace( '/', '\\/', $old_rel ) ]  = str_replace( '/', '\\/', $scheme_new . $new_rel );
				$pairs[ 'https:' . str_replace( '/', '\\/', $old_rel ) ] = str_replace( '/', '\\/', $scheme_new . $new_rel );
				$pairs[ $old_rel ]                         = $new_rel;
				$pairs[ str_replace( '/', '\\/', $old_rel ) ] = str_replace( '/', '\\/', $new_rel );
			}
		}
		foreach ( $paths as $p ) {
			$old = untrailingslashit( (string) $p[0] );
			$new = untrailingslashit( (string) $p[1] );
			if ( strlen( $old ) < 4 || $old === $new ) {
				continue; // never replace something as short as "/" or "C:".
			}
			$pairs[ $old ] = $new;
			$pairs[ str_replace( '/', '\\/', $old ) ] = str_replace( '/', '\\/', $new );
		}
		return $pairs;
	}

	/** Replaces in any value (plain text, JSON, serialized, nested serialized). */
	public function run( $value ) {
		if ( ! is_string( $value ) || '' === $value || ! $this->contains( $value ) ) {
			return $value;
		}
		if ( preg_match( '/^(?:[aOCsSE]:\d+:|[ibd]:|N;)/', $value ) ) {
			$p = 0;
			try {
				$out = $this->parse( $value, $p, 0, true );
				if ( strlen( $value ) === $p ) {
					return $out;
				}
			} catch ( Exception $e ) {
				// Not valid serialized data after all; fall through.
			}
			if ( preg_match( '/[;}]\s*$/', $value ) ) {
				return $value; // Looks serialized but can't be parsed: leave untouched rather than corrupt it.
			}
		}
		return strtr( $value, $this->pairs );
	}

	private function contains( $value ) {
		foreach ( $this->pairs as $from => $to ) {
			if ( false !== strpos( $value, (string) $from ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Parses one serialized value starting at $p and returns it rebuilt.
	 *
	 * @throws Exception on malformed input.
	 */
	private function parse( $s, &$p, $depth, $replace ) {
		if ( $depth > 512 || ! isset( $s[ $p ] ) ) {
			throw new Exception( 'parse' );
		}
		$t = $s[ $p ];
		switch ( $t ) {
			case 'N':
				if ( ';' !== ( $s[ $p + 1 ] ?? '' ) ) {
					throw new Exception( 'N' );
				}
				$p += 2;
				return 'N;';

			case 'b':
			case 'i':
			case 'd':
			case 'r':
			case 'R':
				if ( ':' !== ( $s[ $p + 1 ] ?? '' ) ) {
					throw new Exception( $t );
				}
				$end = strpos( $s, ';', $p );
				if ( false === $end ) {
					throw new Exception( $t );
				}
				$tok = substr( $s, $p, $end - $p + 1 );
				$p   = $end + 1;
				return $tok;

			case 's':
				$start = $p;
				$str   = $this->read_length_string( $s, $p );
				if ( ';' !== ( $s[ $p ] ?? '' ) ) {
					throw new Exception( 's;' );
				}
				$p++;
				if ( ! $replace ) {
					return substr( $s, $start, $p - $start );
				}
				$new = $this->run( $str );
				return 's:' . strlen( $new ) . ':"' . $new . '";';

			case 'E': // PHP 8.1 enum: E:len:"Class:Case";
				$start = $p;
				$this->read_length_string( $s, $p );
				if ( ';' !== ( $s[ $p ] ?? '' ) ) {
					throw new Exception( 'E;' );
				}
				$p++;
				return substr( $s, $start, $p - $start );

			case 'a':
				$p++;
				$n   = $this->read_count( $s, $p );
				$out = 'a:' . $n . ':{';
				for ( $i = 0; $i < $n; $i++ ) {
					$out .= $this->parse( $s, $p, $depth + 1, false ); // key
					$out .= $this->parse( $s, $p, $depth + 1, $replace ); // value
				}
				if ( '}' !== ( $s[ $p ] ?? '' ) ) {
					throw new Exception( 'a}' );
				}
				$p++;
				return $out . '}';

			case 'O': // O:len:"Class":n:{props}
				$start = $p;
				$this->read_length_string( $s, $p );
				$head = substr( $s, $start, $p - $start );
				$n    = $this->read_count( $s, $p );
				$out  = $head . ':' . $n . ':{';
				for ( $i = 0; $i < $n; $i++ ) {
					$out .= $this->parse( $s, $p, $depth + 1, false );
					$out .= $this->parse( $s, $p, $depth + 1, $replace );
				}
				if ( '}' !== ( $s[ $p ] ?? '' ) ) {
					throw new Exception( 'O}' );
				}
				$p++;
				return $out . '}';

			case 'C': // C:len:"Class":len:{raw data} — custom format, copied verbatim.
				$start = $p;
				$this->read_length_string( $s, $p );
				if ( ':' !== ( $s[ $p ] ?? '' ) ) {
					throw new Exception( 'C:' );
				}
				$p++;
				$colon = strpos( $s, ':', $p );
				if ( false === $colon || ! ctype_digit( substr( $s, $p, $colon - $p ) ) ) {
					throw new Exception( 'Clen' );
				}
				$len = (int) substr( $s, $p, $colon - $p );
				$p   = $colon + 1;
				if ( '{' !== ( $s[ $p ] ?? '' ) || '}' !== ( $s[ $p + 1 + $len ] ?? '' ) ) {
					throw new Exception( 'C{}' );
				}
				$p += $len + 2;
				return substr( $s, $start, $p - $start );
		}
		throw new Exception( 'type' );
	}

	/** Reads X:len:"....." and leaves $p after the closing quote. Returns the inner string. */
	private function read_length_string( $s, &$p ) {
		if ( ':' !== ( $s[ $p + 1 ] ?? '' ) ) {
			throw new Exception( 'len:' );
		}
		$colon = strpos( $s, ':', $p + 2 );
		if ( false === $colon ) {
			throw new Exception( 'len' );
		}
		$num = substr( $s, $p + 2, $colon - $p - 2 );
		if ( '' === $num || ! ctype_digit( $num ) || '"' !== ( $s[ $colon + 1 ] ?? '' ) ) {
			throw new Exception( 'len#' );
		}
		$len = (int) $num;
		$str = (string) substr( $s, $colon + 2, $len );
		if ( strlen( $str ) !== $len || '"' !== ( $s[ $colon + 2 + $len ] ?? '' ) ) {
			throw new Exception( 'len"' );
		}
		$p = $colon + 3 + $len;
		return $str;
	}

	/** Reads ":n:{" (after the type letter / class name) and returns n. */
	private function read_count( $s, &$p ) {
		if ( ':' !== ( $s[ $p ] ?? '' ) ) {
			throw new Exception( 'cnt:' );
		}
		$colon = strpos( $s, ':', $p + 1 );
		if ( false === $colon ) {
			throw new Exception( 'cnt' );
		}
		$num = substr( $s, $p + 1, $colon - $p - 1 );
		if ( '' === $num || ! ctype_digit( $num ) || '{' !== ( $s[ $colon + 1 ] ?? '' ) ) {
			throw new Exception( 'cnt#' );
		}
		$p = $colon + 2;
		return (int) $num;
	}
}
