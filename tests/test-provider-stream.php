<?php
/**
 * Streaming relay tests against a local mock provider.
 *
 * These run the real cURL code path: a PHP built-in web server serves tests/fixtures/mock-provider.php
 * on the loopback interface and the test bootstrap points AIWR_PROVIDER_ENDPOINT at it. If the
 * server cannot be started the tests are skipped rather than failed.
 *
 * @package WP_AI_Writer
 */

/**
 * End-to-end behavior of AIWR_Provider::stream().
 *
 * @covers AIWR_Provider::stream
 */
class AIWR_Test_Provider_Stream extends WP_UnitTestCase {

	/**
	 * Built-in server process handle.
	 *
	 * @var resource|null
	 */
	private static $server = null;

	public static function set_up_before_class() {
		parent::set_up_before_class();

		$parts = wp_parse_url( AIWR_PROVIDER_ENDPOINT );

		if ( ! is_array( $parts ) || '127.0.0.1' !== ( $parts['host'] ?? '' ) || empty( $parts['port'] ) || ! function_exists( 'proc_open' ) ) {
			return;
		}

		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Starts the loopback mock provider for this test class only.
		self::$server = proc_open(
			array( PHP_BINARY, '-S', '127.0.0.1:' . $parts['port'], __DIR__ . '/fixtures/mock-provider.php' ),
			array(
				1 => array( 'file', '/dev/null', 'w' ),
				2 => array( 'file', '/dev/null', 'w' ),
			),
			$pipes
		);

		// Wait up to five seconds for the server to accept connections.
		for ( $i = 0; $i < 50; $i++ ) {
			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- Probing the loopback port; refused until the server is up.
			$socket = @fsockopen( '127.0.0.1', (int) $parts['port'], $errno, $errstr, 0.1 );

			if ( $socket ) {
				fclose( $socket ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
				return;
			}

			usleep( 100000 );
		}

		self::stop_server();
	}

	public static function tear_down_after_class() {
		self::stop_server();
		parent::tear_down_after_class();
	}

	private static function stop_server() {
		if ( is_resource( self::$server ) ) {
			proc_terminate( self::$server ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_terminate
			proc_close( self::$server ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_close
		}

		self::$server = null;
	}

	public function set_up() {
		parent::set_up();

		if ( null === self::$server ) {
			$this->markTestSkipped( 'The loopback mock provider could not be started.' );
		}

		update_option(
			AIWR_Settings::OPTION,
			array(
				'api_key' => 'test-secret-key-1234',
				'model'   => 'mock-ok',
			)
		);
	}

	/**
	 * Run a stream and capture both the relayed deltas and anything written to output.
	 *
	 * @param string $scenario Mock scenario, sent as the model name.
	 * @return array{outcome:mixed,deltas:string[],printed:string}
	 */
	private function run_stream( $scenario ) {
		$deltas = array();

		ob_start();
		$outcome = AIWR_Provider::stream(
			array(
				'model'      => $scenario,
				'max_tokens' => 50,
				'messages'   => array(
					array(
						'role'    => 'user',
						'content' => 'Hello',
					),
				),
			),
			function ( $text ) use ( &$deltas ) {
				$deltas[] = $text;
			}
		);
		$printed = (string) ob_get_clean();

		return array(
			'outcome' => $outcome,
			'deltas'  => $deltas,
			'printed' => $printed,
		);
	}

	public function test_deltas_reach_the_callback_in_order() {
		$run = $this->run_stream( 'mock-ok' );

		$this->assertSame( array( '<p>Compost ', 'turns scraps into soil.</p>' ), $run['deltas'] );
	}

	public function test_reported_usage_is_returned() {
		$run = $this->run_stream( 'mock-ok' );

		$this->assertIsArray( $run['outcome'] );
		$this->assertSame(
			array(
				'input_tokens'  => 42,
				'output_tokens' => 9,
			),
			$run['outcome']['usage']
		);
	}

	public function test_raw_provider_frames_are_never_written_to_the_response() {
		$run = $this->run_stream( 'mock-ok' );

		$this->assertSame( '', $run['printed'] );
	}

	public function test_an_upstream_error_body_is_not_written_to_the_response() {
		$run = $this->run_stream( 'mock-http-error' );

		$this->assertWPError( $run['outcome'] );
		$this->assertSame( 'aiwr_provider_error', $run['outcome']->get_error_code() );
		$this->assertSame( '', $run['printed'] );
		$this->assertSame( array(), $run['deltas'] );
	}

	public function test_a_stream_without_a_done_event_is_an_error_after_its_deltas() {
		$run = $this->run_stream( 'mock-no-done' );

		$this->assertCount( 2, $run['deltas'] );
		$this->assertWPError( $run['outcome'] );
	}
}
