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
	 */
	public function __construct(
		public string $group,
		public ?Schedule $schedule,
		public ?Balance $balance,
		public array $items,
		public int $limit,
		public array $doubts,
		public array $unfinished,
	) {}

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
