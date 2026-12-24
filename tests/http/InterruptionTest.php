<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Http;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Tests\Doubles\Log;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Form;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use WC_Product_Simple;

/**
 * Gate Q04: a request is cut off, repeated or overtaken, and the shopper ends with the purchase that they asked for,
 * once and complete, or with the cart as it was. Every request is one of the browser to the web server.
 *
 * Whenever an order of events matters, one request waits at a point that the test names, and the test waits until it
 * is there; see Flight.
 */
#[Group( 'Q04' )]
final class InterruptionTest extends HttpTestCase {
	/** What the cart holds of C01 and of the lamp: units of each product. */
	private const CABLE = array( 101, 601, 300 );

	private const ADAPTERS = array(
		'id'       => 300,
		'quantity' => 2,
	);

	private const DOUBLES = array( 'fail_add', 'kill_on', 'kill_before', 'drop_before', 'pause_on', 'pause_before', 'gateway', 'clock' );

	public static function setUpBeforeClass(): void {
		parent::setUpBeforeClass();
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'lamp@1' );

		// The orders of these tests must not empty the shelves of the later ones.
		foreach ( array( 100, 101, 300, 601, 810 ) as $id ) {
			$product = wc_get_product( $id );
			$product->set_stock_quantity( 1000 );
			$product->save();
		}
	}

	protected function tearDown(): void {
		$this->calm();
		parent::tearDown();
	}

	/** One of the parts cannot be added: the cart is as before in every row, and the same request works later. */
	public function test_a_part_that_fails_leaves_the_cart_as_it_was(): void {
		$shopper = $this->shopper();
		$shopper->store(
			'POST',
			'cart/add-item',
			array(
				'id'       => 300,
				'quantity' => 2,
			)
		);
		$lamp   = $this->add( $shopper, Selections::lamp() );
		$before = $this->cart( $shopper );
		$add    = $this->request( 'add' ) + $shopper->offer( Selections::cable() );
		$edit   = $this->request( 'quantity', $lamp ) + array( 'quantity' => 2 );

		$this->use_double( 'fail_add', '601' );
		$this->assert_refused( 'commit_failed', $shopper->operate( $add ), 500 );
		$this->assertSame( $before, $this->cart( $shopper ) );

		$this->use_double( 'fail_add', '810' );
		$this->assert_refused( 'commit_failed', $shopper->operate( $edit ), 500 );
		$this->assertSame( $before, $this->cart( $shopper ) );

		$this->calm();
		$this->assertSame( array( 200, 200 ), array( $shopper->operate( $add )->status, $shopper->operate( $edit )->status ) );
		$this->assertSame( array( 'items' => count( $before['items'] ) + 5 ), array( 'items' => count( $this->cart( $shopper )['items'] ) ) );
		$this->assertCount( 2, $this->groups_of( $shopper ) );
	}

	/** Two tabs change the same group. The second one asks while the first one is in the middle of its change. */
	public function test_of_two_edits_of_one_version_the_second_is_a_conflict(): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$first   = $this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 2, array( 'label' => 'FIRST' ) ), $group['id'] );
		$second  = $this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 2, array( 'label' => 'SECOND' ) ), $group['id'] );

		list( $one, $two ) = $this->overlap( $shopper, $first, $second );
		$this->assertSame( 200, $one->status, $one->body );
		$this->assert_refused( 'cart_conflict', $two, 409 );

		// The refusal shows the cart as it is now, and names the version that the next attempt needs.
		$now = $two->json()['data']['cart']['extensions']['casoware-custom-choices']['groups'];
		$this->assertSame( array( array( $group['id'], 2 ) ), array_map( static fn( array $entry ): array => array( $entry['id'], $entry['version'] ), $now ) );
		$this->assert_one_cable( $shopper, 'FIRST', 2 );

		$again = array(
			'requestId'    => wp_generate_uuid4(),
			'groupVersion' => $now[0]['version'],
		) + $second;
		$this->assertSame( 200, $shopper->operate( $again )->status );
		$this->assert_one_cable( $shopper, 'SECOND', 3 );
	}

	/** The connection of the browser breaks while the server is working, and the browser asks again at once. */
	public function test_a_retry_while_the_first_attempt_still_runs_gives_one_group(): void {
		$shopper = $this->shopper();
		$this->add( $shopper, Selections::lamp() );
		$add = $this->request( 'add' ) + $shopper->offer( Selections::cable() );

		$this->use_double( 'pause_on', 'woocommerce_add_to_cart' );
		$lost  = new Flight( $shopper->operation( $add ), Flight::is_paused( ... ) );
		$retry = new Flight( $shopper->operation( $add ), $this->is_waiting_for_the_lease( ... ) );
		$lost->break_off();
		Flight::release();

		$answer = $retry->answer();
		$this->assertSame( 200, $answer->status, $answer->body );
		$this->assertTrue( Flight::was_released() );
		$this->assertCount( 2, $this->groups_of( $shopper ) );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );
	}

	/**
	 * Where the process dies during an `add`, whether the group is in the cart then, and the status that arrives.
	 *
	 * @return array<string, array{0: string, 1: string, 2: bool, 3?: int}>
	 */
	public static function deaths(): array {
		return array(
			'before it has the cart alone'        => array( 'kill_before', 'cwchoice_locks', false ),
			'before the request is noted'         => array( 'kill_before', 'INSERT IGNORE INTO `wp_cwchoice_requests`', false ),
			'with half of the rows in memory'     => array( 'kill_on', 'woocommerce_add_to_cart', false ),
			'before the session is stored'        => array( 'kill_before', 'FOR UPDATE', false ),
			'after the session, before the note'  => array( 'kill_before', 'UPDATE `wp_cwchoice_requests`', false ),
			'before the transaction is committed' => array( 'kill_before', 'COMMIT', false ),
			'after it, before the cart is free'   => array( 'kill_before', 'DELETE FROM `wp_cwchoice_locks`', true ),
			'at the end, with the answer written' => array( 'kill_on', 'shutdown', true, 200 ),
		);
	}

	#[DataProvider( 'deaths' )]
	public function test_a_process_that_dies_leaves_the_old_cart_or_the_whole_group( string $double, string $point, bool $is_stored, int $status = 0 ): void {
		$shopper = $this->shopper();
		$lamp    = $this->add( $shopper, Selections::lamp() );
		$before  = $this->cart( $shopper );
		$add     = $this->request( 'add' ) + $shopper->offer( Selections::cable() );

		$this->use_double( $double, $point );
		$this->assertSame( $status, $shopper->operate( $add )->status );
		$this->calm();
		$this->assertCount( 1, Log::read( 'killed' ), 'The process died' );

		if ( $is_stored ) {
			$this->assert_one_cable( $shopper, 'BENCH', 1 );
		} else {
			$this->assertSame( $before, $this->cart( $shopper ) );
		}

		$this->end_leases();
		$retry = $shopper->operate( $add );
		$this->assertSame( 200, $retry->status, $retry->body );
		$this->assertSame( $lamp['id'], $this->groups_of( $shopper )[0]['id'] );
		$this->assertCount( 2, $this->groups_of( $shopper ) );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );
	}

	/** The cart of a process that died is busy for a few seconds. Then the same request goes through. */
	public function test_the_cart_of_a_dead_process_is_busy_until_its_lease_ends(): void {
		$now     = 1_800_000_000;
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$edit    = $this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 1, array( 'label' => 'SHORT' ) ), $group['id'] );

		$this->use_double( 'clock', (string) $now );
		$this->use_double( 'kill_before', 'COMMIT' );
		$this->assertSame( 0, $shopper->operate( $edit )->status );
		$this->use_double( 'kill_before', null );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );
		$this->assert_refused( 'lease_busy', $shopper->operate( $edit ), 409 );

		$this->use_double( 'clock', (string) ( $now + 11 ) );
		$this->assertSame( 200, $shopper->operate( $edit )->status );
		$this->assert_one_cable( $shopper, 'SHORT', 2 );
	}

	/**
	 * Before which statement the database ends the connection.
	 *
	 * @return array<string, array{string}>
	 */
	public static function losses(): array {
		return array(
			'before the request is noted'        => array( 'INSERT IGNORE INTO `wp_cwchoice_requests`' ),
			'before the session is locked'       => array( 'FOR UPDATE' ),
			'after the session, before the note' => array( 'UPDATE `wp_cwchoice_requests`' ),
			'before the end of the transaction'  => array( 'COMMIT' ),
		);
	}

	#[DataProvider( 'losses' )]
	public function test_a_lost_database_connection_leaves_the_old_cart_or_the_whole_group( string $statement ): void {
		$shopper = $this->shopper();
		$this->add( $shopper, Selections::lamp() );
		$before = $this->cart( $shopper );
		$add    = $this->request( 'add' ) + $shopper->offer( Selections::cable() );

		$this->use_double( 'drop_before', $statement );
		$answer = $shopper->operate( $add );
		$this->calm();
		$this->assertCount( 1, Log::read( 'dropped' ), 'The connection was ended' );

		// WordPress repeats the statement on a new connection, where the database refuses it and says so in the log.
		foreach ( Log::violations() as $line ) {
			$this->assertStringContainsString( 'Cannot execute statement in a READ ONLY transaction', $line );
		}

		Log::clear();

		if ( 200 === $answer->status ) {
			$this->assert_one_cable( $shopper, 'BENCH', 1 );
		} else {
			$this->assert_refused( 'commit_failed', $answer, 500 );
			$this->assertSame( $before, $this->cart( $shopper ) );
		}

		$retry = $shopper->operate( $add );
		$this->assertSame( 200, $retry->status, $retry->body );
		$this->assertCount( 2, $this->groups_of( $shopper ) );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );
	}

	/** The session of the shop is over. Every way to go on says what has happened, and nothing comes back by itself. */
	public function test_an_expired_session_is_explained(): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$offer   = $shopper->offer( Selections::lamp() );
		$review  = $this->review( $shopper );
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->prefix}woocommerce_sessions" );
		wp_cache_flush();

		foreach ( array(
			$this->request( 'quantity', $group ) + array( 'quantity' => 1 ),
			$this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 1 ), $group['id'] ),
			$this->request( 'remove', $group ),
			array_diff_key( $this->request( 'undo', $group ), array( 'groupVersion' => 0 ) ),
		) as $operation ) {
			$answer = $shopper->operate( $operation );
			$this->assert_refused( 'group_gone', $answer, 409 );
			$this->assertSame( 'This product is no longer in your cart.', $answer->json()['message'] );
		}

		// The page of the edit, and the form without a script.
		$page = $shopper->get( "/product/cab/?cwchoice_edit={$group['id']}" );
		$this->assertSame( array( 200, array( 'This product is no longer in your cart.' ) ), array( $page->status, Form::read( $page->body )->errors() ) );
		$again = $this->submit( $shopper, $review );
		$this->assertSame( array( 'This page was open for too long. Please check the price and confirm it again.' ), $again->errors() );
		$this->assertSame( array(), $this->groups_of( $shopper ) );

		$this->submit( $shopper, $again->fields(), false );
		$this->assertSame( 200, $shopper->operate( $this->request( 'add' ) + $offer )->status );
		$this->assertCount( 2, $this->groups_of( $shopper ) );
	}

	/** Nobody got the answer, the shopper logs in, and the page asks again: the cart came along, and so did the request. */
	public function test_a_retry_after_a_login_is_the_same_request(): void {
		$shopper = $this->shopper();
		$add     = $this->request( 'add' ) + $shopper->offer( Selections::cable() );
		$this->assertSame( 200, $shopper->operate( $add )->status );
		$group  = $this->groups_of( $shopper )[0];
		$remove = $this->request( 'remove', $group );

		$shopper->log_in( 'customer' );
		$retry = $shopper->operate( $add );
		$this->assertSame( 200, $retry->status, $retry->body );
		$this->assertSame( array( $group['id'] ), array_column( $this->groups_of( $shopper ), 'id' ) );

		// And after a removal it does not bring the group back.
		$this->assertSame( array( 200, 200 ), array( $shopper->operate( $remove )->status, $shopper->operate( $remove )->status ) );
		$this->assert_refused( 'group_gone', $shopper->operate( $add ), 409 );
		$this->assertSame( array(), $this->groups_of( $shopper ) );
	}

	/** A guest logs in while the first product is on its way into the cart, which then belongs to nobody. */
	public function test_a_login_during_an_add_does_not_lose_the_product(): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::lamp() );
		$this->assertSame( 200, $shopper->operate( $this->request( 'remove', $group ) )->status );
		$add = $this->request( 'add' ) + $shopper->offer( Selections::cable() );

		$this->use_double( 'pause_on', 'woocommerce_add_to_cart' );
		$guest = new Flight( $shopper->operation( $add ), Flight::is_paused( ... ) );
		$other = clone $shopper;
		$other->log_in( 'manager' );
		$this->assertSame( array(), $this->groups_of( $other ) );
		Flight::release();

		$this->assert_refused( 'cart_conflict', $guest->answer(), 409 );
		$this->assertSame( 200, $other->operate( $add )->status );
		$this->assert_one_cable( $other, 'BENCH', 1 );
	}

	/** Without a login there is another, empty cart, so the request counts again. Both carts meet at the next login. */
	public function test_a_retry_after_a_logout_ends_as_one_group(): void {
		$shopper = $this->shopper();
		$shopper->log_in( 'admin' );
		$add = $this->request( 'add' ) + $shopper->offer( Selections::cable() );
		$this->assertSame( 200, $shopper->operate( $add )->status );

		$guest = $this->shopper();
		$this->assertSame( 200, $guest->operate( $add )->status );
		$this->assert_one_cable( $guest, 'BENCH', 1 );
		$guest->log_in( 'admin' );
		$this->assert_one_cable( $guest, 'BENCH', 1 );
	}

	/** The form without JavaScript: a page that is older than the cart, a double click and the back button. */
	public function test_the_form_without_a_script_is_carried_out_once(): void {
		$shopper = $this->shopper();
		$confirm = $this->review( $shopper );
		$request = static fn(): array => $shopper->request( 'POST', '/product/cab/', http_build_query( $confirm ) );
		$this->assertSame( array( 302, 302 ), array_map( static fn( Response $answer ): int => $answer->status, Shopper::parallel( array( $request(), $request() ) ) ) );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );

		// Back to the page with the price, and the same button again.
		$this->submit( $shopper, $confirm, false );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );

		// Two tabs with the same group. The second one is told, and its next press is about the cart as it is now.
		$group = $this->groups_of( $shopper )[0];
		$tabs  = array();

		foreach ( array( 'FIRST', 'SECOND' ) as $label ) {
			$fields                                 = Form::read( $shopper->get( "/product/cab/?cwchoice_edit={$group['id']}" )->body )->fields();
			$fields['cwchoice']['answers']['label'] = $label;
			$tabs[]                                 = $this->submit( $shopper, $fields )->fields();
		}

		$this->submit( $shopper, $tabs[0], false );
		$told = $this->submit( $shopper, $tabs[1] );
		$this->assertSame( array( 'Your cart was changed in the meantime. Please check it and try again.' ), $told->errors() );
		$this->assert_one_cable( $shopper, 'FIRST', 2 );
		$this->submit( $shopper, $told->fields(), false );
		$this->assert_one_cable( $shopper, 'SECOND', 3 );
	}

	/** While the cart is busy, a second confirmation of the form is still the same request. */
	public function test_the_form_without_a_script_keeps_its_request_while_the_cart_is_busy(): void {
		$shopper = $this->shopper();
		$confirm = $this->review( $shopper );

		// It dies when the cart is stored, but the cart stays busy.
		$this->use_double( 'kill_before', 'DELETE FROM `wp_cwchoice_locks`' );
		$shopper->post( '/product/cab/', $confirm );
		$this->calm();
		$busy = $this->submit( $shopper, $confirm );
		$this->assertSame( array( 'Your cart is busy with another change. Please try again.' ), $busy->errors() );

		$this->end_leases();
		$this->submit( $shopper, $busy->fields(), false );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function checkouts(): array {
		return array(
			'classic'   => array( 'classic' ),
			'Store API' => array( 'Store API' ),
		);
	}

	/** An edit has checked everything and is about to store the cart. Meanwhile the other tab pays for the same cart. */
	#[DataProvider( 'checkouts' )]
	public function test_an_edit_does_not_bring_back_what_was_just_bought( string $channel ): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$pay     = $shopper->checkout_request( $channel );
		$edit    = $this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 2, array( 'label' => 'LATE' ) ), $group['id'] );
		$before  = count( $this->placed_orders() );

		$this->use_double( 'pause_on', 'woocommerce_add_to_cart' );
		$late = new Flight( $shopper->operation( $edit ), Flight::is_paused( ... ) );
		$paid = Shopper::parallel( array( $pay ) )[0];
		$this->assertTrue( self::is_paid( $paid ), $paid->body );
		Flight::release();

		$this->assert_refused( 'cart_conflict', $late->answer(), 409 );
		$this->assertTrue( Flight::was_released() );
		$this->assertSame( array(), $this->cart( $shopper )['items'] );
		$this->assert_one_order( $before, 'BENCH' );
		$this->assert_refused( 'group_gone', $shopper->operate( $edit ), 409 );
	}

	/** The checkout is about to make the order when the other tab changes the cart. */
	#[DataProvider( 'checkouts' )]
	public function test_a_checkout_of_a_cart_that_was_just_changed_sells_nothing( string $channel ): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$pay     = $shopper->checkout_request( $channel );
		$edit    = $this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 1, array( 'label' => 'LATE' ) ), $group['id'] );
		$before  = count( $this->placed_orders() );

		$this->use_double( 'pause_on', 'classic' === $channel ? 'woocommerce_after_checkout_validation' : 'woocommerce_store_api_cart_errors' );
		$checkout = new Flight( $pay, Flight::is_paused( ... ) );
		$this->assertSame( 200, $shopper->operate( $edit )->status );
		Flight::release();

		$answer = $checkout->answer();
		$this->assertFalse( self::is_paid( $answer ), $answer->body );
		$this->assertStringContainsString( 'Your cart', $answer->body );
		$this->assertTrue( Flight::was_released() );
		$this->assertCount( $before, $this->placed_orders() );
		$this->assert_one_cable( $shopper, 'LATE', 2 );
	}

	/** The order is made and waits for the payment when the other tab changes the cart: the order wins, once. */
	#[DataProvider( 'checkouts' )]
	public function test_an_edit_during_the_payment_does_not_sell_twice( string $channel ): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$this->use_double( 'gateway', 'paid' );
		$pay    = $shopper->checkout_request( $channel, 'cwchoice_test' );
		$edit   = $this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 2, array( 'label' => 'LATE' ) ), $group['id'] );
		$before = count( $this->placed_orders() );

		$this->use_double( 'pause_on', 'woocommerce_pre_payment_complete' );
		$checkout = new Flight( $pay, Flight::is_paused( ... ) );
		$this->assertContains( $shopper->operate( $edit )->status, array( 200, 409 ) );
		Flight::release();

		$answer = $checkout->answer();
		$this->assertTrue( self::is_paid( $answer ), $answer->body );
		$this->assertTrue( Flight::was_released() );
		$this->assertCount( 1, array_filter( Log::read( 'gateway' ), static fn( array $entry ): bool => 'charge' === $entry['event'] ) );
		$this->assert_one_order( $before, 'BENCH' );

		// The page after the payment empties the cart. WooCommerce 11.4 leaves one that is not what was paid for.
		$this->finish( $shopper, $answer );

		if ( array() !== $this->cart( $shopper )['items'] ) {
			$this->assert_one_cable( $shopper, 'LATE', 2 );
		}

		$this->assertCount( $before + 1, $this->placed_orders() );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function payments(): array {
		return array(
			'classic, declined'             => array( 'classic', 'declined_once' ),
			'classic, the answer is lost'   => array( 'classic', 'lost_response' ),
			'Store API, declined'           => array( 'Store API', 'declined_once' ),
			'Store API, the answer is lost' => array( 'Store API', 'lost_response' ),
		);
	}

	/** The first payment does not go through, or nobody hears that it did. The second attempt pays the same order once. */
	#[DataProvider( 'payments' )]
	public function test_a_second_payment_pays_one_order_once( string $channel, string $gateway ): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$this->use_double( 'gateway', $gateway );
		$before = count( $this->placed_orders() );

		$first = Shopper::parallel( array( $shopper->checkout_request( $channel, 'cwchoice_test' ) ) )[0];
		$this->assertFalse( self::is_paid( $first ), $first->body );
		$this->assertSame( array( $group['id'] ), array_column( $this->groups_of( $shopper ), 'id' ) );

		// As if the shopper took a moment: WooCommerce reports a stock that it reserves twice in one second as sold out.
		$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->prefix}wc_reserved_stock SET expires = expires - INTERVAL 5 SECOND" );
		$second = Shopper::parallel( array( $shopper->checkout_request( $channel, 'cwchoice_test' ) ) )[0];
		$this->assertTrue( self::is_paid( $second ), $second->body );

		$this->assertCount( 1, array_filter( Log::read( 'gateway' ), static fn( array $entry ): bool => 'charge' === $entry['event'] ) );
		$this->assert_one_order( $before, 'BENCH' );
		$this->finish( $shopper, $second );
		$this->assertSame( array(), $this->cart( $shopper )['items'] );
	}

	/** A cart without groups never waits: neither for the cart that an edit holds, nor for anything of the plugin. */
	public function test_an_ordinary_product_does_not_wait_for_an_edit(): void {
		$shopper = $this->shopper();
		$group   = $this->add( $shopper, Selections::cable() );
		$edit    = $this->request( 'replace', $group ) + $shopper->offer( Selections::cable( 1 ), $group['id'] );

		$this->use_double( 'pause_on', 'woocommerce_add_to_cart' );
		$late     = new Flight( $shopper->operation( $edit ), Flight::is_paused( ... ) );
		$attempts = Flight::lease_attempts();
		$this->assertSame( 201, $shopper->store( 'POST', 'cart/add-item', self::ADAPTERS )->status );
		$this->assertSame( $attempts, Flight::lease_attempts() );
		Flight::release();

		// The edit started from a cart without the adapters. It must not take them away.
		$this->assert_refused( 'cart_conflict', $late->answer(), 409 );
		$this->assertCount( 6, $this->cart( $shopper )['items'] );
		$this->assert_one_cable( $shopper, 'BENCH', 1 );
	}

	/** What the plugin does to a purchase without configured products: it reads, and changes nothing. */
	public function test_an_ordinary_cart_is_as_it_is_without_the_plugin(): void {
		$plugins = get_option( 'active_plugins' );
		$own     = 'casoware-custom-choices/casoware-custom-choices.php';
		$this->assertContains( $own, $plugins );
		$plain = new WC_Product_Simple();
		$plain->set_name( 'Plain' );
		$plain->set_regular_price( '5' );
		$plain->save();
		$this->use_double( 'statements' );
		$with       = $this->buy_adapters( $plain->get_id() );
		$statements = Log::read( 'statements' );
		Log::clear();

		try {
			update_option( 'active_plugins', array_values( array_diff( $plugins, array( $own ) ) ) );
			$without = $this->buy_adapters( $plain->get_id() );
		} finally {
			update_option( 'active_plugins', $plugins );
			$this->use_double( 'statements', null );
		}

		$this->assertSame( $without, $with );
		$this->assertSame( array(), Flight::lease_attempts() );
		$this->assertLessThanOrEqual( 5, max( array_map( count( ... ), array_column( $statements, 'own' ) ) ), 'Statements of one request' );
		$own = array_merge( ...array_column( $statements, 'own' ) );
		$this->assertSame( array(), preg_grep( '/^\s*SELECT\b/i', $own, PREG_GREP_INVERT ) );
		$this->assertSame( array(), preg_grep( '/cwchoice_(?:locks|requests)/', $own ) );
	}

	/**
	 * An ordinary purchase up to the order.
	 *
	 * @return list<mixed> Everything that is answered and stored on the way.
	 */
	private function buy_adapters( int $plain ): array {
		$shopper = $this->shopper();
		$seen    = array();

		foreach ( array( self::ADAPTERS, self::ADAPTERS, array( 'id' => $plain ) + self::ADAPTERS ) as $product ) {
			$seen[] = $shopper->store( 'POST', 'cart/add-item', $product )->status;
		}

		$cart   = $shopper->store( 'GET', 'cart' )->json();
		$seen[] = $shopper->store( 'POST', 'cart/remove-item', array( 'key' => $cart['items'][1]['key'] ) )->status;
		$seen[] = $shopper->get( '/cart/' )->status;
		$row    = $GLOBALS['wpdb']->get_var( "SELECT session_value FROM {$GLOBALS['wpdb']->prefix}woocommerce_sessions ORDER BY session_id DESC LIMIT 1" );
		$seen[] = unserialize( $row ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As WooCommerce wrote it.
		$paid   = Shopper::parallel( array( $shopper->checkout_request( 'classic' ) ) )[0];
		$seen[] = self::is_paid( $paid );
		$seen[] = $this->cart( $shopper )['items'];

		return $seen;
	}

	/** Go to the page that thanks for the order. */
	private function finish( Shopper $shopper, Response $paid ): void {
		$target = $paid->json()['redirect'] ?? $paid->json()['payment_result']['redirect_url'];
		$this->assertSame( 200, $shopper->get( (string) preg_replace( '~^https?://[^/]+~', '', $target ) )->status );
	}

	/** Switch every double of these tests off. */
	private function calm(): void {
		foreach ( self::DOUBLES as $name ) {
			$this->use_double( $name, null );
		}
	}

	/** As if the time of the leases of dead processes was over. */
	private function end_leases(): void {
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET expires_at = '2020-01-01'", Database::table( 'locks' ) ) );
	}

	/** Some request has already tried more than once to get the cart, so another one has it. */
	private function is_waiting_for_the_lease(): bool {
		return max( array( 0, ...Flight::lease_attempts() ) ) > 1;
	}

	/**
	 * Send the second operation while the first one has the cart, and see it wait.
	 *
	 * @param array<string, mixed> $first
	 * @param array<string, mixed> $second
	 * @return array{Response, Response}
	 */
	private function overlap( Shopper $shopper, array $first, array $second ): array {
		$this->use_double( 'pause_on', 'woocommerce_add_to_cart' );
		$one = new Flight( $shopper->operation( $first ), Flight::is_paused( ... ) );
		$two = new Flight( $shopper->operation( $second ), $this->is_waiting_for_the_lease( ... ) );
		Flight::release();
		$answers = array( $one->answer(), $two->answer() );
		$this->assertTrue( Flight::was_released() );

		return $answers;
	}

	/**
	 * @param array<string, mixed>|null $group Of the cart, for an operation on a group.
	 * @return array<string, mixed>
	 */
	private function request( string $operation, ?array $group = null ): array {
		return array(
			'op'        => $operation,
			'requestId' => wp_generate_uuid4(),
		) + ( null === $group ? array() : array(
			'groupId'      => $group['id'],
			'groupVersion' => $group['version'],
		) );
	}

	/**
	 * @return array<string, mixed> The group.
	 */
	private function add( Shopper $shopper, string $selection ): array {
		$added = $shopper->operate( $this->request( 'add' ) + $shopper->offer( $selection ) );
		$this->assertSame( 200, $added->status, $added->body );
		$groups = $added->json()['extensions']['casoware-custom-choices']['groups'];

		return end( $groups );
	}

	/**
	 * The page with the price of C01, as a browser without JavaScript sends it to confirm that price.
	 *
	 * @return array<string, mixed>
	 */
	private function review( Shopper $shopper ): array {
		$fields = Form::fields_of( json_decode( Selections::cable() ) );
		$review = $this->submit( $shopper, $fields )->fields();
		$this->assertArrayHasKey( 'cwchoice_quote', $review );

		return $review;
	}

	/**
	 * Send the form of the cable and follow the redirect.
	 *
	 * @param array<string, mixed> $fields
	 * @param bool                 $is_kept Whether nothing is bought yet and the form comes back.
	 */
	private function submit( Shopper $shopper, array $fields, bool $is_kept = true ): Form {
		$answer = $shopper->post( '/product/cab/', $fields );
		$this->assertSame( 302, $answer->status, $answer->body );
		$target = (string) preg_replace( '~^https?://[^/]+|#.*$~', '', $answer->headers['location'] );
		$this->assertSame( $is_kept, str_contains( $target, 'cwchoice_review=' ), $target );

		return Form::read( $shopper->get( $is_kept ? $target : '/product/cab/' )->body );
	}

	/**
	 * Everything that a shopper sees of the cart.
	 *
	 * @return array<string, mixed>
	 */
	private function cart( Shopper $shopper ): array {
		return array_intersect_key( $shopper->store( 'GET', 'cart' )->json(), array_flip( array( 'items', 'coupons', 'totals', 'extensions', 'errors' ) ) );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function groups_of( Shopper $shopper ): array {
		return $this->cart( $shopper )['extensions']['casoware-custom-choices']['groups'];
	}

	/** The cart has one cable with all its parts and with this label. */
	private function assert_one_cable( Shopper $shopper, string $label, int $version ): void {
		$cart   = $this->cart( $shopper );
		$cables = array_values( array_filter( $cart['extensions']['casoware-custom-choices']['groups'], static fn( array $group ): bool => str_starts_with( $group['title'], 'Cab' ) ) );
		$this->assertCount( 1, $cables, (string) wp_json_encode( $cart['extensions'] ) );
		$this->assertSame( array( $version, 'ok' ), array( $cables[0]['version'], $cables[0]['state'] ) );

		$rows = array_values( array_filter( $cart['items'], static fn( array $item ): bool => in_array( $item['key'], $cables[0]['keys'], true ) ) );
		$this->assertSame( self::CABLE, array_values( array_intersect( array_column( $rows, 'id' ), self::CABLE ) ) );
		$this->assertCount( 5, $rows );
		$this->assertStringContainsString( $label, (string) wp_json_encode( $rows ) );
	}

	/** One more order that is paid, with one complete cable of this label. */
	private function assert_one_order( int $before, string $label ): void {
		$orders = $this->placed_orders();
		$this->assertCount( $before + 1, $orders );
		$order = end( $orders );
		$this->assertContains( $order->get_status(), array( 'processing', 'completed' ) );
		$this->assertCount( 5, $order->get_items() );
		$this->assertStringContainsString( $label, (string) wp_json_encode( $order->get_meta_data() ) );
	}

	private function assert_refused( string $code, Response $answer, int $status ): void {
		$this->assertSame( array( $status, "cwchoice_$code" ), array( $answer->status, $answer->json()['code'] ?? '' ), $answer->body );
	}

	private static function is_paid( Response $answer ): bool {
		return 200 === $answer->status && 'success' === ( $answer->json()['result'] ?? $answer->json()['payment_result']['payment_status'] ?? '' );
	}
}
