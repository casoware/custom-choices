<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

/** Old and new prices of a host, side by side. Amounts are minor units. */
final readonly class HostPrices {
	/** Units of the host for which prices are compared. */
	public const QUANTITIES = array( 1, 2 );

	/** Compared cases: every selection in every quantity. */
	public int $cases;

	public int $old_sum;

	public int $new_sum;

	/** @var list<array{variationId: int|null, attributes: array<string, string>, answers: list<int|null>, old: list<int|null>, new: list<int|null>}> Selections whose price would change, or cannot be computed. */
	public array $differences;

	/**
	 * @param list<array{variationId: int|null, attributes: array<string, string>, answers: list<int|null>, old: list<int|null>, new: list<int|null>}> $selections
	 *                      What was compared, with an amount for each of QUANTITIES.
	 * @param int $possible Cases that exist. More than were compared when there are too many.
	 */
	public function __construct(
		public array $selections = array(),
		public int $possible = 0,
	) {
		$this->cases       = count( $selections ) * count( self::QUANTITIES );
		$this->old_sum     = array_sum( array_merge( ...array_column( $selections, 'old' ) ) );
		$this->new_sum     = array_sum( array_merge( ...array_column( $selections, 'new' ) ) );
		$this->differences = array_values( array_filter( $selections, static fn( array $selection ): bool => $selection['old'] !== $selection['new'] || in_array( null, $selection['old'], true ) ) );
	}

	public function is_incomplete(): bool {
		return $this->cases < $this->possible;
	}

	/**
	 * @return array<string, mixed>
	 */
	public function to_array(): array {
		return array(
			'quantities'  => self::QUANTITIES,
			'cases'       => $this->cases,
			'possible'    => $this->possible,
			'incomplete'  => $this->is_incomplete(),
			'oldSum'      => $this->old_sum,
			'newSum'      => $this->new_sum,
			'differences' => count( $this->differences ),
			'selections'  => array_map( static fn( array $selection ): array => array( 'attributes' => (object) $selection['attributes'] ) + $selection, $this->selections ),
		);
	}
}
