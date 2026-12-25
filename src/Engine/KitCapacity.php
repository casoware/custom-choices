<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\Definition\BoxNode;
use Casoware\CustomChoices\Engine\Definition\EffectType;
use Casoware\CustomChoices\Engine\Definition\LinkMode;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\ProductNode;
use Casoware\CustomChoices\Engine\Definition\ProductRef;
use Casoware\CustomChoices\Engine\Definition\SlotNode;
use Casoware\CustomChoices\Engine\Definition\UnitBasis;

/**
 * How many of a fixed kit the stock is enough for: a host with parts that everybody gets, whatever they choose.
 *
 * It is for a number on a page. Whether something can be bought says the evaluator, which knows the whole selection
 * and the rest of the cart.
 *
 * @phpstan-type Part array{id: int, units: int, per_host: bool}
 */
final class KitCapacity {
	/**
	 * Whether there can be such a number at all. It needs nothing but the definitions.
	 *
	 * @param list<Definition> $definitions Of the host.
	 */
	public static function has_fixed_parts( array $definitions ): bool {
		$parts = self::parts( $definitions );

		return null !== $parts && array() !== $parts;
	}

	/**
	 * @param list<Definition> $definitions Of the host.
	 * @param int              $host_id     Product or variation that is sold.
	 * @param CatalogSnapshot  $catalog     With the host and every product that the definitions offer. What it knows of the
	 *                                      cart is taken off.
	 * @return int|null Null when there is no such number: without fixed parts, when the shopper decides about a part that
	 *                  is needed, and when nothing limits it.
	 */
	public static function of( array $definitions, int $host_id, CatalogSnapshot $catalog ): ?int {
		$parts = self::parts( $definitions );

		return null === $parts || array() === $parts ? null : self::count(
			array(
				array(
					'id'       => $host_id,
					'units'    => 1,
					'per_host' => true,
				),
				...$parts,
			),
			$catalog
		);
	}

	/**
	 * @param non-empty-list<Part> $parts With the host.
	 */
	private static function count( array $parts, CatalogSnapshot $catalog ): ?int {
		$owners = array();
		$single = array();
		$limits = array();

		foreach ( $parts as $part ) {
			$product = $catalog->product( $part['id'] );

			// The variation is still open.
			if ( ProductType::Variable === $product?->type ) {
				return null;
			}

			if ( null === $product || ! $catalog->is_enabled( $product ) ) {
				return 0;
			}

			$pool = $catalog->pools[ $product->stock_owner_id ?? 0 ] ?? null;

			if ( StockStatus::OutOfStock === $product->stock_status && ( null === $pool || Backorders::No === $pool->backorders ) ) {
				return 0;
			}

			if ( null !== $product->stock_owner_id && ( null === $pool || Backorders::No === $pool->backorders ) ) {
				$owners[ $product->stock_owner_id ][] = $part;
			}

			if ( $product->sold_individually ) {
				$single[ $product->id ][] = $part;
			}
		}

		foreach ( $owners as $id => $drawing ) {
			$limits[] = self::share( ( $catalog->pools[ $id ]->quantity ?? 0 ) - ( $catalog->cart_demand[ $id ] ?? 0 ), $drawing );
		}

		foreach ( $single as $drawing ) {
			$limits[] = self::share( 1, $drawing );
		}

		$limits = array_filter( $limits, is_int( ... ) );

		return array() === $limits ? null : min( $limits );
	}

	/**
	 * @param non-empty-list<Part> $drawing Everything that takes units from the same stock.
	 * @return int|null Null when the stock is enough for any number.
	 */
	private static function share( int $available, array $drawing ): ?int {
		$units = array( 0, 0 );

		foreach ( $drawing as $part ) {
			$units[ (int) $part['per_host'] ] += $part['units'];
		}

		list( $once, $each ) = $units;

		return match ( true ) {
			$available < $once => 0,
			0 === $each        => null,
			default            => intdiv( $available - $once, $each ),
		};
	}

	/**
	 * The smallest number of units of everything that is needed.
	 *
	 * @param list<Definition> $definitions
	 * @return list<Part>|null Null when a needed part is not fixed.
	 */
	private static function parts( array $definitions ): ?array {
		$needed = array();
		$parts  = array();
		$open   = array_merge( array(), ...array_map( static fn( Definition $definition ): array => $definition->nodes, $definitions ) );

		while ( array() !== $open ) {
			$node = array_shift( $open );

			if ( ! $node->required || ! $node->visible ) {
				continue;
			}

			$fixed = self::parts_of( $node );

			if ( null === $fixed ) {
				return null;
			}

			$needed[ $node->id ] = true;
			array_push( $parts, ...$fixed );
			array_push( $open, ...$node->children() );
		}

		foreach ( $definitions as $definition ) {
			$nodes = array_column( $definition->all_nodes(), null, 'id' );

			foreach ( $definition->rules as $rule ) {
				foreach ( $rule->effects as $effect ) {
					if ( self::brings_products( $nodes[ $effect->node ] ?? null ) && ( EffectType::Require === $effect->type || isset( $needed[ $effect->node ] ) ) ) {
						return null;
					}
				}
			}
		}

		return $parts;
	}

	/**
	 * @return list<Part>|null Null when the shopper decides which products it are.
	 */
	private static function parts_of( Node $node ): ?array {
		if ( ! $node instanceof ProductNode ) {
			return self::brings_products( $node ) ? null : array();
		}

		$least = $node instanceof SlotNode ? max( 1, $node->select->min ) : 1;

		if ( LinkMode::Linked !== $node->link || $least < count( $node->products ) ) {
			return null;
		}

		$units = match ( true ) {
			// None at all is no choice, so the first step counts.
			$node instanceof SlotNode => 0 === $node->units->range->min ? $node->units->step : $node->units->range->min,
			$node instanceof BoxNode  => max( 1, $node->fill->min ),
			default                   => 1,
		};

		return array_map(
			static fn( ProductRef $product ): array => array(
				'id'       => $product->concrete_id(),
				'units'    => $units,
				'per_host' => ! $node instanceof SlotNode || UnitBasis::Host === $node->units->per,
			),
			$node->products
		);
	}

	private static function brings_products( ?Node $node ): bool {
		return null !== $node && ( array() !== $node->candidates() || array() !== array_filter( $node->binding_sets() ) );
	}
}
