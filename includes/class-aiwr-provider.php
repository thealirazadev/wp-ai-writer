<?php
/**
 * Provider HTTP client: non-streaming request, streaming relay, capability check.
 *
 * Everything provider-specific lives here and nowhere else: the endpoint, the auth header, the
 * request body shape, and the response parsing. Keeping it confined means the rest of the plugin,
 * and the browser contract, stay provider-independent.
 *
 * @package WP_AI_Writer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Talks to the configured LLM provider API.
 */
class AIWR_Provider {

	const REQUEST_TIMEOUT = 60;

	/**
	 * Retries after the first attempt, for overload and transient failures. Filterable, capped at 5.
	 */
	const DEFAULT_MAX_RETRIES = 2;

	/**
	 * First backoff step in milliseconds; each further attempt doubles it, with jitter.
	 */
	const RETRY_BASE_DELAY_MS = 500;

	/**
	 * Longest single wait. A Retry-After hint above this is not waited out: the editor gets a busy
	 * error carrying the hint instead of a request that hangs.
	 */
	const RETRY_MAX_DELAY_MS = 8000;

	/**
	 * No new attempt starts once this many seconds have passed since the first one, so retries only
	 * cover fast failures and never stack several full timeouts inside one editor request.
	 */
	const RETRY_WINDOW_SECONDS = 30;

	/**
	 * Upstream statuses that mean "try again shortly" rather than "this request is wrong".
	 */
	const RETRYABLE_STATUSES = array( 408, 429, 500, 502, 503, 504, 529 );

	/**
	 * Upstream statuses that mean the provider is overloaded or throttling this key.
	 */
	const BUSY_STATUSES = array( 429, 503, 529 );

	/**
	 * Send a non-streaming generation request and return the normalized result.
	 *
	 * @param array $payload {
	 *     Provider payload.
	 *
	 *     @type string $model      Model identifier.
	 *     @type int    $max_tokens Maximum output tokens.
	 *     @type array  $messages   Ordered message array.
	 * }
	 * @return array|WP_Error Array with 'text' and 'usage' keys, or a mapped WP_Error.
	 */
	public static function request( array $payload ) {
		$settings = aiwr_get_settings();
		$args     = array(
			'headers' => self::headers( $settings['api_key'] ),
			'body'    => wp_json_encode( self::build_body( $payload, false ) ),
			'timeout' => self::REQUEST_TIMEOUT,
		);
		$started  = microtime( true );

		for ( $attempt = 1; ; ++$attempt ) {
			$response = wp_remote_post( AIWR_PROVIDER_ENDPOINT, $args );

			if ( is_wp_error( $response ) ) {
				// A timeout has already cost the full request timeout; repeating it would leave the
				// editor waiting minutes. Connection-level failures are cheap and usually transient.
				if ( ! self::is_timeout( $response ) && self::wait_before_retry( $attempt, $started, 0, null ) ) {
					continue;
				}

				return self::transport_error( $response );
			}

			$status = (int) wp_remote_retrieve_response_code( $response );
			$body   = wp_remote_retrieve_body( $response );

			if ( $status >= 200 && $status < 300 ) {
				break;
			}

			$retry_after = self::parse_retry_after( wp_remote_retrieve_header( $response, 'retry-after' ) );

			aiwr_log(
				'provider_http_error',
				array(
					'status'  => $status,
					'attempt' => $attempt,
					'body'    => self::snippet( $body ),
				)
			);

			if ( self::is_retryable_status( $status ) && self::wait_before_retry( $attempt, $started, $status, $retry_after ) ) {
				continue;
			}

			return self::http_error( $status, $retry_after );
		}

		$data = json_decode( $body, true );

		if ( ! is_array( $data ) ) {
			aiwr_log( 'provider_bad_json', array( 'body' => self::snippet( $body ) ) );
			return self::provider_error();
		}

		return self::parse_response( $data );
	}

	/**
	 * Whether an upstream HTTP status is worth retrying.
	 *
	 * @param int $status HTTP status from the provider.
	 * @return bool
	 */
	public static function is_retryable_status( $status ) {
		return in_array( (int) $status, self::RETRYABLE_STATUSES, true );
	}

