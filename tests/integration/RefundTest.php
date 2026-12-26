<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Admin\RefundActions;
use Casoware\CustomChoices\Admin\RefundPanel;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Refund\Accounts;
use Casoware\CustomChoices\Refund\Cause;
use Casoware\CustomChoices\Refund\Choice;
use Casoware\CustomChoices\Refund\Doubt;
use Casoware\CustomChoices\Refund\Obstacle;
use Casoware\CustomChoices\Refund\Preview;
use Casoware\CustomChoices\Refund\Receipt;
use Casoware\CustomChoices\Refund\RefundNote;
use Casoware\CustomChoices\Refund\RefundPlanner;
use Casoware\CustomChoices\Refund\Schedule;
use Casoware\CustomChoices\Refund\ScheduleRepository;
use Casoware\CustomChoices\Refund\Share;
use Casoware\CustomChoices\Refund\Verdict;
use Casoware\CustomChoices\Refund\Way;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Tax;
use WC_Order_Refund;
use WP_REST_Request;

/**
 * Refunds of a configured product, from the preview to what WooCommerce stored.
 *
 * Two cables cost 76.00, their length 18.00, the sleeves 6.00, the label 5.00 and the adapter 16.20, with 10 percent
 * tax. Shipping costs 12.00 without tax.
 */
#[Group( 'Q05' )]
#[Group( 'Q06' )]
final class RefundTest extends StoreTestCase {
	use PlacesOrders;
	use RefundsOrders;

	private const SEED = 20261224;

	private const ORDERS = 60;

	private const ALL = array( Way::Units, Way::Whole, Way::Amount );

	private const ONE_CABLE = array(
		'host'   => 1,
		'length' => 1,
		'sleeve' => 1,
	);

	protected function setUp(): void {
		parent::setUp();
		$this->use_double( 'gateway', 'paid' );
	}

	/** One cable, then the rest except for the adapter, whose balance nobody touches. */
	#[DataProvider( 'c20' )]
	public function test_c20( Vector $vector, string $channel ): void {
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Json::canonical( $vector->inputs[0] ) )->id;
		$order = $this->place( $channel, 'cwchoice_test' );
		$this->assertSame( $vector->expect['rows'], self::rows( ( new SnapshotRepository() )->items( $order )[ $group ] ) );
		$this->assertSame( $vector->expect['preCouponSubtotal'], LiveCart::minor( $order->get_subtotal() ) );

		foreach ( $vector->expect['refunds'] as $expected ) {
			$stored = $this->stored( $order, $group, $this->confirm( $order, self::units( $group, self::ONE_CABLE ) )->refund_id );
			$this->assertSame( array_filter( $expected ), array_map( static fn( array $line ): int => $line['net'], $stored ) );
			$this->assertSame( array_map( static fn( int $net ): int => intdiv( $net, 10 ), array_filter( $expected ) ), array_map( static fn( array $line ): int => array_sum( $line['taxes'] ), $stored ) );
		}

