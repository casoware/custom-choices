<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Engine;

/**
 * Decimal numbers as text, compared and counted with integers.
 */
final class Decimal {
	private const PATTERN = '/^(-?)(0|[1-9][0-9]*)(?:\\.([0-9]+))?$/D';

	/** Every number of this many digits fits an integer. */
	private const MAX_DIGITS = 18;

	/** Decimal places that a constraint may ask for. */
	public const MAX_SCALE = 6;

	public static function is_valid( string $text ): bool {
		return 1 === preg_match( self::PATTERN, $text );
	}

	/**
	 * Valid, and without zeros or a sign that say nothing: 2.5 rather than 2.50, 0 rather than -0.
	 */
	public static function is_canonical( string $text ): bool {
		return self::is_valid( $text ) && '-0' !== $text && ( ! str_contains( $text, '.' ) || ! str_ends_with( $text, '0' ) );
	}

	/**
	 * The one canonical text of a number, null when it is not a decimal.
	 */
	public static function canonical( string $text ): ?string {
		if ( ! self::is_valid( $text ) ) {
			return null;
		}

		$text = str_contains( $text, '.' ) ? rtrim( rtrim( $text, '0' ), '.' ) : $text;

		return '-0' === $text ? '0' : $text;
	}

	/**
	 * The number times 10 to the power of the scale. Null when it is not a decimal, has more decimal places
	 * than the scale, or is too large.
	 */
	public static function scaled( string $text, int $scale ): ?int {
		if ( 1 !== preg_match( self::PATTERN, $text, $parts ) ) {
			return null;
		}

		$fraction = rtrim( $parts[3] ?? '', '0' );
		$digits   = ltrim( $parts[2] . str_pad( $fraction, $scale, '0' ), '0' );

		if ( strlen( $fraction ) > $scale || strlen( $digits ) > self::MAX_DIGITS ) {
			return null;
		}

		return ( '-' === $parts[1] ? -1 : 1 ) * (int) $digits;
	}

	/**
	 * Below zero, zero or above zero; null when one of the two cannot be read.
	 */
	public static function compare( string $a, string $b ): ?int {
		$left  = self::scaled( $a, self::MAX_SCALE );
		$right = self::scaled( $b, self::MAX_SCALE );

		return null === $left || null === $right ? null : $left <=> $right;
	}
}
