<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use WC_Order;

/** Submits the cart through both checkouts of WooCommerce. For a StoreTestCase. */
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
}
