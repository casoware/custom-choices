<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Engine\Allocation;
use Casoware\CustomChoices\Engine\Fraction;
use Casoware\CustomChoices\Engine\Overflow;

/** What is left of a group: units and money of every line. */
final readonly class Balance {
	/**
	 * @param array<string, ScheduledLine> $lines By path.
	 * @param array<string, Share>         $left  By path, for every line.
	 */
	private function __construct(
		private array $lines,
		public array $left,
	) {}

	/** Before anything was refunded. */
	public static function of( Schedule $schedule ): self {
		return new self( $schedule->lines, array_map( static fn( ScheduledLine $line ): Share => new Share( $line->units, $line->paid ), $schedule->lines ) );
	}

	/**
	 * @param array<string, Share> $given By path.
	 */
	public function less( array $given ): self {
		$left = $this->left;

		foreach ( $given as $path => $share ) {
			$left[ $path ] = $left[ $path ]->minus( $share );
		}

		return new self( $this->lines, $left );
	}

	public function gross(): int {
		return self::sum( $this->left );
	}

	/** Whether neither a unit nor money is left. */
	public function is_empty(): bool {
		return array() === $this->all();
	}

	/** Whether more was given back of some line than there was. */
	public function has_debt(): bool {
		return array() !== array_filter( $this->left, static fn( Share $share ): bool => $share->units < 0 || $share->amounts->has_debt() );
	}

	/** Whether a refund of a line gave its units just what they had cost. */
	public function is_scheduled( string $path, Share $given ): bool {
		return $given->amounts->is_share_of( $given->units, $this->left[ $path ]->units, $this->left[ $path ]->amounts );
	}

	/**
	 * Everything that is left.
	 *
	 * @return array<string, Share> By path.
	 */
	public function all(): array {
		return array_filter( $this->left, static fn( Share $share ): bool => ! $share->is_zero() );
	}

	/**
	 * Units with their money. What was charged once follows by itself when nothing is left of the line it belongs to.
	 *
	 * @param array<string, int> $asked By path. Lines that are not named stay.
	 * @return array<string, Share> By path.
	 *
	 * @throws RefundRefused When a line has fewer units, or cannot be returned alone.
	 */
	public function units( array $asked ): array {
		$taken = array();

		foreach ( $asked as $path => $units ) {
			$line = $this->lines[ $path ] ?? null;

			if ( 0 !== $units && ( null === $line || $line->is_last() || $units < 0 || $units > $this->left[ $path ]->units ) ) {
				RefundRefused::because( Problem::Units, $path );
			}
		}

		foreach ( $this->left as $path => $left ) {
			$units = $this->lines[ $path ]->is_last() ? ( $this->is_returned( $path, $asked ) ? $left->units : 0 ) : $asked[ $path ] ?? 0;

			if ( $units > 0 ) {
				$taken[ $path ] = new Share( $units, $left->amounts->share( $units, $left->units ) );
			}
		}

		return $taken;
	}

	/**
	 * Money without units, from every line in proportion to what is left of it, taxes included. The units that stay
	 * share what remains.
	 *
	 * @param int $gross At most gross().
	 * @return array<string, Share> By path.
	 *
	 * @throws RefundRefused When the amounts are too large to be divided exactly.
	 */
	public function money( int $gross ): array {
		$weights = array();
		$places  = array();

		foreach ( $this->left as $path => $left ) {
			foreach ( array( 'net' => $left->amounts->net ) + $left->amounts->taxes as $part => $amount ) {
				$weights[] = $amount;
				$places[]  = array( $path, $part );
			}
		}

		try {
			$parts = Allocation::split( $gross, $weights );
		} catch ( Overflow ) {
			RefundRefused::because( Problem::Amount );
		}

		$taken = array();

		foreach ( $parts as $index => $amount ) {
			list( $path, $part ) = $places[ $index ];
			$taken[ $path ]      = ( $taken[ $path ] ?? new Amounts( 0 ) )->plus( 'net' === $part ? new Amounts( $amount ) : new Amounts( 0, array( $part => $amount ) ) );
		}

		return array_filter( array_map( static fn( Amounts $amounts ): Share => new Share( 0, $amounts ), $taken ), static fn( Share $share ): bool => ! $share->is_zero() );
	}

	/**
	 * @param array<string, Share> $shares
	 */
	public static function sum( array $shares ): int {
		return array_reduce( $shares, static fn( int $sum, Share $share ): int => Fraction::sum( $sum, $share->amounts->gross() ), 0 );
	}

	/**
	 * Whether the line that something belongs to has no unit left after this refund.
	 *
	 * @param array<string, int> $asked
	 */
	private function is_returned( string $path, array $asked ): bool {
		$parent = $this->lines[ $path ]->parent;
		$parent = isset( $this->lines[ $parent ] ) ? $parent : Schedule::HOST;

		if ( $parent === $path || ! isset( $this->lines[ $parent ] ) ) {
			return true;
		}

		return $this->lines[ $parent ]->is_last() ? $this->is_returned( $parent, $asked ) : $this->left[ $parent ]->units <= ( $asked[ $parent ] ?? 0 );
	}
}
