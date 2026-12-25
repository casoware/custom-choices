<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Catalog\Targets;
use Casoware\CustomChoices\Catalog\UnclearHost;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\Maintenance;
use Casoware\CustomChoices\Storage\InForce;
use Casoware\CustomChoices\Storage\Leases;
use Casoware\CustomChoices\Storage\Migrator;
use Casoware\CustomChoices\Storage\References;
use Casoware\CustomChoices\Storage\Repair;
use Casoware\CustomChoices\Storage\Schema;
use Casoware\CustomChoices\Storage\ReferencesReport;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Which definitions a purchase meets, whatever the index says. The definition "cable" asks for a length, so no product
 * that it reaches can be bought on its own; everything else sells as usual.
 */
final class TargetsTest extends StoreTestCase {
	public function test_every_kind_of_target_reaches_a_purchase(): void {
		$parent = wp_insert_term( 'Parent', 'product_cat' )['term_id'];
		$middle = wp_insert_term( 'Middle', 'product_cat', array( 'parent' => $parent ) )['term_id'];
		$child  = wp_insert_term( 'Child', 'product_cat', array( 'parent' => $middle ) )['term_id'];
		$tag    = wp_insert_term( 'Tagged', 'product_tag' )['term_id'];
		wp_set_object_terms( 300, $child, 'product_cat' );
		wp_set_object_terms( 810, $middle, 'product_cat' );
		wp_set_object_terms( 850, $tag, 'product_tag' );
		$stored = $this->require_length( array( array( 'productId' => 300 ) ) );

		foreach ( array(
			array( array( array( 'productId' => 300 ) ), array(), array( 300 ) ),
			array( array( array( 'category' => $parent ) ), array(), array( 300, 810 ) ),
			array( array( array( 'category' => $child ) ), array(), array( 300 ) ),
			array( array( array( 'category' => $parent ) ), array( array( 'category' => $child ) ), array( 810 ) ),
			array( array( array( 'tag' => $tag ) ), array(), array( 850 ) ),
			array( array( array( 'productType' => 'simple' ) ), array(), array( 300, 810, 850 ) ),
			array( array( array( 'productType' => 'variable' ) ), array(), array() ),
			array( array( array( 'all' => true ) ), array( array( 'productId' => 850 ) ), array( 300, 810 ) ),
			array( array( array( 'all' => true ) ), array( array( 'productType' => 'simple' ) ), array() ),
		) as list( $include, $exclude, $expected ) ) {
			$stored = $this->retarget( $stored, $include, $exclude );
			$this->assertSame( $expected, $this->refused( 300, 810, 850 ), (string) wp_json_encode( array( $include, $exclude ) ) );
		}

		// A product that comes to the category later needs nobody to do anything.
		$this->retarget( $stored, array( array( 'category' => $parent ) ) );
		$this->assertSame( array( 300, 810 ), $this->refused( 300, 810, 850 ) );
		wp_set_object_terms( 850, $child, 'product_cat' );
		wp_set_object_terms( 810, array(), 'product_cat' );
		$this->assertSame( array( 300, 850 ), $this->refused( 300, 810, 850 ) );
	}

