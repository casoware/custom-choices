<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WC_Coupon;
use WC_Order;
use WC_Order_Item_Product;
use WC_Tax;
use WP_Error;

/**
 * Gate Q03: the cable of C01 with the coupons, taxes and currencies of WooCommerce, bought through both checkouts and
 * paid at the gateway double. AmountsTableTest does the same with generated combinations; here every amount is
 * calculated by hand.
 *
 * Two cables cost 76.00, their length 18.00, the sleeves 6.00, the label 5.00 and the adapter 16.20. Cable and adapter
 * are on sale. Tax is 10 percent, and 5 percent for the sleeves. Shipping costs 12.00 without tax.
 */
#[Group( 'Q03' )]
final class NativeCheckoutTest extends StoreTestCase {
	use PlacesOrders;

	private const ROWS = array( 'host', 'length', 'sleeve', 'setup', 'offer' );

	private const SHIPPING = 1200;

	private const PERCENT = array(
		'discount_type' => 'percent',
		'amount'        => '10',
	);

	private const FOR_CART = array(
		'discount_type' => 'fixed_cart',
		'amount'        => '10',
	);

	private const FOR_PRODUCTS = array(
		'discount_type' => 'fixed_product',
		'amount'        => '2',
	);

	protected function setUp(): void {
		parent::setUp();
		$sleeve = wc_get_product( 601 );
		$sleeve->set_tax_class( 'reduced-rate' );
		$sleeve->save();
		DefinitionStore::publish( 'cable@7' );
		$this->use_double( 'gateway', 'paid' );
	}

	/**
	 * The coupon takes the amount that WooCommerce says off each row. What the plan says stays the same.
	 *
	 * @param list<array<string, mixed>> $coupons
	 * @param list<int>                  $nets  Of the rows, after the discount.
	 * @param int                        $tax
	 */
	#[DataProvider( 'coupons' )]
	public function test_every_coupon( string $channel, array $coupons, array $nets, int $tax ): void {
		$is_shipping_free = false;

		foreach ( $coupons as $number => $props ) {
			$coupon = new WC_Coupon();
			$coupon->set_props( $props + array( 'code' => "coupon$number" ) );
			$coupon->save();
			$is_shipping_free = $is_shipping_free || $coupon->get_free_shipping();
		}

		$group = LiveCart::add( Selections::cable() )->id;

		foreach ( array_keys( $coupons ) as $number ) {
			$this->assertTrue( WC()->cart->apply_coupon( "coupon$number" ) );
		}

		if ( $is_shipping_free ) {
			$this->choose_free_shipping();
		}

		$this->next_request();
		$order = $this->place( $channel, 'cwchoice_test' );

		$this->assert_order( $order, $group, array( 7600, 1800, 600, 500, 1620 ), $nets, $tax, $is_shipping_free ? 0 : self::SHIPPING );
		$this->assertSame( 12120 - array_sum( $nets ), LiveCart::minor( $order->get_discount_total() ) );
	}

