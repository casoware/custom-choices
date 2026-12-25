<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use WC_Order;
use WC_Order_Item_Product;

/** One group of an order: what was paid for it, what is left, and how that can be refunded. */
final readonly class Account {
	/**
	 * @param Schedule|null                        $schedule Null when it is not known what was paid.
	 * @param Balance|null                         $balance  Null then, too.
	 * @param array<string, WC_Order_Item_Product> $items    By path, as they are in the order now. Not empty.
	 * @param int                                  $limit    Minor units that WooCommerce can still refund for the whole order.
	 * @param list<Doubt>                          $doubts
	 * @param list<int>                            $unfinished IDs of refunds of the group whose process died.
	 * @param array<string, string>                $labels   What the shopper calls each part, by path.
	 * @param list<Attempt>                        $attempts That nobody has settled.
	 * @param array<string, Sold>                  $sold     What each line was when the customer bought it, by path.
	 */
	public function __construct(
		public string $group,
		public ?Schedule $schedule,
		public ?Balance $balance,
		public array $items,
		public int $limit,
		public array $doubts,
		public array $unfinished,
		public array $labels = array(),
		public array $attempts = array(),
		public array $sold = array(),
	) {}

	public function order(): WC_Order {
		return $this->items[ array_key_first( $this->items ) ]->get_order();
	}

	/**
	 * What staff call the lines. A kit can have the same product in two places, which their labels tell apart.
	 *
	 * @return array<string, string> By path.
	 */
	public function names(): array {
		$names = array_map( static fn( WC_Order_Item_Product $item ): string => $item->get_name(), $this->items );
		$often = array_filter( array_count_values( $names ), static fn( int $count ): bool => $count > 1 );

		foreach ( array_intersect( $names, array_map( strval( ... ), array_keys( $often ) ) ) as $path => $name ) {
			$label          = $this->labels[ $path ] ?? '';
			$names[ $path ] = '' === $label ? $name : "$name ($label)";
		}

		return $names;
	}

	/**
	 * @return list<Way> Empty when only the refund of WooCommerce is left.
	 */
	public function ways(): array {
		if ( null === $this->balance || $this->balance->is_empty() ) {
			return array();
		}

		$ways = 0 === $this->most() ? array( Way::Units, Way::Whole ) : array( Way::Units, Way::Whole, Way::Amount );

		foreach ( $this->doubts as $doubt ) {
			$ways = array_filter( $ways, static fn( Way $way ): bool => in_array( $way, $doubt->ways(), true ) );
		}

		return array_values( $ways );
	}

	/** Whether the refund of an attempt is still there, or can be recorded with exactly its units and amounts. */
	public function can_record( Attempt $attempt ): bool {
		return null !== $attempt->refund_id || $this->has_room( $attempt->shares );
	}

	/**
	 * Whether some units and money can be refunded so that every attempt can be recorded afterwards. Those of an attempt
	 * whose refund is still there are no longer part of the balance.
	 *
	 * @param array<string, Share> $shares By path.
	 */
	public function is_free( array $shares ): bool {
		$pending = array_filter( $this->attempts, fn( Attempt $attempt ): bool => null === $attempt->refund_id && $this->can_record( $attempt ) );

		foreach ( $pending as $attempt ) {
			foreach ( $attempt->shares as $path => $share ) {
				$shares[ $path ] = isset( $shares[ $path ] ) ? $shares[ $path ]->plus( $share ) : $share;
			}
		}

		return array() === $pending || $this->has_room( $shares );
	}

	/** The largest amount that can be refunded without units, in minor units. */
	public function most(): int {
		return null === $this->balance ? 0 : max( 0, min( $this->limit, $this->balance->gross() ) );
	}

	/**
	 * @param array<string, Share> $shares By path.
	 */
	private function has_room( array $shares ): bool {
		$is_unclear = array() !== array_filter( $this->doubts, static fn( Doubt $doubt ): bool => array() === $doubt->ways() );

		return null !== $this->balance && ! $is_unclear && array() === array_diff_key( $shares, $this->balance->left )
			&& ! $this->balance->less( $shares )->has_debt() && Balance::sum( $shares ) <= $this->limit;
	}
}
