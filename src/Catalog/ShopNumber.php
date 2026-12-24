<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Fraction;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Overflow;

/**
 * Prices and weights as WooCommerce stores them, turned into the integers of the engine without a float.
 */
final class ShopNumber {
	/** Grams in one unit, as numerator and denominator. Pound and ounce are defined exactly like this. */
	private const GRAMS = array(
		'g'   => array( 1, 1 ),
		'kg'  => array( 1000, 1 ),
		'lbs' => array( 45359237, 100000 ),
		'oz'  => array( 45359237, 1600000 ),
	);

	/** Decimal places of a weight that count. */
	private const WEIGHT_SCALE = 6;

	/**
	 * A unit price in minor units. More decimals than the currency has are rounded half up, once and per unit,
	 * because every amount of a plan is a whole number of minor units.
	 *
	 * @return int|null Null when there is no price: empty, not a number, below zero or too large to be exact.
	 */
	public static function amount( mixed $price, int $decimals ): ?int {
		$text   = self::decimal( $price );
		$amount = null === $text ? null : Money::parse( $text, $decimals );

		return null === $amount || $amount < 0 ? null : $amount;
	}

	/**
	 * A weight in whole grams, rounded half up.
	 *
	 * @param string $unit Of the shop: g, kg, lbs or oz.
	 * @return int|null Null when there is no weight.
	 */
	public static function grams( mixed $weight, string $unit ): ?int {
		$text   = self::decimal( $weight );
		$scaled = null === $text ? null : Money::parse( $text, self::WEIGHT_SCALE );

		if ( null === $scaled || $scaled < 0 || ! isset( self::GRAMS[ $unit ] ) ) {
			return null;
		}

		try {
			$grams = Fraction::of( $scaled, 10 ** self::WEIGHT_SCALE )->times( ...self::GRAMS[ $unit ] )->round();
		} catch ( Overflow ) {
			return null;
		}

		return $grams > Money::MAX ? null : $grams;
	}

	/**
	 * The number as the engine writes decimals: "0.5" for ".5" and "7" for "007." WooCommerce stores what was
	 * typed, and an extension that filters a price can return a float; its noise ends at six places.
	 */
	private static function decimal( mixed $value ): ?string {
		$text = match ( true ) {
			is_float( $value )                      => is_finite( $value ) ? sprintf( '%.6F', $value ) : '',
			is_string( $value ) || is_int( $value ) => trim( (string) $value ),
			default                                 => '',
		};

		if ( 1 !== preg_match( '/^(-?)([0-9]*)(?:\.([0-9]*))?$/D', $text, $parts ) || '' === $parts[2] . ( $parts[3] ?? '' ) ) {
			return null;
		}

		$whole    = ltrim( $parts[2], '0' );
		$fraction = $parts[3] ?? '';

		return $parts[1] . ( '' === $whole ? '0' : $whole ) . ( '' === $fraction ? '' : ".$fraction" );
	}
}