	/**
	 * Parse a Retry-After header value into milliseconds.
	 *
	 * Accepts both forms the header allows: a number of seconds or an HTTP date. A date in the past
	 * means "now" (0); anything unparseable is ignored.
	 *
	 * @param mixed $value Raw header value (string, or an array when the header repeats).
	 * @param int   $now   Current Unix time, for tests. Defaults to time().
	 * @return int|null Delay in milliseconds, or null when the header is absent or invalid.
	 */
	public static function parse_retry_after( $value, $now = null ) {
		if ( is_array( $value ) ) {
			$value = reset( $value );
		}

		if ( ! is_scalar( $value ) ) {
			return null;
		}

		$value = trim( (string) $value );

		if ( '' === $value ) {
			return null;
		}

		if ( preg_match( '/^\d+$/', $value ) ) {
			// Clamp before multiplying so an absurd value cannot overflow.
			return (int) min( (int) $value, 86400 ) * 1000;
		}

		$when = strtotime( $value );

		if ( false === $when ) {
			return null;
		}

		$now = null === $now ? time() : (int) $now;

		return max( 0, $when - $now ) * 1000;
	}

	/**
	 * Decide whether another attempt is allowed and, if so, sleep for the backoff delay first.
	 *
	 * @param int      $attempt        The attempt that just failed, starting at 1.
	 * @param float    $started        microtime( true ) at the first attempt.
	 * @param int      $status         Upstream status of the failure, or 0 for a transport error.
	 * @param int|null $retry_after_ms Server-requested delay, when the provider sent one.
	 * @return bool True when the caller should try again, false when it should give up.
	 */
	private static function wait_before_retry( $attempt, $started, $status, $retry_after_ms ) {
		if ( $attempt > self::max_retries() ) {
			return false;
		}

		if ( null !== $retry_after_ms && $retry_after_ms > self::RETRY_MAX_DELAY_MS ) {
			return false;
		}

		$delay_ms = null !== $retry_after_ms ? $retry_after_ms : self::backoff_delay_ms( $attempt );

		/**
		 * Filter the wait before retrying a failed provider request.
		 *
		 * @param int $delay_ms Milliseconds to wait.
		 * @param int $attempt  The attempt that just failed, starting at 1.
		 * @param int $status   Upstream HTTP status, or 0 for a transport error.
		 */
		$delay_ms = max( 0, (int) apply_filters( 'aiwr_provider_retry_delay_ms', $delay_ms, $attempt, $status ) );

		if ( ( microtime( true ) - $started ) * 1000 + $delay_ms > self::RETRY_WINDOW_SECONDS * 1000 ) {
			return false;
		}

		aiwr_log(
			'provider_retry',
			array(
				'attempt'  => $attempt,
				'status'   => $status,
				'delay_ms' => $delay_ms,
			)
		);

		if ( $delay_ms > 0 ) {
			usleep( $delay_ms * 1000 );
		}

		return true;
	}

	/**
	 * Exponential backoff with equal jitter: half the step is fixed, half is random, so concurrent
	 * editors who hit the same overload do not retry in lockstep.
	 *
	 * @param int $attempt The attempt that just failed, starting at 1.
	 * @return int Delay in milliseconds.
	 */
	private static function backoff_delay_ms( $attempt ) {
		$step = (int) min( self::RETRY_MAX_DELAY_MS, self::RETRY_BASE_DELAY_MS * ( 2 ** max( 0, $attempt - 1 ) ) );
		$half = intdiv( $step, 2 );

		return $half + wp_rand( 0, $half );
	}

	/**
	 * How many retries follow a failed first attempt.
	 *
	 * @return int Between 0 and 5.
	 */
	private static function max_retries() {
		/**
		 * Filter how many times a failed provider request is retried. 0 disables retries.
		 *
		 * @param int $retries Retries after the first attempt.
		 */
		$retries = (int) apply_filters( 'aiwr_provider_max_retries', self::DEFAULT_MAX_RETRIES );

		return max( 0, min( 5, $retries ) );
	}

	/**
	 * Build the request body sent to the provider.
	 *
	 * @param array $payload Provider payload.
	 * @param bool  $stream  Whether to request a streamed response.
	 * @return array Request body.
	 */
	private static function build_body( array $payload, $stream ) {
		return array(
			'model'      => (string) $payload['model'],
			'max_tokens' => (int) $payload['max_tokens'],
			'messages'   => $payload['messages'],
			'stream'     => (bool) $stream,
		);
	}

