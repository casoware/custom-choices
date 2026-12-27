<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Automattic\WooCommerce\Utilities\FeaturesUtil;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Order\Snapshot;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Coupon;
use WC_Form_Handler;
use WC_Meta_Box_Order_Items;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WP_Error;

/** What an order keeps of the groups in the cart, through both checkouts, and what people see of it. */
final class OrderTest extends StoreTestCase {
	use PlacesOrders;

	/**
	 * Totals of the vector, up to the amounts in the database.
	 */
	#[DataProvider( 'vectors' )]
	public function test_a_vector_up_to_the_stored_order( Vector $vector, string $channel ): void {
		$this->patch_catalog( $vector->catalog );
		$key = $vector->inputs[0]->definitionRevision;
		DefinitionStore::publish( $key, get_object_vars( $vector->documents[ $key ] ) );
		$group = LiveCart::add( Json::canonical( $vector->inputs[0] ) );
		$plan  = LiveCart::quotes()->again( $group->selection, $group->id )->plan;
		$this->next_request();

		$order    = $this->place( $channel );
		$snapshot = $this->snapshot( $order, $group->id );
		$items    = ( new SnapshotRepository() )->items( $order );

		$this->assertSame( array( $group->id ), array_keys( $items ) );
		$this->assertSame( $vector->expect['rows'], self::rows( $items[ $group->id ] ) );
		$this->assertSame( $vector->expect['preCouponSubtotal'], LiveCart::minor( $order->get_subtotal() ) );

		// The same in the snapshot, together with everything that the plan said.
		$this->assertSame( $vector->expect['lines'], array_column( $snapshot->lines(), 'amount', 'path' ) );
		$this->assertSame( $vector->expect['preCouponSubtotal'], $snapshot->data['subtotal'] );
		$this->assertSame( $vector->expect['demand'], $this->demand( $snapshot ) );

		foreach ( $snapshot->lines() as $path => $line ) {
			$tax = LiveCart::minor( $items[ $group->id ][ $path ]->get_total_tax() );
			$this->assertSame( array( $line['amount'], $line['amount'], 0, $tax ), array( $line['item']['subtotal'], $line['item']['total'], $line['item']['discount'], $line['item']['totalTax'] ) );
			$this->assertSame( array( $tax ), array_column( $line['item']['taxes'], 'total' ) );
		}

		$recorded = json_decode( (string) wp_json_encode( $plan->to_array() ), true );

		foreach ( array( 'selection', 'contentHashes', 'answers', 'adjustments', 'packages', 'planFingerprint', 'quoteFingerprint', 'currency', 'decimals', 'priceList' ) as $key ) {
			$this->assertEquals( $recorded[ $key ], $snapshot->data[ $key ], $key );
		}

		$outcomes = array_column( $snapshot->answers(), 'outcome', 'path' );

		foreach ( $vector->expect['recordedAnswers'] ?? array() as $path => $expected ) {
			$this->assertSame( $expected['outcome'], $outcomes[ $path ] );
		}

		$this->assertSame( $vector->expect['demand'], $this->reduced_stock( $order ), 'Items of a group are ordinary items for the stock' );
		$this->assert_only_exact_numbers( $snapshot->data );
		$this->assertSame( $snapshot->to_json(), Json::canonical( json_decode( $snapshot->to_json() ) ) );
	}

	/**
	 * @return array<string, array{Vector, string}>
	 */
	public static function vectors(): array {
		$sets = array();

		foreach ( Vectors::for_test( 'tests/integration/OrderTest.php::test_a_vector_up_to_the_stored_order' ) as $name => $set ) {
			foreach ( self::CHANNELS as $channel ) {
				$sets[ "$name, $channel" ] = array( $set[0], $channel );
			}
		}

		return $sets;
	}

	/** One definition for the cable, and one for the whole store that finds it too. */
	#[DataProvider( 'channels' )]
	public function test_two_definitions_on_one_host_are_bought_as_one_group( string $channel ): void {
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish(
			'mat@1',
			array(
				'priority' => -1,
				'targets'  => (object) array(
					'include' => array( (object) array( 'all' => true ) ),
					'exclude' => array(),
				),
			)
		);
		$selection = json_decode( Selections::cable() );

		$selection->definitionRevision = 'mat@1+cable@7';
		$selection->answers->mounting  = 'loose';

		$shop = $this->shop( $channel );
		$shop->quote( 'both', Json::canonical( $selection ) );
		$this->assertSame( array(), $shop->commit( 'both' )->messages );

		$groups = LiveCart::rows();
		$this->assertCount( 1, $groups );
		$group = (string) array_key_first( $groups );
		$this->next_request();

		$order    = $this->place( $channel );
		$snapshot = $this->snapshot( $order, $group );
		$rows     = array(
			array( 'host', 101, 2, 7600 ),
			array( 'clip', 810, 2, 800 ),
			array( 'length', 600, 2, 1800 ),
			array( 'sleeve', 601, 2, 600 ),
			array( 'setup', 602, 1, 500 ),
			array( 'offer', 300, 1, 1620 ),
		);

		$this->assertSame( $rows, $groups[ $group ] );
		$this->assertSame( $rows, self::rows( ( new SnapshotRepository() )->items( $order )[ $group ] ) );
		$this->assert_recorded( array( $group ), $order );
		$this->assertSame( array( 'cable@7', 'mat@1' ), array_keys( $snapshot->data['contentHashes'] ) );
		$this->assertSame( array( 12920, 12920 ), array( $snapshot->data['subtotal'], LiveCart::minor( $order->get_subtotal() ) ) );
		$this->assertSame( array( 'mounting', 'length', 'sleeve', 'label' ), array_column( $snapshot->answers(), 'path' ) );
		$this->assertSame(
			array(
				100 => 2,
				300 => 1,
				601 => 2,
				810 => 2,
			),
			$this->reduced_stock( $order )
		);
	}

