<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use WC_AJAX;
use WC_Order_Item_Product;

/** Nothing that staff does sells a kit without its parts, or tears it apart without a word. */
final class IncompleteKitTest extends StoreTestCase {
	use PlacesOrders;

	public function test_a_paused_kit_is_not_sold_without_its_parts(): void {
		$stored = DefinitionStore::publish( 'kit@2' );
		$stored = DefinitionStore::open()->pause( $stored->key, $stored->lock_version );
		$this->assertSame( array( 409, 'cwchoice_on_hold' ), $this->add_kit() );

		$stored = DefinitionStore::open()->trash( $stored->key, $stored->lock_version );
		$this->assertSame( array( 409, 'cwchoice_on_hold' ), $this->add_kit() );

		// Nobody is locked in: without the product as a target, the next revision sells it plain.
		$targets = (object) array(
			'include' => array( (object) array( 'productId' => 500 ) ),
			'exclude' => array(),
		);
		$stored  = DefinitionStore::open()->restore( $stored->key, $stored->lock_version );
		$stored  = DefinitionStore::open()->save_draft(
			$stored->key,
			$stored->lock_version,
			$stored->title,
			DefinitionStore::fixture(
				'kit@2',
				array(
					'revision' => 3,
					'targets'  => $targets,
				)
			)
		);
		DefinitionStore::open()->publish( $stored->key, $stored->lock_version, 2 );
		$this->assertSame( array( 201, null ), $this->add_kit() );
	}

	public function test_staff_cannot_add_a_kit_without_its_parts_and_an_import_gets_one_note(): void {
		DefinitionStore::publish( 'kit@2' );
		$this->act_as( 'manager' );

		$order  = wc_create_order();
		$answer = $this->ajax(
			'add_order_item',
			array(
				'order_id' => $order->get_id(),
				'data'     => array(
					array(
						'id'  => 400,
						'qty' => 1,
					),
				),
			)
		);
		$this->assertFalse( $answer['success'] );
		$this->assertStringContainsString( '"Kit" was not added', $answer['data']['error'] );
		$this->assertSame( array(), wc_get_order( $order->get_id() )->get_items() );

		$placed = $this->rest( 'POST', '/wc/v3/orders', array( 'line_items' => array( array( 'product_id' => 400 ), array( 'product_id' => 500 ) ) ) );
		$this->assertSame( 201, $placed->get_status() );
		$id = $placed->get_data()['id'];
		$this->rest( 'PUT', "/wc/v3/orders/$id", array( 'status' => 'processing' ) );
		$this->rest(
			'PUT',
			"/wc/v3/orders/$id",
			array(
				'line_items' => array(
					array(
						'id'       => $placed->get_data()['line_items'][0]['id'],
						'quantity' => 2,
					),
				),
			)
		);
		$this->assertCount( 1, self::notes( $id, 'without its parts' ) );
		$marks = static fn( int $id ): array => array_values( array_map( static fn( object $item ): string => (string) $item->get_meta( '_cwchoice_lacks_parts' ), wc_get_order( $id )->get_items() ) );
		$this->assertSame( array( 'yes', '' ), $marks( $id ) );

		// Other code stores the item alone. The end of the request finds it, once.
		$order->add_product( wc_get_product( 400 ), 1 );
		self::end_request();
		self::end_request();
		$this->assertCount( 1, self::notes( $order->get_id(), 'without its parts' ) );
		$this->assertSame( array( 'yes' ), $marks( $order->get_id() ) );
	}

