<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Storage\Database;
use Closure;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Order_Refund;

/**
 * Units of an item that went back into stock, by the refund that they went back for. It is stored in the same transaction
 * as the stock and goes when the refund is complete.
 *
 * WooCommerce deletes a refund when something fails later, but not what it did to the stock. So units whose refund is not
 * there are free: they are in stock, and no refund has returned them. The next refund of the item takes them over, and only
 * the rest of its units goes back. Whoever dies in between leaves either a refund with its units or free units.
 */
final class Restocked {
	/** Metadata of the item: number of units by ID of the refund. */
	public const KEY = '_cwchoice_restocked';

	/** Units that went back for a refund. */
	public static function of( WC_Order_Item $item, int $refund_id ): int {
		return self::read( $item->get_meta( self::KEY ) )[ $refund_id ] ?? 0;
	}

	/** Units that are in stock again, and whose refund is not there. */
	public static function free( WC_Order $order, WC_Order_Item $item ): int {
		$units = self::read( $item->get_meta( self::KEY ) );

		return array() === $units ? 0 : array_sum( array_diff_key( $units, self::refunds( $order ) ) );
	}

	/** Units go back into stock for a refund. The caller changes the stock in the same transaction. */
	public static function add( int $item_id, int $refund_id, int $count ): void {
		self::change( $item_id, static fn( array $units ): array => array( $refund_id => ( $units[ $refund_id ] ?? 0 ) + $count ) + $units );
	}

	/**
	 * A refund returns some units of an item. As many of the free ones are its units now, whether it puts others back or
	 * not: they are the ones that were returned.
	 */
	public static function claim( WC_Order $order, WC_Order_Item $item, int $refund_id, int $count ): void {
		if ( 0 === min( $count, self::free( $order, $item ) ) ) {
			return;
		}

		$others = self::refunds( $order );
		self::change(
			$item->get_id(),
			static function ( array $units ) use ( $others, $refund_id, $count ): array {
				foreach ( array_diff_key( $units, $others, array( $refund_id => 0 ) ) as $id => $free ) {
					$taken               = min( $free, max( 0, $count - ( $units[ $refund_id ] ?? 0 ) ) );
					$units[ $id ]        = $free - $taken;
					$units[ $refund_id ] = ( $units[ $refund_id ] ?? 0 ) + $taken;
				}

				return $units;
			}
		);
	}

	/** A refund is complete, and its units are ordinary stock now. */
	public static function forget( WC_Order $order, int $refund_id ): void {
		foreach ( $order->get_items() as $item ) {
			if ( 0 !== self::of( $item, $refund_id ) ) {
				self::change( $item->get_id(), static fn( array $units ): array => array_diff_key( $units, array( $refund_id => 0 ) ) );
			}
		}
	}

	/**
	 * WooCommerce takes units for an item again, for example because a cancelled order goes on. It does not know that some
	 * were returned, so these are not in stock any more, either. The caller saves the item.
	 *
	 * @param int $most Units of the item that are not taken now.
	 */
	public static function limit( WC_Order_Item_Product $item, int $most ): void {
		$before = self::read( $item->get_meta( self::KEY ) );
		$units  = array();

		foreach ( $before as $id => $count ) {
			$units[ $id ] = min( $count, max( 0, $most - array_sum( $units ) ) );
		}

		$units = array_filter( $units );

		if ( array() === $units ) {
			$item->delete_meta_data( self::KEY );
		} elseif ( $units !== $before ) {
			$item->update_meta_data( self::KEY, $units );
		}
	}

	/**
	 * @return array<int, WC_Order_Refund> By ID.
	 */
	private static function refunds( WC_Order $order ): array {
		$refunds = Accounts::refunds( $order );

		return array_combine( array_map( static fn( WC_Order_Refund $refund ): int => $refund->get_id(), $refunds ), $refunds );
	}

	/**
	 * @param Closure(array<int, int>): array<int, int> $edit Gets what the database has now.
	 */
	private static function change( int $item_id, Closure $edit ): void {
		$database = new Database( $GLOBALS['wpdb'] );
		$database->atomically(
			static function () use ( $database, $item_id, $edit ): void {
				$table = Database::store_table( 'woocommerce_order_itemmeta' );
				$row   = $database->rows( 'SELECT meta_id, meta_value FROM %i WHERE order_item_id = %d AND meta_key = %s ORDER BY meta_id LIMIT 1 FOR UPDATE', $table, $item_id, self::KEY )[0] ?? null;
				$units = array_filter( $edit( self::read( maybe_unserialize( $row['meta_value'] ?? '' ) ) ) );
				$text  = maybe_serialize( $units );

				if ( null !== $row && array() === $units ) {
					$database->run( 'DELETE FROM %i WHERE meta_id = %d', $table, (int) $row['meta_id'] );
				} elseif ( null !== $row ) {
					$database->run( 'UPDATE %i SET meta_value = %s WHERE meta_id = %d', $table, $text, (int) $row['meta_id'] );
				} elseif ( array() !== $units ) {
					$database->run( 'INSERT INTO %i ( order_item_id, meta_key, meta_value ) VALUES ( %d, %s, %s )', $table, $item_id, self::KEY, $text );
				}
			}
		);
	}

	/**
	 * @return array<int, int>
	 */
	private static function read( mixed $value ): array {
		return is_array( $value ) ? array_filter( $value, static fn( mixed $count, mixed $id ): bool => is_int( $id ) && is_int( $count ) && $count > 0, ARRAY_FILTER_USE_BOTH ) : array();
	}
}
