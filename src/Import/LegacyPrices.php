<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Import;

/**
 * What a shopper pays today for a product with dropdowns, computed from the source alone: the price of the product plus
 * the amount of every chosen option, times the quantity, rounded once for the line.
 *
 * It is the second opinion about the new prices, so it shares no code with what computes those, and must not. With the
 * prices that a reviewer has changed, it says what the new definition is expected to charge.
 */
final readonly class LegacyPrices {
	/** Millionths, as whole numbers. */
	private const SCALE = 6;

	/**
	 * @param list<SourceGroup> $groups
	 * @param int               $decimals Of the currency.
	 * @param array<int, array<int, string>> $changed Prices instead of those in the source, by position of the group and index of the option.
	 */
	public function __construct( private array $groups, private int $decimals, private array $changed = array() ) {}

	/**
	 * @param string         $price   Of one unit of the product, as the shop has it.
	 * @param list<int|null> $answers Index of the chosen option of every group, null for none.
	 * @return int|null Minor units. Null when it cannot be computed exactly.
	 */
	public function line( string $price, array $answers, int $quantity ): ?int {
		if ( $this->decimals > self::SCALE || '' === $price ) {
			return null;
		}

		$total = self::scaled( $price );

		foreach ( $answers as $at => $index ) {
			$added = null === $index ? 0 : self::scaled( $this->changed[ $at ][ $index ] ?? $this->groups[ $at ]->options[ $index ]->price );
			$total = null === $total || null === $added ? null : $total + $added;
		}

		$total = null === $total ? null : $total * $quantity;
		$minor = 10 ** ( self::SCALE - $this->decimals );

		// A number that is too large becomes a float.
		return is_int( $total ) ? intdiv( $total + intdiv( $minor, 2 ), $minor ) : null;
	}

	private static function scaled( string $price ): ?int {
		if ( '' === $price ) {
			return 0;
		}

		if ( 1 !== preg_match( '/^([0-9]{0,12})(?:\.([0-9]*))?$/D', $price, $parts ) ) {
			return null;
		}

		$fraction = $parts[2] ?? '';

		// More places than counted here are not rounded, they are given up.
		return '' === trim( substr( $fraction, self::SCALE ), '0' ) ? (int) ( $parts[1] . str_pad( substr( $fraction, 0, self::SCALE ), self::SCALE, '0' ) ) : null;
	}
}
