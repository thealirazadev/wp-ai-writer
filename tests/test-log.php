<?php
/**
 * Log, migration, and uninstall tests.
 *
 * @package WP_AI_Writer
 */

/**
 * Activity log writes, queries, migration, and uninstall cleanup.
 *
 * @covers AIWR_Log
 */
class AIWR_Test_Log extends WP_UnitTestCase {

	private function insert_row( $overrides = array() ) {
		return AIWR_Log::record(
			array_merge(
				array(
					'user_id'       => 1,
					'action'        => 'draft',
					'model'         => 'a-model',
					'input_tokens'  => 100,
					'output_tokens' => 50,
					'cost_estimate' => 0.5,
					'status'        => 'success',
					'duration_ms'   => 120,
				),
				$overrides
			)
		);
	}

	public function test_record_inserts_a_row() {
		$id = $this->insert_row();

		$this->assertIsInt( $id );
		$this->assertGreaterThan( 0, $id );
		$this->assertSame( 1, $this->count_rows() );
	}

	public function test_record_stores_null_cost() {
		$this->insert_row( array( 'cost_estimate' => null ) );

		global $wpdb;
		$table = AIWR_Log::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$cost = $wpdb->get_var( "SELECT cost_estimate FROM {$table} ORDER BY id DESC LIMIT 1" );

		$this->assertNull( $cost );
	}

	public function test_monthly_sum_totals_current_month() {
		$this->insert_row(
			array(
				'input_tokens'  => 10,
				'output_tokens' => 5,
			)
		);
		$this->insert_row(
			array(
				'input_tokens'  => 20,
				'output_tokens' => 7,
			)
		);

		$sum = AIWR_Log::monthly_sum( gmdate( 'Y-m' ) );

		$this->assertSame( 30, $sum['input_tokens'] );
		$this->assertSame( 12, $sum['output_tokens'] );
	}

	public function test_monthly_sum_ignores_other_months() {
		$this->insert_row( array( 'input_tokens' => 99 ) );

		$sum = AIWR_Log::monthly_sum( '2000-01' );

		$this->assertSame( 0, $sum['input_tokens'] );
	}

	public function test_get_page_orders_newest_first_and_paginates() {
		for ( $i = 0; $i < 25; $i++ ) {
			$this->insert_row( array( 'duration_ms' => $i ) );
		}

		$first  = AIWR_Log::get_page( 20, 0 );
		$second = AIWR_Log::get_page( 20, 20 );

		$this->assertCount( 20, $first );
		$this->assertCount( 5, $second );
		$this->assertGreaterThan(
			(int) $second[0]['id'],
			(int) $first[0]['id'],
			'The first page should hold the newest rows.'
		);
	}

	public function test_total_count() {
		$this->insert_row();
		$this->insert_row();

		$this->assertSame( 2, AIWR_Log::total_count() );
	}

	public function test_prune_older_than_deletes_strictly_older_rows() {
		$old      = $this->insert_row();
		$boundary = $this->insert_row();
		$recent   = $this->insert_row();

		// The cutoff for a 30-day window sits 30 days back. A one-hour margin keeps the boundary
		// assertion clear of sub-second drift while the prune recomputes the cutoff.
		$this->backdate( $old, 30 * DAY_IN_SECONDS + HOUR_IN_SECONDS );
		$this->backdate( $boundary, 30 * DAY_IN_SECONDS - HOUR_IN_SECONDS );

		$deleted = AIWR_Log::prune_older_than( 30 );

		$this->assertSame( 1, $deleted );
		$this->assertFalse( $this->row_exists( $old ) );
		$this->assertTrue( $this->row_exists( $boundary ) );
		$this->assertTrue( $this->row_exists( $recent ) );
	}

	public function test_prune_older_than_zero_keeps_all_rows() {
		$id = $this->insert_row();
		$this->backdate( $id, 3650 * DAY_IN_SECONDS );

		$this->assertSame( 0, AIWR_Log::prune_older_than( 0 ) );
		$this->assertTrue( $this->row_exists( $id ) );
	}

