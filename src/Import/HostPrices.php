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

	/** @var list<array{variationId: int|null, attributes: array<string, string>, answers: list<int|null>, variations: array<int, int>, open: array<int, array<string, string>>, old: list<int|null>, expected: list<int|null>, new: list<int|null>}> Selections whose new price is not the expected one, or cannot be computed. */
	public array $differences;

	/** How many of the differences have a price that nobody can calculate, mostly because a part has none. */
	public int $unknown;

	/** Selections whose price changes exactly as the reviewer has decided. */
	public int $changed;

	/**
	 * @param list<array{variationId: int|null, attributes: array<string, string>, answers: list<int|null>, variations: array<int, int>, open: array<int, array<string, string>>, old: list<int|null>, expected: list<int|null>, new: list<int|null>}> $selections
	 *                      What was compared, with an amount for each of QUANTITIES. The expected one is the old one with the prices
	 *                      that the reviewer has changed. The shopper chooses the variations of a product, and
	 *                      the open attributes of a part. Both are by position of the dropdown.
	 * @param int $possible Cases that exist. More than were compared when there are too many.
	 */
	public function __construct(
		public array $selections = array(),
		public int $possible = 0,
	) {
		$this->cases       = count( $selections ) * count( self::QUANTITIES );
		$this->old_sum     = array_sum( array_merge( ...array_column( $selections, 'old' ) ) );
		$this->new_sum     = array_sum( array_merge( ...array_column( $selections, 'new' ) ) );
		$this->differences = array_values( array_filter( $selections, static fn( array $selection ): bool => $selection['expected'] !== $selection['new'] || self::is_unknown( $selection ) ) );
		$this->unknown     = count( array_filter( $selections, self::is_unknown( ... ) ) );
		$this->changed     = count( array_filter( $selections, self::is_changed( ... ) ) );
	}

	/**
	 * Whether the price of a selection differs because of a decision, and only because of that.
	 *
	 * @param array{old: list<int|null>, expected: list<int|null>, new: list<int|null>, ...} $selection
	 */
	public static function is_changed( array $selection ): bool {
		return $selection['expected'] === $selection['new'] && $selection['old'] !== $selection['new'];
	}

	/**
	 * Whether a price of a selection cannot be calculated.
	 *
	 * @param array{old: list<int|null>, expected: list<int|null>, new: list<int|null>, ...} $selection
	 */
	public static function is_unknown( array $selection ): bool {
		return in_array( null, array( ...$selection['old'], ...$selection['expected'], ...$selection['new'] ), true );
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
			'unknown'     => $this->unknown,
			'changed'     => $this->changed,
			'selections'  => array_map( self::selection( ... ), $this->selections ),
		);
	}

	/**
	 * With the expected amounts only where a changed price makes them other than the old ones, and with the values that
	 * the shopper chooses for a part only where there are some.
	 *
	 * @param array{variationId: int|null, attributes: array<string, string>, answers: list<int|null>, variations: array<int, int>, open: array<int, array<string, string>>, old: list<int|null>, expected: list<int|null>, new: list<int|null>} $selection
	 * @return array<string, mixed>
	 */
	private static function selection( array $selection ): array {
		return array( 'attributes' => (object) $selection['attributes'] ) + array_diff_key(
			$selection,
			array_filter(
				array(
					'expected'   => $selection['expected'] === $selection['old'],
					'variations' => array() === $selection['variations'],
					'open'       => array() === $selection['open'],
				)
			)
		);
	}
}
