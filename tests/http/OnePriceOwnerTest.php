<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Catalog\OwnerConflicts;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Form;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WC_Order_Item;
use WC_Order_Item_Product;

/**
 * Another plugin charges for options of a product that has a definition in force: the product cannot be bought, on any
 * way, until one of the two is gone. The mat 850 has an optional choice, the lamp 800 a required one, and the guide
 * 500 has no definition.
 */
#[Group( 'Q13' )]
final class OnePriceOwnerTest extends HttpTestCase {
	private const REFUSAL = 'This product is not available at the moment.';

	private const CODE = 'cwchoice_owner_conflict';

	private const ADDRESS = array(
		'first_name' => 'Alex',
		'last_name'  => 'Example',
		'address_1'  => '100 Example Street',
		'city'       => 'Springfield',
		'state'      => 'IL',
		'postcode'   => '62701',
		'country'    => 'US',
	);

	private static StoredDefinition $mat;

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		self::$mat = DefinitionStore::publish( 'mat@1' );
		DefinitionStore::publish( 'lamp@1' );
		DefinitionStore::publish( 'cable@7' );
	}

	protected function setUp(): void {
		$this->use_double( 'price_owner' );
		$this->settle();
		delete_option( OwnerConflicts::OPTION );

		// The tests share one store, and most of them sell something.
		foreach ( array( 500, 810, 850 ) as $id ) {
			$product = wc_get_product( $id );
			$product->set_manage_stock( true );
			$product->set_stock_quantity( 20 );
			$product->set_stock_status( 'instock' );
			$product->save();
		}
	}

	/** The next process, for example of the suite "integration", would start with the other plugin. */
	protected function tearDown(): void {
		$this->settle();
		$this->use_double( 'price_owner', null );
		parent::tearDown();
	}

	/** @return array<string, array{string}> */
	public static function ways(): array {
		$ways = array( 'link', 'form', 'ajax', 'checkout link', 'order again', 'add-item', 'items', 'batch', 'group', 'group in a batch', 'form of the choices' );

		return array_combine( $ways, array_map( static fn( string $way ): array => array( $way ), $ways ) );
	}

	#[DataProvider( 'ways' )]
	public function test_nothing_gets_into_the_cart_while_both_charge( string $way ): void {
		$shopper = $this->customer();
		$this->add( $shopper, $way, 850 );
		$this->assertSame( array( 850 ), $this->hosts( $shopper ), 'With one owner it sells.' );
		$shopper->store( 'DELETE', 'cart/items' );

		$this->put_dropdowns( 850 );
		$said = $this->add( $shopper, $way, 850 );
		$this->assertSame( array(), $this->hosts( $shopper ) );
		$this->assertStringContainsString( str_starts_with( $said, '{' ) ? 'cwchoice_owner_conflict' : self::REFUSAL, $said );
		$this->assertStringNotContainsStringIgnoringCase( 'plugin already charges', $said );

		// The next request knows that it is over.
		$this->settle();
		$this->add( $shopper, $way, 850 );
		$this->assertSame( array( 850 ), $this->hosts( $shopper ) );
	}

	/** @return array<string, array{string, array<string, string>}> */
	public static function closed(): array {
		return array(
			'only a part'       => array( 'component_only', array() ),
			'a draft'           => array( 'retail', array( 'post_status' => 'draft' ) ),
			'behind a password' => array( 'retail', array( 'post_password' => 'secret' ) ),
		);
	}

	/**
	 * A guest who cannot open the page learns nothing from the conflict: it would say that the product has choices.
	 *
	 * @param array{post_status?: string, post_password?: string} $post
	 */
	#[DataProvider( 'closed' )]
	public function test_nobody_is_told_of_a_product_without_a_page( string $sales_mode, array $post ): void {
		$this->patch_catalog( array( 850 => array( 'salesMode' => $sales_mode ) ) );
		wp_update_post( array( 'ID' => 850 ) + $post );
		$answers = function (): array {
			$shopper = $this->shopper();
			$shopper->store( 'GET', 'cart' );

			return array(
				'quote' => Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . $this->selection() . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0]->body,
				'form'  => $shopper->get( '/wp-json/casoware-custom-choices/v1/products/850/form' )->body,
				'group' => $this->add_group( $shopper )->body,
				'page'  => (string) $this->review( $shopper )->status,
			);
		};
		$shopper = $this->shopper();
		$before  = $answers();
		$this->put_dropdowns( 850 );

		try {
			$this->assertSame( $before, $answers() );

			foreach ( array( 'link', 'form', 'ajax', 'checkout link', 'add-item', 'items', 'batch' ) as $way ) {
				$said = $this->add( $shopper, $way, 850 );
				$this->assertStringNotContainsString( 'owner_conflict', $said, $way );
				$this->assertStringNotContainsString( self::REFUSAL, $said, $way );
				$this->assertSame( array(), $this->hosts( $shopper ), $way );
			}
		} finally {
			$this->patch_catalog( array( 850 => array( 'salesMode' => 'retail' ) ) );
			wp_update_post(
				array(
					'ID'            => 850,
					'post_status'   => 'publish',
					'post_password' => '',
				)
			);
		}
	}

	/** @return array<string, array{string}> */
	public static function native_ways(): array {
		return array_filter( self::ways(), static fn( array $way ): bool => ! str_contains( $way[0], 'group' ) && ! str_contains( $way[0], 'choices' ) );
	}

	/** A shop uses both plugins, each for products of its own. */
	#[DataProvider( 'native_ways' )]
	public function test_products_without_a_definition_are_left_to_the_other_plugin( string $way ): void {
		$this->put_dropdowns( 500 );
		$this->put_dropdowns( 850 );
		$shopper = $this->customer();
		$this->add( $shopper, $way, 500 );
		$cart = $shopper->store( 'GET', 'cart' )->json();

		$this->assertSame( array( 500 ), array_column( $cart['items'], 'id' ) );
		$this->assertSame( array(), $cart['errors'] );
		$this->assertSame( 200, $this->pay( $shopper )->status );
		$this->assertNotContains( 500, (array) $this->remembered() );
	}

	public function test_the_other_plugin_charges_for_its_own_product_as_before(): void {
		$this->put_dropdowns( 500 );
		$shopper = $this->shopper();
		$shopper->post(
			'/product/guide/',
			array(
				'add-to-cart'  => 500,
				'quantity'     => 1,
				$this->field() => '1',
			)
		);
		$row   = $shopper->store( 'GET', 'cart' )->json()['items'][0];
		$alone = (int) round( 100 * (float) wc_get_product( 500 )->get_price() );

		$this->assertSame( $alone + 400, (int) $row['totals']['line_subtotal'] );
		$page = $shopper->get( '/product/guide/' )->body;
		$this->assertStringContainsString( 'name="add-to-cart"', $page );
		$this->assertStringNotContainsString( self::REFUSAL, $page );
	}

	/** The shopper has looked at the price, and the other plugin comes before the last click. */
	public function test_an_owner_between_the_review_and_the_confirmation(): void {
		$shopper = $this->shopper();
		$review  = $this->review( $shopper );
		$this->put_dropdowns( 850 );
		$answer = $shopper->post( '/product/demo-mat/', Form::read( $review->body )->fields() );
		$page   = $this->follow( $shopper, $answer );

		$this->assertStringContainsString( self::REFUSAL, $page->body );
		$this->assertStringNotContainsString( 'name="add-to-cart"', $page->body );
		$this->assertSame( array(), $this->hosts( $shopper ) );

		// The page with the choices is still there when the conflict is over.
		$this->settle();
		$page = $this->follow( $shopper, $answer );
		$shopper->post( '/product/demo-mat/', Form::read( $this->follow( $shopper, $shopper->post( '/product/demo-mat/', Form::read( $page->body )->fields() ) )->body )->fields() );
		$this->assertSame( array( 850 ), $this->hosts( $shopper ) );
	}

	/** It stays in the cart as it was, cannot be paid for or changed, and goes on by itself. */
	public function test_a_group_in_the_cart_waits_until_there_is_one_owner_again(): void {
		$shopper = $this->customer();
		$this->add_group( $shopper );
		$before = $this->group( $shopper );
		$rows   = $this->rows( $shopper );
		$orders = count( $this->placed_orders() );
		$nonce  = $this->checkout_nonce( $shopper );
		$this->assertSame( 'ok', $before['state'] );
		$this->put_dropdowns( 850 );

		$during = $this->group( $shopper );
		$this->assertSame( array( 'blocked', $before['id'], $before['version'] ), array( $during['state'], $during['id'], $during['version'] ) );
		$this->assertSame( array( array( 'owner_conflict', self::REFUSAL ) ), array_map( static fn( array $issue ): array => array( $issue['error'], $issue['message'] ), $during['issues'] ) );
		$this->assertSame( $rows, $this->rows( $shopper ) );
		$this->assertSame( array( 'remove' ), $during['operations'], 'Its page has no form to choose again.' );

		$cart = $shopper->get( '/classic-cart/' )->body;
		$this->assertStringContainsString( self::REFUSAL . ' Please remove it from your cart, or try again later.', $cart );
		$this->assertStringNotContainsString( 'Reconfigure', $cart );

		foreach ( array(
			'quantity' => array( 'quantity' => 2 ),
			'replace'  => array(
				'selection'        => $this->selection( 2 ),
				'quoteFingerprint' => str_repeat( '0', 64 ),
			),
			'accept'   => array( 'quoteFingerprint' => str_repeat( '0', 64 ) ),
		) as $operation => $fields ) {
			$answer = $this->operate(
				$shopper,
				$operation,
				$fields + array(
					'groupId'      => $before['id'],
					'groupVersion' => $before['version'],
				)
			);
			$this->assertSame( array( 409, self::CODE ), array( $answer->status, $answer->json()['code'] ), $operation );
		}

		$native = $shopper->store(
			'POST',
			'cart/update-item',
			array(
				'key'      => $before['hostKey'],
				'quantity' => 2,
			)
		);
		$this->assertSame( array( 409, self::CODE ), array( $native->status, $native->json()['code'] ) );
		$block = $this->pay( $shopper );
		$this->assertSame( array( 409, self::CODE ), array( $block->status, $block->json()['code'] ) );
		$classic = $this->pay_classic( $shopper, $nonce );
		$this->assertSame( 'failure', $classic['result'] );
		$this->assertStringContainsString( self::REFUSAL, $classic['messages'] );
		$this->assertCount( $orders, $this->placed_orders() );
		$this->assertSame( array( $rows, $during ), array( $this->rows( $shopper ), $this->group( $shopper ) ), 'Nothing left the cart and nothing changed in it.' );

		$this->settle();
		$this->assertSame( $before, $this->group( $shopper ) );
		$this->assertSame( 200, $this->pay( $shopper )->status );
		$order = $this->placed_orders()[ $orders ];
		$this->assertSame( array( 850, 810 ), array_values( array_map( static fn( WC_Order_Item $item ): int => $item instanceof WC_Order_Item_Product ? $item->get_product_id() : 0, $order->get_items() ) ) );
	}

	/** Removing is always possible. What was removed comes back only when it can be sold, and is not lost until then. */
	public function test_an_undo_waits_as_well(): void {
		$shopper = $this->shopper();
		$this->add_group( $shopper );
		$group = $this->group( $shopper );
		$rows  = $this->rows( $shopper );
		$this->put_dropdowns( 850 );
		$removed = $this->operate(
			$shopper,
			'remove',
			array(
				'groupId'      => $group['id'],
				'groupVersion' => $group['version'],
			)
		);
		$this->assertSame( 200, $removed->status );
		$undo = fn(): Response => $this->operate( $shopper, 'undo', array( 'groupId' => $group['id'] ) );

		$answer = $undo();
		$this->assertSame( array( 409, self::CODE ), array( $answer->status, $answer->json()['code'] ) );
		$this->assertSame( array(), $this->hosts( $shopper ) );

		$this->settle();
		$this->assertSame( 200, $undo()->status );
		$this->assertSame( $rows, $this->rows( $shopper ) );
		$this->assertSame( 'ok', $this->group( $shopper )['state'] );
	}

	/** The links of the classic cart, which WooCommerce handles by itself. */
	public function test_the_undo_link_of_the_classic_cart(): void {
		$shopper = $this->shopper();
		$this->add_group( $shopper );
		$this->put_dropdowns( 850 );
		$cart = $shopper->get( '/classic-cart/' )->body;
		$this->assertSame( 1, preg_match( '/href="http:\/\/shop\.test([^"]*remove_item=[^"]*)"/', $cart, $remove ) );
		$answer = $shopper->get( html_entity_decode( $remove[1] ), array( 'Referer' => 'http://shop.test/classic-cart/' ) );
		$page   = $this->follow( $shopper, $answer )->body;
		$this->assertSame( 1, preg_match( '/href="http:\/\/shop\.test([^"]*undo_item=[^"]*)"/', $page, $undo ), $page );
		$this->follow( $shopper, $shopper->get( html_entity_decode( $undo[1] ), array( 'Referer' => 'http://shop.test/classic-cart/' ) ) );
		$this->assertSame( array(), $this->hosts( $shopper ) );
	}

	/** A higher price waits for an answer when the other plugin comes: the answer has to wait, too. */
	public function test_a_new_price_cannot_be_accepted_until_there_is_one_owner(): void {
		$shopper = $this->shopper();
		$this->add_group( $shopper );
		$this->patch_catalog( array( 850 => array( 'active' => 1500 ) ) );
		$group = $this->group( $shopper );
		$this->assertSame( 'changed', $group['state'] );
		$accept = fn(): Response => $this->operate(
			$shopper,
			'accept',
			array(
				'groupId'          => $group['id'],
				'groupVersion'     => $group['version'],
				'quoteFingerprint' => $group['offer']['quoteFingerprint'],
			)
		);

		$this->put_dropdowns( 850 );
		$this->assertSame( self::CODE, $accept()->json()['code'] );
		$this->settle();
		$this->assertSame( 'changed', $this->group( $shopper )['state'] );
		$this->assertSame( 200, $accept()->status );
		$this->assertSame( 'ok', $this->group( $shopper )['state'] );
		$this->patch_catalog( array( 850 => array( 'active' => 900 ) ) );
	}

	/** An ordinary row of a product with optional choices, with and without an option of the other plugin in it. */
	public function test_an_ordinary_row_closes_the_checkout_and_stays(): void {
		$shopper = $this->customer();
		$this->add( $shopper, 'add-item', 850 );
		$this->add( $shopper, 'add-item', 500 );
		$nonce  = $this->checkout_nonce( $shopper );
		$orders = count( $this->placed_orders() );
		$this->put_dropdowns( 850 );
		$errors = $shopper->store( 'GET', 'cart' )->json()['errors'];

		$this->assertSame( array( self::CODE ), array_column( $errors, 'code' ) );
		$this->assertStringContainsString( 'Demo Mat', $errors[0]['message'] );
		$this->assertStringEndsWith( self::REFUSAL . ' Please remove it from your cart, or try again later.', $errors[0]['message'] );
		$block = $this->pay( $shopper );
		$this->assertSame( array( 409, self::CODE ), array( $block->status, $block->json()['code'] ) );
		$this->assertSame( 'failure', $this->pay_classic( $shopper, $nonce )['result'] );
		$this->assertCount( $orders, $this->placed_orders() );
		$this->assertSame( array( 850, 500 ), $this->hosts( $shopper ) );

		$this->settle();
		$this->assertSame( array(), $shopper->store( 'GET', 'cart' )->json()['errors'] );
		$this->assertSame( 'success', $this->pay_classic( $shopper, $nonce )['result'] );
		$this->assertCount( $orders + 1, $this->placed_orders() );
	}

	/** The saved cart of a customer comes back after the other plugin was switched on. */
	public function test_a_saved_cart_that_comes_back(): void {
		$this->use_double( 'price_owner', null );
		$this->put_dropdowns( 850 );
		$customer = $this->customer();
		$this->add_group( $customer );
		$group = $this->group( $customer );

		$this->use_double( 'price_owner' );
		$other = $this->shopper();
		$this->add( $other, 'add-item', 500 );
		$other->log_in( 'customer' );
		$this->assertSame( array( 'blocked', $group['id'] ), array( $this->group( $other )['state'], $this->group( $other )['id'] ) );
		$this->assertSame( 409, $this->pay( $other )->status );

		$this->use_double( 'price_owner', null );
		$this->assertSame( 'ok', $this->group( $other )['state'] );
	}

	public function test_the_product_page_says_it_in_place_of_the_form(): void {
		$this->put_dropdowns( 850 );
		$this->put_dropdowns( 800 );
		$staff = $this->shopper();
		$staff->log_in( 'manager' );

		foreach ( array( '/product/demo-mat/', '/product/demo-lamp/' ) as $path ) {
			$page = $this->shopper()->get( $path )->body;
			$this->assertSame( 1, substr_count( $page, self::REFUSAL ), $path );
			$this->assertStringNotContainsString( 'name="add-to-cart"', $page );
			$this->assertStringNotContainsString( 'data-cwchoice-configurator', $page );
			$this->assertStringNotContainsString( 'Only staff', $page );

			$page = $staff->get( $path )->body;
			$this->assertStringContainsString( 'Only staff can see this: another plugin charges for options of this product, and it has choices as well.', $page );
		}

		$shop = $this->shopper()->get( '/shop/' )->body;
		$this->assertStringNotContainsString( '?add-to-cart=850', $shop );
		$this->assertStringContainsString( '?add-to-cart=500', $shop );
	}

	/** Every request would say the same. It is written down once, and staff see it until it is over. */
	public function test_staff_read_it_once_in_the_log_and_on_their_screens(): void {
		$this->put_dropdowns( 850 );
		$this->put_dropdowns( 500 );
		$before  = $this->logged();
		$shopper = $this->customer();

		foreach ( range( 1, 3 ) as $time ) {
			$this->add( $shopper, 'add-item', 850 );
			$this->add( $shopper, 'group', 850 );
			$shopper->get( '/shop/' );
		}

		$new = array_slice( $this->logged(), count( $before ) );
		$this->assertCount( 1, $new, implode( "\n", $new ) );
		$this->assertStringContainsString( 'product 850', $new[0] );

		$staff = $this->shopper();
		$staff->log_in( 'manager' );

		foreach ( array( '/wp-admin/edit.php?post_type=product', '/wp-admin/post.php?post=850&action=edit', '/wp-admin/admin.php?page=casoware-custom-choices' ) as $path ) {
			$page = $staff->get( $path )->body;
			$this->assertSame( 1, preg_match( '#<div class="notice notice-error cwchoice-owned">.*?</div>#s', $page, $notice ), $path );
			$this->assertStringContainsString( 'Demo Mat', $notice[0] );
			$this->assertStringNotContainsString( 'Guide', $notice[0] );
		}

		$this->settle();
		$this->assertStringNotContainsString( 'cwchoice-owned', $staff->get( '/wp-admin/edit.php?post_type=product' )->body );
		$this->assertFalse( $this->remembered() );
	}

	/** Staff save the old dropdowns and see at once what they did, before any shopper comes. */
	public function test_the_product_screen_does_not_wait_for_a_shopper(): void {
		$this->put_dropdowns( 850 );
		$staff = $this->shopper();
		$staff->log_in( 'manager' );
		$this->assertStringContainsString( 'cwchoice-owned', $staff->get( '/wp-admin/post.php?post=850&action=edit' )->body );
		$this->assertStringNotContainsString( 'cwchoice-owned', $this->shopper()->get( '/wp-admin/' )->body );
	}

	/** A definition that is paused leaves the product to the other plugin. */
	public function test_pausing_the_definition_is_a_way_out(): void {
		$this->put_dropdowns( 850 );
		$shopper = $this->shopper();
		$this->add( $shopper, 'add-item', 850 );
		$this->assertSame( array(), $this->hosts( $shopper ) );
		wp_cache_flush();
		$paused = DefinitionStore::open()->pause( self::$mat->key, self::$mat->lock_version );
		$this->add( $shopper, 'add-item', 850 );
		$this->assertSame( array( 850 ), $this->hosts( $shopper ) );
		wp_cache_flush();
		self::$mat = DefinitionStore::open()->resume( $paused->key, $paused->lock_version );
	}

	/** Go on one of the ways that lead into the cart, and return what the shopper is told. */
	private function add( Shopper $shopper, string $way, int $id ): string {
		$item = array(
			'id'       => $id,
			'quantity' => 1,
		);
		$form = array(
			'add-to-cart' => $id,
			'quantity'    => 1,
		);

		switch ( $way ) {
			case 'link':
				return $this->follow( $shopper, $shopper->get( '/shop/?add-to-cart=' . $id ) )->body;
			case 'form':
				return $this->follow( $shopper, $shopper->post( '/shop/', $form ) )->body;
			case 'ajax':
				$shopper->post( '/?wc-ajax=add_to_cart', array( 'product_id' => $id ) + $form );
				return $shopper->get( '/classic-cart/' )->body;
			case 'checkout link':
				return $this->follow( $shopper, $shopper->get( "/checkout-link/?products=$id:1" ) )->body;
			case 'order again':
				return $this->order_again( $shopper, $id );
			case 'add-item':
				return $shopper->store( 'POST', 'cart/add-item', $item )->body;
			case 'items':
				return $shopper->store( 'POST', 'cart/items', $item )->body;
			case 'group':
				return $this->add_group( $shopper )->body;
			case 'form of the choices':
				$review = $this->review( $shopper );
				return str_contains( $review->body, self::REFUSAL ) ? $review->body : $this->follow( $shopper, $shopper->post( '/product/demo-mat/', Form::read( $review->body )->fields() ) )->body;
			default:
				$shopper->store( 'GET', 'cart' );
				$request = 'batch' === $way ? array(
					'path' => '/wc/store/v1/cart/add-item',
					'body' => $item,
				) : array(
					'path' => '/wc/store/v1/cart/extensions',
					'body' => $this->group_request( $shopper ),
				);
				$nonce   = $shopper->get( '/wp-json/wc/store/v1/cart' )->headers['nonce'];
				return $shopper->store(
					'POST',
					'batch',
					array(
						'requests' => array(
							$request + array(
								'method'  => 'POST',
								'headers' => array( 'Nonce' => $nonce ),
							),
						),
					)
				)->body;
		}
	}

	private function order_again( Shopper $shopper, int $id ): string {
		wp_cache_flush();
		$order = wc_create_order( array( 'customer_id' => (int) username_exists( 'customer' ) ) );
		$order->add_product( wc_get_product( $id ), 1 );
		$order->set_created_via( 'admin' );
		$order->set_status( 'completed' );
		$order->save();
		$page = $shopper->get( "/my-account/view-order/{$order->get_id()}/" );
		$this->assertSame( 1, preg_match( '/href="http:\/\/shop\.test([^"]*order_again=[^"]*)"/', $page->body, $link ) );
		$shopper->get( html_entity_decode( $link[1] ) );
		wp_cache_flush();
		$order->delete( true );

		return $shopper->get( '/classic-cart/' )->body;
	}

	private function review( Shopper $shopper ): Response {
		$fields = Form::fields_of( json_decode( $this->selection() ) );

		return $this->follow( $shopper, $shopper->post( '/product/demo-mat/', $fields ) );
	}

	private function follow( Shopper $shopper, Response $answer ): Response {
		return isset( $answer->headers['location'] ) ? $shopper->get( substr( strtok( $answer->headers['location'], '#' ), strlen( 'http://shop.test' ) ) ) : $answer;
	}

	/** The mat with a loose clip. */
	private function selection( int $quantity = 1 ): string {
		return (string) wp_json_encode(
			array(
				'hostId'             => 850,
				'quantity'           => $quantity,
				'definitionRevision' => 'mat@1',
				'attributes'         => (object) array(),
				'answers'            => array( 'mounting' => 'loose' ),
				'choices'            => array(),
			)
		);
	}

	/** @return array<string, mixed> */
	private function group_request( Shopper $shopper ): array {
		$quote = Shopper::parallel( array( $shopper->request( 'POST', '/wp-json/casoware-custom-choices/v1/quote', '{"sequence":1,"selection":' . $this->selection() . '}', array( 'Content-Type' => 'application/json' ) ) ) )[0]->json();

		return array(
			'namespace' => 'casoware-custom-choices',
			'data'      => array(
				'op'               => 'add',
				'requestId'        => wp_generate_uuid4(),
				'selection'        => $this->selection(),
				'quoteFingerprint' => $quote['quoteFingerprint'] ?? str_repeat( '0', 64 ),
			),
		);
	}

	private function add_group( Shopper $shopper ): Response {
		return $shopper->store( 'POST', 'cart/extensions', $this->group_request( $shopper ) );
	}

	/** @param array<string, mixed> $fields */
	private function operate( Shopper $shopper, string $operation, array $fields ): Response {
		return $shopper->store(
			'POST',
			'cart/extensions',
			array(
				'namespace' => 'casoware-custom-choices',
				'data'      => array(
					'op'        => $operation,
					'requestId' => wp_generate_uuid4(),
				) + $fields,
			)
		);
	}

	/**
	 * The only group in the cart.
	 *
	 * @phpstan-impure
	 * @return array<string, mixed>
	 */
	private function group( Shopper $shopper ): array {
		$groups = $shopper->store( 'GET', 'cart' )->json()['extensions']['casoware-custom-choices']['groups'];
		$this->assertCount( 1, $groups );

		return $groups[0];
	}

	/**
	 * @phpstan-impure
	 * @return list<array{string, int, int, string}>
	 */
	private function rows( Shopper $shopper ): array {
		return array_map( static fn( array $item ): array => array( $item['key'], $item['id'], $item['quantity'], $item['totals']['line_subtotal'] ), $shopper->store( 'GET', 'cart' )->json()['items'] );
	}

	/**
	 * @phpstan-impure
	 * @return list<int> Products in the cart without parts.
	 */
	private function hosts( Shopper $shopper ): array {
		return array_values( array_diff( array_column( $shopper->store( 'GET', 'cart' )->json()['items'], 'id' ), array( 810 ) ) );
	}

	private function customer(): Shopper {
		$customer = $this->shopper();
		$customer->log_in( 'customer' );
		$customer->store( 'DELETE', 'cart/items' );

		return $customer;
	}

	private function pay( Shopper $shopper ): Response {
		return $shopper->store(
			'POST',
			'checkout',
			array(
				'billing_address'  => self::ADDRESS + array( 'email' => 'alex@shop.test' ),
				'shipping_address' => self::ADDRESS,
				'payment_method'   => 'cod',
			)
		);
	}

	/** @return array<string, mixed> */
	private function pay_classic( Shopper $shopper, string $nonce ): array {
		$fields = array(
			'billing_phone'                      => '2175550100',
			'billing_email'                      => 'alex@shop.test',
			'payment_method'                     => 'cod',
			'woocommerce-process-checkout-nonce' => $nonce,
		);

		foreach ( self::ADDRESS as $name => $value ) {
			$fields[ "billing_$name" ] = $value;
		}

		return $shopper->post( '/?wc-ajax=checkout', $fields )->json();
	}

	/** From a page that the shopper opened while the cart could be paid for. */
	private function checkout_nonce( Shopper $shopper ): string {
		return $shopper->get( '/classic-checkout/' )->field( 'woocommerce-process-checkout-nonce' );
	}

	private function put_dropdowns( int $id ): void {
		wp_cache_flush();
		ImportStore::put( $id, array( ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][0], array( 'default' => '' ) ) ) );
	}

	private function field(): string {
		return 'addon-' . Vectors::get( 'V21' )->legacy['groups'][0]['fieldId'];
	}

	/** No product has old dropdowns. */
	private function settle(): void {
		foreach ( array( 500, 800, 850 ) as $id ) {
			delete_post_meta( $id, ImportStore::LEGACY );
		}

		wp_cache_flush();
	}

	private function remembered(): mixed {
		wp_cache_flush();

		return get_option( OwnerConflicts::OPTION );
	}

	/** @return list<string> */
	private function logged(): array {
		$lines = array();

		foreach ( (array) glob( WP_CONTENT_DIR . '/uploads/wc-logs/casoware-custom-choices-*.log' ) as $file ) {
			array_push( $lines, ...(array) file( (string) $file, FILE_IGNORE_NEW_LINES ) );
		}

		return array_values( preg_grep( '/Nobody can buy/', $lines ) );
	}
}
