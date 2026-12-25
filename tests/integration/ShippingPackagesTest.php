<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Engine\Plan\Package;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Coupon;
use WC_Order_Item_Shipping;
use WC_Shipping_Rate;
use WC_Shipping_Zones;

/**
 * What a carrier is asked to quote: every unit in one parcel, its value once, and no weight for a part that the
 * finished product already contains. The expected numbers are worked out by hand.
 *
 * Grams of a unit: lamp 900, clip 50, shade 300, card 20, cable 400, sleeve 30, adapter 200.
 */
final class ShippingPackagesTest extends StoreTestCase {
	use PlacesOrders;

	private const GRAMS = array(
		101 => 400,
		300 => 200,
		601 => 30,
		801 => 900,
		810 => 50,
		820 => 40,
		831 => 300,
		840 => 20,
	);

	protected function setUp(): void {
		parent::setUp();
		$this->use_double( 'carrier' );
	}

	/**
	 * @param array{items: list<array{int, int, string}>, grams: int, value: string, packed: string} $expected
	 */
	#[DataProvider( 'vectors' )]
	public function test_a_vector_with_the_carrier( Vector $vector, string $channel, array $expected ): void {
		$this->patch_catalog( $vector->catalog );
		$this->weigh();
		$key = $vector->inputs[0]->definitionRevision;
		DefinitionStore::publish( $key, get_object_vars( $vector->documents[ $key ] ) );
		LiveCart::add( Json::canonical( $vector->inputs[0] ) );
		$this->next_request();

		$this->assertSame( array( self::plain( $expected ) ), $this->quoted() );

		$this->choose_carrier();
		$this->next_request();
		$order = $this->place( $channel );

		$lines = array_values( $order->get_items( 'shipping' ) );
		$this->assertCount( 1, $lines );
		$this->assertInstanceOf( WC_Order_Item_Shipping::class, $lines[0] );
		$this->assertSame( 'cwchoice_test_carrier', $lines[0]->get_method_id() );
		$this->assertSame( 500 + $expected['grams'] + (int) round( LiveCart::minor( $expected['value'] ) / 100 ), LiveCart::minor( $lines[0]->get_total() ) );
		$this->assertSame( $expected['packed'], html_entity_decode( $lines[0]->get_meta( 'Items' ) ) );
	}

	/**
	 * @return array<string, array{Vector, string, array<string, mixed>}>
	 */
	public static function vectors(): array {
		$expected = array(
			// 60.00 for the lamps and 20.00 for the clips in them.
			'V11' => array(
				'items'  => array( array( 801, 2, '80.00' ) ),
				'grams'  => 1800,
				'value'  => '80.00',
				'packed' => 'Demo Lamp × 2',
			),
			// The fitting service for 12.00 is no goods.
			'V12' => array(
				'items'  => array( array( 801, 2, '68.00' ) ),
				'grams'  => 1800,
				'value'  => '68.00',
				'packed' => 'Demo Lamp × 2',
			),
			// The clip is in the lamp, the shade beside it.
			'V16' => array(
				'items'  => array( array( 801, 1, '40.00' ), array( 831, 1, '12.00' ) ),
				'grams'  => 1200,
				'value'  => '52.00',
				'packed' => 'Demo Lamp × 1, Demo Shade × 1',
			),
			// A card for nothing still weighs something.
			'V18' => array(
				'items'  => array( array( 801, 1, '30.00' ), array( 840, 1, '0.00' ) ),
				'grams'  => 920,
				'value'  => '30.00',
				'packed' => 'Demo Lamp × 1, Demo Card × 1',
			),
		);
		$sets = array();

		foreach ( Vectors::for_test( 'tests/integration/ShippingPackagesTest.php::test_a_vector_with_the_carrier' ) as $name => $set ) {
			foreach ( self::CHANNELS as $channel ) {
				$sets[ "$name, $channel" ] = array( $set[0], $channel, $expected[ $set[0]->id ] );
			}
		}

		return $sets;
	}

