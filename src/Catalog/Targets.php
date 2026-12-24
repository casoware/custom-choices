<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Target;
use Casoware\CustomChoices\Storage\Revisions;

/**
 * Which published definitions apply to a host.
 *
 * Products and variations are matched. A target that names anything else never adds a host, and as an exclusion it
 * always applies, so that a definition does not reach a product by mistake.
 */
final readonly class Targets {
	public function __construct( private Revisions $revisions ) {}

	/**
	 * Read from the documents and not from the index of references.
	 *
	 * @param int|null $variation_id Null while none is chosen; definitions for single variations then stay out.
	 * @return list<Definition> In the order in which they apply: by priority, then by key.
	 */
	public function for_host( int $product_id, ?int $variation_id = null ): array {
		return array_values(
			array_filter(
				$this->revisions->in_force(),
				static fn( Definition $definition ): bool => self::apply( $definition, $product_id, $variation_id )
			)
		);
	}

	/**
	 * Every published definition that applies to the product or to one of its variations.
	 *
	 * @param list<int> $variation_ids Of the product.
	 * @return list<Definition>
	 */
	public function around( int $product_id, array $variation_ids ): array {
		return array_values(
			array_filter(
				$this->revisions->in_force(),
				static fn( Definition $definition ): bool => array() !== array_filter( array( 0, ...$variation_ids ), static fn( int $id ): bool => self::apply( $definition, $product_id, 0 === $id ? null : $id ) )
			)
		);
	}

	private static function apply( Definition $definition, int $product_id, ?int $variation_id ): bool {
		foreach ( $definition->exclude as $target ) {
			if ( self::is_within( $target, $product_id, $variation_id ) ) {
				return false;
			}
		}

		foreach ( $definition->include as $target ) {
			if ( self::names_only_products( $target ) && self::is_within( $target, $product_id, $variation_id ) ) {
				return true;
			}
		}

		return false;
	}

	private static function is_within( Target $target, int $product_id, ?int $variation_id ): bool {
		return ( null === $target->product_id || $target->product_id === $product_id )
			&& ( null === $target->variation_id || $target->variation_id === $variation_id );
	}

	private static function names_only_products( Target $target ): bool {
		return ! $target->all && null === $target->category && null === $target->tag && null === $target->product_type;
	}
}
