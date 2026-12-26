<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use WC_Order;
use WC_Order_Item_Product;

/**
 * One group of an order: what was paid for it, what is left, and how that can be refunded. A group without items is there
 * as long as somebody has to say what became of a refund.
 */
final readonly class Account {
	/**
	 * @param Schedule|null                        $schedule Null when it is not known what was paid.
	 * @param Balance|null                         $balance  Null then, too.
	 * @param array<string, WC_Order_Item_Product> $items    By path, as they are in the order now.
	 * @param int                                  $limit    Minor units that WooCommerce can still refund for the whole order.
	 * @param list<Doubt>                          $doubts
	 * @param list<int>                            $unfinished IDs of refunds of the group whose process died.
	 * @param array<string, string>                $labels   What the shopper calls each part, by path.
	 * @param list<Attempt>                        $attempts That nobody has settled.
	 * @param array<string, Sold>                  $sold     What each line was when the customer bought it, by path.
	 * @param array<string, Share>                 $now      Units and money of each item now, by path. Only with attempts.
	 * @param array<string, Share>                 $rest     The same without what the refunds of WooCommerce returned of it.
	 */
	public function __construct(
		public WC_Order $order,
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
		public array $now = array(),
		public array $rest = array(),
	) {}

	/**
	 * What staff call the lines, also those that are not in the order any more. A kit can have the same product in two places, which their labels tell apart.
	 *
	 * @return array<string, string> By path.
	 */
	public function names(): array {
		$names = array_map( static fn( WC_Order_Item_Product $item ): string => $item->get_name(), $this->items ) + array_map( static fn( Sold $sold ): string => $sold->name, $this->sold );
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
	public function is_whole( Attempt $attempt ): bool {
		return null !== $attempt->refund_id || $this->has_room( $attempt->shares );
	}

	/**
	 * Whether the money of an attempt can be recorded, if need be without the lines that are gone. Not when other refunds
	 * returned the same units: they may be for this money.
	 */
	public function can_record( Attempt $attempt ): bool {
		return $this->is_whole( $attempt ) || ( $this->is_unclear() && $attempt->currency === $this->order->get_currency()
			&& $attempt->gross() <= $this->limit && array() === array_diff_key( $this->lost( $attempt ), $this->gone( $attempt ) ) );
	}

	/**
	 * The lines of an attempt that its refund can name.
	 *
	 * @return array<string, Share> By path.
	 */
	public function lines_of( Attempt $attempt ): array {
		return array_intersect_key( $this->is_whole( $attempt ) ? $attempt->shares : array_diff_key( $attempt->shares, $this->lost( $attempt ) ), $this->items );
	}

	/**
	 * The lines of an attempt that somebody deleted or made smaller.
	 *
	 * @return array<string, Share> By path.
	 */
	public function gone( Attempt $attempt ): array {
		return self::beyond( $attempt->shares, $this->now );
	}

	/**
	 * Whether some units and money can be refunded so that every attempt can be recorded afterwards. Those of an attempt
	 * whose refund is still there are no longer part of the balance.
	 *
	 * @param array<string, Share> $shares By path.
	 */
	public function is_free( array $shares ): bool {
		$pending = array_filter( $this->attempts, fn( Attempt $attempt ): bool => null === $attempt->refund_id && $this->is_whole( $attempt ) );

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
	 * The lines of an attempt that do not have its units and money left.
	 *
	 * @return array<string, Share> By path.
	 */
	private function lost( Attempt $attempt ): array {
		return self::beyond( $attempt->shares, $this->rest );
	}

	/**
	 * @param array<string, Share> $shares By path.
	 * @param array<string, Share> $of     By path.
	 * @return array<string, Share> Those that are not covered.
	 */
	private static function beyond( array $shares, array $of ): array {
		return array_filter( $shares, static fn( Share $share, string $path ): bool => ! isset( $of[ $path ] ) || ! $of[ $path ]->covers( $share ), ARRAY_FILTER_USE_BOTH );
	}

	/** Whether nobody can say what is left of each line. */
	private function is_unclear(): bool {
		return array() !== array_filter( $this->doubts, static fn( Doubt $doubt ): bool => array() === $doubt->ways() );
	}

	/**
	 * @param array<string, Share> $shares By path.
	 */
	private function has_room( array $shares ): bool {
		return null !== $this->balance && ! $this->is_unclear() && array() === array_diff_key( $shares, $this->balance->left )
			&& ! $this->balance->less( $shares )->has_debt() && Balance::sum( $shares ) <= $this->limit;
	}
}