	/**
	 * K01: two boxes of 100 g with a left end of 50 g and a right one of 60 g in each are 2 × 210 g for 2 × 25.00, and
	 * two spare adapters of 200 g for 18.00 lie beside them. K03 wants two more boxes than there are, so nothing is added.
	 */
	public function test_a_container_weighs_what_is_in_it_and_every_unit_is_quoted_once(): void {
		$kit = Vectors::get( 'K01' );
		$this->patch_catalog( $kit->catalog );
		DefinitionStore::publish( 'kit@2' );
		LiveCart::add( Json::canonical( $kit->inputs[0] ) );
		$this->next_request();

		$quoted = array(
			self::plain(
				array(
					'items' => array( array( 400, 2, '50.00' ), array( 300, 2, '36.00' ) ),
					'grams' => 820,
					'value' => '86.00',
				)
			),
		);
		$this->assertSame( $quoted, $this->quoted() );
		$this->assertSame( array( 210.0, 200.0 ), array_map( static fn( array $item ): float => (float) $item['grams'], Log::read( 'carrier' )[0]['items'] ) );

		$more = Json::canonical( Vectors::get( 'K03' )->inputs[0] );
		$this->assertSame( 'insufficient_stock', LiveCart::groups()->add( wp_generate_uuid4(), $more, LiveCart::fingerprint( $more ) )->rejection?->code() );
		$this->next_request();
		$this->assertSame( $quoted, $this->quoted() );
		$this->assertSame( '100', wc_get_product( 400 )->get_weight() );
	}

	/**
	 * Some ways of shipping read the weight of the cart instead of its packages. 820 g for K01, 2 × 900 g for lamps with a
	 * clip in each, and what has nothing to do with either: three clips of 50 g, and 7 g from another extension.
	 */
	public function test_the_weight_of_the_cart_is_that_of_the_packages(): void {
		$this->weigh();
		$kit = Vectors::get( 'K01' );
		$this->patch_catalog( $kit->catalog );
		$this->patch_catalog( array( 810 => array( 'stock' => 20 ) ) );
		DefinitionStore::publish( 'kit@2' );
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Json::canonical( $kit->inputs[0] ) );
		LiveCart::add( Selections::lamp( 2 ) );
		WC()->cart->add_to_cart( 810, 3 );
		add_filter( 'woocommerce_cart_contents_weight', static fn( float $weight ): float => $weight + 7.0, 5 );
		$this->next_request();

		$this->assertSame( 820 + 1800 + 150, $this->quoted()[0]['grams'] );