	/**
	 * Request headers, including the stored key in the provider's auth header.
	 *
	 * @param string $key Provider key.
	 * @return array Headers.
	 */
	private static function headers( $key ) {
		return array(
			'Content-Type'  => 'application/json',
			'Accept'        => 'application/json',
			'Authorization' => 'Bearer ' . $key,
		);
	}

	/**
	 * Normalize the provider's JSON response into text and usage figures.
	 *
	 * @param array $data Decoded response.
	 * @return array Array with 'text' and 'usage'.
	 */
	private static function parse_response( array $data ) {
		$content = isset( $data['content'] ) ? $data['content'] : '';

		if ( is_array( $content ) ) {
			$text = '';
			foreach ( $content as $block ) {
				if ( is_array( $block ) && isset( $block['text'] ) ) {
					$text .= (string) $block['text'];
				}
			}
		} else {
			$text = (string) $content;
		}

		return array(
			'text'  => $text,
			'usage' => self::parse_usage( $data ),
		);
	}

	/**
	 * Extract input/output token usage from a provider response or terminal event.
	 *
	 * @param array $data Decoded payload containing a 'usage' object.
	 * @return array{input_tokens:int,output_tokens:int}
	 */
	public static function parse_usage( array $data ) {
		$usage = isset( $data['usage'] ) && is_array( $data['usage'] ) ? $data['usage'] : array();

		return array(
			'input_tokens'  => isset( $usage['input_tokens'] ) ? max( 0, (int) $usage['input_tokens'] ) : 0,
			'output_tokens' => isset( $usage['output_tokens'] ) ? max( 0, (int) $usage['output_tokens'] ) : 0,
		);
	}

	/**
	 * Map an HTTP transport WP_Error to the plugin's error format.
	 *
	 * @param WP_Error $error Transport error.
	 * @return WP_Error Mapped error.
	 */
	private static function transport_error( WP_Error $error ) {
		$is_timeout = self::is_timeout( $error );

		aiwr_log(
			'provider_transport_error',
			array(
				'code'    => $error->get_error_code(),
				'message' => self::snippet( $error->get_error_message() ),
				'timeout' => $is_timeout,
			)
		);

		if ( $is_timeout ) {
			return new WP_Error(
				'aiwr_provider_timeout',
				__( 'The writing service took too long to respond. Please try again.', 'wp-ai-writer' ),
				array( 'status' => 504 )
			);
		}

		return self::provider_error();
	}

	/**
	 * Whether a transport error is a timeout rather than a connection failure.
	 *
	 * @param WP_Error $error Transport error.
	 * @return bool
	 */
	private static function is_timeout( WP_Error $error ) {
		$message = strtolower( $error->get_error_message() );

		return false !== strpos( $message, 'timed out' ) || false !== strpos( $message, 'timeout' ) || false !== strpos( $message, 'operation too slow' );
	}

	/**
	 * Map a final upstream HTTP failure to the plugin's error format.
	 *
	 * Throttling and overload get their own code so the editor can say "busy, try again" instead of
	 * implying something is broken; the Retry-After hint, when there is one, is passed on in seconds.
	 *
	 * @param int      $status         Upstream HTTP status.
	 * @param int|null $retry_after_ms Server-requested delay, if any.
	 * @return WP_Error
	 */
	private static function http_error( $status, $retry_after_ms = null ) {
		if ( ! in_array( (int) $status, self::BUSY_STATUSES, true ) ) {
			return self::provider_error();
		}

		$data = array( 'status' => 503 );

		if ( null !== $retry_after_ms ) {
			$data['retry_after'] = (int) ceil( $retry_after_ms / 1000 );
		}

		return new WP_Error(
			'aiwr_provider_busy',
			__( 'The writing service is busy right now. Please try again in a moment.', 'wp-ai-writer' ),
			$data
		);
	}

	/**
	 * The generic, user-safe provider error. Detail is logged, never surfaced.
	 *
	 * @return WP_Error Provider error.
	 */
	private static function provider_error() {
		return new WP_Error(
			'aiwr_provider_error',
			__( 'The writing service returned an error. Please try again.', 'wp-ai-writer' ),
			array( 'status' => 502 )
		);
	}

	/**
	 * Truncated snippet for diagnostics; never contains the key.
	 *
	 * @param string $text Text to trim.
	 * @return string Snippet.
	 */
	private static function snippet( $text ) {
		return substr( (string) $text, 0, 500 );
	}

