<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Cart\Group;
use Casoware\CustomChoices\Catalog\LibrarySearch;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Quote\ImpactReport;
use Casoware\CustomChoices\Rest\DefinitionsRoutes;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\ManyHosts;
use Casoware\CustomChoices\Tests\Support\Selections;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_Product_Simple;
use WC_Session_Handler;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

/** The routes with which staff write and publish definitions. */
final class DefinitionRoutesTest extends StoreTestCase {
	private const BASE = '/casoware-custom-choices/v1/definitions';

	/** Of the store, for the tests that need another one. */
	private WP_REST_Server $server;

	protected function setUp(): void {
		parent::setUp();
		$this->server = rest_get_server();
	}

	protected function tearDown(): void {
		$GLOBALS['wp_rest_server'] = $this->server;
		parent::tearDown();
	}

	/** Every route here has to be in this list, with a request that succeeds. */
	private const REQUESTS = array(
		'GET '                            => null,
		'POST '                           => 'create',
		'GET /{key}'                      => null,
		'PUT /{key}'                      => 'save',
		'POST /{key}/clone'               => 'clone',
		'POST /{key}/status'              => 'status',
		'POST /{key}/validate'            => 'validate',
		'POST /{key}/impact'              => 'impact',
		'POST /{key}/publish'             => 'publish',
		'POST /{key}/rollback'            => 'rollback',
		'GET /{key}/revisions'            => null,
		'GET /{key}/revisions/{revision}' => null,
		'POST /{key}/preview'             => 'preview',
	);

	/** A new route without its capability check fails here. */
	public function test_every_route_is_for_staff_only(): void {
		$this->add_editor();
		$routes = array();

		foreach ( rest_get_server()->get_routes( 'casoware-custom-choices/v1' ) as $route => $handlers ) {
			if ( str_starts_with( $route, self::BASE ) ) {
				foreach ( $handlers as $handler ) {
					foreach ( array_keys( $handler['methods'] ) as $method ) {
						$routes[] = "$method " . preg_replace( '/\(\?P<(\w+)>.*?\)(?=\/|$)/', '{$1}', substr( $route, strlen( self::BASE ) ) );
					}
				}
			}
		}

		$this->assertEqualsCanonicalizing( array_keys( self::REQUESTS ), $routes );

		foreach ( self::REQUESTS as $route => $body ) {
			foreach ( array(
				array( null, 401 ),
				array( 'customer', 403 ),
				array( 'editor', 403 ),
				array( 'manager', 200 ),
			) as list( $login, $status ) ) {
				foreach ( array( 'definitions', 'revisions', 'refs', 'scopes' ) as $table ) {
					DefinitionStore::database()->run( 'DELETE FROM %i', Database::table( $table ) );
				}

				$this->next_request( 'manager' );
				$key = $this->two_revisions( 'cable' );
				$this->next_request( $login );

				list( $method, $path ) = explode( ' ', $route );

				$response = $this->rest(
					$method,
					self::BASE . strtr(
						$path,
						array(
							'{key}'      => $key,
							'{revision}' => '7',
						)
					),
					null === $body ? array() : $this->body( $body, $key )
				);
				$answered = in_array( $body, array( 'create', 'clone' ), true ) && 200 === $status ? 201 : $status;

				$this->assertSame( $answered, $response->get_status(), "$route as " . ( $login ?? 'a guest' ) . ': ' . wp_json_encode( $response->get_data() ) );
				$this->assertSame( 'no-store, private', $response->get_headers()['Cache-Control'], $route );

				if ( 200 !== $status ) {
					$this->assertSame( array( 'code', 'message', 'data', 'issues' ), array_keys( $response->get_data() ), $route );
					$this->assertSame(
						$status,
						$this->rest(
							$method,
							self::BASE . strtr(
								$path,
								array(
									'{key}'      => 'unknown',
									'{revision}' => '7',
								)
							),
							'GET' === $method ? array() : array( 'title' => array() )
						)->get_status(),
						"$route tells more"
					);
				}
			}
		}
	}

	/** WordPress takes a route in any case of its letters. */
	public function test_the_case_of_an_address_tells_a_guest_no_more(): void {
		foreach ( array( '/casoware-custom-choices/v1/DEFINITIONS', '/Casoware-Custom-Choices/v1/definitions/CABLE/Publish', '/casoware-custom-choices/v1/Products/Search' ) as $route ) {
			$answer = $this->rest( str_ends_with( $route, 'Search' ) ? 'GET' : 'POST', $route );
			$this->assertSame( array( 401, 'cwchoice_forbidden' ), array( $answer->get_status(), $answer->get_data()['code'] ), $route );
		}
	}

