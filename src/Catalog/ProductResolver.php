<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Selection;

/**
 * Which products an evaluation needs, and which variation some attributes mean.
 */
final class ProductResolver {
	/**
	 * Every product and variation that the definitions offer or bind and that the selection names.
	 *
	 * @param list<Definition> $definitions
	 * @return list<int> For SnapshotBuilder::build().
	 */
	public static function reachable( array $definitions, Selection $selection ): array {
		$ids = array( $selection->host_id, $selection->variation_id );

		foreach ( $selection->choices as $choice ) {
			array_push( $ids, $choice->product_id, $choice->variation_id );
		}

		return self::unique( array( ...$ids, ...self::named_by( $definitions ) ) );
	}

	/**
	 * Every product and variation that the definitions offer or bind, whatever a shopper chooses.
	 *
	 * @param list<Definition> $definitions
	 * @return list<int>
	 */
	public static function offered( array $definitions ): array {
		return self::unique( self::named_by( $definitions ) );
	}

	/**
	 * The variation that WooCommerce finds for these attributes: the first enabled one, by menu order and then by
	 * ID, that has each value or accepts any.
	 *
	 * @param array<string, string> $attributes By axis, such as `pa_finish` => `black`.
	 * @return int|null Null when an axis has no allowed value yet, or nothing matches.
	 */
	public static function variation( CatalogSnapshot $catalog, int $product_id, array $attributes ): ?int {
		$parent = $catalog->product( $product_id );
		$values = array_intersect_key( $attributes, $parent->axes ?? array() );

		foreach ( $parent->axes ?? array() as $axis => $domain ) {
			if ( ! in_array( $values[ $axis ] ?? null, $domain, true ) ) {
				return null;
			}
		}

		return null === $parent ? null : IdentityResolver::first_match( $parent, $values );
	}

	/**
	 * @param list<Definition> $definitions
	 * @return list<int|null>
	 */
	private static function named_by( array $definitions ): array {
		$ids = array();

		foreach ( $definitions as $definition ) {
			foreach ( $definition->all_nodes() as $node ) {
				$products = $node->candidates();

				foreach ( $node->binding_sets() as $bindings ) {
					foreach ( $bindings as $binding ) {
						$products[] = $binding->product;
					}
				}

				array_push( $ids, ...array_merge( ...array_map( static fn( ProductRef $product ): array => array( $product->product_id, $product->variation_id ), $products ) ) );
			}
		}

		return $ids;
	}

	/**
	 * @param list<int|null> $ids
	 * @return list<int>
	 */
	private static function unique( array $ids ): array {
		return array_values( array_unique( array_filter( $ids, is_int( ... ) ) ) );
	}
}
