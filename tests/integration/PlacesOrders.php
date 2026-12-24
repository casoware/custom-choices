<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\LiveCart;
use WC_Order;
use WC_Order_Item_Product;

/** Submits the cart through both checkouts of WooCommerce, and reads what they stored. For a StoreTestCase. */
trait PlacesOrders {
	private const CHANNELS = array( 'classic checkout', 'Store API' );

	/**
	 * @return array<string, array{string}>
	 */
	public static function channels(): array {
		return array_combine( self::CHANNELS, array_map( static fn( string $channel ): array => array( $channel ), self::CHANNELS ) );
	}

	/**
	 * Submit the cart and read the order from the database.
	 *
	 * @param array<string, string> $address See submit().
	 */
	private function place( string $channel, string $payment = 'cod', array $address = array() ): WC_Order {
		$this->assertSame( '', $this->submit( $channel, $payment, $address ) );
		wp_cache_flush();
		$orders = $this->placed_orders();

		return end( $orders );
	}

	/**
	 * @param array<string, string> $address Replaces parts of the address, such as `city`.
	 * @return string The message to the shopper. Empty when the order was placed.
	 */
	private function submit( string $channel, string $payment, array $address = array() ): string {
		$address += array(
			'first_name' => 'Alex',
			'last_name'  => 'Example',
			'address_1'  => '100 Example Street',
			'city'       => 'Springfield',
			'state'      => 'IL',
			'postcode'   => '62701',
			'country'    => 'US',
		);

		if ( 'Store API' !== $channel ) {
			$answer = $this->submit_classic_checkout( $payment, array_combine( array_map( static fn( string $field ): string => "billing_$field", array_keys( $address ) ), $address ) );

			return 'success' === $answer['result'] ? '' : trim( html_entity_decode( wp_strip_all_tags( $answer['messages'] ) ) );
		}

		$placed = $this->rest(
			'POST',
			'/wc/store/v1/checkout',
			array(
				'billing_address'  => $address + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => $address,
				'payment_method'   => $payment,
			)
		);

		return 200 === $placed->get_status() ? '' : (string) $placed->get_data()['message'];
	}

	/**
	 * In the form of the vectors.
	 *
	 * @param array<string, WC_Order_Item_Product> $items
	 * @return list<array{string, int, int, int}>
	 */
	private static function rows( array $items ): array {
		return array_map( static fn( string $path, WC_Order_Item_Product $item ): array => array( $path, $item->get_variation_id() ?: $item->get_product_id(), $item->get_quantity(), LiveCart::minor( $item->get_subtotal() ) ), array_keys( $items ), $items ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
	}

	/**
	 * @return array<int, int> What WooCommerce took from the stock for the order.
	 */
	private function reduced_stock( WC_Order $order ): array {
		$reduced = array();

		foreach ( $order->get_items() as $item ) {
			$units = (int) $item->get_meta( '_reduced_stock' );

			if ( $item instanceof WC_Order_Item_Product && 0 !== $units ) {
				$owner             = $item->get_product()->get_stock_managed_by_id();
				$reduced[ $owner ] = ( $reduced[ $owner ] ?? 0 ) + $units;
			}
		}

		ksort( $reduced );
		return $reduced;
	}
}