	/** A route of another plugin whose address is as long as one of these. */
	#[DataProvider( 'others' )]
	public function test_the_answers_of_other_plugins_stay_as_they_are( string $space, string $route ): void {
		$this->assertSame( strlen( 'casoware-custom-choices/v1' ), strlen( $space ) );
		rest_get_server()->register_route(
			$space,
			"/$space$route",
			array(
				array(
					'methods'             => 'GET',
					'callback'            => static fn(): WP_Error => new WP_Error( 'theirs', 'Their own words.', array( 'status' => 418 ) ),
					'permission_callback' => '__return_true',
				),
			)
		);
		$answer = $this->rest( 'GET', "/$space$route" );

		$this->assertSame( array( 418, 'theirs', 'Their own words.' ), array( $answer->get_status(), $answer->get_data()['code'] ?? '', $answer->get_data()['message'] ?? '' ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function others(): array {
		return array(
			'definitions' => array( 'another-plugin-of-shop/v01', '/definitions' ),
			'products'    => array( 'another-plugin-of-shop/v01', '/products/search' ),
		);
	}

	/** From nothing to the trash, in the order in which an author does it. */
	public function test_a_definition_lives_through_all_its_states(): void {
		$this->act_as( 'manager' );
		$cable = DefinitionStore::fixture( 'cable@7', array( 'revision' => 1 ) );

		$created = $this->post(
			'',
			array(
				'title'    => " <b>Cables</b>\n & \"more\" ",
				'document' => $cable,
			),
			201
		);
		$this->assertSame( array( '<b>Cables</b> & "more"', 'draft', null, true, $cable ), array( $created['title'], $created['status'], $created['publishedRevision'], $created['hasChanges'], $created['document'] ) );
		$this->assertSame( array( 'manager', array() ), array( $created['owner']['name'], $created['damaged'] ) );
		$this->assertMatchesRegularExpression( '/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $created['updatedAt'] );
		$this->assertSame( array( 'publish', 'trash' ), self::possible( $created ) );
		$this->assertSame(
			'cwchoice_duplicate_key',
			$this->post(
				'',
				array(
					'title'    => 'Again',
					'document' => $cable,
				),
				409
			)['code']
		);

		$published = $this->publish( $created );
		$this->assertSame( array( 'published', 1, false ), array( $published['status'], $published['publishedRevision'], $published['hasChanges'] ) );
		$this->assertSame( array( 'pause', 'trash' ), self::possible( $published ) );

		// The same content under another number is no change.
		$other   = DefinitionStore::fixture( 'cable@7', array( 'revision' => 9 ) );
		$same    = $this->save( $published, $other );
		$changed = $this->save( $same, DefinitionStore::fixture( 'cable@7', array( 'priority' => 5 ) ) );
		$this->assertSame( array( $other, false, true, 0 ), array( $same['document'], $same['hasChanges'], $changed['hasChanges'], $changed['priority'] ) );

		$second = $this->publish( $changed );
		$this->assertSame( array( 2, 5 ), array( $second['publishedRevision'], $second['priority'] ) );

		$third = $this->post(
			'/cable/rollback',
			array(
				'lockVersion'      => $second['lockVersion'],
				'expectedRevision' => 2,
				'toRevision'       => 1,
			)
		);
		$this->assertSame( array( 3, 0, true ), array( $third['publishedRevision'], $third['priority'], $third['hasChanges'] ) );

		$history = $this->rest( 'GET', self::BASE . '/cable/revisions' )->get_data()['items'];
		$this->assertSame( array( array( 3, true ), array( 2, false ), array( 1, false ) ), array_map( static fn( array $one ): array => array( $one['revision'], $one['isPublished'] ), $history ) );
		$this->assertSame( array( false, 5 ), array( $this->rest( 'GET', self::BASE . '/cable/revisions/2' )->get_data()['damaged'], json_decode( $this->rest( 'GET', self::BASE . '/cable/revisions/2' )->get_data()['document'] )->priority ) );

		$refused = $this->move( $third, 'trashed', 409 );
		$this->assertSame( 'cwchoice_in_use', $refused['code'] );
		$this->assertStringContainsString( wc_get_product( 100 )->get_name(), $refused['message'] );

		$paused = $this->move( $third, 'paused' );
		$this->assertSame( array( 'publish', 'resume', 'trash', 'rollback' ), self::possible( $paused ) );
		$trashed = $this->move( $paused, 'trashed' );
		$this->assertSame( array( 'restore' ), self::possible( $trashed ) );
		$this->assertStringContainsString( 'trash', $this->save( $trashed, $cable, 409 )['message'] );
		$this->assertSame( 'paused', $this->move( $trashed, 'restored' )['status'] );
		$this->assertSame( 'published', $this->move( $this->definition( 'cable' ), 'published' )['status'] );
	}

	public function test_a_definition_in_an_open_cart_stays(): void {
		$this->act_as( 'manager' );
		DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		$this->next_request();
		$paused = $this->move( $this->definition( 'cable' ), 'paused' );

		$this->assertStringContainsString( 'open cart', $this->move( $paused, 'trashed', 409 )['message'] );
	}

	/**
	 * A cart without a session does not keep a definition out of the trash, and can return later. It then meets the same
	 * as after a pause. Taking the definition out of the trash changes nothing for shoppers.
	 */
	public function test_only_a_published_definition_is_in_force(): void {
		$this->act_as( 'manager' );
		$published = DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		$this->assertSame( array( 'cable@7', false, array( 'ok' ) ), $this->shop() );

		$paused = $this->move( $this->definition( 'cable' ), 'paused' );
		$closed = $this->shop();
		$this->assertSame( array( '', false, array( 'blocked' ) ), $closed );

		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->prefix}woocommerce_sessions" );
		$trashed = $this->move( $paused, 'trashed' );
		$this->assertSame( $closed, $this->shop() );

		$restored = $this->move( $trashed, 'restored' );
		$this->assertSame( array( 'paused', $published->published_revision ), array( $restored['status'], $restored['publishedRevision'] ) );
		$this->assertSame( $closed, $this->shop() );

		$this->move( $restored, 'published' );
		$this->assertSame( array( 'cable@7', false, array( 'ok' ) ), $this->shop() );
	}

	/**
	 * Nothing locks the sessions between the look at them and the change. A cart that is stored in this moment, by a
	 * shopper who began before the pause, cannot be paid for, keeps its content, and is as before once the definition is.
	 */
	public function test_a_cart_that_comes_while_the_definition_moves_to_the_trash(): void {
		$this->act_as( 'manager' );
		DefinitionStore::publish( 'cable@7' );
		LiveCart::add( Selections::cable() );
		$paused = $this->move( $this->definition( 'cable' ), 'paused' );
		$rows   = LiveCart::rows();
		$is_new = false;
		$count  = static fn(): string => (string) $GLOBALS['wpdb']->get_var( "SELECT COUNT(*) FROM {$GLOBALS['wpdb']->prefix}woocommerce_sessions" );
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->prefix}woocommerce_sessions" );
		add_filter(
			'query',
			static function ( string $query ) use ( &$is_new ): string {
				if ( ! $is_new && WC()->session instanceof WC_Session_Handler && str_starts_with( $query, 'UPDATE' ) && str_contains( $query, "'trashed'" ) ) {
					$is_new = true;
					WC()->session->set( 'changed', '1' );
					WC()->session->save_data();
				}

				return $query;
			}
		);

		$trashed = $this->move( $paused, 'trashed' );
		$this->assertSame( '1', $count() );
		$this->assertSame( array( '', false, array( 'blocked' ) ), $this->shop() );
		$this->assertSame( 'failure', $this->submit_classic_checkout( 'cod' )['result'] );
		wc_clear_notices();
		$this->next_request();
		$this->assertSame( 409, $this->submit_block_checkout()->get_status() );
		$this->assertSame( array(), $this->placed_orders() );

		$this->move( $this->move( $trashed, 'restored' ), 'published' );
		$this->assertSame( array( 'cable@7', false, array( 'ok' ) ), $this->shop() );
		$this->assertSame( $rows, LiveCart::rows() );
	}

	/**
	 * What shoppers get for the product 100 in a new request: the definitions of its form, whether it can be bought as
	 * it is, and the states of the groups in the cart.
	 *
	 * @return list<mixed>
	 * @phpstan-impure
	 */
	private function shop(): array {
		$this->next_request();
		$states = array_map( static fn( Group $group ): string => $group->state()->value, array_values( LiveCart::groups()->groups() ) );
		$row    = WC()->cart->add_to_cart( 100, 1, 101, array( 'attribute_pa_finish' => 'black' ) );
		wc_clear_notices();

		if ( false !== $row ) {
			WC()->cart->remove_cart_item( $row );
		}

		return array( $this->rest( 'GET', '/casoware-custom-choices/v1/products/100/form' )->get_data()['revision'] ?? '', false !== $row, $states );
	}

	/**
	 * Nothing is written, and the author learns who did what.
	 *
	 * @param array<string, mixed> $body
	 */
	#[DataProvider( 'writes' )]
	public function test_nobody_overwrites_what_somebody_else_did( string $method, string $path, array $body ): void {
		$this->act_as( 'manager' );
		$key  = $this->two_revisions( 'cable' );
		$seen = $this->definition( $key );
		$this->act_as( 'admin' );
		$this->save( $seen, $seen['document'] );
		$this->act_as( 'manager' );
		$before = $this->entries();

		$response = $this->rest(
			$method,
			self::BASE . "/$key$path",
			$body + array(
				'lockVersion' => $seen['lockVersion'],
				'title'       => 'Mine',
				'document'    => $seen['document'],
			)
		);
		$answer   = $response->get_data();

		$this->assertSame( array( 409, 'cwchoice_stale_revision', 'stale_revision' ), array( $response->get_status(), $answer['code'], $answer['issues'][0]['error'] ) );
		$this->assertStringContainsString( 'admin changed the definition', $answer['message'] );
		$this->assertSame( $before, $this->entries() );
	}

	/**
	 * @return array<string, array{string, string, array<string, mixed>}>
	 */
	public static function writes(): array {
		return array(
			'save'     => array( 'PUT', '', array() ),
			'publish'  => array( 'POST', '/publish', array( 'expectedRevision' => 8 ) ),
			'rollback' => array(
				'POST',
				'/rollback',
				array(
					'expectedRevision' => 8,
					'toRevision'       => 7,
				),
			),
			'pause'    => array( 'POST', '/status', array( 'to' => 'paused' ) ),
			'trash'    => array( 'POST', '/status', array( 'to' => 'trashed' ) ),
		);
	}

	/** The answer to a save must not carry the lock version of a change that its author has never seen. */
	public function test_a_change_right_after_a_save_is_not_overwritten_by_the_next_one(): void {
		$this->act_as( 'manager' );
		$seen     = $this->definition( $this->two_revisions( 'cable' ) );
		$is_saved = false;
		add_filter(
			'query',
			static function ( string $query ) use ( &$is_saved ): string {
				if ( $is_saved && str_starts_with( $query, 'SELECT * FROM' ) ) {
					$is_saved = false;
					DefinitionStore::database()->run( 'UPDATE %i SET lock_version = lock_version + 1', Database::table( 'definitions' ) );
				}

				$is_saved = $is_saved || ( str_starts_with( $query, 'UPDATE' ) && str_contains( $query, 'updated_by' ) );

				return $query;
			}
		);

		$saved = $this->save( $seen, $seen['document'] );
		$this->assertSame( $seen['lockVersion'] + 1, $saved['lockVersion'] );
		$this->assertSame( $seen['lockVersion'] + 2, $this->definition( 'cable' )['lockVersion'] );
		$this->save( $saved, $seen['document'], 409 );
	}

	public function test_publishing_names_the_revision_that_the_author_has_seen(): void {
		$this->act_as( 'manager' );
		$seen = $this->definition( $this->two_revisions( 'cable' ) );
		$body = array( 'lockVersion' => $seen['lockVersion'] );

		foreach ( array( 7, null ) as $expected ) {
			$answer = $this->post( '/cable/publish', $body + array( 'expectedRevision' => $expected ), 409 );
			$this->assertStringContainsString( 'Revision 8 is published', $answer['message'] );
		}

		$this->assertSame( 'expectedRevision', $this->post( '/cable/publish', $body, 400 )['issues'][0]['path'] );
		$this->assertSame(
			'cwchoice_invalid_reference',
			$this->post(
				'/cable/rollback',
				$body + array(
					'expectedRevision' => 8,
					'toRevision'       => 3,
				),
				422
			)['code']
		);
	}

	/**
	 * A document from elsewhere can bring any number. After the largest one no other would follow, so the definition
	 * could never be changed again. A copy starts at 1.
	 */
	public function test_the_number_of_the_first_revision_leaves_room_for_others(): void {
		$this->act_as( 'manager' );
		$document = DefinitionStore::fixture( 'cable@7', array( 'revision' => 1000001 ) );
		$stored   = $this->post(
			'',
			array(
				'title'    => 'From elsewhere',
				'document' => $document,
			),
			201
		);
		$body     = array(
			'lockVersion'      => $stored['lockVersion'],
			'expectedRevision' => null,
		);
		$expected = array( array( 'limit_exceeded', 'revision' ) );
		$issues   = static fn( array $answer ): array => array_map( static fn( array $issue ): array => array( $issue['error'], $issue['path'] ), $answer['issues'] );

		$this->assertSame( $expected, $issues( $this->post( '/cable/validate', array( 'document' => $document ) ) ) );
		$this->assertSame( $expected, $issues( $this->post( '/cable/impact', array( 'change' => 'publish' ), 400 ) ) );
		$this->assertSame( $expected, $issues( $this->post( '/cable/publish', $body, 422 ) ) );

		$copy = $this->post( '/cable/clone', array( 'title' => 'Copy' ), 201 );
		$this->assertSame( 1, json_decode( $copy['document'] )->revision );

		$last = $this->publish( $this->save( $stored, DefinitionStore::fixture( 'cable@7', array( 'revision' => 1000000 ) ) ) );
		$this->assertSame( 1000000, $last['publishedRevision'] );

		// The number in a later draft does not count.
		$next = $this->publish( $this->save( $last, DefinitionStore::fixture( 'cable@7', array( 'revision' => 9007199254740991, 'priority' => 5 ) ) ) ); // phpcs:ignore WordPress.Arrays -- Short.
		$this->assertSame( 1000001, $next['publishedRevision'] );
		$this->assertSame( 200, $this->rest( 'GET', self::BASE . '/cable/revisions/1000001' )->get_status() );
	}

	/** Document, other definitions and products of the store: each of them alone keeps a definition from being published. */
	public function test_a_definition_with_a_problem_is_not_published(): void {
		$this->act_as( 'manager' );
		$this->patch_catalog( array( 602 => array( 'salesMode' => 'standalone_only' ) ) );
		$rules = array(
			(object) array(
				'id'   => 'r',
				'when' => (object) array( 'eq' => array( (object) array( 'field' => 'gone' ), 'x' ) ),
				'then' => array( (object) array( 'hide' => (object) array( 'field' => 'sleeve' ) ) ),
			),
		);
		$draft = DefinitionStore::open()->create( 'Cable', DefinitionStore::fixture( 'cable@7' ) );
		DefinitionStore::open()->create(
			'Broken',
			DefinitionStore::fixture(
				'cable@7',
				array(
					'id'    => 'broken',
					'rules' => $rules,
				)
			)
		);
		$refused = $this->post(
			'/cable/publish',
			array(
				'lockVersion'      => 1,
				'expectedRevision' => null,
			),
			422
		);

		$this->assertSame( array( 'cwchoice_not_a_component', array( 'setup' ), array( 602 ) ), array( $refused['code'], array_column( $refused['issues'], 'path' ), array_column( $refused['problems'], 'productId' ) ) );
		$this->assertStringContainsString( 'post.php?post=602&action=edit', $refused['problems'][0]['editUrl'] );

		$refused = $this->post(
			'/broken/publish',
			array(
				'lockVersion'      => 1,
				'expectedRevision' => null,
			),
			422
		);
		$this->assertContains( 'invalid_reference', array_column( $refused['issues'], 'error' ) );
		$this->assertSame( array( 602 ), array_column( $refused['problems'], 'productId' ) );

		// The same is said beforehand.
		$check = $this->post( '/cable/validate', array( 'document' => $draft->draft ) );
		$this->assertSame( array( false, array(), array( 602 ), null ), array( $check['valid'], $check['issues'], array_column( $check['problems'], 'productId' ), $check['next'] ) );

		$this->patch_catalog( array( 602 => array( 'salesMode' => 'both' ) ) );
		$this->assertTrue( $this->post( '/cable/validate', array( 'document' => $draft->draft ) )['valid'] );
		$published = $this->publish( $this->definition( 'cable' ) );

		// Another definition with the same IDs on the same product.
		$twin    = DefinitionStore::open()->create( 'Twin', DefinitionStore::fixture( 'cable@7', array( 'id' => 'twin' ) ) );
		$refused = $this->post(
			'/twin/publish',
			array(
				'lockVersion'      => $twin->lock_version,
				'expectedRevision' => null,
			),
			422
		);
		$this->assertSame( array( 'id_collision' ), array_values( array_unique( array_column( $refused['issues'], 'error' ) ) ) );

		// Products can change while a definition is paused, and after a revision was published.
		$paused = $this->move( $published, 'paused' );
		$this->patch_catalog( array( 602 => array( 'salesMode' => 'standalone_only' ) ) );
		$this->assertSame( array( 602 ), array_column( $this->move( $paused, 'published', 422 )['problems'], 'productId' ) );
		$this->assertSame(
			array( 602 ),
			array_column(
				$this->post(
					'/cable/rollback',
					array(
						'lockVersion'      => $paused['lockVersion'],
						'expectedRevision' => 7,
						'toRevision'       => 7,
					),
					422
				)['problems'],
				'productId'
			)
		);
		$this->assertSame( 'paused', $this->definition( 'cable' )['status'] );
	}

	/** The problem can be in the last one. */
	public function test_every_product_of_a_large_category_is_checked_before_publishing(): void {
		$this->act_as( 'manager' );
		$category = wp_insert_term( 'Many', 'product_cat' )['term_id'];
		$ids      = array();

		for ( $number = 1; $number <= 101; $number++ ) {
			$product = new WC_Product_Simple();
			$product->set_name( "Product $number" );
			$product->set_regular_price( '1' );
			$product->set_sku( 101 === $number ? '' : "MANY-$number" );
			$product->set_category_ids( array( $category ) );
			$ids[] = $product->save();
		}

		$targets = (object) array(
			'include' => array( (object) array( 'category' => $category ) ),
			'exclude' => array(),
		);
		$draft   = $this->post(
			'',
			array(
				'title'    => 'Many',
				'document' => DefinitionStore::fixture( 'cable@7', array( 'targets' => $targets ) ),
			),
			201
		);
		$found   = $this->post( '/cable/validate', array( 'document' => $draft['document'] ) );
		$this->assertSame( array( array( end( $ids ) ), null, 101, 101 ), array( array_column( $found['problems'], 'productId' ), $found['next'], $found['checked'], $found['total'] ) );

		$refused = $this->post(
			'/cable/publish',
			array(
				'lockVersion'      => 1,
				'expectedRevision' => null,
			),
			422
		);
		$this->assertSame( array( end( $ids ), 'missing_sku' ), array( $refused['problems'][0]['productId'], $refused['problems'][0]['error'] ) );
		$this->assertSame(
			array(
				'count' => 100,
				'more'  => true,
			),
			$this->rest( 'GET', self::BASE )->get_data()['items'][0]['attachments']
		);
	}

	/** A large store answers in time, with 202 until the definition is in force. */
	public function test_a_check_of_many_products_takes_several_requests(): void {
		ManyHosts::add( 150, 0 );
		$this->act_as( 'manager' );
		$this->serve_in_steps();
		$document = DefinitionStore::fixture( 'cable@7', array( 'targets' => (object) array( 'include' => array( (object) array( 'category' => ManyHosts::category() ) ), 'exclude' => array() ) ) ); // phpcs:ignore -- Short.
		$this->post(
			'',
			array(
				'title'    => 'Many',
				'document' => $document,
			),
			201
		);

		$first  = $this->post( '/cable/validate', array( 'document' => $document ) );
		$second = $this->post(
			'/cable/validate',
			array(
				'document' => $document,
				'cursor'   => $first['next'],
			)
		);
		$this->assertSame( array( true, 100, 150, ManyHosts::FIRST + 99 ), array( $first['valid'], $first['checked'], $first['total'], $first['next'] ) );
		$this->assertSame( array( true, 150, 150, null ), array( $second['valid'], $second['checked'], $second['total'], $second['next'] ) );

		$progress = static fn( int $checked ): array => array(
			'message'  => "$checked of 150 products are checked, and nothing has changed in the shop yet. Send the same request again to go on.",
			'checked'  => $checked,
			'total'    => 150,
			'issues'   => array(),
			'problems' => array(),
		);
		$publish  = array(
			'lockVersion'      => 1,
			'expectedRevision' => null,
		);
		$this->assertSame( $progress( 100 ), $this->post( '/cable/publish', $publish, 202 ) );

		// Whatever somebody claims, the server counts what it has seen itself.
		$claim = array(
			'checked' => 150,
			'total'   => 150,
			'next'    => null,
			'cursor'  => ManyHosts::FIRST + 149,
		);
		$this->assertSame( $progress( 150 ), $this->post( '/cable/publish', $publish + $claim, 202 ) );
		$this->assertSame( 'draft', $this->definition( 'cable' )['status'] );

		foreach ( array( array( null, 401 ), array( 'customer', 403 ) ) as list( $login, $status ) ) {
			$this->act_as( $login );
			$this->post( '/cable/publish', $publish, $status );
		}

		$this->act_as( 'admin' );
		$this->assertSame( 100, $this->post( '/cable/publish', $publish, 202 )['checked'], 'Another author has a check of their own.' );
		$this->act_as( 'manager' );
		$this->assertSame( array( 'published', 7 ), array_values( array_intersect_key( $this->until_done( '/cable/publish', $publish ), array_flip( array( 'status', 'publishedRevision' ) ) ) ) );
		$this->post( '/cable/publish', $publish, 409 );

		$rollback = array(
			'lockVersion'      => 2,
			'expectedRevision' => 7,
			'toRevision'       => 7,
		);
		$this->assertSame( 8, $this->until_done( '/cable/rollback', $rollback )['publishedRevision'] );
		$this->move( $this->definition( 'cable' ), 'paused' );
		$resume = array(
			'lockVersion' => 4,
			'to'          => 'published',
		);
		update_post_meta( ManyHosts::FIRST + 149, '_sku', '' );
		$this->assertSame( array( ManyHosts::FIRST + 149 ), array_column( $this->until_done( '/cable/status', $resume, 422 )['problems'], 'productId' ) );
		$this->assertSame( 'paused', $this->definition( 'cable' )['status'] );
	}

	/** The same routes, but every request ends after the first thing that it has done. */
	private function serve_in_steps(): void {
		$database    = DefinitionStore::database();
		$catalog     = new SnapshotBuilder( $database );
		$definitions = DefinitionStore::open();
		$publisher   = new Publisher( $database, $definitions, new PublicationCheck( $database, $catalog, LiveCart::quotes(), new ActiveOwner( $database ) ), 0.0 );

		$GLOBALS['wp_rest_server'] = new WP_REST_Server();
		( new DefinitionsRoutes( $definitions, new Revisions( $database ), new LibrarySearch( $database ), $publisher, new ImpactReport( $database, $catalog, new Evaluator() ), LiveCart::quotes() ) )->add();
	}

	/**
	 * Send the same request until the answer is not 202, at least twice.
	 *
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function until_done( string $path, array $body, int $status = 200 ): array {
		$this->post( $path, $body, 202 );

		for ( $count = 0; $count < 10; $count++ ) {
			$response = $this->rest( 'POST', self::BASE . $path, $body );

			if ( 202 !== $response->get_status() ) {
				break;
			}
		}

		return $this->answer( $response, $status );
	}

	/** An author can store half a definition, but nothing that belongs to another one or that nobody can read. */
	public function test_only_what_cannot_be_kept_is_refused_when_saving(): void {
		$this->act_as( 'manager' );
		$stored = $this->post(
			'',
			array(
				'title'    => '',
				'document' => '{"id": "half", "nodes": [{"id": 1.5}], "targets": {}}',
			),
			201
		);
		$this->assertSame( array( true, array(), '{"id": "half", "nodes": [{"id": 1.5}], "targets": {}}' ), array( $stored['hasChanges'], $stored['damaged'], $stored['document'] ) );

		foreach ( array(
			array( '{"id": "half"', 400, 'malformed_input' ),
			array( '[]', 400, 'malformed_input' ),
			array( '{"id": "other"}', 422, 'invalid_reference' ),
			array( '{"id": "half", "x": "' . str_repeat( 'x', 1048576 ) . '"}', 400, 'limit_exceeded' ),
		) as list( $document, $status, $error ) ) {
			$this->assertSame( $error, $this->save( $stored, $document, $status )['issues'][0]['error'] );
		}

		$long = $this->rest(
			'PUT',
			self::BASE . '/half',
			array(
				'lockVersion' => 1,
				'title'       => str_repeat( 'ä', 201 ),
				'document'    => '{"id": "half"}',
			)
		);
		$this->assertSame( array( 400, 'title' ), array( $long->get_status(), $long->get_data()['issues'][0]['path'] ) );
		$this->assertSame( $stored, $this->definition( 'half' ) );

		$this->assertNotSame( array(), $this->post( '/half/validate', array( 'document' => $stored['document'] ) )['issues'] );
		$this->assertNotSame(
			array(),
			$this->post(
				'/half/publish',
				array(
					'lockVersion'      => 1,
					'expectedRevision' => null,
				),
				422
			)['issues']
		);
		$this->assertNotSame( array(), $this->post( '/half/impact', array( 'change' => 'publish' ), 400 )['issues'] );
	}

	/** Somebody edited the database. The author sees it, and can repair it. */
	public function test_a_damaged_definition_can_be_seen_and_repaired(): void {
		$this->act_as( 'manager' );
		$this->two_revisions( 'cable' );
		$database = DefinitionStore::database();
		$database->run( 'UPDATE %i SET document = REPLACE(document, %s, %s) WHERE revision = 8', Database::table( 'revisions' ), 'length', 'height' );
		$database->run( 'UPDATE %i SET draft = %s', Database::table( 'definitions' ), '{"id": "cab' );

		$items = $this->rest( 'GET', self::BASE )->get_data()['items'];
		$seen  = $this->definition( 'cable' );
		$this->assertSame( array( array( 'draft', 'published' ), array(), '{"id": "cab' ), array( $items[0]['damaged'], $items[0]['targets'], $seen['document'] ) );
		$this->assertSame( array( 'pause', 'trash', 'rollback' ), self::possible( $seen ) );
		$this->assertTrue( $this->rest( 'GET', self::BASE . '/cable/revisions/8' )->get_data()['damaged'] );

		$this->assertSame( 'cwchoice_in_use', $this->move( $seen, 'trashed', 409 )['code'] );
		$this->assertSame( 'cwchoice_malformed_input', $this->post( '/cable/clone', array( 'title' => 'Copy' ), 400 )['code'] );
		$this->assertSame( 200, $this->rest( 'POST', self::BASE . '/cable/impact', array( 'change' => 'pause' ) )->get_status() );
		$paused = $this->move( $seen, 'paused' );
		$this->assertSame( 'cwchoice_damaged', $this->move( $paused, 'published', 409 )['code'] );
		$trashed = $this->move( $paused, 'trashed' );
		$this->assertSame( array( 'trashed', array( 'restore' ) ), array( $trashed['status'], self::possible( $trashed ) ) );
		$paused = $this->move( $trashed, 'restored' );

		$repaired = $this->post(
			'/cable/rollback',
			array(
				'lockVersion'      => $paused['lockVersion'],
				'expectedRevision' => 8,
				'toRevision'       => 7,
			)
		);
		$this->assertSame( array( 9, array( 'draft' ) ), array( $repaired['publishedRevision'], $repaired['damaged'] ) );
		$this->assertSame( array(), $this->save( $repaired, DefinitionStore::fixture( 'cable@7' ) )['damaged'] );
	}

	/** The report itself has tests of its own. */
	public function test_the_effects_of_a_change_are_told_before_it_is_made(): void {
		$this->act_as( 'manager' );
		$this->two_revisions( 'cable' );
		$before = $this->entries();

		$pause = $this->post( '/cable/impact', array( 'change' => 'pause' ) );
		$this->assertSame( array( 100, 'removed' ), array( $pause['rows'][0]['productId'], $pause['rows'][0]['change'] ) );
		$price = array_values( array_filter( $pause['rows'][0]['prices'], static fn( array $price ): bool => null !== $price['before'] ) )[0];
		$this->assertSame( array( html_entity_decode( wp_strip_all_tags( wc_price( $price['before'] / 100 ) ) ), null ), array( $price['beforeText'], $price['afterText'] ) );

		$this->assertSame(
			'kept',
			$this->post(
				'/cable/impact',
				array(
					'change'   => 'rollback',
					'revision' => 7,
				)
			)['rows'][0]['change']
		);
		$this->assertSame(
			'cwchoice_invalid_reference',
			$this->post(
				'/cable/impact',
				array(
					'change'   => 'rollback',
					'revision' => 3,
				),
				422
			)['code']
		);
		$this->assertStringContainsString(
			'report',
			$this->post(
				'/cable/impact',
				array(
					'change' => 'pause',
					'basis'  => 'old',
				),
				409
			)['message']
		);
		$this->assertSame( $before, $this->entries() );
	}

	/** One with two revisions, 7 and 8, of which the later one is published. */
	private function two_revisions( string $key ): string {
		$stored = DefinitionStore::publish( 'cable@7', array( 'id' => $key ) );
		$draft  = DefinitionStore::open()->save_draft(
			$key,
			$stored->lock_version,
			$stored->title,
			DefinitionStore::fixture(
				'cable@7',
				array(
					'id'        => $key,
					'placement' => 'manual',
				)
			)
		);

		return DefinitionStore::open()->publish( $key, $draft->lock_version, 7 )->key;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function body( string $name, string $key ): array {
		$stored   = DefinitionStore::open()->find( $key );
		$document = $stored instanceof StoredDefinition ? $stored->draft : '';
		$lock     = array( 'lockVersion' => $stored?->lock_version );

		return match ( $name ) {
			'create'   => array(
				'title'    => 'New',
				'document' => DefinitionStore::fixture( 'cable@7', array( 'id' => 'new' ) ),
			),
			'save'     => $lock + array(
				'title'    => 'New',
				'document' => $document,
			),
			'clone'    => array( 'title' => 'Copy' ),
			'status'   => $lock + array( 'to' => 'paused' ),
			'validate' => array( 'document' => $document ),
			'impact'   => array( 'change' => 'pause' ),
			'publish'  => $lock + array( 'expectedRevision' => 8 ),
			'rollback' => $lock + array(
				'expectedRevision' => 8,
				'toRevision'       => 7,
			),
			default    => array(
				'document' => $document,
				'hostId'   => 100,
			),
		};
	}

	/**
	 * @param array<string, mixed> $body
	 * @return array<string, mixed>
	 */
	private function post( string $path, array $body, int $status = 200 ): array {
		return $this->answer( $this->rest( 'POST', self::BASE . $path, $body ), $status );
	}

	/**
	 * @param array<string, mixed> $seen
	 * @return array<string, mixed>
	 */
	private function save( array $seen, string $document, int $status = 200 ): array {
		return $this->answer(
			$this->rest(
				'PUT',
				self::BASE . "/{$seen['key']}",
				array(
					'lockVersion' => $seen['lockVersion'],
					'title'       => $seen['title'],
					'document'    => $document,
				)
			),
			$status
		);
	}

	/**
	 * @param array<string, mixed> $seen
	 * @return array<string, mixed>
	 */
	private function publish( array $seen ): array {
		return $this->post(
			"/{$seen['key']}/publish",
			array(
				'lockVersion'      => $seen['lockVersion'],
				'expectedRevision' => $seen['publishedRevision'],
			)
		);
	}

	/**
	 * @param array<string, mixed> $seen
	 * @return array<string, mixed>
	 */
	private function move( array $seen, string $to, int $status = 200 ): array {
		return $this->post(
			"/{$seen['key']}/status",
			array(
				'lockVersion' => $seen['lockVersion'],
				'to'          => $to,
			),
			$status
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private function definition( string $key ): array {
		return $this->answer( $this->rest( 'GET', self::BASE . "/$key" ), 200 );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function answer( WP_REST_Response $response, int $status ): array {
		$this->assertSame( $status, $response->get_status(), (string) wp_json_encode( $response->get_data() ) );

		return $response->get_data();
	}

	/**
	 * @param array<string, mixed> $definition
	 * @return list<string>
	 */
	private static function possible( array $definition ): array {
		return array_keys( array_filter( $definition['can'] ) );
	}

	/**
	 * @return array<mixed>
	 */
	private function entries(): array {
		return array_map( static fn( string $table ): array => DefinitionStore::database()->rows( 'SELECT * FROM %i', Database::table( $table ) ), array( 'definitions', 'revisions', 'refs', 'scopes' ) );
	}
}
