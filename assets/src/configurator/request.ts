/**
 * The ID of a cart operation. It stays the same while the same body is sent again, so that a lost answer does not
 * buy the product twice, and changes with every other body.
 */
export class RequestId {
	private body = '';
	private id = '';

	/**
	 * @param body What is sent, without the ID.
	 */
	for( body: string ): string {
		if ( body !== this.body || this.id === '' ) {
			this.body = body;
			this.id = randomId();
		}

		return this.id;
	}

	/** The operation got its final answer. The next one is another, even with the same body. */
	settle(): void {
		this.id = '';
	}
}

/** crypto.randomUUID() is missing on pages without HTTPS. */
function randomId(): string {
	return Array.from(
		crypto.getRandomValues( new Uint8Array( 16 ) ),
		( byte ) => byte.toString( 16 ).padStart( 2, '0' )
	).join( '' );
}
