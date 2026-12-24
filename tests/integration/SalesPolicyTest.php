<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\Group;
use WC_AJAX;
use WC_Product;
use WP_REST_Response;

/** Where a component can be bought, by whom, and what the button of a product in a list does. */
#[Group( 'Q05a' )]
final class SalesPolicyTest extends StoreTestCase {
	/** One product record and one stock for every host. */
	public function test_a_component_sells_through_its_two_hosts_and_through_no_other(): void {
		DefinitionStore::publish( 'cable@7' );
		$nodes = Vectors::copy( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}->nodes );
		DefinitionStore::publish(
			'cable@7',
			array(
				'id'      => 'protected-guide',
				'targets' => array(
					'include' => array( array( 'productId' => 500 ) ),
					'exclude' => array(),
				),
				'nodes'   => array( $nodes[1] ),
			)
		);
		$guide = array(
			'hostId'             => 500,
			'quantity'           => 2,
			'definitionRevision' => 'protected-guide@7',
			'answers'            => array( 'sleeve' => true ),
			'choices'            => array(),
		);

		LiveCart::add( Selections::cable() );
		$this->next_request();
		LiveCart::add( (string) wp_json_encode( $guide ), 'request-guide' );
		$this->next_request();
		$this->assertCount( 2, LiveCart::groups()->groups() );
		$this->assertSame( 4, array_sum( array_map( static fn( array $row ): int => 601 === $row['product_id'] ? $row['quantity'] : 0, WC()->cart->get_cart() ) ) );

		// Five are in stock, whichever host asks.
		$this->assertSame( array( 409, 'cwchoice_insufficient_stock' ), $this->answer( $this->add( array( 'quantity' => 2 ) + $guide ) ) );

		// Another product has no such choice, whatever a client says.
		foreach ( array( '', 'protected-guide@7', 'cable@7' ) as $revision ) {
			$answer = $this->add(
				array(
					'hostId'             => 300,
					'definitionRevision' => $revision,
				) + $guide
			);
			$this->assertGreaterThanOrEqual( 400, $answer->get_status() );
		}

		$this->assertSame( array( 403, 'cwchoice_component_only' ), $this->answer( $this->rest( 'POST', '/wc/store/v1/cart/add-item', array( 'id' => 601, 'quantity' => 1 ) ) ), 'Nor beside a host that is in the cart' ); // phpcs:ignore WordPress.Arrays -- Short.
		$this->next_request();
		$this->assertCount( 2, LiveCart::groups()->groups() );
	}

	/** The order editor is no way around the policy. A build of an order stays as it is. */
	public function test_staff_cannot_add_a_component_to_an_order_by_hand(): void {
		$order = wc_create_order();
		$order->save();
		wp_set_current_user( (int) username_exists( 'manager' ) );

		$this->assertFalse( $this->add_to_order( $order->get_id(), 601 ) );
		$this->assertSame( array(), wc_get_order( $order->get_id() )->get_items() );
		$this->assertTrue( $this->add_to_order( $order->get_id(), 300 ) );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_items() );
	}

	/** A required choice leads to the page of the product. */
	public function test_the_button_of_a_product_with_a_required_choice(): void {
		$native = $this->button( 500 );
		$this->assertSame( array( true, true, false ), array( $native['ajax'], $native['adds'], $native['options'] ) );
		DefinitionStore::publish( 'guided@3' );
		wp_cache_flush();

		$expected = array(
			'text'        => 'Configure',
			'description' => 'Configure &ldquo;Guide&rdquo;',
			'ajax'        => false,
			'adds'        => false,
			'options'     => true,
		);
		$this->assertSame( $expected, $this->button( 500 ) );

		$html = do_shortcode( '[products ids="500"]' );
		$this->assertStringContainsString( '>Configure</a>', $html );
		$this->assertStringNotContainsString( 'add-to-cart=500', $html );
		$this->assertStringNotContainsString( 'ajax_add_to_cart', $html );

		$listed = $this->rest( 'GET', '/wc/store/v1/products/500' )->get_data();
		$this->assertSame( array( 'Configure', get_permalink( 500 ), true ), array( $listed['add_to_cart']->text ?? $listed['add_to_cart']['text'], $listed['add_to_cart']->url ?? $listed['add_to_cart']['url'], $listed['has_options'] ) );

		// What cannot be bought keeps the button of WooCommerce.
		$this->patch_catalog( array( 500 => array( 'status' => 'outofstock', 'stock' => 0 ) ) ); // phpcs:ignore WordPress.Arrays -- Short.
		$this->assertSame( 'Read more', $this->button( 500 )['text'] );
	}

	/** Optional choices do not stand in the way of a quick purchase. */
	public function test_the_button_of_a_product_with_only_optional_choices(): void {
		$before = $this->button( 500 );
		$nodes  = Vectors::copy( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}->nodes );
		DefinitionStore::publish(
			'cable@7',
			array(
				'targets' => array(
					'include' => array( array( 'productId' => 500 ) ),
					'exclude' => array(),
				),
				'nodes'   => array( $nodes[1] ),
			)
		);
		wp_cache_flush();

		$this->assertSame( $before, $this->button( 500 ) );
		$this->assertIsString( WC()->cart->add_to_cart( 500 ) );
	}

	/** Staff can still see a component in a list. Its button must not promise a purchase. */
	public function test_the_button_of_a_component(): void {
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$button = $this->button( 601 );

		$this->assertSame( array( 'Not sold separately', false, false ), array( $button['text'], $button['ajax'], $button['adds'] ) );
	}

	/**
	 * @return array{text: string, description: string, ajax: bool, adds: bool, options: bool}
	 */
	private function button( int $id ): array {
		$product = wc_get_product( $id );
		$this->assertInstanceOf( WC_Product::class, $product );

		return array(
			'text'        => $product->add_to_cart_text(),
			'description' => $product->add_to_cart_description(),
			'ajax'        => $product->supports( 'ajax_add_to_cart' ),
			'adds'        => str_contains( $product->add_to_cart_url(), 'add-to-cart=' ),
			'options'     => $product->has_options(),
		);
	}

	/**
	 * @param array<string, mixed> $selection
	 */
	private function add( array $selection ): WP_REST_Response {
		return $this->rest(
			'POST',
			'/wc/store/v1/cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => array(
					'op'               => 'add',
					'requestId'        => wp_generate_uuid4(),
					'selection'        => (string) wp_json_encode( $selection ),
					'quoteFingerprint' => str_repeat( '0', 64 ),
				),
			)
		);
	}

	/**
	 * @return array{int, string}
	 */
	private function answer( WP_REST_Response $response ): array {
		return array( $response->get_status(), (string) ( $response->get_data()['code'] ?? '' ) );
	}

	/** The button "Add product(s)" of the order editor. */
	private function add_to_order( int $order_id, int $product_id ): bool {
		$_POST    = array(
			'order_id' => $order_id,
			'data'     => array(
				array(
					'id'  => $product_id,
					'qty' => 1,
				),
			),
			'security' => wp_create_nonce( 'order-item' ),
		);
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification -- Set above.
		add_filter( 'wp_doing_ajax', '__return_true' );
		$answer = $this->capture( static fn() => WC_AJAX::add_order_item() );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		return json_decode( $answer['output'], true, 512, JSON_THROW_ON_ERROR )['success'];
	}
}