	public function test_scheduled_prune_uses_the_retention_setting() {
		update_option(
			AIWR_Settings::OPTION,
			array_merge( AIWR_Settings::defaults(), array( 'log_retention_days' => 15 ) )
		);

		$old   = $this->insert_row();
		$fresh = $this->insert_row();
		// 45 days is past the 15-day setting, inside the 90-day default, and always a prior
		// calendar month, which the scheduled prune never protects.
		$this->backdate( $old, 45 * DAY_IN_SECONDS );

		AIWR_Log::run_scheduled_prune();

		$this->assertFalse( $this->row_exists( $old ) );
		$this->assertTrue( $this->row_exists( $fresh ) );
	}

	public function test_scheduled_prune_keeps_current_month_rows_for_the_budget() {
		update_option(
			AIWR_Settings::OPTION,
			array_merge( AIWR_Settings::defaults(), array( 'log_retention_days' => 1 ) )
		);

		$month_start = gmdate( 'Y-m-01 00:00:00' );
		$this_month  = $this->insert_row(
			array(
				'input_tokens'  => 10,
				'output_tokens' => 5,
			)
		);
		$last_month  = $this->insert_row();
		$this->set_created_at( $this_month, $month_start );
		$this->backdate( $last_month, 60 * DAY_IN_SECONDS );

		AIWR_Log::run_scheduled_prune();

		$this->assertTrue( $this->row_exists( $this_month ) );
		$this->assertFalse( $this->row_exists( $last_month ) );

		$usage = AIWR_Limits::get_current_usage();
		$this->assertSame( 10, $usage['input_tokens'] );
		$this->assertSame( 5, $usage['output_tokens'] );
	}

	public function test_effective_retention_days_never_cuts_into_the_current_month() {
		$month_start = (int) strtotime( gmdate( 'Y-m-01 00:00:00' ) . ' UTC' );

		foreach ( array( 1, 7, 30 ) as $days ) {
			$effective = AIWR_Log::effective_retention_days( $days );
			$this->assertGreaterThanOrEqual( $days, $effective );
			$this->assertLessThanOrEqual( $month_start, time() - $effective * DAY_IN_SECONDS );
		}

		$this->assertSame( 0, AIWR_Log::effective_retention_days( 0 ) );
		$this->assertSame( 365, AIWR_Log::effective_retention_days( 365 ) );
	}

	public function test_scheduled_prune_refreshes_the_usage_counter() {
		update_option(
			AIWR_Settings::OPTION,
			array_merge( AIWR_Settings::defaults(), array( 'log_retention_days' => 30 ) )
		);

		$kept  = $this->insert_row(
			array(
				'input_tokens'  => 10,
				'output_tokens' => 5,
			)
		);
		$stale = $this->insert_row(
			array(
				'input_tokens'  => 100,
				'output_tokens' => 50,
			)
		);
		// 60 days is always older than the 30-day window and always a prior calendar month, so the
		// assertions below do not drift with the date the suite runs on.
		$this->backdate( $stale, 60 * DAY_IN_SECONDS );

		// A deliberately wrong cached counter must be corrected once the prune removes a row.
		update_option(
			AIWR_Limits::USAGE_OPTION,
			array(
				'month'         => gmdate( 'Y-m' ),
				'input_tokens'  => 999,
				'output_tokens' => 999,
			)
		);

		AIWR_Log::run_scheduled_prune();

		$this->assertFalse( $this->row_exists( $stale ) );
		$this->assertTrue( $this->row_exists( $kept ) );

		$usage = AIWR_Limits::get_current_usage();
		$this->assertSame( 10, $usage['input_tokens'] );
		$this->assertSame( 5, $usage['output_tokens'] );
	}

