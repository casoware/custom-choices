<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\ProductResolver;
use Casoware\CustomChoices\Catalog\ShopView;
use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\Targets;
use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\IdentityResolver;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductIdentity;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Order;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Data_Store_CPT;
use WC_Product_Grouped;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;

/** What WooCommerce knows about a product, as the evaluator gets it. */
final class SnapshotTest extends StoreTestCase {
	/** The page of a picker or a form must not cost more with every candidate. */
	public function test_a_hundred_candidates_need_no_more_statements_than_ten(): void {
		$ids = $this->many_products( 50 );
		$own = $this->statements( array_slice( $ids, 0, 10 ) );

		$this->assertLessThanOrEqual( $own, $this->statements( $ids ) );
		$this->assertLessThanOrEqual( $own, $this->statements( array( ...$ids, ...range( 900000, 900050 ) ) ), 'Products that do not exist cost nothing extra.' );
	}

	public function test_a_product_object_that_others_share_is_neither_read_nor_changed(): void {
		update_option( 'woocommerce_feature_product_instance_caching_enabled', 'yes' );
		$shared = wc_get_product( 300 );
		$shared->set_price( '1.00' );
		$shared->set_stock_quantity( 1 );
		$shared->set_sku( 'CHANGED' );
		$before = serialize( $shared->get_changes() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Compares objects inside a test.

		$view = $this->view( 300 );

		$this->assertSame( array( 1800, 'ADAPTER', 8 ), array( $view->catalog->product( 300 )?->active_price, $view->catalog->product( 300 )?->own_sku, $view->catalog->pools[300]->quantity ) );
		$this->assertSame( $before, serialize( $shared->get_changes() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- See above.
	}

	/** An amount that the plugin charges in the cart is on a copy and never becomes the price of the product. */
	public function test_an_adjusted_cart_row_is_not_the_catalog_price(): void {
		$key = (string) WC()->cart->add_to_cart( 300 );
		WC()->cart->cart_contents[ $key ]['data']->set_price( '16.20' );

		$this->assertSame( 1800, $this->product( 300 )->active_price );
	}

	public function test_a_part_number_names_one_product_or_none(): void {
		$twin = $this->simple( 'TWIN', '1.00' );
		$this->assertNull( $this->refusal( $twin ) );

		// WooCommerce refuses a second product with the same SKU; an import that writes to the database does not.
		add_filter( 'wc_product_has_unique_sku', '__return_false' );
		$other = $this->simple( 'twin', '1.00' );
		$this->assertSame( IssueCode::MissingSku, $this->refusal( $twin ) );
		$this->assertSame( IssueCode::MissingSku, $this->refusal( $other ) );
		wp_trash_post( $other );
		$this->assertNull( $this->refusal( $twin ), 'A product in the trash claims nothing.' );

		$this->assertSame( IssueCode::MissingSku, $this->refusal( $this->simple( '', '0', true ) ), 'A free service needs its own number as well.' );
		$this->assertNull( $this->refusal( $this->simple( '0', '1.00' ) ), 'Zero is a number.' );

		// Both sources of the number of a variation.
		$this->patch_catalog( array( 801 => array( 'sku' => 'TWIN' ) ) );
		$this->assertSame( IssueCode::MissingSku, $this->refusal( 800, 801, array( 'pa_mount' => 'desk' ) ), 'It does not fall back to the family.' );
		$this->patch_catalog(
			array(
				800 => array( 'sku' => 'TWIN' ),
				801 => array( 'sku' => '' ),
			)
		);
		$this->assertSame( IssueCode::MissingSku, $this->refusal( 800, 801, array( 'pa_mount' => 'desk' ) ), 'A family needs a number of its own too.' );
	}

	public function test_attributes_find_the_variation_that_woocommerce_finds(): void {
		$parent = $this->variable(
			'MATCH',
			array(
				'pa_color'        => array( 'red', 'blue' ),
				'Größe & Schnitt' => array( 'Extra Long / 5"', '10', 'S' ),
				'Info'            => null,
			)
		);
		$size   = sanitize_title( 'Größe & Schnitt' );

		$any_red  = $this->variation( $parent, array( 'pa_color' => 'red', $size => '' ), 5 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A table.
		$red_ten  = $this->variation( $parent, array( 'pa_color' => 'red', $size => '10' ), 1 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A table.
		$disabled = $this->variation( $parent, array( 'pa_color' => 'blue', $size => '10' ), 0, 'private' ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A table.
		$long     = $this->variation( $parent, array( 'pa_color' => '', $size => 'Extra Long / 5"' ), 2 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A table.
		$blue_ten = $this->variation( $parent, array( 'pa_color' => 'blue', $size => '10' ), 9 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A table.
		$bare     = $this->variation( $parent, array( 'pa_color' => 'red', $size => 'S' ), 0 ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- A table.
		delete_post_meta( $bare, 'attribute_pa_color' );
		delete_post_meta( $bare, "attribute_$size" );

		$catalog = $this->view( $parent, $any_red, $red_ten, $disabled, $long, $blue_ten, $bare )->catalog;
		$this->assertSame( array( 'pa_color', $size ), array_keys( $catalog->products[ $parent ]->axes ), 'Info decides nothing.' );
		$found = array();

		foreach ( array( 'red', 'blue' ) as $color ) {
			foreach ( array( 'Extra Long / 5"', '10', 'S' ) as $cut ) {
				$values = array(
					'pa_color' => $color,
					$size      => $cut,
				);
				$native = ( new WC_Product_Data_Store_CPT() )->find_matching_product_variation(
					wc_get_product( $parent ),
					array(
						'attribute_pa_color' => $color,
						"attribute_$size"    => $cut,
					)
				);
				$mine   = ProductResolver::variation( $catalog, $parent, $values );
				$this->assertSame( $native, $mine ?? 0, "$color, $cut" );

				// A variation ID that WooCommerce would not have found for these values is refused.
				foreach ( array( $any_red, $red_ten, $long, $blue_ten, $bare ) as $variation ) {
					$identity = ( new IdentityResolver( $catalog ) )->resolve( 'host', $parent, $variation, $values );
					$this->assertSame( $variation === $native, $identity instanceof ProductIdentity, "$color, $cut, $variation" );
				}

				$found[] = $native;
			}
		}

		$this->assertSame( array( $long, $red_ten, $any_red, $long, $blue_ten, 0 ), $found );
		$this->assertNull( ProductResolver::variation( $catalog, $parent, array( 'pa_color' => 'red' ) ), 'An open axis is a question, not a wildcard.' );
		$this->assertNull( ProductResolver::variation( $catalog, $parent, array( 'pa_color' => 'green', $size => '10' ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
	}

	public function test_values_of_an_axis_come_in_the_order_of_the_shop(): void {
		$parent = $this->variable( 'SIZES', array( 'pa_size' => array( 'small', 'medium', 'large' ) ) );

		foreach ( array( 'small', 'medium', 'large' ) as $order => $slug ) {
			update_term_meta( get_term_by( 'slug', $slug, 'pa_size' )->term_id, 'order', $order );
		}

		$this->assertSame( array( 'pa_size' => array( 'small', 'medium', 'large' ) ), $this->product( $parent )->axes );
	}

	public function test_units_in_unpaid_orders_of_others_are_not_promised(): void {
		$this->fix_clock( 'now' );
		$other = $this->order_holding( 300, 3 );
		$own   = $this->order_holding( 300, 2 );
		$left  = function (): int {
			$own  = WC()->session->get( 'order_awaiting_payment' ) ?? WC()->session->get( 'store_api_draft_order' ) ?? 0;
			$left = $this->view( 300 )->catalog->pools[300]->quantity;
			$this->assertSame( 8 - wc_get_held_stock_quantity( wc_get_product( 300 ), $own ), $left, 'WooCommerce comes to the same number.' );

			return $left;
		};

		$this->assertSame( 3, $left() );

		foreach ( array( 'order_awaiting_payment', 'store_api_draft_order' ) as $key ) {
			WC()->session->set( $key, $own->get_id() );
			$this->assertSame( 5, $left(), $key );
			WC()->session->set( $key, null );
		}

		foreach ( array(
			'checkout-draft' => 8,
			'pending'        => 3,
		) as $status => $expected ) {
			add_filter( 'woocommerce_reserved_stock_order_statuses', $only = static fn(): array => array( $status ) );
			$this->assertSame( $expected, $left(), "Another extension lets only $status hold stock." );
			remove_filter( 'woocommerce_reserved_stock_order_statuses', $only );
		}

		$other->update_status( 'cancelled' );
		$this->assertSame( 6, $left() );
		$this->fix_clock( '+2 hours' );
		$this->assertSame( 8, $this->view( 300 )->catalog->pools[300]->quantity, 'A hold ends by itself.' );
	}

	public function test_stock_rules_of_a_product(): void {
		$product = wc_get_product( 300 );
		$product->set_backorders( 'notify' );
		$product->set_sold_individually( true );
		$product->set_stock_quantity( -4 );
		$product->save();
		$view = $this->view( 300 );
		$this->assertSame( array( Backorders::Notify, -4 ), array( $view->catalog->pools[300]->backorders, $view->catalog->pools[300]->quantity ) );
		$this->assertSame( array( StockStatus::OnBackorder, true ), array( $view->catalog->products[300]->stock_status, $view->catalog->products[300]->sold_individually ) );

		$parent = wc_get_product( 100 );
		$parent->set_backorders( 'yes' );
		$parent->save();
		$own = wc_get_product( 102 );
		$own->set_manage_stock( true );
		$own->set_stock_quantity( 7 );
		$own->save();
		$view = $this->view( 101, 102 );
		$this->assertSame( array( 100, 102 ), array( $view->catalog->products[101]->stock_owner_id, $view->catalog->products[102]->stock_owner_id ) );
		$this->assertSame( array( Backorders::Yes, Backorders::No, 7 ), array( $view->catalog->pools[100]->backorders, $view->catalog->pools[102]->backorders, $view->catalog->pools[102]->quantity ) );

		// The shop counts nothing at all: the status decides.
		update_option( 'woocommerce_manage_stock', 'no' );
		$view = $this->view( 101, 300 );
		$this->assertSame( array( null, null, array() ), array( $view->catalog->products[101]->stock_owner_id, $view->catalog->products[300]->stock_owner_id, $view->catalog->pools ) );
	}

	/** Rows of the cart are given by product. Two variations that share a pool add up there. */
	public function test_the_rest_of_the_cart_draws_from_the_same_owners(): void {
		$view = $this->builder()->build(
			array( 300 ),
			array(
				101    => 2,
				102    => 3,
				300    => 1,
				600    => 4,
				999999 => 1,
			)
		);

		$this->assertSame(
			array(
				100 => 5,
				300 => 1,
			),
			$view->catalog->cart_demand
		);
		$this->assertSame( 4, $view->catalog->cart_units[600] );
	}

	public function test_prices_are_exact_and_those_of_the_shop(): void {
		$this->assertSame( array( 1800, 2000, true ), $this->price( 300 ) );

		$product = wc_get_product( 300 );
		$product->set_date_on_sale_to( '2020-01-01' );
		$product->save();
		$this->assertSame( array( 2000, 2000, false ), $this->price( 300 ), 'The sale is over.' );

		$product->set_sale_price( '' );
		$product->set_regular_price( '8.405' );
		$product->save();
		$this->assertSame( array( 841, 841, false ), $this->price( 300 ), 'One unit is rounded half up to the currency.' );

		$product->set_regular_price( '' );
		$product->save();
		$this->assertSame( array( null, null, false ), $this->price( 300 ) );
		$this->assertTrue( $this->product( 300 )->purchasable, 'Only the price is missing.' );

		$this->assertNull( $this->product( 100 )->active_price, 'A variable product has no price of its own.' );

		// Another extension changes prices, and returns a float.
		add_filter( 'woocommerce_product_get_price', static fn( mixed $price, WC_Product $product ): mixed => 203 === $product->get_id() ? 9 * 0.77 : $price, 10, 2 );
		$this->assertSame( 693, $this->product( 203 )->active_price );

		add_filter( 'woocommerce_is_purchasable', '__return_false' );
		$this->assertFalse( $this->product( 203 )->purchasable );
	}

	public function test_a_currency_decides_how_many_decimals_count(): void {
		foreach ( array(
			'JPY' => array( 0, 18 ),
			'KWD' => array( 3, 18000 ),
		) as $currency => list( $decimals, $amount ) ) {
			update_option( 'woocommerce_currency', $currency );
			update_option( 'woocommerce_price_num_decimals', (string) $decimals );
			$view = $this->view( 300 );
			$this->assertSame( array( $currency, $decimals, $amount ), array( $view->prices->currency, $view->prices->decimals, $view->catalog->product( 300 )?->active_price ) );
		}
	}

	public function test_a_variation_takes_tax_class_weight_and_shipping_from_its_parent(): void {
		update_option( 'woocommerce_weight_unit', 'lbs' );
		$parent = wc_get_product( 200 );
		$parent->set_tax_class( 'reduced-rate' );
		$parent->set_weight( '2' );
		$parent->save();
		$variation = wc_get_product( 201 );
		$variation->set_weight( '' );
		$variation->save();

		$this->assertSame( array( 'reduced-rate', 907, false ), array( $this->product( 201 )->tax_class, $this->product( 201 )->grams, $this->product( 201 )->virtual ) );
		$variation->set_virtual( true );
		$variation->save();
		$this->assertTrue( $this->product( 201 )->virtual );
	}

	public function test_a_policy_that_nobody_knows_closes_every_channel(): void {
		update_post_meta( 300, SalesModes::META, 'Both ' );
		$catalog = $this->view( 300, 201 )->catalog;
		$this->assertSame( SalesMode::Disabled, $catalog->products[300]->sales_mode );
		$this->assertSame( array( null, true, false ), array( $catalog->products[201]->sales_mode, $catalog->sells_as_component( $catalog->products[201] ), $catalog->sells_standalone( $catalog->products[201] ) ), 'The variation follows its parent.' );
	}

	public function test_what_cannot_be_sold_is_missing_or_marked(): void {
		$grouped = new WC_Product_Grouped();
		$grouped->set_name( 'Several' );
		$this->assertSame( ProductType::Other, $this->product( $grouped->save() )->type );

		$orphan = $this->variation( $this->variable( 'GONE', array( 'pa_color' => array( 'red' ) ) ), array( 'pa_color' => 'red' ), 0 );
		$GLOBALS['wpdb']->delete( $GLOBALS['wpdb']->posts, array( 'ID' => wp_get_post_parent_id( $orphan ) ) );
		$page = wp_insert_post(
			array(
				'post_type'  => 'page',
				'post_title' => 'A page',
			)
		);
		$this->assertSame( array(), $this->view( $orphan, $page, 999999, 0, -5 )->catalog->products );

		// The variable product became a simple one; WooCommerce keeps its variations.
		wp_set_object_terms( 830, 'simple', 'product_type' );
		clean_post_cache( 830 );
		wc_delete_product_transients( 830 );
		\WC_Cache_Helper::invalidate_cache_group( 'product_830' );
		$this->assertSame( array( ProductType::Simple, ProductType::Other ), array( $this->product( 830 )->type, $this->product( 831 )->type ) );

		wp_update_post(
			array(
				'ID'          => 100,
				'post_status' => 'draft',
			)
		);
		$this->assertSame( IssueCode::ProductUnavailable, $this->refusal( 100, 101, array( 'pa_finish' => 'black' ) ) );
	}

	public function test_the_price_context_describes_the_customer(): void {
		$guest = $this->view( 300 )->prices;
		$this->assertSame( array( 'USD', 2, false, array(), '', false ), array( $guest->currency, $guest->decimals, $guest->tax_included, $guest->roles, $guest->name, $guest->tax_exempt ) );

		$this->act_as( 'manager' );
		WC()->customer->set_is_vat_exempt( true );
		$this->assertSame( array( array( 'shop_manager' ), true ), array( $this->view( 300 )->prices->roles, $this->view( 300 )->prices->tax_exempt ) );
		$this->assertSame( $guest->basis(), $this->view( 300 )->prices->basis(), 'Amounts without tax mean the same for everyone.' );

		update_option( 'woocommerce_prices_include_tax', 'yes' );
		$exempt = $this->view( 300 )->prices->basis();
		WC()->customer->set_is_vat_exempt( false );
		$this->assertTrue( $this->view( 300 )->prices->tax_included );
		$this->assertNotSame( $exempt, $this->view( 300 )->prices->basis() );
	}

	public function test_an_extension_gives_a_customer_other_prices(): void {
		$this->act_as( 'customer' );
		$this->patch_catalog( array( 850 => array( 'active' => 900 ) ) );
		$unpriced = $this->simple( 'UNPRICED', '' );
		$request  = array();

		add_filter(
			'cwchoice_price_context',
			static function ( array $price_list, array $context ) use ( &$request, $unpriced ): array {
				$request = $context;

				return array(
					'name'   => 'trade',
					'prices' => array(
						300       => '15.50',
						100       => '1.00',
						850       => '0',
						$unpriced => '3.00',
						999999    => '1.00',
					),
				);
			},
			10,
			2
		);
		$view = $this->view( 300, 101, 850, $unpriced );

		$this->assertSame(
			array(
				'product_ids'  => array( 100, 101, 300, 850, $unpriced ),
				'user_id'      => (int) username_exists( 'customer' ),
				'roles'        => array( 'customer' ),
				'currency'     => 'USD',
				'decimals'     => 2,
				'tax_included' => false,
				'tax_exempt'   => false,
			),
			$request
		);
		$this->assertSame( 'trade', $view->prices->name );
		$this->assertSame( array( 1550, 2000 ), array( $view->catalog->products[300]->active_price, $view->catalog->products[300]->regular_price ) );
		$this->assertSame( array( null, 4000, 0 ), array( $view->catalog->products[100]->active_price, $view->catalog->products[101]->active_price, $view->catalog->products[850]->active_price ) );
		$this->assertNull( $view->catalog->products[ $unpriced ]->active_price, 'A filter does not put a product on sale that the shop does not sell.' );
	}

	#[DataProvider( 'broken_price_lists' )]
	public function test_a_broken_price_list_changes_nothing( mixed $answer ): void {
		add_filter( 'cwchoice_price_context', static fn(): mixed => $answer );
		$logged = array();
		add_filter(
			'woocommerce_logger_log_message',
			static function ( string $message ) use ( &$logged ): string {
				$logged[] = $message;
				return $message;
			}
		);
		$view = $this->view( 300 );

		$this->assertSame( array( '', 1800 ), array( $view->prices->name, $view->catalog->product( 300 )?->active_price ) );
		$this->assertStringContainsString( 'cwchoice_price_context', implode( $logged ) );
	}

	/**
	 * @return array<string, array{mixed}>
	 */
	public static function broken_price_lists(): array {
		$with = static fn( mixed $name, mixed $prices ): array => array(
			array(
				'name'   => $name,
				'prices' => $prices,
			),
		);

		return array(
			'nothing'             => array( null ),
			'without prices'      => array( array( 'name' => 'trade' ) ),
			'another key'         => array(
				array(
					'name'     => 'trade',
					'prices'   => array(),
					'currency' => 'EUR',
				),
			),
			'prices without name' => $with( '', array( 300 => '1.00' ) ),
			'name with a newline' => $with( "tr\nade", array() ),
			'name too long'       => $with( str_repeat( 'x', 101 ), array() ),
			'below zero'          => $with( 'trade', array( 300 => '-1.00' ) ),
			'a float'             => $with( 'trade', array( 300 => 15.5 ) ),
			'one of two broken'   => $with(
				'trade',
				array(
					300 => '15.50',
					850 => 'free',
				)
			),
			'by SKU'              => $with( 'trade', array( 'ADAPTER' => '1.00' ) ),
		);
	}

	public function test_definitions_reach_their_products_and_variations(): void {
		$target = static fn( array $included, array $excluded = array() ): object => (object) array(
			'include' => array_map( static fn( array $rule ): object => (object) $rule, $included ),
			'exclude' => array_map( static fn( array $rule ): object => (object) $rule, $excluded ),
		);

		foreach ( array(
			'later'   => array( 5, $target( array( array( 'productId' => 100 ) ) ) ),
			'black'   => array( -1, $target( array( array( 'variationId' => 101 ) ) ) ),
			'nowhere' => array( 0, $target( array( array( 'productId' => 100 ) ), array( array( 'productId' => 100 ) ) ) ),
			'partly'  => array( 0, $target( array( array( 'productId' => 100 ) ), array( array( 'variationId' => 102 ) ) ) ),
			'groups'  => array( 0, $target( array( array( 'all' => true ), array( 'productId' => 100, 'category' => 1 ) ) ) ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
			'except'  => array( 0, $target( array( array( 'productId' => 100 ) ), array( array( 'productType' => 'simple' ) ) ) ),
			'other'   => array( 0, $target( array( array( 'productId' => 300 ) ) ) ),
			'paused'  => array( 0, $target( array( array( 'productId' => 100 ) ) ) ),
		) as $id => list( $priority, $targets ) ) {
			DefinitionStore::publish( 'mat@1', compact( 'id', 'priority', 'targets' ) );
		}

		DefinitionStore::open()->pause( 'paused', 2 );
		$found = static fn( int $product, ?int $variation = null ): array => array_map( static fn( Definition $definition ): string => $definition->id, ( new Targets( DefinitionStore::database() ) )->for_host( $product, $variation ) );

		$this->assertSame( array( 'black', 'except', 'groups', 'partly', 'later' ), $found( 100, 101 ) );
		$this->assertSame( array( 'except', 'groups', 'later' ), $found( 100, 102 ) );
		$this->assertSame( array( 'except', 'groups', 'partly', 'later' ), $found( 100 ) );
		$this->assertSame( array( 'groups', 'other' ), $found( 300 ) );
		$this->assertSame( array( 'groups' ), $found( 850 ) );
	}

	private function builder(): SnapshotBuilder {
		return new SnapshotBuilder( DefinitionStore::database() );
	}

	private function view( int ...$ids ): ShopView {
		return $this->builder()->build( array_values( $ids ) );
	}

	private function product( int $id ): Product {
		return $this->view( $id )->catalog->products[ $id ];
	}

	/**
	 * @return array{int|null, int|null, bool} Active price, regular price, on sale.
	 */
	private function price( int $id ): array {
		$product = $this->product( $id );

		return array( $product->active_price, $product->regular_price, $product->on_sale );
	}

	/**
	 * @param array<string, string> $attributes
	 */
	private function refusal( int $product_id, ?int $variation_id = null, array $attributes = array() ): ?IssueCode {
		$identity = ( new IdentityResolver( $this->view( $product_id, $variation_id ?? $product_id )->catalog ) )->resolve( 'host', $product_id, $variation_id, $attributes );

		return is_array( $identity ) ? $identity[0]->error : null;
	}

	/**
	 * Statements of one snapshot when nothing is cached.
	 *
	 * @param list<int> $ids
	 */
	private function statements( array $ids ): int {
		wp_cache_flush();
		$before  = $GLOBALS['wpdb']->num_queries;
		$catalog = $this->builder()->build( $ids )->catalog;
		$count   = $GLOBALS['wpdb']->num_queries - $before;

		foreach ( $ids as $id ) {
			$this->assertSame( $id < 900000, isset( $catalog->products[ $id ] ) );
		}

		return $count;
	}

	/**
	 * Pairs of a simple product and a variation, each variation with a parent and an attribute value of its own.
	 *
	 * @return list<int>
	 */
	private function many_products( int $pairs ): array {
		$ids = array();

		for ( $i = 0; $i < $pairs; $i++ ) {
			$image   = wp_insert_attachment( array( 'post_title' => "Image $i" ) );
			$ids[]   = $this->simple( "MANY-$i", '1.00', image: $image );
			$parent  = $this->variable( "MANY-V-$i", array( 'pa_many' => array( "value-$i", "other-$i" ) ) );
			$ids[]   = $this->variation( $parent, array( 'pa_many' => "value-$i" ), 0 );
			$product = wc_get_product( end( $ids ) );
			$product->set_manage_stock( true );
			$product->set_stock_quantity( 9 );
			$product->set_image_id( $image );
			$product->save();
			$this->order_holding( end( $ids ), 1 );
		}

		return $ids;
	}

	private function simple( string $sku, string $price, bool $is_service = false, int $image = 0 ): int {
		$product = new WC_Product_Simple();
		$product->set_name( "Product $sku" );
		$product->set_sku( $sku );
		$product->set_regular_price( $price );
		$product->set_virtual( $is_service );
		$product->set_image_id( $image );

		return $product->save();
	}

	/**
	 * @param array<string, list<string>|null> $axes Values by name; null for an informational attribute.
	 */
	private function variable( string $sku, array $axes ): int {
		$attributes = array();

		foreach ( $axes as $name => $values ) {
			$attribute = new WC_Product_Attribute();
			$attribute->set_name( $name );
			$attribute->set_variation( null !== $values );

			if ( str_starts_with( $name, 'pa_' ) ) {
				if ( ! taxonomy_exists( $name ) ) {
					wc_create_attribute( array( 'name' => substr( $name, 3 ) ) );
					register_taxonomy( $name, array( 'product' ) );
				}

				$attribute->set_id( wc_attribute_taxonomy_id_by_name( $name ) );
				$values = array_map( static fn( string $slug ): int => get_term_by( 'slug', $slug, $name )->term_id ?? wp_insert_term( ucfirst( $slug ), $name, array( 'slug' => $slug ) )['term_id'], (array) $values );
			}

			$attribute->set_options( $values ?? array( 'made', 'with care' ) );
			$attributes[] = $attribute;
		}

		$product = new WC_Product_Variable();
		$product->set_name( "Product $sku" );
		$product->set_sku( $sku );
		$product->set_attributes( $attributes );

		return $product->save();
	}

	/**
	 * @param array<string, string> $attributes
	 */
	private function variation( int $parent_id, array $attributes, int $order, string $status = 'publish' ): int {
		$variation = new WC_Product_Variation();
		$variation->set_parent_id( $parent_id );
		$variation->set_attributes( $attributes );
		$variation->set_menu_order( $order );
		$variation->set_status( $status );
		$variation->set_regular_price( '1.00' );

		return $variation->save();
	}

	/** An unpaid order that holds stock, as the checkout leaves it. */
	private function order_holding( int $product_id, int $units ): WC_Order {
		$order = wc_create_order();
		$order->add_product( wc_get_product( $product_id ), $units );
		$order->save();
		wc_reserve_stock_for_order( $order );

		return $order;
	}
}
