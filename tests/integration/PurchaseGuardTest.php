<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Policy\ChildAddContext;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Selections;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use WC_Cart_Session;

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
}