	public function test_scheduled_prune_leaves_the_counter_untouched_when_nothing_is_deleted() {
		update_option(
			AIWR_Settings::OPTION,
			array_merge( AIWR_Settings::defaults(), array( 'log_retention_days' => 30 ) )
		);

		$this->insert_row(
			array(
				'input_tokens'  => 10,
				'output_tokens' => 5,
			)
		);

		// A wrong counter must survive a prune that removes nothing (the refresh is skipped).
		update_option(
			AIWR_Limits::USAGE_OPTION,
			array(
				'month'         => gmdate( 'Y-m' ),
				'input_tokens'  => 999,
				'output_tokens' => 999,
			)
		);

		AIWR_Log::run_scheduled_prune();

		$usage = AIWR_Limits::get_current_usage();
		$this->assertSame( 999, $usage['input_tokens'] );
		$this->assertSame( 999, $usage['output_tokens'] );
	}

	private function backdate( $id, $seconds_ago ) {
		global $wpdb;
		$table = AIWR_Log::table();
		$when  = gmdate( 'Y-m-d H:i:s', time() - (int) $seconds_ago );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s WHERE id = %d", $when, $id ) );
	}

	private function set_created_at( $id, $when ) {
		global $wpdb;
		$table = AIWR_Log::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$wpdb->query( $wpdb->prepare( "UPDATE {$table} SET created_at = %s WHERE id = %d", $when, $id ) );
	}

