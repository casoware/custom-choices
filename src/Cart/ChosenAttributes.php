<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cart;

use WC_Product;
use WP_Term;

/**
 * What the shopper chose of a product that an answer adds, such as its color. Attributes that the merchant fixed are not
 * among them: those are part of the answer.
 */
final class ChosenAttributes {
	/**
	 * @param string $selection  JSON of the group.
	 * @param string $path       Of the product.
	 * @param int    $product_id The product, or the variable product that it is a variation of.
	 * @return list<array{label: string, text: string}> In words, not escaped.
	 */
	public static function of( string $selection, string $path, int $product_id ): array {
		$chosen  = json_decode( $selection, true )['bindingAttributes'][ $path ] ?? array();
		$product = is_array( $chosen ) && array() !== $chosen ? wc_get_product( $product_id ) : null;
		$texts   = array();

		foreach ( is_array( $chosen ) ? array_filter( $chosen, is_string( ... ) ) : array() as $axis => $value ) {
			$term    = taxonomy_exists( (string) $axis ) ? get_term_by( 'slug', $value, (string) $axis ) : null;
			$texts[] = array(
				'label' => wc_attribute_label( (string) $axis, $product instanceof WC_Product ? $product : '' ),
				'text'  => $term instanceof WP_Term ? $term->name : $value,
			);
		}

		return $texts;
	}
}
