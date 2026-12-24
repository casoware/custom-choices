<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\InUse;
use Casoware\CustomChoices\Storage\Reference;
use Casoware\CustomChoices\Storage\ReferenceKind;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\Revisions;
use Casoware\CustomChoices\Storage\StorageFailure;
use Casoware\CustomChoices\Storage\StoredRevision;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;

final class DefinitionsTest extends StoreTestCase {
	private Definitions $definitions;

	private Revisions $revisions;

	protected function setUp(): void {
		parent::setUp();
		$this->definitions = DefinitionStore::open();
		$this->revisions   = new Revisions( DefinitionStore::database() );
	}

	public function test_publish_and_rollback_add_revisions_and_move_the_pointer(): void {
		wp_set_current_user( (int) username_exists( 'manager' ) );
		$this->fix_clock( '2026-05-01 10:00:00 UTC' );
		$draft = $this->definitions->create( 'Kabel ⚡ "lang"', DefinitionStore::fixture( 'cable@7' ) );

		$this->assertSame( array( 'cable', 'Kabel ⚡ "lang"', 'fields', DefinitionStatus::Draft, null, 1, get_current_user_id() ), array( $draft->key, $draft->title, $draft->preset, $draft->status, $draft->published_revision, $draft->lock_version, $draft->owner ) );
		$this->assertSame( '2026-05-01T10:00:00+00:00', $draft->created_at->format( DATE_ATOM ) );

		$first = $this->definitions->publish( 'cable', 1, null );
		$this->assertSame( array( DefinitionStatus::Published, 7, 2 ), array( $first->status, $first->published_revision, $first->lock_version ) );

		$this->fix_clock( '2026-05-02 10:00:00 UTC' );
		$changed = DefinitionStore::fixture(
			'cable@7',
			array(
				'priority' => 5,
				'rules'    => array(),
				'targets'  => (object) array(
					'include' => array( (object) array( 'category' => 15 ) ),
					'exclude' => array( (object) array( 'productId' => 850 ) ),
				),
			)
		);
		$saved   = $this->definitions->save_draft( 'cable', 2, 'Cable', $changed );
		$this->assertSame( array( 'Cable', 0, 7, 3 ), array( $saved->title, $saved->priority, $saved->published_revision, $saved->lock_version ), 'A draft changes nothing that is in force.' );

		$second = $this->definitions->publish( 'cable', 3, 7 );
		$this->assertSame( array( 8, 5, 4 ), array( $second->published_revision, $second->priority, $second->lock_version ) );

		$third = $this->definitions->rollback( 'cable', 4, 8, 7 );
		$this->assertSame( array( 9, 0, 5, $changed ), array( $third->published_revision, $third->priority, $third->lock_version, $third->draft ) );

		$this->assertSame( DefinitionStore::fixture( 'cable@7' ), $this->revisions->get( $draft->id, 7 )?->canonical_json() );
		$this->assertSame( DefinitionStore::fixture( 'cable@7', array( 'revision' => 9 ) ), $this->revisions->get( $draft->id, 9 )?->canonical_json() );
		$this->assertSame( 'cable@8', $this->revisions->get( $draft->id, 8 )?->key() );
		$this->assertNull( $this->revisions->get( $draft->id, 10 ) );

		$history = $this->revisions->history( $draft->id );
		$this->assertSame( array( 9, 8, 7 ), array_map( static fn( StoredRevision $revision ): int => $revision->revision, $history ) );
		$this->assertSame( array( get_current_user_id(), 1, Definition::from_json( DefinitionStore::fixture( 'cable@7' ) )->content_hash(), '2026-05-01 10:00' ), array( $history[2]->author, $history[2]->schema_version, $history[2]->content_hash, $history[2]->created_at->format( 'Y-m-d H:i' ) ) );
	}

