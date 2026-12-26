<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\SalesModes;
use Casoware\CustomChoices\Catalog\UnclearHost;
use Casoware\CustomChoices\Policy\ChildAddContext;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use WC_Cart_Session;
use WP_REST_Response;

/** What may be put into the cart on its own, on every way into it. */
final class PurchaseGuardTest extends StoreTestCase {
	protected function setUp(): void {
		parent::setUp();
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'mat@1' );
	}

	/**
	 * @return array<string, array{int, int, array<string, string>, string, int}>
	 */
	public static function refused(): array {
		return array(
			'component only'               => array( 601, 0, array(), 'component_only', 403 ),
			'component only by its parent' => array( 200, 201, array( 'attribute_pa_end' => 'left' ), 'component_only', 403 ),
			'host with a required choice'  => array( 100, 101, array( 'attribute_pa_finish' => 'black' ), 'required', 422 ),
		);
	}

	/**
	 * @param array<string, string> $variation
	 */
	#[DataProvider( 'refused' )]
	public function test_a_product_that_is_not_sold_like_this_is_refused_everywhere( int $product_id, int $variation_id, array $variation, string $code, int $status ): void {
		$this->assertFalse( WC()->cart->add_to_cart( $product_id, 1, $variation_id, $variation ) );
		$this->assertCount( 1, wc_get_notices( 'error' ) );
		wc_clear_notices();

		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, 1, $variation_id, $variation ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- As WooCommerce asks.
		$this->assertCount( 1, wc_get_notices( 'error' ) );
		wc_clear_notices();

		$response = $this->rest(
			'POST',
			'/wc/store/v1/cart/add-item',
			array(
				'id'        => 0 === $variation_id ? $product_id : $variation_id,
				'quantity'  => 1,
				'variation' => array(),
			)
		);
		$this->assertSame( array( $status, "cwchoice_$code" ), array( $response->get_status(), $response->get_data()['code'] ) );
		$this->assertSame( array(), WC()->cart->get_cart() );
		$this->assertTrue( wc_get_product( 0 === $variation_id ? $product_id : $variation_id )->is_purchasable(), 'WooCommerce would drop the rows of a group' );
	}

	/**
	 * One kit is complete without the spare adapter, and two are not. Whoever wants two plain ones, however, ends with
	 * the cart that was there before, and no checkout takes one that got there nevertheless.
	 */
	public function test_a_part_that_only_some_numbers_of_units_need_is_never_missing(): void {
		$add  = fn( int $units ): int => $this->rest( 'POST', '/wc/store/v1/cart/add-item', array( 'id' => 400, 'quantity' => $units ) )->get_status(); // phpcs:ignore WordPress.Arrays -- Short.
		$form = function ( string $key, int $units ): void {
			$_POST    = array( 'update_cart' => '1', 'cart' => array( $key => array( 'qty' => (string) $units ) ), 'woocommerce-cart-nonce' => wp_create_nonce( 'woocommerce-cart' ) ); // phpcs:ignore WordPress.Arrays -- Short.
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification
			$this->capture( static fn() => \WC_Form_Handler::update_cart_action() );
			$this->next_request();
		};

		// Three were there before the rule was.
		WC()->cart->add_to_cart( 400, 3 );
		$kit = json_decode( DefinitionStore::fixture( 'kit@2' ) );
		DefinitionStore::publish(
			'kit@2',
			array(
				'nodes'   => array( $kit->nodes[2] ),
				'package' => null,
				'rules'   => json_decode( '[{"id":"pair","when":{"gte":[{"host":"quantity"},2]},"then":[{"require":{"slot":"spare"}}]}]' ),
			)
		);
		$this->next_request();
		$this->assertStringContainsString( 'With this many units', $this->submit_classic_checkout( 'cod' )['messages'] );
		$this->next_request();
		$this->assertSame( array( 409, 'cwchoice_required' ), array( $this->submit_block_checkout()->get_status(), $this->submit_block_checkout()->get_data()['code'] ) );

		// Fewer are always possible, also when they still need it.
		$key = array_key_first( WC()->cart->get_cart() );
		$form( $key, 2 );
		$this->assertSame( array( 400 => 2 ), LiveCart::retail() );
		$form( $key, 1 );
		$form( $key, 2 );
		$this->assertStringContainsString( 'With this many units', wc_get_notices( 'error' )[0]['notice'] );
		wc_clear_notices();
		$this->assertSame( array( 400 => 1 ), LiveCart::retail() );
		$this->assertSame( array(), $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['errors'] );

		// More of what is there, and another number.
		$this->assertSame( 422, $add( 1 ) );
		$this->assertFalse( WC()->cart->add_to_cart( 400, 1 ) );
		$this->assertSame( 422, $this->rest( 'POST', '/wc/store/v1/cart/update-item', array( 'key' => $key, 'quantity' => 2 ) )->get_status() ); // phpcs:ignore WordPress.Arrays -- Short.
		$this->next_request();
		WC()->cart->set_quantity( $key, 2 );
		$this->assertSame( array( 400 => 1 ), LiveCart::retail() );

		// Two at once.
		WC()->cart->empty_cart();
		$this->assertSame( 422, $add( 2 ) );
		$this->assertFalse( WC()->cart->add_to_cart( 400, 2 ) );
		$this->assertFalse( apply_filters( 'woocommerce_add_to_cart_validation', true, 400, 2 ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- As a repeated order asks.
		$this->assertSame( array(), WC()->cart->get_cart() );
		wc_clear_notices();
		$this->assertSame( array( 201, 200 ), array( $add( 1 ), $this->submit_block_checkout()->get_status() ) );

		// Nobody knows how many another product takes.
		$this->assertSame( array( array( true ), array( false ) ), array( LiveCart::quotes()->ask_as_parts( array( array( 400, null ) ) ), LiveCart::quotes()->need_configuration( array( array( 400, null ) ) ) ) );
	}

	public function test_a_disabled_product_is_not_for_sale(): void {
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'disabled' ) ) );

		$this->assertFalse( WC()->cart->add_to_cart( 300 ) );
		$this->assertSame( array( 'This product is not for sale.' ), array_column( wc_get_notices( 'error' ), 'notice' ) );
	}

	public function test_what_is_sold_alone_stays_as_it_is(): void {
		foreach ( array( 300, 810, 850 ) as $id ) {
			$this->assertIsString( WC()->cart->add_to_cart( $id ) );
		}

		// A client may leave out the quantity.
		$this->assertSame( 201, $this->rest( 'POST', '/wc/store/v1/cart/add-item', array( 'id' => 300 ) )->get_status() );
		$this->assertSame( 422, $this->rest( 'POST', '/wc/store/v1/cart/add-item', array( 'id' => 101 ) )->get_status() );
		$this->assertSame( array(), wc_get_notices( 'error' ) );
		$this->assertArrayNotHasKey( 'cwchoice', array_values( WC()->cart->get_cart() )[0] );
	}

	/** A definition whose nodes are all optional leaves the button of WooCommerce alone. */
	public function test_a_host_with_only_optional_choices_can_be_bought_directly(): void {
		$document                         = json_decode( DefinitionStore::fixture( 'lamp@1' ), true );
		$document['nodes'][0]['required'] = false;
		DefinitionStore::publish( 'lamp@1', array( 'nodes' => json_decode( (string) wp_json_encode( $document['nodes'] ) ) ) );

		$this->assertIsString( WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) ) );
		$this->assertSame( array(), LiveCart::rows() );
	}

	/** The rows of a group cannot be made up by whoever sends a request or by code that copies them. */
	public function test_a_claim_to_belong_to_a_group_is_refused(): void {
		$group = LiveCart::add( Selections::cable() );
		$row   = WC()->cart->get_cart()[ LiveCart::key( $group->id, 'sleeve' ) ];

		foreach ( array(
			$row['cwchoice'],
			array(
				'group' => $group->id,
				'path'  => 'sleeve',
			),
			null,
		) as $claim ) {
			$this->assertFalse( WC()->cart->add_to_cart( 601, 2, 0, array(), array( 'cwchoice' => $claim ) ) );
			$this->assertFalse( WC()->cart->add_to_cart( 300, 1, 0, array(), array( 'cwchoice' => $claim ) ) );
		}

		$this->assertCount( 5, WC()->cart->get_cart() );
	}

	/** An eligible group in the cart opens nothing. */
	public function test_a_component_is_refused_beside_its_group(): void {
		LiveCart::add( Selections::cable() );

		$this->assertFalse( WC()->cart->add_to_cart( 601 ) );
		$this->assertCount( 5, WC()->cart->get_cart() );
	}

	public function test_a_repeated_order_does_not_bring_back_components(): void {
		$order = wc_create_order();
		$order->add_product( wc_get_product( 601 ), 1 );
		$order->add_product( wc_get_product( 101 ), 1 );
		$order->add_product( wc_get_product( 300 ), 1 );
		$order->set_status( 'completed' );
		$order->save();

		( new WC_Cart_Session( WC()->cart ) )->init();
		$populate = new \ReflectionMethod( WC_Cart_Session::class, 'populate_cart_from_order' );
		$rows     = $populate->invoke( new WC_Cart_Session( WC()->cart ), $order->get_id(), array() );

		$this->assertSame( array( 300 ), array_column( $rows, 'product_id' ) );
	}

	/** The policy changed after the product had been put into the cart. */
	public function test_a_row_that_is_no_longer_sold_alone_blocks_the_checkout(): void {
		WC()->cart->add_to_cart( 300 );
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );
		$this->next_request();
		do_action( 'woocommerce_check_cart_items' );

		$this->assertCount( 1, wc_get_notices( 'error' ) );
		$this->assertCount( 1, WC()->cart->get_cart() );
		$this->assertSame( array( 'cwchoice_component_only' ), array_map( static fn( mixed $error ): string => ( (array) $error )['code'], $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['errors'] ) );
	}

	/** The product got a required choice while it was in the cart without one. */
	public function test_a_row_whose_product_now_asks_for_a_choice_blocks_both_checkouts(): void {
		WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) );
		WC()->cart->add_to_cart( 300 );
		$lamp = DefinitionStore::publish( 'lamp@1' );
		$this->next_request();

		$answer = $this->submit_classic_checkout( 'cod' );
		$this->assertSame( 'failure', $answer['result'] );
		$this->assertStringContainsString( 'This product now comes with options. Please choose them on its page, or remove it from your cart.', $answer['messages'] );

		wc_clear_notices();
		$this->next_request();
		$this->assertSame( array( 'cwchoice_required' ), array_map( static fn( mixed $error ): string => ( (array) $error )['code'], $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['errors'] ) );
		$refused = $this->submit_block_checkout();
		$this->assertSame( array( 409, 'cwchoice_required' ), array( $refused->get_status(), $refused->get_data()['code'] ) );

		$this->assertSame( array( 801, 300 ), array_keys( LiveCart::retail() ), 'Nothing left the cart' );
		$this->assertSame( array(), $this->placed_orders() );

		// Once the definition lets it go, it sells as before.
		DefinitionStore::open()->release( $lamp->key );
		$this->next_request();
		$this->assertSame( array(), $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['errors'] );
		$this->assertSame( 'success', $this->submit_classic_checkout( 'cod' )['result'] );
	}

	public function test_a_row_whose_product_now_has_optional_choices_is_sold(): void {
		WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) );
		$nodes              = json_decode( DefinitionStore::fixture( 'lamp@1' ) )->nodes;
		$nodes[0]->required = false;
		DefinitionStore::publish( 'lamp@1', array( 'nodes' => $nodes ) );
		$this->next_request();

		$this->assertSame( 200, $this->submit_block_checkout()->get_status() );
	}

	/** Every page with a cart asks. */
	public function test_checking_the_rows_costs_one_statement_without_a_configurable_product(): void {
		foreach ( array( 300, 810, 500 ) as $id ) {
			WC()->cart->add_to_cart( $id );
		}

		$this->next_request();
		$statements = array();
		$count      = static function ( string $sql ) use ( &$statements ): string {
			if ( str_contains( $sql, 'cwchoice_' ) ) {
				$statements[] = $sql;
			}

			return $sql;
		};
		add_filter( 'query', $count );
		do_action( 'woocommerce_check_cart_items' );
		remove_filter( 'query', $count );

		$this->assertCount( 1, $statements, implode( "\n", $statements ) );
		$this->assertSame( array(), wc_get_notices() );
	}

	/** Only the row that could not be checked is refused, and it stays. */
	public function test_a_row_that_cannot_be_checked_blocks_the_checkout(): void {
		WC()->cart->add_to_cart( 300 );
		WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) );
		DefinitionStore::publish( 'lamp@1' );
		$this->next_request();
		$break = static function ( mixed $value, mixed $id, string $key ): mixed {
			return 801 === (int) $id && SalesModes::META === $key ? throw new RuntimeException( 'broken' ) : $value;
		};
		add_filter( 'get_post_metadata', $break, 10, 3 );
		do_action( 'woocommerce_check_cart_items' );
		remove_filter( 'get_post_metadata', $break, 10 );

		$this->assertCount( 1, wc_get_notices( 'error' ) );
		$this->assertStringContainsString( 'not for sale', wc_get_notices( 'error' )[0]['notice'] );
		$this->assertSame( array( 300, 801 ), array_keys( LiveCart::retail() ) );
	}

	/** Nobody can say what applies to one of the products. Only this one is refused, and it stays in the cart. */
	public function test_a_row_with_a_damaged_definition_blocks_both_checkouts(): void {
		WC()->cart->add_to_cart( 300 );
		WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) );
		$lamp = DefinitionStore::publish( 'lamp@1' );
		$this->damage( $lamp );
		$this->next_request();

		$answer = $this->submit_classic_checkout( 'cod' );
		$this->assertSame( 'failure', $answer['result'] );
		$this->assertSame( 1, substr_count( $answer['messages'], 'This product is not for sale.' ) );

		wc_clear_notices();
		$this->next_request();
		$this->assertSame( array( 'cwchoice_not_for_sale' ), array_map( static fn( mixed $error ): string => ( (array) $error )['code'], $this->rest( 'GET', '/wc/store/v1/cart' )->get_data()['errors'] ) );
		$refused = $this->submit_block_checkout();
		$this->assertSame( array( 409, 'cwchoice_not_for_sale' ), array( $refused->get_status(), $refused->get_data()['code'] ) );
		$this->assertSame( array(), $this->placed_orders() );
		$this->assertSame( array( 300, 801 ), array_keys( LiveCart::retail() ) );

		// Neither way in takes another one, and the other product is sold as usual.
		$desk    = array(
			array(
				'attribute' => 'pa_mount',
				'value'     => 'desk',
			),
		);
		$add     = fn( array $body ): WP_REST_Response => $this->rest( 'POST', '/wc/store/v1/cart/add-item', $body + array( 'quantity' => 1 ) );
		$this->assertSame( 201, $add( array( 'id' => 300 ) )->get_status() );
		$refused = $add(
			array(
				'id'        => 801,
				'variation' => $desk,
			)
		);
		$this->assertSame( array( 403, 'cwchoice_not_for_sale' ), array( $refused->get_status(), $refused->get_data()['code'] ) );
		$this->assertFalse( WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) ) );
	}

	/** An answer is about the moment of the question. Nothing of it is left for a purchase later in the same request. */
	public function test_a_purchase_after_a_check_reads_the_definitions_again(): void {
		$quotes = LiveCart::quotes();
		$lamp   = array( 'lamp' => array( 800, 801 ) );
		WC()->cart->add_to_cart( 300 );
		$this->assertSame( array( 'lamp' => false ), $quotes->need_configuration( $lamp ) );
		do_action( 'woocommerce_check_cart_items' );

		$stored = DefinitionStore::publish( 'lamp@1' );
		$this->assertSame( array( 'lamp' => true ), $quotes->need_configuration( $lamp ) );
		$this->assertFalse( WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) ) );

		do_action( 'woocommerce_check_cart_items' );
		DefinitionStore::open()->release( $stored->key );
		$this->assertSame( array( 'lamp' => false ), $quotes->need_configuration( $lamp ) );
		$this->assertIsString( WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) ) );
	}

	/** A page knows from before which definitions apply. Another request can have changed that, and a purchase has to see it. */
	public function test_a_purchase_does_not_trust_what_a_page_was_told(): void {
		$quotes  = LiveCart::quotes();
		$lamp    = array( array( 800, 801 ) );
		$stored  = DefinitionStore::publish( 'lamp@1' );
		$group   = LiveCart::add( Selections::lamp() );
		$status  = static fn( string $status ): int => DefinitionStore::database()->update( 'definitions', array( 'status' => $status ), array( 'id' => $stored->id ) );
		$in_cart = static fn(): ?string => $quotes->again_all( array( $group->id => $group->selection ) )[ $group->id ]->plan?->revisions;
		$status( 'paused' );
		$this->assertNull( $quotes->placement( 800, array( 801 ) ) );
		$this->assertInstanceOf( UnclearHost::class, $quotes->need_configuration( $lamp, is_shown: true )[0], 'On hold.' );

		$status( 'published' );
		$this->assertNull( $quotes->placement( 800, array( 801 ) ), 'Only a page may still say this.' );
		$this->assertSame( array( true ), $quotes->need_configuration( $lamp ) );
		$this->assertFalse( WC()->cart->add_to_cart( 800, 1, 801, array( 'attribute_pa_mount' => 'desk' ) ) );
		$this->assertTrue( $quotes->quote( Selections::lamp() )->is_valid() );
		$this->assertSame( 'lamp@1', $in_cart() );

		$status( 'paused' );
		$this->assertNull( $in_cart() );
	}

	/** Without the tables nothing can be said about a host, so it is not sold. */
	public function test_a_check_that_fails_refuses(): void {
		$break = static fn( string $query ): string => str_contains( $query, 'cwchoice_definitions' ) ? 'SELECT broken FROM nowhere' : $query;
		add_filter( 'query', $break );
		$GLOBALS['wpdb']->suppress_errors( true );
		$added = WC()->cart->add_to_cart( 100, 1, 101, array( 'attribute_pa_finish' => 'black' ) );
		$GLOBALS['wpdb']->suppress_errors( false );
		remove_filter( 'query', $break );

		$this->assertFalse( $added );
	}

	public function test_the_context_names_one_row_and_closes_after_a_failure(): void {
		$context = new ChildAddContext();
		$claim   = array(
			'group' => 'g',
			'path'  => 'sleeve',
		);
		$this->assertFalse( $context->permits( $claim, 601, 0, 2.0 ) );

		$inside = $context->during(
			'g',
			'sleeve',
			601,
			0,
			2,
			static fn(): array => array(
				$context->permits( $claim, 601, 0, 2.0 ),
				$context->permits( $claim, 601, 0, 3.0 ),
				$context->permits( $claim, 600, 0, 2.0 ),
				$context->permits( $claim, 601, 7, 2.0 ),
				$context->permits( array( 'path' => 'length' ) + $claim, 601, 0, 2.0 ),
				$context->permits( $claim + array( 'amount' => 0 ), 601, 0, 2.0 ),
			)
		);
		$this->assertSame( array( true, false, false, false, false, false ), $inside );

		try {
			$context->during( 'g', 'sleeve', 601, 0, 2, self::stop( ... ) );
			$this->fail( 'The failure has to get out' );
		} catch ( RuntimeException $error ) {
			$this->assertSame( 'stop', $error->getMessage() );
		}

		$this->assertFalse( $context->permits( $claim, 601, 0, 2.0 ) );
	}

	public function test_two_rows_are_never_open_at_once(): void {
		$context = new ChildAddContext();

		$this->expectException( LogicException::class );
		$context->during( 'g', 'sleeve', 601, 0, 2, static fn(): bool => $context->during( 'g', 'length', 600, 0, 2, static fn(): bool => true ) );
	}

	private static function stop(): bool {
		throw new RuntimeException( 'stop' );
	}

	private function damage( StoredDefinition $stored ): void {
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( 'UPDATE %i SET document = LEFT( document, 40 ) WHERE definition_id = %d', Database::table( 'revisions' ), $stored->id ) );
		$this->assertSame( 1, $GLOBALS['wpdb']->rows_affected );
	}
}
