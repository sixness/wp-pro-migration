<?php
/**
 * Stored settings: cloud connections and the backup schedule.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Settings {

	const CLOUD    = 'wppm_cloud';
	const SCHEDULE = 'wppm_schedule';
	const LAST_RUN = 'wppm_last_run';
	const BG_KEY   = 'wppm_bg_key';
	const BG_JOB   = 'wppm_bg_job';

	/** Options that belong to this installation and survive an import. */
	public static function preserved_options() {
		return array( self::CLOUD, self::SCHEDULE, self::LAST_RUN, self::BG_KEY, 'wppm_maint' );
	}

	public static function cloud( $provider ) {
		$all = get_option( self::CLOUD, array() );
		$all = is_array( $all ) ? $all : array();
		return isset( $all[ $provider ] ) && is_array( $all[ $provider ] ) ? $all[ $provider ] : array();
	}

	public static function save_cloud( $provider, array $data ) {
		$all = get_option( self::CLOUD, array() );
		$all = is_array( $all ) ? $all : array();
		$all[ $provider ] = array_merge( isset( $all[ $provider ] ) ? (array) $all[ $provider ] : array(), $data );
		update_option( self::CLOUD, $all, false );
	}

	public static function schedule_defaults() {
		return array(
			'enabled'      => false,
			'frequency'    => 'daily', // twicedaily | daily | weekly | monthly
			'time'         => '02:00',
			'weekday'      => 0,       // 0 = Sunday
			'monthday'     => 1,
			'opt'          => array(
				'no_media'      => false,
				'no_themes'     => false,
				'no_plugins'    => false,
				'no_database'   => false,
				'no_revisions'  => true,
				'no_spam'       => true,
				'no_transients' => true,
				'exclude'       => '',
			),
			'dests'        => array(),
			'keep_local'   => 3,
			'keep_remote'  => 10,
			'delete_local' => false,
			'notify'       => 'fail', // fail | always | never
			'email'        => '',
		);
	}

	public static function schedule() {
		$s = get_option( self::SCHEDULE, array() );
		$d = self::schedule_defaults();
		$s = is_array( $s ) ? array_merge( $d, $s ) : $d;
		$s['opt'] = array_merge( $d['opt'], is_array( $s['opt'] ) ? $s['opt'] : array() );
		return $s;
	}

	public static function save_schedule( array $s ) {
		update_option( self::SCHEDULE, $s, false );
	}

	public static function bg_key() {
		$k = get_option( self::BG_KEY );
		if ( ! $k ) {
			$k = wp_generate_password( 40, false );
			update_option( self::BG_KEY, $k, false );
		}
		return $k;
	}
}
