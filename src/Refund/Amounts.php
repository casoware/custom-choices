<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Fraction;

/** Money of one line in minor units: the amount without tax and the tax of each rate. */
final readonly class Amounts {
	/** @var array<array-key, int> By rate, always in the same order. */
	public array $taxes;

	/**
	 * @param array<array-key, int> $taxes By ID of the rate.
	 */
	public function __construct(
		public int $net,
		array $taxes = array(),
	) {
		ksort( $taxes, SORT_NATURAL );

		$this->taxes = $taxes;
	}

	public function gross(): int {
		return array_reduce( $this->taxes, Fraction::sum( ... ), $this->net );
	}

	public function plus( self $other ): self {
		$taxes = $this->taxes;

		foreach ( $other->taxes as $rate => $tax ) {
			$taxes[ $rate ] = Fraction::sum( $taxes[ $rate ] ?? 0, $tax );
		}

		return new self( Fraction::sum( $this->net, $other->net ), $taxes );
	}

	public function minus( self $other ): self {
		return $this->plus( new self( -$other->net, array_map( static fn( int $tax ): int => -$tax, $other->taxes ) ) );
	}

	public function is_zero(): bool {
		return 0 === $this->net && array() === array_filter( $this->taxes );
	}

	/** Whether some part is below zero, so that no sum of it can be right. */
	public function has_debt(): bool {
		return min( array( $this->net, ...array_values( $this->taxes ) ) ) < 0;
	}

	/**
	 * What some of the units have in these amounts.
	 *
	 * A part that cannot be divided evenly gives one minor unit more to its first units. The rest has the same
	 * property, so units can be taken in any portions, and all of them together are exactly the whole.
	 *
	 * @param int $units   To take, at most $left.
	 * @param int $left    That the amounts are for, at least one.
	 */
	public function share( int $units, int $left ): self {
		$share = static fn( int $amount ): int => $units * intdiv( $amount, $left ) + min( $units, $amount % $left );

		return new self( $share( $this->net ), array_map( $share, $this->taxes ) );
	}

	/**
	 * Whether these amounts are what some units have: any of them, not only the first ones.
	 *
	 * @param int  $units That the amounts were returned for.
	 * @param int  $left  Units that $whole is for.
	 * @param self $whole Before anything was returned.
	 */
	public function is_share_of( int $units, int $left, self $whole ): bool {
		if ( 0 === $units ) {
			return $this->is_zero();
		}

		if ( $units > $left ) {
			return false;
		}

		$fits = static function ( int $given, int $amount ) use ( $units, $left ): bool {
			$more = $amount % $left;
			$over = $given - $units * intdiv( $amount, $left );

			return $over >= max( 0, $units + $more - $left ) && $over <= min( $units, $more );
		};

		foreach ( $this->taxes + $whole->taxes as $rate => $tax ) {
			if ( ! $fits( $this->taxes[ $rate ] ?? 0, $whole->taxes[ $rate ] ?? 0 ) ) {
				return false;
			}
		}

		return $fits( $this->net, $whole->net );
	}

	/**
	 * @return array{net: int, taxes: object}
	 */
	public function to_array(): array {
		return array(
			'net'   => $this->net,
			'taxes' => (object) $this->taxes,
		);
	}

	/**
	 * @return self|null Null when the data are not amounts.
	 */
	public static function from( mixed $data ): ?self {
		$net   = is_array( $data ) ? $data['net'] ?? null : null;
		$taxes = is_array( $data ) ? $data['taxes'] ?? null : null;

		return is_int( $net ) && is_array( $taxes ) && array_filter( $taxes, is_int( ... ) ) === $taxes ? new self( $net, $taxes ) : null;
	}
}