	/**
	 * @return array<string, array{Closure(): void}>
	 */
	public static function broken_indexes(): array {
		$set = static fn( string $assignments, string $where = '1 = 1' ): Closure => static fn() => $GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'scopes' ) . "` SET $assignments WHERE $where" ); // phpcs:ignore WordPress.DB.PreparedSQL -- Written here.

		return array(
			'complete'                             => array( static fn() => null ),
			'empty'                                => array( static fn() => $GLOBALS['wpdb']->query( 'DELETE FROM `' . Database::table( 'scopes' ) . '`' ) ), // phpcs:ignore WordPress.DB.PreparedSQL
			'no references either'                 => array(
				static function (): void {
					$GLOBALS['wpdb']->query( 'DELETE FROM `' . Database::table( 'refs' ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL
					$GLOBALS['wpdb']->query( 'DELETE FROM `' . Database::table( 'scopes' ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL
				},
			),
			'of an older revision'                 => array( $set( "revision = revision - 1, product_id = 850, checksum = MD5( CONCAT_WS( '|', definition_id, revision, content_hash, product_id, scope ) )" ) ),
			'of another document'                  => array( $set( "content_hash = REPEAT( 'a', 64 ), product_id = 850, checksum = MD5( CONCAT_WS( '|', definition_id, revision, content_hash, product_id, scope ) )" ) ),
			'changed by hand: another product'     => array( $set( 'product_id = 850' ) ),
			'changed by hand: another scope'       => array( $set( "scope = REPLACE( scope, '300', '850' )" ) ),
			'changed by hand: not JSON'            => array( $set( "scope = '{'" ) ),
			'entries of two definitions exchanged' => array(
				static function () use ( $set ): void {
					$ids = array_column( DefinitionStore::database()->rows( 'SELECT id FROM %i ORDER BY id', Database::table( 'definitions' ) ), 'id' );
					$set( 'definition_id = 999999999', "definition_id = {$ids[0]}" )();
					$set( "definition_id = {$ids[0]}", "definition_id = {$ids[1]}" )();
					$set( "definition_id = {$ids[1]}", 'definition_id = 999999999' )();
				},
			),
		);
	}

	#[DataProvider( 'broken_indexes' )]
	public function test_a_wrong_index_never_lets_a_purchase_skip_a_definition( Closure $damage ): void {
		$this->require_length( array( array( 'productId' => 300 ) ) );
		DefinitionStore::publish( 'mat@1', array( 'targets' => self::targets( array( array( 'productId' => 300 ), array( 'tag' => 1 ) ) ) ) );
		$damage();

		$this->assertSame( array( 300 ), $this->refused( 300, 810, 850 ) );
		$this->assertSame( array( 'cable', 'mat' ), $this->found( 300 ) );
		$this->assertSame( array(), $this->found( 850 ) );
	}

	/** While an update is under way, the table can be missing. */
	public function test_a_missing_index_is_no_reason_to_sell_or_to_refuse(): void {
		$this->require_length( array( array( 'productId' => 300 ) ) );
		$GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', static fn( string $query ): string => str_replace( Database::table( 'scopes' ), 'nowhere', $query ) );

		$this->assertSame( array( 300 ), $this->refused( 300, 810, 850 ) );
		$this->assertSame( array( 'cable' ), $this->found( 300 ) );
	}

	/** Tables that are gone, that came back empty, and the way out. Each time only the product with choices waits for it. */
	public function test_lost_tables_close_only_products_with_a_definition_in_force(): void {
		$seen  = array();
		$watch = static function ( string $query ) use ( &$seen ): string {
			$seen[] = $query;
			return $query;
		};
		add_filter( 'query', $watch );
		$this->assertSame( array(), $this->refused( 300, 810, 850 ) );
		remove_filter( 'query', $watch );
		$this->assertSame( array(), preg_grep( '/' . Database::table( '(' . implode( '|', Schema::TABLES ) . ')' ) . '/', $seen ), 'Nothing was ever published, so nobody asks the tables.' );

		$this->require_length( array( array( 'productId' => 300 ) ) );
		$break = static fn( string $query ): string => str_replace( Database::table( 'definitions' ), 'nowhere', $query );
		$GLOBALS['wpdb']->suppress_errors();
		add_filter( 'query', $break );
		$this->assertSame( array( 300 ), $this->refused( 300, 810, 850 ) );
		remove_filter( 'query', $break );

		foreach ( Schema::CONTENT as $table ) {
			DefinitionStore::database()->run( 'DELETE FROM %i', Database::table( $table ) );
		}

		$this->assertSame( array( 300 ), $this->refused( 300, 810, 850 ), 'Empty, before anybody has noticed.' );
		$repair = new Repair( DefinitionStore::database(), new Migrator( DefinitionStore::database(), new Leases() ) );
		$repair->look();
		$this->assertSame( array( 'cable' ), array_keys( $repair->lost() ) );
		DefinitionStore::publish( 'mat@1' );
		$this->assertSame( array( 300 ), $this->refused( 300, 810, 850 ), 'Another definition does not hide the loss.' );

		$repair->give_up( static fn() => null );
		$this->assertSame( array( array(), false ), array( $this->refused( 300, 810, 850 ), Repair::is_needed() ) );
	}

	/**
	 * @return array<string, array{string, bool, list<int>}>
	 */
	public static function damaged_documents(): array {
		$other = "document = REPLACE( document, 'Length', 'Laenge' )";

		return array(
			'other text'                      => array( $other, true, array( 300 ) ),
			'other text, no index'            => array( $other, false, array( 300 ) ),
			'other targets'                   => array( "document = REPLACE( document, '\"productId\":300}]', '\"productId\":850}]' )", true, array( 300 ) ),
			'cut off'                         => array( 'document = LEFT( document, 40 )', true, array( 300 ) ),
			'cut off, no index: nobody knows' => array( 'document = LEFT( document, 40 )', false, array( 300, 810, 850 ) ),
			'no longer the hash of the index' => array( "$other, content_hash = REPEAT( 'a', 64 )", true, array( 300 ) ),
		);
	}

	/**
	 * @param list<int> $expected
	 */
	#[DataProvider( 'damaged_documents' )]
	public function test_a_damaged_revision_stops_its_own_hosts_only( string $damage, bool $has_index, array $expected ): void {
		$this->require_length( array( array( 'productId' => 300 ) ) );

		if ( ! $has_index ) {
			$GLOBALS['wpdb']->query( 'DELETE FROM `' . Database::table( 'scopes' ) . '`' ); // phpcs:ignore WordPress.DB.PreparedSQL
			( new InForce( DefinitionStore::database() ) )->delete( 'cable' );
		}

		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'revisions' ) . "` SET $damage" ); // phpcs:ignore WordPress.DB.PreparedSQL -- Written above.
		$this->assertSame( 1, $GLOBALS['wpdb']->rows_affected );

		$this->assertSame( $expected, $this->refused( 300, 810, 850 ) );
		$this->assertFalse( WC()->cart->add_to_cart( 300 ) );
		$this->assertSame( array( 'This product is not for sale.' ), array_column( wc_get_notices( 'error' ), 'notice' ) );
		wc_clear_notices();

		// The form says it too, and the price of a configuration is not given.
		$form = LiveCart::quotes()->form( 300 );
		$this->assertSame( array( null, array( array( 'product_unavailable', 'host' ) ) ), array( $form->plan, self::codes( $form->issues ) ) );
		$this->assertSame( array(), ( new Targets( DefinitionStore::database() ) )->around( 300, array() ) );

		try {
			$this->found( 300 );
			$this->fail( 'A damaged definition was left out.' );
		} catch ( UnclearHost $refusal ) {
			$this->assertSame( 'Revision 7 of the definition cable is damaged, and it applies to product 300. Publish it again or roll it back.', $refusal->getMessage() );
		}
	}

	public function test_publishing_again_repairs_a_damaged_definition(): void {
		// Not for its own adapter: a product with required choices cannot be a part.
		$stored = $this->require_length( array( array( 'productId' => 850 ) ) );
		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'revisions' ) . '` SET document = LEFT( document, 40 )' ); // phpcs:ignore WordPress.DB.PreparedSQL

		$this->assertSame( 8, $this->publisher()->publish( 'cable', $stored->lock_version, 7 )->published_revision );
		$this->assertSame( array( 'cable' ), $this->found( 850 ) );
	}

	public function test_a_damaged_definition_and_the_one_that_replaces_it(): void {
		$this->require_length( array( array( 'all' => true ) ) );
		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'revisions' ) . '` SET document = LEFT( document, 40 )' ); // phpcs:ignore WordPress.DB.PreparedSQL
		DefinitionStore::publish(
			'mat@1',
			array(
				'replaces' => 'cable',
				'targets'  => self::targets( array( array( 'productId' => 850 ) ) ),
			)
		);

		$this->assertSame( array( 300, 810 ), $this->refused( 300, 810, 850 ), 'Nobody needs the damaged document for product 850.' );
	}

	public function test_the_index_is_compared_and_built_again_in_parts(): void {
		$index = new References( DefinitionStore::database() );
		$this->require_length( array( array( 'productId' => 300 ) ) );

		foreach ( range( 1, 120 ) as $number ) {
			DefinitionStore::publish(
				'mat@1',
				array(
					'id'      => "mat-$number",
					'targets' => self::targets( array( array( 'productId' => 5000 + $number ) ) ),
				)
			);
		}

		$this->assertSame( array( array(), array(), 2 ), self::report( $index->check( ... ) ) );
		$GLOBALS['wpdb']->query( 'DELETE FROM `' . Database::table( 'refs' ) . '` WHERE object_id IN (5002, 5003)' ); // phpcs:ignore WordPress.DB.PreparedSQL
		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'scopes' ) . "` SET scope = '{}' WHERE product_id = 5110" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'revisions' ) . "` SET document = '{}' WHERE document LIKE '%5120%'" ); // phpcs:ignore WordPress.DB.PreparedSQL
		$entries = $this->entries();

		$this->assertSame( array( array( 'mat-2', 'mat-3', 'mat-110' ), array( 'mat-120' ), 2 ), self::report( $index->check( ... ) ) );
		$this->assertSame( $entries, $this->entries(), 'A check changes nothing.' );

		// The daily job does the same in the background and tells the merchant.
		do_action( 'cwchoice_cleanup' );
		$this->assertGreaterThanOrEqual( 2, $this->run_index() );
		$this->assertSame( array( array(), array( 'mat-120' ), 2 ), self::report( $index->check( ... ) ) );
		$this->assertSame( 5120, $index->in_force( 5120 )[0]->only_product(), 'What was known about the damaged one is kept.' );
		$this->assertSame( array(), $index->in_force( 850 ) );
	}

	public function test_a_definition_that_cannot_live_with_another_is_not_published(): void {
		$publisher = $this->publisher();
		$open      = DefinitionStore::open();
		$create    = static fn( string $id, array $changes ): StoredDefinition => $open->create( $id, DefinitionStore::fixture( 'mat@1', array( 'id' => $id ) + $changes ) );
		$other     = array( json_decode( '{"id":"other","kind":"field","type":"text","label":"Other"}' ) );

		$create( 'wide', array( 'targets' => self::targets( array( array( 'all' => true ) ) ) ) );
		$this->assertSame( 1, $publisher->publish( 'wide', 1, null )->published_revision );

		// Both have a node with the ID "mounting".
		$create( 'same', array( 'targets' => self::targets( array( array( 'productId' => 850 ) ) ) ) );
		$this->assert_conflicts( array( array( 'id_collision', 'wide/nodes/0/id' ), array( 'id_collision', 'wide/nodes/0/options/0/bindings/0/role' ) ), static fn() => $publisher->publish( 'same', 1, null ) );

		// It may when it comes in its place.
		$open->save_draft( 'same', 1, 'same', DefinitionStore::fixture( 'mat@1', array( 'id' => 'same', 'replaces' => 'wide', 'targets' => self::targets( array( array( 'productId' => 850 ) ) ) ) ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
		$this->assertSame( 1, $publisher->publish( 'same', 2, null )->published_revision );
		$this->assertSame( array( 'same' ), $this->found( 850 ) );
		$this->assertSame( array( 'wide' ), $this->found( 300 ) );

		// A second one for the same place and with the same priority.
		$twin = array(
			'nodes'    => $other,
			'replaces' => 'wide',
			'targets'  => self::targets( array( array( 'productId' => 850 ), array( 'productId' => 300 ) ) ),
		);
		$create( 'twin', $twin );
		$this->assert_conflicts( array( array( 'ambiguous_replacement', 'same/replaces' ), array( 'ambiguous_replacement', 'twin/replaces' ) ), static fn() => $publisher->publish( 'twin', 1, null ) );
		$this->assertSame( array( 'same' ), $this->found( 850 ), 'Nothing was put in force.' );

		$open->save_draft( 'twin', 1, 'twin', DefinitionStore::fixture( 'mat@1', array( 'id' => 'twin', 'priority' => 1 ) + $twin ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
		$publisher->publish( 'twin', 2, null );
		$this->assertSame( array( array( 'same' ), array( 'twin' ) ), array( $this->found( 850 ), $this->found( 300 ) ) );

		// Neither a rollback nor the end of a pause gets around the check.
		$open->pause( 'same', 3 );
		$open->save_draft( 'twin', 3, 'twin', DefinitionStore::fixture( 'mat@1', array( 'id' => 'twin' ) + $twin ) ); // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
		$publisher->publish( 'twin', 4, 1 );
		$this->assert_conflicts( array( array( 'ambiguous_replacement', 'same/replaces' ), array( 'ambiguous_replacement', 'twin/replaces' ) ), static fn() => $publisher->resume( 'same', 4 ) );
		$publisher->rollback( 'twin', 5, 2, 1 );
		$this->assertSame( 'published', $publisher->resume( 'same', 4 )->status->value );
		$this->assert_conflicts( array( array( 'ambiguous_replacement', 'same/replaces' ), array( 'ambiguous_replacement', 'twin/replaces' ) ), static fn() => $publisher->rollback( 'twin', 6, 3, 2 ) );

		$this->expectException( Refused::class );
		$publisher->publish( 'twin', 1, 3 );
	}

	/** When two people publish at the same moment, each check misses the other one. */
	public function test_an_ambiguous_replacement_that_got_through_stops_its_host(): void {
		foreach ( array( 'wide' => null, 'one' => 'wide', 'two' => 'wide' ) as $id => $replaces ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
			DefinitionStore::publish(
				'mat@1',
				array(
					'id'       => $id,
					'replaces' => $replaces,
					'targets'  => self::targets( null === $replaces ? array( array( 'all' => true ) ) : array( array( 'productId' => 300 ) ) ),
				)
			);
		}

		$this->assertSame( array( 300 ), $this->refused( 300, 810, 850 ) );
		$this->assertSame( array( array( 'ambiguous_replacement', 'one/replaces' ), array( 'ambiguous_replacement', 'two/replaces' ) ), self::codes( LiveCart::quotes()->form( 300 )->issues ) );
	}

	/** Whatever the number of definitions, a purchase needs the same statements. */
	public function test_the_number_of_definitions_costs_no_statements(): void {
		$counts = array();

		foreach ( array( 0, 1, 40 ) as $number ) {
			for ( $have = count( DefinitionStore::open()->with_status( DefinitionStatus::Published ) ); $have < $number; $have++ ) {
				$this->require_length( array( array( 'productId' => 5000 + $have ) ), "cable-$have" );
			}

			$before = $GLOBALS['wpdb']->num_queries;
			( new Targets( DefinitionStore::database() ) )->for_host( 300 );
			$counts[] = $GLOBALS['wpdb']->num_queries - $before;
		}

		// One about categories comes with the first definition that asks for them, and one for the documents that apply.
		$this->require_length( array( array( 'category' => 1 ) ), 'by-category' );
		$this->require_length( array( array( 'productId' => 300 ) ), 'own' );
		$before = $GLOBALS['wpdb']->num_queries;
		( new Targets( DefinitionStore::database() ) )->for_host( 300 );
		$counts[] = $GLOBALS['wpdb']->num_queries - $before;

		$this->assertSame( array( 0, 1, 1, 4 ), $counts );
	}

	private function publisher(): Publisher {
		return new Publisher( DefinitionStore::database(), DefinitionStore::open(), new PublicationCheck( DefinitionStore::database(), new SnapshotBuilder( DefinitionStore::database() ), LiveCart::quotes(), new ActiveOwner( DefinitionStore::database() ) ) );
	}

	/**
	 * @param list<array{string, string}> $expected
	 * @param Closure(): StoredDefinition $publish
	 */
	private function assert_conflicts( array $expected, Closure $publish ): void {
		try {
			$publish();
			$this->fail( 'It was published.' );
		} catch ( InvalidInput | UnfitProducts $refused ) {
			$this->assertSame( $expected, self::codes( $refused->issues ) );
		}
	}

	/**
	 * Publish a definition with a required choice.
	 *
	 * @param list<array<string, mixed>> $targets
	 */
	private function require_length( array $targets, string $id = 'cable' ): StoredDefinition {
		return DefinitionStore::publish(
			'cable@7',
			array(
				'id'      => $id,
				'targets' => self::targets( $targets ),
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $included
	 * @param list<array<string, mixed>> $excluded
	 */
	private function retarget( StoredDefinition $stored, array $included, array $excluded = array() ): StoredDefinition {
		$draft = DefinitionStore::open()->save_draft( $stored->key, $stored->lock_version, $stored->title, DefinitionStore::fixture( 'cable@7', array( 'targets' => self::targets( $included, $excluded ) ) ) );

		return DefinitionStore::open()->publish( $stored->key, $draft->lock_version, $stored->published_revision );
	}

	/**
	 * @param list<array<string, mixed>> $included
	 * @param list<array<string, mixed>> $excluded
	 */
	private static function targets( array $included, array $excluded = array() ): object {
		$objects = static fn( array $targets ): array => array_map( static fn( array $target ): object => (object) $target, $targets );

		return (object) array(
			'include' => $objects( $included ),
			'exclude' => $objects( $excluded ),
		);
	}

	/**
	 * Which of the products WooCommerce does not put into the cart on their own.
	 *
	 * @return list<int>
	 */
	private function refused( int ...$ids ): array {
		$refused = array_values( array_filter( $ids, static fn( int $id ): bool => false === WC()->cart->add_to_cart( $id ) ) );
		WC()->cart->empty_cart();
		wc_clear_notices();

		return $refused;
	}

	/**
	 * @return list<string>
	 */
	private function found( int $product_id ): array {
		return array_map( static fn( Definition $definition ): string => $definition->id, ( new Targets( DefinitionStore::database() ) )->for_host( $product_id ) );
	}

	/**
	 * @param list<Issue> $issues
	 * @return list<array{string, string}>
	 */
	private static function codes( array $issues ): array {
		return array_map( static fn( Issue $issue ): array => array( $issue->error->value, $issue->path ), $issues );
	}

	/**
	 * Everything from the first part to the last one.
	 *
	 * @param Closure(int): ReferencesReport $look
	 * @return array{list<string>, list<string>, int} Outdated ones, damaged ones and the number of parts.
	 */
	private static function report( Closure $look ): array {
		$outdated = array();
		$damaged  = array();
		$parts    = 0;
		$next     = 0;

		do {
			$report = $look( $next );
			array_push( $outdated, ...$report->outdated );
			array_push( $damaged, ...$report->damaged );
			$next = $report->next;
			++$parts;
		} while ( null !== $next );

		return array( $outdated, $damaged, $parts );
	}

	/** Run the actions that build the index, one after the other. */
	private function run_index(): int {
		$ran = 0;

		while ( array() !== ( $ids = as_get_scheduled_actions( array( 'hook' => Maintenance::INDEX, 'status' => 'pending' ), 'ids' ) ) ) { // phpcs:ignore -- Short.
			\ActionScheduler::runner()->process_action( (int) reset( $ids ) );
			++$ran;
		}

		return $ran;
	}

	/**
	 * @return array<mixed>
	 */
	private function entries(): array {
		return array_map( static fn( string $table ): array => DefinitionStore::database()->rows( 'SELECT * FROM %i', Database::table( $table ) ), array( 'refs', 'scopes' ) );
	}
}
