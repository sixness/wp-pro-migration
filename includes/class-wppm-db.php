<?php
/**
 * Database dump, import into staging tables, replace and swap.
 *
 * database.sql holds exactly one statement per line. Table names use the
 * placeholder __WPPM_PREFIX__ instead of the real prefix, so a backup can be
 * restored on a site with any table prefix.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_DB {

	/** Rows per INSERT statement are grouped until roughly this many bytes. */
	const STATEMENT_BYTES = 524288;

	/* ------------------------------------------------------------------ */
	/* Low level                                                           */
	/* ------------------------------------------------------------------ */

	public static function dbh() {
		global $wpdb;
		if ( ! ( $wpdb->dbh instanceof mysqli ) ) {
			throw new RuntimeException( 'WP Pro Migration needs the mysqli database driver.' );
		}
		return $wpdb->dbh;
	}

	public static function esc( $value ) {
		return mysqli_real_escape_string( self::dbh(), (string) $value );
	}

	public static function q( $name ) {
		return '`' . str_replace( '`', '``', $name ) . '`';
	}

	public static function query( $sql ) {
		$res = mysqli_query( self::dbh(), $sql );
		if ( false === $res ) {
			$err = mysqli_error( self::dbh() );
			throw new RuntimeException( 'MySQL error: ' . $err . ' — in: ' . substr( $sql, 0, 300 ) );
		}
		return $res;
	}

	public static function col( $sql ) {
		$res = self::query( $sql );
		$out = array();
		while ( $row = mysqli_fetch_row( $res ) ) { // phpcs:ignore
			$out[] = $row[0];
		}
		mysqli_free_result( $res );
		return $out;
	}

	public static function rows( $sql ) {
		$res = self::query( $sql );
		$out = array();
		while ( $row = mysqli_fetch_assoc( $res ) ) { // phpcs:ignore
			$out[] = $row;
		}
		mysqli_free_result( $res );
		return $out;
	}

	public static function session_setup() {
		global $wpdb;
		$charset = $wpdb->charset ? $wpdb->charset : 'utf8mb4';
		self::query( "SET NAMES '" . self::esc( $charset ) . "'" );
		self::query( "SET SESSION sql_mode = 'NO_AUTO_VALUE_ON_ZERO'" );
		self::query( 'SET SESSION foreign_key_checks = 0' );
		self::query( 'SET SESSION unique_checks = 0' );
	}

	/** Base tables that belong to this site (current prefix). */
	public static function site_tables() {
		global $wpdb;
		$out = array();
		foreach ( self::rows( 'SHOW FULL TABLES' ) as $row ) {
			$vals = array_values( $row );
			if ( 'BASE TABLE' === $vals[1] && 0 === strpos( $vals[0], $wpdb->prefix ) ) {
				$out[] = $vals[0];
			}
		}
		sort( $out );
		return $out;
	}

	/** @return array [ 'cols' => insertable columns, 'text' => text columns, 'pk' => primary key columns, 'pk_int' => bool ] */
	public static function table_info( $table ) {
		$cols = array();
		$text = array();
		$types = array();
		foreach ( self::rows( 'SHOW COLUMNS FROM ' . self::q( $table ) ) as $c ) {
			if ( false !== stripos( (string) $c['Extra'], 'GENERATED' ) ) {
				continue; // generated columns can't be inserted into.
			}
			$cols[]                = $c['Field'];
			$types[ $c['Field'] ] = strtolower( $c['Type'] );
			if ( preg_match( '/^(var)?char|text|json/i', $c['Type'] ) ) {
				$text[] = $c['Field'];
			}
		}
		$pk = array();
		foreach ( self::rows( 'SHOW KEYS FROM ' . self::q( $table ) . " WHERE Key_name = 'PRIMARY'" ) as $k ) {
			$pk[ (int) $k['Seq_in_index'] ] = $k['Column_name'];
		}
		ksort( $pk );
		$pk     = array_values( $pk );
		$pk_int = 1 === count( $pk ) && isset( $types[ $pk[0] ] ) && preg_match( '/int/', $types[ $pk[0] ] );
		return array(
			'cols'   => $cols,
			'text'   => $text,
			'pk'     => $pk,
			'pk_int' => (bool) $pk_int,
		);
	}

	/* ------------------------------------------------------------------ */
	/* Export                                                              */
	/* ------------------------------------------------------------------ */

	/** Name of a table inside the dump: prefix swapped for the placeholder. */
	public static function dump_name( $table ) {
		global $wpdb;
		return WPPM_PREFIX_PLACEHOLDER . substr( $table, strlen( $wpdb->prefix ) );
	}

	public static function write_structure( $fh, $table ) {
		$row    = mysqli_fetch_row( self::query( 'SHOW CREATE TABLE ' . self::q( $table ) ) );
		$create = (string) $row[1];
		$create = preg_replace( '/^CREATE TABLE `[^`]+`/', 'CREATE TABLE ' . self::q( self::dump_name( $table ) ), $create );
		// Foreign keys that point at other tables of this site.
		global $wpdb;
		$create = preg_replace( '/REFERENCES `' . preg_quote( $wpdb->prefix, '/' ) . '/', 'REFERENCES `' . WPPM_PREFIX_PLACEHOLDER, $create );
		$create = str_replace( array( "\r\n", "\n", "\r" ), ' ', $create );
		fwrite( $fh, 'DROP TABLE IF EXISTS ' . self::q( self::dump_name( $table ) ) . ";\n" );
		fwrite( $fh, $create . ";\n" );
	}

	/** Extra WHERE conditions for tables the user asked to slim down. */
	public static function export_filter( $table, array $opt ) {
		global $wpdb;
		$suffix = substr( $table, strlen( $wpdb->prefix ) );
		$where  = array();
		if ( 'posts' === $suffix && ! empty( $opt['no_revisions'] ) ) {
			$where[] = "`post_type` <> 'revision'";
		}
		if ( 'comments' === $suffix && ! empty( $opt['no_spam'] ) ) {
			$where[] = "`comment_approved` NOT IN ('spam','trash')";
		}
		if ( 'options' === $suffix && ! empty( $opt['no_transients'] ) ) {
			$where[] = "`option_name` NOT LIKE '\\_transient\\_%' AND `option_name` NOT LIKE '\\_site\\_transient\\_%'";
		}
		return $where;
	}

	/**
	 * Dumps rows of one table, resuming from $cursor, until the deadline.
	 *
	 * @param array $cursor [ 'last' => last pk value or null, 'offset' => int, 'rows' => int ]
	 * @return bool true when the table is finished.
	 */
	public static function dump_rows( $fh, $table, array &$cursor, array $opt, $deadline ) {
		$info = self::table_info( $table );
		if ( empty( $info['cols'] ) ) {
			return true;
		}
		$cols_sql = implode( ',', array_map( array( __CLASS__, 'q' ), $info['cols'] ) );
		$head     = 'INSERT INTO ' . self::q( self::dump_name( $table ) ) . ' (' . $cols_sql . ') VALUES ';
		$where    = self::export_filter( $table, $opt );
		$batch    = (int) apply_filters( 'wppm_export_rows_per_query', 2000 );

		while ( microtime( true ) < $deadline ) {
			$w = $where;
			if ( $info['pk_int'] ) {
				if ( null !== $cursor['last'] ) {
					$w[] = self::q( $info['pk'][0] ) . " > '" . self::esc( $cursor['last'] ) . "'";
				}
				$sql = 'SELECT ' . $cols_sql . ' FROM ' . self::q( $table ) . ( $w ? ' WHERE ' . implode( ' AND ', $w ) : '' )
					. ' ORDER BY ' . self::q( $info['pk'][0] ) . ' ASC LIMIT ' . $batch;
			} else {
				$order = $info['pk'] ? ' ORDER BY ' . implode( ',', array_map( array( __CLASS__, 'q' ), $info['pk'] ) ) : '';
				$sql   = 'SELECT ' . $cols_sql . ' FROM ' . self::q( $table ) . ( $w ? ' WHERE ' . implode( ' AND ', $w ) : '' )
					. $order . ' LIMIT ' . (int) $cursor['offset'] . ', ' . $batch;
			}

			$res    = mysqli_query( self::dbh(), $sql, MYSQLI_USE_RESULT ); // stream rows, low memory
			if ( false === $res ) {
				throw new RuntimeException( 'MySQL error: ' . mysqli_error( self::dbh() ) );
			}
			$pk_pos = $info['pk_int'] ? array_search( $info['pk'][0], $info['cols'], true ) : false;
			$count  = 0;
			$buf    = '';
			while ( $row = mysqli_fetch_row( $res ) ) { // phpcs:ignore
				$vals = array();
				foreach ( $row as $v ) {
					$vals[] = null === $v ? 'NULL' : "'" . self::esc( $v ) . "'";
				}
				$tuple = '(' . implode( ',', $vals ) . ')';
				if ( '' !== $buf && strlen( $buf ) + strlen( $tuple ) > self::STATEMENT_BYTES ) {
					fwrite( $fh, $head . $buf . ";\n" );
					$buf = '';
				}
				$buf .= ( '' === $buf ? '' : ',' ) . $tuple;
				if ( false !== $pk_pos ) {
					$cursor['last'] = $row[ $pk_pos ];
				}
				$count++;
			}
			mysqli_free_result( $res );
			if ( '' !== $buf ) {
				fwrite( $fh, $head . $buf . ";\n" );
			}
			$cursor['offset'] += $count;
			$cursor['rows']   += $count;
			if ( $count < $batch ) {
				return true;
			}
		}
		return false;
	}

	/* ------------------------------------------------------------------ */
	/* Import                                                              */
	/* ------------------------------------------------------------------ */

	public static function drop_temp_tables() {
		foreach ( self::col( "SHOW TABLES LIKE '" . self::esc( str_replace( '_', '\\_', WPPM_TEMP_PREFIX ) ) . "%'" ) as $t ) {
			self::query( 'DROP TABLE IF EXISTS ' . self::q( $t ) );
		}
	}

	public static function temp_tables() {
		return self::col( "SHOW TABLES LIKE '" . self::esc( str_replace( '_', '\\_', WPPM_TEMP_PREFIX ) ) . "%'" );
	}

	/** Collations this server supports (used to translate MySQL 8 <-> MariaDB collations). */
	public static function supported_collations() {
		$out = array();
		foreach ( self::rows( 'SHOW COLLATION' ) as $r ) {
			$out[] = strtolower( $r['Collation'] );
		}
		return $out;
	}

	/** Replaces collations this server doesn't know with the closest one it has. */
	public static function fix_collations( $sql, array $supported ) {
		if ( ! $supported ) {
			return $sql;
		}
		return preg_replace_callback(
			'/\b(utf8mb4|utf8mb3|utf8)_[a-z0-9_]+_(ci|cs|bin|ai_ci|as_cs)\b/i',
			function ( $m ) use ( $supported ) {
				$c = strtolower( $m[0] );
				if ( in_array( $c, $supported, true ) ) {
					return $m[0];
				}
				$cs   = 'utf8mb4' === strtolower( $m[1] ) ? 'utf8mb4' : ( in_array( 'utf8mb3_unicode_ci', $supported, true ) ? 'utf8mb3' : 'utf8' );
				$pref = array( $cs . '_unicode_520_ci', $cs . '_unicode_ci', $cs . '_general_ci' );
				foreach ( $pref as $p ) {
					if ( in_array( $p, $supported, true ) ) {
						return $p;
					}
				}
				return $m[0];
			},
			$sql
		);
	}

	/** Runs one statement from database.sql into the staging tables. */
	public static function run_dump_statement( $sql, array $collations ) {
		$sql = rtrim( $sql, "\r\n" );
		if ( '' === trim( $sql ) || 0 === strpos( $sql, '--' ) ) {
			return;
		}
		if ( 0 === strpos( $sql, 'INSERT ' ) ) {
			$pos = strpos( $sql, WPPM_PREFIX_PLACEHOLDER );
			if ( false !== $pos ) {
				$sql = substr_replace( $sql, WPPM_TEMP_PREFIX, $pos, strlen( WPPM_PREFIX_PLACEHOLDER ) );
			}
		} else {
			$sql = str_replace( WPPM_PREFIX_PLACEHOLDER, WPPM_TEMP_PREFIX, $sql );
			$sql = self::fix_collations( $sql, $collations );
		}
		self::query( $sql );
	}

	/**
	 * Search & replace in one staging table, resuming from $cursor.
	 *
	 * @return bool true when the table is finished.
	 */
	public static function replace_in_table( $table, WPPM_Search_Replace $sr, array &$cursor, $deadline ) {
		$info = self::table_info( $table );
		if ( empty( $info['text'] ) || empty( $info['pk'] ) ) {
			return true; // nothing to replace, or no safe way to address rows.
		}
		$select = array_unique( array_merge( $info['pk'], $info['text'] ) );
		$sel    = implode( ',', array_map( array( __CLASS__, 'q' ), $select ) );
		$batch  = 500;

		// Pre-filter: only rows containing one of the search strings.
		$likes = array();
		foreach ( $info['text'] as $c ) {
			foreach ( $sr->needles() as $n ) {
				$likes[] = self::q( $c ) . " LIKE '%" . self::esc( addcslashes( $n, '_%\\' ) ) . "%'";
			}
		}
		$filter = $likes ? '(' . implode( ' OR ', $likes ) . ')' : '1=1';

		while ( microtime( true ) < $deadline ) {
			if ( $info['pk_int'] ) {
				$w   = array( $filter );
				if ( null !== $cursor['last'] ) {
					$w[] = self::q( $info['pk'][0] ) . " > '" . self::esc( $cursor['last'] ) . "'";
				}
				$sql = 'SELECT ' . $sel . ' FROM ' . self::q( $table ) . ' WHERE ' . implode( ' AND ', $w )
					. ' ORDER BY ' . self::q( $info['pk'][0] ) . ' LIMIT ' . $batch;
			} else {
				// Composite keys: walk every row by offset (no filter, so updated rows can't shift the offset).
				$sql = 'SELECT ' . $sel . ' FROM ' . self::q( $table ) . ' ORDER BY '
					. implode( ',', array_map( array( __CLASS__, 'q' ), $info['pk'] ) ) . ' LIMIT ' . (int) $cursor['offset'] . ', ' . $batch;
			}
			$rows = self::rows( $sql );
			foreach ( $rows as $row ) {
				$set = array();
				foreach ( $info['text'] as $c ) {
					if ( null === $row[ $c ] ) {
						continue;
					}
					$new = $sr->run( $row[ $c ] );
					if ( $new !== $row[ $c ] ) {
						$set[] = self::q( $c ) . " = '" . self::esc( $new ) . "'";
					}
				}
				if ( $set ) {
					$where = array();
					foreach ( $info['pk'] as $k ) {
						$where[] = self::q( $k ) . " = '" . self::esc( $row[ $k ] ) . "'";
					}
					self::query( 'UPDATE ' . self::q( $table ) . ' SET ' . implode( ', ', $set ) . ' WHERE ' . implode( ' AND ', $where ) . ' LIMIT 1' );
					$cursor['changed']++;
				}
				if ( $info['pk_int'] ) {
					$cursor['last'] = $row[ $info['pk'][0] ];
				}
			}
			$cursor['offset'] += count( $rows );
			if ( count( $rows ) < $batch ) {
				return true;
			}
		}
		return false;
	}

	/** Renames prefix-dependent keys (user roles, user capabilities) to the new prefix. */
	public static function fix_prefix_keys( $old_prefix, $new_prefix ) {
		if ( $old_prefix === $new_prefix ) {
			return;
		}
		$options  = WPPM_TEMP_PREFIX . 'options';
		$usermeta = WPPM_TEMP_PREFIX . 'usermeta';
		$tables   = self::temp_tables();
		$like     = self::esc( addcslashes( $old_prefix, '_%\\' ) );
		if ( in_array( $options, $tables, true ) ) {
			self::query(
				'UPDATE ' . self::q( $options ) . " SET option_name = '" . self::esc( $new_prefix . 'user_roles' ) . "' WHERE option_name = '" . self::esc( $old_prefix . 'user_roles' ) . "'"
			);
		}
		if ( in_array( $usermeta, $tables, true ) ) {
			self::query(
				'UPDATE ' . self::q( $usermeta ) . " SET meta_key = CONCAT('" . self::esc( $new_prefix ) . "', SUBSTRING(meta_key, " . ( strlen( $old_prefix ) + 1 ) . ")) WHERE meta_key LIKE '" . $like . "%'"
			);
		}
	}

	/** Atomically replaces the live tables with the staging tables. */
	public static function swap_tables() {
		global $wpdb;
		$temp   = self::temp_tables();
		$live   = self::col( 'SHOW TABLES' );
		$rename = array();
		$drop   = array();
		foreach ( $temp as $t ) {
			$final = $wpdb->prefix . substr( $t, strlen( WPPM_TEMP_PREFIX ) );
			if ( in_array( $final, $live, true ) ) {
				$old      = substr( 'wppmold_' . substr( $t, strlen( WPPM_TEMP_PREFIX ) ), 0, 64 );
				self::query( 'DROP TABLE IF EXISTS ' . self::q( $old ) );
				$rename[] = self::q( $final ) . ' TO ' . self::q( $old );
				$drop[]   = $old;
			}
			$rename[] = self::q( $t ) . ' TO ' . self::q( $final );
		}
		if ( $rename ) {
			self::query( 'RENAME TABLE ' . implode( ', ', $rename ) );
		}
		foreach ( $drop as $d ) {
			self::query( 'DROP TABLE IF EXISTS ' . self::q( $d ) );
		}
		return count( $temp );
	}
}
