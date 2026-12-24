<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Storefront\AcceptLink;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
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
				'Label text'         => 'BENCH',
				'Total with choices' => '$121.20',
				''                   => 'Edit choices',
			),
			self::details( $items['host'] )
		);

		foreach ( array( 'length', 'sleeve', 'setup', 'offer' ) as $path ) {
			$this->assertSame( array( 'Part of' => 'Cab - Black' ), self::details( $items[ $path ] ) );
		}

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
		$this->assertSame( '<i>A&amp;', html_entity_decode( $html, ENT_QUOTES, 'UTF-8' ) );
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
		$this->assertSame( 4, substr_count( $page, 'cwchoice-part"' ) );
		$this->assertSame( 0, substr_count( $page, 'type="number"' ) );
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