	/**
	 * @return array<string, array{string, list<array<string, mixed>>, list<int>, int}>
	 */
	public static function coupons(): array {
		return self::through_both(
			array(
				'none'                    => array( array(), array( 7600, 1800, 600, 500, 1620 ), 1152 + 30 ),
				// The vector C23: 12.12 less. Of 14.58, 10 percent are 1.46.
				'10 percent'              => array( array( self::PERCENT ), array( 6840, 1620, 540, 450, 1458 ), 684 + 162 + 27 + 45 + 146 ),
				'10 percent, no sales'    => array( array( self::PERCENT + array( 'exclude_sale_items' => true ) ), array( 7600, 1620, 540, 450, 1620 ), 760 + 162 + 27 + 45 + 162 ),
				// 1.25 for each of 8 units. Half a cent of tax goes up.
				'10.00 off the cart'      => array( array( self::FOR_CART ), array( 7350, 1550, 350, 375, 1495 ), 735 + 155 + 18 + 38 + 150 ),
				'2.00 off each product'   => array( array( self::FOR_PRODUCTS ), array( 7200, 1400, 200, 300, 1420 ), 720 + 140 + 10 + 30 + 142 ),
				'2.00 off each cable'     => array( array( self::FOR_PRODUCTS + array( 'product_ids' => array( 100 ) ) ), array( 7200, 1800, 600, 500, 1620 ), 720 + 180 + 30 + 50 + 162 ),
				'free shipping'           => array(
					array(
						array(
							'discount_type' => 'fixed_cart',
							'free_shipping' => true,
						),
					),
					array( 7600, 1800, 600, 500, 1620 ),
					1152 + 30,
				),
				// First 2.00 off each unit, then 10 percent of the full price, which leaves 64.40, 12.20, 1.40, 2.50 and
				// 12.58. Then 1.25 for each unit, but only 1.40 for the sleeves. Of the 1.10 left, 0.18 for each of the 6
				// other units, and the last 0.02 for the two cables.
				'three kinds, one by one' => array( array( self::FOR_PRODUCTS, self::PERCENT, self::FOR_CART ), array( 6152, 934, 0, 107, 1115 ), 615 + 93 + 0 + 11 + 112 ),
			)
		);
	}

	/** The whole vector, with one tax rate: its rows, its discount and its stock. */
	#[DataProvider( 'vectors' )]
	public function test_c23( Vector $vector, string $channel ): void {
		$sleeve = wc_get_product( 601 );
		$sleeve->set_tax_class( '' );
		$sleeve->save();
		$coupon = new WC_Coupon();
		$coupon->set_props(
			array(
				'code'          => 'coupon',
				'discount_type' => 'percent',
				'amount'        => (string) $vector->context['wooPercentCoupon'],
			)
		);
		$coupon->save();
		$group = LiveCart::add( Json::canonical( $vector->inputs[0] ) )->id;
		$this->assertTrue( WC()->cart->apply_coupon( 'coupon' ) );
		$this->next_request();
		$order = $this->place( $channel, 'cwchoice_test' );

		$this->assertSame( $vector->expect['rows'], self::rows( ( new SnapshotRepository() )->items( $order )[ $group ] ) );
		$this->assertSame( $vector->expect['discount'], LiveCart::minor( $order->get_discount_total() ) );
		$this->assertSame( $vector->expect['postCouponSubtotal'], LiveCart::minor( (float) $order->get_subtotal() - (float) $order->get_discount_total() ) );
		$this->assertSame( $vector->expect['demand'], $this->reduced_stock( $order ) );
		$this->assert_order( $order, $group, array_values( $vector->expect['lines'] ), array( 6840, 1620, 540, 450, 1458 ), 684 + 162 + 54 + 45 + 146, self::SHIPPING );
	}

	/**
	 * @return array<string, array{Vector, string}>
	 */
	public static function vectors(): array {
		$sets = array();

		foreach ( self::CHANNELS as $channel ) {
			$sets[ "C23, $channel" ] = array( Vectors::get( 'C23' ), $channel );
		}

		return $sets;
	}

	/**
	 * @param array<string, string> $options
	 * @param list<int>             $amounts Of the rows without tax.
	 */
	#[DataProvider( 'taxes' )]
	public function test_every_tax( string $channel, array $options, bool $is_exempt, string $state, array $amounts, int $tax ): void {
		array_map( update_option( ... ), array_keys( $options ), $options );
		$this->tax_ohio();
		WC()->customer->set_is_vat_exempt( $is_exempt );
		$group = LiveCart::add( Selections::cable() )->id;
		$this->next_request();

		// The cart was calculated for Illinois. The shopper writes another address into the checkout.
		$address = 'OH' === $state ? array(
			'state'    => 'OH',
			'postcode' => '43215',
		) : array();
		$order   = $this->place( $channel, 'cwchoice_test', $address );

		$this->assert_order( $order, $group, $amounts, $amounts, $tax, self::SHIPPING );
	}

