<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Tests\Doubles\Log;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The gates believe what the doubles report, so each one is proved here with native products. */
#[Group( 'smoke' )]
final class DoublesTest extends StoreTestCase {
	public function test_all_doubles_are_off_in_a_fresh_store(): void {
		WC()->cart->add_to_cart( 300 );
		WC()->cart->calculate_totals();

		$this->assertSame( array( 'cod' ), array_keys( WC()->payment_gateways()->get_available_payment_gateways() ) );
		$this->assertSame( array( 'flat_rate' ), array_values( array_map( static fn( $rate ): string => $rate->get_method_id(), WC()->shipping()->get_packages()[0]['rates'] ) ) );
		$this->assertEqualsWithDelta( time(), Clock::now()->getTimestamp(), 2 );

		do_action( 'cwchoice_group_recorded_v1', array( 'event_id' => 'a' ) );
		$this->assertSame( array(), Log::read( 'recorded-group' ) );
		$this->assertFalse( class_exists( 'WC_Product_Addons', false ) );
	}

	/**
	 * @param list<string> $answers
	 * @param list<string> $events
	 */
	#[DataProvider( 'payments' )]
	public function test_gateway( string $mode, array $answers, array $events ): void {
		$this->use_double( 'gateway', $mode );
		WC()->cart->add_to_cart( 300, 2 );

		foreach ( $answers as $answer ) {
			$response = $this->submit_classic_checkout( 'cwchoice_test' );
			$this->assertSame( $answer, $response['result'], (string) wp_json_encode( $response ) );
			$this->next_request();
		}

		$orders  = $this->placed_orders();
		$entries = Log::read( 'gateway' );

		$this->assertCount( 1, $orders );
		$this->assertSame( 'processing', $orders[0]->get_status() );
		$this->assertSame( $events, array_column( $entries, 'event' ) );
		$this->assertEqualsWithDelta( (float) $entries[0]['total'], array_sum( array_column( $entries[0]['lines'], 'amount' ) ) + (float) $entries[0]['tax'], 0.001 );

		$refund = wc_create_refund(
			array(
				'order_id'       => $orders[0]->get_id(),
				'amount'         => '18.00',
				'refund_payment' => true,
			)
		);
		$this->assertNotWPError( $refund );
		$this->assertSame( '18.00', Log::read( 'gateway' )[ count( $events ) ]['amount'] );
	}

	/**
	 * @return array<string, array{string, list<string>, list<string>}>
	 */
	public static function payments(): array {
		return array(
			'paid'          => array( 'paid', array( 'success' ), array( 'charge' ) ),
			'declined once' => array( 'declined_once', array( 'failure', 'success' ), array( 'decline', 'charge' ) ),
			'lost response' => array( 'lost_response', array( 'failure', 'success' ), array( 'charge' ) ),
		);
	}

	public function test_carrier_quotes_by_weight_and_value(): void {
		$this->use_double( 'carrier' );
		WC()->cart->add_to_cart( 300, 2 );
		WC()->cart->calculate_totals();

		$costs = array();

		foreach ( WC()->shipping()->get_packages()[0]['rates'] as $rate ) {
			$costs[ $rate->get_method_id() ] = (float) $rate->get_cost();
		}

		// 5.00 + 400 g at 0.01 + 1 percent of 36.00.
		$this->assertSame( 9.36, $costs['cwchoice_test_carrier'] );
		$this->assertSame(
			array(
				'productId'   => 300,
				'variationId' => 0,
				'quantity'    => 2,
				'grams'       => 200,
				'value'       => '36.00',
			),
			Log::read( 'carrier' )[0]['items'][0]
		);
	}

	public function test_failing_add_leaves_the_product_out(): void {
		$this->use_double( 'fail_add', '101' );

		$this->assertFalse( WC()->cart->add_to_cart( 100, 1, 101 ) );
		$this->assertIsString( WC()->cart->add_to_cart( 100, 1, 102 ) );
	}

	public function test_a_retried_event_is_a_duplicate_for_the_consumer(): void {
		$this->use_double( 'consumer' );
		$this->use_double( 'listener', 'throws' );

		$failures = 0;

		for ( $delivery = 0; $delivery < 2; $delivery++ ) {
			try {
				do_action( 'cwchoice_group_recorded_v1', array( 'event_id' => 'a' ) );
			} catch ( \RuntimeException ) {
				++$failures;
			}
		}

		$this->assertSame( 2, $failures );
		$this->assertSame( array( false, true ), array_column( Log::read( 'recorded-group' ), 'duplicate' ) );
	}

	public function test_queued_actions_run_on_request_and_mail_is_captured(): void {
		add_action(
			'cwchoice_test_queued',
			static function (): void {
				wp_mail( 'alex@shop.test', 'Queued', 'Text' );
			}
		);
		as_enqueue_async_action( 'cwchoice_test_queued' );

		$this->assertSame( array(), Log::read( 'mail' ) );
		$this->assertGreaterThan( 0, $this->run_actions() );
		$this->assertContains( 'Queued', array_column( Log::read( 'mail' ), 'subject' ) );
	}

	private function assertNotWPError( mixed $value ): void {
		$this->assertFalse( is_wp_error( $value ), is_wp_error( $value ) ? $value->get_error_message() : '' );
	}
}
