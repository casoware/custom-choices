<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

/**
 * Amounts are integers in the smallest unit of the currency, such as cents. Every result is exact or an Overflow.
 */
final class Money {
	/** Larger amounts would not survive a browser. */
	public const MAX = Json::MAX_INTEGER;

	/**
	 * @throws Overflow When the sum is too large.
	 */
	public static function add( int ...$amounts ): int {
		return self::bounded( array_reduce( $amounts, Fraction::sum( ... ), 0 ) );
	}

	/**
	 * @throws Overflow When the product is too large.
	 */
	public static function multiply( int $amount, int $times ): int {
		return self::bounded( Fraction::product( $amount, $times ) );
	}

	/**
	 * Reads a price such as "18.00" and rounds half up, away from zero, to the decimals of the currency.
	 *
	 * @return int|null Null when it is not a decimal number or too large.
	 */
	public static function parse( string $text, int $decimals ): ?int {
		if ( ! Decimal::is_valid( $text ) ) {
			return null;
		}

		$parts    = explode( '.', ltrim( $text, '-' ) );
		$fraction = str_pad( $parts[1] ?? '', $decimals + 1, '0' );
		$digits   = ltrim( $parts[0] . substr( $fraction, 0, $decimals ), '0' );

		if ( strlen( $digits ) > strlen( (string) self::MAX ) ) {
			return null;
		}

		$amount = (int) $digits + ( $fraction[ $decimals ] >= '5' ? 1 : 0 );

		return $amount > self::MAX ? null : ( str_starts_with( $text, '-' ) ? -$amount : $amount );
	}

	/**
	 * The amount as a decimal text with all decimals of the currency: 1620 is "16.20".
	 */
	public static function format( int $amount, int $decimals ): string {
		$digits = str_pad( ltrim( (string) $amount, '-' ), $decimals + 1, '0', STR_PAD_LEFT );
		$whole  = substr( $digits, 0, strlen( $digits ) - $decimals );

		return ( $amount < 0 ? '-' : '' ) . $whole . ( $decimals > 0 ? '.' . substr( $digits, -$decimals ) : '' );
	}

	private static function bounded( int $amount ): int {
		return $amount > self::MAX || $amount < -self::MAX ? throw new Overflow() : $amount;
	}
}
