/**
 * SSE parser, content-type branching, and fallback/retry tests.
 */
import {
	splitSSE,
	generate,
	AIWRError,
	isAbortError,
} from '../../src/api/client';

const { TextEncoder, TextDecoder } = require( 'util' );

if ( ! global.TextEncoder ) {
	global.TextEncoder = TextEncoder;
}
if ( ! global.TextDecoder ) {
	global.TextDecoder = TextDecoder;
}

function jsonResponse( body, { ok = true, status = 200 } = {} ) {
	return {
		ok,
		status,
		headers: {
			get: ( h ) =>
				'content-type' === h.toLowerCase() ? 'application/json' : null,
		},
		json: async () => body,
	};
}

function sseResponse( chunks ) {
	const encoder = new TextEncoder();
	let i = 0;

	return {
		ok: true,
		status: 200,
		headers: {
			get: ( h ) =>
				'content-type' === h.toLowerCase() ? 'text/event-stream' : null,
		},
		body: {
			getReader: () => ( {
				read: async () => {
					if ( i < chunks.length ) {
						return {
							done: false,
							value: encoder.encode( chunks[ i++ ] ),
						};
					}
					return { done: true, value: undefined };
				},
			} ),
		},
	};
}

function sseThenReadError( chunks ) {
	const encoder = new TextEncoder();
	let i = 0;

	return {
		ok: true,
		status: 200,
		headers: {
			get: ( h ) =>
				'content-type' === h.toLowerCase() ? 'text/event-stream' : null,
		},
		body: {
			getReader: () => ( {
				read: async () => {
					if ( i < chunks.length ) {
						return {
							done: false,
							value: encoder.encode( chunks[ i++ ] ),
						};
					}
					throw new Error( 'connection reset' );
				},
			} ),
		},
	};
}

beforeEach( () => {
	window.aiwrEditor = {
		restUrl: '/wp-json/aiwr/v1/generate',
		nonce: 'test-nonce',
	};
} );

describe( 'splitSSE', () => {
	it( 'parses a single event', () => {
		const { events, rest } = splitSSE(
			'event: delta\ndata: {"text":"hi"}\n\n'
		);
		expect( rest ).toBe( '' );
		expect( events ).toEqual( [
			{ event: 'delta', data: '{"text":"hi"}' },
		] );
	} );

	it( 'parses multiple events in one buffer', () => {
		const buffer =
			'event: delta\ndata: {"text":"a"}\n\nevent: delta\ndata: {"text":"b"}\n\n';
		const { events } = splitSSE( buffer );
		expect( events ).toHaveLength( 2 );
		expect( events[ 1 ].data ).toBe( '{"text":"b"}' );
	} );

	it( 'returns the incomplete trailing event as rest', () => {
		const { events, rest } = splitSSE(
			'event: delta\ndata: {"text":"a"}\n\nevent: delta\ndata: {"tex'
		);
		expect( events ).toHaveLength( 1 );
		expect( rest ).toBe( 'event: delta\ndata: {"tex' );
	} );

	it( 'ignores comment keepalive lines', () => {
		const { events } = splitSSE(
			': ping\nevent: delta\ndata: {"text":"x"}\n\n'
		);
		expect( events ).toEqual( [
			{ event: 'delta', data: '{"text":"x"}' },
		] );
	} );

	it( 'joins multi-line data and strips the single leading space', () => {
		const { events } = splitSSE( 'data: line one\ndata: line two\n\n' );
		expect( events[ 0 ].data ).toBe( 'line one\nline two' );
	} );

	it( 'accepts CRLF and lone CR line endings', () => {
		const expected = [
			{ event: 'delta', data: '{"text":"a"}' },
			{ event: 'done', data: '{}' },
		];

		for ( const eol of [ '\r\n', '\r' ] ) {
			const stream = [
				'event: delta',
				'data: {"text":"a"}',
				'',
				'event: done',
				'data: {}',
				'',
				'',
			].join( eol );
			// A final lone CR is held back until the next byte, so send one as a live stream would.
			const tail = '\r' === eol ? '\n' : '';
			const { events, rest } = splitSSE( stream + tail );
			expect( events ).toEqual( expected );
			expect( rest ).toBe( '' );
		}
	} );

	it( 'holds a trailing CR until it knows whether an LF follows', () => {
		const first = splitSSE( 'data: a\r\n\r' );
		expect( first.events ).toEqual( [] );

		const second = splitSSE( first.rest + '\ndata: b\r\n\r\n' );
		expect( second.events ).toEqual( [
			{ event: 'message', data: 'a' },
			{ event: 'message', data: 'b' },
		] );
		expect( second.rest ).toBe( '' );
	} );

	it( 'does not split one event on a CRLF that arrives in two chunks', () => {
		const first = splitSSE( 'data: a\r' );
		const second = splitSSE( first.rest + '\ndata: b\r\n\r\n' );
		expect( [ ...first.events, ...second.events ] ).toEqual( [
			{ event: 'message', data: 'a\nb' },
		] );
	} );
} );

