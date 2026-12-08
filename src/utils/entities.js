/**
 * Character reference decoding for text shown in the sidebar.
 */

let decoder;

/**
 * Decode HTML character references (`&amp;`, `&#8217;`, `&nbsp;` ...) into the characters they
 * stand for.
 *
 * Server output is sanitized HTML, so a bare `&` in generated text arrives as `&amp;`. Text shown
 * in React is never parsed as HTML, so without this the reference itself would be shown.
 *
 * Works the way core's `decodeEntities` does: the text is assigned to a `<textarea>` in a detached
 * document. A textarea's content is parsed as text with references only, so no element is created,
 * and a document from `createHTMLDocument` runs no scripts and loads nothing.
 *
 * @param {string} text Text that may contain character references.
 * @return {string} Decoded text.
 */
export function decodeEntities( text ) {
	const value = String( text ?? '' );

	if ( ! value.includes( '&' ) || 'undefined' === typeof document ) {
		return value;
	}

	if ( ! decoder ) {
		decoder = document.implementation
			.createHTMLDocument( '' )
			.createElement( 'textarea' );
	}

	decoder.innerHTML = value;

	return decoder.value;
}
