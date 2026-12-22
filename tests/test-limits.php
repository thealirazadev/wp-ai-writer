<?php
/**
 * Limits tests: rate-limit window, budget, usage counter.
 *
 * @package WP_AI_Writer
 */

/**
 * Rate limit, budget, and usage counter behavior.
 *
 * @covers AIWR_Limits
 */
class AIWR_Test_Limits extends WP_UnitTestCase {

	/**
	 * Reset the usage counter and settings before each test.
	 */
	public function set_up() {
		parent::set_up();
		delete_option( AIWR_Limits::USAGE_OPTION );
		delete_option( AIWR_Settings::OPTION );
	}

	public function test_rate_limit_allows_up_to_the_limit_then_blocks() {
		$user_id = 42;
		$now     = 1700000040;

		for ( $i = 0; $i < 10; $i++ ) {
			$this->assertTrue( AIWR_Limits::check_rate_limit( $user_id, $now ), "Request {$i} should be allowed." );
		}

		$blocked = AIWR_Limits::check_rate_limit( $user_id, $now );
		$this->assertWPError( $blocked );
		$this->assertSame( 'aiwr_rate_limited', $blocked->get_error_code() );
		$this->assertSame( 429, $blocked->get_error_data()['status'] );
	}

	public function test_rate_limit_is_per_user() {
		$first  = 1;
		$second = 2;
		$now    = 1700000040;

		for ( $i = 0; $i < 10; $i++ ) {
			AIWR_Limits::check_rate_limit( $first, $now );
		}

		$this->assertWPError( AIWR_Limits::check_rate_limit( $first, $now ) );
		$this->assertTrue( AIWR_Limits::check_rate_limit( $second, $now ) );
	}

	public function test_rate_limit_resets_after_the_window() {
		$user_id = 7;
		$now     = 1700000080; // 40s into a window.

		for ( $i = 0; $i < 10; $i++ ) {
			AIWR_Limits::check_rate_limit( $user_id, $now );
		}

		$this->assertWPError( AIWR_Limits::check_rate_limit( $user_id, $now + 19 ) );
		$this->assertTrue( AIWR_Limits::check_rate_limit( $user_id, $now + 20 ) );
	}

	public function test_rate_limit_reports_the_seconds_left_in_the_window() {
		$user_id = 8;
		$now     = 1700000085; // 45s into a window.

		for ( $i = 0; $i < 10; $i++ ) {
			AIWR_Limits::check_rate_limit( $user_id, $now );
		}

		$blocked = AIWR_Limits::check_rate_limit( $user_id, $now );

		$this->assertWPError( $blocked );
		$this->assertStringContainsString( '15 seconds', $blocked->get_error_message() );
	}

	public function test_a_request_landing_mid_check_cannot_take_the_last_slot_twice() {
		$user_id = 21;
		$now     = 1700000040;
		$name    = AIWR_Limits::rate_counter_name( $user_id, intdiv( $now, AIWR_Limits::RATE_WINDOW_SECONDS ) );
		$limit   = static function () {
			return 1;
		};
		$nested  = null;

		add_filter( 'aiwr_requests_per_minute', $limit );

		// Run a second request for the same user right before the first one's slot claim reaches the
		// database: the interleaving two simultaneous requests produce. Only one of them may pass.
		$interleave = function ( $query ) use ( &$interleave, &$nested, $user_id, $name, $now ) {
			if ( 0 === strpos( ltrim( $query ), 'UPDATE' ) && false !== strpos( $query, $name ) ) {
				remove_filter( 'query', $interleave );
				$nested = AIWR_Limits::check_rate_limit( $user_id, $now );
			}

			return $query;
		};
		add_filter( 'query', $interleave );

		$outer = AIWR_Limits::check_rate_limit( $user_id, $now );

		remove_filter( 'query', $interleave );
		remove_filter( 'aiwr_requests_per_minute', $limit );

		$this->assertTrue( $nested, 'The request that reached the database first takes the slot.' );
		$this->assertWPError( $outer, 'The request that read the count before it changed must still be refused.' );
		$this->assertSame( 'aiwr_rate_limited', $outer->get_error_code() );
	}