	/**
	 * @return array<string, array{string, array<string, string>, bool, string, list<int>, int}>
	 */
	public static function taxes(): array {
		$with_tax = array( 'woocommerce_prices_include_tax' => 'yes' );
		$shown    = array(
			'woocommerce_tax_display_shop' => 'incl',
			'woocommerce_tax_display_cart' => 'incl',
		);
		$prices   = array( 7600, 1800, 600, 500, 1620 );
		// 76.00 / 1.1, and so on; the sleeves / 1.05. Together with the tax it is 121.20 again.
		$nets = array( 6909, 1636, 571, 455, 1473 );

		return self::through_both(
			array(
				'without tax'                        => array( array(), false, 'IL', $prices, 1182 ),
				'without tax, shown with it'         => array( $shown, false, 'IL', $prices, 1182 ),
				'with tax'                           => array( $with_tax, false, 'IL', $nets, 691 + 164 + 29 + 45 + 147 ),
				'with tax, shown with it'            => array( $with_tax + $shown, false, 'IL', $nets, 691 + 164 + 29 + 45 + 147 ),
				'without tax, exempt'                => array( array(), true, 'IL', $prices, 0 ),
				'with tax, exempt'                   => array( $with_tax, true, 'IL', $nets, 0 ),
				// 20 percent, and 7 for the sleeves.
				'without tax, another address'       => array( array(), false, 'OH', $prices, 1520 + 360 + 42 + 100 + 324 ),
				'with tax, another address'          => array( $with_tax, false, 'OH', $nets, 1382 + 327 + 40 + 91 + 295 ),
				// 1152 and 30 are the same; 115.20 and 3.00 are not rounded before.
				'without tax, rounded for the order' => array( array( 'woocommerce_tax_round_at_subtotal' => 'yes' ), false, 'IL', $prices, 1182 ),
			)
		);
	}

	/**
	 * @param list<int> $amounts Of the rows.
	 */
	#[DataProvider( 'currencies' )]
	public function test_every_number_of_decimals( string $channel, string $currency, int $decimals, array $amounts, int $tax ): void {
		update_option( 'woocommerce_currency', $currency );
		update_option( 'woocommerce_price_num_decimals', (string) $decimals );
		$this->next_request();
		$group = LiveCart::add( Selections::cable() )->id;
		$this->next_request();
		$order = $this->place( $channel, 'cwchoice_test' );

		$this->assertSame( $currency, $order->get_currency() );
		$this->assert_order( $order, $group, $amounts, $amounts, $tax, 12 * 10 ** $decimals );
	}

	/**
	 * @return array<string, array{string, string, int, list<int>, int}>
	 */
	public static function currencies(): array {
		return self::through_both(
			array(
				// The adapter costs 16.2, so 16. Taxes: 7.6, 1.8, 0.3, 0.5 and 1.6.
				'JPY' => array( 'JPY', 0, array( 76, 18, 6, 5, 16 ), 8 + 2 + 0 + 1 + 2 ),
				'KWD' => array( 'KWD', 3, array( 76000, 18000, 6000, 5000, 16200 ), 7600 + 1800 + 300 + 500 + 1620 ),
			)
		);
	}

	/** A declined payment takes nothing. The next attempt pays the same order, once. */
	#[DataProvider( 'channels' )]
	public function test_a_payment_after_a_declined_one_is_the_only_one( string $channel ): void {
		$this->use_double( 'gateway', 'declined_once' );
		$before = $this->stock();
		$group  = $this->discounted_cable();
		$this->assertSame( 'The payment was declined.', $this->submit( $channel, 'cwchoice_test' ) );
		$this->assertSame( $before, $this->stock() );
		$this->next_request();

		$order = $this->place( $channel, 'cwchoice_test' );
		$this->assertCount( 1, $this->placed_orders() );
		$this->assertSame( array( 'decline', 'charge' ), array_column( Log::read( 'gateway' ), 'event' ) );
		$this->assertSame( array( $order->get_id() ), array_values( array_unique( array_column( Log::read( 'gateway' ), 'order' ) ) ) );
		$this->assert_order( $order, $group, array( 7600, 1800, 600, 500, 1620 ), array( 6840, 1620, 540, 450, 1458 ), 1064, self::SHIPPING );
		$this->assertSame( self::less( $before, 2, 1, 2 ), $this->stock() );
	}

