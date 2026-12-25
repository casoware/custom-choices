<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

/** All units of one product in several orders. */
final readonly class Total {
	/**
	 * @param PickLine                 $line   The first one; its SKU, name and details are those of all.
	 * @param int|float                $units
	 * @param array<string, int|float> $orders Units by number of the order.
	 */
	private function __construct(
		public PickLine $line,
		public int|float $units,
		public array $orders,
	) {}

	/**
	 * @param list<OrderSheet> $sheets
	 * @return list<self> By SKU, those without one at the end.
	 */
	public static function of( array $sheets ): array {
		$totals = array();

		foreach ( $sheets as $sheet ) {
			foreach ( $sheet->lines as $line ) {
				$total  = $totals[ $line->identity() ] ?? null;
				$orders = $total->orders ?? array();

				$orders[ $sheet->number ]    = Units::of( ( $orders[ $sheet->number ] ?? 0 ) + $line->units );
				$totals[ $line->identity() ] = new self( $total->line ?? $line, Units::of( ( $total->units ?? 0 ) + $line->units ), $orders );
			}
		}

		usort( $totals, static fn( self $a, self $b ): int => array( '' === $a->line->sku, 0 ) <=> array( '' === $b->line->sku, strnatcasecmp( $b->line->sku, $a->line->sku ) ) ?: strcmp( $a->line->name . implode( $a->line->details ), $b->line->name . implode( $b->line->details ) ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means equal.

		return $totals;
	}
}
