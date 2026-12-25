<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Quote;

use Casoware\CustomChoices\Engine\PriceContext;

/** One part of an impact report. */
final readonly class ImpactPage {
	/**
	 * @param list<ImpactRow> $rows    By product. A part without rows can still have a next one.
	 * @param int|null        $next    Cursor of the next part, null after the last one.
	 * @param string          $basis   Goes back with the cursor, so that all parts describe the same change.
	 * @param PriceContext    $prices  Currency and decimals of the amounts.
	 * @param list<int>       $missing Products and variations that the definition names and that do not exist. Only in the first part.
	 */
	public function __construct(
		public array $rows,
		public ?int $next,
		public string $basis,
		public PriceContext $prices,
		public array $missing,
	) {}

	/**
	 * Numbers to add up over the parts.
	 *
	 * @return array{hosts: int, added: int, removed: int, kept: int, other: int, repriced: int, blocked: int, onHold: int, withoutParts: int}
	 */
	public function counts(): array {
		$counts = array_replace( array_fill_keys( array( 'added', 'removed', 'kept', 'other' ), 0 ), array_count_values( array_column( $this->rows, 'change' ) ) );

		$sales = array_column( $this->rows, 'sale' );

		return array(
			'hosts'        => count( $this->rows ),
			'added'        => $counts['added'],
			'removed'      => $counts['removed'],
			'kept'         => $counts['kept'],
			'other'        => $counts['other'],
			'repriced'     => count( array_filter( $this->rows, static fn( ImpactRow $row ): bool => array() !== $row->prices ) ),
			'blocked'      => count( array_filter( $this->rows, static fn( ImpactRow $row ): bool => array() !== $row->issues ) ),
			'onHold'       => count( array_keys( $sales, 'on_hold', true ) ),
			'withoutParts' => count( array_keys( $sales, 'without_parts', true ) ),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'rows'     => array_map( static fn( ImpactRow $row ): array => $row->to_array(), $this->rows ),
			'counts'   => $this->counts(),
			'next'     => $this->next,
			'basis'    => $this->basis,
			'currency' => $this->prices->currency,
			'decimals' => $this->prices->decimals,
			'missing'  => $this->missing,
		);
	}
}
