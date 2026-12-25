<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Automattic\WooCommerce\StoreApi\SessionHandler;
use Automattic\WooCommerce\StoreApi\Utilities\CartTokenUtils;
use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Cart\GroupState;
use Casoware\CustomChoices\Cart\Outcome;
use Casoware\CustomChoices\Cart\StoredCart;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Requests;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Coupon;
use WC_Session_Handler;

/** The commit protocol: a group changes as a unit, or the cart is as it was. */
final class GroupCartTest extends StoreTestCase {
	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'lamp@1' );
	}

	/**
	 * @return array<string, array{Closure(Group): Outcome}>
	 */
	public static function failing_operations(): array {
		return array(
			'add'     => array( static fn(): Outcome => LiveCart::groups()->add( 'request-fails', Selections::cable(), LiveCart::fingerprint( Selections::cable() ) ) ),
			'replace' => array( static fn( Group $group ): Outcome => LiveCart::groups()->replace( 'request-fails', $group->id, 1, Selections::cable( 1, array( 'label' => 'NEW' ) ), LiveCart::fingerprint( Selections::cable( 1, array( 'label' => 'NEW' ) ), $group->id ) ) ),
		);
	}

	/**
	 * @param Closure(Group): Outcome $operation
	 */
	#[DataProvider( 'failing_operations' )]
	public function test_a_failing_child_changes_nothing( Closure $operation ): void {
		$coupon = new WC_Coupon();
		$coupon->set_code( 'ten' );
		$coupon->set_discount_type( 'percent' );
		$coupon->set_amount( 10 );
		$coupon->save();

		WC()->cart->add_to_cart( 300, 2 );
		WC()->cart->add_to_cart( 810, 1 );
		$group = LiveCart::add( Selections::cable( 1 ) );
		WC()->cart->apply_coupon( 'ten' );
		WC()->cart->remove_cart_item( WC()->cart->generate_cart_id( 810 ) );
		WC()->session->set( 'chosen_shipping_methods', array( 'flat_rate:1' ) );
		$this->session()->save_data();
		$before = $this->everything();

		$this->use_double( 'fail_add', '300' );
		$outcome = $operation( $group );
		$this->assertSame( array( 'commit_failed', 500, false ), array( $outcome->rejection?->code(), $outcome->rejection?->http_status(), $outcome->is_done() ) );
		$this->assertSame( $before, $this->everything() );
		$this->next_request();
		$this->assertSame( $before['rows'], $this->everything()['rows'] );
		$this->assertSame( $before['totals'], $this->everything()['totals'] );

		// The same request again, when the product can be added.
		delete_option( 'cwchoice_test_fail_add' );
		$this->assertTrue( $operation( $group )->is_done() );
		$this->assertSame( 2, LiveCart::retail()[300] );
	}

	public function test_a_session_that_is_not_stored_fails_the_commit(): void {
		$group = LiveCart::add( Selections::lamp() );
		LiveCart::groups()->remove( 'request-remove', $group->id, 1 );
		$group = LiveCart::add( Selections::cable() );
		WC()->cart->add_to_cart( 300, 1 );
		$before = $this->everything();

		$table    = $GLOBALS['wpdb']->prefix . 'woocommerce_sessions';
		$break    = static fn( string $query ): string => ! str_starts_with( ltrim( $query ), 'SELECT' ) && str_contains( $query, $table ) ? 'DO 0' : $query;
		add_filter( 'query', $break );
		$outcomes = array(
			LiveCart::groups()->add( 'request-add', Selections::lamp(), LiveCart::fingerprint( Selections::lamp() ) ),
			LiveCart::groups()->drop( 'request-drop', $group->id, 1, 'offer' ),
			LiveCart::groups()->remove( 'request-gone', $group->id, 1 ),
		);
		remove_filter( 'query', $break );

		foreach ( $outcomes as $outcome ) {
			$this->assertSame( 'commit_failed', $outcome->rejection?->code() );
		}

		$this->assertSame( $before, $this->everything() );
		$this->assertTrue( LiveCart::groups()->drop( 'request-drop', $group->id, 1, 'offer' )->is_done() );
	}

	/** 3 units of 43.33 with 5% off are 123.49, which three equal unit prices in cents cannot give. */
	public function test_an_amount_that_does_not_divide_is_charged_exactly(): void {
		$this->patch_catalog( array( 101 => array( 'active' => 4333 ) ) );
		$group = LiveCart::add( Selections::cable( 3 ) );
		$this->assertSame( 12349, $group->amounts['host'] );

		for ( $pass = 0; $pass < 3; $pass++ ) {
			WC()->cart->calculate_totals();
			$this->assertSame( array( 'host', 101, 3, 12349 ), LiveCart::rows()[ $group->id ][0] );
			$this->next_request();
		}

		$this->assertSame( 12349 + 2700 + 900 + 500 + 1620, LiveCart::minor( WC()->cart->get_subtotal() ) );
		$this->assertSame( 43.33, (float) wc_get_product( 101 )->get_price(), 'The shared product keeps its price' );
	}

	/** An extension that changes the price of every product has done so before the plan was made. */
	public function test_a_price_filter_of_another_extension_counts_once(): void {
		add_filter( 'woocommerce_product_variation_get_price', static fn( mixed $price ): float => (float) $price + 5 );
		$quoted = LiveCart::quotes()->quote( Selections::lamp() )->plan?->subtotal;
		$group  = LiveCart::add( Selections::lamp() );
		$this->next_request();
		WC()->cart->calculate_totals();

		$this->assertSame( array( $quoted, $quoted ), array( $group->subtotal(), LiveCart::minor( WC()->cart->get_subtotal() ) ) );
		$this->assertSame( array(), $this->checkout_errors() );
	}

	public function test_prices_that_contain_tax_are_charged_as_shown(): void {
		update_option( 'woocommerce_prices_include_tax', 'yes' );
		update_option( 'woocommerce_tax_display_cart', 'incl' );
		$group = LiveCart::add( Selections::lamp( 3 ) );
		$this->next_request();

		$this->assertSame( array(), $this->checkout_errors() );
		$this->assertSame( GroupState::Ok, LiveCart::groups()->groups()[ $group->id ]->state() );
		$this->assertSame( 12000, LiveCart::minor( WC()->cart->get_subtotal() + WC()->cart->get_subtotal_tax() ) );
		$this->assertGreaterThan( 0, WC()->cart->get_subtotal_tax() );
	}

	public function test_a_replay_returns_the_first_result(): void {
		$first  = LiveCart::add( Selections::lamp(), 'request-one' );
		$replay = LiveCart::groups()->add( 'request-one', Selections::lamp(), LiveCart::fingerprint( Selections::lamp() ) );
		$this->assertSame( array( $first->id, 1, true ), array( $replay->group?->id, $replay->group?->version, $replay->is_replay ) );

		// Also when the same input would be refused by now.
		$quote = LiveCart::fingerprint( Selections::lamp() );
		$this->patch_catalog( array( 801 => array( 'active' => 3500 ) ) );
		$this->next_request();
		$this->assertTrue( LiveCart::groups()->add( 'request-one', Selections::lamp(), $quote )->is_replay );

		$other = LiveCart::groups()->add( 'request-one', Selections::lamp( 2 ), 'x' );
		$this->assertSame( array( 'request_conflict', 409 ), array( $other->rejection?->code(), $other->rejection?->http_status() ) );
		$this->assertCount( 1, LiveCart::rows() );
	}

	public function test_a_replay_of_a_removed_group_does_not_add_it_again(): void {
		$quote = LiveCart::fingerprint( Selections::lamp() );
		$group = LiveCart::add( Selections::lamp(), 'request-one' );

		$removed = LiveCart::groups()->remove( 'request-gone', $group->id, 1 );
		$this->assertTrue( $removed->is_done() );
		$this->assertTrue( LiveCart::groups()->remove( 'request-gone', $group->id, 1 )->is_replay );
		$this->assertSame( 'group_gone', LiveCart::groups()->add( 'request-one', Selections::lamp(), $quote )->rejection?->code() );
		$this->assertSame( 'group_gone', LiveCart::groups()->remove( 'request-more', $group->id, 1 )->rejection?->code() );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	public function test_a_replay_after_a_native_removal_does_not_add_the_group_again(): void {
		$quote = LiveCart::fingerprint( Selections::lamp() );
		$group = LiveCart::add( Selections::lamp(), 'request-one' );
		WC()->cart->remove_cart_item( LiveCart::key( $group->id, 'host' ) );
		$this->next_request();

		$this->assertSame( 'group_gone', LiveCart::groups()->add( 'request-one', Selections::lamp(), $quote )->rejection?->code() );
		$this->assertSame( array(), WC()->cart->get_cart() );
	}

	/** The process died after it stored the cart and before it noted that. */
	public function test_an_attempt_that_died_after_the_write_is_found_in_the_cart(): void {
		$quote = LiveCart::fingerprint( Selections::lamp() );
		$group = LiveCart::add( Selections::lamp(), 'request-one' );
		$GLOBALS['wpdb']->query( "UPDATE {$GLOBALS['wpdb']->prefix}cwchoice_requests SET state = 'pending'" );

		$replay = LiveCart::groups()->add( 'request-one', Selections::lamp(), $quote );
		$this->assertSame( array( $group->id, true ), array( $replay->group?->id, $replay->is_replay ) );
		$this->assertCount( 1, LiveCart::rows() );

		// And one that died before the write is carried out.
		$requests = new Requests( DefinitionStore::database() );
		$input    = array( 'add', null, array( Selections::cable(), LiveCart::fingerprint( Selections::cable() ) ) );
		$requests->begin( Requests::session_hash( WC()->session->get_customer_id() ), 'request-two', hash( 'sha256', (string) wp_json_encode( $input ) ), wp_generate_uuid4() );
		$second = LiveCart::groups()->add( 'request-two', ...$input[2] );
		$this->assertSame( array( true, false ), array( $second->is_done(), $second->is_replay ) );
		$this->assertCount( 2, LiveCart::rows() );
	}

	/** A client without cookies, such as an app: WooCommerce then uses another session handler. */
	public function test_a_cart_with_a_token_works_the_same(): void {
		$_SERVER['HTTP_CART_TOKEN'] = CartTokenUtils::get_cart_token( 't_app' );
		add_filter( 'woocommerce_session_handler', static fn(): string => SessionHandler::class );
		$this->next_request();
		$this->assertInstanceOf( SessionHandler::class, WC()->session );
		$group = LiveCart::add( Selections::cable() );
		$rows  = LiveCart::rows();
		$this->next_request();

		$this->assertSame( $rows, LiveCart::rows() );
		$this->assertSame( 2, LiveCart::groups()->quantity( 'request-quantity', $group->id, 1, 1 )->group?->version );
		$this->assertSame( 'cart_conflict', LiveCart::groups()->quantity( 'request-again', $group->id, 1, 1 )->rejection?->code() );
	}

	public function test_an_old_group_version_is_a_conflict(): void {
		$group = LiveCart::add( Selections::lamp() );
		$this->assertSame( 2, LiveCart::groups()->quantity( 'request-first', $group->id, 1, 2 )->group?->version );
		$before = $this->everything();

		foreach ( array(
			LiveCart::groups()->quantity( 'request-second', $group->id, 1, 1 ),
			LiveCart::groups()->replace( 'request-third', $group->id, 1, Selections::lamp( 1, 'none' ), LiveCart::fingerprint( Selections::lamp( 1, 'none' ), $group->id ) ),
			LiveCart::groups()->remove( 'request-fourth', $group->id, 1 ),
			LiveCart::groups()->accept( 'request-fifth', $group->id, 1, 'x' ),
			LiveCart::groups()->drop( 'request-sixth', $group->id, 1, 'clip' ),
		) as $outcome ) {
			$this->assertSame( 'cart_conflict', $outcome->rejection?->code() );
		}

		$this->assertSame( $before, $this->everything() );
	}

	/** Another request stored a cart after this one had loaded its own. */
	public function test_a_cart_that_another_request_changed_is_a_conflict_and_is_loaded(): void {
		LiveCart::add( Selections::lamp() );
		$theirs = $this->stored_session();
		LiveCart::add( Selections::cable() );
		$ours = LiveCart::rows();
		$this->next_request();
		$this->assertSame( $ours, LiveCart::rows() );

		$this->store_session( $theirs );
		$outcome = LiveCart::groups()->add( 'request-late', Selections::lamp(), LiveCart::fingerprint( Selections::lamp() ) );

		$this->assertSame( array( 'cart_conflict', 409 ), array( $outcome->rejection?->code(), $outcome->rejection?->http_status() ) );
		$this->assertCount( 1, LiveCart::rows(), 'The cart of the other request is in force' );
		$this->assertSame( 4000, LiveCart::minor( WC()->cart->get_subtotal() ) );

		// The same request again, now that it knows the cart.
		$this->assertTrue( LiveCart::groups()->add( 'request-late', Selections::lamp(), LiveCart::fingerprint( Selections::lamp() ) )->is_done() );
		$this->assertCount( 2, LiveCart::rows() );
	}

	/** WooCommerce writes the whole session again when the request ends. A later commit of another request survives it. */
	public function test_the_end_of_a_request_keeps_a_later_commit(): void {
		LiveCart::add( Selections::lamp() );
		LiveCart::add( Selections::cable() );
		$later = $this->stored_session();
		$group = array_key_last( LiveCart::rows() );
		$this->assertTrue( LiveCart::groups()->remove( 'request-remove', $group, 1 )->is_done() );
		$this->store_session( $later );

		WC()->session->set( 'something_else', 'kept' );
		remove_action( 'shutdown', 'wp_ob_end_flush_all', 1 );
		do_action( 'shutdown' ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- The end of the request.
		$this->next_request();

		$this->assertCount( 2, LiveCart::rows() );
		$this->assertSame( 'kept', WC()->session->get( 'something_else' ) );
	}

	public function test_a_session_that_another_request_changes_right_now_is_busy(): void {
		LiveCart::add( Selections::lamp() );
		$before = $this->everything();
		$leases = new Leases();
		$lease  = $leases->acquire( Leases::session( Requests::session_hash( WC()->session->get_customer_id() ) ), 60 );
		$this->assertNotNull( $lease );

		try {
			$outcome = LiveCart::groups()->add( 'request-busy', Selections::cable(), LiveCart::fingerprint( Selections::cable() ) );
		} finally {
			$leases->release( $lease );
		}

		$this->assertSame( array( 'lease_busy', 409 ), array( $outcome->rejection?->code(), $outcome->rejection?->http_status() ) );
		$this->assertSame( $before, $this->everything() );
	}

	public function test_an_edit_keeps_place_keys_and_foreign_data_of_what_stays(): void {
		$first = LiveCart::add( Selections::cable() );
		WC()->cart->add_to_cart( 300, 1 );
		LiveCart::add( Selections::lamp() );
		$order = array_keys( WC()->cart->get_cart() );

		WC()->cart->cart_contents[ $order[0] ]['foreign'] = 'kept';

		$edited = Selections::cable( 2, array( 'sleeve' => false ) );
		$group  = LiveCart::groups()->replace( 'request-edit', $first->id, 1, $edited, LiveCart::fingerprint( $edited, $first->id ) )->group;

		$this->assertSame( array( $first->id, 2 ), array( $group?->id, $group?->version ) );
		$this->assertSame( array_values( array_diff( $order, array( $order[2] ) ) ), array_keys( WC()->cart->get_cart() ) );
		$this->assertSame( 'kept', WC()->cart->get_cart()[ $order[0] ]['foreign'] );
		$this->assertSame( array(), WC()->cart->get_removed_cart_contents() );
	}

	/** An undo evaluates again and brings back everything, although WooCommerce has forgotten the removed rows. */
	public function test_an_undo_restores_the_group_at_its_place_in_time(): void {
		$group = LiveCart::add( Selections::cable() );
		$rows  = LiveCart::rows();
		LiveCart::groups()->remove( 'request-remove', $group->id, 1 );
		$this->assertSame( 'group_gone', LiveCart::groups()->undo( 'request-wrong', wp_generate_uuid4() )->rejection?->code() );
		WC()->cart->set_removed_cart_contents( array() );
		$this->next_request();

		$undone = LiveCart::groups()->undo( 'request-undo', $group->id );
		$this->assertSame( array( $group->id, 2 ), array( $undone->group?->id, $undone->group?->version ) );
		$this->assertSame( $rows, LiveCart::rows() );
		$this->assertTrue( LiveCart::groups()->undo( 'request-undo', $group->id )->is_replay );
		$this->assertSame( 'group_gone', LiveCart::groups()->undo( 'request-again', $group->id )->rejection?->code() );
	}

	public function test_an_undo_at_a_higher_price_waits_for_acceptance(): void {
		$group = LiveCart::add( Selections::lamp() );
		LiveCart::groups()->remove( 'request-remove', $group->id, 1 );
		$this->patch_catalog( array( 801 => array( 'active' => 3500 ) ) );
		$undone = LiveCart::groups()->undo( 'request-undo', $group->id )->group;

		$this->assertSame( array( GroupState::Changed, 4000, 4500 ), array( $undone?->state(), $undone?->subtotal(), $undone?->assessment?->offer?->plan?->subtotal ) );
		$this->assertNotSame( array(), $this->checkout_errors() );

		$accepted = LiveCart::groups()->accept( 'request-accept', $group->id, 2, (string) $undone->assessment->offer->plan->quote_fingerprint )->group;
		$this->assertSame( array( GroupState::Ok, 4500, 3 ), array( $accepted?->state(), $accepted?->subtotal(), $accepted?->version ) );
		$this->assertSame( array(), $this->checkout_errors() );
	}

	public function test_an_undo_that_is_not_possible_says_why(): void {
		$group = LiveCart::add( Selections::lamp() );
		LiveCart::groups()->remove( 'request-remove', $group->id, 1 );
		$this->patch_catalog( array( 810 => array( 'stock' => 0 ) ) );
		$undone = LiveCart::groups()->undo( 'request-undo', $group->id );

		$this->assertContains( $undone->rejection?->code(), array( 'out_of_stock', 'insufficient_stock' ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
		$this->patch_catalog( array( 810 => array( 'stock' => 3 ) ) );
		$this->assertTrue( LiveCart::groups()->undo( 'request-undo', $group->id )->is_done() );
	}

	/** A price that went down after the commit applies at once, and the shopper is told. */
	public function test_a_lower_price_applies_with_a_notice(): void {
		$group = LiveCart::add( Selections::lamp( 2 ) );
		$this->patch_catalog( array( 801 => array( 'active' => 2500 ) ) );
		$this->next_request();
		$this->assertSame( 8000, LiveCart::minor( WC()->cart->get_subtotal() ), 'Before an evaluation the stored plan is in force' );

		$this->assertSame( array(), $this->checkout_errors() );
		$this->assertCount( 1, wc_get_notices( 'notice' ) );
		$this->assertSame( array( 7000, 1 ), array( LiveCart::minor( WC()->cart->get_subtotal() ), LiveCart::groups()->groups()[ $group->id ]->version ) );

		$this->next_request();
		wc_clear_notices();
		$this->assertSame( array(), $this->checkout_errors() );
		$this->assertSame( array(), wc_get_notices() );
		$this->assertSame( 7000, LiveCart::minor( WC()->cart->get_subtotal() ) );
	}

	public function test_a_higher_price_blocks_until_it_is_accepted(): void {
		$group = LiveCart::add( Selections::lamp( 2 ) );
		$quote = LiveCart::fingerprint( Selections::lamp( 2 ), $group->id );
		$this->patch_catalog( array( 801 => array( 'active' => 3500 ) ) );
		$this->next_request();

		$this->assertCount( 1, $this->checkout_errors() );
		$loaded = LiveCart::groups()->groups()[ $group->id ];
		$this->assertSame( array( GroupState::Changed, 8000, 'quote_changed' ), array( $loaded->state(), $loaded->subtotal(), $loaded->assessment?->reason?->code() ) );
		$this->assertSame( 8000, LiveCart::minor( WC()->cart->get_subtotal() ) );

		// No other change approves the price in passing, and neither does the old quote.
		$this->assertSame( 'quote_changed', LiveCart::groups()->quantity( 'request-quantity', $group->id, 1, 1 )->rejection?->code() );
		$this->assertSame( 'quote_changed', LiveCart::groups()->accept( 'request-old', $group->id, 1, $quote )->rejection?->code() );

		$accepted = LiveCart::groups()->accept( 'request-accept', $group->id, 1, (string) $loaded->assessment->offer?->plan?->quote_fingerprint );
		$this->assertSame( array( 9000, 2 ), array( $accepted->group?->subtotal(), $accepted->group?->version ) );
		$this->next_request();
		$this->assertSame( array(), $this->checkout_errors() );
	}

	public function test_an_issue_blocks_until_the_group_is_changed(): void {
		$group = LiveCart::add( Selections::lamp( 2 ) );
		$this->patch_catalog( array( 810 => array( 'stock' => 1 ) ) );
		$this->next_request();

		$this->assertStringContainsString( 'There is not enough stock. 1 unit is left.', $this->checkout_errors()[0] );
		$this->assertSame( array( GroupState::Blocked, 'insufficient_stock' ), array( LiveCart::groups()->groups()[ $group->id ]->state(), LiveCart::groups()->groups()[ $group->id ]->assessment?->reason?->code() ) );
		$this->assertCount( 2, WC()->cart->get_cart() );
		$this->assertSame( 'insufficient_stock', LiveCart::groups()->accept( 'request-accept', $group->id, 1, 'x' )->rejection?->code() );

		$this->assertTrue( LiveCart::groups()->quantity( 'request-quantity', $group->id, 1, 1 )->is_done() );
		wc_clear_notices();
		$this->assertSame( array(), $this->checkout_errors() );
	}

	/** With too little stock there is no evaluation that shows the higher price, so the way out of the shortage must not hide it. */
	public function test_a_lower_quantity_does_not_hide_a_higher_price(): void {
		$group = LiveCart::add( Selections::lamp( 2 ) );
		$this->patch_catalog(
			array(
				801 => array( 'active' => 3500 ),
				810 => array( 'stock' => 1 ),
			)
		);
		$this->next_request();
		$outcome = LiveCart::groups()->quantity( 'request-quantity', $group->id, 1, 1 );

		$this->assertSame( array( 'quote_changed', 4500 ), array( $outcome->rejection?->code(), $outcome->rejection?->offer?->plan?->subtotal ) );
		$this->assertSame( 8000, LiveCart::minor( WC()->cart->get_subtotal() ) );
	}

	/**
	 * @return array<string, array{Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>>}>
	 */
	public static function broken_carts(): array {
		$other = static fn( array $row, array $facts ): array => array( 'cwchoice' => $facts + $row['cwchoice'] ) + $row;

		return array(
			'child missing'   => array( static fn( array $rows ): array => array_slice( $rows, 0, 1 ) ),
			'host missing'    => array( static fn( array $rows ): array => array_slice( $rows, 1 ) ),
			'child twice'     => array( static fn( array $rows ): array => $rows + array( 'copy' => array( 'key' => 'copy' ) + end( $rows ) ) ),
			'other version'   => array( static fn( array $rows ): array => array_slice( $rows, 0, 1 ) + array( array_key_last( $rows ) => $other( end( $rows ), array( 'version' => 7 ) ) ) ),
			'other units'     => array( static fn( array $rows ): array => array_slice( $rows, 0, 1 ) + array( array_key_last( $rows ) => array( 'quantity' => 2 ) + end( $rows ) ) ),
			'other product'   => array(
				static fn( array $rows ): array => array_slice( $rows, 0, 1 ) + array(
					array_key_last( $rows ) => array(
						'product_id' => 300,
						'data_hash'  => wc_get_cart_item_data_hash( wc_get_product( 300 ) ),
					) + end( $rows ),
				),
			),
			'group data lost' => array( static fn( array $rows ): array => array_slice( $rows, 0, 1 ) + array( array_key_last( $rows ) => array( 'cwchoice' => 'x' ) + end( $rows ) ) ),
		);
	}

	/**
	 * @param Closure(array<string, array<string, mixed>>): array<string, array<string, mixed>> $damage
	 */
	#[DataProvider( 'broken_carts' )]
	public function test_a_broken_group_is_blocked_and_can_be_removed( Closure $damage ): void {
		$group = LiveCart::add( Selections::lamp() );
		WC()->session->set( 'cart', $damage( WC()->cart->get_cart_for_session() ) );
		$this->session()->save_data();
		$rows = count( WC()->session->get( 'cart' ) );
		WC()->cart->set_cart_contents( array() );
		WC()->cart->get_cart_from_session();

		$this->assertCount( $rows, WC()->cart->get_cart(), 'Nothing is dropped silently' );
		$this->assertNotSame( array(), $this->checkout_errors() );
		$this->assertContains( GroupState::Blocked, array_map( static fn( Group $group ): GroupState => $group->state(), LiveCart::groups()->groups() ) );
		$response = $this->rest( 'GET', '/wc/store/v1/cart' )->get_data();
		$this->assertContains( 'cwchoice_linked_item', array_map( static fn( mixed $error ): string => is_object( $error ) ? $error->code : $error['code'], $response['errors'] ) );

		foreach ( LiveCart::groups()->groups() as $id => $broken ) {
			$this->assertTrue( LiveCart::groups()->remove( "request-remove-$id", $id, $broken->version )->is_done() );
		}

		$this->assertSame( array(), WC()->cart->get_cart() );
		$this->assertNotSame( $group->id, '' );
	}

	public function test_a_broken_group_can_be_configured_again(): void {
		$group = LiveCart::add( Selections::lamp() );
		WC()->cart->set_cart_contents( array_slice( WC()->cart->get_cart(), 0, 1 ) );
		WC()->cart->calculate_totals();
		$this->next_request();

		$this->assertSame( 'linked_item', LiveCart::groups()->quantity( 'request-quantity', $group->id, 1, 2 )->rejection?->code() );
		$this->assertTrue( LiveCart::groups()->replace( 'request-replace', $group->id, 1, Selections::lamp(), LiveCart::fingerprint( Selections::lamp(), $group->id ) )->is_done() );
		$this->assertSame( array(), $this->checkout_errors() );
		$this->assertCount( 2, WC()->cart->get_cart() );
	}

	/** A saved cart that comes back at login: the older rows of an edited group go, everything else is merged. */
	public function test_a_merge_at_login_keeps_the_newer_version_of_a_group(): void {
		$this->act_as( 'customer' );
		$group = LiveCart::add( Selections::cable() );
		$saved = get_user_meta( get_current_user_id(), '_woocommerce_persistent_cart_1', true );
		$this->assertCount( 5, $saved['cart'] );

		$edited = Selections::cable( 1, array( 'sleeve' => false ), false );
		LiveCart::groups()->replace( 'request-edit', $group->id, 1, $edited, LiveCart::fingerprint( $edited, $group->id ) );
		$rows = LiveCart::rows();

		update_user_meta( get_current_user_id(), '_woocommerce_persistent_cart_1', $saved );
		update_user_meta( get_current_user_id(), '_woocommerce_load_saved_cart_after_login', 1 );
		$this->next_request();

		$this->assertSame( $rows, LiveCart::rows() );
		$this->assertSame( array(), $this->checkout_errors() );
	}

	/** A saved cart alone, on another device, is complete. */
	public function test_the_saved_cart_of_a_customer_restores_the_group(): void {
		$this->act_as( 'customer' );
		LiveCart::add( Selections::cable() );
		$rows = LiveCart::rows();
		$this->session()->destroy_session();
		update_user_meta( get_current_user_id(), '_woocommerce_load_saved_cart_after_login', 1 );
		$this->next_request();

		$this->assertSame( $rows, LiveCart::rows() );
		$this->assertSame( array(), $this->checkout_errors() );
	}

	/** C08 in the cart: the adapter becomes an ordinary row that merges, and stays when the group goes. */
	public function test_an_independent_choice_becomes_an_ordinary_row(): void {
		$document       = json_decode( DefinitionStore::fixture( 'cable@7' ) );
		$nodes          = $document->nodes;
		$nodes[3]->link = 'independent';
		unset( $nodes[3]->hostIncentive );
		$cable = DefinitionStore::open()->find( 'cable' );
		$draft = DefinitionStore::open()->save_draft( 'cable', $cable->lock_version, 'Cable', Json::canonical( $document ) );
		DefinitionStore::open()->publish( 'cable', $draft->lock_version, 7 );

		WC()->cart->add_to_cart( 300, 1 );
		$selection = str_replace( 'cable@7', 'cable@8', Selections::cable() );
		$group     = LiveCart::add( $selection );
		$this->assertSame( array( 'host', 'length', 'sleeve', 'setup' ), array_values( $group->paths ) );
		$this->assertSame( array( 300 => 2 ), LiveCart::retail() );
		$this->assertStringContainsString( '"choices":[]', $group->selection );
		$this->assertSame( array(), $this->checkout_errors() );

		$this->assertTrue( LiveCart::groups()->quantity( 'request-quantity', $group->id, 1, 1 )->is_done() );
		$this->assertSame( array( 300 => 2 ), LiveCart::retail() );
		$this->assertTrue( LiveCart::groups()->remove( 'request-remove', $group->id, 2 )->is_done() );
		$this->assertSame( array( 300 => 2 ), LiveCart::retail() );
	}

	/** A definition finds the carts that hold it by this text. */
	public function test_the_stored_session_names_the_revision(): void {
		LiveCart::add( Selections::lamp() );

		$this->assertStringContainsString( '"definitionRevision":"lamp@1"', serialize( $this->stored_session() ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- As it is stored.
	}

	public function test_a_classic_checkout_charges_the_plan(): void {
		LiveCart::add( Selections::cable() );
		$this->next_request();
		$this->use_double( 'gateway', 'paid' );
		$answer = $this->submit_classic_checkout( 'cwchoice_test' );

		$this->assertSame( 'success', $answer['result'], (string) wp_json_encode( $answer ) );
		$this->assertSame( array( 7600, 1800, 600, 500, 1620 ), array_values( array_map( static fn( $item ): int => LiveCart::minor( $item['subtotal'] ), $this->placed_orders()[0]->get_items() ) ) );
	}

	public function test_a_classic_checkout_refuses_a_changed_group(): void {
		LiveCart::add( Selections::lamp() );
		$this->patch_catalog( array( 801 => array( 'active' => 3500 ) ) );
		$this->next_request();

		$this->assertSame( 'failure', $this->submit_classic_checkout( 'cwchoice_test' )['result'] );
		$this->assertSame( array(), $this->placed_orders() );
	}

	/** Another extension that raises a price after the plugin did. */
	public function test_an_amount_that_the_cart_calculates_differently_blocks_the_group(): void {
		$group = LiveCart::add( Selections::lamp() );
		add_action(
			'woocommerce_before_calculate_totals',
			static function ( $cart ): void {
				foreach ( $cart->cart_contents as $key => $row ) {
					$cart->cart_contents[ $key ]['data'] = wc_get_product( $row['data']->get_id() );
				}
			},
			PHP_INT_MAX
		);
		$this->next_request();
		WC()->cart->calculate_totals();

		$this->assertNotSame( array(), $this->checkout_errors() );
		$this->assertSame( GroupState::Blocked, LiveCart::groups()->groups()[ $group->id ]->state() );
		$this->assertSame( 'commit_failed', LiveCart::groups()->add( 'request-other', Selections::lamp(), LiveCart::fingerprint( Selections::lamp() ) )->rejection?->code() );
	}

	/**
	 * Everything that an operation must leave alone when it fails.
	 *
	 * @return array<string, mixed>
	 */
	private function everything(): array {
		$parts = StoredCart::parts();
		unset( $parts['cart_totals'] );

		return array(
			'rows'    => WC()->cart->get_cart_for_session(),
			'removed' => WC()->cart->get_removed_cart_contents(),
			'coupons' => WC()->cart->get_applied_coupons(),
			'totals'  => WC()->cart->get_totals(),
			'notices' => wc_get_notices(),
			'session' => $parts,
		);
	}

	private function session(): WC_Session_Handler {
		$this->assertInstanceOf( WC_Session_Handler::class, WC()->session );

		return WC()->session;
	}

	/**
	 * @return list<string>
	 */
	private function checkout_errors(): array {
		wc_set_notices( array_diff_key( wc_get_notices(), array( 'error' => true ) ) );
		do_action( 'woocommerce_check_cart_items' );

		return array_column( wc_get_notices( 'error' ), 'notice' );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function stored_session(): array {
		return maybe_unserialize( (string) $GLOBALS['wpdb']->get_var( $GLOBALS['wpdb']->prepare( 'SELECT session_value FROM %i WHERE session_key = %s', $GLOBALS['wpdb']->prefix . 'woocommerce_sessions', WC()->session->get_customer_id() ) ) );
	}

	/**
	 * As another request does it.
	 *
	 * @param array<string, mixed> $session
	 */
	private function store_session( array $session ): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->prefix . 'woocommerce_sessions', array( 'session_value' => maybe_serialize( $session ) ), array( 'session_key' => WC()->session->get_customer_id() ) );
	}
}
