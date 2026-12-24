<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use WC_Cart;
use WC_Coupon;
use WC_Order_Item_Product;
use WC_Shipping_Zones;
use WC_Tax;

/**
 * The amounts of a group in the cart and in the order are what WooCommerce makes of the plan: whether the prices of
 * the shop contain tax or not, wherever the customer lives, exempt or not. Anything else is refused, and nothing that
 * WooCommerce calculated itself is.
 *
 * The black cable costs 37.99 here, after the discount of its definition, and the sleeve, in the class with the reduced rate, 3.33. The tax in such prices
 * has no end behind the decimal point.
 */
final class OrderAmountsTest extends StoreTestCase {
	use PlacesOrders;

	private const HOST = 7598;

	/** Tax of the standard and the reduced class in percent. Oregon has none. */
	private const RATES = array(
		'IL' => array( 10, 5 ),
		'OH' => array( 20, 7 ),
		'OR' => array( 0, 0 ),
	);

	private const POSTCODES = array(
		'IL' => '62701',
		'OH' => '43215',
		'OR' => '97301',
	);

	protected function setUp(): void {
		parent::setUp();
		$this->patch_catalog(
			array(
				101 => array( 'active' => 3999 ),
				601 => array( 'active' => 333 ),
			)
		);

		$sleeve = wc_get_product( 601 );
		$sleeve->set_tax_class( 'reduced-rate' );
		$sleeve->save();

		foreach ( self::RATES['OH'] as $index => $rate ) {
			WC_Tax::_insert_tax_rate(
				array(
					'tax_rate_country'  => 'US',
					'tax_rate_state'    => 'OH',
					'tax_rate'          => "$rate.0000",
					'tax_rate_name'     => 'Tax',
					'tax_rate_priority' => 1,
					'tax_rate_compound' => 0,
					'tax_rate_shipping' => 0,
					'tax_rate_order'    => 1,
					'tax_rate_class'    => array( '', 'reduced-rate' )[ $index ],
				)
			);
		}

		DefinitionStore::publish( 'cable@7' );
	}

	/** An extension that changes an item after the cart was calculated: no order, whatever the prices contain. */
	#[DataProvider( 'changes' )]
	public function test_a_changed_amount_is_refused( string $channel, string $includes_tax, string $change ): void {
		update_option( 'woocommerce_prices_include_tax', $includes_tax );
		LiveCart::add( Selections::cable() );
		$this->next_request();
		$is_changed = false;
		$plus       = static fn( string $amount, float $more ): string => wc_format_decimal( (float) $amount + $more );
		add_action(
			'woocommerce_checkout_create_order_line_item',
			static function ( WC_Order_Item_Product $item ) use ( $change, $plus, &$is_changed ): void {
				if ( 601 === $item->get_product_id() ) {
					$is_changed = true;

					match ( $change ) {
						'subtotal'       => $item->set_subtotal( $plus( $item->get_subtotal(), 0.01 ) ),
						'lower total'    => $item->set_total( $plus( $item->get_total(), -0.01 ) ),
						'higher total'   => $item->set_total( $plus( $item->get_total(), 0.01 ) ),
						'part of a cent' => $item->set_total( $plus( $item->get_total(), -0.001 ) ),
						'tax'            => $item->set_total_tax( $plus( $item->get_total_tax(), 0.01 ) ),
						'tax by rate'    => $item->set_taxes( array_map( static fn( array $taxes ): array => array_map( static fn( string $tax ): string => $plus( $tax, 1 ), $taxes ), $item->get_taxes() ) ),
						default          => throw new RuntimeException( "No change $change" ),
					};
				}
			},
			20
		);

		$this->assertStringContainsString( 'Your cart changed while the order was created', $this->submit( $channel, 'cod' ) );
		$this->assertTrue( $is_changed );
		$this->assertSame( array(), $this->placed_orders() );
		$this->assertCount( 5, WC()->cart->get_cart() );
		$this->assertSame( 5, wc_get_product( 601 )->get_stock_quantity() );
	}