	public function test_the_lines_of_a_kit_are_changed_and_deleted_together(): void {
		DefinitionStore::publish( 'kit@2' );
		$group = LiveCart::add( self::kit() )->id;
		$this->next_request();
		$order = $this->place( 'classic checkout' );
		$items = ( new SnapshotRepository() )->items( $order )[ $group ];
		$this->assertSame( array( 2, 2 ), array( self::stock( 200 ), self::stock( 400 ) ) );
		$this->act_as( 'manager' );
		$order->update_status( 'on-hold' );

		foreach ( array( 'host', 'left' ) as $path ) {
			$line   = $items[ $path ]->get_id();
			$answer = $this->ajax(
				'save_order_items',
				array(
					'order_id' => $order->get_id(),
					'items'    => http_build_query(
						array(
							'order_item_id'  => array( $line ),
							'order_item_qty' => array( $line => 2 ),
							'line_total'     => array( $line => '50' ),
						)
					),
				)
			);
			$this->assertStringContainsString( 'The quantity was not changed', $answer['data']['error'] );
		}

		// Whoever changes it from elsewhere leaves one note for the same state.
		$change = array(
			'line_items' => array(
				array(
					'id'       => $items['host']->get_id(),
					'quantity' => 2,
				),
			),
		);
		$this->rest( 'PUT', "/wc/v3/orders/{$order->get_id()}", $change );
		$this->rest( 'PUT', "/wc/v3/orders/{$order->get_id()}", $change );
		$this->assertCount( 1, self::notes( $order->get_id(), 'do not fit together' ) );
		$change['line_items'][0]['quantity'] = 1;
		$this->rest( 'PUT', "/wc/v3/orders/{$order->get_id()}", $change );

		// Another product in the same line, stored without the order.
		foreach ( array( 202, 201 ) as $variation_id ) {
			$line = new WC_Order_Item_Product( $items['left']->get_id() );
			$line->set_variation_id( $variation_id );
			$line->save();
			self::end_request();
		}

		$this->assertCount( 2, self::notes( $order->get_id(), 'do not fit together' ) );
		$this->assertCount( 1, self::notes( $order->get_id(), 'in place of Ends - Left' ) );

		$this->ajax(
			'remove_order_item',
			array(
				'order_id'       => $order->get_id(),
				'order_item_ids' => array( $items['host']->get_id() ),
			)
		);
		$this->assertSame( array(), wc_get_order( $order->get_id() )->get_items() );
		$this->assertSame( array( 4, 3 ), array( self::stock( 200 ), self::stock( 400 ) ) );
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assertSame( array( 4, 3 ), array( self::stock( 200 ), self::stock( 400 ) ), 'Returned once.' );
	}

	private static function kit(): string {
		$end = static fn( string $path, int $id ): array => array(
			'path'        => $path,
			'productId'   => 200,
			'variationId' => $id,
			'attributes'  => array( 'pa_end' => $path ),
			'units'       => 1,
		);

		return (string) wp_json_encode(
			array(
				'hostId'             => 400,
				'quantity'           => 1,
				'definitionRevision' => 'kit@2',
				'answers'            => (object) array(),
				'choices'            => array( $end( 'left', 201 ), $end( 'right', 202 ) ),
			)
		);
	}

	/**
	 * @phpstan-impure
	 * @return array{int, string|null} Status and code of the answer.
	 */
	private function add_kit(): array {
		$this->next_request();
		$answer = $this->rest(
			'POST',
			'/wc/store/v1/cart/add-item',
			array(
				'id'       => 400,
				'quantity' => 1,
			)
		);

		return array( $answer->get_status(), $answer->get_data()['code'] ?? null );
	}

	/**
	 * What the order screen of WooCommerce sends.
	 *
	 * @param array<string, mixed> $fields
	 * @return array<string, mixed>
	 */
	private function ajax( string $action, array $fields ): array {
		$_POST    = $fields + array( 'security' => wp_create_nonce( 'order-item' ) );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification

		if ( false === has_action( "wp_ajax_woocommerce_$action" ) || ! has_action( "wp_ajax_woocommerce_$action", array( WC_AJAX::class, $action ) ) ) {
			add_action( "wp_ajax_woocommerce_$action", array( WC_AJAX::class, $action ) );
		}

		add_filter( 'wp_doing_ajax', '__return_true' );
		$answer = $this->capture( static fn() => do_action( "wp_ajax_woocommerce_$action" ) );
		remove_filter( 'wp_doing_ajax', '__return_true' );
		$this->next_request();

		return json_decode( $answer['output'], true, 512, JSON_THROW_ON_ERROR );
	}

	/** Without what WordPress does then with the output. */
	private static function end_request(): void {
		foreach ( $GLOBALS['wp_filter']['shutdown']->callbacks[4] as $callback ) {
			( $callback['function'] )();
		}
	}

	private static function stock( int $id ): int {
		wp_cache_flush();

		return (int) wc_get_product( $id )->get_stock_quantity();
	}

	/**
	 * @return list<string>
	 */
	private static function notes( int $id, string $text ): array {
		return array_values( array_filter( array_map( static fn( object $note ): string => $note->content, wc_get_order_notes( array( 'order_id' => $id ) ) ), static fn( string $note ): bool => str_contains( $note, $text ) ) );
	}
}
