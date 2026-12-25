<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\Reorders;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;

/**
 * "Order again" of WooCommerce for an order with configured products.
 *
 * WooCommerce copies the items of the order into the cart, one by one and without asking anything about a build. So it
 * never gets to see the items of a group: they wait in Reorders until the shopper has reviewed them. Ordinary items go
 * their way as ever. WooCommerce has checked by then that the order belongs to the customer.
 */
final readonly class Reorder {
	public function __construct(
		private SnapshotRepository $snapshots,
		private Reorders $reorders,
	) {}

	public function register(): void {
		// The only hook between the check of the customer and the first look at the items.
		add_filter( 'woocommerce_empty_cart_when_order_again', array( $this, 'start' ), PHP_INT_MAX );
	}

	/**
	 * @param mixed $is_emptied Whether the order takes the place of what is in the cart.
	 * @return mixed False when nothing of the order goes into the cart now: then it would be emptied for nothing.
	 */
	public function start( mixed $is_emptied ): mixed {
		$order = wc_get_order( absint( $_GET['order_again'] ?? 0 ) ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- WooCommerce checked it.

		if ( ! $order instanceof WC_Order ) {
			return $is_emptied;
		}

		$wanted = $this->wanted( $order );

		if ( array() === $wanted ) {
			return $is_emptied;
		}

		$ordinary   = $this->ordinary( $order );
		$is_emptied = $is_emptied && array() !== $ordinary;
		$withhold   = static fn( mixed $items, mixed $of, mixed $types ): mixed => $of instanceof WC_Order && $of->get_id() === $order->get_id() && array( 'line_item' ) === (array) $types ? $ordinary : $items;

		add_filter( 'woocommerce_order_get_items', $withhold, PHP_INT_MAX, 3 );
		add_action(
			'woocommerce_ordered_again',
			static function () use ( $withhold ): void {
				remove_filter( 'woocommerce_order_get_items', $withhold, PHP_INT_MAX );
			},
			PHP_INT_MIN
		);

		$this->reorders->add( $wanted, $is_emptied );

		return $is_emptied;
	}

	/**
	 * @return list<array{order: int, group: string, product: int, name: string}>
	 */
	private function wanted( WC_Order $order ): array {
		$wanted = array();

		foreach ( $this->snapshots->items( $order ) as $group => $items ) {
			$snapshot = $this->snapshots->read( $order, (string) $group );
			$host     = $snapshot?->lines()[ Group::HOST ] ?? null;
			$item     = $items[ Group::HOST ] ?? reset( $items );

			$wanted[] = array(
				'order'   => $order->get_id(),
				'group'   => (string) $group,
				'product' => $host['product']['productId'] ?? $item->get_product_id(),
				'name'    => $host['name'] ?? $item->get_name(),
			);
		}

		return $wanted;
	}

	/**
	 * The items that belong to no group. When a build cannot be told without an accessory that is an item of its own,
	 * the review adds that one again, so its units are left out here.
	 *
	 * @return array<int, WC_Order_Item> By ID.
	 */
	private function ordinary( WC_Order $order ): array {
		$all  = $order->get_items();
		$own  = array();
		$left = array();

		foreach ( array_keys( $this->snapshots->items( $order ) ) as $group ) {
			foreach ( $this->snapshots->read( $order, (string) $group )?->lines() ?? array() as $line ) {
				if ( $line['independent'] ) {
					$id         = $line['product']['variationId'] ?? $line['product']['productId'];
					$own[ $id ] = ( $own[ $id ] ?? 0 ) + $line['units'];
				}
			}
		}

		foreach ( $all as $item_id => $item ) {
			if ( $item->meta_exists( ItemMeta::KEY ) ) {
				continue;
			}

			$id    = $item instanceof WC_Order_Item_Product ? ( $item->get_variation_id() ?: $item->get_product_id() ) : 0; // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
			$units = min( $own[ $id ] ?? 0, $item->get_quantity() );

			if ( $units > 0 && $item instanceof WC_Order_Item_Product ) {
				$own[ $id ] -= $units;

				if ( $units >= $item->get_quantity() ) {
					continue;
				}

				$item = clone $item;
				$item->set_quantity( $item->get_quantity() - $units );
			}

			$left[ $item_id ] = $item;
		}

		return $left;
	}
}
