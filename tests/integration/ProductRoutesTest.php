<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Rest\ProductsCreation;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Product_Simple;
use WC_Product_Variation;

/** The routes with which staff find, create and look into the products behind their definitions. */
final class ProductRoutesTest extends StoreTestCase {
	private const BASE = '/casoware-custom-choices/v1/products';

	/**
	 * Every route here has to be in this list, with a request that succeeds and one that no argument check passes. The
	 * form of a product is for shoppers, see RoutesTest.
	 */
	private const REQUESTS = array(
		'GET /search'     => array( '/search?search=lamp', '/search?perPage=none' ),
		'POST '           => array( '', '' ),
		'GET /{id}/usage' => array( '/601/usage', '/601/usage?role=none' ),
	);

	private const PART = array(
		'kind'  => 'part',
		'name'  => 'Woven sleeve',
		'sku'   => 'WOVEN-1',
		'price' => '4.50',
	);

	/** A new route without its capability check fails here. */
	public function test_every_route_is_for_staff_only(): void {
		$this->add_editor();
		$routes = array();

		foreach ( rest_get_server()->get_routes( 'casoware-custom-choices/v1' ) as $route => $handlers ) {
			foreach ( str_starts_with( $route, self::BASE ) ? $handlers : array() as $handler ) {
				foreach ( array_keys( $handler['methods'] ) as $method ) {
					$routes[] = "$method " . preg_replace( '/\(\?P<(\w+)>.*?\)(?=\/|$)/', '{$1}', substr( $route, strlen( self::BASE ) ) );
				}
			}
		}

		$this->assertEqualsCanonicalizing( array( 'GET /{id}/form', ...array_keys( self::REQUESTS ) ), $routes );

		foreach ( self::REQUESTS as $route => list( $good, $bad ) ) {
			$method = strtok( $route, ' ' );

			foreach ( array(
				array( null, 401 ),
				array( 'customer', 403 ),
				array( 'editor', 403 ),
				array( 'manager', 'POST' === $method ? 201 : 200 ),
			) as list( $login, $status ) ) {
				$this->next_request( $login );
				$response = $this->rest( $method, self::BASE . $good, 'POST' === $method ? self::PART : array() );

				$this->assertSame( $status, $response->get_status(), "$route: " . wp_json_encode( $response->get_data() ) );
				$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'], $route );

				if ( 'manager' !== $login ) {
					$this->assertSame( array( 'code', 'message', 'data', 'issues' ), array_keys( $response->get_data() ), $route );
					$this->assertSame( $status, $this->rest( $method, self::BASE . $bad, 'POST' === $method ? array( 'kind' => 'none' ) : array() )->get_status(), "$route tells more" );
				}
			}
		}
	}

	/**
	 * @param list<int> $expected
	 */
	#[DataProvider( 'searches' )]
	public function test_products_are_found_by_what_people_remember_of_them( string $query, array $expected ): void {
		$this->act_as( 'manager' );
		$sleeve = wc_get_product( 601 );
		$sleeve->set_name( 'Braided Sleeve & Clip' );
		$sleeve->set_status( 'draft' );
		$sleeve->save();
		wp_trash_post( 602 );

		$this->assertSame( $expected, $this->ids( $query ) );
	}

	/**
	 * @return iterable<string, array{string, list<int>}>
	 */
	public static function searches(): iterable {
		yield 'words in any order, of a hidden draft' => array( 'search=clip braided', array( 601 ) );
		yield 'part of a SKU, small letters' => array( 'search=eve-bl', array( 601 ) );
		yield 'a name with a sign that HTML writes in another way' => array( 'search=%26 clip', array( 601 ) );
		yield 'a sign of the database is only a sign' => array( 'search=%25', array() );
		yield 'the ID' => array( 'search=601', array( 601 ) );
		yield 'the ID of a variation' => array( 'search=201', array( 201 ) );
		yield 'the exact SKU of a variation' => array( 'search=end-l', array( 201 ) );
		yield 'a product stands for its variations' => array( 'search=cab', array( 100 ) );
		yield 'words of the product and of a variation' => array( 'search=blk cab', array( 101 ) );
		yield 'the name of an attribute value' => array( 'search=blue cab', array( 102 ) );
		yield 'nothing from the trash' => array( 'search=label-set', array() );
		yield 'variations of one product' => array( 'parent=100', array( 101, 102 ) );
		yield 'products by ID, in this order' => array( 'ids=602,100,201,99999', array( 602, 100, 201 ) );
		yield 'a page' => array( 'ids=601,100,201&perPage=2&page=2', array( 201 ) );
	}