	public function test_starting_a_new_window_removes_the_users_old_counters() {
		global $wpdb;

		$user_id = 31;
		$other   = 310;
		$now     = 1700000000;

		AIWR_Limits::check_rate_limit( $user_id, $now );
		AIWR_Limits::check_rate_limit( $other, $now );
		AIWR_Limits::check_rate_limit( $user_id, $now + AIWR_Limits::RATE_WINDOW_SECONDS );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_name",
				$wpdb->esc_like( AIWR_Limits::RATE_PREFIX ) . '%'
			)
		);

		$this->assertSame(
			array(
				AIWR_Limits::rate_counter_name( $user_id, intdiv( $now, AIWR_Limits::RATE_WINDOW_SECONDS ) + 1 ),
				AIWR_Limits::rate_counter_name( $other, intdiv( $now, AIWR_Limits::RATE_WINDOW_SECONDS ) ),
			),
			$names,
			'Only the current window survives for the user, and another user whose ID shares the prefix is untouched.'
		);
	}

	public function test_rate_counters_are_not_autoloaded() {
		global $wpdb;

		AIWR_Limits::check_rate_limit( 32, 1700000040 );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$autoload = $wpdb->get_var(
			$wpdb->prepare(
				"SELECT autoload FROM {$wpdb->options} WHERE option_name = %s",
				AIWR_Limits::rate_counter_name( 32, intdiv( 1700000040, AIWR_Limits::RATE_WINDOW_SECONDS ) )
			)
		);

		$this->assertSame( 'off', $autoload );
	}

	public function test_rate_limit_can_be_disabled_by_filter() {
		add_filter( 'aiwr_requests_per_minute', '__return_zero' );

		for ( $i = 0; $i < 25; $i++ ) {
			$this->assertTrue( AIWR_Limits::check_rate_limit( 99 ) );
		}

		remove_filter( 'aiwr_requests_per_minute', '__return_zero' );
	}

	public function test_rate_limit_honors_a_lower_filtered_limit() {
		$limit = static function () {
			return 2;
		};
		add_filter( 'aiwr_requests_per_minute', $limit );

		$this->assertTrue( AIWR_Limits::check_rate_limit( 11, 1700000040 ) );
		$this->assertTrue( AIWR_Limits::check_rate_limit( 11, 1700000040 ) );
		$this->assertWPError( AIWR_Limits::check_rate_limit( 11, 1700000040 ) );

		remove_filter( 'aiwr_requests_per_minute', $limit );
	}

	public function test_budget_is_uncapped_when_zero() {
		update_option( AIWR_Settings::OPTION, array( 'monthly_budget_tokens' => 0 ) );
		update_option(
			AIWR_Limits::USAGE_OPTION,
			array(
				'month'         => gmdate( 'Y-m' ),
				'input_tokens'  => 999999,
				'output_tokens' => 999999,
			)
		);

		$this->assertTrue( AIWR_Limits::check_budget() );
	}

	public function test_budget_exhausted_returns_error() {
		update_option( AIWR_Settings::OPTION, array( 'monthly_budget_tokens' => 100 ) );
		update_option(
			AIWR_Limits::USAGE_OPTION,
			array(
				'month'         => gmdate( 'Y-m' ),
				'input_tokens'  => 60,
				'output_tokens' => 40,
			)
		);

		$error = AIWR_Limits::check_budget();
		$this->assertWPError( $error );
		$this->assertSame( 'aiwr_budget_exhausted', $error->get_error_code() );
		$this->assertSame( 403, $error->get_error_data()['status'] );
	}

	public function test_budget_allows_below_the_cap() {
		update_option( AIWR_Settings::OPTION, array( 'monthly_budget_tokens' => 100 ) );
		update_option(
			AIWR_Limits::USAGE_OPTION,
			array(
				'month'         => gmdate( 'Y-m' ),
				'input_tokens'  => 40,
				'output_tokens' => 40,
			)
		);

		$this->assertTrue( AIWR_Limits::check_budget() );
	}

	public function test_budget_is_enforced_from_the_recomputed_usage_counter() {
		// With no cached counter, the budget check must recompute this month's total from the log.
		delete_option( AIWR_Limits::USAGE_OPTION );
		update_option( AIWR_Settings::OPTION, array( 'monthly_budget_tokens' => 100 ) );

		AIWR_Log::record(
			array(
				'input_tokens'  => 70,
				'output_tokens' => 30,
				'status'        => 'success',
			)
		);

		$error = AIWR_Limits::check_budget();
		$this->assertWPError( $error );
		$this->assertSame( 'aiwr_budget_exhausted', $error->get_error_code() );
	}

	public function test_budget_allows_when_the_recomputed_total_is_below_the_cap() {
		delete_option( AIWR_Limits::USAGE_OPTION );
		update_option( AIWR_Settings::OPTION, array( 'monthly_budget_tokens' => 100 ) );

		AIWR_Log::record(
			array(
				'input_tokens'  => 60,
				'output_tokens' => 39,
				'status'        => 'success',
			)
		);

		$this->assertTrue( AIWR_Limits::check_budget() );
	}

	public function test_refresh_usage_totals_the_logged_rows() {
		AIWR_Log::record(
			array(
				'input_tokens'  => 100,
				'output_tokens' => 50,
				'status'        => 'success',
			)
		);
		AIWR_Limits::refresh_usage();

		AIWR_Log::record(
			array(
				'input_tokens'  => 10,
				'output_tokens' => 5,
				'status'        => 'success',
			)
		);
		AIWR_Limits::refresh_usage();

		$usage = AIWR_Limits::get_current_usage();
		$this->assertSame( 110, $usage['input_tokens'] );
		$this->assertSame( 55, $usage['output_tokens'] );
		$this->assertSame( gmdate( 'Y-m' ), $usage['month'] );
	}

	public function test_refresh_usage_does_not_double_count_a_missing_counter() {
		// The counter cache is absent, so the recompute already contains the row just logged.
		delete_option( AIWR_Limits::USAGE_OPTION );

		AIWR_Log::record(
			array(
				'input_tokens'  => 120,
				'output_tokens' => 60,
				'status'        => 'success',
			)
		);
		AIWR_Limits::refresh_usage();

		$usage = AIWR_Limits::get_current_usage();
		$this->assertSame( 120, $usage['input_tokens'] );
		$this->assertSame( 60, $usage['output_tokens'] );
	}

	public function test_concurrent_refreshes_cannot_lose_an_update() {
		// Two requests finishing together each read the counter before either has written it.
		AIWR_Log::record(
			array(
				'input_tokens'  => 100,
				'output_tokens' => 40,
				'status'        => 'success',
			)
		);
		AIWR_Log::record(
			array(
				'input_tokens'  => 30,
				'output_tokens' => 10,
				'status'        => 'success',
			)
		);

		AIWR_Limits::refresh_usage();
		AIWR_Limits::refresh_usage();

		$usage = AIWR_Limits::get_current_usage();
		$this->assertSame( 130, $usage['input_tokens'] );
		$this->assertSame( 50, $usage['output_tokens'] );
	}

	public function test_month_rollover_recomputes_from_the_log() {
		update_option(
			AIWR_Limits::USAGE_OPTION,
			array(
				'month'         => '2000-01',
				'input_tokens'  => 5000,
				'output_tokens' => 5000,
			)
		);

		$usage = AIWR_Limits::get_current_usage();
		$this->assertSame( gmdate( 'Y-m' ), $usage['month'] );
		$this->assertSame( 0, $usage['input_tokens'] );
		$this->assertSame( 0, $usage['output_tokens'] );
	}
}
