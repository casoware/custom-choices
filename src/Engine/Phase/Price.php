<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine\Phase;

use Casoware\CustomChoices\Engine\Allocation;
use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\Definition\HostIncentive;
use Casoware\CustomChoices\Engine\Definition\Node;
use Casoware\CustomChoices\Engine\Definition\PriceBasis;
use Casoware\CustomChoices\Engine\Definition\PriceMode;
use Casoware\CustomChoices\Engine\Definition\PriceRule;
use Casoware\CustomChoices\Engine\Evaluation\Evaluation;
use Casoware\CustomChoices\Engine\Evaluation\Occurrence;
use Casoware\CustomChoices\Engine\Evaluation\PackagePlan;
use Casoware\CustomChoices\Engine\Evaluation\UnitPrice;
use Casoware\CustomChoices\Engine\Fraction;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Overflow;
use Casoware\CustomChoices\Engine\Plan\Adjustment;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\StockDemand;

/**
 * Phase 7: what every line costs and what travels together.
 *
 * Every price starts from the clean catalog price. A line is exact until its extended amount is rounded, once.
 */
final class Price implements Phase {
	private const MERCHANDISE = 'merchandise';

	public function run( Evaluation $evaluation ): array {
		$issues = array();
		$winner = $this->winning_offer( $evaluation );
		$steps  = array();

		foreach ( $evaluation->occurrences as $occurrence ) {
			try {
				$parts = $this->charges( $evaluation, $occurrence, $winner?->incentive );

				if ( null === $parts ) {
					$issues[] = new Issue( IssueCode::MissingPrice, $occurrence->path );
					continue;
				}

				$evaluation->lines[] = $this->line( $evaluation, $occurrence, $parts );
				$steps[]             = array(
					'path'  => $occurrence->path,
					'mode'  => self::mode( $occurrence )->value,
					'exact' => (object) array_map( static fn( Fraction $part ): string => $part->to_text(), $parts ),
				);
			} catch ( Overflow ) {
				$issues[] = new Issue( IssueCode::LimitExceeded, $occurrence->path );
			}
		}

		$evaluation->trace['prices'] = $steps;

		if ( array() !== $issues ) {
			return $issues;
		}

		$deal = $evaluation->lines[0]->charges[ Adjustment::HOST_DEAL ] ?? 0;

		if ( null !== $winner && 0 !== $deal ) {
			$evaluation->adjustments[] = new Adjustment( Adjustment::HOST_DEAL, Occurrence::HOST, $winner->node, $deal );
		}

		try {
			$evaluation->subtotal = Money::add( ...array_map( static fn( Line $line ): int => $line->amount, $evaluation->lines ) );
			$evaluation->packages = PackagePlan::of( $evaluation );
		} catch ( Overflow ) {
			return array( new Issue( IssueCode::LimitExceeded, '' ) );
		}

		return array();
	}

	/**
	 * One incentive for the host, never several: the one from the definition with the first place, then the node with the
	 * smallest ID. The others are recorded for staff.
	 */
	private function winning_offer( Evaluation $evaluation ): ?Occurrence {
		$place = array();

		foreach ( $evaluation->definitions as $index => $definition ) {
			$place += array_fill_keys( array_map( static fn( Node $node ): string => $node->id, $definition->all_nodes() ), $index );
		}

		$key    = static fn( Occurrence $offer ): array => array( $place[ $offer->node ], $offer->node, $offer->path );
		$offers = array_values( array_filter( $evaluation->occurrences, static fn( Occurrence $occurrence ): bool => null !== $occurrence->incentive ) );
		usort( $offers, static fn( Occurrence $a, Occurrence $b ): int => $key( $a ) <=> $key( $b ) );

		$evaluation->trace['offers'] = array_map(
			static fn( Occurrence $offer, int $rank ): array => array(
				'path' => $offer->path,
				'wins' => 0 === $rank,
			),
			$offers,
			array_keys( $offers )
		);

		return $offers[0] ?? null;
	}

	/**
	 * The exact parts of the extended amount. They never add up to less than zero.
	 *
	 * @return array<string, Fraction>|null Null when a price that is needed is missing.
	 * @throws Overflow When a part cannot be exact.
	 */
	private function charges( Evaluation $evaluation, Occurrence $occurrence, ?HostIncentive $incentive ): ?array {
		$host    = $this->product( $evaluation, $evaluation->occurrences[0] );
		$product = $this->product( $evaluation, $occurrence );
		$units   = $evaluation->units[ $occurrence->path ];
		$rule    = $occurrence->independent ? new PriceRule( PriceMode::Catalog, null, PriceBasis::Active, null, false ) : $occurrence->price;
		$price   = UnitPrice::of( $rule, $product, $host, $occurrence->entered );

		if ( null === $price ) {
			return null;
		}

		$charges = array( self::MERCHANDISE => $price->times( $units ) );

		if ( Occurrence::HOST === $occurrence->path && null !== $incentive ) {
			$saving = null === $incentive->percent_off ? Fraction::of( $incentive->amount_off ?? 0 ) : $price->share( $incentive->percent_off );

			$charges[ Adjustment::HOST_DEAL ] = $saving->at_most( $price )->times( -$units );
		}

		return $charges;
	}

	/**
	 * @param array<string, Fraction> $parts
	 */
	private function line( Evaluation $evaluation, Occurrence $occurrence, array $parts ): Line {
		$charges = Allocation::round( $parts );
		$product = $this->product( $evaluation, $occurrence );
		$units   = $evaluation->units[ $occurrence->path ];

		return new Line(
			$occurrence->path,
			$occurrence->parent,
			$occurrence->node,
			$occurrence->label,
			$product->name,
			$evaluation->identities[ $occurrence->path ],
			$units,
			Money::add( ...array_values( $charges ) ),
			$charges,
			Money::multiply( $product->active_price ?? 0, $units ),
			Occurrence::HOST === $occurrence->path ? null : $occurrence->fulfillment,
			$occurrence->independent,
			$occurrence->removable,
			$this->is_backordered( $evaluation, $occurrence->path, $product ),
			$product->on_sale,
			self::mode( $occurrence ),
			$occurrence->per_host,
			$occurrence->optional,
			$occurrence->as_item
		);
	}

	/** A row that does not depend on the host has the price of the catalog. */
	private static function mode( Occurrence $occurrence ): PriceMode {
		return $occurrence->independent ? PriceMode::Catalog : $occurrence->price->mode;
	}

	private function is_backordered( Evaluation $evaluation, string $path, Product $product ): bool {
		if ( null === $product->stock_owner_id ) {
			return StockStatus::OnBackorder === $product->stock_status;
		}

		return array() !== array_filter( $evaluation->demand, static fn( StockDemand $demand ): bool => in_array( $path, $demand->paths, true ) && ! $demand->is_covered() && Backorders::Notify === $demand->backorders );
	}

	/** A row that does not depend on the host is sold by the shop itself, which knows no named customer price. */
	private function product( Evaluation $evaluation, Occurrence $occurrence ): Product {
		$product = $evaluation->catalog->products[ $evaluation->identities[ $occurrence->path ]->concrete_id() ];

		return $occurrence->independent ? $product->alone() : $product;
	}
}