	public function test_a_row_says_everything_that_a_choice_needs(): void {
		$this->act_as( 'manager' );

		$cable = $this->one( 100 );
		$this->assertSame( array( 'variable', 0, 'CAB', 'publish', false, 'retail' ), array( $cable['type'], $cable['parentId'], $cable['sku'], $cable['status'], $cable['isHidden'], $cable['mode']['effective'] ) );
		$this->assertSame( array( 'not_a_component' ), array_column( $cable['problems'], 'error' ) );
		$this->assertCount( 2, $cable['attributes'][0]['values'] );
		$this->assertNull( $cable['attributes'][0]['value'] );
		$this->assertFalse( $cable['attributes'][0]['isOpen'] );

		$end = $this->one( 201 );
		$this->assertSame( array( 'variation', 200, 'END-L', array() ), array( $end['type'], $end['parentId'], $end['sku'], $end['problems'] ) );
		$this->assertStringContainsString( ' - Left', $end['name'] );
		$this->assertSame(
			array(
				'axis'   => 'pa_end',
				'name'   => 'End',
				'value'  => 'left',
				'isOpen' => false,
				'values' => array(
					array(
						'value' => 'left',
						'name'  => 'Left',
					),
				),
			),
			$end['attributes'][0]
		);
		$this->assertSame(
			array(
				'own'              => null,
				'effective'        => 'component_only',
				'sellsAlone'       => false,
				'sellsAsComponent' => true,
			),
			$end['mode']
		);

		$sleeve = $this->one( 601 );
		$this->assertSame( array( 601, 'instock', 5, 'no' ), array_values( $sleeve['stock'] ) );
		$this->assertSame( wc_get_price_to_display( wc_get_product( 601 ) ) * 100, (float) $sleeve['price']['minor'] );
		$this->assertStringContainsString( '$', $sleeve['price']['text'] );
		$this->assertTrue( $sleeve['isHidden'] );
	}

	/** An open attribute has to be asked for, and a mode counts together with the one of the parent. */
	public function test_an_open_variation_and_a_closed_parent_are_told(): void {
		$this->act_as( 'manager' );
		$variation = new WC_Product_Variation( 201 );
		$variation->set_attributes( array( 'pa_end' => '' ) );
		$variation->update_meta_data( '_cwchoice_sales_mode', 'both' );
		$variation->save();

		$end = $this->one( 201 );
		$this->assertSame( array( true, null, array( 'left', 'right' ) ), array( $end['attributes'][0]['isOpen'], $end['attributes'][0]['value'], array_column( $end['attributes'][0]['values'], 'value' ) ) );
		$this->assertSame( array( 'both', 'component_only' ), array( $end['mode']['own'], $end['mode']['effective'] ) );

		update_post_meta( 200, '_cwchoice_sales_mode', 'something else' );
		$this->assertSame( array( 'disabled', array( 'not_a_component' ) ), array( $this->one( 201 )['mode']['effective'], array_column( $this->one( 201 )['problems'], 'error' ) ) );
	}

