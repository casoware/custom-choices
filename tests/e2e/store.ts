import { test as base, expect, type APIRequestContext } from '@playwright/test';
import fixtures from '../fixtures/definitions.json';

export { expect };

export interface Order {
	id: number;
	status: string;
	payment: string;
	customer: number;
	email: string;
	currency: string;
	lines: {
		productId: number;
		variationId: number;
		quantity: number;
		subtotal: string;
		total: string;
	}[];
	shipping: string;
	tax: string;
	total: string;
}

interface State {
	time: number;
	orders: Order[];
	stock: Record< string, number | null >;
	violations: string[];
}

/** The test store seen from outside. Its control route is in tests/doubles/store.php. */
export class Store {
	/** The options that bin/test-env up was called with. */
	readonly theme = process.env.CWCHOICE_THEME as 'classic' | 'block';
	readonly pair = process.env.CWCHOICE_PAIR as 'min' | 'current';
	readonly storage = process.env.CWCHOICE_STORAGE as 'hpos' | 'legacy';

	constructor( private readonly api: APIRequestContext ) {}

	/** Back to the freshly seeded store. Every test starts with this. */
	async reset(): Promise< void > {
		await this.call( 'POST', 'reset' );
	}

	/**
	 * Change options of the store; null deletes one.
	 * @param options
	 */
	async setOptions( options: Record< string, unknown > ): Promise< void > {
		await this.call( 'POST', 'options', options );
	}

	/**
	 * Switch a double on, or off with null.
	 * @param name
	 * @param value
	 */
	async useDouble(
		name: string,
		value: string | null = '1'
	): Promise< void > {
		await this.setOptions( { [ `cwchoice_test_${ name }` ]: value } );
	}

	/**
	 * Products and prices like the `catalogPatch` of a vector.
	 * @param patches
	 */
	async patchCatalog(
		patches: Record< number, Record< string, unknown > >
	): Promise< void > {
		await this.call( 'POST', 'catalog', patches );
	}

	/**
	 * Use the cart and checkout pages of this kind, whatever the theme is.
	 *
	 * @param kind Shortcode pages or block pages.
	 */
	async useCheckout( kind: 'classic' | 'block' ): Promise< void > {
		await this.call( 'POST', 'checkout', { kind } );
	}

	/**
	 * Show products with the Add to Cart + Options block, or with the form that the theme comes with.
	 * @param kind
	 */
	async useProductPage( kind: 'classic' | 'block' ): Promise< void > {
		await this.call( 'POST', 'product-page', { kind } );
	}

	/**
	 * Publish a definition of tests/fixtures/definitions.json.
	 * @param key       Such as `cable@7`.
	 * @param placement Where the merchant wants the form.
	 */
	async publish(
		key: string,
		placement?: 'form' | 'manual'
	): Promise< void > {
		await this.call( 'POST', 'definition', { key, placement } );
	}

	/**
	 * Add a coupon.
	 * @param props As WooCommerce names them, such as `code` and `discount_type`.
	 */
	async addCoupon( props: Record< string, unknown > ): Promise< void > {
		await this.call( 'POST', 'coupon', props );
	}

	/**
	 * Publish a page.
	 * @param slug    Its address; the title is the same word.
	 * @param content As the editor stores it.
	 */
	async addPage( slug: string, content: string ): Promise< void > {
		await this.call( 'POST', 'page', { slug, content } );
	}

	/**
	 * Write the description of a product.
	 * @param product
	 * @param content As the editor stores it.
	 */
	async describe( product: number, content: string ): Promise< void > {
		await this.call( 'POST', 'page', { product, content } );
	}

	/**
	 * Publish the next revision of the definition in force, with other labels.
	 * @param key    Such as `cable@7`.
	 * @param labels By ID of the node.
	 */
	async relabel(
		key: string,
		labels: Record< string, string >
	): Promise< void > {
		await this.revise(
			key,
			Object.fromEntries(
				Object.entries( labels ).map( ( [ id, label ] ) => [
					id,
					{ label },
				] )
			)
		);
	}

	/**
	 * Publish the next revision of the definition in force, with changed nodes.
	 * @param key     Such as `cable@7`.
	 * @param changes Properties by ID of the node.
	 */
	async revise(
		key: string,
		changes: Record< string, Record< string, unknown > >
	): Promise< void > {
		const { nodes } = (
			fixtures.definitions as unknown as Record<
				string,
				{ nodes: { id: string }[] }
			>
		 )[ key ] ?? { nodes: [] };
		await this.call( 'POST', 'definition', {
			key,
			nodes: nodes.map( ( node ) => ( {
				...node,
				...changes[ node.id ],
			} ) ),
		} );
	}

	/**
	 * Publish a definition with other nodes and rules.
	 * @param key   Whose product it is for, such as `cable@7`.
	 * @param nodes
	 * @param rules
	 */
	async publishNodes(
		key: string,
		nodes: object[],
		rules: object[] = []
	): Promise< void > {
		await this.publish( key );
		await this.call( 'POST', 'definition', { key, nodes, rules } );
	}

	/**
	 * Take a product or variation out of every cart, as other code or a damaged session does.
	 * @param product
	 */
	async loseRow( product: number ): Promise< void > {
		await this.call( 'POST', 'lost-row', { product } );
	}

	/** Run the actions that are due in Action Scheduler. */
	async runActions(): Promise< void > {
		await this.call( 'POST', 'actions' );
	}

	/** Every placed order, oldest first. */
	async orders(): Promise< Order[] > {
		return ( await this.state() ).orders;
	}

	async stock( productId: number ): Promise< number | null | undefined > {
		return ( await this.state( [ productId ] ) ).stock[ productId ];
	}

	/**
	 * What a double recorded: mail, gateway, carrier, price-owner or recorded-group.
	 * @param channel
	 */
	async log( channel: string ): Promise< Record< string, unknown >[] > {
		return this.call( 'GET', `log?channel=${ channel }` );
	}

	async state( products: number[] = [] ): Promise< State > {
		const query = products.map( ( id ) => `stock[]=${ id }` ).join( '&' );
		return this.call( 'GET', `state?${ query }` );
	}

	private async call< T >(
		method: string,
		route: string,
		data?: unknown
	): Promise< T > {
		const response = await this.api.fetch(
			`/wp-json/cwchoice-test/v1/${ route }`,
			{ method, data }
		);
		expect( response.ok(), await response.text() ).toBe( true );
		return response.json();
	}
}

/** `test` with the store as a fixture. It restores the store first and looks for violations at the end. */
export const test = base.extend< { store: Store } >( {
	store: [
		async ( { playwright, baseURL }, use ) => {
			// A context of its own, so that the control route never touches the cookies of the shopper.
			const api = await playwright.request.newContext( { baseURL } );
			const store = new Store( api );
			await store.reset();
			await use( store );
			expect( ( await store.state() ).violations ).toEqual( [] );
			await api.dispose();
		},
		{ auto: true },
	],
} );
