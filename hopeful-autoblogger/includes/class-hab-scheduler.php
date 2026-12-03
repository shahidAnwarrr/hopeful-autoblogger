<?php
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class HAB_Scheduler {

	private static function state() {
		$s     = get_option( 'hab_state', array() );
		$today = wp_date( 'Y-m-d' );
		if ( ( $s['date'] ?? '' ) !== $today ) {
			$s = array( 'date' => $today, 'done' => 0, 'fails' => 0, 'next_try' => 0 );
		}
		return $s;
	}

	/** Timestamp at which the n-th article (0-based) of today is due. */
	public static function slot_time( $n ) {
		$per   = max( 1, min( 5, (int) HAB_Settings::get( 'per_day' ) ) );
		$start = new DateTimeImmutable( 'today ' . (int) HAB_Settings::get( 'start_hour' ) . ':00', wp_timezone() );
		$span  = ( (int) HAB_Settings::get( 'end_hour' ) - (int) HAB_Settings::get( 'start_hour' ) ) * HOUR_IN_SECONDS;
		$jit   = crc32( wp_date( 'Ymd' ) . $n ) % 1200; // 0-20 min, so times look organic and differ daily.
		return $start->getTimestamp() + (int) floor( $span / $per * $n ) + $jit;
	}

	public static function next_due() {
		$s = self::state();
		if ( $s['done'] >= (int) HAB_Settings::get( 'per_day' ) ) {
			return null;
		}
		return max( self::slot_time( $s['done'] ), $s['next_try'] );
	}

	public static function tick() {
		$job = get_option( 'hab_job' );
		if ( ! $job ) {
			if ( ! HAB_Settings::get( 'enabled' ) ) {
				return;
			}
			$due = self::next_due();
			if ( null === $due || time() < $due ) {
				return;
			}
			$job = self::new_job();
		}
		self::process( $job );
	}

	public static function new_job( $manual = false ) {
		return array( 'stage' => 'topic', 'tries' => 0, 'manual' => $manual, 'started' => time() );
	}

	public static function start_manual() {
		if ( get_option( 'hab_job' ) ) {
			return false;
		}
		update_option( 'hab_job', self::new_job( true ), false );
		self::kick();
		return true;
	}

	/**
	 * Start the next step right now in its own PHP request, without waiting for the next cron tick.
	 *
	 * Uses its own one-off hook (hab_step) because WordPress silently drops a single event when an
	 * identical hook is already scheduled within 10 minutes, which the recurring hab_tick always is.
	 * The request goes to wp-cron.php because shared hosts typically kill admin-ajax.php requests
	 * after about a minute but let cron requests run for minutes.
	 */
	public static function kick() {
		if ( ! wp_next_scheduled( 'hab_step' ) ) {
			wp_schedule_single_event( time(), 'hab_step' );
		}
		wp_remote_post( site_url( 'wp-cron.php?doing_wp_cron=' . sprintf( '%.22F', microtime( true ) ) ), array(
			'timeout'   => 0.01,
			'blocking'  => false,
			'sslverify' => apply_filters( 'https_local_ssl_verify', false ),
		) );
	}

	private static function process( array $job ) {
		if ( get_transient( 'hab_lock' ) ) {
			return;
		}
		set_transient( 'hab_lock', 1, 5 * MINUTE_IN_SECONDS );
		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 280 );
		}
		ignore_user_abort( true );
		// If the host kills this request, leave a trace instead of failing silently.
		$stage = $job['stage'];
		register_shutdown_function( function () use ( $stage ) {
			$e = error_get_last();
			if ( $e && in_array( $e['type'], array( E_ERROR, E_CORE_ERROR, E_COMPILE_ERROR, E_PARSE ), true ) ) {
				HAB_Log::add( "PHP fatal during stage '{$stage}': {$e['message']}", 'error' );
				delete_transient( 'hab_lock' );
			}
		} );
		try {
			HAB_Pipeline::run_stage( $job );
			$job['tries'] = 0;
			if ( 'done' === $job['stage'] ) {
				$s = self::state();
				$s['done']++;
				update_option( 'hab_state', $s, false );
				delete_option( 'hab_job' );
				// Another article already due (e.g. catching up after downtime)? Start it straight away.
				$due = HAB_Settings::get( 'enabled' ) ? self::next_due() : null;
				if ( null !== $due && time() >= $due ) {
					add_action( 'shutdown', array( __CLASS__, 'kick' ) );
				}
			} else {
				update_option( 'hab_job', $job, false );
				// On shutdown so the lock is released first; the next stage runs in a fresh request.
				add_action( 'shutdown', array( __CLASS__, 'kick' ) );
			}
		} catch ( Throwable $e ) {
			$job['tries']++;
			HAB_Log::add( "Stage '{$job['stage']}' failed (try {$job['tries']}): " . $e->getMessage(), 'error' );
			if ( $job['tries'] >= 3 ) {
				$s = self::state();
				$s['fails']++;
				// Back off; give up for the day after 6 failed articles.
				$s['next_try'] = $s['fails'] >= 6 ? strtotime( 'tomorrow', time() ) : time() + 30 * MINUTE_IN_SECONDS;
				update_option( 'hab_state', $s, false );
				delete_option( 'hab_job' );
				HAB_Log::add( 'Article abandoned after 3 failed attempts; retrying with a new topic later.', 'error' );
			} else {
				update_option( 'hab_job', $job, false );
				// Retry after a short pause; the 5-minute hab_tick is the safety net.
				add_action( 'shutdown', function () {
					sleep( 20 );
					HAB_Scheduler::kick();
				} );
			}
		}
		delete_transient( 'hab_lock' );
	}
}
