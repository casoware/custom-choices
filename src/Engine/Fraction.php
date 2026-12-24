<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

use InvalidArgumentException;

/**
 * An exact amount before it is rounded. It is always reduced, so equal amounts have equal parts.
 *
 * @internal Amounts leave the engine as integers.
 */
final readonly class Fraction {
	private const BASIS_POINTS = 10000;

	private function __construct(
		public int $numerator,
		public int $denominator,
	) {}

	/**
	 * @throws InvalidArgumentException When the denominator is not positive.
	 */
	public static function of( int $numerator, int $denominator = 1 ): self {
		if ( $denominator < 1 ) {
			throw new InvalidArgumentException( 'A denominator is positive.' );
		}

		$divisor = self::common_divisor( $numerator, $denominator );

		return new self( intdiv( $numerator, $divisor ), intdiv( $denominator, $divisor ) );
	}

	/**
	 * @throws Overflow When the sum cannot be exact.
	 */
	public function plus( self $other ): self {
		$divisor = self::common_divisor( $this->denominator, $other->denominator );
		$left    = self::product( $this->numerator, intdiv( $other->denominator, $divisor ) );
		$right   = self::product( $other->numerator, intdiv( $this->denominator, $divisor ) );

		return self::of( self::sum( $left, $right ), self::product( $this->denominator, intdiv( $other->denominator, $divisor ) ) );
	}

	public function minus( self $other ): self {
		return $this->plus( new self( -$other->numerator, $other->denominator ) );
	}

	/**
	 * Multiplies before anything is divided. What the parts have in common is taken out first.
	 *
	 * @throws Overflow When the product cannot be exact.
	 */
	public function times( int $numerator, int $denominator = 1 ): self {
		$factor = self::of( $numerator, $denominator );
		$left   = self::common_divisor( $this->numerator, $factor->denominator );
		$right  = self::common_divisor( $factor->numerator, $this->denominator );

		return new self(
			self::product( intdiv( $this->numerator, $left ), intdiv( $factor->numerator, $right ) ),
			self::product( intdiv( $this->denominator, $right ), intdiv( $factor->denominator, $left ) )
		);
	}

	/**
	 * A part of the amount; 10000 basis points are all of it.
	 */
	public function share( int $basis_points ): self {
		return $this->times( $basis_points, self::BASIS_POINTS );
	}

	/**
	 * Below zero, zero or above zero.
	 */
	public function compare( self $other ): int {
		return $this->minus( $other )->numerator <=> 0;
	}

	public function at_least( self $other ): self {
		return $this->compare( $other ) < 0 ? $other : $this;
	}

	public function at_most( self $other ): self {
		return $this->compare( $other ) > 0 ? $other : $this;
	}

	public function floor(): int {
		return intdiv( $this->numerator, $this->denominator ) - ( $this->numerator % $this->denominator < 0 ? 1 : 0 );
	}

	/**
	 * To the nearest integer, a half goes up.
	 */
	public function round(): int {
		$floor = $this->floor();
		$rest  = $this->numerator - $floor * $this->denominator;

		return $floor + ( $rest >= $this->denominator - $rest ? 1 : 0 );
	}

	/**
	 * For the staff trace: "1620" or "3249/2".
	 */
	public function to_text(): string {
		return $this->numerator . ( 1 === $this->denominator ? '' : "/{$this->denominator}" );
	}

	/**
	 * @throws Overflow When the product is not an integer that PHP can hold.
	 */
	public static function product( int $a, int $b ): int {
		if ( 0 !== $a && 0 !== $b && self::size( $a ) > intdiv( PHP_INT_MAX, self::size( $b ) ) ) {
			throw new Overflow();
		}

		return $a * $b;
	}

	/**
	 * @throws Overflow When the sum is not an integer that PHP can hold.
	 */
	public static function sum( int $a, int $b ): int {
		if ( $b > 0 ? $a > PHP_INT_MAX - $b : $a < -PHP_INT_MAX - $b ) {
			throw new Overflow();
		}

		return $a + $b;
	}

	private static function common_divisor( int $a, int $b ): int {
		$a = self::size( $a );
		$b = self::size( $b );

		while ( 0 !== $b ) {
			[ $a, $b ] = array( $b, $a % $b );
		}

		return max( 1, $a );
	}

	/**
	 * The smallest integer has no positive counterpart.
	 */
	private static function size( int $number ): int {
		if ( PHP_INT_MIN === $number ) {
			throw new Overflow();
		}

		return $number < 0 ? -$number : $number;
	}
}
