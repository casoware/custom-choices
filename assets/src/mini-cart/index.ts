import { isAbout } from './notices';

/*
 * The Mini-Cart block says of every row that it changed or went, also of the rows that are only there as a choice of
 * another product. The styles of this plugin hide those rows; this hides the messages. The block has no way to ask.
 */

const HIDDEN_NAMES =
	'.wc-block-cart-items__row:has(.cwchoice-hidden) .wc-block-components-product-name';

for ( const drawer of document.querySelectorAll< HTMLElement >(
	'.wc-block-mini-cart__drawer'
) ) {
	// Of a row that went, only the message is left.
	const names = new Set< string >();

	const look = () => {
		for ( const { textContent } of drawer.querySelectorAll(
			HIDDEN_NAMES
		) ) {
			if ( textContent?.trim() ) {
				names.add( textContent.trim() );
			}
		}

		for ( const notice of drawer.querySelectorAll< HTMLElement >(
			'.wc-block-components-notice-banner'
		) ) {
			if ( isAbout( names, notice.textContent ?? '' ) ) {
				notice.style.setProperty( 'display', 'none', 'important' );
			} else {
				notice.style.removeProperty( 'display' );
			}
		}
	};

	look();
	new MutationObserver( look ).observe( drawer, {
		childList: true,
		characterData: true,
		subtree: true,
	} );
}
