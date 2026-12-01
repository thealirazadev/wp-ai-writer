<?php
/**
 * Provider SSE parser tests.
 *
 * @package WP_AI_Writer
 */

/**
 * Line endings, chunk boundaries and field handling of the provider stream parser.
 *
 * @covers AIWR_SSE_Parser
 */
class AIWR_Test_SSE_Parser extends WP_UnitTestCase {

	/**
	 * Feed a stream in the given chunks and collect every event, including the end-of-stream flush.
	 *
	 * @param string[] $chunks Raw chunks.
	 * @return array Events.
	 */
	private function parse( array $chunks ) {
		$parser = new AIWR_SSE_Parser();
		$events = array();

		foreach ( $chunks as $chunk ) {
			$events = array_merge( $events, $parser->feed( $chunk ) );
		}

		return array_merge( $events, $parser->finish() );
	}

	private function provider_stream( $eol ) {
		return implode(
			$eol,
			array(
				': keepalive',
				'',
				'event: delta',
				'data: {"type":"delta","text":"Café — "}',
				'',
				'data: {"type":"delta",',
				'data: "text":"crème brûlée"}',
				'',
				'data: {"type":"done","usage":{"input_tokens":12,"output_tokens":5}}',
				'',
				'',
			)
		);
	}

	private function expected_events() {
		return array(
			array(
				'event' => 'delta',
				'data'  => '{"type":"delta","text":"Café — "}',
			),
			array(
				'event' => 'message',
				'data'  => "{\"type\":\"delta\",\n\"text\":\"crème brûlée\"}",
			),
			array(
				'event' => 'message',
				'data'  => '{"type":"done","usage":{"input_tokens":12,"output_tokens":5}}',
			),
		);
	}

	public function test_lf_crlf_and_cr_line_endings_parse_the_same() {
		foreach ( array( "\n", "\r\n", "\r" ) as $eol ) {
			$this->assertSame(
				$this->expected_events(),
				$this->parse( array( $this->provider_stream( $eol ) ) ),
				'Line ending ' . wp_json_encode( $eol )
			);
		}
	}

	public function test_events_arrive_while_the_stream_is_still_open() {
		$parser = new AIWR_SSE_Parser();

		// A CRLF stream used to be buffered until the connection closed, because it never contains
		// "\n\n". Each event must come out as soon as its blank line arrives.
		$this->assertSame( array(), $parser->feed( "data: {\"type\":\"delta\",\"text\":\"a\"}\r\n" ) );
		$this->assertCount( 1, $parser->feed( "\r\n" ) );
	}

	public function test_every_split_point_gives_the_same_events() {
		foreach ( array( "\n", "\r\n", "\r" ) as $eol ) {
			$stream = $this->provider_stream( $eol );
			$length = strlen( $stream );

			for ( $i = 1; $i < $length; $i++ ) {
				$this->assertSame(
					$this->expected_events(),
					$this->parse( array( substr( $stream, 0, $i ), substr( $stream, $i ) ) ),
					'Split at byte ' . $i . ' with line ending ' . wp_json_encode( $eol )
				);
			}

			$this->assertSame( $this->expected_events(), $this->parse( str_split( $stream ) ), 'One byte at a time' );
		}
	}

	public function test_a_crlf_split_between_chunks_is_one_line_ending() {
		// Reading the CR as a line end and the LF as a blank line would dispatch "a" on its own.
		$events = $this->parse( array( "data: a\r", "\ndata: b\r\n\r\n" ) );

		$this->assertSame(
			array(
				array(
					'event' => 'message',
					'data'  => "a\nb",
				),
			),
			$events
		);
	}

	public function test_fields_follow_the_event_stream_rules() {
		$events = $this->parse( array( "event:delta\ndata:no-space\ndata\nid: 7\nretry: 100\nunknown: x\n\n" ) );

		$this->assertSame(
			array(
				array(
					'event' => 'delta',
					'data'  => "no-space\n",
				),
			),
			$events
		);
	}

	public function test_only_one_leading_space_is_removed_from_a_value() {
		$events = $this->parse( array( "data:  two spaces\n\n" ) );

		$this->assertSame( ' two spaces', $events[0]['data'] );
	}

	public function test_an_event_without_data_is_not_dispatched() {
		$this->assertSame( array(), $this->parse( array( "event: ping\n\n: comment\n\n\n\n" ) ) );
	}

	public function test_event_type_resets_after_each_event() {
		$events = $this->parse( array( "event: delta\ndata: 1\n\ndata: 2\n\n" ) );

		$this->assertSame( array( 'delta', 'message' ), wp_list_pluck( $events, 'event' ) );
	}

	public function test_a_leading_byte_order_mark_is_dropped_even_when_split() {
		$bom = "\xEF\xBB\xBF";

		$this->assertSame( 'x', $this->parse( array( $bom . "data: x\n\n" ) )[0]['data'] );
		$this->assertSame( 'x', $this->parse( array( "\xEF", "\xBB", "\xBF", "data: x\n\n" ) )[0]['data'] );
		$this->assertSame( "\xEF\xBB\xBF" . 'x', $this->parse( array( "data: x\n\ndata: " . $bom . "x\n\n" ) )[1]['data'], 'Only the start of the stream is checked.' );
	}

	public function test_finish_dispatches_a_last_event_with_no_closing_blank_line() {
		$this->assertSame(
			array(
				array(
					'event' => 'message',
					'data'  => '{"type":"done"}',
				),
			),
			$this->parse( array( 'data: {"type":"done"}' ) )
		);

		$this->assertSame( 'end', $this->parse( array( "data: end\r" ) )[0]['data'], 'A trailing CR still ends the line.' );
		$this->assertSame( array(), $this->parse( array() ) );
	}

	public function test_an_oversized_event_stops_the_parser() {
		$parser = new AIWR_SSE_Parser();

		$this->assertSame( array(), $parser->feed( 'data: ' . str_repeat( 'a', AIWR_SSE_Parser::MAX_EVENT_BYTES ) ) );
		$this->assertTrue( $parser->overflowed() );
		$this->assertSame( array(), $parser->feed( "\n\ndata: later\n\n" ) );
		$this->assertSame( array(), $parser->finish() );
	}

	public function test_many_small_data_lines_count_toward_the_event_limit() {
		$parser = new AIWR_SSE_Parser();
		$line   = 'data: ' . str_repeat( 'b', 1000 ) . "\n";

		for ( $i = 0; $i < 1100; $i++ ) {
			$parser->feed( $line );
		}

		$this->assertTrue( $parser->overflowed() );
	}
}
