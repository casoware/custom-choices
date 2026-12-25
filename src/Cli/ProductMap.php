<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Cli;

use stdClass;
use WC_Product;

/** What the product IDs in exported definitions are, for a store with other IDs. */
final class ProductMap {
	/**
	 * @param list<mixed> $documents Decoded.
	 * @return array<int, array<string, mixed>|null> By ID, ascending. Null for a product that is gone.
	 */
	public static function of( array $documents ): array {
		$ids = array();
		self::collect( $documents, $ids );
		ksort( $ids );

		return array_map( self::describe( ... ), array_combine( array_keys( $ids ), array_keys( $ids ) ) );
	}

	/**
	 * Wherever a definition names a product, the property has one of these names.
	 *
	 * @param array<int, true> $ids
	 */
	private static function collect( mixed $value, array &$ids ): void {
		if ( ! is_array( $value ) && ! $value instanceof stdClass ) {
			return;
		}

		foreach ( (array) $value as $key => $part ) {
			if ( is_int( $part ) && in_array( $key, array( 'productId', 'variationId' ), true ) ) {
				$ids[ $part ] = true;
			} else {
				self::collect( $part, $ids );
			}
		}
	}

	/**
	 * @return array<string, mixed>|null
	 */
	private static function describe( int $id ): ?array {
		$product = wc_get_product( $id );

		if ( ! $product instanceof WC_Product ) {
			return null;
		}

		$parent = $product->get_parent_id() > 0 ? wc_get_product( $product->get_parent_id() ) : null;

		return array(
			'name'       => wp_strip_all_tags( $product->get_name() ),
			'sku'        => $product->get_sku( 'edit' ),
			'parent'     => $parent instanceof WC_Product ? $parent->get_id() : null,
			'parentSku'  => $parent instanceof WC_Product ? $parent->get_sku( 'edit' ) : null,
			'attributes' => (object) ( $product->is_type( 'variation' ) ? $product->get_attributes() : array() ),
		);
	}
}
