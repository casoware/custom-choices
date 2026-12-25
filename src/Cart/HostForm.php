<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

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

		if ( ! $product instanceof WC_Product || ! $quotes->has_page( $product_id, null ) || ! self::has_add_form( $product ) ) {
			return false;
		}

		try {
			return null !== self::placement( $quotes, $product )
				&& null !== $quotes->form( $product_id )->plan;
		} catch ( Throwable ) {
			// The page of the product could not say it either.
			return false;
		}
	}

	/** Whether it can be bought on its page, which has nothing to choose any more. */
	public static function is_plain( QuoteService $quotes, int $product_id ): bool {
		$product = wc_get_product( $product_id );

		try {
			return $product instanceof WC_Product && $product->is_purchasable() && $quotes->has_page( $product_id, null ) && null === self::placement( $quotes, $product ) && ! $quotes->is_on_hold( $product_id, self::variations( $product ) );
		} catch ( Throwable ) {
			return false;
		}
	}

	private static function placement( QuoteService $quotes, WC_Product $product ): ?string {
		return $quotes->placement( $product->get_id(), self::variations( $product ) );
	}

	/**
	 * @return list<int>
	 */
	private static function variations( WC_Product $product ): array {
		return $product instanceof WC_Product_Variable ? array_values( array_map( intval( ... ), $product->get_children() ) ) : array();
	}

	/** The templates of WooCommerce leave the form out when there is nothing to put into the cart. */
	private static function has_add_form( WC_Product $product ): bool {
		return $product instanceof WC_Product_Variable
			? array() !== $product->get_available_variations( 'objects' )
			: $product->is_purchasable() && $product->is_in_stock();
	}
}
