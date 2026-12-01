<?php
/**
 * Provider retry and backoff tests.
 *
 * The HTTP layer is mocked with the pre_http_request filter and the backoff delay is filtered to
 * zero, so no request leaves the test and no test sleeps.
 *
 * @package WP_AI_Writer
 */

/**
 * Retry, backoff and error mapping of the non-streaming provider client.
 *
 * @covers AIWR_Provider
 */
class AIWR_Test_Provider_Retry extends WP_UnitTestCase {

	/**
	 * Number of mocked provider calls in the current test.
	 *
	 * @var int
	 */
	private $calls = 0;

	/**
	 * Delays the client asked to wait, in milliseconds, before the filter zeroed them.
	 *
	 * @var int[]
	 */
	private $delays = array();

	public function set_up() {
		parent::set_up();

		update_option(
			AIWR_Settings::OPTION,
			array(
				'api_key' => 'test-secret-key-1234',
				'model'   => 'configured-model',
			)
		);

		$this->calls  = 0;
		$this->delays = array();

		add_filter(
			'aiwr_provider_retry_delay_ms',
			function ( $delay ) {
				$this->delays[] = $delay;
				return 0;
			}
		);
	}

	public function tear_down() {
		remove_all_filters( 'pre_http_request' );
		remove_all_filters( 'aiwr_provider_retry_delay_ms' );
		remove_all_filters( 'aiwr_provider_max_retries' );
		parent::tear_down();
	}

	/**
	 * Mock the provider with a scripted sequence of responses, one per call.
	 *
	 * Each step is either a WP_Error (transport failure) or an array with a status code and optional
	 * headers. The last step repeats if the client calls more often than the script is long.
	 *
	 * @param array $steps Scripted responses.
	 */
	private function script_provider( array $steps ) {
		add_filter(
			'pre_http_request',
			function () use ( $steps ) {
				$step = $steps[ min( $this->calls, count( $steps ) - 1 ) ];
				++$this->calls;

				if ( is_wp_error( $step ) ) {
					return $step;
				}

				$body = 200 === $step['code']
					? wp_json_encode(
						array(
							'content' => 'Generated text.',
							'usage'   => array(
								'input_tokens'  => 10,
								'output_tokens' => 5,
							),
						)
					)
					: '{"error":"upstream detail that must not reach the editor"}';

				return array(
					'response' => array( 'code' => $step['code'] ),
					'headers'  => isset( $step['headers'] ) ? $step['headers'] : array(),
					'body'     => $body,
				);
			}
		);
	}

	private function payload() {
		return array(
			'model'      => 'configured-model',
			'max_tokens' => 100,
			'messages'   => array(
				array(
					'role'    => 'user',
					'content' => 'Hello',
				),
			),
		);
	}

	public function test_a_throttled_request_is_retried_until_it_succeeds() {
		$this->script_provider( array( array( 'code' => 429 ), array( 'code' => 503 ), array( 'code' => 200 ) ) );

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertIsArray( $result );
		$this->assertSame( 'Generated text.', $result['text'] );
		$this->assertSame( 3, $this->calls );
		$this->assertCount( 2, $this->delays );
	}

	public function test_backoff_grows_between_attempts() {
		$this->script_provider( array( array( 'code' => 500 ) ) );

		AIWR_Provider::request( $this->payload() );

		$this->assertSame( 3, $this->calls );
		// Equal jitter: attempt n waits between half and all of 500ms * 2^(n-1).
		$this->assertGreaterThanOrEqual( 250, $this->delays[0] );
		$this->assertLessThanOrEqual( 500, $this->delays[0] );
		$this->assertGreaterThanOrEqual( 500, $this->delays[1] );
		$this->assertLessThanOrEqual( 1000, $this->delays[1] );
	}

	public function test_a_client_error_is_not_retried() {
		$this->script_provider( array( array( 'code' => 400 ), array( 'code' => 200 ) ) );

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertWPError( $result );
		$this->assertSame( 'aiwr_provider_error', $result->get_error_code() );
		$this->assertSame( 1, $this->calls );
	}

