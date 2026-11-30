<?php
/**
 * Router script for a local mock provider, served with PHP's built-in web server.
 *
 * The streaming tests point the real cURL relay at this server, so the whole path from socket to
 * delta callback is exercised without any outside network. The scenario is picked from the model
 * name in the request body.
 *
 * @package WP_AI_Writer
 */

// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Test fixture writing raw SSE frames.

$aiwr_body     = json_decode( (string) file_get_contents( 'php://input' ), true );
$aiwr_scenario = is_array( $aiwr_body ) && isset( $aiwr_body['model'] ) ? (string) $aiwr_body['model'] : '';

if ( 'mock-http-error' === $aiwr_scenario ) {
	http_response_code( 500 );
	header( 'Content-Type: application/json' );
	echo '{"error":{"message":"upstream detail that must not reach the browser"}}';
	return true;
}

header( 'Content-Type: text/event-stream' );

echo ": keepalive\n\n";
echo 'data: {"type":"delta","text":"<p>Compost "}' . "\n\n";
flush();
echo 'data: {"type":"delta","text":"turns scraps into soil.<\\/p>"}' . "\n\n";

if ( 'mock-no-done' !== $aiwr_scenario ) {
	echo 'data: {"type":"done","usage":{"input_tokens":42,"output_tokens":9}}' . "\n\n";
}

return true;