	private function row_exists( $id ) {
		global $wpdb;
		$table = AIWR_Log::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$table} WHERE id = %d", $id ) ) > 0;
	}

	public function test_migration_created_table_and_version() {
		global $wpdb;
		$table = AIWR_Log::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );

		$this->assertSame( $table, $found );
		$this->assertSame( AIWR_Migrations::DB_VERSION, get_option( AIWR_Migrations::VERSION_OPTION ) );
	}

	/**
	 * An up-to-date site learns that from the autoloaded options, so a page view spends no query on
	 * the migration check.
	 */
	public function test_up_to_date_migration_check_runs_no_query() {
		global $wpdb;

		AIWR_Migrations::maybe_upgrade();

		// A new request: only the autoloaded options are in memory.
		wp_cache_delete( AIWR_Migrations::VERSION_OPTION, 'options' );
		wp_cache_delete( 'alloptions', 'options' );
		wp_load_alloptions();

		$before = $wpdb->num_queries;
		AIWR_Migrations::maybe_upgrade();

		$this->assertSame( $before, $wpdb->num_queries );
	}

	/**
	 * A version option stored with autoload off by 0.1.0 is switched to autoload.
	 */
	public function test_non_autoloaded_version_option_is_switched_to_autoload() {
		global $wpdb;

		update_option( AIWR_Migrations::VERSION_OPTION, AIWR_Migrations::DB_VERSION, false );
		wp_set_option_autoload( AIWR_Migrations::VERSION_OPTION, false );

		AIWR_Migrations::maybe_upgrade();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$autoload = $wpdb->get_var( $wpdb->prepare( "SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", AIWR_Migrations::VERSION_OPTION ) );

		$this->assertContains( $autoload, array( 'yes', 'on', 'auto-on' ) );
		$this->assertSame( AIWR_Migrations::DB_VERSION, get_option( AIWR_Migrations::VERSION_OPTION ) );
	}

	/**
	 * The log screen loads the authors of a page in one go, so rendering the User column costs no
	 * query per row.
	 */
	public function test_log_screen_loads_authors_without_a_query_per_row() {
		global $wpdb;

		foreach ( self::factory()->user->create_many( 5 ) as $user_id ) {
			AIWR_Log::record(
				array(
					'user_id' => $user_id,
					'action'  => 'draft',
					'status'  => 'success',
				)
			);
		}

		wp_cache_flush();
		set_current_screen( 'tools_page_aiwr-log' );
		require_once AIWR_PATH . 'includes/class-aiwr-log-table.php';

		$table = new AIWR_Log_Table();
		$table->prepare_items();

		$user_queries = array();
		$collect      = static function ( $query ) use ( &$user_queries, $wpdb ) {
			if ( false !== strpos( $query, $wpdb->users ) || false !== strpos( $query, $wpdb->usermeta ) ) {
				$user_queries[] = $query;
			}

			return $query;
		};

		add_filter( 'query', $collect );
		ob_start();
		$table->display_rows();
		ob_end_clean();
		remove_filter( 'query', $collect );

		$this->assertSame( array(), $user_queries );
	}

	public function test_uninstall_removes_table_options_and_transients() {
		global $wpdb;

		update_option( 'aiwr_settings', array( 'api_key' => 'secret' ) );
		update_option( 'aiwr_usage', array( 'month' => gmdate( 'Y-m' ) ) );
		AIWR_Limits::check_rate_limit( 9 );
		// A counter left behind by the transient-based limiter of earlier versions.
		set_transient(
			'aiwr_rl_9',
			array(
				'count'        => 1,
				'window_start' => time(),
			),
			60
		);

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'wp-ai-writer/wp-ai-writer.php' );
		}

		// The test case rewrites CREATE/DROP TABLE into their TEMPORARY forms, which would turn the
		// uninstall drop into a no-op against the real table and quietly pass the assertion below.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertFalse( get_option( 'aiwr_settings' ) );
		$this->assertFalse( get_option( 'aiwr_usage' ) );
		$this->assertFalse( get_option( AIWR_Migrations::VERSION_OPTION ) );

		$table = AIWR_Log::table();
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$this->assertNull( $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$transients = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( '_transient_aiwr_rl_' ) . '%' ) );
		$this->assertSame( 0, $transients );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counters = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'aiwr_rl_' ) . '%' ) );
		$this->assertSame( 0, $counters );

		// Recreate the table so later tests keep a clean schema.
		AIWR_Migrations::maybe_upgrade();
	}

	/**
	 * Every site of a network keeps its own table, settings and counters, so uninstall must reach
	 * all of them, not only the site the request happens to run on.
	 *
	 * @group multisite
	 */
	public function test_uninstall_cleans_every_site_of_a_network() {
		global $wpdb;

		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Runs only with WP_MULTISITE=1.' );
		}

		$site_id = self::factory()->blog->create();

		switch_to_blog( $site_id );
		AIWR_Migrations::maybe_upgrade();
		update_option( 'aiwr_settings', array( 'api_key' => 'other-site-secret' ) );
		update_option( 'aiwr_usage', array( 'month' => gmdate( 'Y-m' ) ) );
		AIWR_Limits::check_rate_limit( 9 );
		$site_table = AIWR_Log::table();
		restore_current_blog();

		update_option( 'aiwr_settings', array( 'api_key' => 'main-site-secret' ) );

		if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
			define( 'WP_UNINSTALL_PLUGIN', 'wp-ai-writer/wp-ai-writer.php' );
		}

		// As in the single-site test: let the uninstall DROP reach the real main-site table, and let
		// the migration below recreate it as a real table for later tests.
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );

		require dirname( __DIR__ ) . '/uninstall.php';

		$this->assertFalse( get_option( 'aiwr_settings' ) );
		$this->assertFalse( get_blog_option( $site_id, 'aiwr_settings' ) );
		$this->assertFalse( get_blog_option( $site_id, 'aiwr_usage' ) );
		$this->assertFalse( get_blog_option( $site_id, AIWR_Migrations::VERSION_OPTION ) );

		switch_to_blog( $site_id );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$counters = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s", $wpdb->esc_like( 'aiwr_rl_' ) . '%' ) );
		restore_current_blog();
		$this->assertSame( 0, $counters );

		$suppress = $wpdb->suppress_errors( true );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		$found = $wpdb->query( "SELECT 1 FROM {$site_table} LIMIT 1" );
		$wpdb->suppress_errors( $suppress );
		$this->assertFalse( $found, 'The second site keeps its log table.' );

		// Recreate the main-site table so later tests keep a clean schema.
		AIWR_Migrations::maybe_upgrade();
	}

	private function count_rows() {
		global $wpdb;
		$table = AIWR_Log::table();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
		return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$table}" );
	}
}