	public function test_persistent_server_errors_give_up_after_the_retry_limit() {
		$this->script_provider( array( array( 'code' => 502 ) ) );

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertSame( 'aiwr_provider_error', $result->get_error_code() );
		$this->assertSame( 502, $result->get_error_data()['status'] );
		$this->assertSame( 3, $this->calls );
	}

	public function test_persistent_throttling_maps_to_a_busy_error() {
		$this->script_provider( array( array( 'code' => 429 ) ) );

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertSame( 'aiwr_provider_busy', $result->get_error_code() );
		$this->assertSame( 503, $result->get_error_data()['status'] );
		$this->assertStringNotContainsString( 'upstream detail', $result->get_error_message() );
	}

	public function test_a_short_retry_after_hint_is_honored() {
		$this->script_provider(
			array(
				array(
					'code'    => 429,
					'headers' => array( 'retry-after' => '2' ),
				),
				array( 'code' => 200 ),
			)
		);

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertIsArray( $result );
		$this->assertSame( array( 2000 ), $this->delays );
	}

	public function test_a_long_retry_after_hint_is_passed_on_instead_of_waited_out() {
		$this->script_provider(
			array(
				array(
					'code'    => 429,
					'headers' => array( 'retry-after' => '120' ),
				),
			)
		);

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertSame( 1, $this->calls );
		$this->assertSame( 'aiwr_provider_busy', $result->get_error_code() );
		$this->assertSame( 120, $result->get_error_data()['retry_after'] );
	}

	public function test_a_connection_failure_is_retried() {
		$this->script_provider(
			array(
				new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to host' ),
				array( 'code' => 200 ),
			)
		);

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertIsArray( $result );
		$this->assertSame( 2, $this->calls );
	}

	public function test_a_timeout_is_not_retried() {
		$this->script_provider(
			array(
				new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 60000 milliseconds' ),
				array( 'code' => 200 ),
			)
		);

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertSame( 'aiwr_provider_timeout', $result->get_error_code() );
		$this->assertSame( 1, $this->calls );
	}

	public function test_retries_can_be_disabled() {
		add_filter( 'aiwr_provider_max_retries', '__return_zero' );
		$this->script_provider( array( array( 'code' => 503 ), array( 'code' => 200 ) ) );

		$result = AIWR_Provider::request( $this->payload() );

		$this->assertSame( 'aiwr_provider_busy', $result->get_error_code() );
		$this->assertSame( 1, $this->calls );
	}

	public function test_retry_after_accepts_seconds_and_http_dates() {
		$now = 1767225600; // 2026-01-01 00:00:00 UTC.

		$this->assertSame( 3000, AIWR_Provider::parse_retry_after( '3', $now ) );
		$this->assertSame( 0, AIWR_Provider::parse_retry_after( '0', $now ) );
		$this->assertSame( 30000, AIWR_Provider::parse_retry_after( 'Thu, 01 Jan 2026 00:00:30 GMT', $now ) );
		$this->assertSame( 0, AIWR_Provider::parse_retry_after( 'Wed, 31 Dec 2025 23:59:00 GMT', $now ) );
		$this->assertSame( 4000, AIWR_Provider::parse_retry_after( array( '4' ), $now ) );
		$this->assertNull( AIWR_Provider::parse_retry_after( '', $now ) );
		$this->assertNull( AIWR_Provider::parse_retry_after( 'soon', $now ) );
		$this->assertNull( AIWR_Provider::parse_retry_after( null, $now ) );
		$this->assertSame( 86400000, AIWR_Provider::parse_retry_after( '99999999999999999999', $now ) );
	}

	public function test_only_transient_statuses_are_retryable() {
		foreach ( array( 408, 429, 500, 502, 503, 504, 529 ) as $status ) {
			$this->assertTrue( AIWR_Provider::is_retryable_status( $status ), (string) $status );
		}

		foreach ( array( 400, 401, 403, 404, 413, 422 ) as $status ) {
			$this->assertFalse( AIWR_Provider::is_retryable_status( $status ), (string) $status );
		}
	}
}