	public function test_a_row_and_the_publication_agree_about_every_product(): void {
		$this->act_as( 'manager' );
		$this->patch_catalog(
			array(
				601 => array( 'sku' => '' ),
				602 => array( 'publication' => 'draft' ),
			)
		);
		update_post_meta( 603, '_price', '' );
		update_post_meta( 603, '_regular_price', '' );
		$this->share_sku( 604, 'LEN-LONG' );
		wp_cache_flush();

		$database = DefinitionStore::database();
		$check    = new PublicationCheck( $database, new SnapshotBuilder( $database ), LiveCart::quotes(), new ActiveOwner( $database ) );
		$codes    = array();

		foreach ( $this->rest( 'GET', self::BASE . '/search?perPage=100' )->get_data()['items'] as $product ) {
			$rows = 'variable' === $product['type'] ? $this->rest( 'GET', self::BASE . "/search?parent={$product['id']}" )->get_data()['items'] : array( $product );

			foreach ( $rows as $row ) {
				$reference = 0 === $row['parentId'] ? array( 'productId' => $row['id'] ) : array(
					'productId'   => $row['parentId'],
					'variationId' => $row['id'],
					'attributes'  => (object) array_column( array_map( static fn( array $attribute ): array => array( $attribute['axis'], $attribute['isOpen'] ? array( 'ask' => true ) : $attribute['value'] ), $row['attributes'] ), 1, 0 ),
				);
				$binding   = $reference + array(
					'role'        => 'part',
					'units'       => array(
						'per'   => 'host',
						'count' => 1,
					),
					'price'       => array( 'mode' => 'catalog' ),
					'fulfillment' => 'virtual',
				);
				$document  = DefinitionStore::fixture(
					'cable@7',
					array(
						'nodes' => array(
							array(
								'id'       => 'part',
								'kind'     => 'field',
								'type'     => 'toggle',
								'label'    => 'Part',
								'required' => false,
								'bindings' => array( $binding ),
							),
						),
					)
				);
				$found     = array_map( static fn( object $problem ): string => $problem->issue->error->value, $check->parts( Definition::from_json( $document ) ) );
				$told      = array_column( $row['problems'], 'error' );

				$this->assertSame( array() === $found, array() === $told, "{$row['id']}: " . wp_json_encode( array( $found, $told ) ) );
				$this->assertSame( array(), array_diff( $found, $told ), (string) $row['id'] );
				array_push( $codes, ...$told );
			}
		}

		$this->assertEqualsCanonicalizing( array( 'missing_price', 'missing_sku', 'not_a_component', 'product_unavailable' ), array_values( array_unique( $codes ) ) );
		$this->assertStringContainsString( 'no SKU', $this->one( 601 )['problems'][0]['message'] );
		$this->assertStringContainsString( 'same SKU', $this->one( 604 )['problems'][0]['message'] );
	}

	public function test_a_page_takes_the_same_number_of_statements_for_1_as_for_100(): void {
		$this->act_as( 'manager' );

		for ( $number = 1; $number <= 110; $number++ ) {
			$product = new WC_Product_Simple();
			$product->set_name( "Spacer $number" );
			$product->set_sku( "SPACER-$number" );
			$product->set_regular_price( '1' );
			$product->save();
		}

		$counts = array();

		foreach ( array( 1, 10, 100 ) as $size ) {
			wp_cache_flush();
			wp_load_alloptions();
			$this->act_as( 'manager' );
			$before = $GLOBALS['wpdb']->num_queries;
			$this->assertCount( $size, $this->rest( 'GET', self::BASE . "/search?search=spacer&perPage=$size" )->get_data()['items'] );
			$counts[ $size ] = $GLOBALS['wpdb']->num_queries - $before;
		}

		$this->assertSame( $counts[1], $counts[10], (string) wp_json_encode( $counts ) );
		$this->assertSame( $counts[1], $counts[100], (string) wp_json_encode( $counts ) );
		$this->assertLessThanOrEqual( 15, $counts[1] );
	}

	public function test_a_part_is_created_hidden_and_never_sold_on_its_own(): void {
		$this->act_as( 'manager' );

		$draft = $this->rest( 'POST', self::BASE, self::PART );
		$this->assertSame( 201, $draft->get_status() );
		$this->assertSame( array( 'draft', 'Woven sleeve', 'WOVEN-1', 450, true, false, 'component_only' ), self::facts( $draft->get_data() ) );

		$answer = $this->rest(
			'POST',
			self::BASE,
			array(
				'kind'    => 'service',
				'name'    => " Laser \n <b>engraving</b>",
				'sku'     => 'LASER-1',
				'price'   => '0',
				'publish' => true,
			)
		);
		$this->assertSame( 201, $answer->get_status(), (string) wp_json_encode( $answer->get_data() ) );
		$service = $answer->get_data();
		$this->assertSame( array( 'publish', 'Laser <b>engraving</b>', 'LASER-1', 0, true, true, 'component_only' ), self::facts( $service ) );
		$this->assertSame( array(), $service['problems'] );

		$product = wc_get_product( $service['id'] );
		$this->assertSame( array( 'simple', 'hidden', 'component_only' ), array( $product->get_type(), $product->get_catalog_visibility(), $product->get_meta( '_cwchoice_sales_mode' ) ) );
		$this->act_as( null );
		$this->assertFalse( WC()->cart->add_to_cart( $service['id'] ) );
	}

