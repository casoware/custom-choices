<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use PHPUnit\Framework\Attributes\Group;

/** The parts of StoreTestCase that stand in for a sequence of web requests. */
#[Group( 'smoke' )]
final class RequestTest extends StoreTestCase {
	public function test_the_cart_follows_the_shopper_through_requests_and_login(): void {
		WC()->cart->add_to_cart( 300, 2 );

		$this->next_request();
		$this->assertSame( 2, WC()->cart->get_cart_contents_count() );

		$this->act_as( 'customer' );
		$this->assertSame( 2, WC()->cart->get_cart_contents_count() );

		$this->act_as( null );
		$this->assertSame( 0, WC()->cart->get_cart_contents_count() );

		$this->act_as( 'customer' );
		$this->assertSame( 2, WC()->cart->get_cart_contents_count() );
	}

	public function test_code_that_ends_the_request_stops_there(): void {
		$after  = false;
		$answer = $this->capture(
			static function () use ( &$after ): void {
				try {
					echo 'before';
					wp_safe_redirect( home_url( '/cart/' ) );
				} catch ( \Throwable ) {
					$after = true;
				}

				$after = true;
			}
		);

		$this->assertSame(
			array(
				'output'   => 'before',
				'redirect' => 'http://shop.test/cart/',
			),
			$answer
		);
		$this->assertFalse( $after );
	}
}
