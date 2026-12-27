<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;

/**
 * Which items of an order another one shows as its choices, as it was when the customer bought them. In an older order
 * nothing says so, and every item stands for itself.
 */
final readonly class ShownItems {
	public function __construct( private SnapshotRepository $snapshots ) {}

	/**
	 * @return WC_Order_Item_Product|null The item that shows this one. Null when it stands for itself, also because staff
	 *                                    removed the other one.
	 */
	public function shown_in( WC_Order_Item $item ): ?WC_Order_Item_Product {
		$meta  = ItemMeta::of( $item );
		$order = null === $meta ? null : $item->get_order();
		$place = null === $meta ? null : $this->snapshots->of_item( $item )?->lines()[ $meta->path ]['shownIn'] ?? null;

		return $order instanceof WC_Order && null !== $place ? $this->snapshots->items( $order )[ $meta->group ][ $place ] ?? null : null;
	}

	/**
	 * @return array<string, WC_Order_Item_Product> The items that this one shows as its choices, by path.
	 */
	public function choices( WC_Order_Item $item ): array {
		$meta     = ItemMeta::of( $item );
		$order    = null === $meta ? null : $item->get_order();
		$snapshot = null === $meta ? null : $this->snapshots->of_item( $item );

		if ( ! $order instanceof WC_Order || null === $snapshot ) {
			return array();
		}

		$paths = array_keys( array_filter( $snapshot->lines(), static fn( array $line ): bool => ( $line['shownIn'] ?? null ) === $meta->path ) );

		return array_intersect_key( $this->snapshots->items( $order )[ $meta->group ] ?? array(), array_fill_keys( $paths, true ) );
	}
}
