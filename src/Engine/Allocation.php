<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use InvalidArgumentException;

/**
 * Splits amounts without losing or inventing a minor unit: the largest remainders get what rounding leaves over,
 * and of equal remainders the one with the smaller key. The order of the input never matters.
 */
final class Allocation {
	/**
	 * Rounds the sum of the parts once and returns integers that add up to it.
	 *
	 * @template TKey of array-key
	 * @param array<TKey, Fraction> $parts
	 * @return array<TKey, int>
	 * @throws Overflow When the sum cannot be exact.
	 */
	public static function round( array $parts ): array {
		$sum = array_reduce( $parts, static fn( Fraction $sum, Fraction $part ): Fraction => $sum->plus( $part ), Fraction::of( 0 ) );

		return self::distribute( $sum->round(), $parts );
	}

	/**
	 * Splits a total in proportion to weights that are not negative. Without any weight the parts are equal.
	 *
	 * @template TKey of array-key
	 * @param array<TKey, int> $weights
	 * @return array<TKey, int>
	 * @throws InvalidArgumentException When there is nothing that could take the total.
	 * @throws Overflow                 When a part cannot be exact.
	 */
	public static function split( int $total, array $weights ): array {
		if ( array() === $weights && 0 !== $total ) {
			throw new InvalidArgumentException( 'An amount needs at least one part.' );
		}

		$sum = array_reduce( $weights, Fraction::sum( ... ), 0 );

		if ( 0 === $sum ) {
			$weights = array_map( static fn(): int => 1, $weights );
			$sum     = count( $weights );
		}

		return self::distribute( $total, array_map( static fn( int $weight ): Fraction => Fraction::of( $total )->times( $weight, $sum ), $weights ) );
	}

	/**
	 * Rounds the parts so that they add up to a total.
	 *
	 * @template TKey of array-key
	 * @param int                   $total The sum of the parts, rounded up or down.
	 * @param array<TKey, Fraction> $parts
	 * @return array<TKey, int>
	 */
	public static function distribute( int $total, array $parts ): array {
		$amounts = array_map( static fn( Fraction $part ): int => $part->floor(), $parts );
		$rests   = array_map( static fn( Fraction $part ): Fraction => $part->minus( Fraction::of( $part->floor() ) ), $parts );
		$left    = $total - array_reduce( $amounts, Fraction::sum( ... ), 0 );
		$keys    = array_keys( $parts );

		usort(
			$keys,
			static function ( int|string $a, int|string $b ) use ( $rests ): int {
				$order = $rests[ $b ]->compare( $rests[ $a ] );

				if ( 0 !== $order ) {
					return $order;
				}

				return is_int( $a ) && is_int( $b ) ? $a <=> $b : strcmp( (string) $a, (string) $b );
			}
		);

		foreach ( array_slice( $keys, 0, $left ) as $key ) {
			++$amounts[ $key ];
		}

		return $amounts;
	}
}