	#[DataProvider( 'channels' )]
	public function test_a_cancelled_order_returns_everything( string $channel ): void {
		$before = $this->stock();
		$this->discounted_cable();
		$order = $this->place( $channel, 'cwchoice_test' );
		$this->assertSame( self::less( $before, 2, 1, 2 ), $this->stock() );

		$order->update_status( 'cancelled' );
		$this->assertSame( $before, $this->stock() );
		$this->assertSame( 0, ( new WC_Coupon( 'coupon' ) )->get_usage_count() );
	}

	/** The sleeves first, and then everything that is left, with what each line had cost after the coupon. */
	#[DataProvider( 'channels' )]
	public function test_refunds_return_what_was_paid( string $channel ): void {
		$before = $this->stock();
		$group  = $this->discounted_cable();
		$order  = $this->place( $channel, 'cwchoice_test' );
		$lines  = ( new SnapshotRepository() )->read( $order, $group )->lines();
		$paid   = array_column( array_column( $lines, 'item', 'path' ), 'paid' );
		$paid   = array_combine( array_keys( array_column( $lines, 'item', 'path' ) ), $paid );
		$this->assertSame( 10908 + 1064, array_sum( array_column( $paid, 'gross' ) ) );

		$this->refund( $order, $group, array( 'sleeve' => $paid['sleeve'] ), 0 );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( 13172 - 567, LiveCart::minor( $order->get_remaining_refund_amount() ) );
		$this->assertSame( self::less( $before, 2, 1, 0 ), $this->stock() );

		$this->refund( $order, $group, array_diff_key( $paid, array( 'sleeve' => true ) ), self::SHIPPING );
		$order = wc_get_order( $order->get_id() );
		$this->assertSame( array( 'refunded', 0 ), array( $order->get_status(), LiveCart::minor( $order->get_remaining_refund_amount() ) ) );
		$this->assertSame( $before, $this->stock() );
		$this->assertSame( array( '5.67', '126.05' ), array_column( Log::read( 'gateway' ), 'amount' ) );
	}

	/**
	 * Every place that has an amount has the same one: items, snapshot, order and payment provider.
	 *
	 * @param list<int> $subtotals Of the rows, before coupons.
	 * @param list<int> $nets      After coupons.
	 */
	private function assert_order( WC_Order $order, string $group, array $subtotals, array $nets, int $tax, int $shipping ): void {
		$items    = ( new SnapshotRepository() )->items( $order )[ $group ];
		$snapshot = ( new SnapshotRepository() )->read( $order, $group );
		$charges  = array_values( array_filter( Log::read( 'gateway' ), static fn( array $entry ): bool => 'charge' === $entry['event'] ) );
		$total    = array_sum( $nets ) + $tax + $shipping;
		$paid     = array_column( array_column( $snapshot->lines(), 'item' ), 'paid' );

		$this->assertSame( self::ROWS, array_keys( $items ) );
		$this->assertSame( $subtotals, array_values( array_map( static fn( WC_Order_Item_Product $item ): int => LiveCart::minor( $item->get_subtotal() ), $items ) ), 'Subtotals of the items' );
		$this->assertSame( $nets, array_values( array_map( static fn( WC_Order_Item_Product $item ): int => LiveCart::minor( $item->get_total() ), $items ) ), 'Totals of the items' );
		$this->assertSame( array( $tax, $shipping, $total ), array( LiveCart::minor( $order->get_total_tax() ), LiveCart::minor( $order->get_shipping_total() ), LiveCart::minor( $order->get_total() ) ), 'Tax, shipping and total of the order' );
		$this->assertSame( array( $nets, array_sum( $nets ) + $tax ), array( array_column( $paid, 'net' ), array_sum( array_column( $paid, 'gross' ) ) ), 'Paid by the lines of the snapshot' );

		$this->assertCount( 1, $charges );
		$this->assertSame( array( ...$nets, $shipping ), array_map( static fn( mixed $amount ): int => LiveCart::minor( $amount ), array_column( $charges[0]['lines'], 'amount' ) ), 'Lines at the gateway' );
		$this->assertSame( array( $tax, $total ), array( LiveCart::minor( $charges[0]['tax'] ), LiveCart::minor( $charges[0]['total'] ) ), 'Tax and total at the gateway' );
	}