describe( 'generate', () => {
	it( 'returns a JSON result when the server responds with JSON', async () => {
		global.fetch = jest.fn().mockResolvedValue(
			jsonResponse( {
				action: 'draft',
				result: { html: '<p>Hi</p>' },
				usage: { input_tokens: 10, output_tokens: 5 },
				cost_estimate: null,
			} )
		);

		const out = await generate( {
			action: 'draft',
			input: { prompt: 'hi' },
		} );

		expect( out.streamed ).toBe( false );
		expect( out.result.html ).toBe( '<p>Hi</p>' );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'forwards the selected tone in the request options', async () => {
		global.fetch = jest.fn().mockResolvedValue(
			jsonResponse( {
				action: 'draft',
				result: { html: '<p>Hi</p>' },
				usage: { input_tokens: 1, output_tokens: 1 },
				cost_estimate: null,
			} )
		);

		await generate( {
			action: 'draft',
			input: { prompt: 'hi' },
			options: { tone: 'persuasive' },
		} );

		const body = JSON.parse( global.fetch.mock.calls[ 0 ][ 1 ].body );
		expect( body.options.tone ).toBe( 'persuasive' );
	} );

	it( 'throws the server envelope on a JSON error', async () => {
		global.fetch = jest.fn().mockResolvedValue(
			jsonResponse(
				{
					code: 'aiwr_rate_limited',
					message: 'Too many requests.',
					data: { status: 429 },
				},
				{ ok: false, status: 429 }
			)
		);

		await expect(
			generate( { action: 'draft', input: { prompt: 'hi' } } )
		).rejects.toMatchObject( {
			code: 'aiwr_rate_limited',
			status: 429,
		} );
	} );

	it( 'assembles delta events and reports usage on a stream', async () => {
		global.fetch = jest
			.fn()
			.mockResolvedValue(
				sseResponse( [
					'event: delta\ndata: {"text":"Compost "}\n\n',
					'event: delta\ndata: {"text":"soil."}\n\n',
					'event: done\ndata: {"usage":{"input_tokens":8,"output_tokens":4},"cost_estimate":0.01}\n\n',
				] )
			);

		const deltas = [];
		const out = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'compost' },
			onDelta: ( text ) => deltas.push( text ),
		} );

		expect( out.streamed ).toBe( true );
		expect( out.text ).toBe( 'Compost soil.' );
		expect( out.usage.output_tokens ).toBe( 4 );
		expect( out.costEstimate ).toBe( 0.01 );
		expect( deltas[ deltas.length - 1 ] ).toBe( 'Compost soil.' );
	} );

	it( 'reads a CRLF stream split mid-event and mid-line-ending', async () => {
		global.fetch = jest
			.fn()
			.mockResolvedValue(
				sseResponse( [
					'event: delta\r\ndata: {"text":"Com',
					'post "}\r',
					'\n\r\nevent: delta\r\ndata: {"text":"soil."}\r\n\r\n',
					'event: done\r\ndata: {"usage":{"input_tokens":8,"output_tokens":4}}',
				] )
			);

		const out = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'compost' },
		} );

		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
		expect( out.streamed ).toBe( true );
		expect( out.text ).toBe( 'Compost soil.' );
		expect( out.usage.output_tokens ).toBe( 4 );
	} );

	it( 'keeps a multibyte character split across chunks intact', async () => {
		const bytes = new TextEncoder().encode(
			'event: delta\ndata: {"text":"café"}\n\nevent: done\ndata: {}\n\n'
		);
		const cut = bytes.indexOf( 0xc3 ) + 1; // Between the two bytes of "é".
		let i = 0;
		const parts = [ bytes.slice( 0, cut ), bytes.slice( cut ) ];

		global.fetch = jest.fn().mockResolvedValue( {
			ok: true,
			status: 200,
			headers: {
				get: ( h ) =>
					'content-type' === h.toLowerCase()
						? 'text/event-stream'
						: null,
			},
			body: {
				getReader: () => ( {
					read: async () =>
						i < parts.length
							? { done: false, value: parts[ i++ ] }
							: { done: true, value: undefined },
				} ),
			},
		} );

		const out = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'x' },
		} );

		expect( out.text ).toBe( 'café' );
	} );

	it( 'throws on an SSE error event without retrying', async () => {
		global.fetch = jest
			.fn()
			.mockResolvedValue(
				sseResponse( [
					'event: error\ndata: {"code":"aiwr_provider_error","message":"boom","data":{"status":502}}\n\n',
				] )
			);

		await expect(
			generate( {
				action: 'draft',
				stream: true,
				input: { prompt: 'x' },
			} )
		).rejects.toMatchObject( { code: 'aiwr_provider_error' } );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'retries once without streaming after a network failure', async () => {
		global.fetch = jest
			.fn()
			.mockRejectedValueOnce( new Error( 'network down' ) )
			.mockResolvedValueOnce(
				jsonResponse( {
					action: 'draft',
					result: { html: '<p>Fallback</p>' },
					usage: { input_tokens: 3, output_tokens: 2 },
					cost_estimate: null,
				} )
			);

		const out = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'x' },
		} );

		expect( out.streamed ).toBe( false );
		expect( out.result.html ).toBe( '<p>Fallback</p>' );
		expect( global.fetch ).toHaveBeenCalledTimes( 2 );
		expect(
			JSON.parse( global.fetch.mock.calls[ 1 ][ 1 ].body ).stream
		).toBe( false );
	} );

	it( 'retries when the stream ends before any delta', async () => {
		global.fetch = jest
			.fn()
			.mockResolvedValueOnce( sseResponse( [ ': ping\n\n' ] ) )
			.mockResolvedValueOnce(
				jsonResponse( {
					action: 'draft',
					result: { html: '<p>Recovered</p>' },
					usage: { input_tokens: 1, output_tokens: 1 },
					cost_estimate: null,
				} )
			);

		const out = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'x' },
		} );

		expect( out.result.html ).toBe( '<p>Recovered</p>' );
		expect( global.fetch ).toHaveBeenCalledTimes( 2 );
	} );

	it( 'parses JSON when a streamed request is silently downgraded', async () => {
		global.fetch = jest.fn().mockResolvedValue(
			jsonResponse( {
				action: 'draft',
				result: { html: '<p>Downgraded</p>' },
				usage: { input_tokens: 5, output_tokens: 5 },
				cost_estimate: null,
			} )
		);

		const out = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'x' },
		} );

		expect( out.streamed ).toBe( false );
		expect( out.result.html ).toBe( '<p>Downgraded</p>' );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not retry when the stream drops after the first delta', async () => {
		// A retry here would re-run generation and duplicate the already-shown content, so a
		// transport failure once content has arrived must surface, not silently restart.
		global.fetch = jest
			.fn()
			.mockResolvedValue(
				sseThenReadError( [
					'event: delta\ndata: {"text":"Compost "}\n\n',
				] )
			);

		const error = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'x' },
		} ).catch( ( e ) => e );

		expect( error ).toBeInstanceOf( AIWRError );
		expect( error.code ).toBe( 'aiwr_stream_interrupted' );
		expect( error.sawDelta ).toBe( true );
		expect( error.retriable ).toBe( false );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not retry when the stream ends without a done event after a delta', async () => {
		global.fetch = jest
			.fn()
			.mockResolvedValue(
				sseResponse( [ 'event: delta\ndata: {"text":"partial"}\n\n' ] )
			);

		const error = await generate( {
			action: 'draft',
			stream: true,
			input: { prompt: 'x' },
		} ).catch( ( e ) => e );

		expect( error ).toBeInstanceOf( AIWRError );
		expect( error.code ).toBe( 'aiwr_stream_incomplete' );
		expect( error.sawDelta ).toBe( true );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'exposes AIWRError instances', async () => {
		global.fetch = jest.fn().mockResolvedValue(
			jsonResponse(
				{
					code: 'aiwr_not_configured',
					message: 'nope',
					data: { status: 409 },
				},
				{ ok: false, status: 409 }
			)
		);

		const error = await generate( {
			action: 'draft',
			input: { prompt: 'x' },
		} ).catch( ( e ) => e );

		expect( error ).toBeInstanceOf( AIWRError );
	} );
} );

