<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Order;

use WC_Abstract_Order;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;

/**
 * The snapshots of an order, one for each group, and the items that belong to them.
 *
 * Reading asks no permission, because emails and scheduled work have no user. Whoever answers a request about an
 * order that the request names has to use for_user().
 */
final class SnapshotRepository {
	private const PREFIX = '_cwchoice_snapshot_';

	/** Order metadata: `yes` while the order has private answers. It is how the ones to remove are found. */
	public const HAS_PRIVATE = '_cwchoice_has_private';

	/**
	 * Order metadata: IDs of the items that the snapshots were made from. WooCommerce gives new ones to items that it
	 * creates again. None from the classic checkout, which records before the items are stored and always creates them again.
	 */
	private const ITEMS = '_cwchoice_recorded_items';

	/**
	 * Order metadata: the total of the last attempt to pay from the Checkout block, and that of the cart then, in minor
	 * units. None from the classic checkout, like ITEMS: it takes the total from the cart.
	 */
	private const TOTAL = '_cwchoice_recorded_total';

	/**
	 * @return Snapshot|null Null when there is none, or none that this version can read.
	 */
	public function read( WC_Abstract_Order $order, string $group_id ): ?Snapshot {
		$json = $order->get_meta( self::PREFIX . $group_id );

		return is_string( $json ) && '' !== $json ? Snapshot::from_json( $json ) : null;
	}

	/**
	 * Every snapshot of an order.
	 *
	 * @return array<string, Snapshot|null> By group. Null for one that this version cannot read.
	 */
	public function all( WC_Abstract_Order $order ): array {
		$snapshots = array();

		foreach ( $order->get_meta_data() as $meta ) {
			if ( str_starts_with( (string) $meta->key, self::PREFIX ) ) {
				$group               = substr( (string) $meta->key, strlen( self::PREFIX ) );
				$snapshots[ $group ] = $this->read( $order, $group );
			}
		}

		return $snapshots;
	}

	/**
	 * Take the private answers out of an order. It is not stored yet. Amounts, items and everything else stay.
	 *
	 * @return bool False when a snapshot cannot be read, so that nobody knows what is in it. That one stays as it is.
	 */
	public function forget_private( WC_Abstract_Order $order ): bool {
		$snapshots = $this->all( $order );
		$is_done   = ! in_array( null, $snapshots, true );

		foreach ( array_filter( $snapshots ) as $group => $snapshot ) {
			if ( $snapshot->has_private() ) {
				$order->update_meta_data( self::PREFIX . $group, $snapshot->without_private()->to_json() );
			}
		}

		if ( $is_done ) {
			$order->delete_meta_data( self::HAS_PRIVATE );
		}

		return $is_done;
	}

	/**
	 * The snapshot that an item belongs to.
	 *
	 * @return Snapshot|null Null also for an ordinary item and for one of a refund, which has no snapshots.
	 */
	public function of_item( WC_Order_Item $item ): ?Snapshot {
		$meta  = ItemMeta::of( $item );
		$order = null === $meta ? null : $item->get_order();

		return $order instanceof WC_Abstract_Order ? $this->read( $order, $meta->group ) : null;
	}

	/**
	 * The snapshot of an order for whoever is logged in: staff, or the customer of the order. It contains private
	 * answers; show a customer Snapshot::public_answers().
	 *
	 * @return Snapshot|null Null also when the user may not see the order.
	 */
	public function for_user( int $order_id, string $group_id ): ?Snapshot {
		$order = wc_get_order( $order_id );

		// WooCommerce lets every guest view the orders of all guests: to the capability they have the same user.
		$is_allowed = self::is_staff() || ( is_user_logged_in() && current_user_can( 'view_order', $order_id ) ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.

		return $order instanceof WC_Order && $is_allowed ? $this->read( $order, $group_id ) : null;
	}

	/** Whether the user may see the orders of all customers, private answers included. */
	public static function is_staff(): bool {
		return current_user_can( 'edit_others_shop_orders' ); // phpcs:ignore WordPress.WP.Capabilities.Unknown -- Of WooCommerce.
	}

	/**
	 * The items of each group, as they are now. Staff can have removed some.
	 *
	 * @return array<string, array<string, WC_Order_Item_Product>> By group and path, in the order of the items.
	 */
	public function items( WC_Abstract_Order $order ): array {
		$items = array();

		foreach ( $order->get_items() as $item ) {
			$meta = ItemMeta::of( $item );

			if ( null !== $meta && $item instanceof WC_Order_Item_Product ) {
				$items[ $meta->group ][ $meta->path ] = $item;
			}
		}

		return $items;
	}

	/**
	 * Whether the snapshots of the order were made from these items. They can have been changed since.
	 *
	 * @param array<string, WC_Order_Item_Product> $items
	 */
	public function is_recorded( WC_Order $order, array $items ): bool {
		$recorded = $order->get_meta( self::ITEMS );

		return is_array( $recorded ) && array() === array_diff( array_map( static fn( WC_Order_Item_Product $item ): int => $item->get_id(), $items ), $recorded );
	}

	/** From now on the items of the order count as others than those that were recorded. This is stored at once. */
	public function disown( WC_Order $order ): void {
		$order->delete_meta_data( self::ITEMS );
		$order->save_meta_data();
	}

	/**
	 * What the order cost at the last attempt to pay it.
	 *
	 * @param int $cart Total of the cart now, in minor units.
	 * @return int|null Minor units. Null without an attempt, and when the cart had another total or currency then.
	 */
	public function last_total( WC_Order $order, int $cart ): ?int {
		$last = $order->get_meta( self::TOTAL );

		return is_array( $last ) && is_int( $last['total'] ?? null ) && array( $order->get_currency(), $cart ) === array( $last['currency'] ?? null, $last['cart'] ?? null ) ? $last['total'] : null;
	}

	/** This is stored at once, because the payment can end the request. */
	public function record_total( WC_Order $order, int $total, int $cart ): void {
		$order->update_meta_data(
			self::TOTAL,
			array(
				'currency' => $order->get_currency(),
				'total'    => $total,
				'cart'     => $cart,
			)
		);
		$order->save_meta_data();
	}

	/**
	 * Give the order exactly these snapshots, made from the items that it has now. They are stored together with the order.
	 *
	 * @param list<Snapshot> $snapshots
	 */
	public function replace( WC_Order $order, array $snapshots ): void {
		$new = array();

		foreach ( $snapshots as $snapshot ) {
			$new[ self::PREFIX . $snapshot->group_id() ] = $snapshot->to_json();
		}

		foreach ( $order->get_meta_data() as $meta ) {
			if ( str_starts_with( (string) $meta->key, self::PREFIX ) && ! isset( $new[ $meta->key ] ) ) {
				$order->delete_meta_data( $meta->key );
			}
		}

		foreach ( $new as $key => $json ) {
			$order->update_meta_data( $key, $json );
		}

		$items = array_merge( ...array_map( 'array_values', array_values( $this->items( $order ) ) ) );
		$ids   = array_values( array_filter( array_map( static fn( WC_Order_Item_Product $item ): int => $item->get_id(), $items ) ) );

		if ( array() !== $ids ) {
			$order->update_meta_data( self::ITEMS, $ids );
		} else {
			$order->delete_meta_data( self::ITEMS );
			$order->delete_meta_data( self::TOTAL );
		}

		if ( array() !== array_filter( $snapshots, static fn( Snapshot $snapshot ): bool => $snapshot->has_private() ) ) {
			$order->update_meta_data( self::HAS_PRIVATE, 'yes' );
		} else {
			$order->delete_meta_data( self::HAS_PRIVATE );
		}
	}
}
