<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use WC_Product;
use WC_Product_Attribute;
use WC_Product_Variation;
use WP_Term;

/**
 * The attributes that decide between the variations of a product. Informational attributes are left out.
 */
final class Axes {
	/**
	 * The values that each product allows, in the order in which the shop shows them: slugs of terms for a global
	 * attribute, the text itself for one that only this product has.
	 *
	 * @param array<int, WC_Product> $products Variable products by ID.
	 * @return array<int, array<string, list<string>>> Values by axis, such as `pa_finish`, by product.
	 */
	public static function of( array $products ): array {
		$found = array();

		foreach ( $products as $id => $product ) {
			$found[ $id ] = array();

			foreach ( $product->get_attributes() as $attribute ) {
				if ( $attribute instanceof WC_Product_Attribute && $attribute->get_variation() ) {
					$found[ $id ][ sanitize_title( $attribute->get_name() ) ] = $attribute;
				}
			}
		}

		// The order of the terms is metadata. One statement reads it for all of them.
		$global = array_filter( array_merge( ...array_map( array_values( ... ), array_values( $found ) ) ), static fn( WC_Product_Attribute $attribute ): bool => $attribute->is_taxonomy() );
		update_termmeta_cache( array_values( array_unique( array_merge( ...array_map( static fn( WC_Product_Attribute $attribute ): array => $attribute->get_options(), array_values( $global ) ) ) ) ) );

		return array_map( static fn( array $attributes ): array => array_map( self::values( ... ), $attributes ), $found );
	}

	/**
	 * @param array<string, list<string>> $axes Of the parent.
	 * @return array<string, string|null> The value of the variation on every axis, null for "any".
	 */
	public static function of_variation( WC_Product_Variation $variation, array $axes ): array {
		$stored     = $variation->get_attributes();
		$attributes = array();

		foreach ( array_keys( $axes ) as $axis ) {
			$value               = $stored[ $axis ] ?? '';
			$attributes[ $axis ] = is_string( $value ) && '' !== $value ? $value : null;
		}

		return $attributes;
	}

	/**
	 * @return list<string>
	 */
	private static function values( WC_Product_Attribute $attribute ): array {
		if ( ! $attribute->is_taxonomy() ) {
			return array_values( array_map( strval( ... ), $attribute->get_options() ) );
		}

		$terms = $attribute->get_terms() ?? array();
		$rank  = match ( wc_attribute_orderby( $attribute->get_name() ) ) {
			'name'     => static fn(): int => 0,
			'name_num' => static fn( WP_Term $term ): float => (float) $term->name,
			'id'       => static fn( WP_Term $term ): int => $term->term_id,
			default    => static fn( WP_Term $term ): int => (int) get_term_meta( $term->term_id, 'order', true ),
		};

		// Terms with the same rank follow by name, as in the lists of the shop.
		usort( $terms, static fn( WP_Term $a, WP_Term $b ): int => array( $rank( $a ), $a->name ) <=> array( $rank( $b ), $b->name ) );

		return array_column( $terms, 'slug' );
	}
}
