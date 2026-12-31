<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Storefront\AcceptLink;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

/** What the cart says about the rows of a group, and the link that accepts a new price. */
final class GroupDisplayTest extends StoreTestCase {
	private Group $group;

	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
		$this->group = LiveCart::add( Selections::cable() );
		$this->next_request();
	}

	public function test_the_store_api_tells_blocks_what_belongs_together(): void {
		$items = $this->items();

		$this->assertSame(
			array(
				'Length'             => 'Long',
				'Sleeve'             => 'Yes',
				'Label text'         => 'BENCH ($5.00 once)',
				'Total with choices' => '$121.20',
				''                   => 'Edit choices',
			),
			self::details( $items['host'] )
		);

		$this->assertSame( array( 'Part of' => 'Cab - Black' ), self::details( $items['offer'] ) );
		$this->assertSame(
			array(
				'host'   => null,
				'length' => $items['host']['key'],
				'sleeve' => $items['host']['key'],
				'setup'  => $items['host']['key'],
				'offer'  => null,
			),
			array_map( static fn( array $item ): ?string => ( (array) ( (array) $item['extensions'] )['casoware-custom-choices'] )['shownIn'], $items ),
			'What an answer adds is shown by the main product'
		);

		$this->assertSame(
			array(
				'host'   => true,
				'length' => false,
				'sleeve' => false,
				'setup'  => false,
				'offer'  => true,
			),
			array_map( static fn( array $item ): bool => ( (array) ( (array) $item['extensions'] )['casoware-custom-choices'] )['removable'], $items )
		);
		$this->assertSame(
			array(
				'host'   => true,
				'length' => false,
				'sleeve' => false,
				'setup'  => false,
				'offer'  => false,
			),
			array_map( static fn( array $item ): bool => ( (array) $item['quantity_limits'] )['editable'], $items )
		);
	}

	public function test_what_the_shopper_wrote_is_text(): void {
		$selection                 = json_decode( Selections::cable() );
		$selection->answers->label = '<i>A&amp;';
		WC()->cart->empty_cart();
		LiveCart::add( (string) wp_json_encode( $selection ) );
		$this->next_request();

		$host = $this->items()['host'];
		$html = array_column( $host['item_data'], 'display', 'key' )['Label text'];
		$this->assertSame( '<i>A&amp; ($5.00 once)', html_entity_decode( $html, ENT_QUOTES, 'UTF-8' ) );
		$this->assertStringNotContainsString( '<i>', $html );
	}

	public function test_the_classic_cart_says_once_what_there_is_to_decide(): void {
		$this->raise_price();
		$page = $this->classic_cart();

		$this->assertSame( 1, substr_count( $page, 'cwchoice-problem' ) );
		$this->assertSame( 1, substr_count( $page, 'Accept new price' ) );
		$this->assertSame( 1, substr_count( $page, 'Reconfigure' ) );
		$this->assertStringContainsString( 'New total: $123.20', $page );

		// Until the shopper decides, there is only all or nothing.
		$this->assertSame( 1, substr_count( $page, 'class="remove"' ) );
		$this->assertSame( 1, substr_count( $page, 'cwchoice-part"' ) );
		$this->assertSame( 0, substr_count( $page, 'type="number"' ) );

		// Where the page says amounts relative to an option, the old one is not known.
		$nodes                = json_decode( DefinitionStore::fixture( 'cable@7' ) )->nodes;
		$nodes[0]->relativeTo = 'standard';
		DefinitionStore::publish_next( 'cable@7', array( 'nodes' => $nodes ) );
		$this->patch_catalog( array( 600 => array( 'active' => 1050, 'regular' => 1050 ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
		$this->next_request();
		$this->assertStringContainsString( 'Length: Long: $3.00 more than before', $this->classic_cart() );
	}

	/**
	 * Why a product has no form at the moment: what happens, and what undoes it.
	 *
	 * @return array<string, array{0: Closure(self): mixed, 1: Closure(self): mixed}>
	 */
	public static function closed_hosts(): array {
		return array(
			'not for sale'           => array( self::patch( 'salesMode', 'not_for_sale' ), self::patch( 'salesMode', 'retail' ) ),
			'not published'          => array( self::patch( 'publication', 'draft' ), self::patch( 'publication', 'publish' ) ),
			'without a price'        => array(
				static function (): void {
					add_filter( 'woocommerce_product_variation_get_price', '__return_empty_string' );
				},
				static function (): void {
					remove_filter( 'woocommerce_product_variation_get_price', '__return_empty_string' );
				},
			),
			'its choices are paused' => array(
				static fn() => DefinitionStore::open()->pause( 'cable', DefinitionStore::open()->find( 'cable' )->lock_version ),
				static fn() => DefinitionStore::open()->resume( 'cable', DefinitionStore::open()->find( 'cable' )->lock_version ),
			),
		);
	}

	/** @return Closure(self): void Changes the main product. */
	private static function patch( string $key, string $value ): Closure {
		return static function ( self $test ) use ( $key, $value ): void {
			$test->patch_catalog( array( 100 => array( $key => $value ) ) );
		};
	}

	/**
	 * Nobody is sent to a page without a form. The group can go, and is in order again as soon as the product is.
	 *
	 * @param Closure(self): mixed $close
	 * @param Closure(self): mixed $open
	 */
	#[DataProvider( 'closed_hosts' )]
	public function test_a_group_whose_product_has_no_form_can_only_be_removed( Closure $close, Closure $open ): void {
		$text = 'This product is not available at the moment. Please remove it from your cart, or try again later.';
		$close( $this );
		$this->next_request();

		$items = $this->items();
		$this->assertSame( array( 'blocked', array( 'remove' ) ), $this->state_and_operations() );
		$this->assertSame( $text, self::details( $items['host'] )['Please check'] );
		$this->assertArrayNotHasKey( '', self::details( $items['host'] ) );
		$this->assertTrue( ( (array) ( (array) $items['host']['extensions'] )['casoware-custom-choices'] )['removable'] );

		$page = $this->classic_cart();
		$this->assertStringContainsString( $text, $page );
		$this->assertStringNotContainsString( 'Reconfigure', $page );
		$this->assertStringContainsString( 'class="remove"', $page );

		$open( $this );
		$this->next_request();
		$this->assertSame( array( 'ok', array( 'replace', 'quantity', 'remove' ) ), $this->state_and_operations() );
		$this->assertSame( 'Edit choices', self::details( $this->items()['host'] )[''] );
	}

	/** WooCommerce drops such a row when it loads a cart, and the group would never be complete again. */
	public function test_a_part_that_is_not_published_stays_until_it_is_back(): void {
		$this->patch_catalog( array( 601 => array( 'publication' => 'draft' ) ) );
		$this->next_request();
		$this->assertCount( 5, WC()->cart->get_cart() );
		$this->assertSame( array( 'blocked', array( 'replace', 'quantity', 'remove' ) ), $this->state_and_operations() );

		$this->patch_catalog( array( 601 => array( 'publication' => 'publish' ) ) );
		$this->next_request();
		$this->assertSame( 'ok', $this->state_and_operations()[0] );
	}

	/** WooCommerce shows no form for a simple product that is sold out. One with variations keeps its form. */
	public function test_a_sold_out_product_is_configured_again_only_where_there_is_a_form(): void {
		$this->patch_catalog(
			array(
				100 => array(
					'stock'  => 0,
					'status' => 'outofstock',
				),
			)
		);
		$this->next_request();
		$this->assertContains( 'replace', $this->state_and_operations()[1] );

		WC()->cart->empty_cart();
		DefinitionStore::publish( 'mat@1' );
		LiveCart::add( '{"hostId":850,"attributes":{},"quantity":1,"definitionRevision":"mat@1","answers":{"mounting":"loose"},"choices":[]}' );
		$this->patch_catalog(
			array(
				850 => array(
					'stock'  => 0,
					'status' => 'outofstock',
				),
			)
		);
		$this->next_request();
		$this->assertSame( array( 'blocked', array( 'remove' ) ), $this->state_and_operations() );
		$this->assertStringEndsWith( 'Please remove it from your cart, or try again later.', self::details( $this->items()['host'] )['Please check'] );
	}

	public function test_an_ordinary_row_keeps_its_controls(): void {
		WC()->cart->empty_cart();
		WC()->cart->add_to_cart( 850, 1 );
		$this->next_request();
		$page = $this->classic_cart();

		$this->assertStringContainsString( 'class="remove"', $page );
		$this->assertStringContainsString( 'type="number"', $page );
		$this->assertStringNotContainsString( 'cwchoice', $page );
	}

	public function test_the_link_accepts_the_price_that_the_shopper_read(): void {
		$this->raise_price();
		$url = $this->accept_url();

		$this->assertSame( array(), $this->follow( $url ) );
		$this->assertSame( array( GroupState::Ok, 2, 12320 ), $this->facts() );

		// Going back and following it once more is the same request.
		$this->assertSame( array(), $this->follow( $url ) );
		$this->assertSame( array( GroupState::Ok, 2, 12320 ), $this->facts() );
	}

	public function test_a_price_that_the_shopper_did_not_read_is_not_accepted(): void {
		$this->raise_price();
		$url = $this->accept_url();
		$this->patch_catalog( array( 600 => array( 'active' => 1100 ) ) );
		$this->next_request();

		$this->assertCount( 1, $this->follow( $url ) );
		$this->assertSame( array( GroupState::Changed, 1, 12120 ), $this->facts() );
	}

	public function test_a_link_from_somewhere_else_accepts_nothing(): void {
		$this->raise_price();

		$this->assertSame( array( 'This page is out of date. Please try again.' ), $this->follow( remove_query_arg( '_wpnonce', $this->accept_url() ) ) );
		$this->assertSame( array( 'This page is out of date. Please try again.' ), $this->follow( add_query_arg( '_wpnonce', wp_create_nonce( 'woocommerce-cart' ), $this->accept_url() ) ) );
		$this->assertSame( array( GroupState::Changed, 1, 12120 ), $this->facts() );
	}

	private function raise_price(): void {
		$this->patch_catalog( array( 600 => array( 'active' => 1000 ) ) );
		$this->next_request();
		$this->assertSame( GroupState::Changed, $this->facts()[0] );
	}

	/**
	 * @return array{GroupState, int, int} State, version and the total in minor units.
	 */
	private function facts(): array {
		$group = LiveCart::groups()->groups()[ $this->group->id ];

		return array( $group->state(), $group->version, array_sum( array_column( LiveCart::rows()[ $this->group->id ], 3 ) ) );
	}

	private function accept_url(): string {
		$group = LiveCart::groups()->groups()[ $this->group->id ];

		return AcceptLink::url( $group, (string) $group->assessment->offer->plan->quote_fingerprint );
	}

	/**
	 * @return list<string> The errors that the next page shows.
	 */
	private function follow( string $url ): array {
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $_GET ); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- The nonce is in it.
		$answer = $this->capture( static fn() => self::link()->handle() );
		$_GET   = array();
		$errors = array_column( wc_get_notices( 'error' ), 'notice' );

		$this->assertSame( wc_get_cart_url(), $answer['redirect'] );
		wc_clear_notices();
		$this->next_request();

		return $errors;
	}

	/** The one of the running plugin. */
	private static function link(): AcceptLink {
		foreach ( $GLOBALS['wp_filter']['wp_loaded']->callbacks[15] as $callback ) {
			if ( is_array( $callback['function'] ) && $callback['function'][0] instanceof AcceptLink ) {
				return $callback['function'][0];
			}
		}

		throw new RuntimeException( 'Nobody handles the link.' );
	}

	/**
	 * @return array{string, list<string>} Of the only group, as the Store API says it.
	 */
	private function state_and_operations(): array {
		$group = $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['extensions']->{'casoware-custom-choices'}['groups'][0];

		return array( $group['state'], $group['operations'] );
	}

	private function classic_cart(): string {
		WC()->cart->calculate_totals();
		ob_start();
		wc_get_template( 'cart/cart.php' );

		return (string) ob_get_clean();
	}

	/**
	 * @return array<string, array<string, mixed>> The items of the Store API by path.
	 */
	private function items(): array {
		$items = array();

		foreach ( $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['items'] as $item ) {
			$items[ WC()->cart->get_cart_item( $item['key'] )['cwchoice']['path'] ] = $item;
		}

		return $items;
	}

	/**
	 * @param array<string, mixed> $item
	 * @return array<string, string> Value by name.
	 */
	private static function details( array $item ): array {
		return array_column( $item['item_data'], 'value', 'key' );
	}
}