	/** The purchase of C23. */
	private function discounted_cable(): string {
		$coupon = new WC_Coupon();
		$coupon->set_props( self::PERCENT + array( 'code' => 'coupon' ) );
		$coupon->save();
		$group = LiveCart::add( Selections::cable() )->id;
		$this->assertTrue( WC()->cart->apply_coupon( 'coupon' ) );
		wc_clear_notices();
		$this->next_request();

		return $group;
	}

	/**
	 * Refund lines at the gateway and put them back into stock, as staff does.
	 *
	 * @param array<string, array{net: int, taxes: array<int, int>, gross: int}> $paid By path.
	 */
	private function refund( WC_Order $order, string $group, array $paid, int $shipping ): void {
		$items = ( new SnapshotRepository() )->items( $order )[ $group ];
		$lines = array();

		foreach ( $paid as $path => $amounts ) {
			$lines[ $items[ $path ]->get_id() ] = array(
				'qty'          => $items[ $path ]->get_quantity(),
				'refund_total' => $amounts['net'] / 100,
				'refund_tax'   => array_map( static fn( int $tax ): float => $tax / 100, $amounts['taxes'] ),
			);
		}

		$refund = wc_create_refund(
			array(
				'order_id'       => $order->get_id(),
				'amount'         => ( array_sum( array_column( $paid, 'gross' ) ) + $shipping ) / 100,
				'line_items'     => $lines,
				'refund_payment' => true,
				'restock_items'  => true,
			)
		);
		$this->assertFalse( is_wp_error( $refund ), $refund instanceof WP_Error ? $refund->get_error_message() : '' );
	}

	private function choose_free_shipping(): void {
		WC()->cart->calculate_totals();

		foreach ( WC()->shipping()->get_packages() as $package ) {
			foreach ( array_keys( $package['rates'] ) as $rate ) {
				if ( str_starts_with( $rate, 'free_shipping' ) ) {
					WC()->session->set( 'chosen_shipping_methods', array( $rate ) );
				}
			}
		}

		WC()->cart->calculate_totals();
	}

	private function tax_ohio(): void {
		foreach ( array(
			''             => '20.0000',
			'reduced-rate' => '7.0000',
		) as $class => $rate ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'OH',
					'tax_rate'          => $rate,
					'tax_rate_name'     => 'Tax',
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 0,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => $class,
				)
			);
		}
	}

	/**
	 * @return array<int, int|null> Units of the cable, the adapter and the sleeve.
	 */
	private function stock(): array {
		wp_cache_flush();

		return array_map( static fn( int $id ): ?int => wc_get_product( $id )->get_stock_quantity(), array( 100, 300, 601 ) );
	}

	/**
	 * @param array<int, int|null> $stock
	 * @return array<int, int>
	 */
	private static function less( array $stock, int ...$units ): array {
		return array_map( static fn( ?int $before, int $taken ): int => (int) $before - $taken, $stock, $units );
	}

	/**
	 * @template T of array
	 * @param array<string, T> $sets
	 * @return array<string, array<mixed>>
	 */
	private static function through_both( array $sets ): array {
		$all = array();

		foreach ( $sets as $name => $set ) {
			foreach ( self::CHANNELS as $channel ) {
				$all[ "$name, $channel" ] = array( $channel, ...$set );
			}
		}

		return $all;
	}
}
