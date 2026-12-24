<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Automattic\WooCommerce\Utilities\OrderUtil;
use PHPUnit\Framework\Attributes\Group;

use function Casoware\CustomChoices\Tests\Doubles\describe_order;

/** A product without any configuration sells as before: 2 adapters at 18.00, 12.00 shipping, 10 percent tax. */
#[Group( 'smoke' )]
final class PurchaseTest extends StoreTestCase {
	public function test_classic_checkout(): void {
		$this->assertIsString( WC()->cart->add_to_cart( 300, 2 ) );
		$this->next_request();

		$answer = $this->submit_classic_checkout( 'cod' );

		$this->assertSame( 'success', $answer['result'], (string) wp_json_encode( $answer ) );
		$this->assert_one_order();
	}

	public function test_store_api(): void {
		$added = $this->rest(
			'POST',
			'/wc/store/v1/cart/add-item',
			array(
				'id'       => 300,
				'quantity' => 2,
			)
		);
		$this->assertSame( 201, $added->get_status(), (string) wp_json_encode( $added->get_data() ) );
		$this->next_request();

		$address = array(
			'first_name' => 'Alex',
			'last_name'  => 'Example',
			'address_1'  => '100 Example Street',
			'city'       => 'Springfield',
			'state'      => 'IL',
			'postcode'   => '62701',
			'country'    => 'US',
		);
		$placed  = $this->rest(
			'POST',
			'/wc/store/v1/checkout',
			array(
				'billing_address'  => $address + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => $address,
				'payment_method'   => 'cod',
			)
		);

		$this->assertSame( 200, $placed->get_status(), (string) wp_json_encode( $placed->get_data() ) );
		$this->assert_one_order();
	}

	private function assert_one_order(): void {
		$orders = $this->placed_orders();

		$this->assertCount( 1, $orders );
		$this->assertSame( '51.60', $orders[0]->get_total() );
		$this->assertSame(
			array(
				array(
					'productId'   => 300,
					'variationId' => 0,
					'quantity'    => 2,
					'subtotal'    => '36.00',
					'total'       => '36.00',
				),
			),
			describe_order( $orders[0] )['lines']
		);
		$this->assertSame( 6, wc_get_product( 300 )->get_stock_quantity() );
		$this->assertTrue( WC()->cart->is_empty() );
		$this->assertSame( 'hpos' === getenv( 'CWCHOICE_STORAGE' ), OrderUtil::custom_orders_table_usage_is_enabled() );
	}
}
