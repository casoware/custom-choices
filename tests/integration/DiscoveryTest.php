<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use WC_Product_Grouped;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Query;

/**
 * Where a product that is sold only as a component can be found, and by whom.
 *
 * WooCommerce would hide the sleeve from most lists by its own visibility. That is taken away here, so that a list
 * without the sleeve proves the sales policy. The adapter is in the same lists and has to stay.
 */
#[Group( 'Q05a' )]
final class DiscoveryTest extends StoreTestCase {
	private const SLEEVE  = 601;
	private const ADAPTER = 300;

	protected function setUp(): void {
		parent::setUp();

		foreach ( array( self::SLEEVE, self::ADAPTER ) as $id ) {
			wp_set_object_terms( $id, 'Spare parts', 'product_cat' );
			wp_insert_comment(
				array(
					'comment_post_ID'  => $id,
					'comment_content'  => 'Fits well',
					'comment_type'     => 'review',
					'comment_approved' => 1,
				)
			);
		}

		$cable = wc_get_product( 100 );
		$cable->set_upsell_ids( array( self::SLEEVE, self::ADAPTER ) );
		$cable->set_cross_sell_ids( array( self::SLEEVE, self::ADAPTER ) );
		$cable->save();

		// Last, because WooCommerce saves a product that gets a review.
		wp_remove_object_terms( self::SLEEVE, array( 'exclude-from-search', 'exclude-from-catalog' ), 'product_visibility' );
		wp_cache_flush();
		$this->assertSame( 'visible', wc_get_product( self::SLEEVE )->get_catalog_visibility() );
	}

