import type { APIResponse, Page } from '@playwright/test';
import { logIn } from './shopper';
import { expect } from './store';

// The routes of the shop without its pages, with the cookies of one shopper.

const CART = '/wp-json/wc/store/v1/cart';
const ADDRESS = {
	first_name: 'Alex',
	last_name: 'Example',
	address_1: '100 Example Street',
	city: 'Springfield',
	state: 'IL',
	postcode: '62701',
	country: 'US',
	phone: '2175550100',
};

export class StoreApi {
	private constructor(
		private readonly page: Page,
		private readonly headers: Record< string, string >
	) {}

	/**
	 * @param page    Whose cookies the calls carry. It opens no page of the shop.
	 * @param shopper A guest, or a user whose password is the name.
	 */
	static async of( page: Page, shopper: string ): Promise< StoreApi > {
		const headers: Record< string, string > = {};

		if ( shopper !== 'guest' ) {
			await logIn( page, shopper );
			headers[ 'X-WP-Nonce' ] = await (
				await page.request.get(
					'/wp-admin/admin-ajax.php?action=rest-nonce'
				)
			).text();
		}

		const cart = await page.request.get( CART, { headers } );
		headers.Nonce = cart.headers().nonce ?? '';
		return new StoreApi( page, headers );
	}

	private post( route: string, data: unknown ): Promise< APIResponse > {
		return this.page.request.post( route, { headers: this.headers, data } );
	}

	/** Rows and configured products, and nothing that changes by itself. */
	async cart(): Promise< { items: unknown[]; groups: unknown[] } > {
		const cart = await (
			await this.page.request.get( CART, { headers: this.headers } )
		).json();
		return {
			items: cart.items,
			groups: cart.extensions[ 'casoware-custom-choices' ].groups,
		};
	}

	async addProduct( id: number ): Promise< void > {
		const added = await this.post( `${ CART }/add-item`, {
			id,
			quantity: 1,
		} );
		expect( added.status(), await added.text() ).toBe( 201 );
	}

	async quote( selection: unknown ): Promise< {
		sequence: number;
		issues: { error: string; path: string }[];
		quoteFingerprint: string;
	} > {
		const response = await this.post(
			'/wp-json/casoware-custom-choices/v1/quote',
			{ sequence: 1, selection }
		);
		return response.json();
	}

	add(
		selection: unknown,
		quoteFingerprint: string
	): Promise< APIResponse > {
		return this.post( `${ CART }/extensions`, {
			namespace: 'casoware-custom-choices',
			data: {
				op: 'add',
				requestId: `request-${ Date.now() }`,
				selection: JSON.stringify( selection ),
				quoteFingerprint,
			},
		} );
	}

	checkout(): Promise< APIResponse > {
		return this.post( '/wp-json/wc/store/v1/checkout', {
			billing_address: { ...ADDRESS, email: 'alex@shop.test' },
			shipping_address: ADDRESS,
			payment_method: 'cod',
		} );
	}
}
