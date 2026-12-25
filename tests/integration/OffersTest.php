<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Order\SnapshotRepository;
use Casoware\CustomChoices\Order\StaffView;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WC_Order_Item;
use WC_Order_Item_Product;
use WP_REST_Response;

/**
 * Accessories that a shopper adds with a host: tied to it at the price of the offer, or as an item of their own at the
 * price of the shop.
 */
#[Group( 'Q05a' )]
final class OffersTest extends StoreTestCase {
	/** Host, length, sleeve and setup of the cable without the discount of the adapter. */
	private const ALONE = array( 8000, 1800, 600, 500 );

	/** The shopper decides, in the form and with other clients alike. */
	#[DataProvider( 'channels' )]
	public function test_the_shopper_decides_whether_an_accessory_belongs_to_the_host( string $channel ): void {
		self::publish();
		WC()->cart->add_to_cart( 300, 1 );
		$this->next_request();
		$channel = $this->channel( $channel );

		$channel->quote( 'linked', self::selection( false ) );
		$this->assertTrue( $channel->commit( 'linked' )->is_done() );
		$this->assertSame( array( 7600, 1800, 600, 500, 1620 ), array_column( current( LiveCart::rows() ), 3 ) );
		$this->assertSame( array( 300 => 1 ), LiveCart::retail(), 'The other row is not touched' );

		$channel->quote( 'own', self::selection( true ) );
		$this->assertTrue( $channel->commit( 'own' )->is_done() );
		$rows = LiveCart::rows();
		$this->assertSame( self::ALONE, array_column( end( $rows ), 3 ) );
		$this->assertSame( array( 300 => 2 ), LiveCart::retail(), 'WooCommerce merges it with the same product' );
		$this->assertSame( 12120 + 10900 + 3600, LiveCart::minor( WC()->cart->get_subtotal() ) );

		foreach ( WC()->cart->get_cart() as $row ) {
			$this->assertTrue( 300 !== $row['product_id'] || 1 === $row['quantity'] || ! isset( $row['cwchoice'] ) );
		}
	}

	/** Whoever repeats a request because the answer was lost gets one adapter. */
	public function test_a_repeated_request_adds_the_accessory_once(): void {
		self::publish();
		$quote = LiveCart::fingerprint( self::selection( true ) );
		$group = LiveCart::add( self::selection( true ), 'request-one' );
		$this->assertSame( array( 300 => 1 ), LiveCart::retail() );

		$this->next_request();
		$this->assertTrue( LiveCart::groups()->add( 'request-one', self::selection( true ), $quote )->is_replay );

		// The process died after it stored the cart and before it noted that.
		$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->prefix}cwchoice_requests SET state = 'pending'" );
		$this->next_request();
		$this->assertTrue( LiveCart::groups()->add( 'request-one', self::selection( true ), $quote )->is_replay );

