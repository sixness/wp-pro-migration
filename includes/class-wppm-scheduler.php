<?php
/**
 * Scheduled backups and the background runner.
 *
 * A scheduled run starts from WP-Cron. Its work is then carried forward in the
 * background by short non-blocking requests the site sends to itself (one slice
 * each). A watchdog cron event takes over if those self-requests are blocked
 * by the host, running slices directly until the job is finished.
 */

defined( 'ABSPATH' ) || exit;

class WPPM_Scheduler {

	const HOOK     = 'wppm_scheduled_backup';
	const WATCHDOG = 'wppm_bg_watchdog';

	public static function init() {
		add_action( self::HOOK, array( __CLASS__, 'run_scheduled' ) );
		add_action( self::WATCHDOG, array( __CLASS__, 'watchdog' ) );
		add_action( 'wp_ajax_nopriv_wppm_bg', array( __CLASS__, 'bg_request' ) );
		add_action( 'wp_ajax_wppm_bg', array( __CLASS__, 'bg_request' ) );
	}

	public static function deactivate() {
		wp_clear_scheduled_hook( self::HOOK );
		wp_clear_scheduled_hook( self::WATCHDOG );
	}

	/* ------------------------------------------------------------------ */
	/* Schedule                                                            */
	/* ------------------------------------------------------------------ */

	/** Next run as a UTC timestamp, computed in the site's time zone. */
	public static function next_run_time( array $s, $from = null ) {
		$tz   = wp_timezone();
		$now  = new DateTimeImmutable( '@' . ( $from ? $from : time() ) );
		$now  = $now->setTimezone( $tz );
		$hm   = preg_match( '/^(\d{1,2}):(\d{2})$/', (string) $s['time'], $m ) ? array( min( 23, (int) $m[1] ), min( 59, (int) $m[2] ) ) : array( 2, 0 );
		$base = $now->setTime( $hm[0], $hm[1], 0 );

		switch ( $s['frequency'] ) {
			case 'twicedaily':
				foreach ( array( '-12 hours', '+0 hours', '+12 hours', '+24 hours' ) as $mod ) {
					$c = $base->modify( $mod );
					if ( $c > $now ) {
						return $c->getTimestamp();
					}
				}
				return $base->modify( '+24 hours' )->getTimestamp();

			case 'weekly':
				$c    = $base;
				$want = (int) $s['weekday'];
				for ( $i = 0; $i < 8; $i++ ) {
					if ( (int) $c->format( 'w' ) === $want && $c > $now ) {
						return $c->getTimestamp();
					}
					$c = $c->modify( '+1 day' );
				}
				return $c->getTimestamp();

			case 'monthly':
				$day = max( 1, min( 28, (int) $s['monthday'] ) );
				$c   = $now->setDate( (int) $now->format( 'Y' ), (int) $now->format( 'n' ), $day )->setTime( $hm[0], $hm[1], 0 );
				if ( $c <= $now ) {
					$n = $now->modify( 'first day of next month' );
					$c = $n->setDate( (int) $n->format( 'Y' ), (int) $n->format( 'n' ), $day )->setTime( $hm[0], $hm[1], 0 );
				}
				return $c->getTimestamp();

			case 'daily':
			default:
				$c = $base;
				if ( $c <= $now ) {
					$c = $c->modify( '+1 day' );
				}
				return $c->getTimestamp();
		}
	}

	public static function reschedule() {
		wp_clear_scheduled_hook( self::HOOK );
		$s = WPPM_Settings::schedule();
		if ( $s['enabled'] ) {
			wp_schedule_single_event( self::next_run_time( $s ), self::HOOK );
		}
	}

	public static function next_scheduled() {
		return wp_next_scheduled( self::HOOK );
	}

	public static function run_scheduled() {
		self::reschedule(); // plan the next run first, whatever happens to this one.
		$r = self::start();
		if ( is_wp_error( $r ) ) {
			self::record( 'error', $r->get_error_message(), null );
		}
	}

	/** Starts a backup with the schedule's settings, carried out in the background. */
	public static function start() {
		$running = self::running_job();
		if ( $running ) {
			return new WP_Error( 'wppm_busy', __( 'A background backup is already running.', 'wp-pro-migration' ) );
		}
		$s   = WPPM_Settings::schedule();
		$opt = array_merge(
			$s['opt'],
			array(
				'dests' => $s['dests'],
				'auto'  => true,
			)
		);
		$job = WPPM_Exporter::start( $opt );
		if ( is_wp_error( $job ) ) {
			return $job;
		}
		update_option( WPPM_Settings::BG_JOB, $job->id, false );
		self::kick( $job->id );
		return $job;
	}

	/** @return WPPM_Job|null the background job, if one is still alive. */
	public static function running_job() {
		$id = get_option( WPPM_Settings::BG_JOB );
		if ( ! $id ) {
			return null;
		}
		$job = WPPM_Job::load( $id );
		if ( is_wp_error( $job ) || $job->idle_seconds() > 30 * MINUTE_IN_SECONDS ) {
			if ( ! is_wp_error( $job ) ) {
				self::fail( $job, __( 'The background backup stopped making progress and was cancelled.', 'wp-pro-migration' ) );
			}
			delete_option( WPPM_Settings::BG_JOB );
			return null;
		}
		return $job;
	}

	/* ------------------------------------------------------------------ */
	/* Background runner                                                   */
	/* ------------------------------------------------------------------ */

	/** Fires a non-blocking request to this site that runs the next slice. */
	public static function kick( $job_id ) {
		if ( ! wp_next_scheduled( self::WATCHDOG ) ) {
			wp_schedule_single_event( time() + 120, self::WATCHDOG );
		}
		wp_remote_post(
			admin_url( 'admin-ajax.php' ),
			array(
				'timeout'   => 0.01,
				'blocking'  => false,
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
				'body'      => array(
					'action' => 'wppm_bg',
					'job'    => $job_id,
					'key'    => WPPM_Settings::bg_key(),
				),
			)
		);
	}