	/**
	 * Each returns the IDs that a list has.
	 *
	 * @return array<string, array{Closure(self): array<mixed>}>
	 */
	public static function lists(): array {
		$both = array( self::SLEEVE, self::ADAPTER );
		$ids  = implode( ',', $both );
		$find = static fn( string $html ): array => array_values( array_filter( $both, static fn( int $id ): bool => str_contains( $html, get_the_title( $id ) ) ) );

		return array(
			'query for products'             => array( static fn(): array => self::query( array( 'post_type' => 'product' ) ) ),
			'query for all types'            => array( static fn(): array => self::query( array( 'post_type' => 'any' ) ) ),
			'query for these products'       => array(
				static fn(): array => self::query(
					array(
						'post_type' => 'product',
						'post__in'  => $both,
					)
				),
			),
			'search by name'                 => array(
				static fn(): array => array(
					...self::query( array( 's' => 'Sleeve' ) ),
					...self::query( array( 's' => 'Adapter' ) ),
				),
			),
			'category'                       => array( static fn(): array => self::query( array( 'product_cat' => 'spare-parts' ) ) ),
			'get_posts()'                    => array(
				static fn(): array => get_posts(
					array(
						'post_type'   => 'product',
						'numberposts' => -1,
						'fields'      => 'ids',
					)
				),
			),
			'get_posts() for these products' => array(
				static fn(): array => get_posts(
					array(
						'post_type' => 'product',
						'include'   => $both,
						'fields'    => 'ids',
					)
				),
			),
			'wc_get_products()'              => array(
				static fn(): array => wc_get_products(
					array(
						'limit'  => -1,
						'return' => 'ids',
					)
				),
			),
			'products shortcode'             => array( static fn(): array => $find( do_shortcode( "[products ids=\"$ids\"]" ) ) ),
			'add_to_cart shortcode'          => array( static fn(): array => array_values( array_filter( $both, static fn( int $id ): bool => '' !== do_shortcode( "[add_to_cart id=\"$id\"]" ) ) ) ),
			'grid of chosen products'        => array( static fn(): array => $find( do_blocks( "<!-- wp:woocommerce/handpicked-products {\"products\":[$ids]} /-->" ) ) ),
			'block of one product'           => array( static fn(): array => array_values( array_filter( $both, static fn( int $id ): bool => str_contains( do_blocks( "<!-- wp:woocommerce/single-product {\"productId\":$id} --><!-- wp:post-title {\"__woocommerceNamespace\":\"woocommerce/product-query/product-title\"} /--><!-- /wp:woocommerce/single-product -->" ), get_the_title( $id ) ) ) ) ),
			'Store API collection'           => array( static fn( self $test ): array => $test->listed( '/wc/store/v1/products?per_page=100' ) ),
			'Store API, any visibility'      => array( static fn( self $test ): array => $test->listed( '/wc/store/v1/products?catalog_visibility=any&per_page=100' ) ),
			'Store API, by SKU'              => array( static fn( self $test ): array => $test->listed( '/wc/store/v1/products?sku=SLEEVE-BLK,ADAPTER' ) ),
			'WordPress route of products'    => array( static fn( self $test ): array => $test->listed( '/wp/v2/product?per_page=100' ) ),
			'WordPress search route'         => array(
				static fn( self $test ): array => array(
					...$test->listed( '/wp/v2/search?search=Sleeve' ),
					...$test->listed( '/wp/v2/search?search=Adapter' ),
				),
			),
			'upsells'                        => array( static fn(): array => array_map( static fn( object $product ): int => $product->get_id(), array_filter( array_map( wc_get_product( ... ), wc_get_product( 100 )->get_upsell_ids() ), 'wc_products_array_filter_visible' ) ) ),
			'related products'               => array( static fn(): array => array( ...wc_get_related_products( self::ADAPTER, 50 ), ...wc_get_related_products( self::SLEEVE, 50 ) ) ),
			'sitemap'                        => array( static fn(): array => array_map( url_to_postid( ... ), array_column( wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, 'product' ), 'loc' ) ) ),
			'reviews'                        => array( static fn(): array => array_map( static fn( object $comment ): int => (int) $comment->comment_post_ID, get_comments( array( 'type' => 'review' ) ) ) ),
			'Store API reviews'              => array( static fn( self $test ): array => array_column( $test->rest( 'GET', '/wc/store/v1/products/reviews' )->get_data(), 'product_id' ) ),
			'products of a group'            => array(
				static function (): array {
					$group = new WC_Product_Grouped();
					$group->set_name( 'Set' );
					$group->set_children( array( self::SLEEVE, self::ADAPTER ) );
					$id = $group->save();

					return wc_get_product( $id )->get_children();
				},
			),
		);
	}

	/**
	 * @param Closure(self): array<mixed> $read
	 */
	#[DataProvider( 'lists' )]
	public function test_only_staff_find_a_component_in_a_list( Closure $read ): void {
		foreach ( array(
			'manager'  => true,
			''         => false,
			'customer' => false,
		) as $login => $is_listed ) {
			// The caches stay: what staff have just read must not reach the public.
			wp_set_current_user( '' === $login ? 0 : (int) username_exists( $login ) );
			$found = array_map( intval( ... ), $read( $this ) );

			$this->assertContains( self::ADAPTER, $found, $login );
			$this->assertSame( $is_listed, in_array( self::SLEEVE, $found, true ), $login );
		}

		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->assertContains( self::SLEEVE, array_map( intval( ... ), $read( $this ) ), 'Nor the other way round' );
	}

	/**
	 * @return array<string, array{string, int}> Route and the status for something that does not exist.
	 */
	public static function single_routes(): array {
		return array(
			'Store API by ID'   => array( '/wc/store/v1/products/%d', 404 ),
			'Store API by slug' => array( '/wc/store/v1/products/%s', 404 ),
			'WordPress route'   => array( '/wp/v2/product/%d', 404 ),
			'review'            => array( '/wp/v2/comments/%c', 404 ),
			'embed'             => array( '/oembed/1.0/embed?url=%u', 404 ),
		);
	}

	#[DataProvider( 'single_routes' )]
	public function test_only_staff_can_read_a_component( string $route, int $missing ): void {
		unset( $GLOBALS['post'] );

		foreach ( array( self::SLEEVE, self::ADAPTER ) as $id ) {
			$path = strtr(
				$route,
				array(
					'%d' => (string) $id,
					'%s' => get_post( $id )->post_name,
					'%c' => (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( "SELECT MAX(comment_ID) FROM {$GLOBALS['wpdb']->comments} WHERE comment_post_ID = %d", $id ) ),
					'%u' => rawurlencode( (string) get_permalink( $id ) ),
				)
			);

			foreach ( array( 'manager', '', 'customer' ) as $login ) {
				wp_set_current_user( '' === $login ? 0 : (int) username_exists( $login ) );
				$answer = $this->rest( 'GET', $path );
				$this->assertSame( self::SLEEVE === $id && 'manager' !== $login ? $missing : 200, $answer->get_status(), "$path as $login" );
			}
		}
	}

	/** The answer is the one for a product that never existed, so it does not give the product away. */
	public function test_a_hidden_product_looks_like_a_missing_one(): void {
		foreach ( array( '/wc/store/v1/products/', '/wp/v2/product/' ) as $route ) {
			$this->assertEquals( $this->rest( 'GET', "{$route}999999" )->as_error(), $this->rest( 'GET', $route . self::SLEEVE )->as_error() );
		}

		$this->assertEquals( $this->rest( 'GET', '/wc/store/v1/products/nothing' )->as_error(), $this->rest( 'GET', '/wc/store/v1/products/sleeve-blk' )->as_error() );
	}

	/** Orders, stock and synchronization run without a user. */
	public function test_scheduled_work_sees_the_whole_catalog(): void {
		$this->assertNotContains( self::SLEEVE, self::query( array( 'post_type' => 'product' ) ) );

		$seen = null;
		add_action(
			'action_scheduler_run_queue',
			static function () use ( &$seen ): void {
				$seen = self::query( array( 'post_type' => 'product' ) );
			},
			0
		);
		remove_all_actions( 'action_scheduler_run_queue', 10 );
		do_action( 'action_scheduler_run_queue', 'Test' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- Of Action Scheduler.
		$this->assertContains( self::SLEEVE, $seen );

		add_filter( 'wp_doing_cron', '__return_true' );
		$this->assertContains( self::SLEEVE, self::query( array( 'post_type' => 'product' ) ) );
	}

	/** Staff routes stay complete, and what the public may do with other content does not change. */
	public function test_other_queries_stay_as_they_are(): void {
		$page = wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_title'   => 'Sleeve guide',
				'post_status'  => 'publish',
				'post_content' => "It names 'product' and more",
			)
		);
		$this->assertSame( array( $page ), self::query( array( 's' => 'Sleeve guide' ) ) );
		$this->assertContains( $page, self::query( array( 'post_type' => 'page' ) ) );

		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->assertContains( self::SLEEVE, $this->listed( '/wc/v3/products?per_page=100' ) );
		$this->assertSame( 200, $this->rest( 'GET', '/wc/v3/products/601' )->get_status() );
	}

	/** A variation that is not sold alone, of a product that is. */
	public function test_a_variation_that_is_only_a_component_is_not_offered(): void {
		$this->patch_catalog( array( 102 => array( 'salesMode' => 'component_only' ) ) );

		foreach ( array( 'manager', '', 'customer' ) as $login ) {
			wp_set_current_user( '' === $login ? 0 : (int) username_exists( $login ) );
			$cable = new WC_Product_Variable( 100 );
			$this->assertSame( array( 101 ), array_column( $cable->get_available_variations(), 'variation_id' ), "Form as '$login'" );
			$this->assertFalse( $cable->get_available_variation( new WC_Product_Variation( 102 ) ) );
		}

		wp_set_current_user( 0 );
		$cable = new WC_Product_Variable( 100 );
		$this->assertSame( array( 101 ), $cable->get_visible_children() );
		$this->assertSame( array( 101 ), array_keys( $cable->get_variation_prices()['price'] ), 'The range has no price that nobody can pay' );
		$this->assertSame( array( 101 ), array_column( $this->rest( 'GET', '/wc/store/v1/products/100' )->get_data()['variations'], 'id' ) );
		$this->assertSame( 404, $this->rest( 'GET', '/wc/store/v1/products/102' )->get_status() );
		$this->assertSame( 200, $this->rest( 'GET', '/wc/store/v1/products/101' )->get_status() );
		$this->assertSame( array( 101, 102 ), $cable->get_children(), 'WooCommerce counts the stock of all' );

		foreach ( array( null, 'customer', 'manager' ) as $login ) {
			$this->act_as( $login );
			$this->assertFalse( WC()->cart->add_to_cart( 100, 1, 102, array( 'attribute_pa_finish' => 'blue' ) ), "Blue as '$login'" );
			$this->assertIsString( WC()->cart->add_to_cart( 100, 1, 101, array( 'attribute_pa_finish' => 'black' ) ), "Black as '$login'" );
		}
	}

	/** The parent is a ceiling: a variation of a component stays one, whatever it says itself. */
	public function test_a_variation_cannot_open_its_product(): void {
		$this->patch_catalog( array( 201 => array( 'salesMode' => 'retail' ) ) );

		$this->assertNotContains( 200, self::query( array( 'post_type' => 'product' ) ) );
		$this->assertNotContains( 201, self::query( array( 'post_type' => 'product_variation' ) ) );
		$this->assertContains( 101, self::query( array( 'post_type' => 'product_variation' ) ) );
		$this->assertSame( 404, $this->rest( 'GET', '/wc/store/v1/products/201' )->get_status() );
	}

	/**
	 * Items that nobody can open are named without a link, to whoever looks.
	 *
	 * @param string|null $login Null for a guest.
	 */
	#[TestWith( array( null ) )]
	#[TestWith( array( 'customer' ) )]
	#[TestWith( array( 'manager' ) )]
	public function test_a_part_has_no_link_where_it_was_chosen( ?string $login ): void {
		$this->act_as( $login );
		DefinitionStore::publish( 'cable@7' );
		ClassicChannel::new_page();
		$form = do_shortcode( '[cwchoice_configurator product="100"]' );
		$this->assertStringContainsString( 'data-cwchoice-control="sleeve"', $form );
		$this->assertStringNotContainsString( '/product/sleeve-blk', $form );
		LiveCart::add( Selections::cable() );
		$this->next_request();
		$links = array();

		foreach ( WC()->cart->get_cart() as $key => $row ) {
			$links[ $row['data']->get_id() ] = '' !== apply_filters( 'woocommerce_cart_item_permalink', $row['data']->is_visible() ? $row['data']->get_permalink( $row ) : '', $row, $key ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- As the templates of WooCommerce ask.
		}

		$expected = array(
			101 => true,
			600 => false,
			601 => false,
			602 => false,
			300 => true,
		);
		$this->assertSame( $expected, $links );
		$items = $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['items'];
		$this->assertSame( $expected, array_map( static fn( mixed $link ): bool => (bool) $link, array_column( $items, 'permalink', 'id' ) ) );

		$this->assertSame( 'success', $this->submit_classic_checkout( 'cod' )['result'] );
		$order = $this->placed_orders()[0];
		$html  = (string) wc_get_template_html(
			'order/order-details.php',
			array(
				'order_id'       => $order->get_id(),
				'show_downloads' => false,
			)
		);
		$texts = array( 'order' => $html );

		foreach ( array( 'WC_Email_Customer_Processing_Order', 'WC_Email_New_Order' ) as $type ) {
			$email          = WC()->mailer()->emails[ $type ];
			$email->object  = $order;
			$texts[ $type ] = $email->get_content_html() . $email->get_content_plain();
		}

		foreach ( $texts as $place => $text ) {
			$this->assertStringContainsString( 'Sleeve', $text, $place );
			$this->assertSame( 'WC_Email_New_Order' === $place, str_contains( $text, 'Sleeve Blk' ), "$place: only staff read the name of the product" );
			$this->assertStringNotContainsString( '/product/sleeve-blk', $text, $place );
			$this->assertStringNotContainsString( 'p=601', $text, $place );
		}

		$answer = $this->rest( 'GET', "/wc/store/v1/order/{$order->get_id()}?key={$order->get_order_key()}&billing_email=alex@shop.test" );
		$this->assertSame( 200, $answer->get_status() );
		// An order has links for whole builds only, here as on its page.
		$this->assertSame( array( true, false, false, false, false ), array_map( static fn( array $item ): bool => (bool) $item['permalink'], $answer->get_data()['items'] ) );
	}

	/** A filter for hidden products is a public one, too. */
	public function test_a_filter_for_hidden_products_finds_no_component(): void {
		$this->patch_catalog( array( self::ADAPTER => array( 'visibility' => 'hidden' ) ) );
		wp_set_object_terms( self::SLEEVE, array( 'exclude-from-search', 'exclude-from-catalog' ), 'product_visibility', true );
		$route = '/wc/store/v1/products?catalog_visibility=hidden&include[]=300&include[]=601';

		$this->assertSame( array( self::ADAPTER ), $this->listed( $route ) );
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->assertEqualsCanonicalizing( array( self::SLEEVE, self::ADAPTER ), $this->listed( $route ) );
	}

	/** Reviews are neither shown nor taken; staff read the old ones in the administration. */
	public function test_a_component_takes_no_review(): void {
		foreach ( array( '', 'customer', 'manager' ) as $login ) {
			wp_set_current_user( '' === $login ? 0 : (int) username_exists( $login ) );
			$this->assertSame( array( false, true ), array( comments_open( self::SLEEVE ), comments_open( self::ADAPTER ) ), $login );
		}
	}

	/** Every entrance by which the setting can change: WooCommerce, metadata, and its removal. */
	public function test_a_change_of_the_mode_is_effective_at_once(): void {
		$is_listed = fn(): bool => in_array( self::ADAPTER, self::query( array( 'post_type' => 'product' ) ), true ) && 200 === $this->rest( 'GET', '/wc/store/v1/products/300' )->get_status();
		$this->assertTrue( $is_listed() );

		$adapter = wc_get_product( self::ADAPTER );
		$adapter->update_meta_data( SalesModes::META, 'component_only' );
		$adapter->save();
		$this->assertFalse( $is_listed() );
		$this->assertSame( 'hidden', wc_get_product( self::ADAPTER )->get_catalog_visibility(), 'For exporters that run without a user' );

		update_post_meta( self::ADAPTER, SalesModes::META, 'both' );
		$this->assertTrue( $is_listed() );
		$this->assertSame( 'hidden', wc_get_product( self::ADAPTER )->get_catalog_visibility(), 'Where it is shown is for the merchant to say' );

		update_post_meta( self::ADAPTER, SalesModes::META, 'disabled' );
		$this->assertFalse( $is_listed() );
		delete_post_meta( self::ADAPTER, SalesModes::META );
		$this->assertTrue( $is_listed() );

		// A value that nobody knows is a mistake, and a mistake sells nothing.
		update_post_meta( self::ADAPTER, SalesModes::META, 'Component Only' );
		$this->assertFalse( $is_listed() );
	}

	/**
	 * @return list<int>
	 */
	private function listed( string $route ): array {
		$answer = $this->rest( 'GET', $route );
		$this->assertSame( 200, $answer->get_status(), $route );

		return array_column( $answer->get_data(), 'id' );
	}

	/**
	 * @param array<string, mixed> $arguments
	 * @return list<int>
	 */
	private static function query( array $arguments ): array {
		return ( new WP_Query(
			$arguments + array(
				'posts_per_page' => -1,
				'fields'         => 'ids',
			)
		) )->posts; // phpcs:ignore WordPress.WP.PostsPerPage -- Few products.
	}
}