	public function test_a_part_is_not_created_while_another_creation_takes_too_long(): void {
		$this->act_as( 'manager' );
		$leases = new Leases();
		$other  = $leases->acquire( ProductsCreation::LEASE, 60 );
		$this->assertNotNull( $other );

		try {
			$busy = $this->rest( 'POST', self::BASE, self::PART );
			$this->assertSame( array( 409, 'cwchoice_lease_busy' ), array( $busy->get_status(), $busy->get_data()['code'] ) );
			$this->assertStringContainsString( 'try again', $busy->get_data()['message'] );
			$this->assertSame( 0, wc_get_product_id_by_sku( self::PART['sku'] ) );
		} finally {
			$leases->release( $other );
		}
	}

	/**
	 * @param array<string, mixed> $changes
	 * @param list<string>         $paths
	 */
	#[DataProvider( 'refused_parts' )]
	public function test_a_part_with_a_wrong_entry_is_not_created( array $changes, int $status, array $paths ): void {
		$this->act_as( 'manager' );
		$before   = wp_count_posts( 'product' );
		$response = $this->rest( 'POST', self::BASE, $changes + self::PART );

		$this->assertSame( $status, $response->get_status() );
		$this->assertSame( $paths, array_column( $response->get_data()['issues'], 'path' ) );
		wp_cache_flush();
		$this->assertEquals( $before, wp_count_posts( 'product' ) );
	}

	/**
	 * @return iterable<string, array{array<string, mixed>, int, list<string>}>
	 */
	public static function refused_parts(): iterable {
		yield 'nothing entered' => array(
			array(
				'name'    => ' ',
				'sku'     => '',
				'price'   => '',
				'publish' => true,
			),
			422,
			array( 'name', 'sku', 'price' ),
		);
		yield 'the SKU of a hidden part' => array( array( 'sku' => 'SLEEVE-BLK' ), 409, array( 'sku' ) );
		yield 'the SKU of a variation' => array( array( 'sku' => 'END-L' ), 409, array( 'sku' ) );
		yield 'a comma' => array( array( 'price' => '4,50' ), 422, array( 'price' ) );
		yield 'less than nothing' => array( array( 'price' => '-1' ), 422, array( 'price' ) );
		yield 'more decimals than the currency has' => array( array( 'price' => '4.505' ), 422, array( 'price' ) );
		yield 'an unknown tax class' => array( array( 'taxClass' => 'none' ), 422, array( 'taxClass' ) );
		yield 'an unknown kind' => array( array( 'kind' => 'bundle' ), 400, array( 'kind' ) );
	}

	/** Somebody may write definitions without any right to the products, or without the right to publish them. */
	public function test_the_rights_of_woocommerce_count_as_well(): void {
		$user = get_user_by( 'login', 'customer' );
		$user->add_cap( 'cwchoice_manage' );
		$this->act_as( 'customer' );
		$this->assertSame( 403, $this->rest( 'POST', self::BASE, self::PART )->get_status() );
		$this->assertSame( 0, wc_get_product_id_by_sku( 'WOVEN-1' ) );

		$user->add_cap( 'edit_products' );
		$this->act_as( null );
		$this->act_as( 'customer' );
		$this->assertSame( 'draft', $this->rest( 'POST', self::BASE, array( 'publish' => true ) + self::PART )->get_data()['status'] );
	}