	public function test_the_instruction_of_an_option_without_a_product_is_kept(): void {
		DefinitionStore::publish( 'lamp@1' );
		$group  = LiveCart::add( Selections::lamp( 1, 'base' ) );
		$answer = $this->snapshot( $this->place( 'Store API' ), $group->id )->answers()[0];

		$this->assertSame( array( 'mounting', 'base', array( 'Base' ), array( 'Supplied bracket' ) ), array( $answer['path'], $answer['outcome'], $answer['labels'], $answer['instructions'] ) );
	}

	/**
	 * V15 and V33 the whole way: the shopper is asked for the color of the shade, and the answer is on every later
	 * screen. The variation itself has none, because it stands for all colors.
	 */
	#[DataProvider( 'channels' )]
	public function test_a_child_attribute_that_the_shopper_chose_is_kept( string $channel ): void {
		DefinitionStore::publish( 'lamp@1' );
		$selection = Vectors::copy( Vectors::get( 'V15' )->inputs[0] );
		$shop      = $this->shop( $channel );
		$shop->quote( 'open', Json::canonical( $selection ) );
		$refused = $shop->commit( 'open' );

		$this->assertNotSame( array(), $refused->messages );
		$this->assertSame( 'Store API' === $channel ? 'missing_attribute' : null, $refused->issues[0]['error'] ?? null );
		$this->assertSame( array(), LiveCart::rows() );

		$selection->bindingAttributes = (object) array( 'shade' => (object) array( 'pa_color' => 'blue' ) );
		$shop->quote( 'blue', Json::canonical( $selection ) );
		$this->assertSame( array(), $shop->commit( 'blue' )->messages );
		$group = (string) array_key_first( LiveCart::rows() );
		$this->next_request();
		$row = WC()->cart->get_cart()[ LiveCart::key( $group, 'shade' ) ];
		$this->assertSame( array( 830, 831, array( 'attribute_pa_color' => 'blue' ) ), array( $row['product_id'], $row['variation_id'], $row['variation'] ) );

		$order = $this->place( $channel );
		$item  = ( new SnapshotRepository() )->items( $order )[ $group ]['shade'];
		$line  = $this->snapshot( $order, $group )->lines()['shade'];

		$this->assertSame( array( 830, 831, 'blue' ), array( $item->get_product_id(), $item->get_variation_id(), $item->get_meta( 'pa_color' ) ) );
		$this->assertSame( array( 830, 831, array( 'pa_color' => 'blue' ) ), array( $line['product']['productId'], $line['product']['variationId'], $line['product']['attributes'] ) );
		$this->assertSame( 4200, LiveCart::minor( $order->get_subtotal() ) );

		foreach ( array( $this->page( $order ), $this->email( $order ), $this->email( $order, true ), $this->staff_screen( $order ) ) as $html ) {
			$this->assertStringContainsString( 'Blue', self::text( $html ) );
		}
	}

	/**
	 * Two lines of one group that take from the same stock count together, in the cart and at the checkout, and the
	 * order reduces the stock by both.
	 *
	 * @param array<string, mixed> $first  Product of the first line.
	 * @param array<string, mixed> $second Product of the second line.
	 */
	#[DataProvider( 'shared_stock' )]
	public function test_two_lines_on_one_stock_count_together( string $channel, array $first, array $second ): void {
		$this->patch_catalog( array( 203 => array( 'stock' => 4 ) ) );
		$binding = static fn( string $role, array $product ): object => (object) array(
			'role'        => $role,
			'units'       => (object) array(
				'per'   => 'host',
				'count' => 1,
			),
			'price'       => (object) array( 'mode' => 'catalog' ),
			'fulfillment' => 'loose',
			...$product,
		);
		$nodes   = json_decode( DefinitionStore::fixture( 'lamp@1' ) )->nodes;

		$nodes[0]->options[0]->outcome  = 'bindings';
		$nodes[0]->options[0]->bindings = array( $binding( 'one', $first ), $binding( 'two', $second ) );
		DefinitionStore::publish( 'lamp@1', array( 'nodes' => $nodes ) );
		$owner = wc_get_product( $first['variationId'] ?? $first['productId'] )->get_stock_managed_by_id();
		$shop  = $this->shop( $channel );

		// Four in stock: enough for either line of three lamps, and not for both.
		$shop->quote( 'three', Selections::lamp( 3, 'none' ) );
		$refused = $shop->commit( 'three' );
		$this->assertNotSame( array(), $refused->messages );
		$this->assertSame( 'Store API' === $channel ? array( 'insufficient_stock', $owner ) : null, null === $refused->issues ? null : array( $refused->issues[0]['error'], $refused->issues[0]['owner'] ) );
		$this->assertSame( array(), LiveCart::rows() );

		$shop->quote( 'two', Selections::lamp( 2, 'none' ) );
		$this->assertSame( array(), $shop->commit( 'two' )->messages );
		wc_update_product_stock( $owner, 3 );
		$this->next_request();
		$this->assertStringContainsString( 'stock', $this->submit( $channel, 'cod' ) );
		$this->assertSame( array(), $this->placed_orders() );

		wc_update_product_stock( $owner, 4 );
		$this->next_request();
		$order = $this->place( $channel );
		$this->assertSame(
			array(
				$owner => 4,
				800    => 2,
			),
			$this->reduced_stock( $order )
		);
		$this->assertSame( 0, wc_get_product( $owner )->get_stock_quantity() );
	}