	const STREAM_CONNECT_TIMEOUT = 15;
	const STREAM_TOTAL_TIMEOUT   = 120;

	/**
	 * Whether the request can be streamed on this host.
	 *
	 * Because wp_remote_post buffers whole responses, streaming needs a direct cURL handle and output
	 * that has not started yet.
	 *
	 * @return bool
	 */
	public static function can_stream() {
		return function_exists( 'curl_init' ) && ! headers_sent();
	}

	/**
	 * Stream a generation request, relaying each text fragment through the delta callback.
	 *
	 * This is the one sanctioned direct-cURL path in the plugin: wp_remote_* cannot relay SSE. The
	 * provider's own frames are parsed here and never leak to the browser; the caller emits the
	 * normalized events. Returns the reported usage on success or a mapped WP_Error on failure.
	 *
	 * A throttled, overloaded or unreachable provider is retried with the same backoff as the
	 * non-streaming path, but only while nothing has been relayed yet: once a delta has reached the
	 * editor, a second attempt would repeat text that is already on screen.
	 *
	 * @param array    $payload  Provider payload (model, max_tokens, messages).
	 * @param callable $on_delta Receives each decoded text fragment as it arrives. Returning false
	 *                           aborts the transfer so the provider stops generating, and the call
	 *                           returns an aiwr_stream_cancelled error.
	 * @return array{usage:array}|WP_Error
	 */
	public static function stream( array $payload, callable $on_delta ) {
		$started   = microtime( true );
		$saw_delta = false;
		$relay     = static function ( $text ) use ( &$saw_delta, $on_delta ) {
			$saw_delta = true;

			return $on_delta( $text );
		};

		for ( $attempt = 1; ; ++$attempt ) {
			$retry   = null;
			$outcome = self::stream_once( $payload, $relay, $retry );

			if ( ! is_wp_error( $outcome ) || $saw_delta || null === $retry ) {
				return $outcome;
			}

			if ( ! self::wait_before_retry( $attempt, $started, $retry['status'], $retry['retry_after'] ) ) {
				return $outcome;
			}
		}
	}

