<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

/**
 * Turns amounts that a shop calculated with more decimals than its currency has into minor units that still add up:
 * the lines to the rounded total of all lines, and the parts of a line to the line.
 *
 * Each amount rounded on its own does not do that. Three taxes of 0.333 are 1.00 together, and 0.99 one by one.
 */
final class MoneyShares {
	/** Decimals beyond those of the currency that count. Shops keep as many, or fewer that matter. */
	private const EXTRA = 4;

	/**
	 * @template L of array-key
	 * @template P of array-key
	 * @param array<L, array<P, string>> $lines Decimal numbers, by line and part of it.
	 * @return array<L, array<P, int>>|null Minor units. Null when an amount is not a decimal number or too large.
	 */
	public static function of( array $lines, int $decimals ): ?array {
		try {
			return self::share( $lines, $decimals );
		} catch ( Overflow ) {
			return null;
		}
	}

	/**
	 * @template L of array-key
	 * @template P of array-key
	 * @param array<L, array<P, string>> $lines
	 * @return array<L, array<P, int>>|null
	 * @throws Overflow When a sum cannot be exact.
	 */
	private static function share( array $lines, int $decimals ): ?array {
		$parts = array();

		foreach ( $lines as $line => $amounts ) {
			$parts[ $line ] = array();

			foreach ( $amounts as $part => $amount ) {
				$fine = Money::parse( $amount, $decimals + self::EXTRA );

				if ( null === $fine ) {
					return null;
				}

				$parts[ $line ][ $part ] = Fraction::of( $fine, 10 ** self::EXTRA );
			}
		}

		$totals = Allocation::round( array_map( static fn( array $amounts ): Fraction => array_reduce( $amounts, static fn( Fraction $sum, Fraction $amount ): Fraction => $sum->plus( $amount ), Fraction::of( 0 ) ), $parts ) );
		$shares = array();

		foreach ( $parts as $line => $amounts ) {
			$shares[ $line ] = Allocation::distribute( $totals[ $line ], $amounts );
		}

		return $shares;
	}
}
