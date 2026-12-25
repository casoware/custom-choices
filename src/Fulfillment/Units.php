<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

/** Numbers of units. They are whole, unless an extension sells an ordinary product by length or weight. */
final class Units {
	private const DECIMALS = 6;

	public static function of( mixed $quantity ): int|float {
		$units = round( is_numeric( $quantity ) ? (float) $quantity : 0.0, self::DECIMALS );

		return floor( $units ) === $units ? (int) $units : $units;
	}

	/** For people. */
	public static function text( int|float $units ): string {
		return is_int( $units ) ? (string) $units : wc_format_localized_decimal( (string) $units );
	}
}
