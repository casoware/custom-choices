<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use Casoware\CustomChoices\Order\ItemMeta;
use WC_Order_Item_Product;
use WC_Product;

/**
 * Who counted the units of an item when WooCommerce took them from stock. An order can wait for its payment, and until
 * then somebody can let a variation count its units itself.
 *
 * WooCommerce writes the number of units on the item, right after it has changed the stock and in more than one place:
 * after the payment, and when staff or the REST API change an item. So this looks at each item of a configured product
 * that is about to be saved, and is stored together with that number.
 */
final class TakenFrom {
	/** Metadata of the item: the product or variation, 0 for more than one, and for how many units that is known. */
	public const KEY = '_cwchoice_stock';

	public function register(): void {
		add_action( 'woocommerce_before_order_item_object_save', array( $this, 'note' ), PHP_INT_MAX );
	}

	public function note( mixed $item ): void {
		if ( ! $item instanceof WC_Order_Item_Product || null === ItemMeta::of( $item ) ) {
			return;
		}

		// The item of a refund is a copy, for which nothing was taken and nothing went back.
		if ( $item->meta_exists( '_refunded_item_id' ) ) {
			// In WooCommerce 11.3, a new copy still has the IDs of the original rows. Without this, the note of the original item goes.
			foreach ( 0 === $item->get_id() ? $item->get_meta_data() : array() as $row ) {
				$row->id = Restocked::KEY === $row->key ? 0 : $row->id;
			}

			$item->delete_meta_data( Restocked::KEY );
			return;
		}

		list( $before, $after ) = self::units( $item );
		$record                 = self::record( $item );

		if ( $after > $before && $item->meta_exists( Restocked::KEY ) ) {
			Restocked::limit( $item, $item->get_quantity() - $after );
		}

		if ( $after <= 0 ) {
			$item->delete_meta_data( self::KEY );
		} elseif ( $after < $before && null !== $record ) {
			self::write( $item, $record['owner'], $after );
		} elseif ( $after > $before && ( 0 === $before || null !== $record ) ) {
			$product  = $item->get_product();
			$owner_id = $product instanceof WC_Product ? $product->get_stock_managed_by_id() : 0;
			self::write( $item, 0 === $before || $owner_id === $record['owner'] ? $owner_id : 0, $after );
		}
	}

	/**
	 * @return int|null 0 when the units come from more than one place. Null when nobody noted it, as for older orders.
	 */
	public static function owner( WC_Order_Item_Product $item ): ?int {
		$record = self::record( $item );

		return null !== $record && $record['units'] >= Restock::taken_of( $item ) ? $record['owner'] : null;
	}

	/**
	 * @return array{int, int} Units that count as taken: as stored, and as they are about to be stored.
	 */
	private static function units( WC_Order_Item_Product $item ): array {
		foreach ( $item->get_meta_data() as $row ) {
			if ( Restock::TAKEN === $row->key ) {
				$stored = $row->get_data();

				return array( empty( $stored['id'] ) ? 0 : (int) $stored['value'], (int) $row->value );
			}
		}

		return array( 0, 0 );
	}

	/**
	 * @return array{owner: int, units: int}|null
	 */
	private static function record( WC_Order_Item_Product $item ): ?array {
		$record = $item->get_meta( self::KEY );

		return is_array( $record ) && is_int( $record['owner'] ?? null ) && is_int( $record['units'] ?? null ) ? $record : null;
	}

	private static function write( WC_Order_Item_Product $item, int $owner_id, int $units ): void {
		$item->update_meta_data(
			self::KEY,
			array(
				'owner' => $owner_id,
				'units' => $units,
			)
		);
	}
}