function abortError() {
	const err = new Error( 'The operation was aborted.' );
	err.name = 'AbortError';
	return err;
}

// A fetch that never settles on its own and rejects like the browser does once its signal aborts.
function pendingFetch() {
	return jest.fn(
		( url, init ) =>
			new Promise( ( resolve, reject ) => {
				init.signal.addEventListener( 'abort', () =>
					reject( abortError() )
				);
			} )
	);
}

// An SSE response that delivers the given chunks, then stalls until the signal aborts.
function stallingSseResponse( chunks, signal ) {
	const encoder = new TextEncoder();
	let i = 0;

	return {
		ok: true,
		status: 200,
		headers: {
			get: ( h ) =>
				'content-type' === h.toLowerCase() ? 'text/event-stream' : null,
		},
		body: {
			getReader: () => ( {
				read: () => {
					if ( i < chunks.length ) {
						return Promise.resolve( {
							done: false,
							value: encoder.encode( chunks[ i++ ] ),
						} );
					}
					return new Promise( ( resolve, reject ) => {
						signal.addEventListener( 'abort', () =>
							reject( abortError() )
						);
					} );
				},
				cancel: () => Promise.resolve(),
			} ),
		},
	};
}

describe( 'cancellation', () => {
	it( 'rejects with an aborted error and does not retry when stopped before a response', async () => {
		global.fetch = pendingFetch();
		const controller = new AbortController();

		const pending = generate( {
			action: 'draft',
			stream: true,
			signal: controller.signal,
			input: { prompt: 'x' },
		} ).catch( ( e ) => e );

		controller.abort();
		const error = await pending;

		expect( error ).toBeInstanceOf( AIWRError );
		expect( error.code ).toBe( 'aiwr_aborted' );
		expect( isAbortError( error ) ).toBe( true );
		expect( error.retriable ).toBe( false );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'passes the signal to fetch', async () => {
		global.fetch = jest
			.fn()
			.mockResolvedValue(
				jsonResponse( { result: { html: '<p>Hi</p>' } } )
			);
		const controller = new AbortController();

		await generate( {
			action: 'draft',
			signal: controller.signal,
			input: { prompt: 'x' },
		} );

		expect( global.fetch.mock.calls[ 0 ][ 1 ].signal ).toBe(
			controller.signal
		);
	} );

	it( 'keeps the streamed text and does not fall back to JSON when stopped mid-stream', async () => {
		const controller = new AbortController();
		global.fetch = jest
			.fn()
			.mockResolvedValue(
				stallingSseResponse(
					[ 'event: delta\ndata: {"text":"Partial "}\n\n' ],
					controller.signal
				)
			);

		const deltas = [];
		const pending = generate( {
			action: 'draft',
			stream: true,
			signal: controller.signal,
			input: { prompt: 'x' },
			onDelta: ( text ) => {
				deltas.push( text );
				controller.abort();
			},
		} ).catch( ( e ) => e );

		const error = await pending;

		expect( deltas ).toEqual( [ 'Partial ' ] );
		expect( isAbortError( error ) ).toBe( true );
		expect( error.sawDelta ).toBe( true );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'does not retry an early stream failure once the request was stopped', async () => {
		const controller = new AbortController();
		global.fetch = jest.fn().mockImplementation( () => {
			controller.abort();
			return Promise.resolve( sseThenReadError( [] ) );
		} );

		const error = await generate( {
			action: 'draft',
			stream: true,
			signal: controller.signal,
			input: { prompt: 'x' },
		} ).catch( ( e ) => e );

		expect( isAbortError( error ) ).toBe( true );
		expect( global.fetch ).toHaveBeenCalledTimes( 1 );
	} );

	it( 'treats a stopped JSON request as aborted rather than an empty result', async () => {
		const controller = new AbortController();
		global.fetch = jest.fn().mockImplementation( () => {
			controller.abort();
			return Promise.resolve( {
				ok: true,
				status: 200,
				headers: { get: () => 'application/json' },
				json: () => Promise.reject( abortError() ),
			} );
		} );

		const error = await generate( {
			action: 'seo',
			signal: controller.signal,
			input: { content: 'x' },
		} ).catch( ( e ) => e );

		expect( isAbortError( error ) ).toBe( true );
	} );

	it( 'recognises only cancellations as abort errors', () => {
		expect( isAbortError( abortError() ) ).toBe( true );
		expect( isAbortError( new AIWRError( { code: 'aiwr_error' } ) ) ).toBe(
			false
		);
		expect( isAbortError( null ) ).toBe( false );
	} );
} );