		$left = $this->account( $order, $group )->balance;
		$this->assertSame( array( 'offer' ), array_keys( $left->all() ) );
		$this->assertSame( $vector->expect['untouchedAccessory'], $left->left['offer']->amounts->net );
	}

	/**
	 * @return array<string, array{Vector, string}>
	 */
	public static function c20(): array {
		return self::vector( 'C20' );
	}

	/** Everything comes back into stock once. The services have no stock, before or after. */
	#[DataProvider( 's16' )]
	public function test_s16( Vector $vector, string $channel ): void {
		DefinitionStore::publish( 'cable@7' );
		$written = array();
		add_action(
			'woocommerce_updated_product_stock',
			static function ( int $id ) use ( &$written ): void {
				$written[] = $id;
			}
		);
		$group = LiveCart::add( Json::canonical( $vector->inputs[0] ) )->id;
		$order = $this->place( $channel, 'cwchoice_test' );
		$this->assertSame( $vector->expect['stockAfterPayment'], $this->stock() );

		// The provider reports the same payment again.
		wc_get_order( $order->get_id() )->payment_complete( 'test-' . $order->get_id() );
		$this->assertSame( $vector->expect['stockAfterPayment'], $this->stock() );

		$receipt = $this->confirm( $order, new Choice( $group, Way::Whole, restocks: true ), true );
		$this->assertSame( $vector->expect['stockAfterFullRestock'], $this->stock() );
		$this->assertSame( $vector->expect['refunded'], array_sum( array_column( $this->stored( $order, $group, $receipt->refund_id ), 'net' ) ) );
		$this->assertSame( array(), array_values( array_intersect( $vector->expect['noStockWrites'], $written ) ) );
		$this->assertNotSame( array(), $written );
		$this->assertSame( array( array( '133.32', 'Damaged' ) ), $this->paid_back() );

		// Only the shipping is left, so a cancellation has nothing more to put back.
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		$this->assertSame( $vector->expect['stockAfterFullRestock'], $this->stock() );
	}

	/**
	 * @return array<string, array{Vector, string}>
	 */
	public static function s16(): array {
		return self::vector( 'S16' );
	}

	/**
	 * Orders with coupons, prices with and without tax, 0, 2 and 3 decimals, and any sequence of refunds: here, at the
	 * screen of WooCommerce, with and without the payment provider. Each refund is what the calculation of
	 * Tests\Support\RefundLedger says, and in the end nothing is left but the shipping.
	 *
	 * @param array<string, mixed> $chosen
	 */
	#[DataProvider( 'sequences' )]
	public function test_any_sequence_of_refunds_ends_at_what_was_paid( array $chosen ): void {
		$random   = new Randomizer( new Mt19937( $chosen['seed'] ) );
		$decimals = $chosen['decimals'];
		array_map(
			update_option( ... ),
			array( 'woocommerce_price_num_decimals', 'woocommerce_prices_include_tax', 'woocommerce_tax_round_at_subtotal' ),
			array( (string) $decimals, $chosen['includesTax'] ? 'yes' : 'no', $chosen['roundsLate'] ? 'yes' : 'no' )
		);
		$sleeve = wc_get_product( 601 );
		$sleeve->set_tax_class( 'reduced-rate' );
		$sleeve->save();
		$this->patch_catalog(
			array(
				100 => array( 'stock' => 50 ),
				601 => array( 'stock' => 50 ),
			)
		);
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable( $chosen['quantity'] ) )->id;

		if ( null !== $chosen['coupon'] ) {
			$coupon = new WC_Coupon();
			$coupon->set_props( array( 'code' => 'coupon' ) + $chosen['coupon'] );
			$coupon->save();
			$this->assertTrue( WC()->cart->apply_coupon( 'coupon' ) );
			wc_clear_notices();
		}

		$this->next_request();
		$order  = $this->place( $chosen['channel'], 'cwchoice_test' );
		$ledger = $this->ledger( $order, $group );
		$total  = LiveCart::minor( $order->get_total() );
		$given  = 0;
		$this->assertSame( 12 * 10 ** $decimals, $total - $ledger->gross() );

		$step = 0;

		while ( $ledger->gross() > 0 ) {
			++$step;
			$account = $this->account( $order, $group );
			$this->assertSame( array( array(), self::ALL ), array( $account->doubts, $account->ways() ) );
			$this->assertSame( $ledger->gross(), $account->most() );
			$kind = $step > 6 ? 0 : $random->getInt( 0, 5 );

			if ( $kind < 2 ) {
				$receipt  = $this->confirm( $order, new Choice( $group, Way::Whole ), 0 === $kind );
				$expected = $ledger->return_everything();
			} elseif ( 2 === $kind ) {
				$amount   = $random->getInt( 1, $ledger->gross() );
				$receipt  = $this->confirm( $order, new Choice( $group, Way::Amount, amount: bcdiv( (string) $amount, bcpow( '10', (string) $decimals ), $decimals ) ) );
				$expected = $ledger->return_money( $amount );
				$this->assertSame( $amount, $receipt->gross );
			} else {
				$asked = array();

				foreach ( array( 'host', 'length', 'sleeve', 'offer' ) as $path ) {
					$asked[ $path ] = $random->getInt( 0, $ledger->units( $path ) );
				}

				if ( 0 === array_sum( $asked ) ) {
					$this->assertSame( array( 'nothing', '' ), $this->refusal_of( fn() => $this->confirm( $order, self::units( $group, $asked ) ) ) );
					continue;
				}

				$expected = $ledger->return_units( $asked );
				$receipt  = 5 === $kind
					? $this->refund_natively( $order, $group, $expected, $decimals )
					: $this->confirm( $order, self::units( $group, $asked ) )->refund_id;
			}

			$this->assertEquals( self::plain( $expected ), $this->stored( $order, $group, is_int( $receipt ) ? $receipt : $receipt->refund_id, $decimals ), "Step $step" );
			$given += self::sum( $expected );
			$this->assertSame( $total - $given, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ), "Step $step" );
		}

		// An amount can be all of the money. The units are still there then, and can come back without any.
		$account = $this->account( $order, $group );
		$left    = array_filter( array_combine( array_keys( $account->items ), array_map( $ledger->units( ... ), array_keys( $account->items ) ) ) );
		$this->assertSame( array( 0, $left ), array( $account->most(), array_map( static fn( Share $share ): int => $share->units, $account->balance->all() ) ) );
		$this->assertSame( array() === $left ? array() : array( Way::Units, Way::Whole ), $account->ways() );
		$this->assertSame( 12 * 10 ** $decimals, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function sequences(): array {
		$random = new Randomizer( new Mt19937( self::SEED ) );
		$one_of = static fn( array $values ): mixed => $values[ $random->getInt( 0, count( $values ) - 1 ) ];
		$sets   = array();

		for ( $number = 1; $number <= self::ORDERS; $number++ ) {
			$chosen = array(
				'seed'        => $random->getInt( 1, 1_000_000 ),
				'channel'     => $one_of( self::CHANNELS ),
				'decimals'    => $one_of( array( 0, 2, 2, 3 ) ),
				'includesTax' => $one_of( array( true, false ) ),
				'roundsLate'  => $one_of( array( true, false, false ) ),
				'quantity'    => $random->getInt( 1, 7 ),
				'coupon'      => $one_of(
					array(
						null,
						array(
							'discount_type' => 'percent',
							'amount'        => (string) $random->getInt( 1, 70 ),
						),
						array(
							'discount_type' => 'fixed_cart',
							'amount'        => (string) $random->getInt( 1, 60 ),
						),
					)
				),
			);

			$sets[ "set $number: " . wp_json_encode( $chosen ) ] = array( $chosen );
		}

		return $sets;
	}

	/** The schedule is stored with the order, is the same in both checkouts, and is what an older order would get. */
	public function test_the_schedule_is_stored_with_the_order(): void {
		$stored = array();

		foreach ( self::CHANNELS as $channel ) {
			list( $order, $group ) = $this->buy( $channel );
			$json                  = $order->get_meta( ScheduleRepository::KEY );
			$data                  = json_decode( $json, true );
			$snapshot              = ( new SnapshotRepository() )->read( $order, $group );
			$this->assertSame( array( 1, array( $group ) ), array( $data['schema'], array_keys( $data['groups'] ) ) );
			$this->assertSame( Json::canonical( json_decode( $json ) ), $json );
			$this->assertEquals( Schedule::of( $snapshot ), ( new ScheduleRepository( new SnapshotRepository() ) )->read( $order, $snapshot ) );
			$stored[] = $data['groups'][ $group ];

			$before = $this->account( $order, $group );
			$order->delete_meta_data( ScheduleRepository::KEY );
			$order->save();
			$this->assertEquals( $before->balance, $this->account( $order, $group )->balance );
			$this->next_request( null );
		}

		$this->assertSame( $stored[0], $stored[1] );
		$rate = (int) array_key_first( $stored[0]['lines'][0]['taxes'] );
		$this->assertEquals(
			array(
				'path'     => 'setup',
				'parent'   => 'host',
				'units'    => 1,
				'perHost'  => false,
				'optional' => false,
				'net'      => array(
					'each' => 500,
					'more' => 0,
				),
				'taxes'    => array(
					$rate => array(
						'each' => 50,
						'more' => 0,
					),
				),
			),
			$stored[0]['lines'][3]
		);
	}

	/** An order without configured products has no schedule. */
	public function test_an_ordinary_order_has_none(): void {
		WC()->cart->add_to_cart( 850, 1 );
		$order = $this->place( 'classic checkout', 'cwchoice_test' );
		$this->assertFalse( $order->meta_exists( ScheduleRepository::KEY ) );
		$this->assertFalse( $this->planner()->has_groups( $order ) );
	}

	/** One of three units, whichever it was. */
	public function test_a_refund_of_woocommerce_that_fits_is_part_of_the_schedule(): void {
		list( $order, $group ) = $this->buy( 'classic checkout', 3, 10 );
		// Three cables cost 102.60, so 34.20 each, and their tax is 10.26.
		$this->refund_natively(
			$order,
			$group,
			array(
				'host'   => array( 'units' => 1 ) + $this->share( $order, $group, 'host', 3 ),
				'length' => array( 'units' => 1 ) + $this->share( $order, $group, 'length', 3 ),
			)
		);
		$account = $this->account( $order, $group );
		$this->assertSame( array( array(), self::ALL ), array( $account->doubts, $account->ways() ) );
		$this->assertSame( array( 2, 2, 3 ), array( $account->balance->left['host']->units, $account->balance->left['length']->units, $account->balance->left['sleeve']->units ) );

		$this->confirm( $order, new Choice( $group, Way::Whole ) );
		$this->assertSame( 1200, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) );
	}

	/** Some money for a unit, but not what it had cost. The rest of each line is known, the price of a unit is not. */
	public function test_a_refund_of_woocommerce_that_does_not_fit_stops_the_division(): void {
		list( $order, $group ) = $this->buy();
		$ledger                = $this->ledger( $order, $group );
		$refund_id             = $this->refund_natively(
			$order,
			$group,
			array(
				'host' => array(
					'units' => 1,
					'net'   => 2000,
					'taxes' => array( self::rate( $order ) => 200 ),
				),
			)
		);
		$account               = $this->account( $order, $group );
		$this->assertEquals( array( new Doubt( Cause::OffSchedule, (string) $refund_id ) ), $account->doubts );
		$this->assertSame( array( Way::Whole ), $account->ways() );
		$this->assertSame( array( 'unavailable', '' ), $this->refusal_of( fn() => $this->confirm( $order, self::units( $group, self::ONE_CABLE ) ) ) );

		$receipt = $this->confirm( $order, new Choice( $group, Way::Whole ) );
		$this->assertSame( $ledger->gross() - 2200, $receipt->gross );
		$this->assertSame( 1200, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) );
	}

	/** Money for nothing in particular, as "Refunded" in the status of an order does it. Deleting it settles the matter. */
	public function test_a_refund_without_items_leaves_the_rest_to_woocommerce(): void {
		list( $order, $group ) = $this->buy();
		$refund                = wc_create_refund(
			array(
				'order_id' => $order->get_id(),
				'amount'   => '10.00',
			)
		);
		$account               = $this->account( $order, $group );
		$this->assertEquals( array( new Doubt( Cause::Unassigned, (string) $refund->get_id() ) ), $account->doubts );
		$this->assertSame( array(), $account->ways() );

		$refund->delete( true );
		$this->assertSame( self::ALL, $this->account( $order, $group )->ways() );
	}

	/** A refund of the shipping or of another product says nothing about this one. */
	public function test_a_refund_of_something_else_changes_nothing(): void {
		WC()->cart->add_to_cart( 850, 2 );
		list( $order, $group ) = $this->buy();
		$shipping              = array_key_first( $order->get_items( 'shipping' ) );
		$beside                = array_values( array_filter( $order->get_items(), static fn( object $item ): bool => $item instanceof WC_Order_Item_Product && 850 === $item->get_product_id() ) )[0] ?? null;
		$this->assertInstanceOf( WC_Order_Item_Product::class, $beside );
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => wc_format_decimal( 12 + (float) $beside->get_total() + (float) $beside->get_total_tax() ),
				'line_items' => array(
					$shipping         => array( 'refund_total' => '12.00' ),
					$beside->get_id() => array(
						'qty'          => 2,
						'refund_total' => $beside->get_total(),
						'refund_tax'   => $beside->get_taxes()['total'],
					),
				),
			)
		);
		$account = $this->account( $order, $group );
		$this->assertSame( array( array(), self::ALL ), array( $account->doubts, $account->ways() ) );
		$this->confirm( $order, new Choice( $group, Way::Whole ) );
		$this->assertSame( array( 'refunded', 0 ), array( wc_get_order( $order->get_id() )->get_status(), LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) ) );
	}

	/** More than an item had cost was given back for the shipping, so the order has less than the product. */
	public function test_no_more_than_the_rest_of_the_order(): void {
		list( $order, $group ) = $this->buy();
		wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => '50.00',
				'line_items' => array( array_key_first( $order->get_items( 'shipping' ) ) => array( 'refund_total' => '50.00' ) ),
			)
		);
		$this->assert_only_an_amount( $order, $group, Cause::Exhausted, '', 14532 - 5000 );
	}

	/** A fee below zero of another plugin belongs to nobody. */
	public function test_a_deduction_leaves_the_amount_to_staff(): void {
		add_action( 'woocommerce_cart_calculate_fees', static fn() => WC()->cart->add_fee( 'Loyalty', -20 ) );
		list( $order, $group ) = $this->buy();
		$this->assert_only_an_amount( $order, $group, Cause::Deduction, 'Loyalty', LiveCart::minor( $order->get_total() ) );
	}

	/** A fee above zero stays with the shop, like the shipping. */
	public function test_a_fee_is_left_alone(): void {
		add_action( 'woocommerce_cart_calculate_fees', static fn() => WC()->cart->add_fee( 'Express', 20 ) );
		list( $order, $group ) = $this->buy();
		$this->assertSame( self::ALL, $this->account( $order, $group )->ways() );
		$this->assertSame( 13332, $this->confirm( $order, new Choice( $group, Way::Whole ) )->gross );
		$this->assertSame( 3200, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) );
	}

	/** @param callable(WC_Order, string): void $change */
	#[DataProvider( 'changes' )]
	public function test_changed_items_are_left_to_woocommerce( callable $change ): void {
		list( $order, $group ) = $this->buy();
		$change( $order, $group );
		$account = $this->account( $order, $group );
		$this->assertEquals( array( new Doubt( Cause::ItemsChanged ) ), $account->doubts );
		$this->assertSame( array(), $account->ways() );
	}

	/**
	 * @return array<string, array{callable(WC_Order, string): void}>
	 */
	public static function changes(): array {
		$item = static fn( WC_Order $order, string $group, string $path ): object => ( new SnapshotRepository() )->items( $order )[ $group ][ $path ];

		return array(
			'a quantity' => array(
				static function ( WC_Order $order, string $group ) use ( $item ): void {
					$item( $order, $group, 'sleeve' )->set_quantity( 1 );
					$order->save();
				},
			),
			'an amount'  => array(
				static function ( WC_Order $order, string $group ) use ( $item ): void {
					$item( $order, $group, 'host' )->set_total( '75.99' );
					$order->save();
				},
			),
			'a tax'      => array(
				static function ( WC_Order $order, string $group ) use ( $item ): void {
					$item( $order, $group, 'host' )->set_taxes( array( 'total' => array( self::rate( $order ) => '7.59' ) ) );
					$order->save();
				},
			),
			'removal'    => array(
				static function ( WC_Order $order, string $group ) use ( $item ): void {
					$order->remove_item( $item( $order, $group, 'offer' )->get_id() );
					$order->save();
				},
			),
		);
	}

	/** From before amounts were recorded that add up. */
	public function test_an_older_order_is_left_to_woocommerce(): void {
		list( $order, $group ) = $this->buy();
		$key                   = "_cwchoice_snapshot_$group";
		$data                  = json_decode( $order->get_meta( $key ) );

		foreach ( $data->lines as $line ) {
			unset( $line->item->paid );
		}

		$order->update_meta_data( $key, Json::canonical( $data ) );
		$order->delete_meta_data( ScheduleRepository::KEY );
		$order->save();
		$account = $this->account( $order, $group );
		$this->assertEquals( array( new Doubt( Cause::NotRecorded ) ), $account->doubts );
		$this->assertSame( array(), $account->ways() );
	}

	/** The provider says no: no refund, nothing in stock, and the next attempt starts at the same place. */
	public function test_a_declined_refund_changes_nothing(): void {
		list( $order, $group ) = $this->buy();
		$stock                 = $this->stock();
		$before                = $this->account( $order, $group )->balance;
		$choice                = self::units( $group, self::ONE_CABLE, true );
		$this->use_double( 'refund', 'declined' );

		$this->assertSame( array( 'failed', 'The refund was <b>declined</b>.' ), $this->refusal_of( fn() => $this->confirm( $order, $choice, true ) ) );
		$this->assertSame( array(), wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertSame( $stock, $this->stock() );
		$this->assertEquals( $before, $this->account( $order, $group )->balance );

		$this->use_double( 'refund', '' );
		$this->confirm( $order, $choice, true );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertSame( array( array( '55.00', 'Damaged' ) ), $this->paid_back() );
		$this->assertSame( array( 9, 7, 4 ), array_values( $this->stock() ) );
	}

	/**
	 * The provider has the money returned, or perhaps, and WooCommerce has deleted the refund. Nobody asks the provider
	 * again before staff have said what became of it, and then the refund is recorded once.
	 */
	#[DataProvider( 'lost_refunds' )]
	public function test_a_refund_that_was_lost_after_the_payment_is_not_paid_again( bool $is_known, Verdict $verdict ): void {
		list( $order, $group ) = $this->buy();
		$sold                  = $this->stock();
		$choice                = self::units( $group, self::ONE_CABLE, true );
		$preview               = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$confirm               = fn( string $request ): Receipt => $this->planner()->create( $order->get_id(), $choice, $preview->version, $request, true, 'It\'s "damaged" \\' );
		$settle                = fn( string $attempt, Verdict $verdict ): ?Receipt => $this->planner()->settle( $order->get_id(), $attempt, $verdict );
		$fail                  = static function (): void {
			throw new RuntimeException( 'An extension failed.' );
		};

		if ( $is_known ) {
			add_action( 'woocommerce_order_refunded', $fail );
		} else {
			$this->use_double( 'refund', 'lost_response' );
		}

		$first = $this->refusal_of( static fn() => $confirm( 'the-same-request' ) );
		remove_action( 'woocommerce_order_refunded', $fail );
		$this->use_double( 'refund', '' );
		$again = array_map( fn( string $request ): array => $this->refusal_of( static fn() => $confirm( $request ) ), array( 'the-same-request', 'another-request' ) );

		$this->assertCount( 1, $this->paid_back() );
		$this->assertSame( array( array( 'unsettled', '' ), array( 'unsettled', '' ) ), $again );
		$this->assertSame( array( 'lost', $is_known ? 'An extension failed.' : 'The payment provider did not answer in time.' ), $first );
		$this->assertSame( array( 'unsettled', '' ), $this->refusal_of( fn() => $this->confirm( $order, new Choice( $group, Way::Whole ) ) ), 'Its units are not refunded in another way, either' );
		// The extension failed after WooCommerce had put units back, which is right after the payment.
		$this->assertSame( $is_known ? array( $sold[100] + 1, $sold[300], $sold[601] + 1 ) : array_values( $sold ), array_values( $this->stock() ) );

		$account = $this->account( $order, $group );
		$attempt = $account->attempts[0];
		$this->assertSame( array( 5500, $is_known, null, 'It\'s "damaged" \\' ), array( $attempt->gross(), $attempt->is_paid, $attempt->refund_id, $attempt->reason ) );
		$this->assertSame( 13332, $account->balance->gross() );
		$this->confirm( $order, self::units( $group, array( 'offer' => 1 ) ) );

		if ( $is_known ) {
			$this->assertSame( array( 'settled', '' ), $this->refusal_of( static fn() => $settle( $attempt->id, Verdict::NotPaid ) ) );
		}

		$receipt = $settle( $attempt->id, $verdict );
		$this->assertSame( array( 'settled', '' ), $this->refusal_of( static fn() => $settle( $attempt->id, $verdict ) ) );
		$this->assertSame( array(), $this->account( $order, $group )->attempts );
		$this->assertCount( 1, $this->paid_back() );

		if ( Verdict::NotPaid === $verdict ) {
			$this->assertNull( $receipt );
			$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );
			$this->assertSame( $sold, $this->stock() );
			$this->confirm( $order, $choice, true );
			$this->assertCount( 2, $this->paid_back() );
		} else {
			$refund = wc_get_order( $receipt->refund_id );
			// WooCommerce loses the backslash of any refund when orders are stored as posts.
			$this->assertSame( array( '55.00', true, 'It\'s "damaged" ' ), array( $refund->get_amount(), $refund->get_refunded_payment(), rtrim( $refund->get_reason(), '\\' ) ) );
			$this->assertCount( 2, wc_get_order( $order->get_id() )->get_refunds() );
		}

		$this->assertSame( array( $sold[100] + 1, $sold[300], $sold[601] + 1 ), array_values( $this->stock() ) );
	}

	/**
	 * @return array<string, array{bool, Verdict}> Whether the shop knows that the money was returned, and what staff say.
	 */
	public static function lost_refunds(): array {
		return array(
			'known to be paid' => array( true, Verdict::Paid ),
			'found to be paid' => array( false, Verdict::Paid ),
			'found unpaid'     => array( false, Verdict::NotPaid ),
		);
	}

	/**
	 * Somebody cancels the order while a refund of one cable runs, or afterwards. Whoever comes first, all units are back
	 * once.
	 *
	 * @param string $hook     When the order is cancelled. Empty for afterwards.
	 * @param bool   $is_other Whether another process does it, so that this one still has the old items in its cache.
	 */
	#[DataProvider( 'cancellations' )]
	public function test_a_cancellation_and_a_refund_return_each_unit_once( string $hook, bool $is_other ): void {
		list( $order, $group ) = $this->buy();
		$cancel                = static function () use ( $order, $hook, $is_other, &$cancel ): void {
			remove_action( $hook, $cancel, 99 );
			$cache = clone $GLOBALS['wp_object_cache'];
			wp_cache_flush();
			wc_get_order( $order->get_id() )->update_status( 'cancelled' );
			$GLOBALS['wp_object_cache'] = $is_other ? $cache : $GLOBALS['wp_object_cache']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- See above.
		};

		if ( '' !== $hook ) {
			add_action( $hook, $cancel, 99 );
		}

		$receipt = $this->confirm( $order, self::units( $group, self::ONE_CABLE, true ), true );

		if ( '' === $hook ) {
			$this->assertSame( array( 9, 7, 4 ), array_values( $this->stock() ) );
			$cancel();
		}

		$this->assertSame( array( 10, 8, 5 ), array_values( $this->stock() ) );
		$this->assertSame( array( true, array( array( '55.00', 'Damaged' ) ) ), array( $receipt->is_stocked, $this->paid_back() ) );
		$this->assertSame( array(), $this->reduced_stock( $this->planner()->order( $order->get_id() ) ) );
	}

	/**
	 * @return array<string, array{string, bool}>
	 */
	public static function cancellations(): array {
		return array(
			'by a listener'                         => array( 'woocommerce_order_refunded', false ),
			'elsewhere, after the payment'          => array( 'woocommerce_refund_created', true ),
			'elsewhere, right before the stock'     => array( 'woocommerce_product_before_set_stock', true ),
			'after the first line is back in stock' => array( 'woocommerce_restock_refunded_item', false ),
			'afterwards'                            => array( '', false ),
		);
	}

	/**
	 * Another process deletes the product from the order while its refund runs. WooCommerce puts the units back then, and
	 * the panel says that the money was refunded.
	 */
	public function test_a_refund_whose_lines_are_deleted_meanwhile_is_told_and_returns_no_unit_twice(): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE, true );
		$version               = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice )->version;
		$delete                = static function () use ( $order, $group ): void {
			$cache = clone $GLOBALS['wp_object_cache'];
			wp_cache_flush();

			foreach ( ( new SnapshotRepository() )->items( wc_get_order( $order->get_id() ) )[ $group ] as $item ) {
				wc_maybe_adjust_line_item_product_stock( $item, 0 );
				$item->delete();
			}

			$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- As in another process.
		};
		// WooCommerce asks this after the payment, right before units go back.
		$first = static function ( bool $is_allowed ) use ( $delete, &$first ): bool {
			remove_filter( 'woocommerce_can_restock_refunded_items', $first, PHP_INT_MIN );
			$delete();

			return $is_allowed;
		};
		add_filter( 'woocommerce_can_restock_refunded_items', $first, PHP_INT_MIN );
		require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$_POST    = array(
			'do'      => 'confirm',
			'order'   => (string) $order->get_id(),
			'group'   => $group,
			'way'     => Way::Units->value,
			'units'   => (string) wp_json_encode( self::ONE_CABLE ),
			'restock' => '1',
			'version' => $version,
			'request' => wp_generate_uuid4(),
			'gateway' => '1',
		);
		$_REQUEST = array( '_ajax_nonce' => wp_create_nonce( RefundActions::nonce( $order->get_id() ) ) );
		add_filter( 'wp_doing_ajax', '__return_true' );
		$answer = json_decode( $this->capture( fn() => ( new RefundActions( $this->planner() ) )->answer() )['output'], true );
		remove_filter( 'wp_doing_ajax', '__return_true' );

		$this->assertArrayNotHasKey( 'error', $answer );
		$this->assertMatchesRegularExpression( '/Refund #\d+ of \D*55\.00 is done\./', $answer['html'] );
		$this->assertSame( array( array( '55.00', '' ) ), $this->paid_back() );
		$this->assertSame( array( 10, 8, 5 ), array_values( $this->stock() ) );
		$this->assertSame( array(), wc_get_order( $order->get_id() )->get_items() );
	}

	/**
	 * Somebody deletes the refund before it is complete. After a payment, the money stays an open question until the refund
	 * is recorded, and neither the money nor the units move twice.
	 *
	 * @param string $hook After the payment: before or after units go back into stock.
	 */
	#[DataProvider( 'deletions' )]
	public function test_a_refund_that_is_deleted_before_it_is_complete_is_not_told_as_done( string $hook ): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE, true );
		$delete                = static function ( mixed $given = null ) use ( $order, $hook, &$delete ): mixed {
			remove_filter( $hook, $delete, PHP_INT_MIN );
			$cache = clone $GLOBALS['wp_object_cache'];
			wp_cache_flush();
			$refunds = Accounts::refunds( wc_get_order( $order->get_id() ) );
			end( $refunds )->delete( true );
			$GLOBALS['wp_object_cache'] = $cache; // phpcs:ignore WordPress.WP.GlobalVariablesOverride -- As in another process.

			return $given;
		};
		$settle                = fn( Verdict $verdict ): ?Receipt => $this->planner()->settle( $order->get_id(), $this->account( $order, $group )->attempts[0]->id, $verdict );

		add_filter( $hook, $delete, PHP_INT_MIN );
		$this->assertSame( 'lost', $this->refusal_of( fn() => $this->confirm( $order, $choice, true ) )[0] );
		$account = $this->account( $order, $group );
		$this->assertTrue( $account->attempts[0]->is_paid );
		$this->assertStringContainsString( 'Complete the refund', RefundPanel::form( array( $group => $account ), $group ) );
		$this->assertSame( 'settled', $this->refusal_of( static fn() => $settle( Verdict::NotPaid ) )[0] );

		// The same while it is completed.
		add_filter( $hook, $delete, PHP_INT_MIN );
		$this->assertSame( 'lost', $this->refusal_of( static fn() => $settle( Verdict::Paid ) )[0] );
		$this->assertTrue( $this->account( $order, $group )->attempts[0]->is_paid );
		$this->assertSame( 5500, $settle( Verdict::Paid )->gross );
		$this->assertSame( array( array( '55.00', 'Damaged' ) ), $this->paid_back() );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertSame( array( 9, 7, 4 ), array_values( $this->stock() ) );

		// By hand, no money moved.
		add_filter( $hook, $delete, PHP_INT_MIN );
		$this->assertSame( 'failed', $this->refusal_of( fn() => $this->confirm( $order, $choice ) )[0] );
		$this->assertSame( array(), $this->account( $order, $group )->attempts );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function deletions(): array {
		return array(
			'before the stock' => array( 'woocommerce_can_restock_refunded_items' ),
			'in the last hook' => array( 'woocommerce_order_refunded' ),
		);
	}

	/**
	 * Another payment than staff confirmed is not asked. What was asked stays known, whatever the order names later.
	 *
	 * @param callable(WC_Order): void $change
	 */
	#[DataProvider( 'other_payments' )]
	public function test_a_confirmation_is_for_the_payment_of_its_preview( callable $change ): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE );
		$look                  = fn(): Preview => $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$confirm               = fn( Preview $preview ): Receipt => $this->planner()->create( $order->get_id(), $choice, $preview->version, wp_generate_uuid4(), true, '' );
		$transaction           = 'test-' . $order->get_id();
		$first                 = $look();
		$this->assertStringContainsString( "Test payment, transaction ID $transaction", RefundPanel::preview( $order, $first ) );
		$modify = static function () use ( $order, $change, &$modify ): void {
			remove_action( 'woocommerce_refund_created', $modify );
			remove_action( 'woocommerce_create_refund', $modify );
			$stored = wc_get_order( $order->get_id() );
			$change( $stored );
			$stored->save();
		};

		// While WooCommerce prepares the refund, and before the confirmation.
		add_action( 'woocommerce_create_refund', $modify );
		$this->assertSame( array( 'changed', '' ), array( $this->refusal_of( static fn() => $confirm( $first ) )[0], '' ) );
		$this->assertSame( array( 'changed', '' ), $this->refusal_of( static fn() => $confirm( $first ) ) );
		$this->assertSame( array( array(), array(), array() ), array( $this->paid_back(), $this->account( $order, $group )->attempts, wc_get_order( $order->get_id() )->get_refunds() ) );

		$stored = wc_get_order( $order->get_id() );
		$stored->set_payment_method( 'cwchoice_test' );
		$stored->set_transaction_id( $transaction );
		$stored->save();
		$this->use_double( 'refund', 'lost_response' );
		$this->assertSame( 'lost', $this->refusal_of( static fn() => $confirm( $first ) )[0] );
		$this->use_double( 'refund', '' );
		$modify();
		$account = $this->account( $order, $group );
		$this->assertSame( array( 'cwchoice_test', $transaction ), array( $account->attempts[0]->payment->method, $account->attempts[0]->payment->transaction ) );
		$this->assertStringContainsString( "<dd>$transaction</dd>", RefundPanel::form( array( $group => $account ), $group ) );
		$this->assertCount( 1, $this->paid_back() );
	}

	/**
	 * @return array<string, array{callable}>
	 */
	public static function other_payments(): array {
		return array(
			'another transaction' => array( static fn( WC_Order $order ) => $order->set_transaction_id( 'another' ) ),
			'another method'      => array( static fn( WC_Order $order ) => $order->set_payment_method( 'cod' ) ),
		);
	}

	/**
	 * All lines of the product are gone while nobody knows whether its refund was paid. The question stays, and an answer
	 * records the money when the order has that much left.
	 */
	#[DataProvider( 'totals' )]
	public function test_an_open_refund_outlives_its_lines( bool $is_recalculated ): void {
		list( $order, $group ) = $this->buy();
		$items                 = ( new SnapshotRepository() )->items( $order )[ $group ];
		$this->use_double( 'refund', 'lost_response' );
		$this->assertSame( 'lost', $this->refusal_of( fn() => $this->confirm( $order, self::units( $group, self::ONE_CABLE, true ), true ) )[0] );
		$this->use_double( 'refund', '' );

		// On the order screen they cannot be deleted.
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$answer = $this->ajax(
			'remove_order_item',
			array(
				'order_id'       => $order->get_id(),
				'order_item_ids' => array( $items['sleeve']->get_id() ),
			)
		);
		$this->assertStringContainsString( 'Nothing was deleted.', $answer['data']['error'] ?? '' );
		$this->assertCount( count( $order->get_items() ), wc_get_order( $order->get_id() )->get_items() );

		$order = wc_get_order( $order->get_id() );
		array_map( static fn( WC_Order_Item_Product $item ) => $order->remove_item( $item->get_id() ), $items );
		$order->save();

		if ( $is_recalculated ) {
			$order->calculate_totals();
		}

		$sold  = $this->stock();
		$order = $this->planner()->order( $order->get_id() );
		ob_start();
		( new RefundPanel( $this->planner() ) )->button( $order );
		$this->assertStringContainsString( 'answer needed', (string) ob_get_clean() );
		$account = $this->account( $order, $group );
		$form    = RefundPanel::form( array( $group => $account ), $group );
		$this->assertStringContainsString( 'Cab - Black × 1', $form );
		$this->assertStringContainsString( $is_recalculated ? 'WooCommerce cannot record it' : 'This records the refund here', $form );

		if ( $is_recalculated ) {
			$this->assertSame( array( 'no_room', '' ), $this->refusal_of( fn() => $this->planner()->settle( $order->get_id(), $account->attempts[0]->id, Verdict::Paid ) ) );
		}

		$receipt = $this->planner()->settle( $order->get_id(), $account->attempts[0]->id, $is_recalculated ? Verdict::Noted : Verdict::Paid );
		$order   = $this->planner()->order( $order->get_id() );
		$this->assertSame( $is_recalculated ? null : 5500, $receipt?->gross );
		$this->assertSame( $is_recalculated ? 0 : 5500, LiveCart::minor( $order->get_total_refunded() ) );
		$this->assertSame( array( false, 1, $sold ), array( $this->planner()->has_attempts( $order ), count( $this->paid_back() ), $this->stock() ) );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function totals(): array {
		return array(
			'the total is as it was' => array( false ),
			'the total is lower'     => array( true ),
		);
	}

	/**
	 * The units are taken when the order is paid. Until then, and later, a variation can get a stock of its own or lose it.
	 *
	 * @param bool $has_own Whether the variation still counts its units itself when they come back.
	 */
	#[DataProvider( 'owners' )]
	public function test_units_go_back_to_who_counted_them_at_the_payment( bool $has_own ): void {
		$this->use_double( 'gateway', 'lost_response' );
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() )->id;
		$this->submit( 'classic checkout', 'cwchoice_test' );
		$order = $this->placed_orders()[0];
		$this->use_double( 'gateway', 'paid' );
		$count = static function ( bool $alone ): void {
			wp_cache_flush();
			$black = wc_get_product( 101 );
			$black->set_manage_stock( $alone );
			$black->set_stock_quantity( $alone ? 50 : null );
			$black->save();
		};
		$count( true );
		wc_get_order( $order->get_id() )->payment_complete( 'test-' . $order->get_id() );
		$this->assertSame( array( 10, 48 ), array( $this->units_of( 100 ), $this->units_of( 101 ) ) );

		// Taken back, and taken again.
		wc_get_order( $order->get_id() )->update_status( 'cancelled' );
		wc_get_order( $order->get_id() )->update_status( 'processing' );
		$this->assertSame( array( 10, 48 ), array( $this->units_of( 100 ), $this->units_of( 101 ) ) );

		if ( ! $has_own ) {
			$count( false );
		}

		$choice  = new Choice( $group, Way::Whole, restocks: true );
		$preview = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$this->assertSame( $has_own ? array() : array( 'host' => Obstacle::Owner ), $preview->obstacles );
		$this->confirm( $order, $choice );
		$this->assertSame( array( 10, $has_own ? 50 : 10, 5 ), array( $this->units_of( 100 ), $this->units_of( 101 ), $this->units_of( 601 ) ) );
	}

	/**
	 * @return array<string, array{bool}>
	 */
	public static function owners(): array {
		return array(
			'the variation'    => array( true ),
			'its parent again' => array( false ),
		);
	}

	/** Money is returned by the provider only when staff chose that, and only when it can. */
	public function test_the_provider_is_only_asked_when_staff_want_it(): void {
		list( $order, $group ) = $this->buy();
		$this->confirm( $order, self::units( $group, self::ONE_CABLE ) );
		$this->assertSame( array(), $this->paid_back() );

		$this->use_double( 'refund', 'unsupported' );
		WC()->payment_gateways()->init();
		$this->assertNull( RefundPlanner::gateway( $order ) );
		$this->assertSame( array( 'no_gateway', '' ), $this->refusal_of( fn() => $this->confirm( $order, self::units( $group, self::ONE_CABLE ), true ) ) );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );
		$this->use_double( 'refund', '' );
		WC()->payment_gateways()->init();
	}

	/** Somebody refunded something between the preview and the confirmation. */
	public function test_a_confirmation_needs_the_order_of_the_preview(): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE );
		$preview               = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$other                 = $this->confirm( $order, self::units( $group, array( 'offer' => 1 ) ) );
		$confirm               = fn() => $this->planner()->create( $order->get_id(), $choice, $preview->version, wp_generate_uuid4(), false, '' );

		$this->assertSame( array( 'changed', '' ), $this->refusal_of( $confirm ) );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );

		// The same refund again is not the same order, either.
		wc_get_order( $other->refund_id )->delete( true );
		$this->assertCount( 0, $this->planner()->order( $order->get_id() )->get_refunds() );
		$this->assertNotSame( 0, $confirm()->refund_id );

		// What was confirmed has to be what was shown.
		$preview = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$this->assertSame( array( 'changed', '' ), $this->refusal_of( fn() => $this->planner()->create( $order->get_id(), self::units( $group, array( 'host' => 1 ) ), $preview->version, wp_generate_uuid4(), false, '' ) ) );
	}

	/** A browser that did not get the answer asks again. */
	public function test_the_same_confirmation_again_is_the_same_refund(): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE, true );
		$preview               = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$confirm               = fn() => $this->planner()->create( $order->get_id(), $choice, $preview->version, 'the-same-request', true, '' );
		$first                 = $confirm();

		$this->assertEquals( $first, $confirm() );
		$this->assertCount( 1, wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertCount( 1, $this->paid_back() );
		$this->assertSame( array( 9, 7, 4 ), array_values( $this->stock() ) );

		// The process died before it could say that everything is done.
		$refund = wc_get_order( $first->refund_id );
		$note   = RefundNote::of( $refund );
		( new RefundNote( $note->group, $note->request, $note->version, $note->way, $note->shares ) )->write( $refund );
		$refund->save();
		$this->assertFalse( $confirm()->is_done );
		$this->assertSame( array( $first->refund_id ), $this->account( $order, $group )->unfinished );
	}

	/** The shop sells in another currency now. The order stays in its own, down to the last minor unit. */
	#[DataProvider( 'currencies' )]
	public function test_an_order_in_another_currency( string $currency, int $decimals, int $now, string $amount, int $first, int $rest ): void {
		update_option( 'woocommerce_currency', $currency );
		update_option( 'woocommerce_price_num_decimals', (string) $decimals );
		update_option( 'woocommerce_ship_to_countries', 'disabled' );
		$this->next_request();
		list( $order, $group ) = $this->buy();
		update_option( 'woocommerce_currency', 'USD' );
		update_option( 'woocommerce_price_num_decimals', (string) $now );

		$receipt = $this->confirm( $order, new Choice( $group, Way::Amount, amount: $amount ), true );
		$this->assertSame( $first, $receipt->gross );
		$refund = wc_get_order( $receipt->refund_id );
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );
		$this->assertSame( array( $currency, (float) $amount ), array( $refund->get_currency(), (float) $refund->get_amount() ) );
		$this->assertSame( $rest, $this->confirm( $order, new Choice( $group, Way::Whole ), true )->gross );
		$order = $this->planner()->order( $order->get_id() );
		$this->assertSame( array( 'refunded', $first + $rest ), array( $order->get_status(), (int) round( (float) $order->get_total() * 10 ** $decimals ) ) );
		$this->assertEqualsWithDelta( 0, (float) $order->get_total() - (float) $order->get_total_refunded(), 0.00001 );
	}

	/**
	 * @return array<string, array{string, int, int, string, int, int}>
	 */
	public static function currencies(): array {
		return array(
			// 76, 18, 6, 5 and 16 with 8, 2, 1, 1 and 2 tax.
			'JPY, now two decimals' => array( 'JPY', 0, 2, '35', 35, 121 + 14 - 35 ),
			'KWD, now no decimals'  => array( 'KWD', 3, 0, '33.333', 33333, 121200 + 12120 - 33333 ),
			'USD, now with three'   => array( 'USD', 2, 3, '33.33', 3333, 12120 + 1212 - 3333 ),
		);
	}

	/** @param string $amount As the panel sends it. */
	#[DataProvider( 'wrong_amounts' )]
	public function test_a_wrong_amount_is_refused( string $amount ): void {
		list( $order, $group ) = $this->buy();
		$this->assertSame( array( 'amount', '' ), $this->refusal_of( fn() => $this->confirm( $order, new Choice( $group, Way::Amount, amount: $amount ) ) ) );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function wrong_amounts(): array {
		return array(
			'nothing'            => array( '' ),
			'zero'               => array( '0' ),
			'below zero'         => array( '-5' ),
			'too many decimals'  => array( '5.005' ),
			'more than was paid' => array( '133.33' ),
			'no number'          => array( 'five' ),
		);
	}

	/** A card that is included comes back without money. */
	public function test_a_free_part_goes_back_into_stock(): void {
		DefinitionStore::publish( 'lamp@1' );
		$selection                = json_decode( Selections::lamp( 2 ) );
		$selection->answers->card = 'include';
		$card                     = wc_get_product( 840 );
		$card->set_manage_stock( true );
		$card->set_stock_quantity( 5 );
		$card->save();
		$group = LiveCart::add( (string) wp_json_encode( $selection ) )->id;
		$order = $this->place( 'Store API', 'cwchoice_test' );
		$this->assertSame( 3, $this->units_of( 840 ) );
		$path = (string) current( array_filter( array_keys( ( new SnapshotRepository() )->items( $order )[ $group ] ), static fn( string $path ): bool => str_starts_with( $path, 'card' ) ) );

		$receipt = $this->confirm( $order, self::units( $group, array( $path => 1 ), true ) );
		$this->assertSame( array( 0, 4 ), array( $receipt->gross, $this->units_of( 840 ) ) );
		$this->assertSame( 1, $this->account( $order, $group )->balance->left[ $path ]->units );

		// Money first, and the units of what is left still come back.
		$this->confirm( $order, new Choice( $group, Way::Amount, amount: wc_format_decimal( $this->account( $order, $group )->most() / 100, 2 ) ) );
		$this->assertSame( array( Way::Units, Way::Whole ), $this->account( $order, $group )->ways() );
		$this->confirm( $order, new Choice( $group, Way::Whole, restocks: true ) );
		$this->assertSame( 5, $this->units_of( 840 ) );
		$this->assertTrue( $this->account( $order, $group )->balance->is_empty() );
	}

	/**
	 * Two kits of 25.00 with two ends from one shared stock for nothing, and a box that could be left out, filled with
	 * one end of 9.00 and two adapters of 18.00 each. 15 % off, 10 % tax. A kit comes back with its ends, and the box
	 * stays with the customer until somebody enters what is in it.
	 */
	public function test_a_kit_comes_back_with_its_parts_and_without_what_could_be_left_out(): void {
		$nodes = json_decode( DefinitionStore::fixture( 'kit@2' ) )->nodes;
		$box   = array(
			'id'          => 'gift',
			'kind'        => 'box',
			'label'       => 'Gift box',
			'required'    => false,
			'fill'        => array(
				'min' => 3,
				'max' => 3,
			),
			'source'      => array( 'products' => array( array( 'productId' => 203 ), array( 'productId' => 300 ) ) ),
			'price'       => array( 'mode' => 'catalog' ),
			'link'        => 'linked',
			'fulfillment' => 'loose',
		);
		DefinitionStore::publish( 'kit@2', array( 'nodes' => array( $nodes[0], $nodes[1], json_decode( (string) wp_json_encode( $box ) ) ) ) );

		$selection            = clone Vectors::get( 'K05' )->inputs[0];
		$selection->choices   = array( ...$selection->choices );
		$selection->choices[] = (object) array(
			'path'      => 'gift/a',
			'productId' => 203,
			'units'     => 1,
		);
		$selection->choices[] = (object) array(
			'path'      => 'gift/b',
			'productId' => 300,
			'units'     => 2,
		);
		$group                = LiveCart::add( Json::canonical( $selection ) )->id;
		$coupon               = new WC_Coupon();
		$coupon->set_props(
			array(
				'code'          => 'coupon',
				'discount_type' => 'percent',
				'amount'        => '15',
			)
		);
		$coupon->save();
		$this->assertTrue( WC()->cart->apply_coupon( 'coupon' ) );
		wc_clear_notices();
		$this->next_request();
		$order = $this->place( 'Store API', 'cwchoice_test' );
		$stock = fn(): array => array_map( $this->units_of( ... ), array( 200, 203, 300, 400 ) );
		$this->assertSame( array( 0, 3, 4, 1 ), $stock() );

		$account = $this->account( $order, $group );
		$this->assertSame( array( 'left', 'right' ), array_values( array_filter( array_keys( $account->items ), $account->schedule->goes_with_host( ... ) ) ) );
		$this->assertSame( 2, substr_count( RefundPanel::form( array( $group => $account ), $group ), 'data-cwchoice-each="1"' ) );
		$this->assertSame( 13090, $account->balance->gross() );

		$one_kit = array(
			'host'  => 1,
			'left'  => 1,
			'right' => 1,
		);
		$this->assertSame( 2338, $this->confirm( $order, self::units( $group, $one_kit, true ) )->gross );
		$this->assertSame( array( 2, 3, 4, 2 ), $stock() );
		$this->assertSame( 1683, $this->confirm( $order, self::units( $group, array( 'gift/b' => 1 ), true ) )->gross );
		$this->assertSame( array( 2, 3, 5, 2 ), $stock() );
		$this->assertSame( 9069, $this->confirm( $order, new Choice( $group, Way::Whole, restocks: true ) )->gross );
		$this->assertSame( array( 4, 5, 8, 3 ), $stock() );
		$this->assertSame( 1200, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) );
	}

	/** A unit that came back stays in stock when the refund is deleted. The next refund does not put it there again. */
	public function test_no_unit_goes_back_twice(): void {
		list( $order, $group ) = $this->buy();
		$first                 = $this->confirm( $order, self::units( $group, self::ONE_CABLE, true ) );
		$this->assertSame( array( 9, 7, 4 ), array_values( $this->stock() ) );
		wc_get_order( $first->refund_id )->delete( true );

		$choice = new Choice( $group, Way::Whole, restocks: true );
		$this->assertSame( array( 'host' => 1, 'sleeve' => 1, 'offer' => 1 ), $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice )->stocked ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- By path.
		$this->confirm( $order, $choice );
		$this->assertSame( array( 10, 8, 5 ), array_values( $this->stock() ) );
	}

	/**
	 * An extension fails after the units of a refund by hand went back, and WooCommerce deletes the refund. The units are
	 * in stock, so the next refund of the same units leaves the stock alone, and the one after that does not.
	 *
	 * @param bool $is_replay Whether staff confirm the same preview again, and not a new one.
	 */
	#[DataProvider( 'second_tries' )]
	public function test_a_refund_by_hand_that_failed_late_puts_its_units_back_once( bool $is_replay, bool $restocks ): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE, true );
		$version               = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice )->version;
		$confirm               = fn(): Receipt => $this->planner()->create( $order->get_id(), $choice, $version, 'the-same-request', false, '' );
		$fail                  = static function (): void {
			throw new RuntimeException( 'An extension failed.' );
		};

		add_action( 'woocommerce_order_refunded', $fail );
		$this->assertSame( array_fill( 0, 2, array( 'failed', 'An extension failed.' ) ), array( $this->refusal_of( $confirm ), $this->refusal_of( $confirm ) ) );
		remove_action( 'woocommerce_order_refunded', $fail );
		$this->assertSame( array( 9, 7, 4 ), array_values( $this->stock() ) );
		$this->assertSame( array(), wc_get_order( $order->get_id() )->get_refunds() );

		$receipt = $is_replay ? $confirm() : $this->confirm( $order, self::units( $group, self::ONE_CABLE, $restocks ) );
		$this->assertSame( array( 5500, true, true ), array( $receipt->gross, $receipt->is_done, $receipt->is_stocked ) );
		$this->assertSame( array( 9, 7, 4 ), array_values( $this->stock() ) );

		$this->confirm( $order, new Choice( $group, Way::Whole, restocks: true ) );
		$this->assertCount( 2, wc_get_order( $order->get_id() )->get_refunds() );
		$this->assertSame( array( 10, 8, 5 ), array_values( $this->stock() ) );
	}

	/**
	 * @return array<string, array{bool, bool}> The second: whether the new preview puts units back into stock.
	 */
	public static function second_tries(): array {
		return array(
			'the same confirmation'           => array( true, true ),
			'a new preview'                   => array( false, true ),
			'a new preview without the stock' => array( false, false ),
		);
	}

	/**
	 * The order names another product, or somebody else counts the units since. The money goes back, the units do not,
	 * and a preview from before is not carried out.
	 *
	 * @param callable(WC_Order, array<string, WC_Order_Item_Product>): void $change
	 */
	#[DataProvider( 'moved_stock' )]
	public function test_a_refund_puts_units_back_only_where_they_were_taken_from( callable $change, string $path, Obstacle $obstacle ): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE + array( 'offer' => 1 ), true );
		$look                  = fn(): Preview => $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$before                = $look();
		$this->patch_catalog( array( 300 => array( 'active' => 9900 ) ) );
		$adapter = wc_get_product( 300 );
		$adapter->set_name( 'Another name' );
		$adapter->set_sku( 'ANOTHER-SKU' );
		$adapter->save();
		$this->assertSame( $before->version, $look()->version, 'A new name, SKU or price is still the same product' );

		$change( $order, ( new SnapshotRepository() )->items( $order )[ $group ] );
		$stock = fn(): array => $this->stock() + array( 101 => $this->units_of( 101 ) );
		$sold  = $stock();
		$this->assertSame( array( 'changed', '' ), $this->refusal_of( fn() => $this->planner()->create( $order->get_id(), $choice, $before->version, wp_generate_uuid4(), true, '' ) ) );
		$this->assertSame( array( $sold, array() ), array( $stock(), $this->paid_back() ) );

		$after = $look();
		$this->assertSame( array( $path => $obstacle ), $after->obstacles );
		$this->assertSame( array_diff_key( $before->stocked, array( $path => 0 ) ), $after->stocked );
		$this->assertStringContainsString( 'Not put back into stock: ', RefundPanel::preview( $order, $after ) );
		$this->confirm( $order, $choice, true );
		$this->assertSame( array( array( '72.82', 'Damaged' ) ), $this->paid_back() );
		$back  = array( 'host' => 100, 'sleeve' => 601, 'offer' => 300 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- By path.
		$owner = $back[ $path ];

		foreach ( $back as $product_id ) {
			$sold[ $product_id ] += $product_id === $owner ? 0 : 1;
		}

		// Black counts its units with the cable, or alone.
		$sold[101] = 'host' === $path && Obstacle::Owner === $obstacle ? 50 : $sold[100];
		$this->assertSame( $sold, $stock() );
	}

	/**
	 * @return array<string, array{callable, string, Obstacle}> The change, the line that it is about, and what stops it.
	 */
	public static function moved_stock(): array {
		return array(
			'another product'        => array(
				function ( WC_Order $order, array $items ): void {
					wp_set_current_user( (int) username_exists( 'admin' ) );
					$request = new WP_REST_Request( 'PUT', "/wc/v3/orders/{$order->get_id()}" );
					$request->set_body_params( array( 'line_items' => array( array( 'id' => $items['offer']->get_id(), 'product_id' => 601 ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One item.
					self::assertSame( 200, rest_do_request( $request )->get_status() );
				},
				'offer',
				Obstacle::Product,
			),
			'another variation'      => array(
				static function ( WC_Order $order, array $items ): void {
					$items['host']->set_variation_id( 102 );
					$items['host']->save();
				},
				'host',
				Obstacle::Product,
			),
			'a variation of its own' => array(
				static function (): void {
					$black = wc_get_product( 101 );
					$black->set_manage_stock( true );
					$black->set_stock_quantity( 50 );
					$black->save();
				},
				'host',
				Obstacle::Owner,
			),
		);
	}

	/** Two configured products of one order have nothing to do with each other. */
	public function test_each_group_has_its_own_balance(): void {
		DefinitionStore::publish( 'cable@7' );
		$first  = LiveCart::add( Selections::cable() )->id;
		$second = LiveCart::add( Selections::cable( 1, array( 'label' => 'SHOP' ), false ) )->id;
		$order  = $this->place( 'classic checkout', 'cwchoice_test' );
		$form   = fn( string $group ): string => RefundPanel::form( $this->planner()->accounts( $this->planner()->order( $order->get_id() ) ), $group );
		$this->assertStringContainsString( ">1. Cab - Black × 2</option><option value=\"$second\" selected='selected'>2. Cab - Black × 1</option>", $form( $second ) );

		$this->confirm( $order, new Choice( $first, Way::Whole ) );
		$this->assertSame( array(), $this->account( $order, $first )->ways() );
		$this->assertStringContainsString( 'Everything has been refunded.', $form( $first ) );
		$this->assertSame( self::ALL, $this->account( $order, $second )->ways() );
		$this->confirm( $order, new Choice( $second, Way::Whole ) );
		$this->assertSame( 1200, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) );
	}

	/** Prices, names and choices of today do not change what was paid. */
	public function test_later_changes_of_the_shop_do_not_change_the_preview(): void {
		list( $order, $group ) = $this->buy();
		$choice                = self::units( $group, self::ONE_CABLE, true );
		$before                = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$this->patch_catalog(
			array(
				101 => array( 'active' => 9900 ),
				600 => array( 'active' => 100 ),
			)
		);
		DefinitionStore::open()->pause( 'cable', DefinitionStore::open()->find( 'cable' )->lock_version );
		$after = $this->planner()->preview( $this->planner()->order( $order->get_id() ), $choice );
		$this->assertSame( array( $before->version, $before->gross() ), array( $after->version, $after->gross() ) );
	}

	/**
	 * @return array{WC_Order, string} The order of some cables, and their group.
	 */
	private function buy( string $channel = 'classic checkout', int $quantity = 2, int $percent = 0 ): array {
		if ( null === DefinitionStore::open()->find( 'cable' ) ) {
			DefinitionStore::publish( 'cable@7' );
		}

		$group = LiveCart::add( Selections::cable( $quantity ) )->id;

		if ( $percent > 0 ) {
			$coupon = new WC_Coupon();
			$coupon->set_props(
				array(
					'code'          => 'coupon',
					'discount_type' => 'percent',
					'amount'        => (string) $percent,
				)
			);
			$coupon->save();
			$this->assertTrue( WC()->cart->apply_coupon( 'coupon' ) );
			wc_clear_notices();
		}

		$this->next_request();

		return array( $this->place( $channel, 'cwchoice_test' ), $group );
	}

	private function assert_only_an_amount( WC_Order $order, string $group, Cause $cause, string $about, int $most ): void {
		$account = $this->account( $order, $group );
		$this->assertEquals( array( new Doubt( $cause, $about ) ), $account->doubts );
		$this->assertSame( array( array( Way::Amount ), $most ), array( $account->ways(), $account->most() ) );
		$amount = static fn( int $minor ): Choice => new Choice( $group, Way::Amount, amount: wc_format_decimal( $minor / 100, 2 ) );
		$this->assertSame( array( 'amount', '' ), $this->refusal_of( fn() => $this->confirm( $order, $amount( $most + 1 ) ) ) );
		$this->confirm( $order, $amount( $most ) );
		$this->assertSame( 0, LiveCart::minor( wc_get_order( $order->get_id() )->get_remaining_refund_amount() ) );
		$this->assertSame( array( 0, false ), array( $this->account( $order, $group )->most(), in_array( Way::Amount, $this->account( $order, $group )->ways(), true ) ) );
	}

	/**
	 * Refund lines at the screen of WooCommerce.
	 *
	 * @param array<string, array{units: int, net: int, taxes: array<int, int>}> $given By path.
	 */
	private function refund_natively( WC_Order $order, string $group, array $given, int $decimals = 2 ): int {
		$items = ( new SnapshotRepository() )->items( $order )[ $group ];
		$text  = static fn( int $minor ): string => bcdiv( (string) $minor, bcpow( '10', (string) $decimals ), $decimals );
		$lines = array();

		foreach ( $given as $path => $line ) {
			$lines[ $items[ $path ]->get_id() ] = array(
				'qty'          => $line['units'],
				'refund_total' => $text( $line['net'] ),
				'refund_tax'   => array_map( $text, $line['taxes'] ),
			);
		}

		$refund = wc_create_refund(
			array(
				'order_id'   => $order->get_id(),
				'amount'     => $text( self::sum( $given ) ),
				'line_items' => $lines,
			)
		);
		$this->assertInstanceOf( WC_Order_Refund::class, $refund );

		return $refund->get_id();
	}

	/**
	 * What the last of some units had cost.
	 *
	 * @return array{net: int, taxes: array<int, int>}
	 */
	private function share( WC_Order $order, string $group, string $path, int $units ): array {
		$paid = ( new SnapshotRepository() )->read( $order, $group )->lines()[ $path ]['item']['paid'];

		return array(
			'net'   => intdiv( $paid['net'], $units ),
			'taxes' => array_map( static fn( int $tax ): int => intdiv( $tax, $units ), $paid['taxes'] ),
		);
	}

	/** @param array<string, array{units: int, net: int, taxes: array<int, int>}> $given */
	private static function sum( array $given ): int {
		return array_sum( array_map( static fn( array $line ): int => $line['net'] + array_sum( $line['taxes'] ), $given ) );
	}

	private static function rate( WC_Order $order ): int {
		$tax = current( $order->get_items( 'tax' ) );

		return $tax instanceof WC_Order_Item_Tax ? $tax->get_rate_id() : 0;
	}

	/**
	 * @return list<array{string, string}> Amount and reason of what the provider returned.
	 */
	private function paid_back(): array {
		return array_map( static fn( array $entry ): array => array( $entry['amount'], $entry['reason'] ), array_values( array_filter( Log::read( 'gateway' ), static fn( array $entry ): bool => 'refund' === $entry['event'] ) ) );
	}

	/**
	 * @return array<int, int|null>
	 * @phpstan-impure
	 */
	private function stock(): array {
		return array_map( $this->units_of( ... ), array( 100 => 100, 300 => 300, 601 => 601 ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- By product.
	}

	/** @phpstan-impure */
	private function units_of( int $product_id ): ?int {
		wp_cache_flush();

		return wc_get_product( $product_id )->get_stock_quantity();
	}

	/**
	 * @return array<string, array{Vector, string}>
	 */
	private static function vector( string $id ): array {
		$sets = array();

		foreach ( self::CHANNELS as $channel ) {
			$sets[ "$id, $channel" ] = array( Vectors::get( $id ), $channel );
		}

		return $sets;
	}
}
