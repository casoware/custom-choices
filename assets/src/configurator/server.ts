import type { Selection } from './fields';
import type { NumberFormat } from './fields/numbers';
import type { Operation } from './request';

export interface Issue {
	error: string;
	path: string;
	message: string;
	/** Path of the choice that the message belongs to, or `host`. For a lack of stock it can be another one than `path`. */
	place?: string;
	/**
	 * A choice that is asked for, and nothing there can be had, or a main product that nobody can buy. Not in an answer
	 * of the cart.
	 */
	soldOut?: boolean;
}

export interface Line {
	path: string;
	label: string;
	name: string;
	/** Null for a choice: what an answer adds is not counted there. */
	units: number | null;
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
	/** Above the price of one main product. */
	forOne: string;
	/** The same for several, with %s for their number. */
	forMany: string;
	check: string;
	busy: string;
	added: string;
	viewCart: string;
	retry: string;
	network: string;
	/** The same after a change of the cart, which may have arrived. */
	unsure: string;
	again: string;
	earlier: string;
	limit: string;
	login: string;
	/** What WooCommerce says of a variation that is out of stock. */
	soldOut: string;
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
	/** Start of the ID of every operation; the shop knows by it which earlier order is repeated. Mostly empty. */
	requestPrefix: string;
	/** How the shop writes numbers. */
	numbers: NumberFormat;
}

/** A configured product in the cart. */
export interface Group {
	id: string;
	version: number;
	/** ID of the request that wrote this version. */
	requestId: string;
}

/** What the cart said to an operation. */
export type Answer =
	| { done: true }
	| {
			done: false;
			issues: Issue[];
			/** What is in the cart now, when the refusal says it. */
			groups: Group[];
	  };

/** An answer that says nothing about the choices: no connection, a page that is too old, too many requests. */
export class Unavailable extends Error {
	/**
	 * @param reason   What stood in the way.
	 * @param isSilent Whether the shop did not answer at all. Then asking again can help, and nothing was refused.
	 */
	constructor(
		readonly reason: 'network' | 'limit' | 'login',
		readonly isSilent = false
	) {
		super( reason );
	}
}

/** These refusals do not say what became of the request. Another attempt has to repeat it with its ID. */
const UNDECIDED = new Set( [ 'lease_busy', 'commit_failed' ] );

/** The cart is held by another request, which can be the first attempt of this one. */
const BUSY = 'lease_busy';

/** Waiting time before each further attempt. */
const PAUSES_MS = [ 1000, 3000 ];

/** A shop that takes longer has probably lost the request. The answer is lost then, not the operation. */
const PATIENCE_MS = 30_000;

/**
 * Whether an answer settles the operation.
 *
 * @param answer Of the cart.
 */
export const isFinal = ( answer: Answer ): boolean =>
	answer.done ||
	! answer.issues.some( ( { error } ) => UNDECIDED.has( error ) );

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
	 * Change the cart. The operation is carried out once, however often it is sent, so it is sent again when no answer
	 * came. What the shop refused is not repeated.
	 *
	 * @param operation With the ID that all its attempts share.
	 * @param onRetry   Called before each further attempt waits for its turn.
	 */
	async operate(
		operation: Operation,
		onRetry: () => void = () => {}
	): Promise< Answer > {
		for ( const pause of PAUSES_MS ) {
			try {
				const answer = await this.attempt( operation );

				if ( answer.done || answer.issues[ 0 ]?.error !== BUSY ) {
					return answer;
				}
			} catch ( error ) {
				if ( ! ( error instanceof Unavailable && error.isSilent ) ) {
					throw error;
				}
			}

			onRetry();
			await new Promise( ( resolve ) =>
				window.setTimeout( resolve, pause )
			);
		}

		return this.attempt( operation );
	}

	/** The configured products in the cart now. */
	async groups(): Promise< Group[] > {
		const response = await this.cart();

		if ( ! response.ok ) {
			throw new Unavailable( 'network' );
		}

		return groupsOf( await json< StoreCart >( response ) );
	}

	private async attempt( operation: Operation ): Promise< Answer > {
		let response = await this.extend( operation );

		// The page can be older than its nonce. The cart gives out a new one with every answer.
		if ( await isForeign( response ) ) {
			this.nonce =
				( await this.cart() ).headers.get( 'Nonce' ) ?? this.nonce;
			response = await this.extend( operation );

			if ( await isForeign( response ) ) {
				throw new Unavailable( 'login' );
			}
		}

		if ( response.ok ) {
			return { done: true };
		}

		const { data } = await json< StoreError >( response );

		if ( ! data?.issues ) {
			throw new Unavailable( 'network', response.status >= 500 );
		}

		return {
			done: false,
			issues: data.issues,
			groups: groupsOf( data.cart ),
		};
	}

	private cart(): Promise< Response > {
		return send( this.config.storeUrl, {
			signal: AbortSignal.timeout( PATIENCE_MS ),
		} );
	}

	private extend( data: Operation ): Promise< Response > {
		return send( `${ this.config.storeUrl }/extensions`, {
			method: 'POST',
			signal: AbortSignal.timeout( PATIENCE_MS ),
			headers: { 'Content-Type': 'application/json', Nonce: this.nonce },
			body: JSON.stringify( {
				namespace: 'casoware-custom-choices',
				data,
			} ),
		} );
	}
}

interface StoreCart {
	extensions?: { 'casoware-custom-choices'?: { groups?: Group[] } };
}

interface StoreError {
	code?: string;
	data?: { issues?: Issue[]; cart?: StoreCart };
}

const groupsOf = ( cart: StoreCart | undefined ): Group[] =>
	cart?.extensions?.[ 'casoware-custom-choices' ]?.groups ?? [];

/**
 * Whether WooCommerce or WordPress refused the page before the plugin saw the request.
 *
 * @param response Of the Store API.
 */
async function isForeign( response: Response ): Promise< boolean > {
	return (
		[ 401, 403 ].includes( response.status ) &&
		! ( await json< StoreError >( response.clone() ) ).code?.startsWith(
			'cwchoice_'
		)
	);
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
			: new Unavailable( 'network', true );
	}

	if ( response.status === 429 ) {
		throw new Unavailable( 'limit' );
	}

	if ( response.status >= 500 ) {
		// The cart says itself when it could not be changed.
		const type = response.headers.get( 'Content-Type' ) ?? '';

		if ( ! type.includes( 'json' ) ) {
			throw new Unavailable( 'network', true );
		}
	}

	return response;
}

async function json< T >( response: Response ): Promise< T > {
	try {
		return ( await response.json() ) as T;
	} catch {
		throw new Unavailable( 'network', response.status >= 500 );
	}
}
