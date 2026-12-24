<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

/**
 * What a customer gets back, worked out with decimal arithmetic (BCMath) and without the plugin or WooCommerce.
 *
 * The money of a line lies on its units like cards: each unit has the same, and what is left over lies on the first
 * ones. Returning units takes them away with what lies on them. An amount without units is taken from all piles in
 * proportion, and the rest is dealt out again.
 *
 * @phpstan-type Given array{units: int, net: int, taxes: array<int, int>}
 */
final class RefundLedger {
	private const SCALE = 24;

	/** @var array<string, array<string, list<int>>> Minor units on each unit, by line and by `net` or `tax <rate>`. */
	private array $piles = array();

	/** @var array<string, string> Lines that are charged once, with the line that they wait for. */
	private array $waiting;

	/**
	 * @param array<string, Given>  $paid    By line, in their order.
	 * @param array<string, string> $waiting
	 */
	public function __construct( array $paid, array $waiting ) {
		$this->waiting = $waiting;

		foreach ( $paid as $path => $line ) {
			foreach ( self::parts( $line ) as $part => $amount ) {
				$this->piles[ $path ][ $part ] = self::deal( $amount, $line['units'] );
			}
		}
	}

	/** Units that are left of a line. */
	public function units( string $path ): int {
		return count( $this->piles[ $path ]['net'] );
	}

	/** Minor units that are left of everything. */
	public function gross(): int {
		return array_sum( array_map( static fn( array $parts ): int => array_sum( array_map( array_sum( ... ), $parts ) ), $this->piles ) );
	}

	/**
	 * @param array<string, int> $asked Units by line, without the waiting ones.
	 * @return array<string, Given> By line.
	 */
	public function return_units( array $asked ): array {
		$given = array();

		foreach ( $asked as $path => $units ) {
			if ( $units > 0 ) {
				$given[ $path ] = $this->take( $path, $units );
			}
		}

		foreach ( $this->waiting as $path => $for ) {
			if ( 0 === $this->units( $for ) && $this->units( $path ) > 0 ) {
				$given[ $path ] = $this->take( $path, $this->units( $path ) );
			}
		}

		return $given;
	}

	/**
	 * @return array<string, Given> By line.
	 */
	public function return_everything(): array {
		$given = array();

		foreach ( array_keys( $this->piles ) as $path ) {
			$given[ $path ] = $this->take( $path, $this->units( $path ) );
		}

		return array_filter( $given, static fn( array $line ): bool => $line['units'] > 0 );
	}

	/**
	 * The largest remainders get what rounding down leaves over; of equal ones, the first in the order of the lines,
	 * with the amount before the taxes and those by their number.
	 *
	 * @return array<string, Given> By line.
	 */
	public function return_money( int $amount ): array {
		$all    = (string) $this->gross();
		$shares = array();
		$rests  = array();

		foreach ( $this->piles as $path => $parts ) {
			foreach ( $parts as $part => $pile ) {
				$exact                   = bcdiv( bcmul( (string) $amount, (string) array_sum( $pile ), 0 ), $all, self::SCALE );
				$shares[ "$path $part" ] = (int) bcadd( $exact, '0', 0 );
				$rests[ "$path $part" ]  = bcsub( $exact, (string) $shares[ "$path $part" ], self::SCALE );
			}
		}

		uasort( $rests, static fn( string $a, string $b ): int => bccomp( $b, $a, self::SCALE ) );

		foreach ( array_slice( array_keys( $rests ), 0, $amount - array_sum( $shares ) ) as $place ) {
			++$shares[ $place ];
		}

		$given = array();

		foreach ( $this->piles as $path => $parts ) {
			$own = array();

			foreach ( $parts as $part => $pile ) {
				$own[ $part ]                  = $shares[ "$path $part" ];
				$this->piles[ $path ][ $part ] = self::deal( array_sum( $pile ) - $own[ $part ], count( $pile ) );
			}

			if ( array_sum( $own ) > 0 ) {
				$given[ $path ] = self::given( 0, $own );
			}
		}

		return $given;
	}

	/**
	 * @return Given
	 */
	private function take( string $path, int $units ): array {
		$own = array();

		foreach ( $this->piles[ $path ] as $part => $pile ) {
			$own[ $part ]                  = array_sum( array_slice( $pile, 0, $units ) );
			$this->piles[ $path ][ $part ] = array_slice( $pile, $units );
		}

		return self::given( $units, $own );
	}

	/**
	 * @return list<int>
	 */
	private static function deal( int $amount, int $units ): array {
		if ( 0 === $units ) {
			return array();
		}

		$each = (int) bcdiv( (string) $amount, (string) $units, 0 );
		$over = (int) bcmod( (string) $amount, (string) $units, 0 );

		return array( ...array_fill( 0, $over, $each + 1 ), ...array_fill( 0, $units - $over, $each ) );
	}

	/**
	 * @param Given $line
	 * @return array<string, int>
	 */
	private static function parts( array $line ): array {
		$parts = array( 'net' => $line['net'] );
		ksort( $line['taxes'] );

		foreach ( $line['taxes'] as $rate => $tax ) {
			$parts[ "tax $rate" ] = $tax;
		}

		return $parts;
	}

	/**
	 * @param array<string, int> $parts
	 * @return Given
	 */
	private static function given( int $units, array $parts ): array {
		$taxes = array();

		foreach ( $parts as $part => $amount ) {
			if ( 'net' !== $part ) {
				$taxes[ (int) substr( $part, strlen( 'tax ' ) ) ] = $amount;
			}
		}

		return array(
			'units' => $units,
			'net'   => $parts['net'],
			'taxes' => $taxes,
		);
	}
}
