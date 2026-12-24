<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\MoneyShares;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class MoneySharesTest extends TestCase {
	/**
	 * @param array<array-key, array<string, string>> $lines
	 * @param array<array-key, array<string, int>>|null $expected
	 */
	#[DataProvider( 'amounts' )]
	public function test_the_parts_add_up( array $lines, int $decimals, ?array $expected ): void {
		$this->assertSame( $expected, MoneyShares::of( $lines, $decimals ) );
	}

	/**
	 * @return array<string, array{array<array-key, array<string, string>>, int, ?array<array-key, array<string, int>>}>
	 */
	public static function amounts(): array {
		return array(
			'nothing to round'                 => array(
				array(
					array(
						'net' => '10.00',
						'tax' => '1.00',
					),
				),
				2,
				array(
					array(
						'net' => 1000,
						'tax' => 100,
					),
				),
			),
			'three thirds are one, for the first of equal lines' => array(
				array( array( 'net' => '0.3334' ), array( 'net' => '0.3334' ), array( 'net' => '0.3334' ) ),
				2,
				array( array( 'net' => 34 ), array( 'net' => 33 ), array( 'net' => 33 ) ),
			),
			'the largest remainder gets the unit, in a line too' => array(
				array(
					array(
						'net' => '1.4',
						'tax' => '0.6',
					),
					array( 'net' => '1.5' ),
				),
				0,
				array(
					array(
						'net' => 1,
						'tax' => 1,
					),
					array( 'net' => 2 ),
				),
			),
			'three decimals'                   => array( array( array( 'net' => '1.2345' ) ), 3, array( array( 'net' => 1235 ) ) ),
			'a line without an amount'         => array( array( array(), array( 'net' => '1.00' ) ), 2, array( array(), array( 'net' => 100 ) ) ),
			'no lines'                         => array( array(), 2, array() ),
			'not a number'                     => array( array( array( 'net' => 'one' ) ), 2, null ),
			'more than can be calculated with' => array( array( array( 'net' => '92233720368547758.00' ) ), 2, null ),
		);
	}

	/** Whatever the amounts are: no unit is lost, and no line is a whole unit away from its amount. */
	public function test_generated_amounts(): void {
		$random = new Randomizer( new Mt19937( 32 ) );

		for ( $set = 1; $set <= 500; $set++ ) {
			$fine  = array();
			$lines = array();

			for ( $line = $random->getInt( 1, 8 ); $line > 0; $line-- ) {
				$own     = array_map( static fn(): int => $random->getInt( 0, 99999999 ), array_fill( 0, $random->getInt( 1, 4 ), 0 ) );
				$fine[]  = $own;
				$lines[] = array_map( static fn( int $amount ): string => sprintf( '%d.%06d', intdiv( $amount, 1000000 ), $amount % 1000000 ), $own );
			}

			$shares = MoneyShares::of( $lines, 2 );
			$this->assertNotNull( $shares );
			$this->assertSame( intdiv( array_sum( array_map( array_sum( ... ), $fine ) ) + 5000, 10000 ), array_sum( array_map( array_sum( ... ), $shares ) ), "Set $set" );

			foreach ( $fine as $line => $amounts ) {
				foreach ( $amounts as $part => $amount ) {
					$this->assertLessThan( 20000, abs( $shares[ $line ][ $part ] * 10000 - $amount ), "Set $set, line $line, part $part" );
				}

				$this->assertLessThan( 10000, abs( array_sum( $shares[ $line ] ) * 10000 - array_sum( $amounts ) ), "Set $set, line $line" );
			}
		}
	}
}
