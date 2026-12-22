/**
 * Block helpers: html-to-blocks conversion, selected-block text, and missing-alt scanning.
 */
import { rawHandler } from '@wordpress/blocks';
import { __ } from '@wordpress/i18n';

import { decodeEntities } from './entities';

/**
 * Convert sanitized HTML into an array of blocks using core's raw-paste handler.
 *
 * rawHandler applies the same safe transforms as pasting, so scripts and unknown markup are dropped
 * rather than injected as raw HTML.
 *
 * @param {string} html Server-sanitized HTML.
 * @return {Array} Parsed blocks.
 */
export function htmlToBlocks( html ) {
	return rawHandler( { HTML: String( html || '' ) } );
}

/**
 * Block types the rewrite action can read and replace.
 */
export const REWRITABLE_BLOCKS = [
	'core/paragraph',
	'core/heading',
	'core/list',
	'core/quote',
];

/**
 * Whether a block is one the rewrite action supports.
 *
 * @param {Object} block Block object.
 * @return {boolean} True when the block type is supported.
 */
export function isRewritableBlock( block ) {
	return !! block && REWRITABLE_BLOCKS.includes( block.name );
}

/**
 * Reduce block HTML to plain text: tags removed, character references decoded.
 *
 * Block content stores `&` as `&amp;` and some quotes as numeric references. Sent as is, the
 * model saw (and copied) the references, so a rewrite could come back with a literal `&amp;`.
 * References are decoded after the tags are gone, and `<` and `>` stay escaped, so the server's
 * text sanitizer does not strip an escaped `&lt;tag&gt;` the author wrote as a tag.
 *
 * @param {*} value Block attribute value.
 * @return {string} Plain text.
 */
function stripTags( value ) {
	return decodeEntities( String( value ?? '' ).replace( /<[^>]*>/g, '' ) )
		.replace( /</g, '&lt;' )
		.replace( />/g, '&gt;' )
		.replace( /\s+/g, ' ' )
		.trim();
}

/**
 * Extract the readable text of a supported block, including nested list/quote items.
 *
 * @param {Object} block Block object from the editor store.
 * @return {string} Plain text, or an empty string for unsupported blocks.
 */
export function blockToText( block ) {
	if ( ! isRewritableBlock( block ) ) {
		return '';
	}

	const attributes = block.attributes || {};
	const inner = Array.isArray( block.innerBlocks ) ? block.innerBlocks : [];

	if ( inner.length ) {
		return inner
			.map(
				( child ) =>
					blockToText( child ) ||
					stripTags( ( child.attributes || {} ).content )
			)
			.filter( Boolean )
			.join( '\n' );
	}

	switch ( block.name ) {
		case 'core/paragraph':
		case 'core/heading':
			return stripTags( attributes.content );
		case 'core/list':
			return stripTags( attributes.values );
		case 'core/quote':
			return stripTags( attributes.value );
		default:
			return '';
	}
}

/**
 * Human-readable label for an image, derived from its URL's file name.
 *
 * Used to give the per-image alt-text controls distinct accessible names. Falls back to a generic
 * label when the URL is empty or has no file segment.
 *
 * @param {string} url Image URL.
 * @return {string} File name, or a generic "Image" label.
 */
export function imageLabel( url ) {
	if ( ! url ) {
		return __( 'Image', 'wp-ai-writer' );
	}

	const clean = String( url ).split( '?' )[ 0 ].split( '#' )[ 0 ];
	return clean.substring( clean.lastIndexOf( '/' ) + 1 ) || url;
}

/**
 * Find image blocks whose alt attribute is empty, walking nested blocks.
 *
 * Each entry reports whether it is supported: only images backed by a media attachment (with an id)
 * can be described. External-URL images without an attachment are reported as unsupported.
 *
 * @param {Array} blocks Top-level blocks from the editor store.
 * @return {Array<{clientId: string, id: number, url: string, supported: boolean}>} Missing-alt images.
 */
export function findImagesMissingAlt( blocks ) {
	const found = [];

	const walk = ( list ) => {
		for ( const block of list || [] ) {
			if ( 'core/image' === block.name ) {
				const attributes = block.attributes || {};
				const alt = String( attributes.alt || '' ).trim();
				if ( ! alt ) {
					found.push( {
						clientId: block.clientId,
						id: attributes.id || 0,
						url: attributes.url || '',
						supported: !! attributes.id,
					} );
				}
			}

			if (
				Array.isArray( block.innerBlocks ) &&
				block.innerBlocks.length
			) {
				walk( block.innerBlocks );
			}
		}
	};

	walk( blocks );
	return found;
}
