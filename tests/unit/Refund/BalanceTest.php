<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Refund;

use Casoware\CustomChoices\Refund\Amounts;
use Casoware\CustomChoices\Refund\Balance;
use Casoware\CustomChoices\Refund\RefundRefused;
use Casoware\CustomChoices\Refund\Schedule;
use Casoware\CustomChoices\Refund\ScheduledLine;
use Casoware\CustomChoices\Refund\Share;
use Casoware\CustomChoices\Tests\Support\RefundLedger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/** How the money of a group is divided. The expected amounts come from Tests\Support\RefundLedger. */
final class BalanceTest extends TestCase {
	private const SEED = 20261224;

	private const GROUPS = 400;

	/** Any sequence of refunds gives what the ledger gives, and ends at exactly what was paid, for each tax rate. */
	public function test_any_sequence_ends_at_what_was_paid(): void {
		$random = new Randomizer( new Mt19937( self::SEED ) );

		for ( $number = 1; $number <= self::GROUPS; $number++ ) {
			$schedule = self::random_schedule( $random );
			$name     = 'seed ' . self::SEED . ", group $number: " . json_encode( $schedule->to_array() );
			$paid     = array_map( static fn( ScheduledLine $line ): Amounts => $line->paid, $schedule->lines );
			$ledger   = self::ledger( $schedule );
			$balance  = Balance::of( $schedule );
			$returned = array_map( static fn(): Share => new Share( 0, new Amounts( 0 ) ), $schedule->lines );

			// The stored form says the same.
			$this->assertEquals( $schedule, Schedule::from( 'group', json_decode( (string) json_encode( $schedule->to_array() ), true ) ), $name );

			$step = 0;

			while ( ! $balance->is_empty() ) {
				++$step;
				$gross = $balance->gross();
				$this->assertSame( $ledger->gross(), $gross, $name );
				$kind = $step > 12 ? 2 : $random->getInt( 0, 5 );

				if ( $kind < 2 && $gross > 0 ) {
					$amount   = $random->getInt( 1, $random->getInt( 1, $gross ) );
					$given    = $balance->money( $amount );
					$expected = $ledger->return_money( $amount );
					$this->assertSame( $amount, Balance::sum( $given ), $name );
				} elseif ( 2 === $kind ) {
					$given    = $balance->all();
					$expected = $ledger->return_everything();
				} else {
					$asked = array();

					foreach ( $schedule->lines as $path => $line ) {
						if ( ! $line->is_last() ) {
							$asked[ $path ] = $random->getInt( 0, $balance->left[ $path ]->units );
						}
					}

					$given    = $balance->units( $asked );
					$expected = $ledger->return_units( $asked );
				}

				$this->assertEquals( self::plain( $expected ), self::plain( array_map( static fn( Share $share ): array => array( 'taxes' => $share->amounts->taxes ) + $share->to_array(), $given ) ), "$name, step $step" );

				foreach ( $given as $path => $share ) {
					// A refund of units is recognized as one, whoever makes it.
					$this->assertSame( $share->units > 0, $balance->is_scheduled( $path, $share ), "$name, step $step" );
					$returned[ $path ] = new Share( $returned[ $path ]->units + $share->units, $returned[ $path ]->amounts->plus( $share->amounts ) );
				}

				$balance = $balance->less( $given );
				$this->assertFalse( $balance->has_debt(), $name );
				$this->assertSame( $gross - Balance::sum( $given ), $balance->gross(), $name );
			}

			foreach ( $paid as $path => $amounts ) {
				$this->assertTrue( $amounts->minus( $returned[ $path ]->amounts )->is_zero(), "$name: $path" );
				$this->assertSame( $schedule->lines[ $path ]->units, $returned[ $path ]->units, "$name: $path" );
			}
		}
	}

	/** Three units for 10.00 are 3.34, 3.33 and 3.33. Elsewhere somebody can return any of them. */
	#[DataProvider( 'shares' )]
	public function test_a_refund_from_elsewhere_fits_when_some_units_cost_that( int $units, int $net, bool $fits ): void {
		$balance = Balance::of( self::schedule( array( new ScheduledLine( 'host', '', 3, true, false, new Amounts( 1000, array( 1 => 100 ) ) ) ) ) );

		$this->assertSame( $fits, $balance->is_scheduled( 'host', new Share( $units, new Amounts( $net, array( 1 => 0 === $net ? 0 : 33 * $units + ( 3 === $units ? 1 : 0 ) ) ) ) ) );
	}

