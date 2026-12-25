<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\Findings;
use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\Publisher;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Catalog\UnfitProducts;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Rest\DefinitionsAnswer;
use Casoware\CustomChoices\Storage\Definitions;
use Casoware\CustomChoices\Storage\DefinitionStatus;
use Casoware\CustomChoices\Storage\StoredDefinition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Support\WaitingOwner;
use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** A product for whose options another plugin charges gets no definition as well. */
#[Group( 'Q13' )]
final class OtherOwnerTest extends StoreTestCase {
	private Definitions $definitions;

	private Publisher $publisher;

	protected function setUp(): void {
		parent::setUp();
		$database          = DefinitionStore::database();
		$this->definitions = DefinitionStore::open();
		$this->publisher   = new Publisher( $database, $this->definitions, new PublicationCheck( $database, new SnapshotBuilder( $database ), LiveCart::quotes(), new WaitingOwner() ) );
	}

	/**
	 * @return array<string, array{Closure(int): array<string, mixed>}> A target that has product 850, by the ID of a
	 *         category above its own.
	 */
	public static function targets(): array {
		return array(
			'its ID'          => array( static fn(): array => array( 'productId' => 850 ) ),
			'a category'      => array( static fn( int $category ): array => array( 'category' => $category ) ),
			'a tag'           => array( static fn(): array => array( 'tag' => wp_set_object_terms( 850, 'Tagged', 'product_tag' )[0] ) ),
			'its type'        => array( static fn(): array => array( 'productType' => 'simple' ) ),
			'the whole store' => array( static fn(): array => array( 'all' => true ) ),
		);
	}

	/** @param Closure(int): array<string, mixed> $target */
	#[DataProvider( 'targets' )]
	public function test_nothing_puts_a_second_owner_in_force( Closure $target ): void {
		$include = array( $target( $this->category_above( 850 ) ) );
		$stored  = $this->draft( $include );
		$first   = $this->publisher->publish( $stored->key, $stored->lock_version, null );
		$second  = $this->publisher->publish( $stored->key, $first->lock_version, $first->published_revision );
		$paused  = $this->definitions->pause( $stored->key, $second->lock_version );
		$this->put_dropdowns( 850 );

		$this->assertSame( array( 850 ), self::owned( $this->publisher->findings( $paused, $paused->draft ) ) );
		$this->refused( 850, fn() => $this->publisher->resume( $paused->key, $paused->lock_version ) );
		$this->refused( 850, fn() => $this->publisher->rollback( $paused->key, $paused->lock_version, (int) $paused->published_revision, (int) $first->published_revision ) );
		$this->refused( 850, fn() => $this->publisher->publish( $paused->key, $paused->lock_version, $paused->published_revision ) );
		$this->assertEquals( $paused, $this->definitions->find( $paused->key ), 'Nothing has changed.' );

		// The three ways out: the product is left out, the dropdowns are removed, or they are imported.
		$without = $this->definitions->save_draft( $paused->key, $paused->lock_version, $paused->title, self::document( $include, array( array( 'productId' => 850 ) ) ) );
		$this->assertSame( array(), self::owned( $this->publisher->findings( $without, $without->draft ) ) );

		foreach ( array( '', 'a:0:{}', '[]' ) as $empty ) {
			ImportStore::put( 850, $empty );
			$this->assertSame( array(), self::owned( $this->publisher->findings( $paused, $paused->draft ) ), "\"$empty\" charges nothing." );
		}

		$this->assertSame( DefinitionStatus::Published, $this->publisher->resume( $paused->key, $without->lock_version )->status );
	}

	public function test_a_group_for_many_products_is_an_owner_as_well(): void {
		$above    = $this->category_above( 850 );
		$category = (int) wc_get_product( 850 )->get_category_ids()[0];
		$stored   = $this->draft(
			array(
				array( 'productId' => 810 ),
				array( 'productId' => 850 ),
			)
		);
		$group    = wp_insert_post(
			array(
				'post_type'   => 'global_product_addon',
				'post_status' => 'publish',
				'post_title'  => 'Group',
			)
		);
		$found    = fn(): array => self::owned( $this->publisher->findings( $stored, $stored->draft ) );

		update_post_meta( $group, '_all_products', '1' );
		$this->assertSame( array( 810, 850 ), $found() );

		update_post_meta( $group, '_all_products', '0' );
		$this->assertSame( array(), $found() );

		register_taxonomy_for_object_type( 'product_cat', 'global_product_addon' );
		wp_set_object_terms( $group, $above, 'product_cat' );
		$this->assertSame( array(), $found(), 'The other plugin does not look at the categories above.' );
		wp_set_object_terms( $group, $category, 'product_cat' );
		$this->assertSame( array( 850 ), $found() );

		foreach ( array( 'private', 'future', 'draft', 'publish' ) as $status ) {
			$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->posts, array( 'post_status' => $status ), array( 'ID' => $group ) );
			$this->assertSame( 'publish' === $status ? array( 850 ) : array(), $found(), $status );
		}

		wp_set_object_terms( $group, array(), 'product_cat' );
		delete_post_meta( $group, '_all_products' );
		$this->assertSame( array(), $found(), 'It is for nobody.' );
		wp_set_object_terms( $group, $category, 'product_cat' );
		$this->assertSame( array( 850 ), $found() );

