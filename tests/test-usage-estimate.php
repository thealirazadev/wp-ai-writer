<?php
/**
 * Token estimate tests for streams that end before the provider reports usage.
 *
 * @package WP_AI_Writer
 */

/**
 * Estimates used for aborted streams.
 *
 * @covers AIWR_Prompts::estimate_tokens
 * @covers AIWR_Prompts::estimate_message_tokens
 */
class AIWR_Test_Usage_Estimate extends WP_UnitTestCase {

	public function test_text_is_one_token_per_four_bytes_rounded_up() {
		$this->assertSame( 0, AIWR_Prompts::estimate_tokens( '' ) );
		$this->assertSame( 1, AIWR_Prompts::estimate_tokens( 'abc' ) );
		$this->assertSame( 1, AIWR_Prompts::estimate_tokens( 'abcd' ) );
		$this->assertSame( 2, AIWR_Prompts::estimate_tokens( 'abcde' ) );
	}

	public function test_multibyte_text_is_counted_by_bytes() {
		// Four three-byte characters are twelve bytes, so three tokens rather than one.
		$this->assertSame( 3, AIWR_Prompts::estimate_tokens( '日本語文' ) );
	}

	public function test_a_built_prompt_counts_both_system_and_user_text() {
		$prompt = AIWR_Prompts::build( 'excerpt', array( 'content' => str_repeat( 'word ', 200 ) ) );
		$text   = $prompt['messages'][0]['content'] . $prompt['messages'][1]['content'];

		$this->assertSame( (int) ceil( strlen( $text ) / 4 ), AIWR_Prompts::estimate_message_tokens( $prompt['messages'] ) );
		$this->assertGreaterThan( 250, AIWR_Prompts::estimate_message_tokens( $prompt['messages'] ) );
	}

	public function test_text_blocks_are_counted_and_image_data_is_not() {
		$messages = array(
			array(
				'role'    => 'user',
				'content' => array(
					array(
						'type' => 'text',
						'text' => 'Describe this.',
					),
					array(
						'type' => 'image',
						'mime' => 'image/png',
						'data' => str_repeat( 'A', 40000 ),
					),
				),
			),
		);

		$this->assertSame( 4, AIWR_Prompts::estimate_message_tokens( $messages ) );
	}

	public function test_malformed_messages_count_as_nothing() {
		$this->assertSame( 0, AIWR_Prompts::estimate_message_tokens( array() ) );
		$this->assertSame( 0, AIWR_Prompts::estimate_message_tokens( array( 'not a message', array( 'role' => 'user' ) ) ) );
	}
}