	/**
	 * Run one streaming attempt.
	 *
	 * @param array      $payload  Provider payload (model, max_tokens, messages).
	 * @param callable   $on_delta Receives each decoded text fragment as it arrives.
	 * @param array|null $retry    Set to {status, retry_after} when the failure is worth retrying.
	 * @return array{usage:array}|WP_Error
	 */
	private static function stream_once( array $payload, callable $on_delta, &$retry ) {
		$settings = aiwr_get_settings();
		$parser   = new AIWR_SSE_Parser();
		$headers  = array();
		$state    = array(
			'usage'     => array(
				'input_tokens'  => 0,
				'output_tokens' => 0,
			),
			'done'      => false,
			'error'     => false,
			'cancelled' => false,
		);

		$write = static function ( $handle, $chunk ) use ( $parser, &$state, $on_delta ) {
			foreach ( $parser->feed( $chunk ) as $event ) {
				self::handle_stream_event( $event, $state, $on_delta );

				if ( $state['cancelled'] ) {
					// Any value other than the chunk length makes cURL abort the transfer.
					return 0;
				}
			}

			// Any value other than the chunk length makes cURL abort the transfer.
			return $parser->overflowed() ? 0 : strlen( $chunk );
		};

		// phpcs:disable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_errno, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_close -- Direct cURL is the sanctioned exception for SSE relay; wp_remote_* buffers whole responses.
		$handle = curl_init();
		curl_setopt_array(
			$handle,
			array(
				CURLOPT_URL            => AIWR_PROVIDER_ENDPOINT,
				CURLOPT_POST           => true,
				CURLOPT_POSTFIELDS     => wp_json_encode( self::build_body( $payload, true ) ),
				CURLOPT_HTTPHEADER     => self::curl_headers( $settings['api_key'] ),
				CURLOPT_WRITEFUNCTION  => $write,
				CURLOPT_HEADERFUNCTION => static function ( $handle, $line ) use ( &$headers ) {
					$parts = explode( ':', $line, 2 );

					if ( 2 === count( $parts ) ) {
						$headers[ strtolower( trim( $parts[0] ) ) ] = trim( $parts[1] );
					}

					return strlen( $line );
				},
				CURLOPT_CONNECTTIMEOUT => self::STREAM_CONNECT_TIMEOUT,
				CURLOPT_TIMEOUT        => self::STREAM_TOTAL_TIMEOUT,
				// No CURLOPT_RETURNTRANSFER here. Setting it to false after the write callback makes
				// PHP reset the body handler to STDOUT, which skips the parser and echoes the raw
				// provider stream, unsanitized, straight into the response.
			)
		);

		curl_exec( $handle );
		$errno  = curl_errno( $handle );
		$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
		curl_close( $handle );
		// phpcs:enable WordPress.WP.AlternativeFunctions.curl_curl_init, WordPress.WP.AlternativeFunctions.curl_curl_setopt_array, WordPress.WP.AlternativeFunctions.curl_curl_exec, WordPress.WP.AlternativeFunctions.curl_curl_errno, WordPress.WP.AlternativeFunctions.curl_curl_getinfo, WordPress.WP.AlternativeFunctions.curl_curl_close

		if ( $state['cancelled'] ) {
			aiwr_log( 'provider_stream_cancelled' );

			return new WP_Error(
				'aiwr_stream_cancelled',
				__( 'The generation was stopped.', 'wp-ai-writer' ),
				array( 'status' => 499 )
			);
		}

		foreach ( $parser->finish() as $event ) {
			self::handle_stream_event( $event, $state, $on_delta );
		}

		if ( $parser->overflowed() ) {
			aiwr_log( 'provider_stream_oversized_event', array( 'limit' => AIWR_SSE_Parser::MAX_EVENT_BYTES ) );
		}

		if ( $errno ) {
			aiwr_log( 'provider_stream_curl_error', array( 'errno' => $errno ) );

			if ( defined( 'CURLE_OPERATION_TIMEDOUT' ) && CURLE_OPERATION_TIMEDOUT === $errno ) {
				return new WP_Error(
					'aiwr_provider_timeout',
					__( 'The writing service took too long to respond. Please try again.', 'wp-ai-writer' ),
					array( 'status' => 504 )
				);
			}

			$retry = array(
				'status'      => 0,
				'retry_after' => null,
			);

			return self::provider_error();
		}

		if ( $status < 200 || $status >= 300 ) {
			$retry_after = self::parse_retry_after( isset( $headers['retry-after'] ) ? $headers['retry-after'] : null );

			aiwr_log( 'provider_stream_failed', array( 'status' => $status ) );

			if ( self::is_retryable_status( $status ) ) {
				$retry = array(
					'status'      => $status,
					'retry_after' => $retry_after,
				);
			}

			return self::http_error( $status, $retry_after );
		}

		if ( $state['error'] || ! $state['done'] ) {
			aiwr_log(
				'provider_stream_failed',
				array(
					'status' => $status,
					'done'   => $state['done'],
				)
			);
			return self::provider_error();
		}

		return array( 'usage' => $state['usage'] );
	}

	/**
	 * Decode one provider SSE event and dispatch its normalized effect.
	 *
	 * The event's JSON `type` decides what it means; the SSE event name is the fallback for
	 * providers that only name the event in its `event:` line.
	 *
	 * @param array{event:string,data:string} $event    Complete event from AIWR_SSE_Parser.
	 * @param array                           $state    Accumulating state (usage, done, error, cancelled) by reference.
	 * @param callable                        $on_delta Delta callback.
	 */
	private static function handle_stream_event( array $event, array &$state, callable $on_delta ) {
		$data = json_decode( $event['data'], true );

		if ( ! is_array( $data ) ) {
			return;
		}

		$type = isset( $data['type'] ) ? $data['type'] : $event['event'];

		if ( 'delta' === $type && isset( $data['text'] ) ) {
			if ( false === $on_delta( (string) $data['text'] ) ) {
				$state['cancelled'] = true;
			}
		} elseif ( 'done' === $type ) {
			$state['usage'] = self::parse_usage( $data );
			$state['done']  = true;
		} elseif ( 'error' === $type ) {
			$state['error'] = true;
		}
	}

	/**
	 * Header lines for the streaming request, including the stored key.
	 *
	 * @param string $key Provider key.
	 * @return string[]
	 */
	private static function curl_headers( $key ) {
		return array(
			'Content-Type: application/json',
			'Accept: text/event-stream',
			'Authorization: Bearer ' . $key,
		);
	}
}
