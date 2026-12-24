import './style.scss';

/*
 * WooCommerce replaces the table of the classic cart when an item is removed or brought back, or a quantity changes.
 * Whatever had the focus is gone then. After a page load WooCommerce focuses its message, which also says how to undo
 * a removal; this does the same.
 */

interface JQuery {
	( target: HTMLElement ): {
		on: ( event: string, listener: () => void ) => void;
	};
}

const { jQuery } = window as unknown as { jQuery?: JQuery };

const MESSAGES = [
	'.woocommerce-message',
	'.woocommerce-error',
	'.wc-block-components-notice-banner',
]
	.map( ( name ) => `.woocommerce ${ name }` )
	.join();

let field = '';

document.addEventListener( 'focusin', ( { target } ) => {
	field =
		target instanceof HTMLInputElement && target.matches( '.cart_item *' )
			? target.name
			: '';
} );

jQuery?.( document.body ).on( 'updated_wc_div', () => {
	const { activeElement } = document;

	if ( activeElement && activeElement !== document.body ) {
		return;
	}

	const same = field
		? document.querySelector< HTMLElement >(
				`.cart_item [name="${ CSS.escape( field ) }"]`
			)
		: null;
	const message = document.querySelector< HTMLElement >( MESSAGES );

	if ( ! same && message ) {
		message.tabIndex = -1;
	}

	( same ?? message )?.focus();
} );
