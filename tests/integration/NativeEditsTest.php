<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use WC_Form_Handler;

/** The controls that WooCommerce has for a row, on the classic cart page and in the Store API, for rows of a group. */
final class NativeEditsTest extends StoreTestCase {
	private Group $group;

	/** @var list<string> What the cart page told after the last request. */
	private array $said = array();

	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
		WC()->cart->add_to_cart( 300, 1 );
		$this->group = LiveCart::add( Selections::cable() );
		$this->next_request();
	}

	public function test_the_quantity_of_the_host_is_the_quantity_of_the_group(): void {
		$this->update_classic_cart( array( 'host' => 3 ) );
		$this->assert_three();

		$this->store_api( 'update-item', 'host', array( 'quantity' => 2 ) );
		$this->store_api( 'update-item', 'host', array( 'quantity' => 3 ) );
		$this->assert_three( 4 );
	}

	/** The form also sends the quantities of the children, as they were. */
	public function test_an_update_of_the_classic_cart_with_several_changes_applies_all(): void {
		$this->update_classic_cart( array( 'host' => 3 ), 4 );
		$this->assert_three();
		$this->assertSame( 4, LiveCart::retail()[300] );
		$this->next_request();
		$this->assertSame( 4, LiveCart::retail()[300] );
	}

	public function test_a_quantity_that_is_not_possible_changes_nothing(): void {
		$rows = LiveCart::rows();
		$this->update_classic_cart( array( 'host' => 6 ) );
		$this->assertSame( $rows, LiveCart::rows() );
		$this->assertCount( 1, wc_get_notices( 'error' ) );
		$this->next_request();
		wc_clear_notices();
		$this->assertSame( $rows, LiveCart::rows() );

		$response = $this->store_api( 'update-item', 'host', array( 'quantity' => 6 ), 409 );
		$this->assertSame( 'cwchoice_insufficient_stock', $response['code'] );
		$this->assertSame( array( 'insufficient_stock', 601, 5 ), array( $response['data']['issues'][0]['error'], $response['data']['issues'][0]['owner'], $response['data']['issues'][0]['remaining'] ) );
		$this->assertSame( $rows, LiveCart::rows() );
		$this->next_request();
		$this->assertSame( $rows, LiveCart::rows() );
	}

	public function test_the_quantity_of_a_child_cannot_change(): void {
		$rows = LiveCart::rows();
		$this->update_classic_cart( array( 'sleeve' => 1 ) );
		$this->assertCount( 1, wc_get_notices( 'error' ) );
		$this->assertSame( $rows, LiveCart::rows() );

		$this->assertSame( 'cwchoice_linked_item', $this->store_api( 'update-item', 'sleeve', array( 'quantity' => 1 ), 409 )['code'] );
		$this->assertSame( $rows, LiveCart::rows() );
	}

	public function test_a_linked_child_is_put_back(): void {
		$rows  = LiveCart::rows();
		$total = WC()->cart->get_total( 'edit' );
		$this->remove_from_classic_cart( 'sleeve' );
		$this->assertSame( array( 'This item belongs to a configured product and cannot be bought or changed on its own.' ), array_values( array_filter( array_column( wc_get_notices( 'error' ), 'notice' ) ) ) );
		$this->assertSame( array(), $this->said, 'Nothing was removed, so there is nothing to undo' );
		$this->assertSame( array( $rows, $total ), array( LiveCart::rows(), WC()->cart->get_total( 'edit' ) ) );
		$this->assertSame( array(), WC()->cart->get_removed_cart_contents() );
		$this->next_request();
		$this->assertSame( $rows, LiveCart::rows() );

		$this->assertSame( 'cwchoice_linked_item', $this->store_api( 'remove-item', 'sleeve', array(), 409 )['code'] );
		$this->assertSame( $rows, LiveCart::rows() );
		$this->next_request();
		$this->assertSame( $rows, LiveCart::rows() );
	}

	/** Without the adapter the host loses its discount. The undo link of WooCommerce brings both back. */
	public function test_an_optional_offer_can_go_alone_and_come_back(): void {
		$rows = LiveCart::rows();
		$key  = LiveCart::key( $this->group->id, 'offer' );
		$this->remove_from_classic_cart( 'offer' );
		$this->assertStringContainsString( 'Undo?', implode( $this->said ) );
		$this->next_request();

		$this->assertSame( array( 8000, 1800, 600, 500 ), array_column( LiveCart::rows()[ $this->group->id ], 3 ) );
		$this->assertSame( 1, LiveCart::retail()[300] );

		$this->undo_on_classic_cart( $key );
		$this->next_request();
		$this->assertSame( $rows, LiveCart::rows() );

		$this->store_api( 'remove-item', 'offer' );
		$this->assertSame( array( 8000, 1800, 600, 500 ), array_column( LiveCart::rows()[ $this->group->id ], 3 ) );
	}

	public function test_the_host_takes_its_group_along_and_brings_it_back(): void {
		$rows = LiveCart::rows();
		$key  = LiveCart::key( $this->group->id, 'host' );
		$this->remove_from_classic_cart( 'host' );

		$this->assertSame( array( 300 => 1 ), LiveCart::retail() );
		$this->assertSame( array(), LiveCart::rows() );
		$this->assertSame( array( $key ), array_keys( WC()->cart->get_removed_cart_contents() ) );
		$this->assertSame( 1800, LiveCart::minor( WC()->cart->get_subtotal() ) );
		$this->next_request();
		$this->assertSame( array(), LiveCart::rows() );

		$this->undo_on_classic_cart( $key );
		$this->assertSame( array( 'It is back in your cart.' ), $this->said );
		$this->next_request();
		$this->assertSame( $rows, LiveCart::rows() );
		$this->assertSame( 12120 + 1800, LiveCart::minor( WC()->cart->get_subtotal() ) );

		$this->store_api( 'remove-item', 'host' );
		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_a_quantity_of_zero_removes_the_group(): void {
		$this->update_classic_cart(
			array(
				'host'   => 0,
				'sleeve' => 5,
			)
		);
		$this->next_request();

		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_an_undo_that_is_not_possible_restores_no_single_row(): void {
		$key = LiveCart::key( $this->group->id, 'host' );
		$this->remove_from_classic_cart( 'host' );
		$this->patch_catalog( array( 601 => array( 'stock' => 1 ) ) );
		$this->next_request();
		$this->undo_on_classic_cart( $key );

		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertCount( 1, wc_get_notices( 'error' ) );
		$this->assertSame( array(), $this->said );
	}

	/** What is left without a host is a dead end for the shopper, so any of its rows takes the rest along. */
	public function test_a_row_without_a_host_takes_the_rest_along(): void {
		$cart = WC()->cart->get_cart();
		unset( $cart[ LiveCart::key( $this->group->id, 'host' ) ] );
		WC()->cart->set_cart_contents( $cart );
		WC()->cart->calculate_totals();
		$this->next_request();
		$this->remove_from_classic_cart( 'sleeve' );

		$this->assertCount( 1, WC()->cart->get_cart() );
	}

	public function test_an_emptied_cart_has_no_group(): void {
		WC()->cart->empty_cart();
		$this->next_request();

		$this->assertSame( array(), LiveCart::groups()->groups() );
	}

	private function assert_three( int $version = 2 ): void {
		$this->next_request();
		$this->assertSame(
			array(
				array( 'host', 101, 3, 11400 ),
				array( 'length', 600, 3, 2700 ),
				array( 'sleeve', 601, 3, 900 ),
				array( 'setup', 602, 1, 500 ),
				array( 'offer', 300, 1, 1620 ),
			),
			LiveCart::rows()[ $this->group->id ]
		);
		$this->assertSame( $version, LiveCart::groups()->groups()[ $this->group->id ]->version );
		$this->assertSame( array(), wc_get_notices( 'error' ) );
	}

	/**
	 * Submit the form of the cart page.
	 *
	 * @param array<string, int> $changes Quantity by path.
	 */
	private function update_classic_cart( array $changes, ?int $retail = null ): void {
		$fields = array();

		foreach ( WC()->cart->get_cart() as $key => $row ) {
			$path                  = $row['cwchoice']['path'] ?? null;
			$fields[ $key ]['qty'] = (string) ( null === $path ? $retail ?? $row['quantity'] : $changes[ $path ] ?? $row['quantity'] );
		}

		$this->submit(
			array(
				'cart'                   => $fields,
				'update_cart'            => 'Update cart',
				'woocommerce-cart-nonce' => wp_create_nonce( 'woocommerce-cart' ),
			),
			'POST'
		);
	}

	private function remove_from_classic_cart( string $path ): void {
		$this->submit( array( 'remove_item' => LiveCart::key( $this->group->id, $path ) ) );
	}

	private function undo_on_classic_cart( string $key ): void {
		$this->submit( array( 'undo_item' => $key ) );
	}

	/**
	 * @param array<string, mixed> $fields
	 */
	private function submit( array $fields, string $method = 'GET' ): void {
		$fields                   += array( '_wpnonce' => wp_create_nonce( 'woocommerce-cart' ) );
		$_REQUEST                  = $fields;
		$GLOBALS[ "_$method" ]     = $fields;
		$_SERVER['REQUEST_METHOD'] = $method;

		$this->capture( static fn() => WC_Form_Handler::update_cart_action() );

		$_REQUEST                  = array();
		$_GET                      = array();
		$_POST                     = array();
		$_SERVER['REQUEST_METHOD'] = 'GET';
		$this->said                = array_column( wc_get_notices( 'success' ), 'notice' );
		wc_set_notices( array_diff_key( wc_get_notices(), array( 'success' => true ) ) );
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function store_api( string $route, string $path, array $body = array(), int $status = 200 ): array {
		$response = $this->rest( 'POST', "/wc/store/v1/cart/$route", array( 'key' => LiveCart::key( $this->group->id, $path ) ) + $body );
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return (array) $response->get_data();
	}
}
