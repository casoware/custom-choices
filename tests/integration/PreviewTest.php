<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\Selections;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Product;
use WC_Product_Variable;
use WP_REST_Response;

/** `POST definitions/{key}/preview`: a draft as a shopper would meet it, and how its result came about. */
final class PreviewTest extends StoreTestCase {
	/** Long enough to turn up nowhere by chance, such as in the names of locks and in times. */
	private const ROLE_PRICE = '48213.57';

	private const CABLE = array(
		'hostId'      => 100,
		'variationId' => 101,
		'attributes'  => array( 'pa_finish' => 'black' ),
		'quantity'    => 2,
	);

	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
		DefinitionStore::open()->create( 'Cable', DefinitionStore::fixture( 'cable@7' ) );
	}

	/** The amounts of the vector C01, to the cent, and where each of them comes from. */
	public function test_a_draft_is_evaluated_like_a_purchase_and_explained(): void {
		$preview = $this->preview( self::CABLE + array( 'selection' => Selections::cable() ) );
		$staff   = $preview['staff'];

		$this->assertSame( array( true, 12120, 'cable@7' ), array( $preview['valid'], $preview['preCouponSubtotal'], $preview['revision'] ) );
		$this->assertSame( $preview['controls'], $preview['form'] );
		$this->assertTrue( $staff['reaches'] );

		$prices = array_column( $staff['prices'], null, 'path' );
		$this->assertSame( array( array( 'catalog', 8000, 8000 ), array( 'hostDeal', -400, 7600 ) ), array_map( static fn( array $step ): array => array( $step['step'], $step['change'], $step['amount'] ), $prices['host']['steps'] ) );
		$this->assertSame( array( array( 'catalog', 1800, '$18.00' ), array( 'rule', 1620, '$16.20' ) ), array_map( static fn( array $step ): array => array( $step['step'], $step['amount'], $step['amountText'] ), $prices['offer']['steps'] ) );

		foreach ( $preview['lines'] as $line ) {
			$steps = $prices[ $line['path'] ]['steps'];
			$this->assertSame( array( $line['amount'], $line['amount'] ), array( end( $steps )['amount'], array_sum( array_column( $steps, 'change' ) ) ), $line['path'] );
		}

		$this->assertSame( array( 'CAB-BLK', 'LEN-LONG', 'SLEEVE-BLK', 'LABEL-SET', 'ADAPTER' ), array_column( $staff['lines'], 'sku' ) );
		$stock = array_map( static fn( array $one ): array => array( $one['needed'], $one['available'], $one['tracked'] ), array_column( $staff['stock'], null, 'ownerId' ) );
		$this->assertEquals(
			array(
				100 => array( 2, 10, true ),
				600 => array( 2, null, false ),
				601 => array( 2, 5, true ),
				602 => array( 1, null, false ),
				300 => array( 1, 8, true ),
			),
			$stock
		);
		$this->assertNotSame( array(), $staff['packages'] );
	}

	/** What the merchant preselected is chosen, as far as the rules allow it. */
	public function test_without_a_selection_the_preselected_answers_count(): void {
		$document = json_decode( DefinitionStore::fixture( 'cable@7' ) );

		$document->nodes[0]->default = 'long';
		$document->nodes[1]->default = true;
		$document->rules             = json_decode( '[{"id":"no-sleeve","when":{"eq":[{"field":"length"},"long"]},"then":[{"hide":{"field":"sleeve"}}],"reason":"Too long."}]' );

		$preview = $this->preview( self::CABLE, $document );
		$this->assertTrue( $preview['valid'] );
		$this->assertSame( array( 'host', 'length' ), array_column( $preview['lines'], 'path' ) );
		$this->assertSame(
			array(
				array(
					'rule'   => 'no-sleeve',
					'reason' => 'Too long.',
					'scope'  => '',
					'holds'  => true,
				),
			),
			$preview['staff']['rules']
		);

		// The author can still choose something else, and learns what is wrong with it.
		$preview = $this->preview( self::CABLE + array( 'selection' => '{"answers":{"length":"long","sleeve":true}}' ), $document );
		$this->assertSame( array( false, 'inactive_answer', array() ), array( $preview['valid'], $preview['issues'][0]['error'], $preview['staff']['lines'] ) );
		$this->assertNotSame( array(), $preview['form'] );
	}

	/** Prices, taxes and price lists are those of a visitor with the chosen role. Afterwards everything is as before. */
	public function test_a_role_gets_its_own_prices_and_nothing_of_the_author(): void {
		update_option( 'woocommerce_tax_display_shop', 'incl' );
		$this->assertNotFalse( WC()->cart->add_to_cart( 100, 9, 101, array( 'attribute_pa_finish' => 'black' ) ) );
		$seen = array();
		add_filter(
			'cwchoice_price_context',
			static function ( array $price_list, array $context ) use ( &$seen ): array {
				$seen[] = array( $context['user_id'], $context['roles'], get_current_user_id(), wp_get_current_user()->roles, current_user_can( 'read' ), null === WC()->cart );

				return array( 'customer' ) === $context['roles'] ? array(
					'name'   => 'trade',
					'prices' => array( 101 => '10.00' ),
				) : $price_list;
			},
			10,
			2
		);
		add_filter( 'woocommerce_product_get_price', static fn( mixed $price, WC_Product $product ): mixed => 600 === $product->get_id() && in_array( 'customer', wp_get_current_user()->roles, true ) ? '1.00' : $price, 10, 2 );
		$before    = array( WC()->cart, WC()->customer, WC()->session, wp_get_current_user(), WC()->cart->get_cart() );
		$database  = $this->entries();
		$selection = array( 'selection' => '{"answers":{"length":"long"}}' );

		$trade = $this->preview( self::CABLE + $selection + array( 'role' => 'customer' ) );
		$this->assertSame( array( 2000, 200 ), array_column( $trade['lines'], 'amount' ) );
		$this->assertSame( array( array( 0, array( 'customer' ), 0, array( 'customer' ), false, true ) ), $seen );

		$seen  = array();
		$guest = $this->preview( self::CABLE + $selection );
		$this->assertSame( array( 8000, 1800 ), array_column( $guest['lines'], 'amount' ) );
		$this->assertSame( array( array( 0, array(), 0, array(), false, true ) ), $seen );

		// Nine of ten are in the cart of the author. That is not the business of a shopper.
		$this->assertTrue( $guest['valid'] );
		$this->assertSame( 10, $guest['staff']['stock'][0]['available'] );
		$this->assertSame( $before, array( WC()->cart, WC()->customer, WC()->session, wp_get_current_user(), WC()->cart->get_cart() ) );
		$this->assertSame( $database, $this->entries() );

		$this->assertSame( 'role', $this->request( self::CABLE + array( 'role' => 'nobody' ) )->get_data()['issues'][0]['path'] );
	}

	/**
	 * WooCommerce stores the prices of the variations of a product for everybody, and an extension with prices for a
	 * role can forget to say so. Whatever it reads during a preview, nobody else gets to see those prices, neither in
	 * the same request nor in a later one, and the preview shows no price that was stored for somebody else.
	 */
	#[DataProvider( 'price_caches' )]
	public function test_the_prices_of_a_role_are_in_no_cache( bool $is_keyed, bool $is_shared, bool $is_known ): void {
		DefinitionStore::open()->publish( 'cable', DefinitionStore::open()->find( 'cable' )->lock_version, null );
		update_option( 'woocommerce_feature_product_instance_caching_enabled', $is_shared ? 'yes' : 'no' );
		$has_role = static fn(): bool => in_array( 'customer', wp_get_current_user()->roles, true );
		$price    = static fn( mixed $price ): mixed => $has_role() ? self::ROLE_PRICE : $price;

		foreach ( array( 'woocommerce_product_variation_get_price', 'woocommerce_variation_prices_price' ) as $hook ) {
			add_filter( $hook, $price );
		}

		if ( $is_keyed ) {
			add_filter( 'woocommerce_get_variation_prices_hash', static fn( array $hash ): array => array( ...$hash, wp_get_current_user()->roles ) );
		}

		// What a page has loaded, and what an extension may ask while the preview works.
		$held = wc_get_product( 100 );
		$seen = array();
		$ask  = static function ( mixed $is_purchasable ) use ( $held, &$seen ): mixed {
			$seen[] = array( ...self::range( $held ), ...self::range( wc_get_product( 100 ) ), wc_get_product( 101 )->get_price() );
			return $is_purchasable;
		};

		if ( $is_known ) {
			$this->assertSame( array( '40.00', '45.00' ), self::range( $held ) );
			wp_set_current_user( 0 );
			$this->assertSame( array( '40.00', '45.00' ), self::range( $held ) );
			wp_set_current_user( (int) username_exists( 'manager' ) );
		}

		$logins = 0;
		add_action(
			'set_current_user',
			static function () use ( &$logins ): void {
				++$logins;
			}
		);

		$quote   = array( 'selection' => Selections::cable() );
		$subject = array( WC()->cart, WC()->customer, WC()->session, $GLOBALS['current_user'] );
		$mine    = $this->quote();
		add_filter( 'woocommerce_is_purchasable', $ask );
		$preview = $this->preview( self::CABLE + $quote + array( 'role' => 'customer' ) );
		remove_filter( 'woocommerce_is_purchasable', $ask );

		$this->assertNotSame( array(), $seen );
		$this->assertSame( array_fill( 0, count( $seen ), array_fill( 0, 5, self::ROLE_PRICE ) ), $seen );
		$this->assertSame( array( 'catalog', 2 * 4821357 ), array( $preview['staff']['prices'][0]['steps'][0]['step'], $preview['staff']['prices'][0]['steps'][0]['amount'] ) );
		$this->assertSame( $subject, array( WC()->cart, WC()->customer, WC()->session, $GLOBALS['current_user'] ) );
		$this->assertSame( 0, $logins );

		// A product object that the page had loaded before remembers them until the request ends, under a key that nobody asks for.
		// The name of their group is the key of WordPress' own cache, and a part of the key of a persistent one.
		$cache = array_filter( $GLOBALS['wp_object_cache']->cache, static fn( string $key ): bool => ! str_contains( $key, 'product_objects' ), ARRAY_FILTER_USE_KEY );
		$this->assertNotSame( array(), $cache );
		$this->assertStringNotContainsString( self::ROLE_PRICE, print_r( $cache, true ) ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions -- Looks into the cached objects as well.
		$this->assertSame( array(), $GLOBALS['wpdb']->get_col( $GLOBALS['wpdb']->prepare( "SELECT option_name FROM {$GLOBALS['wpdb']->options} WHERE option_value LIKE %s", '%' . self::ROLE_PRICE . '%' ) ) );

		// The author in the same request, then a guest in the same and both in a new one.
		$this->assertSame( array( '40.00', '45.00', '40.00', '45.00' ), array( ...self::range( $held ), ...self::range( wc_get_product( 100 ) ) ) );
		$this->assertSame( $mine, $this->quote() );
		wp_set_current_user( 0 );
		$this->assertSame( array( '40.00', '45.00', '40.00', '45.00' ), array( ...self::range( $held ), ...self::range( wc_get_product( 100 ) ) ) );
		$this->assertSame( $mine, $this->quote() );

		foreach ( array( null, 'manager' ) as $login ) {
			$this->act_as( $login );
			$this->assertSame( array( '40.00', '45.00' ), self::range( wc_get_product( 100 ) ) );
			$this->assertSame( $mine, $this->quote() );
		}
	}

	/**
	 * @return array<string, array{bool, bool, bool}>
	 */
	public static function price_caches(): array {
		return array(
			'keyed, first to ask'                     => array( true, false, false ),
			'keyed, prices known'                     => array( true, false, true ),
			'keyed, shared objects, first to ask'     => array( true, true, false ),
			'keyed, shared objects, prices known'     => array( true, true, true ),
			'not keyed, first to ask'                 => array( false, false, false ),
			'not keyed, prices known'                 => array( false, false, true ),
			'not keyed, shared objects, first to ask' => array( false, true, false ),
			'not keyed, shared objects, prices known' => array( false, true, true ),
		);
	}

	/** An extension that fails must not leave the author logged out. */
	public function test_a_failure_puts_the_author_back(): void {
		$user = get_current_user_id();
		$cart = WC()->cart;
		add_filter( 'cwchoice_price_context', static fn( array $price_list ): array => array() === $price_list ? $price_list : throw new \RuntimeException( 'Broken extension' ) );

		$this->assertSame( 500, $this->request( self::CABLE )->get_status() );
		$this->assertSame( array( $user, $cart ), array( get_current_user_id(), WC()->cart ) );
		$this->assertFalse( has_filter( 'pre_option_woocommerce_feature_product_instance_caching_enabled' ), 'Products are shared again.' );
	}

	/** The draft takes the place of its published revision and stands beside the other definitions of the host. */
	public function test_the_other_definitions_of_the_product_count_as_well(): void {
		$cable = DefinitionStore::open()->find( 'cable' );
		DefinitionStore::open()->publish( 'cable', $cable->lock_version, null );
		$card                                 = json_decode( DefinitionStore::fixture( 'mat@1' ) );
		$card->id                             = 'card';
		$card->targets->include[0]->productId = 100;
		$stored                               = DefinitionStore::open()->create( 'Card', (string) wp_json_encode( $card ) );
		DefinitionStore::open()->publish( 'card', $stored->lock_version, null );

		$draft                  = json_decode( $cable->draft );
		$draft->nodes[0]->label = 'Extent';
		$preview                = $this->preview( self::CABLE, $draft );
		$labels                 = array_column( $preview['form'], 'label', 'path' );
		$this->assertSame( 'cable@8+card@1', $preview['revision'] );
		$this->assertSame( 'Extent', $labels['length'] );
		$this->assertArrayHasKey( 'mounting', $labels );

		// Shoppers get what is published.
		$form = $this->rest( 'GET', '/casoware-custom-choices/v1/products/100/form' )->get_data();
		$this->assertSame( 'Length', array_column( $form['controls'], 'label', 'path' )['length'] );
		$this->assertStringNotContainsString( 'staff', (string) wp_json_encode( $form ) );

		// IDs that both have cannot be told apart.
		$draft->nodes[0]->id = 'mounting';
		$response            = $this->request( self::CABLE, $draft );
		$this->assertSame( array( 422, 'id_collision' ), array( $response->get_status(), $response->get_data()['issues'][0]['error'] ) );
	}

	/** Trying it on another product is allowed, and said. */
	public function test_a_product_that_the_draft_is_not_meant_for(): void {
		$excluded                   = json_decode( DefinitionStore::fixture( 'cable@7' ) );
		$excluded->targets->exclude = array( (object) array( 'productId' => 100 ) );

		foreach ( array(
			$this->preview( array( 'hostId' => 850 ) ),
			$this->preview( self::CABLE, $excluded ),
		) as $preview ) {
			$this->assertSame( array( false, 'cable@7', 4 ), array( $preview['staff']['reaches'], $preview['revision'], count( $preview['form'] ) ) );
		}

		$missing = $this->preview( array( 'hostId' => 99999 ) );
		$this->assertSame( array( false, 'product_unavailable', 'host' ), array( $missing['valid'], $missing['issues'][0]['error'], $missing['issues'][0]['path'] ) );
	}

	/**
	 * Unfinished drafts are the ordinary case here. Whatever they hold, the author gets an answer that says what is wrong.
	 *
	 * @param string $change Operations on the document.
	 */
	#[DataProvider( 'unfinished' )]
	public function test_an_unfinished_draft_never_breaks_the_preview( string $change, int $status ): void {
		$document        = json_decode( DefinitionStore::fixture( 'guided@3', array( 'id' => 'cable' ) ) );
		$document->rules = array( ...$document->rules, ...json_decode( '[{"id":"extra","when":{"eq":[{"field":"source"},"alpha"]},"then":[{"hide":{"slot":"offer"}}]}]' ) );
		$document        = Vectors::patch( $document, json_decode( $change ) );

		foreach ( array( array(), array( 'selection' => '{"answers":{"source":"alpha"},"choices":[{"path":"lead","productId":200,"variationId":201,"attributes":{"pa_end":"left"},"units":1}]}' ), array( 'selection' => '[]' ), array( 'selection' => '{"answers":[]}' ), array( 'selection' => '{' ) ) as $body ) {
			$response = $this->request( array( 'hostId' => 500 ) + $body, $document );
			$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );
			$this->assertArrayHasKey( 'issues', $response->get_data() );
			$this->assertNotSame( 200 === $status, array_key_exists( 'code', $response->get_data() ) );
		}
	}

	/**
	 * @return array<string, array{string, int}>
	 */
	public static function unfinished(): array {
		return array(
			'nothing changed'           => array( '[]', 200 ),
			'an example that is no one' => array( '[{"op":"add","path":"/example","value":{"x":1}}]', 200 ),
			'one option twice'          => array( '[{"op":"replace","path":"/nodes/0/options/1/id","value":"alpha"}]', 422 ),
			'one field twice'           => array( '[{"op":"replace","path":"/nodes/2/id","value":"source"}]', 422 ),
			'a field like the product'  => array( '[{"op":"replace","path":"/nodes/2/id","value":"host"}]', 422 ),
			'a rule without its field'  => array( '[{"op":"replace","path":"/rules/0/when/eq/0/field","value":"gone"}]', 422 ),
			'a rule without its option' => array( '[{"op":"replace","path":"/rules/0/when/eq/1","value":"gone"}]', 422 ),
			'a circle'                  => array( '[{"op":"replace","path":"/rules/2/then","value":[{"hide":{"field":"source"}}]}]', 422 ),
			'a product that is gone'    => array( '[{"op":"replace","path":"/nodes/2/source/products/0/productId","value":99999}]', 200 ),
			'no fields'                 => array( '[{"op":"replace","path":"/nodes","value":[]}]', 400 ),
		);
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function preview( array $body, ?object $document = null ): array {
		$response = $this->request( $body, $document );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * @param array<string, mixed> $body
	 */
	private function request( array $body, ?object $document = null ): WP_REST_Response {
		return $this->rest( 'POST', '/casoware-custom-choices/v1/definitions/cable/preview', $body + array( 'document' => null === $document ? DefinitionStore::open()->find( 'cable' )->draft : (string) wp_json_encode( $document ) ) );
	}

	/**
	 * The lowest and the highest price that a list shows for a product.
	 *
	 * @return array{string, string}
	 * @phpstan-impure
	 */
	private static function range( mixed $product ): array {
		self::assertInstanceOf( WC_Product_Variable::class, $product );

		return array( (string) $product->get_variation_price( 'min' ), (string) $product->get_variation_price( 'max', true ) );
	}

	/**
	 * What the cable costs the current visitor, who gets it from the public route.
	 *
	 * @return list<int>
	 */
	private function quote(): array {
		$quote = $this->rest(
			'POST',
			'/casoware-custom-choices/v1/quote',
			array(
				'sequence'  => 1,
				'selection' => json_decode( Selections::cable() ),
			)
		)->get_data();
		$this->assertArrayHasKey( 'lines', $quote, (string) wp_json_encode( $quote ) );

		return array_column( $quote['lines'], 'amount' );
	}

	/**
	 * Whatever a preview could have written.
	 *
	 * @return array<mixed>
	 */
	private function entries(): array {
		$database = DefinitionStore::database();
		$tables   = array( ...array_map( Database::table( ... ), array( 'definitions', 'revisions', 'refs', 'scopes', 'requests' ) ), ...array_map( Database::store_table( ... ), array( 'woocommerce_sessions', 'usermeta', 'wc_reserved_stock' ) ) );

		return array_map( static fn( string $table ): array => $database->rows( 'SELECT * FROM %i', $table ), $tables );
	}
}
