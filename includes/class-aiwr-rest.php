<?php
/**
 * REST proxy: route registration, permission callbacks, and generate handler.
 *
 * The plugin exposes exactly one application route. Settings and the activity log are
 * server-rendered admin screens, not REST endpoints.
 *
 * @package WP_AI_Writer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers and handles POST /aiwr/v1/generate.
 */
class AIWR_Rest {

	const REST_NAMESPACE = 'aiwr/v1';

	/**
	 * Register the generate route.
	 */
	public function register_routes() {
		register_rest_route(
			self::REST_NAMESPACE,
			'/generate',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'generate' ),
				'permission_callback' => array( $this, 'permission_check' ),
			)
		);
	}

	/**
	 * Permission callback: logged in, can edit posts, and can edit the target post when given.
	 *
	 * Core REST verifies the X-WP-Nonce header before this runs.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return true|WP_Error
	 */
	public function permission_check( WP_REST_Request $request ) {
		if ( ! is_user_logged_in() || ! current_user_can( 'edit_posts' ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to use the writing assistant.', 'wp-ai-writer' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$post_id = (int) $request->get_param( 'post_id' );

		if ( $post_id > 0 && ! current_user_can( 'edit_post', $post_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to edit this post.', 'wp-ai-writer' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return true;
	}

	/**
	 * Handle a generation request.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function generate( WP_REST_Request $request ) {
		$started = microtime( true );
		$action  = sanitize_key( (string) $request->get_param( 'action' ) );

		// Confirmed applies persist an already-previewed result. They make no provider call, so they
		// run ahead of the configuration and guardrail checks that only gate generation.
		if ( 'apply_alt_text' === $action ) {
			return $this->apply_alt_text( $request );
		}

		if ( 'apply_seo_meta' === $action ) {
			return $this->apply_seo_meta( $request );
		}

		$settings = aiwr_get_settings();

		if ( '' === $settings['api_key'] || '' === $settings['model'] ) {
			return new WP_Error(
				'aiwr_not_configured',
				__( 'The writing assistant is not configured yet. Ask an administrator to add the provider key and model.', 'wp-ai-writer' ),
				array( 'status' => 409 )
			);
		}

		$valid = $this->validate( $action, $request );

		if ( is_wp_error( $valid ) ) {
			return $valid;
		}

		$rate_limit = AIWR_Limits::check_rate_limit( get_current_user_id() );

		if ( is_wp_error( $rate_limit ) ) {
			return $rate_limit;
		}

		$budget = AIWR_Limits::check_budget();

		if ( is_wp_error( $budget ) ) {
			return $budget;
		}

		if ( 'alt_text' === $action ) {
			$image = $this->load_attachment_image( $valid['input']['attachment_id'] );

			if ( is_wp_error( $image ) ) {
				return $image;
			}

			$valid['input'] = $image;
		}

		$prompt = AIWR_Prompts::build( $action, $valid['input'], $valid['options'] );

		if ( is_wp_error( $prompt ) ) {
			return $prompt;
		}

		$payload = array(
			'model'      => $settings['model'],
			'max_tokens' => $prompt['max_tokens'],
			'messages'   => $prompt['messages'],
		);

		if ( $request->get_param( 'stream' ) && $this->action_can_stream( $action ) && AIWR_Provider::can_stream() ) {
			$this->stream_response( $action, $payload, $settings, $started );
			// stream_response sends its own response and exits.
		}

		$result = AIWR_Provider::request( $payload );

		if ( is_wp_error( $result ) ) {
			AIWR_Log::record(
				array(
					'user_id'     => get_current_user_id(),
					'action'      => $action,
					'model'       => $settings['model'],
					'status'      => 'provider_error',
					'duration_ms' => $this->elapsed_ms( $started ),
				)
			);

			return $result;
		}

		$usage = $result['usage'];
		$cost  = $this->cost_estimate( $usage, $settings );

		AIWR_Log::record(
			array(
				'user_id'       => get_current_user_id(),
				'action'        => $action,
				'model'         => $settings['model'],
				'input_tokens'  => $usage['input_tokens'],
				'output_tokens' => $usage['output_tokens'],
				'cost_estimate' => $cost,
				'status'        => 'success',
				'duration_ms'   => $this->elapsed_ms( $started ),
			)
		);

		AIWR_Limits::refresh_usage();

		return rest_ensure_response(
			array(
				'action'        => $action,
				'result'        => $this->shape_result( $action, $result['text'] ),
				'usage'         => $usage,
				'cost_estimate' => $cost,
			)
		);
	}

	/**
	 * Milliseconds elapsed since a microtime marker.
	 *
	 * @param float $started microtime( true ) marker.
	 * @return int
	 */
	private function elapsed_ms( $started ) {
		return (int) round( ( microtime( true ) - $started ) * 1000 );
	}

	/**
	 * Whether an action supports streaming. Short structured outputs are always JSON.
	 *
	 * @param string $action Action name.
	 * @return bool
	 */
	private function action_can_stream( $action ) {
		return in_array( $action, array( 'draft', 'rewrite', 'excerpt' ), true );
	}

	/**
	 * Whether an action's result is plain text rather than HTML.
	 *
	 * The excerpt is applied as plain text, so its stream is stripped of tags instead of run through
	 * wp_kses_post(), which would encode a bare "&" as "&amp;" and drop text such as "< 10" as an
	 * unknown tag. That keeps the streamed excerpt identical to the JSON one.
	 *
	 * @param string $action Action name.
	 * @return bool
	 */
	private function action_is_plain_text( $action ) {
		return 'excerpt' === $action;
	}

	/**
	 * Relay a streamed generation as normalized SSE events, then log and exit.
	 *
	 * This route self-manages its output: it sends event-stream headers, relays provider deltas, and
	 * emits a terminal done/error event, so it bypasses the normal REST response serialization.
	 *
	 * @param string $action   Action name.
	 * @param array  $payload  Provider payload.
	 * @param array  $settings Plugin settings.
	 * @param float  $started  microtime( true ) marker.
	 */
	private function stream_response( $action, $payload, $settings, $started ) {
		$this->send_stream_headers();

		$assembled = '';
		$saw_delta = false;
		$pending   = '';
		$plain     = $this->action_is_plain_text( $action );

		$emit_clean = function ( $clean ) use ( &$assembled, &$saw_delta ) {
			if ( '' === $clean ) {
				return;
			}

			$assembled .= $clean;
			$saw_delta  = true;
			$this->emit_event( 'delta', array( 'text' => $clean ) );
		};

		// Once the editor has gone (Stop, tab switch, closed window), stop pulling from the provider so
		// it stops generating and billing. PHP only notices the disconnect when a write fails, which
		// the flush after each event provides.
		$on_delta = function ( $text ) use ( &$pending, $emit_clean, $plain ) {
			$emit_clean( self::sanitize_stream_chunk( $pending, $text, false, $plain ) );

			return ! connection_aborted();
		};

		$outcome = AIWR_Provider::stream( $payload, $on_delta );

		// Whatever was held back as an unfinished tag or entity is sanitized and sent as is.
		$emit_clean( self::sanitize_stream_chunk( $pending, '', true, $plain ) );

		$duration = $this->elapsed_ms( $started );
		$user_id  = get_current_user_id();

		if ( is_wp_error( $outcome ) ) {
			$error_data = $outcome->get_error_data();
			$status     = isset( $error_data['status'] ) ? (int) $error_data['status'] : 502;

			$this->emit_event(
				'error',
				array(
					'code'    => $outcome->get_error_code(),
					'message' => $outcome->get_error_message(),
					'data'    => array( 'status' => $status ),
				)
			);

			// A stream that produced text was billed for the whole prompt plus the text so far, but the
			// provider only reports usage in its terminal event. Estimate both sides so the row, the
			// budget and the cost reflect it; a failure before any text is assumed unbilled.
			$estimated = $saw_delta
				? array(
					'input_tokens'  => AIWR_Prompts::estimate_message_tokens( $payload['messages'] ),
					'output_tokens' => AIWR_Prompts::estimate_tokens( $assembled ),
				)
				: array(
					'input_tokens'  => 0,
					'output_tokens' => 0,
				);

			AIWR_Log::record(
				array(
					'user_id'          => $user_id,
					'action'           => $action,
					'model'            => $settings['model'],
					'input_tokens'     => $estimated['input_tokens'],
					'output_tokens'    => $estimated['output_tokens'],
					'cost_estimate'    => $saw_delta ? $this->cost_estimate( $estimated, $settings ) : null,
					'tokens_estimated' => $saw_delta,
					'status'           => $saw_delta ? 'aborted' : 'provider_error',
					'duration_ms'      => $duration,
				)
			);

			AIWR_Limits::refresh_usage();

			exit;
		}

		$usage = $outcome['usage'];
		$cost  = $this->cost_estimate( $usage, $settings );

		$this->emit_event(
			'done',
			array(
				'usage'         => $usage,
				'cost_estimate' => $cost,
			)
		);

		AIWR_Log::record(
			array(
				'user_id'       => $user_id,
				'action'        => $action,
				'model'         => $settings['model'],
				'input_tokens'  => $usage['input_tokens'],
				'output_tokens' => $usage['output_tokens'],
				'cost_estimate' => $cost,
				'status'        => 'success',
				'duration_ms'   => $duration,
			)
		);

		AIWR_Limits::refresh_usage();

		exit;
	}

	/**
	 * Sanitize one streamed text fragment without breaking tags or entities split across fragments.
	 *
	 * Provider deltas are cut at arbitrary points, so a tag such as `<strong>` can arrive as `<str`
	 * and `ong>`. Sanitizing each fragment on its own strips the first half and escapes the second,
	 * corrupting the streamed HTML. This holds back a trailing unfinished tag or character reference
	 * in `$pending` and prepends it to the next fragment, so wp_kses_post() only sees whole tokens.
	 *
	 * For a plain-text result (the excerpt) tags are stripped instead, and only a split tag is held
	 * back, since plain text has no character references to complete.
	 *
	 * @param string $pending  Carry-over between calls, updated by reference.
	 * @param string $text     New fragment from the provider.
	 * @param bool   $is_final True on the last call, to flush whatever is still held back.
	 * @param bool   $plain    True to emit plain text with tags stripped rather than sanitized HTML.
	 * @return string Sanitized text that is safe to emit now (may be empty).
	 */
	public static function sanitize_stream_chunk( &$pending, $text, $is_final = false, $plain = false ) {
		$text    = $pending . (string) $text;
		$pending = '';

		if ( ! $is_final ) {
			$cut = self::unfinished_tail_offset( $text, ! $plain );

			if ( null !== $cut ) {
				$pending = substr( $text, $cut );
				$text    = substr( $text, 0, $cut );
			}
		}

		if ( '' === $text ) {
			return '';
		}

		return $plain ? self::strip_tags_keep_spacing( $text ) : wp_kses_post( $text );
	}

	/**
	 * Strip tags from a plain-text fragment without trimming it.
	 *
	 * Unlike wp_strip_all_tags(), this does not trim, which would eat the spaces between words that
	 * a fragment boundary falls next to.
	 *
	 * @param string $text Fragment.
	 * @return string Fragment without tags.
	 */
	private static function strip_tags_keep_spacing( $text ) {
		$text = (string) preg_replace( '@<(script|style)[^>]*?>.*?</\\1>@si', '', $text );

		// phpcs:ignore WordPress.WP.AlternativeFunctions.strip_tags_strip_tags -- wp_strip_all_tags() trims, which breaks spacing between fragments.
		return strip_tags( $text );
	}

	/**
	 * Byte offset where an unfinished trailing tag or character reference starts, if any.
	 *
	 * @param string $text       Text to inspect.
	 * @param bool   $references Whether an unfinished character reference also counts.
	 * @return int|null Offset of the unfinished tail, or null when the text ends cleanly.
	 */
	private static function unfinished_tail_offset( $text, $references = true ) {
		$lt = strrpos( $text, '<' );

		if ( false !== $lt && false === strpos( $text, '>', $lt ) ) {
			return $lt;
		}

		if ( ! $references ) {
			return null;
		}

		$amp = strrpos( $text, '&' );

		// Character references are short (the longest named one is about 30 bytes); only a tail
		// that could still become one is held back.
		if ( false !== $amp && preg_match( '/^&#?[a-zA-Z0-9]{0,32}$/', substr( $text, $amp ) ) ) {
			return $amp;
		}

		return null;
	}

	/**
	 * Send the event-stream headers and disable output buffering and compression.
	 *
	 * User aborts are ignored deliberately. PHP would otherwise kill the script at the first flush
	 * after the browser goes away, which happens mid-relay whenever an editor closes the tab. The
	 * provider has already been billed for those tokens, so dying there would skip both the activity
	 * log row and the monthly usage counter, letting repeated cancels run past the token budget.
	 */
	private function send_stream_headers() {
		ignore_user_abort( true );

		if ( function_exists( 'apache_setenv' ) ) {
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_apache_setenv, WordPress.PHP.NoSilencedErrors.Discouraged
			@apache_setenv( 'no-gzip', '1' );
		}

		// phpcs:ignore WordPress.PHP.IniSet.Risky, WordPress.PHP.NoSilencedErrors.Discouraged
		@ini_set( 'zlib.output_compression', '0' );

		while ( ob_get_level() > 0 ) {
			ob_end_flush();
		}

		ob_implicit_flush( true );

		header( 'Content-Type: text/event-stream; charset=utf-8' );
		header( 'Cache-Control: no-cache' );
		header( 'X-Accel-Buffering: no' );
	}

	/**
	 * Write one normalized SSE event and flush it to the client.
	 *
	 * @param string $event Event name (delta, done, error).
	 * @param array  $data  Event payload.
	 */
	private function emit_event( $event, array $data ) {
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Controlled event name and JSON-encoded payload for an SSE frame.
		echo 'event: ' . $event . "\n";
		// phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- JSON-encoded SSE payload.
		echo 'data: ' . wp_json_encode( $data ) . "\n\n";
		flush();
	}

	/**
	 * Validate and sanitize the request input for an action.
	 *
	 * @param string          $action  Action name.
	 * @param WP_REST_Request $request Request.
	 * @return array{input:array,options:array}|WP_Error
	 */
	private function validate( $action, WP_REST_Request $request ) {
		$input = $request->get_param( 'input' );
		$input = is_array( $input ) ? $input : array();

		switch ( $action ) {
			case 'draft':
				return $this->validate_draft( $input, $request->get_param( 'options' ) );
			case 'rewrite':
				return $this->validate_rewrite( $input, $request->get_param( 'options' ) );
			case 'seo':
				return $this->validate_seo( $input );
			case 'excerpt':
				return $this->validate_excerpt( $input );
			case 'alt_text':
				return $this->validate_alt_text( $input );
		}

		return $this->invalid( __( 'That action is not available.', 'wp-ai-writer' ) );
	}

	/**
	 * Validate the draft action input and tone option.
	 *
	 * @param array $input   Raw input.
	 * @param mixed $options Raw options.
	 * @return array{input:array,options:array}|WP_Error
	 */
	private function validate_draft( array $input, $options ) {
		$prompt = isset( $input['prompt'] ) ? trim( sanitize_textarea_field( (string) $input['prompt'] ) ) : '';
		$length = mb_strlen( $prompt );

		if ( $length < 1 ) {
			return $this->invalid( __( 'Enter a prompt to generate a draft.', 'wp-ai-writer' ) );
		}

		if ( $length > 2000 ) {
			return $this->invalid( __( 'The prompt must be 2000 characters or fewer.', 'wp-ai-writer' ) );
		}

		$tone = $this->resolve_tone( $options );

		if ( is_wp_error( $tone ) ) {
			return $tone;
		}

		return array(
			'input'   => array( 'prompt' => $prompt ),
			'options' => array( 'tone' => $tone ),
		);
	}

	/**
	 * Resolve the requested tone to a valid allowlisted key.
	 *
	 * A supplied tone outside the allowlist is rejected; an omitted tone falls back to the site
	 * default tone, and the site default is itself guarded so a stale option can never inject an
	 * unknown value into the prompt.
	 *
	 * @param mixed $options Raw options.
	 * @return string|WP_Error Valid tone key, or an invalid-input error.
	 */
	private function resolve_tone( $options ) {
		$options = is_array( $options ) ? $options : array();

		if ( isset( $options['tone'] ) && '' !== $options['tone'] ) {
			$tone = sanitize_key( (string) $options['tone'] );

			if ( ! AIWR_Prompts::is_valid_tone( $tone ) ) {
				return $this->invalid( __( 'Choose a valid tone.', 'wp-ai-writer' ) );
			}

			return $tone;
		}

		$settings = aiwr_get_settings();
		$default  = isset( $settings['default_tone'] ) ? (string) $settings['default_tone'] : AIWR_Prompts::default_tone();

		return AIWR_Prompts::is_valid_tone( $default ) ? $default : AIWR_Prompts::default_tone();
	}

	/**
	 * Validate the rewrite action input and options.
	 *
	 * @param array $input   Raw input.
	 * @param mixed $options Raw options.
	 * @return array{input:array,options:array}|WP_Error
	 */
	private function validate_rewrite( array $input, $options ) {
		$text   = isset( $input['text'] ) ? trim( sanitize_textarea_field( (string) $input['text'] ) ) : '';
		$length = mb_strlen( $text );

		if ( $length < 1 ) {
			return $this->invalid( __( 'Select a block with text to rewrite.', 'wp-ai-writer' ) );
		}

		if ( $length > 8000 ) {
			return $this->invalid( __( 'The selected text must be 8000 characters or fewer.', 'wp-ai-writer' ) );
		}

		$options = is_array( $options ) ? $options : array();
		$tone    = $this->resolve_tone( $options );

		if ( is_wp_error( $tone ) ) {
			return $tone;
		}

		$len = isset( $options['length'] ) ? sanitize_key( $options['length'] ) : 'same';

		if ( ! in_array( $len, array( 'shorter', 'same', 'longer' ), true ) ) {
			return $this->invalid( __( 'Choose a valid length.', 'wp-ai-writer' ) );
		}

		return array(
			'input'   => array( 'text' => $text ),
			'options' => array(
				'tone'   => $tone,
				'length' => $len,
			),
		);
	}

	/**
	 * Validate the seo action input. Content over the cap is truncated, not rejected.
	 *
	 * @param array $input Raw input.
	 * @return array{input:array,options:array}|WP_Error
	 */
	private function validate_seo( array $input ) {
		$title = isset( $input['title'] ) ? sanitize_text_field( self::decode_entities( (string) $input['title'] ) ) : '';
		if ( mb_strlen( $title ) > 300 ) {
			$title = mb_substr( $title, 0, 300 );
		}

		$content = isset( $input['content'] ) ? self::html_to_text( (string) $input['content'] ) : '';

		if ( mb_strlen( $content ) < 1 ) {
			return $this->invalid( __( 'Add some content to the post before generating SEO text.', 'wp-ai-writer' ) );
		}

		if ( mb_strlen( $content ) > 20000 ) {
			$content = mb_substr( $content, 0, 20000 );
		}

		return array(
			'input'   => array(
				'title'   => $title,
				'content' => $content,
			),
			'options' => array(),
		);
	}

	/**
	 * Validate the excerpt action input. Content over the cap is truncated, not rejected.
	 *
	 * @param array $input Raw input.
	 * @return array{input:array,options:array}|WP_Error
	 */
	private function validate_excerpt( array $input ) {
		$content = isset( $input['content'] ) ? self::html_to_text( (string) $input['content'] ) : '';

		if ( mb_strlen( $content ) < 1 ) {
			return $this->invalid( __( 'Add some content to the post before generating an excerpt.', 'wp-ai-writer' ) );
		}

		if ( mb_strlen( $content ) > 20000 ) {
			$content = mb_substr( $content, 0, 20000 );
		}

		return array(
			'input'   => array( 'content' => $content ),
			'options' => array(),
		);
	}

	/**
	 * Reduce post HTML to the plain text a prompt should carry.
	 *
	 * The editor sends serialized block HTML, where `&` is stored as `&amp;` and quotes often as
	 * numeric references. Stripping tags alone left those references in the prompt, and models
	 * copy them, so excerpts and SEO text came back with a literal `&amp;` in them. References
	 * are decoded after the tags are gone, and `<` and `>` stay escaped, so an escaped
	 * `&lt;tag&gt;` stays text.
	 *
	 * @param string $html Post HTML.
	 * @return string Plain text.
	 */
	private static function html_to_text( $html ) {
		return trim( self::decode_entities( wp_strip_all_tags( $html ) ) );
	}

	/**
	 * Decode HTML character references into the characters they stand for, except `<` and `>`.
	 *
	 * Those two stay escaped: decoded, an escaped `&lt;b&gt;` in the text would read as a tag
	 * and be stripped by the text sanitizers, losing words the author wrote.
	 *
	 * @param string $text Text.
	 * @return string Decoded text.
	 */
	private static function decode_entities( $text ) {
		$decoded = html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );

		return str_replace( array( '<', '>' ), array( '&lt;', '&gt;' ), $decoded );
	}

	/**
	 * Validate the alt_text action input.
	 *
	 * @param array $input Raw input.
	 * @return array{input:array,options:array}|WP_Error
	 */
	private function validate_alt_text( array $input ) {
		$attachment_id = isset( $input['attachment_id'] ) ? (int) $input['attachment_id'] : 0;

		if ( $attachment_id < 1 ) {
			return $this->invalid( __( 'Select an image to describe.', 'wp-ai-writer' ) );
		}

		return array(
			'input'   => array( 'attachment_id' => $attachment_id ),
			'options' => array(),
		);
	}

	/**
	 * Persist confirmed alt text to the attachment's image-alt meta.
	 *
	 * Runs the same object-level capability check as generation: the attachment ID comes from the
	 * request body, so edit_posts alone is not enough. No provider call, budget, or log row is
	 * involved — this only stores the text the editor already previewed and chose to apply.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function apply_alt_text( WP_REST_Request $request ) {
		$input         = $request->get_param( 'input' );
		$input         = is_array( $input ) ? $input : array();
		$attachment_id = isset( $input['attachment_id'] ) ? (int) $input['attachment_id'] : 0;
		$alt           = isset( $input['alt_text'] ) ? sanitize_text_field( (string) $input['alt_text'] ) : '';

		if ( $attachment_id < 1 ) {
			return $this->invalid( __( 'Select an image to update.', 'wp-ai-writer' ) );
		}

		if ( '' === $alt ) {
			return $this->invalid( __( 'Generate alt text before applying it.', 'wp-ai-writer' ) );
		}

		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return $this->image_error();
		}

		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to use that image.', 'wp-ai-writer' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		update_post_meta( $attachment_id, '_wp_attachment_image_alt', $this->truncate( $alt, 150 ) );

		return rest_ensure_response(
			array(
				'action' => 'apply_alt_text',
				'result' => array( 'saved' => true ),
			)
		);
	}

	/**
	 * Persist a confirmed SEO meta description to a post meta key and notify integrators.
	 *
	 * The permission callback has already enforced edit_post on post_id, so this only needs to
	 * validate the payload. The write is optional and safe: a plugin-owned protected meta key is the
	 * default, the aiwr_seo_meta_key filter can redirect it to an SEO plugin's key (or disable the
	 * direct write by returning ''), and the aiwr_seo_meta_saved action lets a bridge persist the
	 * value however it prefers.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	private function apply_seo_meta( WP_REST_Request $request ) {
		$post_id = (int) $request->get_param( 'post_id' );
		$input   = $request->get_param( 'input' );
		$input   = is_array( $input ) ? $input : array();
		$desc    = isset( $input['meta_description'] ) ? sanitize_text_field( (string) $input['meta_description'] ) : '';

		if ( $post_id < 1 ) {
			return $this->invalid( __( 'Save the post before applying SEO text.', 'wp-ai-writer' ) );
		}

		if ( '' === $desc ) {
			return $this->invalid( __( 'Generate a meta description before applying it.', 'wp-ai-writer' ) );
		}

		$desc = $this->truncate( $desc, 160 );

		/**
		 * Filter the post meta key the generated SEO meta description is written to.
		 *
		 * Return an empty string to skip the direct write and rely solely on the aiwr_seo_meta_saved
		 * action, for example to feed an SEO plugin through its own API.
		 *
		 * @param string $meta_key Default plugin-owned meta key.
		 * @param int    $post_id  Target post ID.
		 */
		$meta_key = (string) apply_filters( 'aiwr_seo_meta_key', '_aiwr_meta_description', $post_id );

		if ( '' !== $meta_key ) {
			update_post_meta( $post_id, $meta_key, $desc );
		}

		/**
		 * Fires after a generated SEO meta description is applied to a post.
		 *
		 * Lets an integration (Yoast, Rank Math, a custom bridge) store the description in whatever
		 * shape it expects, independent of the direct meta write above.
		 *
		 * @param int    $post_id  Target post ID.
		 * @param string $desc     Truncated meta description.
		 * @param string $meta_key Meta key written to, or '' when the direct write was skipped.
		 */
		do_action( 'aiwr_seo_meta_saved', $post_id, $desc, $meta_key );

		return rest_ensure_response(
			array(
				'action' => 'apply_seo_meta',
				'result' => array(
					'saved'    => '' !== $meta_key,
					'meta_key' => $meta_key,
				),
			)
		);
	}

	/**
	 * Load, validate, and base64-encode a local attachment for the provider's image input.
	 *
	 * The attachment ID comes from the request body, so it needs its own object-level capability
	 * check: the route's edit_post check only covers the optional post_id. Without this, any user
	 * with edit_posts could have the site read and describe media they cannot edit.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{mime:string,data:string}|WP_Error rest_forbidden (403) when the user may not edit
	 *                                                 the attachment, aiwr_image_unreadable (422)
	 *                                                 on any other failure.
	 */
	private function load_attachment_image( $attachment_id ) {
		if ( 'attachment' !== get_post_type( $attachment_id ) ) {
			return $this->image_error();
		}

		if ( ! current_user_can( 'edit_post', $attachment_id ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'You are not allowed to use that image.', 'wp-ai-writer' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		$path = get_attached_file( $attachment_id );

		if ( ! $path || ! file_exists( $path ) ) {
			return $this->image_error();
		}

		$filetype = wp_check_filetype( $path );
		$mime     = is_array( $filetype ) ? (string) $filetype['type'] : '';

		if ( ! in_array( $mime, array( 'image/jpeg', 'image/png', 'image/gif', 'image/webp' ), true ) ) {
			return $this->image_error();
		}

		$size = filesize( $path );

		if ( false === $size || $size > 5 * 1024 * 1024 ) {
			return $this->image_error();
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a validated local attachment file, not a remote resource.
		$bytes = file_get_contents( $path );

		if ( false === $bytes ) {
			return $this->image_error();
		}

		return array(
			'mime' => $mime,
			// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- Encoding image bytes for provider transport, not obfuscation.
			'data' => base64_encode( $bytes ),
		);
	}

	/**
	 * The image-unreadable error used for missing, unsupported, or oversized attachments.
	 *
	 * @return WP_Error
	 */
	private function image_error() {
		return new WP_Error(
			'aiwr_image_unreadable',
			__( 'That image could not be read. It may be missing, too large, or an unsupported type.', 'wp-ai-writer' ),
			array( 'status' => 422 )
		);
	}

	/**
	 * Shape the provider text into the action's result payload, sanitizing HTML server-side.
	 *
	 * @param string $action Action name.
	 * @param string $text   Provider text.
	 * @return array Result payload.
	 */
	private function shape_result( $action, $text ) {
		switch ( $action ) {
			case 'draft':
			case 'rewrite':
				return array( 'html' => wp_kses_post( $text ) );
			case 'seo':
				return $this->shape_seo( $text );
			case 'excerpt':
				return array( 'excerpt' => trim( wp_strip_all_tags( $text ) ) );
			case 'alt_text':
				return array( 'alt_text' => $this->truncate( sanitize_text_field( wp_strip_all_tags( $text ) ), 150 ) );
		}

		return array();
	}

	/**
	 * Parse the provider's seo output into a truncated title and meta description.
	 *
	 * @param string $text Provider text (expected to contain a JSON object).
	 * @return array{seo_title:string,meta_description:string}
	 */
	private function shape_seo( $text ) {
		$data  = json_decode( $this->extract_json( $text ), true );
		$title = is_array( $data ) && isset( $data['seo_title'] ) ? (string) $data['seo_title'] : '';
		$desc  = is_array( $data ) && isset( $data['meta_description'] ) ? (string) $data['meta_description'] : '';

		if ( ! is_array( $data ) ) {
			$lines = preg_split( '/\r?\n/', trim( wp_strip_all_tags( $text ) ) );
			$title = isset( $lines[0] ) ? $lines[0] : '';
			$desc  = count( $lines ) > 1 ? trim( implode( ' ', array_slice( $lines, 1 ) ) ) : '';
		}

		return array(
			'seo_title'        => $this->truncate( sanitize_text_field( $title ), 60 ),
			'meta_description' => $this->truncate( sanitize_text_field( $desc ), 160 ),
		);
	}

	/**
	 * Extract the first JSON object from a string, tolerating surrounding text.
	 *
	 * @param string $text Text possibly wrapping a JSON object.
	 * @return string JSON substring, or the original text.
	 */
	private function extract_json( $text ) {
		$start = strpos( $text, '{' );
		$end   = strrpos( $text, '}' );

		if ( false === $start || false === $end || $end < $start ) {
			return $text;
		}

		return substr( $text, $start, $end - $start + 1 );
	}

	/**
	 * Trim a string to a maximum character length.
	 *
	 * @param string $text  Text.
	 * @param int    $limit Maximum length.
	 * @return string
	 */
	private function truncate( $text, $limit ) {
		$text = trim( $text );

		return mb_strlen( $text ) > $limit ? trim( mb_substr( $text, 0, $limit ) ) : $text;
	}

	/**
	 * Estimate cost from usage and the configured prices, or null when prices are unset.
	 *
	 * @param array $usage    Token usage.
	 * @param array $settings Plugin settings.
	 * @return float|null
	 */
	private function cost_estimate( array $usage, array $settings ) {
		$input_price  = (float) $settings['price_input_per_mtok'];
		$output_price = (float) $settings['price_output_per_mtok'];

		if ( 0.0 >= $input_price && 0.0 >= $output_price ) {
			return null;
		}

		$cost = ( $usage['input_tokens'] / 1000000 ) * $input_price
			+ ( $usage['output_tokens'] / 1000000 ) * $output_price;

		return round( $cost, 6 );
	}

	/**
	 * Build a friendly invalid-input error.
	 *
	 * @param string $message Field-specific message.
	 * @return WP_Error
	 */
	private function invalid( $message ) {
		return new WP_Error( 'aiwr_invalid_input', $message, array( 'status' => 400 ) );
	}
}