	public function test_a_change_that_builds_on_an_old_state_is_refused(): void {
		$this->definitions->create( 'Cable', DefinitionStore::fixture( 'cable@7' ) );
		$this->definitions->publish( 'cable', 1, null );
		$before = $this->definitions->find( 'cable' );
		$json   = DefinitionStore::fixture( 'cable@7' );

		foreach ( array(
			fn() => $this->definitions->save_draft( 'cable', 1, 'Late', $json ),
			fn() => $this->definitions->publish( 'cable', 1, 7 ),
			fn() => $this->definitions->publish( 'cable', 2, null ),
			fn() => $this->definitions->publish( 'cable', 2, 6 ),
			fn() => $this->definitions->rollback( 'cable', 2, 6, 7 ),
			fn() => $this->definitions->pause( 'cable', 1 ),
			fn() => $this->definitions->resume( 'cable', 2 ),
			fn() => $this->definitions->restore( 'cable', 2 ),
			fn() => $this->definitions->trash( 'cable', 1 ),
			fn() => $this->definitions->publish( 'missing', 1, null ),
		) as $change ) {
			$this->assert_refused( IssueCode::StaleRevision, $change );
		}

		$this->assert_refused( IssueCode::DuplicateKey, fn() => $this->definitions->create( 'Again', $json ) );
		$this->assert_refused( IssueCode::InvalidReference, fn() => $this->definitions->rollback( 'cable', 2, 7, 3 ) );
		$this->assertEquals( $before, $this->definitions->find( 'cable' ) );
		$this->assertCount( 1, $this->revisions->history( $before->id ) );
	}

	public function test_an_unfinished_draft_is_kept_but_not_published(): void {
		$draft  = '{ "id": "d_unfinished01", "nodes": [], "note": "Größe 📐", "price": 1.5 }';
		$stored = $this->definitions->create( '', $draft );
		$this->assertSame( array( $draft, '', 0 ), array( $stored->draft, $stored->preset, $stored->priority ) );

		$this->assert_invalid( fn() => $this->definitions->publish( 'd_unfinished01', 1, null ) );
		$this->assert_invalid( fn() => $this->definitions->save_draft( 'd_unfinished01', 1, '', '{"id": "other"}' ) );
		$this->assert_invalid( fn() => $this->definitions->create( '', '{"id": "1st"}' ) );
		$this->assert_invalid( fn() => $this->definitions->create( '', '[]' ) );
		$this->assert_invalid( fn() => $this->definitions->create( str_repeat( 'ä', 201 ), '{"id": "long"}' ) );
		$this->assertSame( str_repeat( 'ä', 200 ), $this->definitions->create( str_repeat( 'ä', 200 ), '{"id": "long"}' )->title );

		// Readable, but two nodes share an ID.
		$nodes = json_decode( DefinitionStore::fixture( 'lamp@1' ) )->nodes;
		$this->definitions->create( 'Lamp', DefinitionStore::fixture( 'lamp@1', array( 'nodes' => array( $nodes[0], $nodes[0] ) ) ) );
		$this->assert_invalid( fn() => $this->definitions->publish( 'lamp', 1, null ), IssueCode::IdCollision );
		$this->assertNull( $this->definitions->find( 'lamp' )?->published_revision );
	}

	public function test_a_revision_is_never_changed_or_deleted(): void {
		$statements = array();
		add_filter(
			'query',
			static function ( string $query ) use ( &$statements ): string {
				if ( str_contains( $query, Database::table( 'revisions' ) ) && ! preg_match( '/^\s*(?:SELECT|SHOW|INSERT INTO)\b/i', $query ) ) {
					$statements[] = $query;
				}

				return $query;
			}
		);

		$id = DefinitionStore::publish( 'mat@1' )->id;
		$this->definitions->publish( 'mat', 2, 1 );
		$this->definitions->rollback( 'mat', 3, 2, 1 );
		$this->definitions->pause( 'mat', 4 );
		$this->definitions->trash( 'mat', 5 );
		$this->definitions->restore( 'mat', 6 );
		do_action( 'cwchoice_cleanup' );

		// The pointer update only reads the revisions, to be sure that the new one exists.
		$this->assertSame( array(), array_filter( $statements, static fn( string $query ): bool => 1 !== preg_match( '/^UPDATE `\w+_definitions`/', $query ) ) );
		$this->assertCount( 3, $this->revisions->history( $id ) );

		$revision = $this->revisions->get( $id, 1 );
		$GLOBALS['wpdb']->suppress_errors();

		try {
			$this->revisions->add( $id, $revision );
			$this->fail( 'A second row for one revision was accepted.' );
		} catch ( StorageFailure ) {
			$this->assertEquals( $revision, $this->revisions->get( $id, 1 ) );
		}

		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET document = REPLACE( document, '400', '100' ) WHERE revision = 1", Database::table( 'revisions' ) ) );
		$this->expectException( StorageFailure::class );
		$this->revisions->get( $id, 1 );
	}