	/** The part is in a published revision, the draft has another price, and a second definition is only a draft. */
	public function test_where_a_part_is_used_is_told_with_its_place_and_price(): void {
		$this->act_as( 'manager' );
		$stored = DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'kit@2' );

		$nodes                            = Json::decode( DefinitionStore::fixture( 'cable@7' ), null, 32 )->nodes;
		$nodes[1]->bindings[0]->price     = (object) array(
			'mode'   => 'fixed',
			'amount' => 250,
		);
		$nodes[0]->options[1]->bindings[] = (object) ( array( 'role' => 'cover' ) + get_object_vars( $nodes[1]->bindings[0] ) );
		DefinitionStore::open()->save_draft( 'cable', $stored->lock_version, 'Cables', DefinitionStore::fixture( 'cable@7', array( 'nodes' => $nodes ) ) );

		$used = $this->usage( 601 );
		$this->assertSame( array( 'cable' ), array_column( $used, 'key' ) );
		$this->assertStringContainsString( 'definition=cable', $used[0]['editUrl'] );
		$this->assertSame(
			array(
				array( 'length', 'long', 'cover', 'Fixed price $2.50', true, false ),
				array( 'sleeve', '', 'sleeve', 'Fixed price $2.50', true, false ),
				array( 'sleeve', '', 'sleeve', 'Catalog price', false, true ),
			),
			array_map( static fn( array $place ): array => array( $place['node'], $place['option'], $place['role'], $place['priceText'], $place['inDraft'], $place['inPublished'] ), $used[0]['places'] )
		);

