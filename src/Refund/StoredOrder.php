<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Automattic\WooCommerce\Caches\OrderCache;
use Casoware\CustomChoices\Storage\Database;
use WC_Cache_Helper;
use WC_Data_Store;
use WC_Order;
use WC_Order_Item;

/** Reads an order as the database has it now, whatever this or another process has in a cache. */
final class StoredOrder {
	/**
	 * @throws RefundRefused When there is no such order.
	 */
	public static function read( int $order_id ): WC_Order {
		$store = WC_Data_Store::load( 'order' );
		self::forget_items( $order_id );
		WC_Cache_Helper::invalidate_cache_group( 'orders' );
		clean_post_cache( $order_id );
		wc_get_container()->get( OrderCache::class )->remove( $order_id );

		if ( $store->has_callable( 'clear_cached_data' ) ) {
			$store->clear_cached_data( array( $order_id ) ); // @phpstan-ignore method.notFound (Passed on to the store of orders.)
		}

		$order = wc_get_order( $order_id );

		return $order instanceof WC_Order ? $order : RefundRefused::because( Problem::Unavailable );
	}

	/** WooCommerce keeps the items for the rest of the request, with the units that it took from stock for them. */
	private static function forget_items( int $order_id ): void {
		$rows = ( new Database( $GLOBALS['wpdb'] ) )->rows( 'SELECT order_item_id FROM %i WHERE order_id = %d', Database::store_table( 'woocommerce_order_items' ), $order_id );
		wp_cache_delete( "order-items-$order_id", 'orders' );

		foreach ( $rows as $row ) {
			$item_id = (int) $row['order_item_id'];
			wp_cache_delete( "item-$item_id", 'order-items' );
			wp_cache_delete( $item_id, 'order_item_meta' );
			wp_cache_delete( WC_Order_Item::generate_meta_cache_key( $item_id, 'order-items' ), 'order-items' );
		}
	}
}