	/**
	 * @return array<string, array{int, int, bool}>
	 */
	public static function shares(): array {
		return array(
			'the first unit'       => array( 1, 334, true ),
			'another unit'         => array( 1, 333, true ),
			'less than a unit'     => array( 1, 332, false ),
			'more than a unit'     => array( 1, 335, false ),
			'the last two'         => array( 2, 666, true ),
			'two with the first'   => array( 2, 667, true ),
			'two of the first'     => array( 2, 668, false ),
			'all'                  => array( 3, 1000, true ),
			'all, a cent short'    => array( 3, 999, false ),
			'more than there are'  => array( 4, 1000, false ),
			'a unit without money' => array( 1, 0, false ),
			'money without a unit' => array( 0, 333, false ),
			'nothing'              => array( 0, 0, true ),
		);
	}

	/** What was charged once waits for the line that it belongs to, which can be an accessory. */
	public function test_a_charge_waits_for_the_line_that_it_belongs_to(): void {
		$cost    = new Amounts( 100 );
		$balance = Balance::of(
			self::schedule(
				array(
					new ScheduledLine( 'host', '', 2, true, false, $cost ),
					new ScheduledLine( 'setup', 'host', 1, false, false, $cost ),
					new ScheduledLine( 'offer', 'host', 2, false, true, $cost ),
					new ScheduledLine( 'offer/engraving', 'offer', 1, false, false, $cost ),
					new ScheduledLine( 'setup/file', 'setup', 1, false, false, $cost ),
				)
			)
		);
		$paths   = static fn( array $asked ): array => array_keys( $balance->units( $asked ) );

		$this->assertSame( array( 'host' ), $paths( array( 'host' => 1 ) ) );
		$this->assertSame( array( 'host', 'setup', 'setup/file' ), $paths( array( 'host' => 2 ) ) );
		$this->assertSame( array( 'offer' ), $paths( array( 'offer' => 1 ) ) );
		$this->assertSame( array( 'offer', 'offer/engraving' ), $paths( array( 'offer' => 2 ) ) );
	}

	/** @param array<string, int> $asked */
	#[DataProvider( 'impossible' )]
	public function test_more_than_is_left_is_refused( array $asked ): void {
		$balance = Balance::of( self::schedule( array( new ScheduledLine( 'host', '', 2, true, false, new Amounts( 100 ) ), new ScheduledLine( 'setup', 'host', 1, false, false, new Amounts( 100 ) ) ) ) );
		$this->expectException( RefundRefused::class );
		$balance->units( $asked );
	}

	/**
	 * @return array<string, array{array<string, int>}>
	 */
	public static function impossible(): array {
		return array(
			'too many'         => array( array( 'host' => 3 ) ),
			'below zero'       => array( array( 'host' => -1 ) ),
			'an unknown line'  => array( array( 'sleeve' => 1 ) ),
			'a waiting charge' => array( array( 'setup' => 1 ) ),
		);
	}

	private static function random_schedule( Randomizer $random ): Schedule {
		$quantity = $random->getInt( 1, 9 );
		$amounts  = static function () use ( $random ): Amounts {
			$net   = $random->getInt( 0, 4 ) > 0 ? $random->getInt( 0, 10 ** $random->getInt( 1, 7 ) ) : 0;
			$taxes = array();

			foreach ( array( 2, 11 ) as $rate ) {
				if ( 1 === $random->getInt( 0, 1 ) ) {
					$taxes[ $rate ] = $random->getInt( 0, intdiv( $net, 5 ) );
				}
			}

			return new Amounts( $net, $taxes );
		};
		$lines    = array( new ScheduledLine( 'host', '', $quantity, true, false, $amounts() ) );

		$parts = $random->getInt( 0, 5 );

		for ( $index = 0; $index < $parts; $index++ ) {
			$per_host = 1 === $random->getInt( 0, 1 );
			$lines[]  = new ScheduledLine( "part$index", 'host', $per_host ? $quantity * $random->getInt( 1, 3 ) : $random->getInt( 1, 3 ), $per_host, 0 === $random->getInt( 0, 2 ), $amounts() );
		}

		return self::schedule( $lines );
	}

	/**
	 * @param list<ScheduledLine> $lines
	 */
	private static function schedule( array $lines ): Schedule {
		return new Schedule( 'group', 'USD', 2, array_column( $lines, null, 'path' ) );
	}

	private static function ledger( Schedule $schedule ): RefundLedger {
		return new RefundLedger(
			array_map(
				static fn( ScheduledLine $line ): array => array(
					'units' => $line->units,
					'net'   => $line->paid->net,
					'taxes' => $line->paid->taxes,
				),
				$schedule->lines
			),
			array_map( static fn( ScheduledLine $line ): string => $line->parent, array_filter( $schedule->lines, static fn( ScheduledLine $line ): bool => $line->is_last() ) )
		);
	}

	/**
	 * Without taxes of zero, which are no difference.
	 *
	 * @param array<string, array<string, mixed>> $given
	 * @return array<string, array<string, mixed>>
	 */
	private static function plain( array $given ): array {
		ksort( $given );

		return array_map( static fn( array $line ): array => array( 'taxes' => array_filter( $line['taxes'] ) ) + $line, $given );
	}
}
