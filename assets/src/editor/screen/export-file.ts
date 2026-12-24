/**
 * Give the browser a definition as a file.
 *
 * @param key  Of the definition.
 * @param text JSON.
 */
export function exportFile( key: string, text: string ): void {
	const url = URL.createObjectURL(
		new Blob( [ text ], { type: 'application/json' } )
	);
	const link = document.createElement( 'a' );
	link.href = url;
	link.download = `${ key }.json`;
	link.click();
	setTimeout( () => URL.revokeObjectURL( url ), 10_000 );
}
