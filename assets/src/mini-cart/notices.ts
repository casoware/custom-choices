/**
 * Whether a message names one of these. WooCommerce puts names in quotes, which differ by language. Without them a name
 * can be the beginning of another one.
 *
 * @param names
 * @param message
 */
export function isAbout( names: Iterable< string >, message: string ): boolean {
	const isQuote = ( char?: string ) =>
		char !== undefined && /[^\s\p{L}\p{N}]/u.test( char );

	for ( const name of names ) {
		for (
			let at = message.indexOf( name );
			at >= 0;
			at = message.indexOf( name, at + 1 )
		) {
			if (
				isQuote( message[ at - 1 ] ) &&
				isQuote( message[ at + name.length ] )
			) {
				return true;
			}
		}
	}

	return false;
}
