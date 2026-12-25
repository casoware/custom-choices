<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\Reorders;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Order\ReorderSource;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Order;

/** What an order with configured products leads to afterwards: another purchase, and what other plugins hear. */
final class ReorderTest extends StoreTestCase {
	use PlacesOrders;

	/** V20, its second half: both lamps come back as they were ordered, at the price and stock of today. */
	public function test_a_reorder_pays_the_price_of_today_and_needs_the_stock_of_today(): void {
		$vector = Vectors::get( 'V20' );
		$row    = $vector->expect['rows'][0];
		DefinitionStore::publish( 'lamp@1' );
		$this->act_as( 'customer' );

		foreach ( $vector->inputs as $input ) {
			LiveCart::add( Json::canonical( $input ) );
		}

		WC()->cart->add_to_cart( 300 );
		$this->next_request();
		$order = $this->completed( $this->place( 'Store API' ) );
		$this->assertSame( array( array( $row ), array( $row ) ), array_map( self::rows( ... ), array_values( ( new SnapshotRepository() )->items( $order ) ) ) );

		// The lamps cost more now, and there is one left.
		$this->patch_catalog(
			array(
				801 => array(
					'active'  => 3500,
					'regular' => 3500,
				),
			)
		);
		wc_update_product_stock( 800, 1 );
		$row[3] = 3500;
		$this->order_again( $order );

		$this->assertSame( array( 300 => 1 ), LiveCart::retail(), 'An ordinary item goes its usual way' );
		$this->assertSame( 1, WC()->cart->get_cart_contents_count(), 'Nothing else is in the cart before it was confirmed' );
		$waiting = array_keys( self::reorders()->all() );
		$this->assertCount( $vector->expect['groups'], $waiting );
		$channel = new ClassicChannel( $this->capture( ... ), fn() => $this->next_request() );

		foreach ( $waiting as $index => $id ) {
			$form = $channel->show( 800, $this->review( $id ) );
			$this->assertSame( $vector->expect['attributeValues'][ $index ], $form->fields()['attribute_pa_mount'] );

			if ( 0 === $index ) {
				$this->assertStringContainsString( '$35.00 instead of $30.00', implode( ' ', $form->texts( '//*[@class="cwchoice-changes"]' ) ) );
			}

			$this->assertSame( 0 === $index, $channel->confirm( $form )->is_done() );
			$this->assertSame( array( array( $row ) ), array_values( LiveCart::rows() ), 'The second one is out of stock' );
		}

		$this->assertSame( array( $waiting[1] ), array_keys( self::reorders()->all() ), 'Only what is in the cart is settled' );
	}

	public function test_nobody_can_repeat_the_order_of_somebody_else(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->act_as( 'customer' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$order  = $this->completed( $this->place( 'Store API' ) );
		$source = new ReorderSource( new SnapshotRepository() );
		$this->assertNotNull( $source->find( $order->get_id(), $group->id ) );

		foreach ( array( 'manager', null ) as $login ) {
			$this->act_as( $login );
			$this->order_again( $order );

			$this->assertSame( array(), self::reorders()->all() );
			$this->assertSame( array(), WC()->cart->get_cart() );
			$this->assertNull( $source->find( $order->get_id(), $group->id ) );
		}
	}

	#[DataProvider( 'channels' )]
	public function test_a_group_is_announced_once_and_again_after_a_failure( string $channel ): void {
		DefinitionStore::publish( 'cable@7' );
		$this->use_double( 'consumer' );
		$this->use_double( 'listener', 'throws' );
		$this->use_double( 'gateway', 'declined_once' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$this->assertSame( 'The payment was declined.', $this->submit( $channel, 'cwchoice_test' ) );
		$this->next_request();
		$order = $this->place( $channel, 'cwchoice_test' );

		$this->assertCount( 1, $this->placed_orders() );
		$this->assertTrue( $order->is_paid() );
		$this->run_actions();
		$events = Log::read( 'recorded-group' );
		$this->assertCount( 1, $events );
		$this->assertSame( array( $order->get_id(), $group->id, 1, array_keys( $order->get_items() ) ), array( $events[0]['order_id'], $events[0]['group_id'], $events[0]['group_revision'], $events[0]['item_ids'] ) );

		// The listener failed. The next attempt is due after a minute, and is the last one when it succeeds.
		$this->use_double( 'listener', '' );
		$this->assertSame( 1, $this->make_due() );
		$this->run_actions();
		$events = Log::read( 'recorded-group' );
		$this->assertSame( array( false, true ), array_column( $events, 'duplicate' ) );
		$this->assertSame( 0, $this->make_due() );

		// A guest reads nothing, whoever they are.
		$this->assertNull( cwchoice_get_recorded_group( $order->get_id(), $group->id ) );
	}

	private function completed( WC_Order $order ): WC_Order {
		$order->update_status( 'completed' );
		$this->next_request();

		return $order;
	}

	/** Follow the button of WooCommerce. */
	private function order_again( WC_Order $order ): void {
		$_GET = array(
			'order_again' => (string) $order->get_id(),
			'_wpnonce'    => wp_create_nonce( 'woocommerce-order_again' ),
		);
		$this->capture( static fn() => WC()->cart->get_cart_from_session() );
		$_GET = array();
		$this->next_request();
	}

	/**
	 * Follow "Review and add".
	 *
	 * @return array<string, string> The query of the page that it leads to.
	 */
	private function review( string $id ): array {
		$_GET = array(
			'cwchoice_again' => $id,
			'_wpnonce'       => wp_create_nonce( 'woocommerce-cwchoice-again' ),
		);
		$page = $this->capture( static fn() => do_action( 'wp_loaded' ) )['redirect'];
		$_GET = array();
		$this->next_request();
		wp_parse_str( (string) wp_parse_url( (string) $page, PHP_URL_QUERY ), $query );
		$this->assertArrayHasKey( 'cwchoice_review', $query );

		return $query;
	}

	private static function reorders(): Reorders {
		return new Reorders( new ReorderSource( new SnapshotRepository() ) );
	}

	/** The minutes until the next attempt pass. */
	private function make_due(): int {
		return (int) $GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->prefix}actionscheduler_actions SET scheduled_date_gmt = '2020-01-01', scheduled_date_local = '2020-01-01' WHERE hook = 'cwchoice_deliver_recorded' AND status = 'pending'" );
	}
}
