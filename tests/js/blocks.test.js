/**
 * Block helper tests.
 */
jest.mock(
	'@wordpress/blocks',
	() => ( {
		rawHandler: jest.fn( () => [ { name: 'core/paragraph' } ] ),
	} ),
	{ virtual: true }
);

import { rawHandler } from '@wordpress/blocks';
import {
	htmlToBlocks,
	blockToText,
	isRewritableBlock,
	findImagesMissingAlt,
	imageLabel,
} from '../../src/utils/blocks';

describe( 'htmlToBlocks', () => {
	beforeEach( () => {
		rawHandler.mockClear();
	} );

	it( 'delegates conversion to rawHandler', () => {
		const blocks = htmlToBlocks( '<p>Hello</p>' );

		expect( rawHandler ).toHaveBeenCalledWith( { HTML: '<p>Hello</p>' } );
		expect( blocks ).toEqual( [ { name: 'core/paragraph' } ] );
	} );

	it( 'coerces nullish input to an empty string', () => {
		htmlToBlocks( null );

		expect( rawHandler ).toHaveBeenCalledWith( { HTML: '' } );
	} );
} );

describe( 'isRewritableBlock', () => {
	it( 'accepts supported blocks and rejects others', () => {
		expect( isRewritableBlock( { name: 'core/paragraph' } ) ).toBe( true );
		expect( isRewritableBlock( { name: 'core/heading' } ) ).toBe( true );
		expect( isRewritableBlock( { name: 'core/image' } ) ).toBe( false );
		expect( isRewritableBlock( null ) ).toBe( false );
	} );
} );

describe( 'blockToText', () => {
	it( 'decodes character references after stripping tags', () => {
		const block = {
			name: 'core/paragraph',
			attributes: {
				content:
					'AT&amp;T <em>and</em> Ben &amp; Jerry&#8217;s &lt;b&gt;',
			},
		};
		expect( blockToText( block ) ).toBe(
			'AT&T and Ben & Jerry\u2019s &lt;b&gt;'
		);
	} );

	it( 'strips tags from paragraph content', () => {
		const block = {
			name: 'core/paragraph',
			attributes: { content: 'Hello <strong>bold</strong> world' },
		};
		expect( blockToText( block ) ).toBe( 'Hello bold world' );
	} );

	it( 'reads heading content', () => {
		const block = {
			name: 'core/heading',
			attributes: { content: 'A Title' },
		};
		expect( blockToText( block ) ).toBe( 'A Title' );
	} );

	it( 'joins nested list items with newlines', () => {
		const block = {
			name: 'core/list',
			attributes: {},
			innerBlocks: [
				{ name: 'core/list-item', attributes: { content: 'One' } },
				{ name: 'core/list-item', attributes: { content: 'Two' } },
			],
		};
		expect( blockToText( block ) ).toBe( 'One\nTwo' );
	} );

	it( 'returns an empty string for unsupported blocks', () => {
		expect( blockToText( { name: 'core/image', attributes: {} } ) ).toBe(
			''
		);
	} );
} );

describe( 'imageLabel', () => {
	it( 'returns the file name from a URL', () => {
		expect(
			imageLabel( 'https://example.com/wp-content/uploads/photo.jpg' )
		).toBe( 'photo.jpg' );
	} );

	it( 'strips query strings and fragments', () => {
		expect( imageLabel( 'https://example.com/a/b/pic.png?v=2#frag' ) ).toBe(
			'pic.png'
		);
	} );

	it( 'falls back to a generic label for an empty URL', () => {
		expect( imageLabel( '' ) ).toBe( 'Image' );
	} );
} );

describe( 'findImagesMissingAlt', () => {
	it( 'lists only images with empty alt', () => {
		const blocks = [
			{
				name: 'core/image',
				clientId: 'a',
				attributes: { id: 1, url: 'a.jpg', alt: 'described' },
			},
			{
				name: 'core/image',
				clientId: 'b',
				attributes: { id: 2, url: 'b.jpg', alt: '' },
			},
			{ name: 'core/paragraph', clientId: 'c', attributes: {} },
		];

		const missing = findImagesMissingAlt( blocks );
		expect( missing ).toHaveLength( 1 );
		expect( missing[ 0 ].id ).toBe( 2 );
		expect( missing[ 0 ].supported ).toBe( true );
	} );

	it( 'walks nested blocks and flags external images as unsupported', () => {
		const blocks = [
			{
				name: 'core/columns',
				clientId: 'col',
				attributes: {},
				innerBlocks: [
					{
						name: 'core/image',
						clientId: 'x',
						attributes: { url: 'https://ext/x.jpg', alt: '' },
					},
				],
			},
		];

		const missing = findImagesMissingAlt( blocks );
		expect( missing ).toHaveLength( 1 );
		expect( missing[ 0 ].supported ).toBe( false );
	} );

	it( 'returns an empty array when all images have alt text', () => {
		const blocks = [
			{
				name: 'core/image',
				clientId: 'a',
				attributes: { id: 1, url: 'a.jpg', alt: 'ok' },
			},
		];

		expect( findImagesMissingAlt( blocks ) ).toEqual( [] );
	} );
} );