	public function test_the_index_is_complete_before_the_pointer_moves(): void {
		$indexed = null;
		add_filter(
			'query',
			static function ( string $query ) use ( &$indexed ): string {
				if ( str_contains( $query, 'published_revision = ' ) && str_starts_with( $query, 'UPDATE' ) ) {
					$indexed = (int) DefinitionStore::database()->value( 'SELECT COUNT(*) FROM %i', Database::table( 'refs' ) );
				}

				return $query;
			}
		);

		DefinitionStore::publish( 'kit@2' );
		$this->assertSame( 8, $indexed, 'The host, three products, two variations and their attribute, which stands twice.' );
		$this->assertSame( array( 'nodes/0/source/products/0', 'nodes/1/source/products/0' ), $this->occurrences( ReferenceKind::Product, 200 ) );
		$this->assertSame( array( 'nodes/0/source/products/0' ), $this->occurrences( ReferenceKind::Variation, 201 ) );
		$this->assertSame( array( 'nodes/0/source/products/0', 'nodes/1/source/products/0' ), $this->occurrences( ReferenceKind::Attribute, wc_attribute_taxonomy_id_by_name( 'pa_end' ) ) );

		$targets = (object) array(
			'include' => array( (object) array( 'category' => 15 ), (object) array( 'tag' => 16 ) ),
			'exclude' => array( (object) array( 'productId' => 400 ) ),
		);
		$this->definitions->save_draft( 'kit', 2, 'Kit', DefinitionStore::fixture( 'kit@2', array( 'targets' => $targets ) ) );
		$this->assertSame( array( 'targets/include/0' ), $this->occurrences( ReferenceKind::Product, 400 ), 'A draft is not indexed.' );

		$this->definitions->publish( 'kit', 3, 2 );
		$this->assertSame( array( 'targets/exclude/0' ), $this->occurrences( ReferenceKind::Product, 400 ) );
		$this->assertSame( array( 'targets/include/0' ), $this->occurrences( ReferenceKind::Category, 15 ) );
		$this->assertSame( array( 'targets/include/1' ), $this->occurrences( ReferenceKind::Tag, 16 ) );
		$this->assertSame( '10', DefinitionStore::database()->value( 'SELECT COUNT(*) FROM %i', Database::table( 'refs' ) ), 'The index of the revision before is gone.' );
	}

	public function test_a_publish_that_fails_halfway_leaves_no_trace(): void {
		$before = DefinitionStore::publish( 'kit@2' );
		$break  = static fn( string $query ): string => str_starts_with( $query, 'INSERT INTO `' . Database::table( 'refs' ) ) ? 'INSERT INTO nowhere VALUES (1)' : $query;
		$GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', $break );

		try {
			$this->definitions->publish( 'kit', 2, 2 );
			$this->fail( 'The missing index was not noticed.' );
		} catch ( StorageFailure ) {
			remove_filter( 'query', $break );
		}

		$this->assertEquals( $before, $this->definitions->find( 'kit' ) );
		$this->assertCount( 1, $this->revisions->history( $before->id ) );
		$this->assertSame( 3, $this->definitions->publish( 'kit', 2, 2 )->published_revision );
	}

