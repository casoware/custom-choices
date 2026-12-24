<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Allocation;
use Casoware\CustomChoices\Engine\Fraction;
use Casoware\CustomChoices\Engine\Money;
use Casoware\CustomChoices\Engine\Overflow;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * Money is exact, rounded half up and once, and never gets lost in a split.
 */
final class ExactAmountsTest extends TestCase {
	public function test_halves_go_up_and_everything_else_to_the_nearest(): void {
		$rounded = array_map( static fn( array $parts ): int => Fraction::of( ...$parts )->round(), array( array( 1, 2 ), array( 3, 2 ), array( 149, 100 ), array( 5, 3 ), array( -1, 2 ), array( -3, 2 ), array( -8, 5 ), array( 0, 7 ), array( PHP_INT_MAX, 2 ) ) );

		$this->assertSame( array( 1, 2, 1, 2, 0, -1, -2, 0, intdiv( PHP_INT_MAX, 2 ) + 1 ), $rounded );
	}

	public function test_a_share_multiplies_before_it_divides(): void {
		// One third of one cent, a million times, is still exact.
		$this->assertSame( 3333, Fraction::of( 1 )->share( 3333 )->times( 10000 )->round() );
		$this->assertSame( '1', Fraction::of( 1, 3 )->plus( Fraction::of( 2, 3 ) )->to_text() );
		$this->assertSame( Money::MAX, Fraction::of( Money::MAX )->share( 5000 )->times( 2 )->round() );
	}

	/**
	 * @param callable(): mixed $calculation
	 */
	#[DataProvider( 'too_large' )]
	public function test_a_result_that_is_not_exact_is_refused( callable $calculation ): void {
		$this->expectException( Overflow::class );
		$calculation();
	}

	/**
	 * @return array<string, array{callable(): mixed}>
	 */
	public static function too_large(): array {
		return array(
			'a sum'             => array( static fn(): int => Money::add( Money::MAX, 1 ) ),
			'a negative sum'    => array( static fn(): int => Money::add( -Money::MAX, -1 ) ),
			'a product'         => array( static fn(): int => Money::multiply( Money::MAX, 2 ) ),
			'a huge product'    => array( static fn(): int => Money::multiply( PHP_INT_MAX, -PHP_INT_MAX ) ),
			'an integer sum'    => array( static fn(): int => Fraction::sum( PHP_INT_MAX, 1 ) ),
			'the least integer' => array( static fn(): int => Fraction::product( PHP_INT_MIN, -1 ) ),
			'a fraction'        => array( static fn(): Fraction => Fraction::of( PHP_INT_MAX, 7 )->times( PHP_INT_MAX, 11 ) ),
			'a denominator'     => array( static fn(): Fraction => Fraction::of( 1, PHP_INT_MAX )->plus( Fraction::of( 1, PHP_INT_MAX - 1 ) ) ),
		);
	}

	public function test_the_largest_remainders_get_what_is_left_and_ties_go_to_the_smaller_key(): void {
		$third = Fraction::of( 100, 3 );

		$this->assertSame( array( 'c' => 33, 'a' => 34, 'b' => 33 ), Allocation::round( array( 'c' => $third, 'a' => $third, 'b' => $third ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 2 => 1, 10 => 0 ), Allocation::split( 1, array( 2 => 1, 10 => 1 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$this->assertSame( array( 0, 5, 0 ), Allocation::split( 5, array( 0, 7, 0 ) ) );
		$this->assertSame( array( 2, 1 ), Allocation::split( 3, array( 0, 0 ) ) );
		$this->assertSame( array( 1, 0 ), Allocation::round( array( Fraction::of( 1 ), Fraction::of( -2, 5 ) ) ) );
	}

	public function test_a_split_always_adds_up_and_ignores_the_order(): void {
		$random = new Randomizer( new Mt19937( 20261224 ) );

		for ( $run = 0; $run < 500; $run++ ) {
			$weights = array();

			for ( $part = $random->getInt( 1, 8 ); $part > 0; $part-- ) {
				$weights[ "p$part" ] = $random->getInt( 0, 5 ) * $random->getInt( 0, 9999 );
			}

			$total    = $random->getInt( -1000000, 1000000 );
			$shares   = Allocation::split( $total, $weights );
			$keys     = $random->shuffleArray( array_keys( $weights ) );
			$shuffled = Allocation::split( $total, array_combine( $keys, array_map( static fn( string $key ): int => $weights[ $key ], $keys ) ) );
			ksort( $shuffled );
			ksort( $shares );

			$this->assertSame( $total, array_sum( $shares ) );
			$this->assertSame( $shares, $shuffled );
		}
	}

	public function test_prices_are_read_and_written_with_the_decimals_of_the_currency(): void {
		$this->assertSame( array( 1800, 1801, 1800, 18, 18000, -1801, 0 ), array( Money::parse( '18.00', 2 ), Money::parse( '18.005', 2 ), Money::parse( '18.0049999999999999999999', 2 ), Money::parse( '18', 0 ), Money::parse( '18', 3 ), Money::parse( '-18.005', 2 ), Money::parse( '0', 2 ) ) );
		$this->assertSame( array( null, null, null, Money::MAX ), array( Money::parse( '', 2 ), Money::parse( '1,5', 2 ), Money::parse( '90071992547409.92', 2 ), Money::parse( '90071992547409.91', 2 ) ) );
		$this->assertSame( array( '16.20', '0.05', '-0.05', '1620', '1.620' ), array( Money::format( 1620, 2 ), Money::format( 5, 2 ), Money::format( -5, 2 ), Money::format( 1620, 0 ), Money::format( 1620, 3 ) ) );
	}
}
