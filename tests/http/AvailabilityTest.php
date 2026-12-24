<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vectors;
use CurlHandle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WC_Order;

/**
 * Gate Q05: two shoppers have the last unit of something in their carts and pay for it at the same moment, over both
 * checkouts of WooCommerce. The double "meet" holds each checkout at the point where both have found the stock
 * sufficient and neither has held it yet, and writes down when each arrived and left.
 */
#[Group( 'Q05' )]
final class AvailabilityTest extends HttpTestCase {
	private const ROUNDS = 20;

	/** The two checkouts of a round. A round takes the next pair. */
	private const PAIRS = array( array( 'Store API', 'Store API' ), array( 'classic', 'classic' ), array( 'classic', 'Store API' ) );

	/** What the seeded store has of the products whose stock is counted: cable, adapter, sleeve, mat, clip. */
	private const PLENTY = array(
		100 => 10,
		300 => 8,
		601 => 5,
		850 => 5,
		810 => 3,
	);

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

		// A definition that comes from old dropdowns.
		ImportStore::put_all( Vectors::get( 'V21' )->legacy );
		wp_set_current_user( (int) username_exists( 'manager' ) );
		ImportStore::prepare( 850 )->activate( 850 );
	}

	protected function tearDown(): void {
		$this->use_double( 'meet', null );
		$this->use_double( 'no_hold', null );
		parent::tearDown();
	}

	/**
	 * Which product has one unit left, and what the two shoppers buy. Each selection needs that unit.
	 *
	 * @return array<string, array{int, array{string, string}, bool}> Owner of the stock, selections, sold individually.
	 */
	public static function last_units(): array {
		$sleeve  = Selections::cable( 1, array(), false );
		$adapter = Selections::cable( 1, array( 'sleeve' => false ) );
		$clip    = ImportStore::selection( 850, 1, 1 );

		return array(
			'the own stock of a part'        => array( 601, array( $sleeve, $sleeve ), false ),
			'the part of an imported option' => array( 810, array( $clip, $clip ), false ),
			'the stock of the parent'        => array( 100, array( Selections::cable( 1, array( 'sleeve' => false ), false ), self::blue() ), false ),
			'a product sold individually'    => array( 300, array( $adapter, $adapter ), true ),
		);
	}

	/**
	 * @param array{string, string} $selections
	 */
	#[DataProvider( 'last_units' )]
	public function test_the_last_unit_goes_to_exactly_one_of_two_shoppers( int $owner, array $selections, bool $is_sold_individually ): void {
		$this->shelf( array( $owner => 1 ), $is_sold_individually ? array( $owner ) : array() );
		$this->use_double( 'meet', '2' );

		for ( $round = 1; $round <= self::ROUNDS; $round++ ) {
			$this->assert_stock( array( $owner => 1 ), "Round $round starts with one unit" );
			$before  = $this->order_ids();
			$answers = $this->check_out_together( self::PAIRS[ $round % 3 ], $selections );
			$this->assert_they_met( "Round $round" );

			$winners = array_values( array_filter( $answers, static fn( array $answer ): bool => $answer['ok'] ) );
			$losers  = array_values( array_filter( $answers, static fn( array $answer ): bool => ! $answer['ok'] ) );
			$this->assertCount( 1, $winners, "Round $round: " . wp_json_encode( $answers ) );
			$this->assertStringContainsString( 'Not enough units of', $losers[0]['message'], "Round $round: the hold of the winner refused the other" );

			$sold = $this->sold_since( $before );
			$this->assertCount( 1, $sold, "Round $round: one order" );
			$this->assert_stock( array( $owner => 0 ), "Round $round: sold" );
			$this->assertSame( 0, $this->held_units(), "Round $round: nothing stays held" );

			$this->cancel_twice( $sold[0], array( $owner => 1 ), "Round $round" );
		}
	}

	/**
	 * The same rounds without the hold of WooCommerce sell the unit twice: what the test above sees, the hold decides.
	 *
	 * @param array{string, string} $selections
	 */
	#[DataProvider( 'last_units' )]
	public function test_without_the_hold_the_last_unit_is_sold_twice( int $owner, array $selections, bool $is_sold_individually ): void {
		$this->shelf( array( $owner => 1 ), $is_sold_individually ? array( $owner ) : array() );
		$this->use_double( 'meet', '2' );
		$this->use_double( 'no_hold' );

		foreach ( self::PAIRS as $pair ) {
			$this->assert_stock( array( $owner => 1 ), 'One unit' );
			$before  = $this->order_ids();
			$answers = $this->check_out_together( $pair, $selections );
			$this->assert_they_met( implode( ' and ', $pair ) );

			$this->assertSame( array( true, true ), array_column( $answers, 'ok' ), (string) wp_json_encode( $answers ) );
			$sold = $this->sold_since( $before );
			$this->assertCount( 2, $sold );
			$this->assert_stock( array( $owner => -1 ), 'Sold twice' );

			array_walk( $sold, static fn( WC_Order $order ) => $order->update_status( 'cancelled' ) );
			$this->assert_stock( array( $owner => 1 ), 'Both cancelled' );
		}
	}

	/** A product that permits backorders is sold to both, and each unit comes back once. */
	public function test_with_backorders_each_of_two_shoppers_gets_one_order(): void {
		$this->shelf( array( 601 => 1 ), array(), array( 601 => 'notify' ) );
		$this->use_double( 'meet', '2' );
		$selections = self::last_units()['the own stock of a part'][1];

		for ( $round = 1; $round <= self::ROUNDS; $round++ ) {
			$this->assert_stock( array( 601 => 1 ), "Round $round starts with one unit" );
			$before  = $this->order_ids();
			$answers = $this->check_out_together( self::PAIRS[ $round % 3 ], $selections );
			$this->assert_they_met( "Round $round" );

			$this->assertSame( array( true, true ), array_column( $answers, 'ok' ), "Round $round: " . wp_json_encode( $answers ) );
			$sold = $this->sold_since( $before );
			$this->assertCount( 2, $sold, "Round $round: one order each" );
			$this->assert_stock( array( 601 => -1 ), "Round $round: one unit is owed" );
			$this->assertSame( 0, $this->held_units(), "Round $round: nothing stays held" );

			$this->cancel_twice( $sold[0], array( 601 => 0 ), "Round $round, first order" );
			$this->cancel_twice( $sold[1], array( 601 => 1 ), "Round $round, second order" );
		}
	}

	/** C01 in blue: the other variation of the parent that counts the stock of both. */
	private static function blue(): string {
		$selection                        = json_decode( Selections::cable( 1, array( 'sleeve' => false ), false ) );
		$selection->variationId           = 102;
		$selection->attributes->pa_finish = 'blue';

		return (string) wp_json_encode( $selection );
	}

	/**
	 * Put the products on the shelf.
	 *
	 * @param array<int, int>    $stock        Units by product, instead of plenty.
	 * @param list<int>          $individually Products that are sold one to a cart.
	 * @param array<int, string> $backorders   Setting by product.
	 */
	private function shelf( array $stock, array $individually = array(), array $backorders = array() ): void {
		wp_cache_flush();

		foreach ( $stock + self::PLENTY as $id => $units ) {
			$product = wc_get_product( $id );
			$product->set_stock_quantity( $units );
			$product->set_sold_individually( in_array( $id, $individually, true ) );
			$product->set_backorders( $backorders[ $id ] ?? 'no' );
			$product->save();
		}
	}

	/**
	 * Fill two carts and submit both checkouts at once.
	 *
	 * @param array{string, string} $channels
	 * @param array{string, string} $selections
	 * @return list<array{channel: string, ok: bool, message: string}>
	 */
	private function check_out_together( array $channels, array $selections ): array {
		$shoppers = array_map( $this->shopper_with( ... ), $selections );
		$requests = array_map( $this->checkout_request( ... ), $shoppers, $channels );
		Log::clear();

		return array_map(
			static function ( string $channel, Response $response ): array {
				$body = $response->json();

				return array(
					'channel' => $channel,
					'ok'      => 'classic' === $channel ? 'success' === ( $body['result'] ?? null ) : 200 === $response->status,
					'message' => html_entity_decode( wp_strip_all_tags( (string) ( $body['messages'] ?? $body['message'] ?? '' ) ) ),
				);
			},
			$channels,
			Shopper::parallel( $requests )
		);
	}

	private function shopper_with( string $selection ): Shopper {
		$shopper = $this->shopper();
		$quote   = Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . $selection . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0];
		$added   = $shopper->store(
			'POST',
			'cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => array(
					'op'               => 'add',
					'requestId'        => wp_generate_uuid4(),
					'selection'        => $selection,
					'quoteFingerprint' => $quote->json()['quoteFingerprint'] ?? '',
				),
			)
		);
		$this->assertSame( 200, $added->status, $added->body );

		return $shopper;
	}

	/**
	 * @return array{Shopper, CurlHandle} Not sent yet.
	 */
	private function checkout_request( Shopper $shopper, string $channel ): array {
		if ( 'classic' !== $channel ) {
			return $shopper->store_request(
				'POST',
				'checkout',
				array(
					'billing_address'  => self::ADDRESS + array( 'email' => 'alex@shop.test' ),
					'shipping_address' => self::ADDRESS,
					'payment_method'   => 'cod',
				)
			);
		}

		$fields = array(
			'billing_phone'                      => '2175550100',
			'billing_email'                      => 'alex@shop.test',
			'payment_method'                     => 'cod',
			'woocommerce-process-checkout-nonce' => $shopper->get( '/classic-checkout/' )->field( 'woocommerce-process-checkout-nonce' ),
		);

		foreach ( self::ADDRESS as $name => $value ) {
			$fields[ "billing_$name" ] = $value;
		}

		return $shopper->request( 'POST', '/?wc-ajax=checkout', http_build_query( $fields ) );
	}

	/** Both were at the point before the hold at the same time: each arrived before either left. */
	private function assert_they_met( string $round ): void {
		$checkouts = Log::read( 'meet' );

		$this->assertSame( array( true, true ), array_column( $checkouts, 'met' ), "$round: two checkouts waited for each other" );
		$this->assertLessThan( min( array_column( $checkouts, 'left' ) ), max( array_column( $checkouts, 'arrived' ) ), "$round: they overlapped" );
	}

	/**
	 * @return list<int>
	 */
	private function order_ids(): array {
		return array_map( static fn( WC_Order $order ): int => $order->get_id(), $this->placed_orders() );
	}

	/**
	 * The new orders that were paid, or are to be paid on delivery. The classic checkout of WooCommerce leaves a shopper
	 * whom it refuses with an order that waits for a payment; that one must not have taken anything.
	 *
	 * @param list<int> $before
	 * @return list<WC_Order>
	 */
	private function sold_since( array $before ): array {
		$sold = array();

		foreach ( $this->placed_orders() as $order ) {
			if ( in_array( $order->get_id(), $before, true ) ) {
				continue;
			}

			if ( 'processing' === $order->get_status() ) {
				$sold[] = $order;
				continue;
			}

			$this->assertSame( 'pending', $order->get_status() );
			$this->assertSame( array(), array_filter( array_map( static fn( object $item ): string => (string) $item->get_meta( '_reduced_stock' ), $order->get_items() ) ), 'An unpaid order takes no stock' );
		}

		return $sold;
	}

	/**
	 * @param array<int, int> $expected Units by product.
	 */
	private function assert_stock( array $expected, string $when ): void {
		foreach ( $expected as $id => $units ) {
			$this->assertSame( $units, $this->stock( $id ), "$when: stock of $id" );
		}
	}

	private function held_units(): int {
		return (int) $GLOBALS['wpdb']->get_var( "SELECT COALESCE( SUM( stock_quantity ), 0 ) FROM {$GLOBALS['wpdb']->wc_reserved_stock} WHERE expires > NOW()" );
	}

	/**
	 * Cancel the order, set it back to waiting and cancel it again: what it took comes back once.
	 *
	 * @param array<int, int> $expected Stock afterwards.
	 */
	private function cancel_twice( WC_Order $order, array $expected, string $round ): void {
		$order->update_status( 'cancelled' );
		$this->assert_stock( $expected, "$round: cancelled" );
		$order->update_status( 'pending' );
		$order->update_status( 'cancelled' );
		$this->assert_stock( $expected, "$round: cancelled again" );
	}
}
