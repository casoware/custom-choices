<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use WC_Order_Item_Product;

/** One group of an order: what was paid for it, what is left, and how that can be refunded. */
final readonly class Account {
	/**
	 * @param Schedule|null                        $schedule Null when it is not known what was paid.
	 * @param Balance|null                         $balance  Null then, too.
	 * @param array<string, WC_Order_Item_Product> $items    By path, as they are in the order now.
	 * @param int                                  $limit    Minor units that WooCommerce can still refund for the whole order.
	 * @param list<Doubt>                          $doubts
	 * @param list<int>                            $unfinished IDs of refunds of the group whose process died.
	 * @param array<string, string>                $labels   What the shopper calls each part, by path.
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
	) {}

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

	/** The largest amount that can be refunded without units, in minor units. */
	public function most(): int {
		return null === $this->balance ? 0 : max( 0, min( $this->limit, $this->balance->gross() ) );
	}
}