	/**
	 * @return array<string, array{string, string, string}>
	 */
	public static function changes(): array {
		$sets = array();

		foreach ( self::CHANNELS as $channel ) {
			// The Store API calculates the taxes of the items again from their totals, so a changed tax cannot stay.
			foreach ( array( 'subtotal', 'lower total', 'higher total', 'part of a cent', ...( 'Store API' === $channel ? array() : array( 'tax', 'tax by rate' ) ) ) as $change ) {
				$sets[ "$channel, prices without tax, $change" ] = array( $channel, 'no', $change );
				$sets[ "$channel, prices with tax, $change" ]    = array( $channel, 'yes', $change );
			}
		}

		return $sets;
	}

	/**
	 * Amounts without tax, calculated by hand for the black cable: 75.98 with 10 percent in it is 69.0727 without.
	 * WooCommerce rounds the price of an exempt customer to the smallest unit.
	 *
	 * @param list<string> $expected Subtotal and tax of the cable.
	 */
	#[DataProvider( 'places' )]
	public function test_the_tax_of_every_customer_is_kept( string $channel, string $includes_tax, string $adjusts, string $state, bool $is_exempt, string $rounds_late, string $coupon, array $expected ): void {
		$this->use_settings( $includes_tax, $adjusts, $rounds_late );
		$this->live_in( $state, $is_exempt );
		$group = LiveCart::add( Selections::cable() );
		$this->use_coupon( $coupon );
		$this->next_request();

		$order = $this->place(
			$channel,
			'cod',
			array(
				'state'    => $state,
				'postcode' => self::POSTCODES[ $state ],
			)
		);
		$items = ( new SnapshotRepository() )->items( $order )[ $group->id ];
		$lines = ( new SnapshotRepository() )->read( $order, $group->id )->lines();

		$this->assertCount( 5, $items );
		$this->assertSame( $expected, array( $items['host']->get_subtotal(), wc_format_decimal( $items['host']->get_subtotal_tax(), 2 ) ) );
		$this->assertSame( self::HOST, $lines['host']['amount'] );
		$this->assertSame( LiveCart::minor( $expected[0] ), $lines['host']['item']['subtotal'] );

		foreach ( $items as $path => $item ) {
			$this->assertSame( LiveCart::minor( $item->get_total() ), $lines[ $path ]['item']['total'] );
			$this->assertSame( '' !== $coupon && 'free' !== $coupon, $item->get_total() < $item->get_subtotal(), $path );
		}

		if ( 'yes' !== $rounds_late ) {
			$sum = array_sum( array_map( static fn( WC_Order_Item_Product $item ): int => LiveCart::minor( $item->get_total() ) + LiveCart::minor( $item->get_total_tax() ), $items ) );
			$this->assertEqualsWithDelta( LiveCart::minor( $order->get_total() ) - LiveCart::minor( $order->get_shipping_total() ), $sum, count( $items ) );
		}
	}

