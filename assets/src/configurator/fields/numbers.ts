/** The separators of the prices of the shop. */
export interface NumberFormat {
	decimal: string;
	/** Between thousands; empty for none. */
	group: string;
}

export const PLAIN: NumberFormat = { decimal: '.', group: ',' };

const escape = ( text: string ) =>
	text.replace( /[\\^$.*+?()[\]{}|/]/g, '\\$&' );

/**
 * A decimal with a point. Text that is no number in this format stays as it is, for the server to refuse.
 * src/Storefront/Fields/NumberFormat.php reads the same way for a form without JavaScript.
 *
 * @param text   As it was entered.
 * @param format Of the shop.
 */
export function readNumber( text: string, format: NumberFormat ): string {
	const bare = text
		.replace( /^[\t\r\n\p{Z}]+|[\t\r\n\p{Z}]+$/gu, '' )
		.replace( /^\u2212/, '-' );

	// The space between thousands has several forms, and nobody sees which one it is.
	const group = /^\p{Z}$/u.test( format.group )
		? '\\p{Z}'
		: escape( format.group );
	const grouped = group && `|[1-9][0-9]{0,2}(?:${ group }[0-9]{3})+`;
	const parts = new RegExp(
		`^(-?)([0-9]+${ grouped })(?:${ escape( format.decimal ) }([0-9]+))?$`,
		'u'
	).exec( bare );

	if ( bare === '' || ! parts ) {
		return bare === '' ? '' : text;
	}

	const [ , sign = '', whole = '', fraction ] = parts;
	return `${ sign }${ whole.replace( /[^0-9]/g, '' ) }${
		fraction === undefined ? '' : `.${ fraction }`
	}`;
}
