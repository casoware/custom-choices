<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use PHPUnit\Framework\Attributes\Group;

/** A product without any configuration sells as before: 2 adapters at 18.00, 12.00 shipping, 10 percent tax. */
#[Group( 'smoke' )]
final class PurchaseTest extends HttpTestCase {
	private const ADDRESS = array(
		'first_name' => 'Alex',
		'last_name'  => 'Example',
		'address_1'  => '100 Example Street',
		'city'       => 'Springfield',
		'state'      => 'IL',
		'postcode'   => '62701',
		'country'    => 'US',
	);

	private int $orders;

	private ?int $stock;

	protected function setUp(): void {
		$this->orders = count( $this->placed_orders() );
		$this->stock  = $this->stock( 300 );
	}

	public function test_product_form_and_classic_checkout(): void {
		$shopper = $this->shopper();
		$page    = $shopper->get( '/product/adapter/' );
		$this->assertSame( 200, $page->status );

		$added = $shopper->post(
			'/product/adapter/',
			array(
				'add-to-cart' => 300,
				'quantity'    => 2,
			)
		);
		$this->assertContains( $added->status, array( 200, 302 ) );

		$form   = $shopper->get( '/classic-checkout/' );
		$fields = array(
			'billing_phone'                      => '2175550100',
			'billing_email'                      => 'alex@shop.test',
			'payment_method'                     => 'cod',
			'woocommerce-process-checkout-nonce' => $form->field( 'woocommerce-process-checkout-nonce' ),
		);

		foreach ( self::ADDRESS as $name => $value ) {
			$fields[ "billing_$name" ] = $value;
		}

		$placed = $shopper->post( '/?wc-ajax=checkout', $fields );

		$this->assertSame( 'success', $placed->json()['result'] ?? null, $placed->body );
		$this->assert_order_placed();
	}

	public function test_store_api(): void {
		$shopper = $this->shopper();
		$added   = $shopper->store(
			'POST',
			'cart/add-item',
			array(
				'id'       => 300,
				'quantity' => 2,
			)
		);
		$this->assertSame( 201, $added->status, $added->body );

		$placed = $shopper->store(
			'POST',
			'checkout',
			array(
				'billing_address'  => self::ADDRESS + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => self::ADDRESS,
				'payment_method'   => 'cod',
			)
		);

		$this->assertSame( 200, $placed->status, $placed->body );
		$this->assert_order_placed();
	}

	private function assert_order_placed(): void {
		$orders = $this->placed_orders();

		$this->assertCount( $this->orders + 1, $orders );
		$this->assertSame( '51.60', end( $orders )->get_total() );
		$this->assertSame( $this->stock - 2, $this->stock( 300 ) );
	}
}
