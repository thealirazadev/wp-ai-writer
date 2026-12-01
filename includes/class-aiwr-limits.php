<?php
/**
 * Rate limiter, monthly budget check, and usage counter.
 *
 * @package WP_AI_Writer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Server-side guardrails run before any provider call.
 */
class AIWR_Limits {

	const RATE_PREFIX         = 'aiwr_rl_';
	const RATE_WINDOW_SECONDS = 60;
	const RATE_DEFAULT_LIMIT  = 10;
	const USAGE_OPTION        = 'aiwr_usage';

	/**
	 * Enforce the per-user requests-per-minute limit with a fixed 60s window.
	 *
	 * Windows are aligned to the clock (12:00:00-12:00:59, 12:01:00-12:01:59, ...). Each user's
	 * window is one counter row in the options table, and a request takes a slot with a single
	 * conditional UPDATE, so the "is there room?" check and the increment happen in one statement
	 * under the row lock. Concurrent requests cannot both read the same count and slip past the
	 * limit, which a read-then-write on a transient allowed.
	 *
	 * @param int      $user_id Current user ID.
	 * @param int|null $now     Current Unix time, for tests. Defaults to time().
	 * @return true|WP_Error WP_Error aiwr_rate_limited (429) when the limit is hit.
	 */
	public static function check_rate_limit( $user_id, $now = null ) {
		$limit = (int) apply_filters( 'aiwr_requests_per_minute', self::RATE_DEFAULT_LIMIT );

		if ( $limit <= 0 ) {
			return true;
		}

		$now    = null === $now ? time() : (int) $now;
		$window = intdiv( $now, self::RATE_WINDOW_SECONDS );

		if ( self::claim_rate_slot( (int) $user_id, $window, $limit ) ) {
			return true;
		}

		$retry_after = self::RATE_WINDOW_SECONDS - ( $now % self::RATE_WINDOW_SECONDS );

		return new WP_Error(
			'aiwr_rate_limited',
			sprintf(
				/* translators: %d: number of seconds to wait before retrying. */
				__( 'Too many requests. Please wait %d seconds and try again.', 'wp-ai-writer' ),
				max( 1, $retry_after )
			),
			array( 'status' => 429 )
		);
	}

	/**
	 * Name of the counter row for one user's window.
	 *
	 * @param int $user_id User ID.
	 * @param int $window  Window number (Unix time divided by the window length).
	 * @return string Option name.
	 */
	public static function rate_counter_name( $user_id, $window ) {
		return self::RATE_PREFIX . (int) $user_id . '_' . (int) $window;
	}

	/**
	 * Atomically take one request slot in a user's current window.
	 *
	 * The counter rows are written with direct queries rather than the options API on purpose: the
	 * API reads, compares and writes in separate steps, which is the race this replaces. The rows are
	 * never autoloaded and never read through get_option(), so no option cache can hold a stale copy.
	 *
	 * @param int $user_id User ID.
	 * @param int $window  Window number.
	 * @param int $limit   Requests allowed per window.
	 * @return bool True when a slot was taken, false when the window is full.
	 */
	private static function claim_rate_slot( $user_id, $window, $limit ) {
		global $wpdb;

		$name = self::rate_counter_name( $user_id, $window );

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Atomic counter; caching would reintroduce the race.

		// Create this window's counter at zero. When a concurrent request already created it the
		// duplicate key turns this into a no-op that reports 0 affected rows.
		$created = $wpdb->query(
			$wpdb->prepare(
				"INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '0', 'off')
				ON DUPLICATE KEY UPDATE option_name = option_name",
				$name
			)
		);

		if ( 1 === $created ) {
			// First request of a new window: drop this user's earlier windows so rows do not pile up.
			$wpdb->query(
				$wpdb->prepare(
					"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s AND option_name <> %s",
					$wpdb->esc_like( self::RATE_PREFIX . $user_id . '_' ) . '%',
					$name
				)
			);
		}

		// Take a slot only while the window has room. The check and the increment are one statement,
		// so two requests can never both see the last free slot.
		$claimed = $wpdb->query(
			$wpdb->prepare(
				"UPDATE {$wpdb->options}
				SET option_value = CAST(option_value AS UNSIGNED) + 1
				WHERE option_name = %s AND CAST(option_value AS UNSIGNED) < %d",
				$name,
				$limit
			)
		);

		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $created || false === $claimed ) {
			// A broken counter must not lock every editor out; the monthly budget still applies.
			aiwr_log( 'rate_limit_store_error', array( 'error' => $wpdb->last_error ) );

			return true;
		}

		return 1 === $claimed;
	}

	/**
	 * Enforce the per-site monthly token budget before any provider call.
	 *
	 * @return true|WP_Error WP_Error aiwr_budget_exhausted (403) when the budget is reached.
	 */
	public static function check_budget() {
		$settings = aiwr_get_settings();
		$budget   = (int) $settings['monthly_budget_tokens'];

		if ( $budget <= 0 ) {
			return true;
		}

		$usage = self::get_current_usage();
		$used  = $usage['input_tokens'] + $usage['output_tokens'];

		if ( $used >= $budget ) {
			return new WP_Error(
				'aiwr_budget_exhausted',
				__( 'The monthly usage budget for this site has been reached. Ask an administrator to raise it.', 'wp-ai-writer' ),
				array( 'status' => 403 )
			);
		}

		return true;
	}

	/**
	 * Refresh the current-month counter from the activity log after a completed request.
	 *
	 * Callers record the log row first, so the row for this request is already included. Reading the
	 * total back from the log rather than incrementing the cached value keeps two things honest:
	 * a request that lands while the counter is missing or from a stale month is not counted twice
	 * (the recompute already contains it), and two requests finishing together cannot clobber each
	 * other's increment, which would silently under-count usage against the budget.
	 */
	public static function refresh_usage() {
		$month = gmdate( 'Y-m' );
		$sum   = AIWR_Log::monthly_sum( $month );

		update_option(
			self::USAGE_OPTION,
			array(
				'month'         => $month,
				'input_tokens'  => $sum['input_tokens'],
				'output_tokens' => $sum['output_tokens'],
			),
			false
		);
	}

	/**
	 * Current calendar-month usage counter.
	 *
	 * The counter is an O(1) cache for the budget check. When it is missing or from a stale month it
	 * is recomputed from the activity log, which is the source of truth.
	 *
	 * @return array{month:string,input_tokens:int,output_tokens:int}
	 */
	public static function get_current_usage() {
		$month = gmdate( 'Y-m' );
		$usage = get_option( self::USAGE_OPTION );

		if ( is_array( $usage ) && isset( $usage['month'] ) && $month === $usage['month'] ) {
			return array(
				'month'         => $month,
				'input_tokens'  => isset( $usage['input_tokens'] ) ? (int) $usage['input_tokens'] : 0,
				'output_tokens' => isset( $usage['output_tokens'] ) ? (int) $usage['output_tokens'] : 0,
			);
		}

		$sum   = AIWR_Log::monthly_sum( $month );
		$fresh = array(
			'month'         => $month,
			'input_tokens'  => $sum['input_tokens'],
			'output_tokens' => $sum['output_tokens'],
		);

		update_option( self::USAGE_OPTION, $fresh, false );

		return $fresh;
	}
}
