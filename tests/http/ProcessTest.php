<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Doubles\Log;
use PHPUnit\Framework\Attributes\Group;

/** What only separate processes can show: simultaneous requests, a killed one, and doubles that outlive a request. */
#[Group( 'smoke' )]
final class ProcessTest extends HttpTestCase {
	public function test_requests_run_side_by_side_with_separate_carts(): void {
		$shoppers  = array( $this->shopper(), $this->shopper() );
		$responses = Shopper::parallel(
			array_map(
				static fn( Shopper $shopper, int $quantity ): array => $shopper->store_request(
					'POST',
					'cart/add-item',
					array(
						'id'       => 300,
						'quantity' => $quantity,
					)
				),
				$shoppers,
				array( 1, 2 )
			)
		);

		$this->assertSame( array( 201, 201 ), array_map( static fn( Response $response ): int => $response->status, $responses ) );

		foreach ( $shoppers as $index => $shopper ) {
			$this->assertSame( $index + 1, $shopper->store( 'GET', 'cart' )->json()['items_count'] );
		}
	}

	public function test_a_killed_request_gives_no_answer_and_the_next_one_works(): void {
		$shopper = $this->shopper();
		$request = $shopper->store_request( 'POST', 'cart/add-item', array( 'id' => 300 ) );

		$this->use_double( 'kill_on', 'woocommerce_add_to_cart' );
		$this->assertSame( 0, Shopper::parallel( array( $request ) )[0]->status );

		$this->use_double( 'kill_on', null );
		$this->assertSame( 0, $shopper->store( 'GET', 'cart' )->json()['items_count'] );
	}

	public function test_the_clock_holds_across_requests(): void {
		$this->use_double( 'clock', '1800000000' );
		$this->assertSame( 1800000000, $this->shopper()->get( '/wp-json/cwchoice-test/v1/state' )->json()['time'] );

		$this->use_double( 'clock', null );
		$this->assertGreaterThan( 1, abs( 1800000000 - $this->shopper()->get( '/wp-json/cwchoice-test/v1/state' )->json()['time'] ) );
	}

	public function test_the_other_price_owner_charges_its_options_once_per_unit(): void {
		$this->use_double( 'price_owner' );
		update_post_meta(
			300,
			'_product_addons',
			array(
				array(
					'id'      => 27,
					'default' => 0,
					'options' => array(
						array(
							'label' => 'Base',
							'price' => '',
						),
						array(
							'label' => 'Loose',
							'price' => '4.00',
						),
					),
				),
			)
		);

		$shopper = $this->shopper();
		$shopper->post(
			'/product/adapter/',
			array(
				'add-to-cart' => 300,
				'quantity'    => 2,
				'addon-27'    => 1,
			)
		);

		$this->assertSame( '2200', $shopper->store( 'GET', 'cart' )->json()['items'][0]['prices']['price'] );
		$this->assertNotSame( array(), Log::read( 'price-owner' ) );
	}

	public function test_a_user_can_log_in(): void {
		$shopper = $this->shopper();
		$shopper->log_in( 'customer' );

		$this->assertStringContainsString( 'customer', $shopper->get( '/my-account/' )->body );
	}
}