		update_post_meta( 850, '_product_addons_exclude_global', '1' );
		$this->assertSame( array(), $found() );
		$this->put_dropdowns( 850 );
		$this->assertSame( array( 850 ), $found(), 'Its own ones are not left out by that.' );
	}

	public function test_the_author_reads_what_to_do(): void {
		$stored = $this->draft( array( array( 'productId' => 850 ) ) );
		$this->put_dropdowns( 850 );
		$answer = DefinitionsAnswer::problems( $this->publisher->findings( $stored, $stored->draft )->problems );

		$this->assertSame(
			array(
				array(
					'productId' => 850,
					'name'      => 'Demo Mat',
					'editUrl'   => admin_url( 'post.php?post=850&action=edit' ),
					'error'     => 'owner_conflict',
					'path'      => 'host',
					'message'   => 'Another plugin already charges for options of this product. Import its dropdowns, remove them there, or exclude the product from this definition.',
				),
			),
			$answer
		);
	}

	/** Letting go is looked at, not believed. */
	public function test_a_take_over_that_leaves_an_owner_never_happened(): void {
		$both = $this->draft( array( array( 'productId' => 810 ), array( 'productId' => 850 ) ) );
		$this->put_dropdowns( 810 );
		$this->put_dropdowns( 850 );

		foreach ( array( array( array(), 810 ), array( array( 810 ), 850 ) ) as list( $released, $left ) ) {
			$this->refused( $left, fn() => $this->publisher->take_over( $both->key, $both->lock_version, null, self::release( ...$released ) ) );
			wp_cache_flush();
			$this->assertEquals( $both, $this->definitions->find( $both->key ) );
			$this->assertNotNull( ImportStore::raw( 810, ImportStore::LEGACY ), 'What was let go is back.' );
		}

		$this->assertSame( DefinitionStatus::Published, $this->publisher->take_over( $both->key, $both->lock_version, null, self::release( 810, 850 ) )->status );
	}

	public function test_many_hosts_need_no_more_statements_than_few(): void {
		$group = wp_insert_post(
			array(
				'post_type'   => 'global_product_addon',
				'post_status' => 'publish',
			)
		);
		register_taxonomy_for_object_type( 'product_cat', 'global_product_addon' );
		update_post_meta( $group, '_all_products', '0' );
		$this->category_above( 850 );
		wp_set_object_terms( $group, wc_get_product( 850 )->get_category_ids(), 'product_cat' );
		$owner  = new WaitingOwner();
		$counts = array();

		foreach ( array( array( 850 ), array( 850, ...range( 5000, 5400 ) ) ) as $ids ) {
			$before = $GLOBALS['wpdb']->num_queries;
			$this->assertSame( array( 850 ), $owner->charging_for( $ids ) );
			$counts[] = $GLOBALS['wpdb']->num_queries - $before;
		}

		$this->assertSame( $counts[0], $counts[1] );
		$this->assertLessThanOrEqual( 5, $counts[0] );
	}

	/** This process does not have the class. */
	public function test_without_the_other_plugin_nothing_is_read(): void {
		$this->put_dropdowns( 850 );
		$before = $GLOBALS['wpdb']->num_queries;

		$this->assertSame( array(), ( new ActiveOwner( DefinitionStore::database() ) )->charging_for( array( 810, 850 ) ) );
		$this->assertSame( $before, $GLOBALS['wpdb']->num_queries );
	}

	private static function release( int ...$ids ): Closure {
		return static function () use ( $ids ): void {
			foreach ( $ids as $id ) {
				delete_post_meta( $id, ImportStore::LEGACY );
			}
		};
	}

	private function put_dropdowns( int $id ): void {
		ImportStore::put( $id, array( ImportStore::group( Vectors::get( 'V21' )->legacy['groups'][0] ) ) );
	}

	/** Give a product a category that has another one above it: the ID of that one. */
	private function category_above( int $id ): int {
		$parent = wp_insert_term( 'Above', 'product_cat' )['term_id'];
		wp_set_object_terms( $id, wp_insert_term( 'Below', 'product_cat', array( 'parent' => $parent ) )['term_id'], 'product_cat' );

		return $parent;
	}

	/** @param list<array<string, mixed>> $targets */
	private function draft( array $targets ): StoredDefinition {
		return $this->definitions->create( 'Note', self::document( $targets ) );
	}

	/**
	 * @param list<array<string, mixed>> $targets
	 * @param list<array<string, mixed>> $excluded
	 */
	private static function document( array $targets, array $excluded = array() ): string {
		return DefinitionStore::fixture(
			'cable@7',
			array(
				'id'       => 'note',
				'revision' => null,
				'nodes'    => array( json_decode( '{"id":"note","kind":"field","type":"text","label":"Note"}' ) ),
				'rules'    => array(),
				'targets'  => (object) array(
					'include' => array_map( static fn( array $target ): object => (object) $target, $targets ),
					'exclude' => array_map( static fn( array $target ): object => (object) $target, $excluded ),
				),
			)
		);
	}

	/** @return list<int> Products with an owner_conflict. */
	private static function owned( Findings $findings ): array {
		return array_values( array_map( static fn( ProductProblem $problem ): int => $problem->product_id, array_filter( $findings->problems, static fn( ProductProblem $problem ): bool => 'owner_conflict' === $problem->issue->error->value ) ) );
	}

	/** @param Closure(): mixed $operation */
	private function refused( int $id, Closure $operation ): void {
		try {
			$operation();
			$this->fail( 'It was put in force.' );
		} catch ( UnfitProducts $refusal ) {
			$this->assertContains( $id, self::owned( new Findings( array(), $refusal->problems ) ) );
		}
	}
}