		$statements = $GLOBALS['wpdb']->num_queries;
		$this->assertSame( 820.0 + 1800.0 + 150.0 + 7.0, WC()->cart->get_cart_contents_weight() );
		$this->assertSame( $statements, $GLOBALS['wpdb']->num_queries );
	}

	public function test_builds_of_the_same_products_stay_apart_from_each_other_and_from_ordinary_rows(): void {
		$this->weigh();
		$this->patch_catalog( array( 810 => array( 'stock' => 20 ) ) );
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 1 ) );
		LiveCart::add( Selections::lamp( 2 ) );
		LiveCart::add( Selections::lamp( 1, 'loose' ) );
		WC()->cart->add_to_cart( 810, 3 );
		$this->next_request();

		$this->assertSame(
			array(
				self::plain(
					array(
						'items' => array( array( 801, 1, '40.00' ), array( 801, 2, '80.00' ), array( 801, 1, '30.00' ), array( 810, 1, '4.00' ), array( 810, 3, '21.00' ) ),
						'grams' => 4 * 900 + 4 * 50,
						'value' => '175.00',
					)
				),
			),
			$this->quoted()
		);
	}

	/** Nobody packs the service that the lamp stands for here, so its parts are goods of their own. */
	public function test_parts_of_a_host_that_needs_no_shipping_are_shipped_by_themselves(): void {
		$this->weigh();
		$this->patch_catalog( array( 801 => array( 'virtual' => true ) ) );
		DefinitionStore::publish( 'lamp@1' );

		// What the order will record: no box, and two clips of 50 g.
		$packages = LiveCart::quotes()->quote( Selections::lamp( 2, 'fitted' ) )->plan?->packages;
		$this->assertSame( array( array( 'separate', 100, 2000 ) ), array_map( static fn( Package $package ): array => array( $package->id, $package->grams, $package->value ), $packages ?? array() ) );

		LiveCart::add( Selections::lamp( 2, 'fitted' ) );
		LiveCart::add( Selections::lamp( 1, 'loose' ) );
		$this->next_request();

		$this->assertSame(
			array(
				self::plain(
					array(
						'items' => array( array( 810, 2, '20.00' ), array( 810, 1, '4.00' ) ),
						'grams' => 150,
						'value' => '24.00',
					)
				),
			),
			$this->quoted()
		);
	}

	/** The product of the service is an ordinary one here, and only its role says that there is nothing to ship. */
	#[DataProvider( 'channels' )]
	public function test_a_service_needs_no_shipping_whatever_its_product_is( string $channel ): void {
		$this->weigh();
		$this->patch_catalog( array( 820 => array( 'virtual' => false ) ) );
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 1, 'split' ) );
		$this->next_request();

		$this->assertSame(
			array(
				self::plain(
					array(
						'items' => array( array( 801, 1, '34.00' ) ),
						'grams' => 900,
						'value' => '34.00',
					)
				),
			),
			$this->quoted()
		);

		// Without anything else nobody asks for a way of shipping, and the order can be placed without one.
		$this->patch_catalog(
			array(
				801 => array( 'virtual' => true ),
				810 => array( 'virtual' => true ),
			)
		);
		$this->next_request();
		$this->assertFalse( WC()->cart->needs_shipping() );
		WC()->shipping()->reset_shipping();
		$order = $this->place( $channel );
		$this->assertSame( array(), $order->get_items( 'shipping' ) );
		$this->assertFalse( $order->needs_shipping() );
	}

	/**
	 * The lamp for 30.00 with a clip for 10.00, twice, and a mat for 9.00.
	 *
	 * @param array<string, mixed> $coupon
	 */
	#[DataProvider( 'coupons' )]
	public function test_the_value_is_what_is_left_after_coupons( array $coupon, string $includes_tax, string $lamp, string $mat, string $value ): void {
		update_option( 'woocommerce_prices_include_tax', $includes_tax );
		$this->weigh();
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 2 ) );
		WC()->cart->add_to_cart( 850 );
		$this->coupon( $coupon );
		$this->next_request();

		$this->assertSame(
			array(
				self::plain(
					array(
						'items' => array( array( 801, 2, $lamp ), array( 850, 1, $mat ) ),
						'grams' => 1800,
						'value' => $value,
					)
				),
			),
			$this->quoted()
		);
		$this->assertEqualsWithDelta( WC()->cart->get_cart_contents_total(), WC()->cart->get_shipping_packages()[0]['contents_cost'], 0.01 );
	}

	/**
	 * @return array<string, array{array<string, mixed>, string, string, string, string}>
	 */
	public static function coupons(): array {
		$percent = array(
			'discount_type' => 'percent',
			'amount'        => 10,
		);

		return array(
			'none'                                 => array( array(), 'no', '80.00', '9.00', '89.00' ),
			'none, prices with 10 percent tax'     => array( array(), 'yes', '72.73', '8.18', '80.91' ),
			'percent of the cart'                  => array( $percent, 'no', '72.00', '8.10', '80.10' ),
			'percent of the cart, prices with tax' => array( $percent, 'yes', '65.45', '7.36', '72.82' ),
			'percent of the main product'          => array( $percent + array( 'product_ids' => array( 800 ) ), 'no', '74.00', '9.00', '83.00' ),
			'percent of the part'                  => array( $percent + array( 'product_ids' => array( 810 ) ), 'no', '78.00', '9.00', '87.00' ),
			// 1.78 for each of the five units.
			'amount off the cart'                  => array(
				array(
					'discount_type' => 'fixed_cart',
					'amount'        => 8.90,
				),
				'no',
				'72.88',
				'7.22',
				'80.10',
			),
		);
	}

	/** WooCommerce compares the whole cart with the smallest amount, whatever is in the parcel. */
	public function test_free_shipping_counts_every_row_once(): void {
		$zone = WC_Shipping_Zones::get_zone( (int) current( WC_Shipping_Zones::get_zones() )['id'] );

		foreach ( $zone->get_shipping_methods() as $method ) {
			if ( 'free_shipping' === $method->id ) {
				update_option(
					$method->get_instance_option_key(),
					array(
						'title'      => 'Free shipping',
						'requires'   => 'min_amount',
						'min_amount' => '80.00',
					)
				);
			}
		}

		DefinitionStore::publish( 'lamp@1' );
		$group = LiveCart::add( Selections::lamp( 2 ) );
		$this->next_request();
		$this->assertContains( 'free_shipping', $this->methods() );

		LiveCart::groups()->quantity( wp_generate_uuid4(), $group->id, 1, 1 );
		$this->next_request();
		$this->assertNotContains( 'free_shipping', $this->methods() );
	}

	/** WooCommerce keeps a rate until the package changes. */
	public function test_another_installed_part_gets_another_rate(): void {
		$this->weigh();
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable( 1, array( 'length' => 'standard' ), false ) );
		$this->next_request();
		$before = $this->rate();
		$count  = count( Log::read( 'carrier' ) );

		$this->next_request();
		$this->assertSame( $before, $this->rate() );

		// next_request() empties an object cache, and with it the version that WooCommerce compares stored rates with.
		if ( ! wp_using_ext_object_cache() ) {
			$this->assertCount( $count, Log::read( 'carrier' ), 'The same cart is quoted once' );
		}

		$without = Selections::cable( 1, array( 'length' => 'standard', 'sleeve' => false ), false ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- One selection.
		$outcome = LiveCart::groups()->replace( wp_generate_uuid4(), $group->id, 1, $without, LiveCart::fingerprint( $without, $group->id ) );
		$this->assertNull( $outcome->rejection );
		$this->next_request();

		// The cable is 38.00 or 40.00, and the sleeve in it was 3.00: one percent of that.
		$this->assertSame( 3, $before - $this->rate() );
	}

	/** Every product in a parcel of its own, as an extension would do it that ships from several places. */
	public function test_packages_that_were_split_before_are_put_right(): void {
		$this->weigh();
		$this->split_by_product( 10 );
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 2, 'split' ) );
		LiveCart::add( Selections::lamp( 1, 'loose' ) );
		$this->next_request();

		$this->assertSame(
			array(
				self::plain(
					array(
						'items' => array( array( 801, 2, '68.00' ), array( 801, 1, '30.00' ) ),
						'grams' => 2700,
						'value' => '98.00',
					)
				),
				self::plain(
					array(
						'items' => array( array( 810, 1, '4.00' ) ),
						'grams' => 50,
						'value' => '4.00',
					)
				),
			),
			$this->quoted()
		);
	}

	/** The parcel of the clips comes first and has nothing left in it. */
	public function test_an_emptied_package_leaves_no_gap(): void {
		$this->weigh();
		$this->split_by_product( 10, true );
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 1 ) );
		$this->next_request();

		$packages = WC()->cart->get_shipping_packages();
		$this->assertSame( array( 0 ), array_keys( $packages ) );
		$this->assertSame( array( 801 ), array_column( $packages[0]['contents'], 'variation_id' ) );
		$this->assertEqualsWithDelta( 40, $packages[0]['contents_cost'], 0.00001 );
	}

	/** Three lamps in parcels of one and two: each has the clips of its own lamps. */
	public function test_a_main_product_in_two_packages_shares_the_value_of_its_parts(): void {
		add_filter(
			'woocommerce_cart_shipping_packages',
			static function ( array $packages ): array {
				$parcels = array();

				foreach ( array( 1, 2 ) as $units ) {
					$parcel = $packages[0];

					foreach ( $parcel['contents'] as $key => $row ) {
						if ( 801 !== $row['variation_id'] && 2 === $units ) {
							unset( $parcel['contents'][ $key ] );
						} elseif ( 801 === $row['variation_id'] ) {
							$parcel['contents'][ $key ] = array(
								'quantity'   => $units,
								'line_total' => $row['line_total'] * $units / 3,
							) + $row;
						}
					}

					$parcel['contents_cost'] = array_sum( array_column( $parcel['contents'], 'line_total' ) );
					$parcels[]               = $parcel;
				}

				return $parcels;
			}
		);
		$this->weigh();
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 3 ) );
		$this->next_request();

		$this->assertSame(
			array(
				self::plain(
					array(
						'items' => array( array( 801, 1, '40.00' ) ),
						'grams' => 900,
						'value' => '40.00',
					)
				),
				self::plain(
					array(
						'items' => array( array( 801, 2, '80.00' ) ),
						'grams' => 1800,
						'value' => '80.00',
					)
				),
			),
			$this->quoted()
		);
	}

	public function test_an_extension_that_filters_later_sees_valid_packages(): void {
		$native = array();
		$seen   = array();
		$first  = static function ( array $packages ) use ( &$native ): array {
			$native = $packages;
			return $packages;
		};
		$last   = static function ( array $packages ) use ( &$seen ): array {
			$seen = $packages;
			return $packages;
		};
		add_filter( 'woocommerce_cart_shipping_packages', $first, 1 );
		add_filter( 'woocommerce_cart_shipping_packages', $last, PHP_INT_MAX );

		$this->weigh();
		DefinitionStore::publish( 'cable@7' );
		$group = LiveCart::add( Selections::cable() );
		WC()->cart->add_to_cart( 850, 2 );
		$this->coupon(
			array(
				'discount_type' => 'percent',
				'amount'        => 10,
			)
		);
		$this->next_request();
		WC()->cart->get_shipping_packages();

		$this->assertSame( array( 0 ), array_keys( $seen ) );
		$this->assertSame( array_keys( $native[0] ), array_keys( $seen[0] ) );
		$this->assertSame( array_diff_key( $native[0], array_flip( array( 'contents', 'contents_cost' ) ) ), array_diff_key( $seen[0], array_flip( array( 'contents', 'contents_cost' ) ) ) );
		$this->assertSame( array( 101, 300, 850 ), self::products( $seen[0] ) );

		foreach ( $seen[0]['contents'] as $key => $row ) {
			$in_cart = WC()->cart->get_cart()[ $key ];
			$this->assertSame( array_keys( $in_cart ), array_keys( $row ) );
			$this->assertSame( array( $in_cart['key'], $in_cart['quantity'], $in_cart['data'] ), array( $row['key'], $row['quantity'], $row['data'] ) );
		}

		// The cable and its sleeve, amounts and taxes.
		$parts = array_values( array_intersect_key( WC()->cart->get_cart(), array_flip( array( LiveCart::key( $group->id, 'host' ), LiveCart::key( $group->id, 'sleeve' ) ) ) ) );
		$host  = $seen[0]['contents'][ LiveCart::key( $group->id, 'host' ) ];

		foreach ( array( 'line_subtotal', 'line_subtotal_tax', 'line_total', 'line_tax' ) as $name ) {
			$this->assertEqualsWithDelta( $parts[0][ $name ] + $parts[1][ $name ], $host[ $name ], 0.00001, $name );
		}

		foreach ( array( 'subtotal', 'total' ) as $name ) {
			$this->assertEqualsWithDelta( array_sum( $parts[0]['line_tax_data'][ $name ] ) + array_sum( $parts[1]['line_tax_data'][ $name ] ), array_sum( $host['line_tax_data'][ $name ] ), 0.00001 );
			$this->assertCount( 1, $host['line_tax_data'][ $name ] );
		}

		// Whoever sorts the rows anew adds them up again.
		$this->assertEqualsWithDelta( array_sum( array_column( $seen[0]['contents'], 'line_total' ) ), $seen[0]['contents_cost'], 0.00001 );

		remove_filter( 'woocommerce_cart_shipping_packages', $last, PHP_INT_MAX );
		$this->split_by_product( PHP_INT_MAX );
		$this->assertEqualsWithDelta( $seen[0]['contents_cost'], array_sum( array_column( WC()->cart->get_shipping_packages(), 'contents_cost' ) ), 0.00001 );
	}

	public function test_only_the_packages_change(): void {
		$this->weigh();
		DefinitionStore::publish( 'lamp@1' );
		$group = LiveCart::add( Selections::lamp( 2 ) );
		$this->next_request();
		$rows = LiveCart::rows();
		WC()->cart->get_shipping_packages();
		$this->next_request();

		$this->assertSame( $rows, LiveCart::rows() );
		$this->assertSame( array( array( 'host', 801, 2, 6000 ), array( 'clip', 810, 2, 2000 ) ), $rows[ $group->id ] );
		$this->assertSame( array( '900', '50' ), array( wc_get_product( 801 )->get_weight(), wc_get_product( 810 )->get_weight() ) );
		$this->assertFalse( wc_get_product( 810 )->is_virtual() );
	}

	/** An extension can put anything there; WooCommerce sorts it out. */
	public function test_what_is_no_package_is_left_alone(): void {
		DefinitionStore::publish( 'lamp@1' );
		LiveCart::add( Selections::lamp( 1 ) );

		foreach ( array( null, array(), array( 'x' => 'y' ), array( array( 'contents' => 'none' ) ) ) as $odd ) {
			$this->assertSame( $odd, apply_filters( 'woocommerce_cart_shipping_packages', $odd ) );
		}
	}

	private function weigh(): void {
		$this->patch_catalog( array_map( static fn( int $grams ): array => array( 'grams' => $grams ), self::GRAMS ) );
	}

	/**
	 * @param array<string, mixed> $props Empty for none.
	 */
	private function coupon( array $props ): void {
		if ( array() !== $props ) {
			$coupon = new WC_Coupon();
			$coupon->set_props( array( 'code' => 'test' ) + $props );
			$coupon->save();
			WC()->cart->apply_coupon( 'test' );
		}
	}

	/** Give every product a package of its own, in the order of the cart or the other way round. */
	private function split_by_product( int $priority, bool $reversed = false ): void {
		add_filter(
			'woocommerce_cart_shipping_packages',
			static function ( array $packages ) use ( $reversed ): array {
				$parcels = array();

				foreach ( $packages as $package ) {
					foreach ( $package['contents'] as $key => $row ) {
						$parcels[ $row['product_id'] ]                   ??= array( 'contents' => array() ) + $package;
						$parcels[ $row['product_id'] ]['contents'][ $key ] = $row;
					}
				}

				foreach ( $parcels as $id => $parcel ) {
					$parcels[ $id ]['contents_cost'] = array_sum( array_column( $parcel['contents'], 'line_total' ) );
				}

				return array_values( $reversed ? array_reverse( $parcels ) : $parcels );
			},
			$priority
		);
	}

	/**
	 * What the carrier is asked for the cart as it is, by package.
	 *
	 * @return list<array<string, mixed>>
	 */
	private function quoted(): array {
		foreach ( array_keys( WC()->cart->get_shipping_packages() ) as $index ) {
			WC()->session->set( "shipping_for_package_$index", null );
		}

		Log::clear();
		WC()->cart->calculate_totals();

		return array_map(
			static fn( array $entry ): array => array(
				'items' => array_map( static fn( array $item ): array => array( $item['variationId'] ?: $item['productId'], $item['quantity'], $item['value'] ), $entry['items'] ), // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
				'grams' => (int) $entry['grams'],
				'value' => $entry['value'],
			),
			Log::read( 'carrier' )
		);
	}

	/**
	 * @param array<string, mixed> $expected
	 * @return array<string, mixed>
	 */
	private static function plain( array $expected ): array {
		return array_intersect_key( $expected, array_flip( array( 'items', 'grams', 'value' ) ) );
	}

	/**
	 * @param array<string, mixed> $package
	 * @return list<int>
	 */
	private static function products( array $package ): array {
		return array_values( array_map( static fn( array $row ): int => $row['variation_id'] ?: $row['product_id'], $package['contents'] ) ); // phpcs:ignore Universal.Operators.DisallowShortTernary -- 0 means none.
	}

	/**
	 * @return list<string>
	 */
	private function methods(): array {
		WC()->cart->calculate_totals();

		return array_values( array_map( static fn( WC_Shipping_Rate $rate ): string => $rate->get_method_id(), WC()->shipping()->get_packages()[0]['rates'] ) );
	}

	/** Of the carrier, in minor units. */
	private function rate(): int {
		WC()->cart->calculate_totals();

		foreach ( WC()->shipping()->get_packages()[0]['rates'] as $rate ) {
			if ( 'cwchoice_test_carrier' === $rate->get_method_id() ) {
				return LiveCart::minor( $rate->get_cost() );
			}
		}

		$this->fail( 'The carrier gave no rate.' );
	}

	private function choose_carrier(): void {
		foreach ( WC()->shipping()->get_packages()[0]['rates'] as $id => $rate ) {
			if ( 'cwchoice_test_carrier' === $rate->get_method_id() ) {
				WC()->session->set( 'chosen_shipping_methods', array( $id ) );
			}
		}
	}
}
