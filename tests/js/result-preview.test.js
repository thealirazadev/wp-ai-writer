/**
 * Preview text and character reference tests.
 */
jest.mock( '@wordpress/components', () => ( { Button: () => null } ), {
	virtual: true,
} );

import { toPreviewText } from '../../src/components/result-preview';
import { decodeEntities } from '../../src/utils/entities';

describe( 'toPreviewText', () => {
	it( 'turns block boundaries into line breaks and drops tags', () => {
		expect(
			toPreviewText( '<h2>Title</h2><p>One <strong>two</strong></p>' )
		).toBe( 'Title\nOne two' );
	} );

	it( 'shows character references as the characters they stand for', () => {
		expect(
			toPreviewText(
				'<p>Salt &amp; pepper, 5 &lt; 6, it&#8217;s&nbsp;done &quot;ok&quot;</p>'
			)
		).toBe( 'Salt & pepper, 5 < 6, it’s done "ok"' );
	} );

	it( 'keeps decoded markup as text instead of creating elements', () => {
		const out = toPreviewText(
			'<p>&lt;img src=x onerror=alert(1)&gt;</p>'
		);

		expect( out ).toBe( '<img src=x onerror=alert(1)>' );
		expect( document.querySelector( 'img' ) ).toBeNull();
	} );

	it( 'returns an empty string for empty input', () => {
		expect( toPreviewText( '' ) ).toBe( '' );
		expect( toPreviewText( null ) ).toBe( '' );
	} );
} );

describe( 'decodeEntities', () => {
	it( 'leaves text without references untouched', () => {
		expect( decodeEntities( 'Plain <text>' ) ).toBe( 'Plain <text>' );
	} );

	it( 'decodes named and numeric references', () => {
		expect( decodeEntities( 'AT&amp;T &#169; &#x2014; &hellip;' ) ).toBe(
			'AT&T © — …'
		);
	} );
} );