	/**
	 * @return array<string, array{string, string, string, string, bool, string, string, list<string>}>
	 */
	public static function places(): array {
		$rows = array(
			// Prices contain tax, change with the place, state, exempt, rounded per subtotal, coupon; subtotal and tax of the cable.
			'prices without tax'                      => array( 'no', 'yes', 'IL', false, 'no', '', array( '75.98', '7.60' ) ),
			'prices without tax, exempt'              => array( 'no', 'yes', 'IL', true, 'no', 'percent', array( '75.98', '0.00' ) ),
			'in the area of the shop'                 => array( 'yes', 'yes', 'IL', false, 'no', '', array( '69.072727', '6.91' ) ),
			'in the area of the shop, late rounding'  => array( 'yes', 'yes', 'IL', false, 'yes', 'percent', array( '69.072727', '6.91' ) ),
			'in the area of the shop, fixed coupon'   => array( 'yes', 'yes', 'IL', false, 'no', 'fixed_cart', array( '69.072727', '6.91' ) ),
			'in the area of the shop, coupon by item' => array( 'yes', 'yes', 'IL', false, 'no', 'fixed_product', array( '69.072727', '6.91' ) ),
			'in another area'                         => array( 'yes', 'yes', 'OH', false, 'no', '', array( '69.072727', '13.81' ) ),
			'in another area, late rounding'          => array( 'yes', 'yes', 'OH', false, 'yes', 'fixed_cart', array( '69.072727', '13.81' ) ),
			'in another area, one price for all'      => array( 'yes', 'no', 'OH', false, 'no', 'percent', array( '63.316667', '12.66' ) ),
			'where nobody pays tax'                   => array( 'yes', 'yes', 'OR', false, 'no', '', array( '69.072727', '0.00' ) ),
			'where nobody pays, one price for all'    => array( 'yes', 'no', 'OR', false, 'no', '', array( '75.98', '0.00' ) ),
			'exempt'                                  => array( 'yes', 'yes', 'IL', true, 'no', 'percent', array( '69.07', '0.00' ) ),
			'exempt in another area'                  => array( 'yes', 'yes', 'OH', true, 'yes', '', array( '69.07', '0.00' ) ),
			'exempt in another area, one price'       => array( 'yes', 'no', 'OH', true, 'no', 'fixed_cart', array( '63.32', '0.00' ) ),
		);
		$sets = array();

		foreach ( $rows as $name => $row ) {
			foreach ( self::CHANNELS as $channel ) {
				$sets[ "$name, $channel" ] = array( $channel, ...$row );
			}
		}

		return $sets;
	}

	/**
	 * Every combination in the cart, with 0, 2 and 3 decimals: the amounts of WooCommerce pass, and a row that another
	 * extension moved by one unit after the calculation does not.
	 */
	#[DataProvider( 'combinations' )]
	public function test_the_cart_accepts_the_amounts_of_woocommerce_and_no_others( int $decimals, string $includes_tax, string $adjusts, string $state, bool $is_exempt ): void {
		update_option( 'woocommerce_price_num_decimals', (string) $decimals );
		$move = static function ( WC_Cart $cart ) use ( $decimals ): void {
			$cart->cart_contents[ LiveCart::key( (string) array_key_first( LiveCart::rows() ), 'sleeve' ) ]['line_subtotal'] += 1 / 10 ** $decimals;
		};

		foreach ( array( 'no', 'yes' ) as $rounds_late ) {
			$this->use_settings( $includes_tax, $adjusts, $rounds_late );
			$this->live_in( $state, $is_exempt );

			foreach ( array( '', 'percent', 'fixed_cart', 'fixed_product' ) as $coupon ) {
				$name = "rounded late: $rounds_late, coupon: $coupon";
				WC()->cart->empty_cart();
				$group = LiveCart::add( Selections::cable() );
				$this->use_coupon( $coupon );
				$this->next_request();
				$this->assertSame( GroupState::Ok, LiveCart::groups()->groups()[ $group->id ]->state(), $name );

				add_action( 'woocommerce_after_calculate_totals', $move );
				$this->next_request();
				WC()->cart->calculate_totals();
				$this->assertSame( GroupState::Blocked, LiveCart::groups()->groups()[ $group->id ]->state(), $name );
				remove_action( 'woocommerce_after_calculate_totals', $move );
			}
		}
	}

	/**
	 * @return array<string, array{int, string, string, string, bool}>
	 */
	public static function combinations(): array {
		$sets = array();

		foreach ( array( 0, 2, 3 ) as $decimals ) {
			$sets[ "$decimals decimals, prices without tax" ] = array( $decimals, 'no', 'yes', 'OH', false );

			foreach ( array_keys( self::RATES ) as $state ) {
				foreach ( array( 'yes', 'no' ) as $adjusts ) {
					foreach ( array( false, true ) as $is_exempt ) {
						$sets[ "$decimals decimals, $state" . ( 'yes' === $adjusts ? '' : ', one price for all' ) . ( $is_exempt ? ', exempt' : '' ) ] = array( $decimals, 'yes', $adjusts, $state, $is_exempt );
					}
				}
			}
		}

		return $sets;
	}

