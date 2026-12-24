import type { Selection } from './fields';
import type { NumberFormat } from './fields/numbers';

export interface Issue {
	error: string;
	path: string;
	message: string;
}

export interface Line {
	path: string;
	label: string;
	name: string;
	units: number;
	price: string;
	notes: string[];
}

interface Product {
	role?: string;
}

/** What the script has to know about a control. Its markup comes from the server. */
export interface Control {
	path: string;
	visible: boolean;
	state: string;
	products?: Product[];
	options?: { products: Product[] }[];
}

export interface Quote {
	sequence?: number;
	valid: boolean;
	issues: Issue[];
	revision?: string;
	quoteFingerprint?: string | null;
	ttlSeconds?: number;
	summary?: { lines: Line[]; total: string; suffix: string } | null;
	controls?: Control[];
}

/** What the script says. It comes with the page, translated like the rest of the form. */
export interface Texts {
	/** With %s for the price. */
	total: string;
	check: string;
	busy: string;
	added: string;
	viewCart: string;
	retry: string;
	network: string;
	limit: string;
	login: string;
}

export interface Config {
	texts: Texts;
	quoteUrl: string;
	formUrl: string;
	storeUrl: string;
	fragmentsUrl: string;
	cartUrl: string;
	storeNonce: string;
	restNonce: string;
	opensCart: boolean;
	quotesAtStart: boolean;
	/** How the shop writes numbers. */
	numbers: NumberFormat;
}

/** What the cart said to an operation. */
export type Answer = { done: true } | { done: false; issues: Issue[] };

/** An answer that says nothing about the choices: no connection, a page that is too old, too many requests. */
export class Unavailable extends Error {
	/**
	 * @param reason What stood in the way.
	 */
	constructor( readonly reason: 'network' | 'limit' | 'login' ) {
		super( reason );
	}
}

/** The requests of one configurator. */
export class Server {
	private nonce: string;

	/**
	 * @param config From the page.
	 */
	constructor( private readonly config: Config ) {
		this.nonce = config.storeNonce;
	}

	/**
	 * Ask what a selection costs.
	 *
	 * @param selection What the shopper chose.
	 * @param sequence  Comes back in the answer.
	 * @param group     ID of the group in the cart that is edited.
	 * @param signal    Ends the request.
	 */
	async quote(
		selection: Selection,
		sequence: number,
		group: string,
		signal: AbortSignal
	): Promise< Quote > {
		const response = await send( this.config.quoteUrl, {
			method: 'POST',
			signal,
			headers: {
				'Content-Type': 'application/json',
				...( this.config.restNonce
					? { 'X-WP-Nonce': this.config.restNonce }
					: {} ),
			},
			body: JSON.stringify( {
				sequence,
				selection,
				...( group ? { groupId: group } : {} ),
			} ),
		} );
		const quote = await json< Partial< Quote > >( response );

		if ( ! Array.isArray( quote.issues ) ) {
			// WordPress refused the login of the page before anything was evaluated.
			throw new Unavailable(
				response.status === 403 ? 'login' : 'network'
			);
		}

		return quote as Quote;
	}

	/**
	 * The markup of the form for the choices in it.
	 *
	 * @param fields Of the form.
	 * @param signal Ends the request.
	 */
	async form( fields: FormData, signal: AbortSignal ): Promise< string > {
		// Those two make WooCommerce add the product.
		fields.delete( 'add-to-cart' );
		fields.delete( 'product_id' );

		const response = await send( this.config.formUrl, {
			method: 'POST',
			body: fields,
			signal,
		} );

		if ( ! response.ok ) {
			throw new Unavailable( 'network' );
		}

		return response.text();
	}

	/**
	 * Change the cart. The same input with the same request ID is carried out once, however often it is sent.
	 *
	 * @param data Operation and its fields.
	 */
	async operate( data: Record< string, unknown > ): Promise< Answer > {
		let response = await this.extend( data );

		// The page can be older than its nonce. The cart gives out a new one with every answer.
		if ( response.status === 401 || response.status === 403 ) {
			const refusal = await json< StoreError >( response.clone() );

			if ( ! refusal.code?.startsWith( 'cwchoice_' ) ) {
				const cart = await send( this.config.storeUrl, {} );
				this.nonce = cart.headers.get( 'Nonce' ) ?? this.nonce;
				response = await this.extend( data );
			}
		}

		if ( response.ok ) {
			return { done: true };
		}

		const error = await json< StoreError >( response );

		if ( ! error.data?.issues ) {
			throw new Unavailable( 'network' );
		}

		return { done: false, issues: error.data.issues };
	}

	private extend( data: Record< string, unknown > ): Promise< Response > {
		return send( `${ this.config.storeUrl }/extensions`, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json', Nonce: this.nonce },
			body: JSON.stringify( {
				namespace: 'casoware-custom-choices',
				data,
			} ),
		} );
	}
}

interface StoreError {
	code?: string;
	data?: { issues?: Issue[] };
}

async function send( url: string, options: RequestInit ): Promise< Response > {
	let response: Response;

	try {
		response = await fetch( url, {
			credentials: 'same-origin',
			cache: 'no-store',
			...options,
		} );
	} catch ( error ) {
		throw error instanceof DOMException && error.name === 'AbortError'
			? error
			: new Unavailable( 'network' );
	}

	if ( response.status === 429 ) {
		throw new Unavailable( 'limit' );
	}

	if ( response.status >= 500 ) {
		// The cart says itself when it could not be changed.
		const type = response.headers.get( 'Content-Type' ) ?? '';

		if ( ! type.includes( 'json' ) ) {
			throw new Unavailable( 'network' );
		}
	}

	return response;
}

async function json< T >( response: Response ): Promise< T > {
	try {
		return ( await response.json() ) as T;
	} catch {
		throw new Unavailable( 'network' );
	}
}