	/**
	 * @return array<string, array{string, array<string, mixed>, array<string, mixed>}>
	 */
	public static function shared_stock(): array {
		$end  = static fn( int $id, string $side ): array => array(
			'productId'   => 200,
			'variationId' => $id,
			'attributes'  => (object) array( 'pa_end' => $side ),
		);
		$sets = array();

		foreach ( self::CHANNELS as $channel ) {
			$sets[ "two variations that count at their parent, $channel" ] = array( $channel, $end( 201, 'left' ), $end( 202, 'right' ) );
			$sets[ "one product twice, $channel" ]                         = array( $channel, array( 'productId' => 203 ), array( 'productId' => 203 ) );
		}

		return $sets;
	}

	/** A refund has to know which lines shrink with each returned unit. */
	public function test_a_line_says_whether_each_unit_of_the_host_has_a_share(): void {
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() );
		$lines = $this->snapshot( $this->place( 'Store API' ), $group->id )->lines();

		$this->assertSame(
			array(
				'host'   => true,
				'length' => true,
				'sleeve' => true,
				'setup'  => false,
				'offer'  => false,
			),
			array_column( $lines, 'perHost', 'path' )
		);
		$this->assertSame( array( 'catalog', 'catalog', 'catalog', 'catalog', 'percentPayable' ), array_column( $lines, 'priceMode' ) );
		$this->assertSame( array( 'host', 'virtual', 'installed', 'virtual', 'loose' ), array( 'host', ...array_slice( array_column( $lines, 'fulfillment' ), 1 ) ) );
	}

	/** The Store API creates a draft before it checks the address, and writes it again from the changed cart. */
	public function test_a_rebuilt_draft_describes_the_cart_of_today(): void {
		list( $cable, $lamp ) = $this->two_groups();
		$this->assertStringContainsString( 'city', strtolower( $this->submit( 'Store API', 'cod', array( 'city' => '' ) ) ) );
		$this->next_request();

		$draft = wc_get_orders( array( 'status' => 'checkout-draft' ) )[0];
		$old   = array_keys( $draft->get_items() );
		$this->assert_recorded( array( $cable, $lamp ), $draft );

		$this->change_both( $cable, $lamp );
		$order = $this->place( 'Store API' );

		$this->assertSame( $draft->get_id(), $order->get_id() );
		$this->assert_only_the_changed_cable( $order, $cable );
		$this->assertSame( array(), array_intersect( $old, array_keys( $order->get_items() ) ), 'All items are new' );
	}

	/** WooCommerce leaves an unpaid order alone when the cart is another one, so both tell what they were made from. */
	#[DataProvider( 'channels' )]
	public function test_a_changed_cart_after_a_declined_payment_is_another_order( string $channel ): void {
		list( $cable, $lamp ) = $this->two_groups();
		$this->use_double( 'gateway', 'declined_once' );
		$this->assertSame( 'The payment was declined.', $this->submit( $channel, 'cwchoice_test' ) );
		$this->next_request();
		$this->change_both( $cable, $lamp );
		$order = $this->place( $channel );
		$first = $this->placed_orders()[0];

		$this->assertNotSame( $first->get_id(), $order->get_id() );
		$this->assert_recorded( array( $cable, $lamp ), $first );
		$this->assertSame( 2, $this->snapshot( $first, $cable )->data['selection']['quantity'] );
		$this->assert_only_the_changed_cable( $order, $cable );
	}

	/** Without a change, the second attempt writes the same bytes. */
	#[DataProvider( 'channels' )]
	public function test_a_repeated_payment_keeps_the_snapshot( string $channel ): void {
		DefinitionStore::publish( 'cable@7' );
		$this->use_double( 'gateway', 'declined_once' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$this->assertSame( 'The payment was declined.', $this->submit( $channel, 'cwchoice_test' ) );
		$this->next_request();
		$before = $this->snapshot( $this->placed_orders()[0], $group->id )->to_json();
		$order  = $this->place( $channel, 'cwchoice_test' );

		$this->assertCount( 1, $this->placed_orders() );
		$this->assertSame( $before, $this->snapshot( $order, $group->id )->to_json() );
		$this->assertCount( 5, ( new SnapshotRepository() )->items( $order )[ $group->id ] );
	}

	/**
	 * With the same cart, WooCommerce goes on with the lines of the unpaid order. Only staff can have changed them, and
	 * nobody pays a total that no page has shown.
	 */
	public function test_what_staff_left_of_an_unpaid_order_can_be_paid_where_it_is_shown(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->use_double( 'gateway', 'declined_once' );
		$snapshots = new SnapshotRepository();
		$decline   = function () use ( $snapshots ): array {
			$group = LiveCart::add( Selections::cable() );
			$this->next_request();
			$this->assertSame( 'The payment was declined.', $this->submit( 'Store API', 'cwchoice_test' ) );
			$this->next_request();
			$orders = $this->placed_orders();
			$order  = end( $orders );

			return array( $group->id, $order, $snapshots->items( $order )[ $group->id ] );
		};

		list( $group, $order, $items ) = $decline();

		$before = $this->snapshot( $order, $group )->to_json();
		$items['host']->set_total( '60' );
		$items['host']->save();
		$order->remove_item( $items['sleeve']->get_id() );
		$order->save();

		// Neither a second attempt nor an order from an earlier version of the plugin slips through.
		foreach ( array( 'stopped', 'stopped again', 'without a record' ) as $attempt ) {
			$message = $this->submit( 'Store API', 'cwchoice_test' );
			$this->assertStringContainsString( 'Your order was changed: it costs $121.12 now, not $145.32. You have not been charged. Changed: Cab - Black. Removed: Sleeve Blk. <a href="http', $message, $attempt );
			$this->next_request();
			$order = wc_get_order( $order->get_id() );

			if ( 'stopped again' === $attempt ) {
				$order->delete_meta_data( '_cwchoice_recorded_total' );
				$order->save();
			}
		}

		$open = $this->payment_page( $order );
		$this->assertSame( 'USD 12112', $open['cwchoice_total'] );
		$snapshots->items( $order )[ $group ]['length']->set_total( '100' );
		$order->calculate_totals();
		$this->next_request();
		$this->assertStringContainsString( 'This order was changed after you opened the page', $this->pay( $order, $open ) );
		$this->next_request();
		$this->assertSame( array( 'decline' ), array_column( Log::read( 'gateway' ), 'event' ) );
		$this->assertSame( '', $this->pay( $order, $this->payment_page( $order ) ) );
		$this->next_request();
		$paid = wc_get_order( $order->get_id() );

		$this->assertSame( array( $order->get_id(), 'processing' ), array( $this->placed_orders()[0]->get_id(), $paid->get_status() ) );
		$this->assertSame( array( '145.32', '211.32' ), array_column( Log::read( 'gateway' ), 'total' ) );
		$this->assertSame( array( 'host', 'length', 'setup', 'offer' ), array_keys( $snapshots->items( $paid )[ $group ] ) );
		$this->assertSame( '60', $snapshots->items( $paid )[ $group ]['host']->get_total() );
		$this->assertSame( $before, $this->snapshot( $paid, $group )->to_json(), 'The record is what was bought' );

		// An extension does the same during the second attempt: refused, and the attempt after it costs what the cart says.
		WC()->cart->empty_cart();
		list( $group, $order ) = $decline();

		$lower = static function ( WC_Order $order ): void {
			foreach ( ( new SnapshotRepository() )->items( $order ) as $items ) {
				$items['host']->set_total( '1' );
				$items['host']->save();
			}
		};
		add_action( 'woocommerce_store_api_checkout_update_order_meta', $lower );
		$this->assertStringContainsString( 'Your cart changed while the order was created', $this->submit( 'Store API', 'cwchoice_test' ) );
		remove_action( 'woocommerce_store_api_checkout_update_order_meta', $lower );
		$this->next_request();
		$this->assertSame( 'The payment was declined.', $this->submit( 'Store API', 'cwchoice_test' ), 'The first attempt of an order of its own' );

		$orders = $this->placed_orders();
		$last   = end( $orders );
		$this->assertNotSame( $order->get_id(), $last->get_id() );
		$this->assertSame( WC()->cart->get_total( 'edit' ), $last->get_total( 'edit' ) );
		$this->assertSame( array( 'decline', 'charge', 'decline', 'decline' ), array_column( Log::read( 'gateway' ), 'event' ) );
	}

	/**
	 * The payment page of an order, as the customer opens it.
	 *
	 * @return array<string, string> The hidden fields of the form.
	 */
	private function payment_page( WC_Order $order ): array {
		$GLOBALS['wp']->query_vars['order-pay'] = $order->get_id();

		$_GET = array(
			'pay_for_order' => 'true',
			'key'           => $order->get_order_key(),
		);
		preg_match_all( '/<input type="hidden"[^>]* name="([^"]+)" value="([^"]*)"/', do_shortcode( '[woocommerce_checkout]' ), $fields );

		return array_combine( $fields[1], $fields[2] );
	}

	/**
	 * @param array<string, string> $fields See payment_page().
	 * @return string What the customer is told instead of the payment. Empty when the order was paid.
	 */
	private function pay( WC_Order $order, array $fields ): string {
		$_GET     = array( 'key' => $order->get_order_key() );
		$_POST    = $fields + array( 'payment_method' => 'cwchoice_test' );
		$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
		$answer   = $this->capture( static fn() => WC_Form_Handler::pay_action() );
		$notices  = implode( ' ', array_column( wc_get_notices( 'error' ), 'notice' ) );
		wc_clear_notices();

		unset( $GLOBALS['wp']->query_vars['order-pay'] );
		$_GET  = array();
		$_POST = array();

		return null === $answer['redirect'] ? "Not paid. $notices" : $notices;
	}

	#[DataProvider( 'channels' )]
	public function test_an_order_without_a_build_gets_nothing( string $channel ): void {
		WC()->cart->add_to_cart( 300 );
		$this->next_request();
		$order = $this->place( $channel );

		$this->assert_recorded( array(), $order );
		$this->assertSame( '', current( $order->get_items() )->get_meta( '_cwchoice_group' ) );
	}

	/** An extension that changes the lines after the check would make the record wrong. */
	#[DataProvider( 'channels' )]
	public function test_an_order_that_differs_from_the_plan_is_refused( string $channel ): void {
		DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		$this->next_request();
		add_action(
			'woocommerce_checkout_create_order_line_item',
			static function ( WC_Order_Item_Product $item ): void {
				if ( 601 === $item->get_product_id() ) {
					$item->set_quantity( 1 );
				}
			},
			20
		);
		$message = $this->submit( $channel, 'cod' );

		$this->assertStringContainsString( 'Your cart changed while the order was created', $message );
		$this->assertSame( array(), $this->placed_orders() );
		$this->assertCount( 5, WC()->cart->get_cart() );
	}

	/** An extension that creates orders itself may leave out the checks of the cart. */
	#[DataProvider( 'damages' )]
	public function test_a_damaged_group_never_becomes_ordinary_items( mixed $claim ): void {
		DefinitionStore::publish( 'cable@7' );
		$group    = LiveCart::add( Selections::cable() );
		$key      = LiveCart::key( $group->id, 'sleeve' );
		$contents = WC()->cart->get_cart_contents();

		$contents[ $key ]['cwchoice'] = $claim;
		WC()->cart->set_cart_contents( $contents );

		$this->assertInstanceOf( WP_Error::class, WC()->checkout()->create_order( array( 'payment_method' => 'cod' ) ) );
		$this->assertSame( array(), $this->placed_orders() );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function damages(): array {
		return array(
			'no claim that can be read' => array( null ),
			'another group'             => array(
				array(
					'group' => 'other',
					'path'  => 'sleeve',
				),
			),
		);
	}

	/** Coupons and taxes are those of WooCommerce, line by line. */
	#[DataProvider( 'channels' )]
	public function test_discounts_and_included_taxes_are_kept( string $channel ): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		DefinitionStore::publish( 'cable@7' );
		$coupon = new WC_Coupon();
		$coupon->set_code( 'ten' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();
		$group = LiveCart::add( Selections::cable() );
		WC()->cart->apply_coupon( 'ten' );
		wc_clear_notices();
		$this->next_request();
		$order    = $this->place( $channel );
		$snapshot = $this->snapshot( $order, $group->id );

		$this->assertTrue( $snapshot->data['taxIncluded'] );

		foreach ( ( new SnapshotRepository() )->items( $order )[ $group->id ] as $path => $item ) {
			$kept = $snapshot->lines()[ $path ]['item'];
			$this->assertSame(
				array( LiveCart::minor( $item->get_subtotal() ), LiveCart::minor( $item->get_total() ), LiveCart::minor( $item->get_subtotal_tax() ), LiveCart::minor( $item->get_total_tax() ) ),
				array( $kept['subtotal'], $kept['total'], $kept['subtotalTax'], $kept['totalTax'] )
			);
			$this->assertSame( $kept['subtotal'] - $kept['total'], $kept['discount'] );
			$this->assertGreaterThan( 0, $kept['discount'] );
			$this->assertEqualsWithDelta( $snapshot->lines()[ $path ]['amount'], $kept['subtotal'] + $kept['subtotalTax'], 1 );
		}
	}

	/** Pages, emails and the screen of the staff read the order, not the shop. */
	#[DataProvider( 'channels' )]
	public function test_everything_is_shown_after_the_products_are_gone( string $channel ): void {
		DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		$this->next_request();
		$order = $this->place( $channel );

		foreach ( array( 101, 100, 600, 601, 602, 300 ) as $id ) {
			wc_get_product( $id )->delete( true );
		}

		$GLOBALS['wpdb']->query( 'DELETE FROM ' . $GLOBALS['wpdb']->prefix . 'cwchoice_definitions' );
		$GLOBALS['wpdb']->query( 'DELETE FROM ' . $GLOBALS['wpdb']->prefix . 'cwchoice_revisions' );
		wp_cache_flush();
		$order = wc_get_order( $order->get_id() );

		foreach ( array(
			'page'       => $this->page( $order ),
			'HTML email' => $this->email( $order ),
			'text email' => $this->email( $order, true ),
			'staff'      => $this->staff_screen( $order ),
		) as $place => $html ) {
			$text  = self::text( $html );
			$items = array_values( $order->get_items() );
			// Customers see the main product and the accessory, staff every item.
			$names = array_map( static fn( WC_Order_Item $item ): string => $item->get_name(), 'staff' === $place ? $items : array( $items[0], $items[4] ) );
			$last  = 0;

			foreach ( $names as $name ) {
				$found = strpos( $text, $name, $last );
				$this->assertIsInt( $found, "$place: $name" );
				$last = $found;
			}

			if ( 'staff' !== $place ) {
				$this->assertStringNotContainsString( $items[1]->get_name(), $text, $place );
			}

			$this->assertStringContainsString( 'Label text: BENCH', $text, $place );
			$this->assertStringContainsString( 'Length: Long', $text, $place );
			$this->assertStringContainsString( 'Sleeve: Yes', $text, $place );
		}
	}

	public function test_a_private_answer_is_only_for_staff(): void {
		$nodes             = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;
		$nodes[2]->privacy = 'private';
		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$order = $this->place( 'Store API' );

		$this->assertSame( array( 'length', 'sleeve' ), array_column( $this->snapshot( $order, $group->id )->public_answers(), 'path' ) );

		foreach ( array( $this->page( $order ), $this->email( $order ), $this->email( $order, true ), $this->email( $order, false, 'WC_Email_New_Order' ) ) as $html ) {
			$this->assertStringContainsString( 'Sleeve', $html );
			$this->assertStringNotContainsString( 'BENCH', $html );
		}

		$route = '/wc/store/v1/order/' . $order->get_id() . '?key=' . $order->get_order_key() . '&billing_email=alex@shop.test';
		$own   = $this->rest( 'GET', $route );
		$this->assertSame( 200, $own->get_status(), (string) wp_json_encode( $own->get_data() ) );
		$this->assertStringContainsString( 'Sleeve', (string) wp_json_encode( $own->get_data() ) );
		$this->assertStringNotContainsString( 'BENCH', (string) wp_json_encode( $own->get_data() ) );

		$this->assertStringContainsString( 'BENCH (private)', self::text( $this->staff_screen( $order ) ) );

		// Documented: whoever may read all orders over REST gets the record too.
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->assertContains( "_cwchoice_snapshot_{$group->id}", array_map( static fn( object $meta ): string => $meta->key, $this->rest( 'GET', '/wc/v3/orders/' . $order->get_id() )->get_data()['meta_data'] ) );
	}

	/** Another system reads the answers at the item. People read each of them once, in their language. */
	#[DataProvider( 'channels' )]
	public function test_the_public_answers_are_stored_with_the_item( string $channel ): void {
		$nodes             = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;
		$nodes[2]->privacy = 'private';
		// Spaces that nobody sees in the editor; the entry has none.
		$nodes[0]->options[1]->label = " Long\u{A0}";
		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();

		// Another extension has an entry that says the same as an answer.
		$add   = static fn( WC_Order_Item_Product $item ) => 101 === $item->get_variation_id() ? $item->add_meta_data( 'Length', 'Long' ) : null;
		add_action( 'woocommerce_checkout_create_order_line_item', $add, 20 );
		$order = $this->place( $channel );
		remove_action( 'woocommerce_checkout_create_order_line_item', $add, 20 );

		$entries = array();

		foreach ( ( new SnapshotRepository() )->items( $order )[ $group->id ] as $path => $item ) {
			foreach ( $item->get_meta_data() as $meta ) {
				if ( ! str_starts_with( $meta->key, '_' ) ) {
					$entries[] = array( $path, $meta->key, $meta->value );
				}
			}
		}

		$this->assertSame( array( array( 'host', 'pa_finish', 'black' ), array( 'host', 'Length', 'Long' ), array( 'host', 'Sleeve', 'Yes' ), array( 'host', 'Length', 'Long' ) ), $entries, 'And no private one' );
		$this->assertSame( 12120, LiveCart::minor( $order->get_subtotal() ) );
		$this->assertSame( 14532, LiveCart::minor( $order->get_total() ) );
		$this->assertSame( $this->demand( $this->snapshot( $order, $group->id ) ), $this->reduced_stock( $order ) );

		$translate = static fn( string $text ): string => 'Yes' === $text ? 'Ja' : $text;
		add_filter( 'gettext_casoware-custom-choices', $translate );

		foreach ( array( $this->page( $order ), $this->email( $order ), $this->staff_screen( $order ) ) as $html ) {
			$text = self::text( $html );
			$this->assertSame( array( 2, 1, 0 ), array( substr_count( $text, 'Length: Long' ), substr_count( $text, 'Sleeve: Ja' ), substr_count( $text, 'Sleeve: Yes' ) ), $text );
		}

		remove_filter( 'gettext_casoware-custom-choices', $translate );
	}

	/** What a shopper types is text everywhere, and the same text in both kinds of order storage. */
	#[DataProvider( 'channels' )]
	public function test_any_text_survives( string $channel ): void {
		$text  = '\\"<b>\'\\n😀&amp;';
		$nodes = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;

		$nodes[2]->constraints->maxGraphemes = 40;
		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );
		$group = LiveCart::add( Selections::cable( answers: array( 'label' => $text ) ) );
		$this->next_request();
		$order = $this->place( $channel );

		$this->assertSame( $text, array_column( $this->snapshot( $order, $group->id )->answers(), 'value', 'path' )['label'] );

		foreach ( array( $this->page( $order ), $this->email( $order ), $this->staff_screen( $order ) ) as $html ) {
			$this->assertStringNotContainsString( '<b>\'', $html );
			$this->assertStringContainsString( $text, self::text( $html ) );
		}
	}

	/** People read answers, not what a computer stores. */
	public function test_every_type_of_answer_is_shown_in_words(): void {
		update_option( 'woocommerce_price_decimal_sep', ',' );
		update_option( 'woocommerce_price_thousand_sep', '.' );
		update_option( 'woocommerce_currency_pos', 'right_space' );

		$options = '"options": [{"id": "a", "label": "Navy blue", "outcome": "none", "code": "NB-1", "instruction": "Dye twice"}, {"id": "b", "label": "Salt & pepper", "outcome": "none"}, {"id": "c", "label": "Sand", "outcome": "none"}]';
		$field   = static fn( string $type, string $more = '' ): string => "{\"id\": \"$type\", \"kind\": \"field\", \"type\": \"$type\", \"label\": \"The $type\"$more}";
		$amount  = ', "bindings": [{"role": "tip", "productId": 604, "units": {"per": "group", "count": 1}, "price": {"mode": "answer"}, "fulfillment": "virtual"}]';
		$display = static fn( string $type, string $more ): string => "{\"id\": \"$type\", \"kind\": \"display\", \"type\": \"$type\", \"label\": \"Shown $type\", $more}";
		$nodes   = array_map(
			json_decode( ... ),
			array(
				$display( 'heading', '"content": "Nobody answers this"' ),
				$display( 'image', '"imageId": 7' ),
				$field( 'text' ),
				$field( 'textarea', ', "privacy": "private"' ),
				$field( 'email' ),
				$field( 'url' ),
				$field( 'number' ),
				$field( 'amount', $amount ),
				$field( 'toggle' ),
				$field( 'select', ", $options" ),
				$field( 'radio', ", $options" ),
				$field( 'swatch', ', ' . str_replace( '"label": "Navy blue"', '"label": "Navy blue", "color": "#000080"', $options ) ),
				$field( 'checkboxes', ", $options" ),
				$field( 'multiselect', ", $options" ),
				$field( 'images', ", $options" ),
			)
		);
		$answers = array(
			'text'        => 'For <Ann> & co',
			'textarea'    => "First line\nSecond line",
			'email'       => 'ann@shop.test',
			'url'         => 'https://shop.test/a?b=1&c=2',
			'number'      => '-1234.5',
			'amount'      => '1234.5',
			'toggle'      => false,
			'swatch'      => 'a',
			'radio'       => 'b',
			'checkboxes'  => array( 'c', 'a' ),
			'multiselect' => array( 'b' ),
			'images'      => array( 'a', 'b', 'c' ),
		);
		$shown   = array(
			'text'        => 'For <Ann> & co',
			'email'       => 'ann@shop.test',
			'url'         => 'https://shop.test/a?b=1&c=2',
			'number'      => '-1234,5',
			'amount'      => '1.234,50 $',
			'toggle'      => 'No',
			'radio'       => 'Salt & pepper',
			'swatch'      => 'Navy blue',
			'checkboxes'  => 'Navy blue, Sand',
			'multiselect' => 'Salt & pepper',
			'images'      => 'Navy blue, Salt & pepper, Sand',
		);

		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );
		$selection = array( 'answers' => $answers ) + json_decode( Selections::cable( 1, has_offer: false ), true );
		$group     = LiveCart::add( (string) wp_json_encode( $selection ) );
		$this->next_request();
		$order    = $this->place( 'Store API' );
		$snapshot = $this->snapshot( $order, $group->id );
		// The shop changes its prices later; what was agreed stays exact.
		update_option( 'woocommerce_price_num_decimals', '0' );

		$this->assertSame( array( 'text', 'textarea', 'email', 'url', 'number', 'amount', 'toggle', 'select', 'radio', 'swatch', 'checkboxes', 'multiselect', 'images' ), array_column( $snapshot->answers(), 'path' ), 'Display nodes are not recorded' );
		$staff = $this->staff_screen( $order );

		foreach ( array(
			'page'       => $this->page( $order ),
			'HTML email' => $this->email( $order ),
			'text email' => $this->email( $order, true ),
			'staff'      => $staff,
		) as $place => $html ) {
			$text = str_replace( "\u{A0}", ' ', 'text email' === $place ? (string) preg_replace( '/\s+/u', ' ', $html ) : self::text( $html ) );

			foreach ( $shown as $type => $words ) {
				$this->assertStringContainsString( "The $type: $words", $text, $place );
			}

			$this->assertStringNotContainsString( '#000080', $text, $place );
			$this->assertStringNotContainsString( 'Shown', $text, $place );

			if ( 'staff' !== $place ) {
				$this->assertStringNotContainsString( 'Second line', $text, $place );
				$this->assertStringNotContainsString( 'NB-1', $text, $place );
				$this->assertStringNotContainsString( 'The select', $text, $place );
			}
		}

		$this->assertMatchesRegularExpression( '~First line<br />\s*Second line~', $staff );
		$this->assertStringContainsString( 'First line Second line (private)', self::text( $staff ) );
		$this->assertStringContainsString( 'Navy blue, Sand (NB-1, Dye twice)', self::text( $staff ) );
		$this->assertStringContainsString( 'The select: not answered', self::text( $staff ) );
	}

	/** Saving the items of an order must not store what is only shown. */
	public function test_staff_can_save_the_items_without_storing_the_answers(): void {
		DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		$this->next_request();
		$order = $this->place( 'Store API' );
		$html  = $this->staff_screen( $order );

		// An attribute of the variation is ordinary metadata.
		$this->assertStringContainsString( '>black</textarea>', $html );
		$this->assertDoesNotMatchRegularExpression( '/>(Long|Yes|BENCH)<\/textarea>/', $html );
		$this->assertStringNotContainsString( '_cwchoice', $html );
		$this->assertStringContainsString( 'cable@7', $html );
	}

	public function test_only_staff_and_the_customer_can_read(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->act_as( 'customer' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$own = $this->place( 'Store API' );
		$this->act_as( null );
		$guest_group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$of_guest = $this->place( 'Store API' );
		$other    = wp_create_user( 'other', 'other', 'other@shop.test' );
		$readable = function ( int $user ) use ( $own, $group, $of_guest, $guest_group ): array {
			wp_set_current_user( $user );
			$repository = new SnapshotRepository();

			return array( null !== $repository->for_user( $own->get_id(), $group->id ), null !== $repository->for_user( $of_guest->get_id(), $guest_group->id ) );
		};

		$this->assertSame( array( true, false ), $readable( (int) username_exists( 'customer' ) ) );
		$this->assertSame( array( false, false ), $readable( $other ) );
		$this->assertSame( array( false, false ), $readable( 0 ) );
		$this->assertSame( array( true, true ), $readable( (int) username_exists( 'manager' ) ) );
		$this->assertNull( ( new SnapshotRepository() )->for_user( $own->get_id(), $guest_group->id ), 'A group of another order' );
	}

	/** A site that went back to an older version still shows its orders. */
	public function test_a_snapshot_that_cannot_be_read_leaves_ordinary_items(): void {
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$order = $this->place( 'Store API' );
		$order->update_meta_data( "_cwchoice_snapshot_{$group->id}", '{"schema":2}' );
		$order->save();

		$this->assertNull( ( new SnapshotRepository() )->read( $order, $group->id ) );
		$this->assertStringContainsString( current( $order->get_items() )->get_name(), self::text( $this->page( $order ) ) );
		$this->assertStringContainsString( 'cannot be read', $this->staff_screen( $order ) );
	}

	public function test_staff_see_which_part_was_taken_out(): void {
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$order = $this->place( 'Store API' );
		$name  = ( new SnapshotRepository() )->items( $order )[ $group->id ]['sleeve']->get_name();

		$this->assertStringNotContainsString( 'No longer in this order', $this->staff_screen( $order ) );
		$order->remove_item( ( new SnapshotRepository() )->items( $order )[ $group->id ]['sleeve']->get_id() );
		$order->save();
		$this->assertStringContainsString( "No longer in this order: $name", self::text( $this->staff_screen( wc_get_order( $order->get_id() ) ) ) );
	}

	public function test_the_plugin_declares_what_these_tests_prove(): void {
		$declared = FeaturesUtil::get_compatible_features_for_plugin( 'casoware-custom-choices/casoware-custom-choices.php' )['compatible'];

		$this->assertSame( array(), array_diff( array( 'custom_order_tables', 'cart_checkout_blocks' ), $declared ) );
	}

	/**
	 * @return array{string, string} IDs of a group with five rows and one with two.
	 */
	private function two_groups(): array {
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'lamp@1' );
		$groups = array( LiveCart::add( Selections::cable() )->id, LiveCart::add( Selections::lamp() )->id );
		$this->next_request();

		return $groups;
	}

	private function change_both( string $cable, string $lamp ): void {
		LiveCart::groups()->quantity( 'request-quantity', $cable, 1, 3 );
		WC()->cart->remove_cart_item( LiveCart::key( $lamp, 'host' ) );
		$this->next_request();
	}

	private function assert_only_the_changed_cable( WC_Order $order, string $cable ): void {
		$this->assert_recorded( array( $cable ), $order, 'The snapshot of a removed group goes' );

		$snapshot = $this->snapshot( $order, $cable );
		$items    = ( new SnapshotRepository() )->items( $order )[ $cable ];
		$this->assertSame( array( 2, 3, 3 ), array( $snapshot->group_revision(), $snapshot->data['selection']['quantity'], $items['host']->get_quantity() ) );
		$this->assertSame( array_column( $snapshot->lines(), 'amount' ), array_column( self::rows( $items ), 3 ) );
		$this->assertCount( 5, $order->get_items() );
	}

	/** The product page that goes with a checkout. */
	private function shop( string $channel ): Channel {
		return 'Store API' === $channel ? new StoreApiChannel( $this->rest( ... ) ) : new ClassicChannel( $this->capture( ... ), $this->next_request( ... ) );
	}

	private function snapshot( WC_Order $order, string $group_id ): Snapshot {
		$snapshot = ( new SnapshotRepository() )->read( $order, $group_id );
		$this->assertNotNull( $snapshot );

		return $snapshot;
	}

	/**
	 * The order has one snapshot for each of these groups and no other. WooCommerce promises no order for the
	 * metadata of an order, so neither does this.
	 *
	 * @param list<string> $groups
	 */
	private function assert_recorded( array $groups, WC_Order $order, string $message = '' ): void {
		$keys     = array_filter( array_column( array_map( static fn( object $meta ): array => $meta->get_data(), $order->get_meta_data() ), 'key' ), static fn( string $key ): bool => str_starts_with( $key, '_cwchoice_snapshot_' ) );
		$recorded = array_map( static fn( string $key ): string => substr( $key, strlen( '_cwchoice_snapshot_' ) ), $keys );

		sort( $groups );
		sort( $recorded );
		$this->assertSame( $groups, $recorded, $message );
	}

	/**
	 * Units by owner of the stock, as the snapshot tells them.
	 *
	 * @return array<int, int>
	 */
	private function demand( Snapshot $snapshot ): array {
		$demand = array();

		foreach ( $snapshot->lines() as $line ) {
			$product = wc_get_product( $line['product']['variationId'] ?? $line['product']['productId'] );

			if ( $product->managing_stock() ) {
				$owner            = $product->get_stock_managed_by_id();
				$demand[ $owner ] = ( $demand[ $owner ] ?? 0 ) + $line['units'];
			}
		}

		ksort( $demand );
		return $demand;
	}

	private function assert_only_exact_numbers( mixed $value ): void {
		$this->assertIsNotFloat( $value );

		foreach ( is_array( $value ) ? $value : array() as $part ) {
			$this->assert_only_exact_numbers( $part );
		}
	}

	private function page( WC_Order $order ): string {
		ob_start();
		wc_get_template(
			'order/order-details.php',
			array(
				'order_id'       => $order->get_id(),
				'show_downloads' => false,
			)
		);

		return (string) ob_get_clean();
	}

	private function email( WC_Order $order, bool $is_plain = false, string $type = 'WC_Email_Customer_Processing_Order' ): string {
		$email         = WC()->mailer()->emails[ $type ];
		$email->object = wc_get_order( $order->get_id() );

		// WooCommerce takes the markup and the entities out of a plain email before it sends it.
		return $is_plain ? (string) preg_replace( $email->plain_search, $email->plain_replace, wp_strip_all_tags( $email->get_content_plain() ) ) : $email->style_inline( $email->get_content_html() );
	}

	private function staff_screen( WC_Order $order ): string {
		$user = get_current_user_id();
		wp_set_current_user( (int) username_exists( 'manager' ) );
		require_once WC()->plugin_path() . '/includes/admin/wc-admin-functions.php';
		require_once WC()->plugin_path() . '/includes/admin/meta-boxes/class-wc-meta-box-order-items.php';
		$GLOBALS['theorder'] = $order;
		ob_start();
		WC_Meta_Box_Order_Items::output( $order );
		$html = (string) ob_get_clean();
		unset( $GLOBALS['theorder'] );
		wp_set_current_user( $user );

		// The rest are forms and dialogs of WooCommerce.
		return substr( $html, (int) strpos( $html, '<tbody id="order_line_items"' ), (int) strpos( $html, '<tbody id="order_fee_line_items"' ) - (int) strpos( $html, '<tbody id="order_line_items"' ) );
	}

	/** Without markup, in one line. */
	private static function text( string $html ): string {
		return trim( (string) preg_replace( '/\s+/u', ' ', html_entity_decode( wp_strip_all_tags( str_replace( '<', ' <', $html ) ), ENT_QUOTES ) ) );
	}
}