		$this->assertSame( array( array( $group->id ), array( 300 => 1 ) ), array( array_keys( LiveCart::rows() ), LiveCart::retail() ) );
	}

	public function test_the_group_and_the_accessory_come_together_or_not_at_all(): void {
		self::publish();
		WC()->cart->add_to_cart( 810, 1 );
		$this->next_request();
		$before = WC()->cart->get_cart_for_session();
		$quote  = LiveCart::fingerprint( self::selection( true ) );
		$this->use_double( 'fail_add', '300' );

		$this->assertSame( 'commit_failed', LiveCart::groups()->add( 'request-one', self::selection( true ), $quote )->rejection?->code() );
		$this->assertSame( $before, WC()->cart->get_cart_for_session() );
		$this->next_request();
		$this->assertSame( $before, WC()->cart->get_cart_for_session() );

		$this->use_double( 'fail_add', '' );
		$this->assertTrue( LiveCart::groups()->add( 'request-one', self::selection( true ), $quote )->is_done() );
		$this->assertCount( 6, WC()->cart->get_cart() );
	}

	/** What is only sold as a component never gets a row of its own. */
	#[DataProvider( 'channels' )]
	public function test_a_component_cannot_be_asked_for_as_an_item_of_its_own( string $channel ): void {
		self::publish();
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );
		$this->next_request();
		$channel = $this->channel( $channel );

		$channel->quote( 'A', self::selection( true ) );
		$answer = $channel->commit( 'A' );
		$this->assertFalse( $answer->is_done() );
		$this->assertStringContainsString( 'This product is only available as part of another product.', implode( ' ', $answer->messages ) );
		$this->assertSame( array(), WC()->cart->get_cart() );

		$channel->quote( 'B', self::selection( false ) );
		$this->assertTrue( $channel->commit( 'B' )->is_done(), 'With the host it is for sale' );
	}

	public function test_a_forged_request_is_refused_with_a_reason(): void {
		self::publish( array( 'link' => 'linked' ) );
		$quote = fn( string $selection ): array => self::reason( $this->rest( 'POST', '/casoware-custom-choices/v1/quote', array( 'sequence' => 1, 'selection' => json_decode( $selection ) ) ) ); // phpcs:ignore WordPress.Arrays -- Short.
		$this->assertSame( array( 409, 'linked_item', 'offer' ), $quote( self::selection( true ) ), 'The merchant decided' );

		// A part of an answer, by the path that it has in the group.
		$with = static function ( int $product_id, bool $independent ): string {
			$selection            = json_decode( Selections::cable() );
			$selection->choices[] = (object) array(
				'path'        => 'sleeve',
				'productId'   => $product_id,
				'units'       => 1,
				'independent' => $independent,
			);

			return Json::canonical( $selection );
		};
		$this->assertSame( array( 403, 'component_only_detach', 'sleeve' ), $quote( $with( 601, true ) ) );
		$this->assertSame( array( 409, 'linked_item', 'sleeve' ), $quote( $with( 300, true ) ), 'Also when the product could be bought alone' );
		$this->assertSame( array( 400, 'unknown_node', 'choices/1/path' ), $quote( $with( 601, false ) ) );
	}

	/** A guide with a required question cannot be sold by a tick beside another product. */
	public function test_a_product_with_required_choices_is_not_sold_with_a_host(): void {
		self::publish();
		DefinitionStore::publish(
			'guided@3',
			array(
				'targets' => array(
					'include' => array( array( 'productId' => 300 ) ),
					'exclude' => array(),
				),
			)
		);
		$this->next_request();

		$refused = LiveCart::groups()->add( 'request-one', self::selection( true ), 'any' );
		$this->assertSame( array( 'required_choices', 'offer', 422 ), array( $refused->rejection?->code(), $refused->rejection?->details()[0]['path'], $refused->rejection?->http_status() ) );
		$this->assertStringContainsString( 'This product has choices of its own. Please buy it on its own page.', implode( ' ', $refused->rejection->messages() ) );

		// Tied to the host, its choices would be missing in the order.
		$refused = LiveCart::groups()->add( 'request-two', self::selection( false ), 'any' );
		$this->assertSame( array( 'required_choices', 'offer' ), array( $refused->rejection?->code(), $refused->rejection?->details()[0]['path'] ) );
		$this->assertCount( 0, WC()->cart->get_cart() );
	}

	/** The host goes: what is tied to it goes too, and an ordinary item stays. The undo brings back the group alone. */
	#[DataProvider( 'carts' )]
	public function test_removing_the_host_keeps_ordinary_items( string $cart ): void {
		self::publish();
		$group = LiveCart::add( self::selection( true ) );
		$other = LiveCart::add( self::selection( false ) );
		$this->next_request();
		$rows = LiveCart::rows();

		foreach ( array( $group, $other ) as $each ) {
			$key = LiveCart::key( $each->id, 'host' );

			if ( 'Store API' === $cart ) {
				$this->assertSame( 200, $this->rest( 'POST', '/wc/store/v1/cart/remove-item', array( 'key' => $key ) )->get_status() );
			} else {
				WC()->cart->remove_cart_item( $key );
			}

			$this->next_request();
		}

		$this->assertSame( array(), LiveCart::rows() );
		$this->assertSame( array( 300 => 1 ), LiveCart::retail() );
		$this->assertSame( 1800, LiveCart::minor( WC()->cart->get_subtotal() ) );

		$this->assertTrue( LiveCart::groups()->undo( 'request-undo', $other->id )->is_done() );
		$this->assertSame( array( $other->id => $rows[ $other->id ] ), LiveCart::rows() );
		$this->assertSame( array( 300 => 1 ), LiveCart::retail() );
	}

	/** The undo of the host does not sell the ordinary item again. */
	public function test_an_undo_brings_back_the_group_and_no_second_item(): void {
		self::publish();
		$group = LiveCart::add( self::selection( true ) );
		LiveCart::groups()->remove( 'request-remove', $group->id, 1 );
		$this->next_request();
		$undone = LiveCart::groups()->undo( 'request-undo', $group->id )->group;

		$this->assertSame( array( 300 => 1 ), LiveCart::retail() );
		$this->assertSame( $group->apart, $undone?->apart );
	}

	/** Two accessories qualify the host. The discount counts once and goes with the last of them. */
	public function test_the_discount_goes_with_the_last_accessory_that_qualifies(): void {
		self::publish(
			array(
				'link'   => 'linked',
				'source' => array( 'products' => array( array( 'productId' => 300 ), array( 'productId' => 810 ) ) ), // phpcs:ignore WordPress.Arrays -- Short.
				'select' => array(
					'min' => 0,
					'max' => 2,
				),
			)
		);
		$selection          = json_decode( Selections::cable() );
		$selection->choices = array(
			(object) array(
				'path'      => 'offer/a',
				'productId' => 300,
				'units'     => 1,
			),
			(object) array(
				'path'      => 'offer/b',
				'productId' => 810,
				'units'     => 1,
			),
		);

		$group = LiveCart::add( Json::canonical( $selection ) );
		$this->assertSame( array( 7600, 1800, 600, 500, 1620, 630 ), array_column( LiveCart::rows()[ $group->id ], 3 ) );
		$this->assertTrue( LiveCart::groups()->drop( 'request-first', $group->id, 1, 'offer/a' )->is_done() );
		$this->assertSame( array( 7600, 1800, 600, 500, 630 ), array_column( LiveCart::rows()[ $group->id ], 3 ) );
		$this->assertTrue( LiveCart::groups()->drop( 'request-last', $group->id, 2, 'offer/b' )->is_done() );
		$this->assertSame( self::ALONE, array_column( LiveCart::rows()[ $group->id ], 3 ) );
	}

	/** The host asks for an accessory, and the merchant sells it as an item of its own: the row is the shopper's, not the group's. */
	public function test_a_required_ordinary_item_has_no_say_in_the_price_of_the_group(): void {
		self::publish(
			array(
				'link'     => 'independent',
				'required' => true,
				'units'    => array(
					'per'     => 'host',
					'min'     => 1,
					'max'     => 2,
					'step'    => 1,
					'default' => 1,
				),
			)
		);
		$group = LiveCart::add( self::selection( null ) );
		$this->assertStringContainsString( '"path":"offer"', $group->selection, 'Without it the selection would not be valid' );
		$this->assertSame( array( self::ALONE, array( 300 => 2 ) ), array( array_column( LiveCart::rows()[ $group->id ], 3 ), LiveCart::retail() ) );

		// More hosts bring no more of what the shopper buys apart.
		$this->assertTrue( LiveCart::groups()->quantity( 'request-three', $group->id, 1, 3 )->is_done() );
		$this->assertSame( array( 300 => 2 ), LiveCart::retail() );

		// The shop asks more for the ordinary item. It says so itself.
		$this->patch_catalog( array( 300 => array( 'active' => 1900 ) ) );
		$this->next_request();
		$loaded = LiveCart::groups()->groups()[ $group->id ];
		$this->assertSame( array( GroupState::Ok, 12000 + 2700 + 900 + 500 ), array( $loaded->state(), $loaded->subtotal() ) );
		$this->assertTrue( LiveCart::groups()->quantity( 'request-one', $group->id, 2, 1 )->is_done() );

		// A higher price of the host still waits for an answer.
		$this->patch_catalog( array( 101 => array( 'active' => 4100 ) ) );
		$this->next_request();
		$this->assertSame( GroupState::Changed, LiveCart::groups()->groups()[ $group->id ]->state() );
	}

	/** An ordinary row costs what WooCommerce charges for it, and only the plugin knows a price list of a customer. */
	public function test_a_customer_price_applies_to_the_offer_and_not_to_an_item_of_its_own(): void {
		self::publish();
		add_filter(
			'cwchoice_price_context',
			static fn(): array => array(
				'name'   => 'trade',
				'prices' => array( 300 => '10.00' ),
			)
		);
		$linked = LiveCart::quotes()->quote( self::selection( false ) )->plan;
		$own    = LiveCart::quotes()->quote( self::selection( true ) )->plan;
		$this->assertSame( array( 900, 1800 ), array( $linked?->line( 'offer' )?->amount, $own?->line( 'offer' )?->amount ) );

		LiveCart::add( self::selection( true ) );
		$this->assertSame( $own->subtotal, LiveCart::minor( WC()->cart->get_subtotal() ) );
	}

	/** The item of the order is an ordinary one; the record of the build says that it was chosen there. */
	#[DataProvider( 'carts' )]
	public function test_the_order_of_an_ordinary_item( string $checkout ): void {
		self::publish();
		$group = LiveCart::add( self::selection( true ) );
		$this->next_request();
		$this->assertTrue( LiveCart::groups()->quantity( 'request-one', $group->id, 1, 1 )->is_done() );
		$this->next_request();

		if ( 'Store API' === $checkout ) {
			$this->assertSame( 200, $this->submit_block_checkout()->get_status() );
		} else {
			$this->assertSame( 'success', $this->submit_classic_checkout( 'cod' )['result'] );
		}

		$order = $this->placed_orders()[0];
		$items = array_values( array_filter( $order->get_items(), static fn( WC_Order_Item $item ): bool => $item instanceof WC_Order_Item_Product && 300 === $item->get_product_id() ) );
		$this->assertCount( 1, $items );
		$this->assertSame( array( 1, 1800 ), array( $items[0]->get_quantity(), LiveCart::minor( $order->get_line_subtotal( $items[0] ) ) ) );
		$this->assertSame( array(), preg_grep( '/cwchoice/', array_column( array_map( static fn( object $meta ): array => $meta->get_data(), $items[0]->get_meta_data() ), 'key' ) ) );

		$repository = new SnapshotRepository();
		$snapshot   = $repository->read( $order, $group->id );
		$this->assertSame( array( 'host', 'length', 'sleeve', 'setup' ), array_keys( $repository->items( $order )[ $group->id ] ) );
		$this->assertSame( array( 'host', 'length', 'sleeve', 'setup' ), array_keys( $snapshot?->lines() ?? array() ) );
		$this->assertEquals(
			array(
				array(
					'path'        => 'offer',
					'label'       => 'Add an adapter',
					'name'        => 'Adapter',
					'productId'   => 300,
					'variationId' => null,
					'units'       => 1,
				),
			),
			$snapshot->data['independent']
		);

		wp_set_current_user( (int) username_exists( 'manager' ) );
		$host = $repository->items( $order )[ $group->id ]['host'];
		ob_start();
		( new StaffView( $repository ) )->show( $host->get_id(), $host, $host->get_product() );
		$this->assertStringContainsString( 'Chosen as an item of its own: Adapter × 1', (string) ob_get_clean() );
	}

	/**
	 * Before adding, the page says what the offer saves and what an item of its own means.
	 *
	 * @param list<string> $hints
	 * @param list<string> $labels
	 */
	#[DataProvider( 'links' )]
	public function test_the_form_explains_the_link( string $link, string $price, array $hints, array $labels ): void {
		$this->assertSame( array( $price, $hints, $labels ), array_values( $this->explained( array( 'link' => $link ) ) ) );
	}

	/**
	 * @return array<string, array{string, string, list<string>, list<string>}>
	 */
	public static function links(): array {
		$own = 'At the usual price of $18.00 each and without a discount. It stays in the cart when you remove the main product.';

		return array(
			'linked'            => array( 'linked', '+ $16.20 each instead of $18.00', array( 'instead of $18.00' ), array( 'Quantity in total' ) ),
			'up to the shopper' => array( 'shopper', '+ $16.20 each instead of $18.00', array( 'instead of $18.00', $own ), array( 'Quantity in total', 'Add as an item of its own' ) ),
			'independent'       => array( 'independent', '+ $18.00 each', array( $own ), array( 'Quantity in total' ) ),
		);
	}

	/** @param list<string> $labels */
	#[DataProvider( 'unit_rules' )]
	public function test_the_form_explains_the_units( string $per, int $min, int $max, array $labels, string $hint ): void {
		$range = compact( 'per', 'min', 'max' ) + array(
			'step'    => 1,
			'default' => $min,
		);
		$form  = $this->explained(
			array(
				'link'  => 'linked',
				'units' => $range,
			)
		);

		$this->assertSame( array( $labels, '' === $hint ? array() : array( $hint ) ), array( $form['labels'], array_slice( $form['hints'], 1 ) ) );
	}

	/**
	 * @return array<string, array{string, int, int, list<string>, string}>
	 */
	public static function unit_rules(): array {
		return array(
			'for each host, up to the shopper' => array( 'host', 1, 2, array( 'Quantity for each main product' ), '' ),
			'once, up to the shopper'          => array( 'group', 1, 2, array( 'Quantity in total' ), '' ),
			'one for each host'                => array( 'host', 1, 1, array(), '' ),
			'two for each host'                => array( 'host', 2, 2, array(), '2 for each main product' ),
			'one in total'                     => array( 'group', 1, 1, array(), '1 in total, however many main products you buy' ),
		);
	}

	/** What cannot be bought alone is not offered like that, and its price alone is nobody's business. */
	public function test_the_form_says_nothing_about_a_price_that_nobody_can_pay(): void {
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );
		$form = $this->explained( array( 'link' => 'shopper' ) );
		$this->assertSame( array( '+ $16.20 each', array(), array( 'Quantity in total' ) ), array_values( $form ) );

		$public = (string) wp_json_encode( $this->rest( 'GET', '/casoware-custom-choices/v1/products/100/form' )->get_data() );
		$this->assertStringContainsString( '"aloneAmount":null', $public );
		$this->assertStringNotContainsString( '1800', $public );
	}

	/** A component keeps its link whatever the shopper says about it, and only that way it is sold. */
	public function test_a_component_whose_link_is_up_to_the_shopper_is_sold_with_the_host(): void {
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );
		self::publish();
		$definition = DefinitionStore::open()->find( 'cable' );
		$this->act_as( 'manager' );
		$published = $this->rest(
			'POST',
			'/casoware-custom-choices/v1/definitions/cable/publish',
			array(
				'lockVersion'      => $definition->lock_version,
				'expectedRevision' => 7,
			)
		);
		$this->assertSame( 200, $published->get_status(), (string) wp_json_encode( $published->get_data() ) );
		$this->act_as( null );

		$body = array(
			'sequence'  => 1,
			'selection' => json_decode( str_replace( 'cable@7', 'cable@8', self::selection( true ) ) ),
		);
		$this->assertSame( array( 403, 'component_only_detach', 'offer' ), self::reason( $this->rest( 'POST', '/casoware-custom-choices/v1/quote', $body ) ) );

		LiveCart::add( str_replace( 'cable@7', 'cable@8', self::selection( false ) ) );
		$this->assertSame( array(), LiveCart::retail() );
		$this->assertContains( 300, array_column( WC()->cart->get_cart(), 'product_id' ) );
	}

	/** S12: hidden in the shop, and still for sale alone. The web server answers in SalesPolicyTest of the suite http. */
	public function test_an_item_of_its_own_may_be_hidden_in_the_shop(): void {
		self::publish();
		$this->patch_catalog( array( 300 => array( 'visibility' => 'hidden' ) ) );
		LiveCart::add( self::selection( true ) );

		$this->assertSame( array( 300 => 1 ), LiveCart::retail() );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function channels(): array {
		return array(
			'form'      => array( 'form' ),
			'Store API' => array( 'Store API' ),
			'service'   => array( 'service' ),
		);
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function carts(): array {
		return array(
			'classic pages' => array( 'classic' ),
			'Store API'     => array( 'Store API' ),
		);
	}

	/**
	 * What the page of the cable says about the adapter.
	 *
	 * @param array<string, mixed> $changes See publish().
	 * @return array{price: string, hints: list<string>, labels: list<string>}
	 */
	private function explained( array $changes ): array {
		self::publish( $changes );
		$form = ( new ClassicChannel( $this->capture( ... ), fn() => $this->next_request() ) )->show( 100 );
		$slot = '//*[@data-cwchoice-control="offer"]';

		return array(
			'price'  => implode( ' ', $form->texts( "$slot//label[.//input[@data-cwchoice-input]]/span[position() > 1]" ) ),
			'hints'  => $form->texts( "$slot//*[@class='cwchoice-hint']" ),
			'labels' => $form->texts( "$slot//div[@class='cwchoice-details']//label" ),
		);
	}

	private function channel( string $name ): Channel {
		return match ( $name ) {
			'form'      => new ClassicChannel( $this->capture( ... ), fn() => $this->next_request() ),
			'Store API' => new StoreApiChannel( $this->rest( ... ) ),
			default     => new ServiceChannel(),
		};
	}

	/**
	 * The cable with another offer.
	 *
	 * @param array<string, mixed> $changes Of the slot for the adapter; the shopper decides about the link otherwise.
	 */
	private static function publish( array $changes = array( 'link' => 'shopper' ) ): void {
		$nodes = Vectors::copy( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}->nodes );

		foreach ( $changes as $name => $value ) {
			$nodes[3]->$name = $value;
		}

		DefinitionStore::publish( 'cable@7', array( 'nodes' => $nodes ) );
	}

	/** Two cables with one adapter. Null says nothing about the link. */
	private static function selection( ?bool $independent ): string {
		$selection = json_decode( Selections::cable() );

		if ( null !== $independent ) {
			$selection->choices[0]->independent = $independent;
		}

		return Json::canonical( $selection );
	}

	/**
	 * @return array{int, string, string} Status, code and path of the first issue.
	 */
	private static function reason( WP_REST_Response $answer ): array {
		$issue = json_decode( (string) wp_json_encode( $answer->get_data() ), true )['issues'][0];

		return array( $answer->get_status(), $issue['error'], $issue['path'] );
	}
}
