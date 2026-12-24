export type IdKind =
	| 'd' // definition
	| 'n' // node
	| 'o' // option
	| 'r' // rule
	| 'b'; // role of a binding

const DIGITS = '0123456789abcdefghijklmnopqrstuvwxyz';
const LENGTH = 12;

/** The largest multiple of 36 in a byte. Bytes from there on would make some digits more likely. */
const FAIR = 252;

/**
 * An ID that nobody else has. crypto.randomUUID() is missing on pages without HTTPS.
 *
 * @param kind Says what it is for; the first letter of the ID.
 */
export function newId( kind: IdKind ): string {
	let id = `${ kind }_`;

	while ( id.length < LENGTH + 2 ) {
		for ( const byte of crypto.getRandomValues(
			new Uint8Array( LENGTH )
		) ) {
			if ( byte < FAIR && id.length < LENGTH + 2 ) {
				id += DIGITS.charAt( byte % 36 );
			}
		}
	}

	return id;
}
