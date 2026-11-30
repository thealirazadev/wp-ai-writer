<?php
/**
 * Incremental Server-Sent Events parser for the provider stream.
 *
 * @package WP_AI_Writer
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns raw stream bytes, in chunks of any size, into complete SSE events.
 *
 * Follows the event-stream rules of the HTML standard: lines end in CRLF, LF or a lone CR, a blank
 * line dispatches the event, `data` lines are joined with "\n", comment lines start with ":", and a
 * leading UTF-8 byte order mark is dropped. Network chunks may split a line, a CRLF pair or a
 * multibyte character anywhere; nothing is decoded until a whole line has arrived.
 *
 * One deliberate leniency: finish() dispatches a final event that has data but no closing blank
 * line, because some providers end the stream right after their last event.
 */
class AIWR_SSE_Parser {

	/**
	 * Most bytes held for one unfinished event (its data lines plus the line still arriving). A
	 * stream that exceeds it is not a sane event stream, and buffering it further would only grow
	 * memory.
	 */
	const MAX_EVENT_BYTES = 1048576;

	/**
	 * Bytes received but not yet split into lines.
	 *
	 * @var string
	 */
	private $buffer = '';

	/**
	 * Whether the start of the stream has been checked for a byte order mark.
	 *
	 * @var bool
	 */
	private $started = false;

	/**
	 * Event type of the event being built; empty means the default "message".
	 *
	 * @var string
	 */
	private $event = '';

	/**
	 * Data lines of the event being built.
	 *
	 * @var string[]
	 */
	private $data = array();

	/**
	 * Total length of $data.
	 *
	 * @var int
	 */
	private $data_bytes = 0;

	/**
	 * Whether an event grew past MAX_EVENT_BYTES.
	 *
	 * @var bool
	 */
	private $overflowed = false;

	/**
	 * Add a chunk of the stream and return the events it completed.
	 *
	 * @param string $chunk Raw bytes, as received.
	 * @return array<int,array{event:string,data:string}> Complete events, in order.
	 */
	public function feed( $chunk ) {
		if ( $this->overflowed ) {
			return array();
		}

		$this->buffer .= (string) $chunk;

		if ( ! $this->started ) {
			if ( strlen( $this->buffer ) < 3 && 0 === strpos( "\xEF\xBB\xBF", $this->buffer ) ) {
				return array(); // Could still be the start of a byte order mark.
			}

			$this->started = true;

			if ( 0 === strpos( $this->buffer, "\xEF\xBB\xBF" ) ) {
				$this->buffer = substr( $this->buffer, 3 );
			}
		}

		$events = $this->drain( false );

		if ( strlen( $this->buffer ) + $this->data_bytes > self::MAX_EVENT_BYTES ) {
			$this->overflowed = true;
			$this->buffer     = '';
			$this->data       = array();
			$this->data_bytes = 0;
		}

		return $events;
	}

	/**
	 * Signal the end of the stream and return any event still pending.
	 *
	 * @return array<int,array{event:string,data:string}> The final event, if it had data.
	 */
	public function finish() {
		if ( $this->overflowed ) {
			return array();
		}

		$this->started = true;
		$events        = $this->drain( true );

		if ( '' !== $this->buffer ) {
			$this->line( $this->buffer, $events );
			$this->buffer = '';
		}

		$this->line( '', $events );

		return $events;
	}

	/**
	 * Whether the stream sent an event larger than MAX_EVENT_BYTES. Once set, no more events are
	 * returned and the caller should abort the transfer.
	 *
	 * @return bool
	 */
	public function overflowed() {
		return $this->overflowed;
	}

	/**
	 * Consume every complete line in the buffer.
	 *
	 * @param bool $at_end Whether the stream has ended, so a trailing CR is a full line ending.
	 * @return array<int,array{event:string,data:string}> Events completed by those lines.
	 */
	private function drain( $at_end ) {
		$events = array();
		$offset = 0;
		$length = strlen( $this->buffer );

		while ( $offset < $length ) {
			$end = $offset + strcspn( $this->buffer, "\r\n", $offset );

			if ( $end >= $length ) {
				break; // No line ending yet.
			}

			$terminator = 1;

			if ( "\r" === $this->buffer[ $end ] ) {
				if ( $end + 1 >= $length && ! $at_end ) {
					break; // A CR at the very end may be the first half of a CRLF still in flight.
				}

				if ( $end + 1 < $length && "\n" === $this->buffer[ $end + 1 ] ) {
					$terminator = 2;
				}
			}

			$this->line( substr( $this->buffer, $offset, $end - $offset ), $events );
			$offset = $end + $terminator;
		}

		$this->buffer = (string) substr( $this->buffer, $offset );

		return $events;
	}

	/**
	 * Apply one line to the event being built, dispatching it on a blank line.
	 *
	 * @param string $line   The line, without its ending.
	 * @param array  $events Completed events, appended to by reference.
	 */
	private function line( $line, array &$events ) {
		if ( '' === $line ) {
			if ( ! empty( $this->data ) ) {
				$events[] = array(
					'event' => '' === $this->event ? 'message' : $this->event,
					'data'  => implode( "\n", $this->data ),
				);
			}

			$this->event      = '';
			$this->data       = array();
			$this->data_bytes = 0;
			return;
		}

		if ( ':' === $line[0] ) {
			return; // Comment, used for keepalives.
		}

		$colon = strpos( $line, ':' );

		if ( false === $colon ) {
			$field = $line;
			$value = '';
		} else {
			$field = substr( $line, 0, $colon );
			$value = (string) substr( $line, $colon + 1 );

			if ( '' !== $value && ' ' === $value[0] ) {
				$value = (string) substr( $value, 1 );
			}
		}

		if ( 'data' === $field ) {
			$this->data[]      = $value;
			$this->data_bytes += strlen( $value ) + 1;
		} elseif ( 'event' === $field ) {
			$this->event = $value;
		}
	}
}
