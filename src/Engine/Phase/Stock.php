<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Plan\StockDemand;

/**
 * Phase 6: every stock owner can cover what the group and the rest of the cart take from it together, and a
 * product that is sold individually is there once.
 */
final class Stock implements Phase {
	public function run( Evaluation $evaluation ): array {
		$catalog = $evaluation->catalog;
		$paths   = array();
		$single  = array();
		$issues  = array();

		foreach ( $evaluation->identities as $path => $identity ) {
			if ( null !== $identity->stock_owner_id ) {
				$paths[ $identity->stock_owner_id ][] = (string) $path;
			}

			if ( true === $catalog->product( $identity->concrete_id() )?->sold_individually ) {
				$single[ $identity->concrete_id() ][] = (string) $path;
			}
		}

		foreach ( $paths as $owner => $drawing ) {
			// An owner without a balance has nothing to give.
			$pool   = $catalog->pools[ $owner ] ?? new StockPool( $owner, 0 );
			$demand = new StockDemand( $owner, $this->units( $evaluation, $drawing ), $catalog->cart_demand[ $owner ] ?? 0, $pool->quantity, $pool->backorders, $drawing );

			$evaluation->demand[] = $demand;

			if ( ! $demand->is_covered() && Backorders::No === $pool->backorders ) {
				$issues[] = new Issue( IssueCode::InsufficientStock, $drawing[0], $owner, remaining: $demand->remaining() );
				continue;
			}

			// The shop can call a product sold out before the balance is used up.
			foreach ( $drawing as $path ) {
				if ( StockStatus::OutOfStock === $catalog->product( $evaluation->identities[ $path ]->concrete_id() )?->stock_status && Backorders::No === $pool->backorders ) {
					$issues[] = new Issue( IssueCode::OutOfStock, $path );
				}
			}
		}

		foreach ( $single as $id => $drawing ) {
			$elsewhere = $catalog->cart_units[ $id ] ?? 0;

			if ( $elsewhere + $this->units( $evaluation, $drawing ) > 1 ) {
				$issues[] = new Issue( IssueCode::QuantityRange, $drawing[0], remaining: max( 0, 1 - $elsewhere ) );
			}
		}

		return $issues;
	}

	/**
	 * The sum fits an integer: a group has at most 100 lines, each with an exact number of units.
	 *
	 * @param list<string> $paths
	 */
	private function units( Evaluation $evaluation, array $paths ): int {
		return array_sum( array_map( static fn( string $path ): int => $evaluation->units[ $path ], $paths ) );
	}
}