		// The adapter is offered in both, and only one of them says for what it is.
		$used = $this->usage( 300 );
		$this->assertSame( array( 'cable', 'kit' ), array_column( $used, 'key' ) );
		$this->assertSame( array( '90% of its price', 'linked', true, true ), array( $used[0]['places'][0]['priceText'], $used[0]['places'][0]['link'], $used[0]['places'][0]['inDraft'], $used[0]['places'][0]['inPublished'] ) );
		$this->assertSame( array( 1, false ), array_values( $used[0]['attachments'] ) );
	}

	public function test_a_variation_is_used_where_it_or_its_product_is_named(): void {
		$this->act_as( 'manager' );
		DefinitionStore::publish( 'kit@2' );

		$this->assertSame( array( 'left' ), array_column( $this->usage( 201 )[0]['places'], 'node' ) );
		$this->assertSame( array( 'left', 'right' ), array_column( $this->usage( 200 )[0]['places'], 'node' ) );
		$this->assertStringContainsString( 'Left', $this->usage( 200 )[0]['places'][0]['name'] );
		$this->assertSame( array(), $this->usage( 203 ) );

		$nodes                      = Json::decode( DefinitionStore::fixture( 'kit@2' ), null, 32 )->nodes;
		$nodes[0]->source->products = array(
			(object) array(
				'productId'  => 200,
				'attributes' => (object) array( 'pa_end' => (object) array( 'ask' => true ) ),
			),
		);
		$stored                     = DefinitionStore::open()->find( 'kit' );
		DefinitionStore::open()->save_draft( 'kit', $stored->lock_version, 'Kit', DefinitionStore::fixture( 'kit@2', array( 'nodes' => $nodes ) ) );
		$this->assertSame( array( array( 'left', true, false ), array( 'right', true, true ) ), array_map( static fn( array $place ): array => array( $place['node'], $place['inDraft'], $place['inPublished'] ), $this->usage( 202 )[0]['places'] ) );
	}

	/** A product is reached by name, by a category above its own, by its type and by the whole store. */
	public function test_a_host_is_told_how_each_definition_reaches_it(): void {
		$this->act_as( 'manager' );
		$above = wp_insert_term( 'Hardware', 'product_cat' )['term_id'];
		$below = wp_insert_term( 'Cables', 'product_cat', array( 'parent' => $above ) )['term_id'];
		wp_set_object_terms( 100, $below, 'product_cat' );

		foreach ( array(
			'by_category'  => array( array( 'category' => $above ) ),
			'by_name'      => array( array( 'productId' => 100 ), array( 'productId' => 400 ) ),
			'by_store'     => array( array( 'all' => true ) ),
			'by_type'      => array( array( 'productType' => 'variable' ) ),
			'by_variation' => array(
				array(
					'productId'   => 100,
					'variationId' => 101,
				),
			),
			'not_at_all'   => array( array( 'productId' => 400 ) ),
		) as $key => $include ) {
			DefinitionStore::open()->create(
				$key,
				DefinitionStore::fixture(
					'cable@7',
					array(
						'id'      => $key,
						'targets' => array(
							'include' => $include,
							'exclude' => array(),
						),
					)
				)
			);
		}

		$reached = array_column( $this->usage( 100, 'host' ), 'reachedBy', 'key' );
		$this->assertSame( array( 'by_category', 'by_name', 'by_store', 'by_type', 'by_variation' ), array_keys( $reached ) );
		$this->assertSame( array( 'Category Hardware', 'Cab', 'Whole store', 'Variable products' ), array_slice( array_map( static fn( array $by ): string => implode( ', ', array_column( $by, 'name' ) ), array_values( $reached ) ), 0, 4 ) );
		$this->assertSame( array( true, false ), array( $reached['by_name'][0]['inDraft'], $reached['by_name'][0]['inPublished'] ) );

		// The other variation is not reached by the target that names one.
		$this->assertSame( array( 'by_category', 'by_name', 'by_store', 'by_type' ), array_column( $this->usage( 102, 'host' ), 'key' ) );
		$this->assertSame( 2, $this->rest( 'GET', self::BASE . '/102/usage?role=host&perPage=3&page=2' )->get_data()['pages'] );
		$this->assertSame( 404, $this->rest( 'GET', self::BASE . '/99999/usage' )->get_status() );
	}

	public function test_a_page_of_uses_takes_the_same_number_of_statements_for_2_as_for_40(): void {
		$counts = array();

		for ( $number = 1; $number <= 40; $number++ ) {
			DefinitionStore::publish(
				'cable@7',
				array(
					'id'      => "cable$number",
					'targets' => array(
						'include' => array( array( 'productId' => 100 ) ),
						'exclude' => array(),
					),
				)
			);
		}

		foreach ( array( 'component', 'host' ) as $role ) {
			foreach ( array( 2, 40 ) as $size ) {
				$this->act_as( 'manager' );
				$before = $GLOBALS['wpdb']->num_queries;
				$this->assertCount( $size, $this->rest( 'GET', self::BASE . '/' . ( 'host' === $role ? 100 : 601 ) . "/usage?role=$role&perPage=$size" )->get_data()['items'] );
				$counts[ $role ][ $size ] = $GLOBALS['wpdb']->num_queries - $before;
			}

			$this->assertSame( $counts[ $role ][2], $counts[ $role ][40], (string) wp_json_encode( $counts ) );
		}
	}

	/** Such as an import that writes to the database. */
	private function share_sku( int $id, string $sku ): void {
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->postmeta, array( 'meta_value' => $sku ), array( 'post_id' => $id, 'meta_key' => '_sku' ) ); // phpcs:ignore WordPress.DB.SlowDBQuery, WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->wc_product_meta_lookup, array( 'sku' => $sku ), array( 'product_id' => $id ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function one( int $id ): array {
		return $this->rest( 'GET', self::BASE . "/search?ids=$id" )->get_data()['items'][0];
	}

	/**
	 * @return list<int>
	 */
	private function ids( string $query ): array {
		$response = $this->rest( 'GET', self::BASE . "/search?$query" );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return array_column( $response->get_data()['items'], 'id' );
	}

	/**
	 * @return list<array<string, mixed>>
	 */
	private function usage( int $id, string $role = 'component' ): array {
		$response = $this->rest( 'GET', self::BASE . "/$id/usage?role=$role" );
		$this->assertSame( 200, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data()['items'];
	}

	/**
	 * @param array<string, mixed> $row
	 * @return list<mixed>
	 */
	private static function facts( array $row ): array {
		return array( $row['status'], $row['name'], $row['sku'], $row['price']['minor'], $row['isHidden'], $row['isVirtual'], $row['mode']['effective'] );
	}
}
