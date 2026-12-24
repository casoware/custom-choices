<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Automattic\WooCommerce\Utilities\NumberUtil;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Ledger;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Random\Engine\Mt19937;
use Random\Randomizer;
use WC_Coupon;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Tax;

/**
 * Generated combinations of everything in WooCommerce that has to do with prices, each bought up to the payment. The
 * expected amounts come from Tests\Support\Ledger, which shares no code with the plugin or WooCommerce. No amount may
 * differ by a single minor unit: not in the plan, the items, the snapshot, the order or what the gateway gets.
 *
 * The seed is fixed, and the name of a failed set has the seed, its number and all that was chosen.
 */
#[Group( 'Q03' )]
final class AmountsTableTest extends StoreTestCase {
	use PlacesOrders;

	private const SEED = 20261224;

	private const SETS = 240;

	/** Percent and compound, by state and tax class. Illinois is in the seeded store already. */
	private const RATES = array(
		'IL' => array( array( array( '10.0000', false ) ), array( array( '5.0000', false ) ) ),
		'OH' => array( array( array( '20.0000', false ) ), array( array( '7.0000', false ) ) ),
		'CA' => array( array( array( '7.2500', false ), array( '2.5000', true ) ), array( array( '3.0000', false ), array( '1.1250', false ) ) ),
		'OR' => array( array(), array() ),
	);

	private const POSTCODES = array(
		'IL' => '62701',
		'OH' => '43215',
		'CA' => '90001',
		'OR' => '97301',
	);

	/** Sold in the cart of the cable, or beside it. The sleeve and the bracket have the reduced rate. */
	private const PRODUCTS = array( 101, 300, 600, 601, 602, 850 );

	private const REDUCED = array( 601, 850 );

