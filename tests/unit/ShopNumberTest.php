<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Catalog\ShopNumber;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every price of the plugin goes through this conversion once. */
final class ShopNumberTest extends TestCase {
	#[DataProvider( 'amounts' )]
	public function test_a_price_becomes_minor_units( mixed $price, int $decimals, ?int $expected ): void {
		$this->assertSame( $expected, ShopNumber::amount( $price, $decimals ) );
	}

	/**
	 * @return array<string, array{mixed, int, int|null}>
	 */
	public static function amounts(): array {
		return array(
			'as stored'                      => array( '18.00', 2, 1800 ),
			'without decimals'               => array( '18', 2, 1800 ),
			'typed without a zero'           => array( '.5', 2, 50 ),
			'typed with too much'            => array( ' 007. ', 2, 700 ),
			'zero is a price'                => array( '0', 2, 0 ),
			'no price'                       => array( '', 2, null ),
			'null is no price'               => array( null, 2, null ),
			'below zero'                     => array( '-1.00', 2, null ),
			'not a number'                   => array( '12 USD', 2, null ),
			'a comma is not read'            => array( '12,50', 2, null ),
			'only a point'                   => array( '.', 2, null ),
			'a third decimal, half goes up'  => array( '8.405', 2, 841 ),
			'just below a half'              => array( '8.4049999', 2, 840 ),
			'a float would give 1.00'        => array( '1.005', 2, 101 ),
			'currency without decimals'      => array( '1250', 0, 1250 ),
			'and a price that has some'      => array( '12.50', 0, 13 ),
			'currency with three decimals'   => array( '4.205', 3, 4205 ),
			'more digits than a float holds' => array( '45035996273704.97', 2, 4503599627370497 ),
			'larger than a browser counts'   => array( '99999999999999999', 2, null ),
			'float of another extension'     => array( 19.99 * 0.9, 2, 1799 ),
			'its noise does not count'       => array( 1.1 + 2.2, 2, 330 ),
			'float without a value'          => array( NAN, 2, null ),
			'whole number'                   => array( 12, 2, 1200 ),
			'something else'                 => array( array( '12' ), 2, null ),
		);
	}

	#[DataProvider( 'weights' )]
	public function test_a_weight_becomes_grams( mixed $weight, string $unit, ?int $expected ): void {
		$this->assertSame( $expected, ShopNumber::grams( $weight, $unit ) );
	}

	/**
	 * @return array<string, array{mixed, string, int|null}>
	 */
	public static function weights(): array {
		return array(
			'grams'              => array( '75', 'g', 75 ),
			'half a gram'        => array( '0.5', 'g', 1 ),
			'kilograms'          => array( '1.2345', 'kg', 1235 ),
			'one pound'          => array( '1', 'lbs', 454 ),
			'a thousand pounds'  => array( '1000', 'lbs', 453592 ),
			'one ounce'          => array( '1', 'oz', 28 ),
			'sixteen ounces'     => array( '16', 'oz', 454 ),
			'no weight'          => array( '', 'kg', null ),
			'weightless'         => array( '0', 'kg', 0 ),
			'below zero'         => array( '-1', 'kg', null ),
			'too heavy to count' => array( '9007199254740', 'oz', null ),
			'unknown unit'       => array( '1', 'st', null ),
		);
	}
}
