import AxeBuilder from '@axe-core/playwright';
import type { Locator, Page } from '@playwright/test';
import { expect, type Store } from './store';

export const CARTS = [ 'classic', 'block' ] as const;

export type CartKind = ( typeof CARTS )[ number ];

/** The cart page of the shortcode or of the block, through the eyes of a shopper. Both run in both themes. */
export class CartPage {
	private readonly isBlock: boolean;

	constructor(
		private readonly page: Page,
		private readonly kind: CartKind
	) {
		this.isBlock = kind === 'block';
	}

	async open( store: Store ): Promise< void > {
		await store.useCheckout( this.kind );
		await this.page.goto( this.isBlock ? '/cart/' : '/classic-cart/' );
		await expect( this.rows().first() ).toBeVisible();
	}

	/** Those that the shopper sees. The block has one for each choice, too. */
	rows(): Locator {
		return this.page
			.locator(
				this.isBlock
					? '.wc-block-cart-items__row[data-cart-item-key]'
					: 'tr.cart_item'
			)
			.filter( { visible: true } );
	}

	/**
	 * The rows of a product.
	 *
	 * @param name With which its name begins. The classic cart adds the variation to it.
	 */
	row( name: string ): Locator {
		return this.rows().filter( {
			has: this.page
				.locator(
					this.isBlock
						? '.wc-block-components-product-name'
						: 'td.product-name'
				)
				.filter( { hasText: new RegExp( `^\\s*${ name }` ) } ),
		} );
	}

	quantity( row: Locator ): Locator {
		return row.getByRole( 'spinbutton' );
	}

	/**
	 * How many units a row says that it has, whether or not the number can be changed.
	 *
	 * @param row
	 */
	async units( row: Locator ): Promise< number > {
		const field = this.quantity( row );
		return Number(
			( await field.count() )
				? await field.inputValue()
				: await row.locator( '.cwchoice-units' ).textContent()
		);
	}

	/**
	 * Set the quantity and wait for the cart.
	 *
	 * @param row
	 * @param quantity
	 */
	async change( row: Locator, quantity: number ): Promise< void > {
		await this.quantity( row ).fill( String( quantity ) );

		if ( ! this.isBlock ) {
			await this.page
				.getByRole( 'button', { name: 'Update cart' } )
				.click();
		}
	}

	remover( row: Locator ): Locator {
		return row.locator(
			this.isBlock ? '.wc-block-cart-item__remove-link' : 'a.remove'
		);
	}

	undo(): Locator {
		return this.page.getByRole( 'link', { name: 'Undo?' } );
	}

	/**
	 * What the page tells the shopper about a change.
	 *
	 * @param about Part of the text.
	 */
	message( about: string ): Locator {
		return this.page
			.locator(
				'.woocommerce-message, .wc-block-components-notice-banner.is-success'
			)
			.filter( { hasText: about } )
			.first();
	}

	/** What stands between the cart and the checkout. */
	error(): Locator {
		return this.page
			.locator(
				'.woocommerce-error, .wc-block-components-notice-banner.is-error'
			)
			.first();
	}

	subtotal(): Locator {
		return this.isBlock
			? this.page
					.locator( '.wc-block-components-totals-item' )
					.filter( { hasText: /^Subtotal/ } )
					.locator( '.wc-block-components-totals-item__value' )
			: this.page.locator( '.cart-subtotal .amount' );
	}

	/** Barriers in the rows. The rest of the page belongs to WooCommerce and the theme. */
	async barriers(): Promise< string[] > {
		const { violations } = await new AxeBuilder( { page: this.page } )
			.include(
				this.isBlock
					? '.wc-block-cart-items'
					: '.woocommerce-cart-form__contents'
			)
			// Both tables come from WooCommerce, and so do their colors.
			.disableRules( [ 'color-contrast' ] )
			.analyze();
		return violations
			.filter( ( { impact } ) =>
				[ 'serious', 'critical' ].includes( impact ?? '' )
			)
			.map(
				( { id, nodes } ) =>
					`${ id }: ${ nodes.map( ( { html } ) => html ).join( ' ' ) }`
			);
	}
}

/**
 * What the page scrolls sideways, in pixels.
 *
 * @param page
 */
export const overflow = ( page: Page ): Promise< number > =>
	page.evaluate( () => {
		const { scrollWidth, clientWidth } = document.documentElement;
		return scrollWidth - clientWidth;
	} );
