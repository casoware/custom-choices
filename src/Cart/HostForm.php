<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use Casoware\CustomChoices\Policy\SalesPolicy;
use Casoware\CustomChoices\Quote\QuoteService;
use Throwable;
use WC_Product;
use WC_Product_Variable;

/**
 * Whether the choices of a product can be made now. A shopper who is sent to its page to configure it again must find
 * the form there, and not a sentence that the product is not available.
 */
final class HostForm {
	public static function is_shown( QuoteService $quotes, int $product_id ): bool {
		$product = wc_get_product( $product_id );

		if ( ! $product instanceof WC_Product || 'publish' !== $product->get_status() || SalesPolicy::is_closed( $product_id ) || ! self::has_add_form( $product ) ) {
			return false;
		}

		try {
			return null !== $quotes->placement( $product_id, $product instanceof WC_Product_Variable ? array_map( intval( ... ), $product->get_children() ) : array() )
				&& null !== $quotes->form( $product_id )->plan;
		} catch ( Throwable ) {
			// The page of the product could not say it either.
			return false;
		}
	}

	/** The templates of WooCommerce leave the form out when there is nothing to put into the cart. */
	private static function has_add_form( WC_Product $product ): bool {
		return $product instanceof WC_Product_Variable
			? array() !== $product->get_available_variations( 'objects' )
			: $product->is_purchasable() && $product->is_in_stock();
	}
}