	/**
	 * @param array<string, mixed> $chosen
	 */
	#[DataProvider( 'combinations' )]
	public function test_no_amount_differs_by_a_minor_unit( array $chosen ): void {
		$rates = $this->set_up_store( $chosen );
		$group = LiveCart::add( Selections::cable( $chosen['quantity'], array( 'length' => $chosen['length'], 'sleeve' => $chosen['sleeve'], 'label' => $chosen['label'] ), $chosen['adapter'] ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One selection.

		if ( $chosen['beside'] > 0 ) {
			WC()->cart->add_to_cart( 850, $chosen['beside'] );
		}

		$rows    = $this->expected_rows( $chosen, $rates );
		$coupons = $this->apply_coupons( $chosen['coupons'], $rows );
		$this->next_request();
		$order = $this->place(
			$chosen['channel'],
			'cwchoice_test',
			array(
				'state'    => $chosen['home'],
				'postcode' => self::POSTCODES[ $chosen['home'] ],
			)
		);

		$ledger = new Ledger( $chosen['includesTax'], $chosen['onePrice'], $chosen['roundsLate'], $chosen['isExempt'], $chosen['isSequential'], wc_get_rounding_precision() - $chosen['decimals'] );
		$bill   = $ledger->bill( $rows, $coupons, 'Store API' === $chosen['channel'] );

		$this->compare( $order, $group->id, $chosen, $rows, $bill, $ledger );
	}

	/**
	 * @return array<string, array{array<string, mixed>}>
	 */
	public static function combinations(): array {
		$random = new Randomizer( new Mt19937( self::SEED ) );
		$one_of = static fn( array $values ): mixed => $values[ $random->getInt( 0, count( $values ) - 1 ) ];
		$sets   = array();

		for ( $number = 1; $number <= self::SETS; $number++ ) {
			$decimals = $one_of( array( 0, 2, 2, 3 ) );
			$prices   = array();

			foreach ( self::PRODUCTS as $id ) {
				$regular       = $random->getInt( 1, 9999 );
				$prices[ $id ] = array( $regular, 0 === $random->getInt( 0, 3 ) ? $random->getInt( 1, $regular ) : $regular );
			}

			$chosen = array(
				'channel'      => $one_of( self::CHANNELS ),
				'decimals'     => $decimals,
				'includesTax'  => $one_of( array( true, false ) ),
				'onePrice'     => $one_of( array( true, false ) ),
				'roundsLate'   => $one_of( array( true, false, false ) ),
				'isExempt'     => 0 === $random->getInt( 0, 4 ),
				'isSequential' => $one_of( array( true, false ) ),
				'shop'         => $one_of( array( 'IL', 'CA' ) ),
				'home'         => $one_of( array_keys( self::RATES ) ),
				'quantity'     => $random->getInt( 1, 7 ),
				'length'       => $one_of( array( 'long', 'long', 'standard' ) ),
				'sleeve'       => $one_of( array( true, true, false ) ),
				'label'        => $one_of( array( 'BENCH', '' ) ),
				'adapter'      => $one_of( array( true, true, false ) ),
				'beside'       => $one_of( array( 0, 0, 1, 3 ) ),
				'prices'       => $prices,
				'coupons'      => array(),
			);

			foreach ( array( 'fixed_product', 'percent', 'fixed_cart' ) as $type ) {
				if ( 0 !== $random->getInt( 0, 2 ) ) {
					continue;
				}

				$is_for_cart         = 'fixed_cart' === $type;
				$chosen['coupons'][] = array(
					'type'         => $type,
					// Percent, or minor units.
					'amount'       => (string) $random->getInt( 1, 'percent' === $type ? 60 : ( $is_for_cart ? 9000 : 1500 ) ),
					'products'     => $is_for_cart ? array() : $one_of( array( array(), array(), array( 100 ), array( 601, 300 ) ) ),
					'excludesSale' => ! $is_for_cart && 0 === $random->getInt( 0, 3 ),
					'limit'        => $is_for_cart ? 0 : $one_of( array( 0, 0, 1, 4 ) ),
				);
			}

			$sets[ 'seed ' . self::SEED . ", set $number: " . wp_json_encode( $chosen ) ] = array( $chosen );
		}

		return $sets;
	}

	/**
	 * @param array<string, mixed> $chosen See combinations().
	 * @return array<string, array<int, list<array{id: int, percent: string, compound: bool}>>> Rates by state and class.
	 */
	private function set_up_store( array $chosen ): array {
		$options = array(
			'woocommerce_price_num_decimals'          => (string) $chosen['decimals'],
			'woocommerce_prices_include_tax'          => $chosen['includesTax'] ? 'yes' : 'no',
			'woocommerce_tax_round_at_subtotal'       => $chosen['roundsLate'] ? 'yes' : 'no',
			'woocommerce_calc_discounts_sequentially' => $chosen['isSequential'] ? 'yes' : 'no',
			'woocommerce_default_country'             => "US:{$chosen['shop']}",
			'woocommerce_store_postcode'              => self::POSTCODES[ $chosen['shop'] ],
		);
		array_map( update_option( ... ), array_keys( $options ), $options );

		if ( $chosen['onePrice'] ) {
			add_filter( 'woocommerce_adjust_non_base_location_prices', '__return_false' );
		}

		// WooCommerce reads once, when it starts, that half a unit of a tax inside the price stays with the shop.
		if ( $chosen['includesTax'] ) {
			add_filter( 'wc_round_tax_total', static fn( float $rounded, float $value, int $decimals ): float => NumberUtil::round( $value, $decimals, PHP_ROUND_HALF_DOWN ), 10, 3 );
		}

		$this->use_double( 'gateway', 'paid' );
		$rates = $this->insert_rates();
		DefinitionStore::publish( 'cable@7' );

		foreach ( $chosen['prices'] as $id => list( $regular, $active ) ) {
			$product = wc_get_product( $id );
			$product->set_regular_price( self::decimal( $regular, $chosen['decimals'] ) );
			$product->set_sale_price( $active < $regular ? self::decimal( $active, $chosen['decimals'] ) : '' );
			$product->set_tax_class( in_array( $id, self::REDUCED, true ) ? 'reduced-rate' : '' );
			$owner = wc_get_product( $product->get_stock_managed_by_id() );

			if ( $owner->managing_stock() ) {
				$owner->set_stock_quantity( 100 );
				$owner->save();
			}

			$product->save();
		}

		$customer = WC()->customer;
		$customer->set_location( 'US', $chosen['home'], self::POSTCODES[ $chosen['home'] ], 'Springfield' );
		$customer->set_shipping_location( 'US', $chosen['home'], self::POSTCODES[ $chosen['home'] ], 'Springfield' );
		$customer->set_is_vat_exempt( $chosen['isExempt'] );
		$customer->save();

		return $rates;
	}

	/**
	 * @return array<string, array<int, list<array{id: int, percent: string, compound: bool}>>>
	 */
	private function insert_rates(): array {
		$rates = array();

		foreach ( self::RATES as $state => $classes ) {
			foreach ( $classes as $index => $own ) {
				$class                     = array( '', 'reduced-rate' )[ $index ];
				$rates[ $state ][ $index ] = array();

				foreach ( $own as $place => list( $percent, $compound ) ) {
					$id = 'IL' === $state
						? (int) array_key_first( WC_Tax::get_rates_for_tax_class( $class ) )
						: WC_Tax::_insert_tax_rate(
							array(
								'tax_rate_country'  => 'US',
								'tax_rate_state'    => $state,
								'tax_rate'          => $percent,
								'tax_rate_name'     => "Tax $place",
								'tax_rate_priority' => $place + 1,
								'tax_rate_compound' => (int) $compound,
								'tax_rate_shipping' => 0,
								'tax_rate_order'    => $place,
								'tax_rate_class'    => $class,
							)
						);

					$rates[ $state ][ $index ][] = compact( 'id', 'percent', 'compound' );
				}
			}
		}

		return $rates;
	}

	/**
	 * The rows that the shopper has to pay for, worked out from the prices of the products and the rules of `cable@7`:
	 * 5 percent off the cable with an adapter, and 10 percent off the adapter, but no more than its price.
	 *
	 * @param array<string, mixed>                                                             $chosen
	 * @param array<string, array<int, list<array{id: int, percent: string, compound: bool}>>> $rates
	 * @return list<array<string, mixed>> See Ledger.
	 */
	private function expected_rows( array $chosen, array $rates ): array {
		$quantity = $chosen['quantity'];
		$price    = static fn( int $id ): int => $chosen['prices'][ $id ][1];
		$rows     = array( array( 'host', 101, $quantity, (int) Ledger::rounded( bcmul( (string) ( $price( 101 ) * $quantity ), $chosen['adapter'] ? '0.95' : '1', 4 ) ) ) );

		if ( 'long' === $chosen['length'] ) {
			$rows[] = array( 'length', 600, $quantity, $price( 600 ) * $quantity );
		}

		if ( $chosen['sleeve'] ) {
			$rows[] = array( 'sleeve', 601, $quantity, $price( 601 ) * $quantity );
		}

		if ( '' !== $chosen['label'] ) {
			$rows[] = array( 'setup', 602, 1, $price( 602 ) );
		}

		if ( $chosen['adapter'] ) {
			$rows[] = array( 'offer', 300, 1, (int) Ledger::rounded( bcmul( (string) $price( 300 ), '0.9', 4 ) ) );
		}

		if ( $chosen['beside'] > 0 ) {
			$rows[] = array( 'beside', 850, $chosen['beside'], $price( 850 ) * $chosen['beside'] );
		}

		return array_map(
			static function ( array $row ) use ( $chosen, $rates ): array {
				list( $key, $id, $units, $amount ) = $row;
				$class                             = in_array( $id, self::REDUCED, true ) ? 1 : 0;

				return array(
					'key'       => $key,
					'units'     => $units,
					'amount'    => $amount,
					'shopRates' => $rates[ $chosen['shop'] ][ $class ],
					'rates'     => $rates[ $chosen['home'] ][ $class ],
					'isOnSale'  => $chosen['prices'][ $id ][1] < $chosen['prices'][ $id ][0],
					'products'  => 101 === $id ? array( 100, 101 ) : array( $id ),
				);
			},
			$rows
		);
	}

	/**
	 * @param list<array<string, mixed>> $coupons
	 * @param list<array<string, mixed>> $rows
	 * @return list<array<string, mixed>> Those that WooCommerce accepts: with a restriction, some row has to fit.
	 */
	private function apply_coupons( array $coupons, array $rows ): array {
		$applied = array();

		foreach ( $coupons as $chosen ) {
			$coupon = new WC_Coupon();
			$coupon->set_code( $chosen['type'] );
			$coupon->set_discount_type( $chosen['type'] );
			$coupon->set_amount( 'percent' === $chosen['type'] ? $chosen['amount'] : self::decimal( (int) $chosen['amount'], wc_get_price_decimals() ) );
			$coupon->set_product_ids( $chosen['products'] );
			$coupon->set_exclude_sale_items( $chosen['excludesSale'] );
			$coupon->set_limit_usage_to_x_items( 0 === $chosen['limit'] ? null : $chosen['limit'] );
			$coupon->save();

			$fits = array_filter( $rows, static fn( array $row ): bool => ( array() === $chosen['products'] || array() !== array_intersect( $chosen['products'], $row['products'] ) ) && ! ( $chosen['excludesSale'] && $row['isOnSale'] ) );
			$this->assertSame( array() !== $fits, WC()->cart->apply_coupon( $chosen['type'] ), $chosen['type'] );

			if ( array() !== $fits ) {
				$applied[] = $chosen;
			}
		}

		wc_clear_notices();
		return $applied;
	}

	/**
	 * @param array<string, mixed>       $chosen
	 * @param list<array<string, mixed>> $rows
	 * @param array<string, mixed>       $bill
	 */
	private function compare( WC_Order $order, string $group_id, array $chosen, array $rows, array $bill, Ledger $ledger ): void {
		$expected = array();
		$actual   = array();
		$own      = ( new SnapshotRepository() )->items( $order )[ $group_id ];
		$items    = $own + array( 'beside' => current( array_filter( $order->get_items(), static fn( mixed $item ): bool => $item instanceof WC_Order_Item_Product && 850 === $item->get_product_id() ) ) );
		$snapshot = ( new SnapshotRepository() )->read( $order, $group_id );

		foreach ( $rows as $row ) {
			$key              = $row['key'];
			$charged          = $bill['rows'][ $key ];
			$item             = $items[ $key ];
			$taxes            = array_map( $ledger->rounded_tax( ... ), $charged['taxes'] );
			$expected[ $key ] = array( $row['units'], (int) Ledger::rounded( $charged['subtotal'] ), (int) Ledger::rounded( $charged['total'] ), array_map( intval( ... ), array_filter( $taxes ) ) );
			$actual[ $key ]   = array( $item->get_quantity(), LiveCart::minor( $item->get_subtotal() ), LiveCart::minor( $item->get_total() ), array_filter( array_map( static fn( string $tax ): int => LiveCart::minor( wc_round_tax_total( (float) $tax ) ), $item->get_taxes()['total'] ) ) );
		}

		$this->assertSame( $expected, $actual, 'Items: units, subtotal, total, taxes by rate' );
		$this->assertCount( count( $rows ), $order->get_items() );
		$this->assertSame( array_column( array_filter( $rows, static fn( array $row ): bool => 'beside' !== $row['key'] ), 'amount', 'key' ), array_column( $snapshot->lines(), 'amount', 'path' ), 'Plan in the snapshot' );

		$shipping = LiveCart::minor( $order->get_shipping_total() );
		$total    = LiveCart::minor( $order->get_total() );
		$this->assertSame( 12 * 10 ** $chosen['decimals'], $shipping );
		$this->assertSame( $bill['total'] + $shipping, $total, 'Total of the order' );

		// What the snapshot says was paid, with the ordinary item beside the group.
		$paid = array_column( array_column( $snapshot->lines(), 'item' ), 'paid' );

		foreach ( $paid as $line ) {
			$this->assertSame( $line['gross'], $line['net'] + array_sum( $line['taxes'] ) );
			$this->assertGreaterThanOrEqual( 0, min( array( $line['net'], ...array_values( $line['taxes'] ) ) ) );
		}

		$beside = 0 === $chosen['beside'] ? 0.0 : ( (float) $items['beside']->get_total() + (float) $items['beside']->get_total_tax() ) * 10 ** $chosen['decimals'];
		$rest   = $total - $shipping - array_sum( array_column( $paid, 'gross' ) );
		$this->assertTrue( $chosen['roundsLate'] && 0 !== $chosen['beside'] ? abs( $rest - $beside ) < 1 : LiveCart::minor( $beside / 10 ** $chosen['decimals'] ) === $rest, "Paid by the lines of the snapshot: $rest left, $beside for the item beside them" );

		// The provider gets rounded lines and the tax. When the shop rounds only the total, it gets them with all decimals.
		$charge = Log::read( 'gateway' )[0];
		$late   = $chosen['roundsLate'];
		$tax    = $late ? array_sum( array_map( static fn( WC_Order_Item $item ): float => $item instanceof WC_Order_Item_Product ? array_sum( array_map( floatval( ... ), $item->get_taxes()['total'] ) ) : 0.0, $order->get_items() ) ) : (float) $charge['tax'];
		$sent   = array_sum( array_map( static fn( array $line ): float => $late ? (float) $line['amount'] : round( (float) $line['amount'], $chosen['decimals'] ), $charge['lines'] ) ) + $tax;
		$this->assertSame( 'charge', $charge['event'] );
		$this->assertSame( array( $total, $total ), array( LiveCart::minor( $charge['total'] ), LiveCart::minor( $sent ) ), 'Lines and tax at the gateway' );
	}

	private static function decimal( int $minor, int $decimals ): string {
		return bcdiv( (string) $minor, bcpow( '10', (string) $decimals ), $decimals );
	}
}