	/** Extensions with rates of their own for some products or customers. */
	#[DataProvider( 'channels' )]
	public function test_rates_of_an_extension_are_those_of_the_row( string $channel ): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		add_filter( 'woocommerce_cart_totals_get_item_tax_rates', static fn( array $rates, object $item ): array => 101 === $item->product->get_id() ? array_map( static fn( array $rate ): array => array( 'rate' => 25.0 ) + $rate, $rates ) : $rates, 10, 2 );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$items = ( new SnapshotRepository() )->items( $this->place( $channel ) )[ $group->id ];

		// The tax of the shop is taken out, whatever the customer pays.
		$this->assertSame( '69.072727', $items['host']->get_subtotal() );
	}

	/**
	 * Whoever collects the goods pays the tax of the shop. WooCommerce finds out in the middle of the first calculation
	 * that collecting is the only way, after it took the tax of the customer out of the rows.
	 */
	#[DataProvider( 'channels' )]
	public function test_a_customer_from_another_area_collects_the_goods( string $channel ): void {
		$this->use_settings( 'yes', 'no', 'no' );
		$zone = WC_Shipping_Zones::get_zone( (int) array_key_first( WC_Shipping_Zones::get_zones() ) );

		foreach ( array_keys( $zone->get_shipping_methods() ) as $method ) {
			$zone->delete_shipping_method( $method );
		}

		$zone->add_shipping_method( 'local_pickup' );
		$this->live_in( 'OH', false );
		$group = LiveCart::add( Selections::cable() );
		$this->assertSame( GroupState::Ok, LiveCart::groups()->groups()[ $group->id ]->state() );
		$this->next_request();

		$order = $this->place(
			$channel,
			'cod',
			array(
				'state'    => 'OH',
				'postcode' => self::POSTCODES['OH'],
			)
		);

		$this->assertSame( '69.072727', ( new SnapshotRepository() )->items( $order )[ $group->id ]['host']->get_subtotal() );
	}

	/** The cart page checks the rows before it calculates them. Totals from before a new tax rate are not a conflict. */
	public function test_a_cart_from_before_a_new_tax_rate_is_calculated_again(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$group = LiveCart::add( Selections::cable() );
		$this->next_request();
		$rate = (int) array_key_first( WC_Tax::get_base_tax_rates() );
		WC_Tax::_update_tax_rate( $rate, array( 'tax_rate' => '25.0000' ) );
		$this->next_request();
		do_action( 'woocommerce_check_cart_items' );

		$this->assertSame( array(), wc_get_notices() );
		$this->assertSame( GroupState::Ok, LiveCart::groups()->groups()[ $group->id ]->state() );
		$this->assertSame( '60.784', wc_format_decimal( WC()->cart->get_cart()[ LiveCart::key( $group->id, 'host' ) ]['line_subtotal'] ) );
	}

	private function use_settings( string $includes_tax, string $adjusts, string $rounds_late ): void {
		update_option( 'woocommerce_prices_include_tax', $includes_tax );
		update_option( 'woocommerce_tax_round_at_subtotal', $rounds_late );
		remove_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );

		if ( 'no' === $adjusts ) {
			add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );
		}
	}

	private function live_in( string $state, bool $is_exempt ): void {
		WC()->customer->set_location( 'US', $state, self::POSTCODES[ $state ], 'Springfield' );
		WC()->customer->set_shipping_location( 'US', $state, self::POSTCODES[ $state ], 'Springfield' );
		WC()->customer->set_is_vat_exempt( $is_exempt );
		WC()->customer->save();
	}

	/** Ten percent, or 10 off. */
	private function use_coupon( string $type ): void {
		if ( '' === $type ) {
			return;
		}

		if ( 0 === wc_get_coupon_id_by_code( $type ) ) {
			$coupon = new WC_Coupon();
			$coupon->set_code( $type );
			$coupon->set_discount_type( $type );
			$coupon->set_amount( 'fixed_product' === $type ? 1 : 10 );
			$coupon->save();
		}

		$this->assertTrue( WC()->cart->apply_coupon( $type ) );
		wc_clear_notices();
	}
}
