import type { Config } from './server';

interface JQuery {
	( target: EventTarget | string ): {
		trigger: ( event: string, data?: unknown[] ) => void;
		replaceWith: ( html: string ) => void;
	};
}

const ADDED = 'wc-blocks_added_to_cart';

/**
 * Tell the rest of the page that the cart has changed, as WooCommerce does after an add of its own: carts and
 * mini-carts of classic themes listen to jQuery, those made of blocks to an event of the document.
 *
 * @param config From the page.
 */
export async function announceAdd( config: Config ): Promise< void > {
	const { jQuery, wc_add_to_cart_params: hasClassicScript } =
		window as unknown as {
			jQuery?: JQuery;
			wc_add_to_cart_params?: unknown;
		};
	let isBridged = false;
	const note = () => {
		isBridged = true;
	};
	document.addEventListener( ADDED, note, { capture: true } );

	if ( jQuery ) {
		try {
			const response = await fetch( config.fragmentsUrl, {
				method: 'POST',
				credentials: 'same-origin',
			} );
			const { fragments, cart_hash: hash } = await response.json();

			jQuery( document.body ).trigger( 'added_to_cart', [
				fragments,
				hash,
			] );

			// Usually the script of WooCommerce does this. A shop can switch it off.
			if ( ! hasClassicScript ) {
				for ( const [ selector, html ] of Object.entries(
					fragments ?? {}
				) ) {
					jQuery( selector ).replaceWith( String( html ) );
				}
			}
		} catch {
			// The product is in the cart. Only the small cart on this page still shows the old content.
		}
	}

	document.removeEventListener( ADDED, note, { capture: true } );

	// Scripts of the blocks can translate the jQuery event themselves.
	if ( ! isBridged ) {
		document.body.dispatchEvent(
			new CustomEvent( ADDED, {
				bubbles: true,
				cancelable: true,
				detail: { preserveCartData: false },
			} )
		);
	}
}
