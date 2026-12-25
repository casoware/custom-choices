<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\PickList;
use Casoware\CustomChoices\Fulfillment\PickOrders;
use Casoware\CustomChoices\Fulfillment\WorkOrderChange;
use Casoware\CustomChoices\Fulfillment\WorkOrderEvents;
use Casoware\CustomChoices\Fulfillment\WorkOrders;
use Casoware\CustomChoices\Order\ItemMeta;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use WC_Order;
use WC_Order_Item_Product;

use function Casoware\CustomChoices\Tests\Doubles\run_actions;

/** The number that tells the workshop whether the sheet it holds is still the right one, and who may read it as data. */
final class WorkOrderTest extends StoreTestCase {
	use PlacesOrders;

	public function test_a_revision_counts_what_changes_the_work_and_nothing_else(): void {
		$events = new WorkOrderEvents( new WorkOrders( new PickList( new SnapshotRepository() ), new Leases() ) );
		remove_all_actions( WorkOrderEvents::DELIVER );
		$events->register();
		$told = array();
		add_action(
			WorkOrderEvents::EVENT,
			static function ( array $event ) use ( &$told ): void {
				$told[ $event['event_id'] ][] = array( $event['revision'], $event['event_type'], cwchoice_get_work_order( $event['order_id'] )['revision'] );
			}
		);

		$order = $this->cable_and_adapters();
		$events->check();
		$this->assertSame( array( 1, array() ), $this->revision( $order ) );

		// A payment that is repeated: WooCommerce creates the items again.
		$order = wc_get_order( $order->get_id() );

		foreach ( $order->get_items() as $item ) {
			$again = new WC_Order_Item_Product();
			$again->set_props( array_diff_key( $item->get_data(), array_flip( array( 'id', 'order_id', 'meta_data' ) ) ) );

			foreach ( $item->get_meta_data() as $meta ) {
				$again->add_meta_data( $meta->key, $meta->value );
			}

			$order->remove_item( $item->get_id() );
			$order->add_item( $again );
		}

		$order->save();
		$order->update_status( 'on-hold' );
		$order->update_status( 'processing' );
		$order->payment_complete();
		$order->set_billing_first_name( 'Kim' );
		$order->save();
		$events->check();
		$events->check();

		// The catalog is not the order.
		$adapter = wc_get_product( 300 );
		$adapter->set_sku( 'ADAPTER-NEW' );
		$adapter->save();
		$this->refund( $order, 0, '1.00' );
		$events->check();
		$this->assertSame( array( 1, array() ), $this->revision( $order ) );

		$this->refund( $order, 1, '18.00' );
		$events->check();
		$first = array( 2 => array( array( '', 'ADAPTER-NEW', 3, 2 ) ) );
		$this->assertSame( array( 2, $first ), $this->revision( $order ) );

		// Staff take the sleeve out. Whoever prints before the request has ended sees it, and it still counts once.
		$order = wc_get_order( $order->get_id() );

		foreach ( $order->get_items() as $item ) {
			if ( 'sleeve' === ItemMeta::of( $item )?->path ) {
				$order->remove_item( $item->get_id() );
			}
		}

		$order->save();
		$second = array( 3 => array( array( 'sleeve', 'SLEEVE-BLK', 2, 0 ) ) ) + $first;
		$this->assertSame( array( 3, $second ), $this->revision( $order ) );
		$events->check();
		$this->assertSame( array( 3, $second ), $this->revision( $order ) );

		$this->assertGreaterThan( 0, run_actions() );
		$this->assertSame( array( array( array( 1, 'created', 3 ) ), array( array( 2, 'corrected', 3 ) ), array( array( 3, 'corrected', 3 ) ) ), array_values( $told ) );
	}

	public function test_only_who_may_edit_the_order_gets_the_work_order(): void {
		$order = $this->cable_and_adapters();
		$path  = "/casoware-custom-choices/v1/orders/{$order->get_id()}/builds";
		add_role(
			'packer',
			'Packer',
			array(
				'read'             => true,
				'cwchoice_fulfill' => true,
			)
		);
		wp_insert_user(
			array(
				'user_login' => 'packer',
				'user_pass'  => 'packer',
				'user_email' => 'packer@shop.test',
				'role'       => 'packer',
			)
		);

		foreach ( array(
			array( null, 401 ),
			array( 'customer', 403 ),
			array( 'packer', 403 ),
		) as list( $login, $status ) ) {
			$this->act_as( $login );
			$answer = $this->rest( 'GET', $path );
			$this->assertSame( $status, $answer->get_status() );
			$this->assertStringNotContainsString( 'CAB-BLK', (string) wp_json_encode( $answer->get_data() ) );
			$this->assertSame( $status, $this->rest( 'GET', '/casoware-custom-choices/v1/orders/999999/builds' )->get_status(), 'Nobody else learns which orders there are' );
			$this->assertNull( cwchoice_get_work_order( $order->get_id() ) );
		}

		$this->act_as( 'manager' );
		$answer = $this->rest( 'GET', $path );
		$data   = $answer->get_data();
		$this->assertSame( array( 200, 1, 'CAB-BLK', 2 ), array( $answer->get_status(), $data['revision'], $data['builds'][0]['parts'][0]['sku'], $data['builds'][0]['units'] ) );
		$this->assertStringNotContainsString( 'Example', (string) wp_json_encode( $data ), 'Nothing about the customer' );
		$this->assertSame( 404, $this->rest( 'GET', '/casoware-custom-choices/v1/orders/999999/builds' )->get_status() );

		$order->update_status( 'on-hold' );
		$this->assertSame( 409, $this->rest( 'GET', $path )->get_status() );
	}

	/** Two cables with a sleeve and an adapter, and three adapters. */
	private function cable_and_adapters(): WC_Order {
		DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		WC()->cart->add_to_cart( 300, 3 );
		$this->next_request();

		return $this->place( 'Store API' );
	}

	/**
	 * What somebody who prints the order now reads.
	 *
	 * @return array{int|null, array<int, list<array{string, string, int|float, int|float}>>}
	 */
	private function revision( WC_Order $order ): array {
		wp_cache_flush();
		$sheets = iterator_to_array( ( new PickOrders( new WorkOrders( new PickList( new SnapshotRepository() ), new Leases() ) ) )->sheets( array( $order->get_id() ) ), false );
		$this->assertInstanceOf( OrderSheet::class, $sheets[0] );

		return array( $sheets[0]->revision, array_map( static fn( array $changes ): array => array_map( static fn( WorkOrderChange $change ): array => array( $change->path, $change->sku, $change->from, $change->to ), $changes ), $sheets[0]->changes ) );
	}

	/** Of the adapters that are an item of their own. */
	private function refund( WC_Order $order, int $units, string $amount ): void {
		$items  = array_filter( wc_get_order( $order->get_id() )->get_items(), static fn( $item ): bool => null === ItemMeta::of( $item ) );
		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $amount,
				'line_items' => array(
					array_key_first( $items ) => array(
						'qty'          => $units,
						'refund_total' => $amount,
						'refund_tax'   => array(),
					),
				),
			)
		);
		$this->assertFalse( is_wp_error( $refund ) );
	}
}
