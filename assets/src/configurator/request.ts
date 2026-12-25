/** What is sent to the cart. */
export interface Operation {
	requestId: string;
	op: 'add' | 'replace';
	selection: string;
	quoteFingerprint: string;
	groupId?: string;
	groupVersion?: number;
}

/**
 * The last operation as long as nobody knows what became of it. While the shopper asks for the same thing, it is sent
 * again as it was, with the ID and the price of the first attempt: the server then finds out whether it is done already,
 * and a lost answer does not buy the product twice.
 */
export class OpenRequest {
	private operation: Operation | null = null;

	/**
	 * @param prefix Of every request ID.
	 */
	constructor( private readonly prefix = '' ) {}

	/**
	 * @param wish What the shopper wants now.
	 * @return The operation to send. Another one when the shopper wants something else.
	 */
	for( wish: Omit< Operation, 'requestId' > ): Operation {
		if ( ! this.operation || ! this.isAbout( wish ) ) {
			this.operation = { ...wish, requestId: this.prefix + randomId() };
		}

		return this.operation;
	}

	/**
	 * An attempt to add other choices, of which nobody knows whether it arrived. Null when there is none.
	 *
	 * @param wish What the shopper wants now.
	 */
	otherThan( wish: Omit< Operation, 'requestId' > ): Operation | null {
		return this.operation?.op === 'add' && ! this.isAbout( wish )
			? this.operation
			: null;
	}

	get isOpen(): boolean {
		return this.operation !== null;
	}

	/** The operation got its final answer. The next one is another, even with the same choices. */
	settle(): void {
		this.operation = null;
	}

	private isAbout( wish: Omit< Operation, 'requestId' > ): boolean {
		return (
			this.operation?.selection === wish.selection &&
			this.operation.groupId === wish.groupId
		);
	}
}

/**
 * The ID of a cart operation. It stays the same while the same body is sent again, so that a lost answer does not
 * change the cart twice, and changes with every other body.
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

	/** The operation is done. The next one is another, even with the same body. */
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
