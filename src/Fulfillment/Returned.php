<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Fulfillment;

use WC_Order;

/**
 * What came back of an order, as the refunds of WooCommerce say, whoever made them.
 */
final readonly class Returned {
	/**
	 * @param array<int, int|float> $units   By ID of the item.
	 * @param array<int, true>      $money   IDs of the items that a refund gave money for without a unit.
	 * @param list<int>             $unnamed IDs of the refunds that returned money and name no product, shipping or fee.
	 */
	private function __construct(
		public array $units,
		public array $money,
		public array $unnamed,
	) {}

	public static function of( WC_Order $order ): self {
		$units   = array();
		$money   = array();
		$unnamed = array();

		foreach ( $order->get_refunds() as $refund ) {
			$is_named = false;

			foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
				$id       = absint( $item->get_meta( '_refunded_item_id' ) );
				$count    = abs( (float) $item->get_quantity() );
				$is_money = is_callable( array( $item, 'get_total' ) ) && 0.0 !== (float) $item->get_total();
				$is_named = $is_named || $is_money || ( 'line_item' === $item->get_type() && $count > 0 );

				if ( 'line_item' === $item->get_type() && $count > 0 ) {
					$units[ $id ] = Units::of( ( $units[ $id ] ?? 0 ) + $count );
				} elseif ( $is_money ) {
					$money[ $id ] = true;
				}
			}

			if ( ! $is_named && 0.0 !== (float) $refund->get_amount() ) {
				$unnamed[] = $refund->get_id();
			}
		}

		sort( $unnamed );

		return new self( $units, $money, $unnamed );
	}
}
