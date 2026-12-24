<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use stdClass;

/** For which hosts a definition is, in words for staff. Whoever prints the text escapes it. */
final class TargetText {
	/**
	 * A target in words. All parts of it have to be true for a product.
	 *
	 * @param stdClass           $target   As in the document, which can be unfinished.
	 * @param array<int, string> $products Names by ID.
	 * @param array<int, string> $terms    The same for categories and tags.
	 */
	public static function of( stdClass $target, array $products, array $terms ): string {
		$parts = array();

		foreach ( get_object_vars( $target ) as $property => $value ) {
			$id      = is_int( $value ) ? $value : 0;
			$parts[] = match ( $property ) {
				'all'         => __( 'Whole store', 'casoware-custom-choices' ),
				// The name of a variation begins with the one of its product.
				'productId'   => isset( $target->variationId ) ? null : ( $products[ $id ] ?? self::missing( $id ) ),
				'variationId' => $products[ $id ] ?? self::missing( $id ),
				/* translators: %s: name of a product category. */
				'category'    => sprintf( __( 'Category %s', 'casoware-custom-choices' ), $terms[ $id ] ?? "#$id" ),
				/* translators: %s: name of a product tag. */
				'tag'         => sprintf( __( 'Tag %s', 'casoware-custom-choices' ), $terms[ $id ] ?? "#$id" ),
				'productType' => 'variable' === $value ? __( 'Variable products', 'casoware-custom-choices' ) : __( 'Simple products', 'casoware-custom-choices' ),
				default       => null,
			};
		}

		return implode( ' + ', array_filter( $parts, is_string( ... ) ) );
	}

	public static function missing( int $product_id ): string {
		/* translators: %d: ID of a product. */
		return sprintf( __( 'Missing product %d', 'casoware-custom-choices' ), $product_id );
	}
}
