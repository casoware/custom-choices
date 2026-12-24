<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** A product that is sold only as a component, seen and bought through the web server. */
#[Group( 'Q05a' )]
final class SalesPolicyTest extends HttpTestCase {
	private const SHOPPERS = array( 'guest', 'customer' );

	private const REFUSAL = 'This product is only available as part of another product.';

	private const ADDRESS = array(
		'first_name' => 'Alex',
		'last_name'  => 'Example',
		'address_1'  => '100 Example Street',
		'city'       => 'Springfield',
		'state'      => 'IL',
		'postcode'   => '62701',
		'country'    => 'US',
	);

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		DefinitionStore::publish( 'cable@7' );
	}

	#[DataProvider( 'ways' )]
	public function test_a_restricted_product_is_refused_on_every_way( Vector $vector, string $login ): void {
		$shopper = $this->visitor( $login );
		$orders  = count( $this->placed_orders() );
		$id      = $vector->inputs[0]->productId;
		$units   = $vector->inputs[0]->quantity;
		$fields  = array(
			'add-to-cart' => $id,
			'quantity'    => $units,
		);

		if ( in_array( $vector->channel, array( 'store_api', 'express' ), true ) ) {
			$answer = $shopper->store(
				'POST',
				'cart/add-item',
				array(
					'id'       => $id,
					'quantity' => $units,
				)
			);
			$this->assertSame( array( 403, "cwchoice_{$vector->expect['error']}" ), array( $answer->status, $answer->json()['code'] ) );

			if ( 'express' === $vector->channel ) {
				$this->assertNotSame( 200, $this->pay( $shopper )->status );
			}
		} elseif ( 'ajax' === $vector->channel ) {
			$answer = $shopper->post(
				'/?wc-ajax=add_to_cart',
				array(
					'product_id' => $id,
					'quantity'   => $units,
				)
			);
			$this->assertTrue( $answer->json()['error'] );

			// WooCommerce keeps no message for a guest who has no cart yet.
			if ( 'guest' !== $login ) {
				$this->assert_refused( $shopper );
			}
		} elseif ( 'order_again' === $vector->channel ) {
			$this->order_again( $shopper, $login, $id );
		} else {
			$answer = 'classic' === $vector->channel ? $shopper->post( '/shop/', $fields ) : $shopper->get( '/shop/?' . http_build_query( $fields ) );
			$this->assertStringContainsString( self::REFUSAL, $answer->body );
		}

		$this->assertCount( $vector->expect['addedRows'], $this->items( $shopper ) );
		$this->assertCount( $orders, $this->placed_orders() );
	}

	/**
	 * @return array<string, array{Vector, string}>
	 */
	public static function ways(): array {
		$sets = array();

		foreach ( Vectors::for_test( 'tests/http/SalesPolicyTest.php::test_a_restricted_product_is_refused_on_every_way' ) as $name => list( $vector ) ) {
			foreach ( self::SHOPPERS as $login ) {
				$sets[ "$name, $login" ] = array( $vector, $login );
			}
		}

		return $sets;
	}

	/** WooCommerce empties the cart for a checkout link, and nothing may take the place of what was there. */
	public function test_a_checkout_link_does_not_sell_a_component(): void {
		foreach ( self::SHOPPERS as $login ) {
			foreach ( array( '601:1', 'SLEEVE-BLK' ) as $product ) {
				$shopper = $this->visitor( $login );
				$answer  = $shopper->get( '/checkout-link/?products=' . $product );

				$this->assertSame( 302, $answer->status );
				$this->assertStringContainsString( self::REFUSAL, $shopper->get( substr( $answer->headers['location'], strlen( 'http://shop.test' ) ) )->body, $login );
				$this->assertSame( array(), $this->items( $shopper ) );
			}

			// The same link sells what is sold on its own.
			$shopper = $this->visitor( $login );
			$shopper->get( '/checkout-link/?products=300:1' );
			$this->assertSame( array( 300 ), $this->items( $shopper ) );
		}
	}

	/** Hidden in lists is not closed: the page works, and so does every purchase. */
	#[DataProvider( 'unlisted' )]
	public function test_an_unlisted_product_is_sold_on_its_own( Vector $vector ): void {
		$id = $vector->inputs[0]->productId;
		$this->patch_catalog( array( $id => $vector->catalog[ $id ] ) );

		foreach ( self::SHOPPERS as $login ) {
			$shopper = $this->visitor( $login );
			$this->assertSame( $vector->expect[ "publicShopContains$id" ], str_contains( $shopper->get( '/shop/' )->body, '/product/adapter/' ) );
			$this->assertSame( $vector->expect['publicProductStatus'], $shopper->get( '/product/adapter/' )->status );
			$this->assertSame( $vector->expect['publicProductStatus'], $shopper->get( "/wp-json/wc/store/v1/products/$id" )->status );

			foreach ( array( 'classic', 'store_api' ) as $channel ) {
				if ( 'classic' === $channel ) {
					$shopper->post(
						'/product/adapter/',
						array(
							'add-to-cart' => $id,
							'quantity'    => $vector->inputs[0]->quantity,
						)
					);
				} else {
					$added = $shopper->store( 'POST', 'cart/add-item', (array) $vector->inputs[0] + array( 'id' => $id ) );
					$this->assertSame( 201, $added->status, $added->body );
				}

				$cart = $shopper->store( 'GET', 'cart' )->json();
				$this->assertSame( array( $id ), array_column( $cart['items'], 'id' ) );
				$this->assertSame( (string) $vector->expect['standaloneAmount'], $cart['items'][0]['totals']['line_subtotal'] );
				$shopper->store( 'DELETE', 'cart/items' );
			}
		}

		$this->patch_catalog( array( $id => array( 'visibility' => 'visible' ) ) );
	}

	/**
	 * @return array<string, array{Vector}>
	 */
	public static function unlisted(): array {
		return Vectors::for_test( 'tests/http/SalesPolicyTest.php::test_an_unlisted_product_is_sold_on_its_own' );
	}

	public function test_only_staff_can_open_the_page_of_a_component(): void {
		foreach ( array( 'guest', 'customer', 'manager' ) as $login ) {
			$visitor = $this->visitor( $login );
			$status  = 'manager' === $login ? 200 : 404;

			$page = $visitor->get( '/product/sleeve-blk/' );
			$this->assertSame( $status, $page->status, $login );
			$this->assertSame( 200, $visitor->get( '/product/adapter/' )->status, $login );

			if ( 200 === $status ) {
				$this->assertStringContainsString( 'This product is not sold on its own.', $page->body );
				$this->assertStringNotContainsString( 'name="add-to-cart"', $page->body );
				$this->assertStringNotContainsString( 'value="601"', $page->body );
				continue;
			}

			$this->assertStringNotContainsString( 'Sleeve Blk', $page->body );

			// WordPress corrects many wrong addresses, and its answer would name the product.
			foreach ( array( '/?p=601', '/?product=sleeve-blk', '/product/sleeve-bl/', '/sleeve-blk/', '/?post_type=product&p=601' ) as $path ) {
				$answer = $visitor->get( $path );
				$this->assertSame( 404, $answer->status, "$path as $login" );
				$this->assertArrayNotHasKey( 'location', $answer->headers );
			}
		}
	}

	/** Search, shop, feed and sitemap as documents, with a neighbor that has to stay. */
	public function test_the_public_does_not_read_about_a_component(): void {
		foreach ( self::SHOPPERS as $login ) {
			$visitor = $this->visitor( $login );

			foreach ( array( '/shop/', '/?s=sleeve&post_type=product', '/shop/feed/', '/?s=blk&feed=rss2', '/wp-sitemap-posts-product-1.xml' ) as $path ) {
				$answer = $visitor->get( $path );
				$this->assertDoesNotMatchRegularExpression( '/sleeve[ -]blk/i', $answer->body, "$path as $login" );
			}

			$this->assertStringContainsString( '/product/adapter/', $visitor->get( '/wp-sitemap-posts-product-1.xml' )->body );
			$this->assertStringContainsString( 'Adapter', $visitor->get( '/shop/' )->body );
		}
	}

	/** WP-CLI has no user, and its scripts keep stock and prices of components. */
	public function test_wp_cli_sees_the_whole_catalog(): void {
		$this->assertSame( array( true, true ), Worker::run( 'find_product_in_wp_cli', array( 601 ) ) );
	}

	public function test_a_shopper_list_takes_no_component(): void {
		wp_cache_flush();
		update_option( 'woocommerce_product_wishlist_enabled', 'yes' );
		$customer = $this->visitor( 'customer' );
		$add      = static fn( int $id ): Response => $customer->store( 'POST', 'shopper-lists/wishlist/items', array( 'product_id' => $id ) );

		$refused = $add( 601 );
		$this->assertSame( array( 403, 'cwchoice_component_only' ), array( $refused->status, $refused->json()['code'] ) );
		$this->assertSame( 201, $add( 300 )->status );

		// One that was kept before the merchant closed it stays, without a way to its page.
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );
		$kept = $customer->store( 'GET', 'shopper-lists/wishlist/items' );
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'both' ) ) );
		$this->assertStringContainsString( 'Adapter', $kept->body );
		$this->assertStringNotContainsString( 'product\/adapter', $kept->body );
		wp_cache_flush();
		delete_option( 'woocommerce_product_wishlist_enabled' );
	}

	/**
	 * S10 between processes: another customer buys the last sleeves while the build waits in the cart.
	 */
	public function test_the_next_request_knows_the_stock_and_the_policy(): void {
		$shopper = $this->shopper();
		$this->add_cable( $shopper );
		$orders = count( $this->placed_orders() );
		$this->assertSame( array(), $this->issues( $shopper ) );

		$this->patch_catalog( array( 601 => array( 'stock' => 1 ) ) );
		$this->assertSame( array( 601 => 'insufficient_stock' ), array_column( $this->issues( $shopper ), 'error', 'owner' ) );
		$this->assertSame( 409, $this->pay( $shopper )->status );

		$this->patch_catalog(
			array(
				601 => array(
					'stock'     => 5,
					'salesMode' => 'disabled',
				),
			)
		);
		$this->assertSame( array( 'not_a_component' ), array_column( $this->issues( $shopper ), 'error' ) );
		$this->assertSame( 409, $this->pay( $shopper )->status );
		$this->assertCount( $orders, $this->placed_orders() );

		$this->patch_catalog( array( 601 => array( 'salesMode' => 'both' ) ) );
		$this->assertSame( array(), $this->issues( $shopper ) );
		$this->assertSame( 200, $this->shopper()->get( '/wp-json/wc/store/v1/products/601' )->status, 'Now it is also sold alone' );

		$this->patch_catalog( array( 601 => array( 'salesMode' => 'component_only' ) ) );
		$this->assertSame( 404, $this->shopper()->get( '/wp-json/wc/store/v1/products/601' )->status );
		$this->assertSame( 200, $this->pay( $shopper )->status );
		$this->assertCount( $orders + 1, $this->placed_orders() );
	}

	private function visitor( string $login ): Shopper {
		$visitor = $this->shopper();

		if ( 'guest' !== $login ) {
			$visitor->log_in( $login );
			$this->assertNotSame( array(), preg_grep( '/^wordpress_logged_in_/', $visitor->cookies() ) );

			// The cart of a user is the same in every browser.
			$visitor->store( 'DELETE', 'cart/items' );
		}

		return $visitor;
	}

	/** An older order has the product alone. Its customer finds a button to repeat it, a guest can only guess the address. */
	private function order_again( Shopper $shopper, string $login, int $product_id ): void {
		wp_cache_flush();
		$order = wc_create_order( array( 'customer_id' => 'guest' === $login ? 0 : (int) username_exists( $login ) ) );
		$order->add_product( wc_get_product( $product_id ), 1 );
		$order->set_created_via( 'admin' );
		$order->set_status( 'completed' );
		$order->save();

		if ( 'guest' === $login ) {
			$shopper->get( '/cart/?order_again=' . $order->get_id() . '&_wpnonce=none' );
		} else {
			$page = $shopper->get( "/my-account/view-order/{$order->get_id()}/" );
			$this->assertSame( 1, preg_match( '/href="http:\/\/shop\.test([^"]*order_again=[^"]*)"/', $page->body, $link ), $page->body );
			$shopper->get( html_entity_decode( $link[1] ) );
			$this->assert_refused( $shopper );
		}

		wp_cache_flush();
		$order->delete( true );
	}

	/** The next page says why. */
	private function assert_refused( Shopper $shopper ): void {
		$this->assertStringContainsString( self::REFUSAL, $shopper->get( '/classic-cart/' )->body );
	}

	private function add_cable( Shopper $shopper ): void {
		$quote = Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . Selections::cable() . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0]->json();
		$added = $shopper->store(
			'POST',
			'cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => array(
					'op'               => 'add',
					'requestId'        => 'request-add',
					'selection'        => Selections::cable(),
					'quoteFingerprint' => $quote['quoteFingerprint'],
				),
			)
		);
		$this->assertSame( 200, $added->status, $added->body );
	}

	/**
	 * What keeps the only group in the cart from being paid for.
	 *
	 * @phpstan-impure
	 * @return list<array<string, mixed>>
	 */
	private function issues( Shopper $shopper ): array {
		$groups = $shopper->store( 'GET', 'cart' )->json()['extensions']['casoware-custom-choices']['groups'];
		$this->assertCount( 1, $groups );

		return $groups[0]['issues'];
	}

	private function pay( Shopper $shopper ): Response {
		return $shopper->store(
			'POST',
			'checkout',
			array(
				'billing_address'  => self::ADDRESS + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => self::ADDRESS,
				'payment_method'   => 'cod',
			)
		);
	}

	/**
	 * @return list<int> Products in the cart.
	 */
	private function items( Shopper $shopper ): array {
		return array_column( $shopper->store( 'GET', 'cart' )->json()['items'], 'id' );
	}
}