	public function test_only_an_unused_definition_goes_to_the_trash(): void {
		DefinitionStore::publish( 'cable@7' );
		$this->assertSame( 100, $this->user_of( 'cable', 2 ) );

		$this->definitions->pause( 'cable', 2 );
		$this->open_cart( 'xcable@7+cable_@7+lamp@1' );
		$this->open_cart( 'cable@7', -10 );
		$this->definitions->trash( 'cable', 3 );
		$this->assertSame( array( DefinitionStatus::Paused, 7 ), array( $this->definitions->restore( 'cable', 4 )->status, $this->definitions->find( 'cable' )?->published_revision ) );

		$this->open_cart( 'lamp@1+cable@6' );
		$this->assertNull( $this->user_of( 'cable', 5 ) );
		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->prefix}woocommerce_sessions" );
		$this->assertSame( DefinitionStatus::Trashed, $this->definitions->trash( 'cable', 5 )->status );

		$this->definitions->create( 'Lamp', DefinitionStore::fixture( 'lamp@1' ) );
		$this->definitions->trash( 'lamp', 1 );
		$this->assertSame( DefinitionStatus::Draft, $this->definitions->restore( 'lamp', 2 )->status );
	}

	/**
	 * A damaged revision says nothing any more, but the rules for the trash are the same: not from under a published
	 * product, and not out of an open cart.
	 *
	 * @param string ...$damages Statements about the revisions and the index.
	 */
	#[DataProvider( 'damages' )]
	public function test_a_damaged_definition_can_go_to_the_trash( string ...$damages ): void {
		DefinitionStore::publish( 'cable@7' );
		DefinitionStore::publish( 'mat@1' );

		foreach ( $damages as $damage ) {
			$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( $damage, Database::table( str_contains( $damage, 'scope' ) ? 'scopes' : 'revisions' ) ) ); // phpcs:ignore WordPress.DB.PreparedSQL -- Of the provider.
		}

		$this->assertIsInt( $this->user_of( 'cable', 2 ), 'It stops the sale of its hosts, and would not in the trash.' );
		$this->definitions->pause( 'cable', 2 );
		$this->open_cart( 'cable@7' );
		$this->assertNull( $this->user_of( 'cable', 3 ) );

		$GLOBALS['wpdb']->query( "DELETE FROM {$GLOBALS['wpdb']->prefix}woocommerce_sessions" );
		$this->assertSame( DefinitionStatus::Trashed, $this->definitions->trash( 'cable', 3 )->status );
		$this->assertSame( DefinitionStatus::Paused, $this->definitions->restore( 'cable', 4 )->status );
	}

	/**
	 * @return array<string, list<string>>
	 */
	public static function damages(): array {
		$text  = "UPDATE %i SET document = REPLACE( document, 'length', 'height' )";
		$index = 'UPDATE %i SET scope = CONCAT( scope, " " )';

		return array(
			'another text'              => array( $text ),
			'another text, no index'    => array( $text, $index ),
			'half a text'               => array( 'UPDATE %i SET document = LEFT( document, 20 )' ),
			'half a text, no index'     => array( 'UPDATE %i SET document = LEFT( document, 20 )', $index ),
			'the revision is not there' => array( 'DELETE FROM %i' ),
		);
	}

	/** Its hosts are known without the document, so nothing has to be paused that nobody can buy. */
	public function test_a_damaged_definition_without_a_published_product_needs_no_pause(): void {
		DefinitionStore::publish( 'cable@7' );
		wp_update_post(
			array(
				'ID'          => 100,
				'post_status' => 'draft',
			)
		);
		$GLOBALS['wpdb']->query( $GLOBALS['wpdb']->prepare( "UPDATE %i SET document = REPLACE( document, 'length', 'height' )", Database::table( 'revisions' ) ) );

		$this->assertSame( DefinitionStatus::Trashed, $this->definitions->trash( 'cable', 2 )->status );
	}

	public function test_a_cart_is_found_in_any_page_of_sessions(): void {
		$definition = DefinitionStore::publish( 'mat@1' );
		$this->definitions->pause( 'mat', $definition->lock_version );

		foreach ( range( 1, 3 ) as $page ) {
			$rows = implode( ',', array_map( static fn( int $row ): string => sprintf( "('filler-%d-%d','a:0:{}',%d)", $page, $row, time() + 1000 ), range( 1, 700 ) ) );
			$GLOBALS['wpdb']->query( "INSERT INTO {$GLOBALS['wpdb']->prefix}woocommerce_sessions (session_key, session_value, session_expiry) VALUES $rows" ); // phpcs:ignore WordPress.DB.PreparedSQL -- Numbers.
		}

		$this->open_cart( 'mat@1' );
		$this->assertNull( $this->user_of( 'mat', 3 ) );
	}

	public function test_every_kind_of_target_finds_its_published_hosts(): void {
		$category = wp_insert_term( 'Parent', 'product_cat' )['term_id'];
		$child    = wp_insert_term( 'Child', 'product_cat', array( 'parent' => $category ) )['term_id'];
		$tag      = wp_insert_term( 'Tagged', 'product_tag' )['term_id'];
		wp_set_object_terms( 300, $child, 'product_cat' );
		$this->definitions->create( 'Mat', DefinitionStore::fixture( 'mat@1' ) );
		$lock = 1;

		foreach ( array(
			array( array( 'category' => $category ), 300 ),
			array( array( 'tag' => $tag ), null ),
			array( array( 'variationId' => 101 ), 101 ),
			array( array( 'productId' => 300, 'category' => $category ), 300 ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			array( array( 'productId' => 850, 'category' => $category ), null ), // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing
			array( array( 'productType' => 'grouped' ), null ),
		) as list( $target, $host ) ) {
			$targets = (object) array(
				'include' => array( (object) $target ),
				'exclude' => array(),
			);
			$this->definitions->save_draft( 'mat', $lock++, 'Mat', DefinitionStore::fixture( 'mat@1', array( 'targets' => $targets ) ) );
			$lock = $this->definitions->publish( 'mat', $lock, $this->definitions->find( 'mat' )?->published_revision )->lock_version;

			if ( null === $host ) {
				$this->definitions->trash( 'mat', $lock );
				$this->definitions->restore( 'mat', $lock + 1 );
				$lock += 2;
			} else {
				$this->assertSame( $host, $this->user_of( 'mat', $lock ) );
			}
		}
	}

	/** What keeps the definition out of the trash: a product, or null for a cart. */
	private function user_of( string $key, int $lock_version ): ?int {
		try {
			$this->definitions->trash( $key, $lock_version );
		} catch ( InUse $refused ) {
			return $refused->host_id;
		}

		$this->fail( "$key went to the trash." );
	}

	/** A session whose cart row holds a selection, stored by WooCommerce's own rules. */
	private function open_cart( string $revisions, int $seconds = 1000 ): void {
		$cart = array( 'abc' => array( 'cwchoice' => array( 'selection' => array( 'definitionRevision' => $revisions ) ) ) );
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->prefix . 'woocommerce_sessions',
			array(
				'session_key'    => 't_' . bin2hex( random_bytes( 15 ) ),
				'session_value'  => maybe_serialize( array( 'cart' => maybe_serialize( $cart ) ) ),
				'session_expiry' => time() + $seconds,
			)
		);
	}

	/**
	 * @return list<string>
	 */
	private function occurrences( ReferenceKind $kind, int $id ): array {
		return array_map( static fn( Reference $reference ): string => $reference->occurrence, ( new References( DefinitionStore::database() ) )->to( $kind, $id ) );
	}

	private function assert_refused( IssueCode $code, Closure $change ): void {
		try {
			$change();
		} catch ( Refused $refused ) {
			$this->assertSame( $code, $refused->error );
			return;
		}

		$this->fail( 'The change was accepted.' );
	}

	private function assert_invalid( Closure $change, ?IssueCode $code = null ): void {
		try {
			$change();
		} catch ( InvalidInput $invalid ) {
			$this->assertSame( $code ?? $invalid->issues[0]->error, $invalid->issues[0]->error );
			return;
		}

		$this->fail( 'The input was accepted.' );
	}
}