	public static function bg_request() {
		$key = isset( $_POST['key'] ) ? (string) wp_unslash( $_POST['key'] ) : ''; // phpcs:ignore
		$id  = isset( $_POST['job'] ) ? sanitize_text_field( wp_unslash( $_POST['job'] ) ) : ''; // phpcs:ignore
		if ( ! hash_equals( WPPM_Settings::bg_key(), $key ) || get_option( WPPM_Settings::BG_JOB ) !== $id ) {
			wp_die( '', '', array( 'response' => 403 ) );
		}
		WPPM_Job::raise_limits();
		$more = self::run_slices( $id, 0 );
		if ( $more ) {
			self::kick( $id );
		}
		wp_die( '', '', array( 'response' => 200 ) );
	}

	/** Cron safety net: if the self-requests are not getting through, do the work here. */
	public static function watchdog() {
		$job = self::running_job();
		if ( ! $job ) {
			return;
		}
		if ( $job->idle_seconds() >= 60 ) {
			WPPM_Job::raise_limits();
			$more = self::run_slices( $job->id, (int) apply_filters( 'wppm_watchdog_seconds', 200 ) );
		} else {
			$more = true;
		}
		if ( $more ) {
			wp_schedule_single_event( time() + 120, self::WATCHDOG );
			self::kick( $job->id );
		}
	}

	/**
	 * Runs slices of a background job under a lock.
	 *
	 * @param int $seconds keep going this long (0 = exactly one slice).
	 * @return bool true when more work remains.
	 */
	public static function run_slices( $id, $seconds ) {
		$job = WPPM_Job::load( $id );
		if ( is_wp_error( $job ) ) {
			delete_option( WPPM_Settings::BG_JOB );
			return false;
		}
		$lock = fopen( $job->path( 'lock' ), 'c' ); // phpcs:ignore
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			return true; // another request is working on it.
		}
		$until = microtime( true ) + $seconds;
		do {
			try {
				WPPM_Job::dispatch( $job );
				$job->state['errors'] = 0;
			} catch ( Throwable $e ) {
				$job->log( 'ERROR: ' . $e->getMessage() );
				$fresh = WPPM_Job::load( $id ); // state as last saved
				$job   = is_wp_error( $fresh ) ? $job : $fresh;
				$job->state['errors'] = ( isset( $job->state['errors'] ) ? $job->state['errors'] : 0 ) + 1;
				if ( $job->state['errors'] >= 5 ) {
					flock( $lock, LOCK_UN );
					fclose( $lock );
					self::fail( $job, $e->getMessage() );
					return false;
				}
				$job->save();
				break;
			}
		} while ( 'done' !== $job->state['step'] && microtime( true ) < $until );

		if ( is_resource( $lock ) ) {
			flock( $lock, LOCK_UN );
			fclose( $lock );
		}
		if ( 'done' === $job->state['step'] ) {
			self::finish( $job );
			return false;
		}
		return true;
	}

	private static function finish( WPPM_Job $job ) {
		delete_option( WPPM_Settings::BG_JOB );
		wp_clear_scheduled_hook( self::WATCHDOG );
		$r      = (array) $job->state['result'];
		$errors = isset( $r['errors'] ) ? (array) $r['errors'] : array();
		self::record( $errors ? 'warning' : 'ok', $errors ? implode( "\n", $errors ) : $job->state['message'], $r );
	}

	private static function fail( WPPM_Job $job, $message ) {
		delete_option( WPPM_Settings::BG_JOB );
		wp_clear_scheduled_hook( self::WATCHDOG );
		WPPM_Importer::cancel( $job );
		self::record( 'error', $message, null );
	}

	/** Remembers the outcome of the last background run and emails it if asked to. */
	private static function record( $status, $message, $result ) {
		$last = array(
			'time'    => time(),
			'status'  => $status,
			'message' => $message,
			'result'  => $result,
		);
		update_option( WPPM_Settings::LAST_RUN, $last, false );

		$s      = WPPM_Settings::schedule();
		$notify = 'always' === $s['notify'] || ( 'fail' === $s['notify'] && 'ok' !== $status );
		if ( ! $notify ) {
			return;
		}
		$to   = $s['email'] ? $s['email'] : get_option( 'admin_email' );
		$site = wp_parse_url( home_url(), PHP_URL_HOST );
		$subj = 'ok' === $status
			/* translators: %s: site */
			? sprintf( __( '[%s] Scheduled backup completed', 'wp-pro-migration' ), $site )
			/* translators: %s: site */
			: sprintf( __( '[%s] Scheduled backup had a problem', 'wp-pro-migration' ), $site );
		$body = $subj . "\n\n" . $message . "\n";
		if ( $result && ! empty( $result['name'] ) ) {
			$body .= "\n" . __( 'File:', 'wp-pro-migration' ) . ' ' . $result['name'] . ' (' . $result['size'] . ')';
			foreach ( (array) $result['uploads'] as $u ) {
				$body .= "\n" . $u['label'] . ': ' . ( $u['ok'] ? 'OK' : $u['error'] );
			}
		}
		$body .= "\n\n" . admin_url( 'admin.php?page=' . WPPM_Admin::SLUG . '#schedule' ) . "\n";
		wp_mail( $to, $subj, $body );
	}

	/** Status for the admin page. */
	public static function status() {
		$job = self::running_job();
		return array(
			'running' => $job ? $job->public_state() : null,
			'last'    => get_option( WPPM_Settings::LAST_RUN, null ),
			'next'    => self::next_scheduled(),
		);
	}
}
