<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** The list of definitions with its filters. */
final class LibraryTest extends StoreTestCase {
	private const BASE = '/casoware-custom-choices/v1/definitions';

	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
	}

	/** A long list costs the database as much as a short one, whatever is asked for. */
	public function test_a_page_takes_the_same_number_of_statements_for_5_as_for_50(): void {
		$category = wp_insert_term( 'Leads', 'product_cat' )['term_id'];
		$queries  = array( '', '?status=draft&orderby=title', "?search=cable&category=$category", '?field=leng&sku=CAB&perPage=100', '?product=300&perPage=50' );
		$counts   = array();
		$made     = 0;

		foreach ( array( 5, 50 ) as $size ) {
			for ( ; $made < $size; $made++ ) {
				DefinitionStore::open()->create( "Cable $made", $this->cable( "cable-$made", array( array( 'category' => $category ), array( 'productId' => 300 + $made ) ) ) );
			}

			foreach ( $queries as $query ) {
				wp_cache_flush();
				$this->rest( 'GET', self::BASE . $query );
				$before = $GLOBALS['wpdb']->num_queries;
				$this->assertSame( 200, $this->rest( 'GET', self::BASE . $query )->get_status() );
				$counts[ $size ][ $query ] = $GLOBALS['wpdb']->num_queries - $before;
			}
		}

		$this->assertSame( $counts[5], $counts[50] );
		$this->assertLessThanOrEqual( 12, max( $counts[50] ) );
	}

	/** Every filter reads what an author works on and what shoppers get. */
	public function test_a_filter_finds_drafts_and_published_revisions(): void {
		$parent = wp_insert_term( 'Parent', 'product_cat' )['term_id'];
		$child  = wp_insert_term( 'Child', 'product_cat', array( 'parent' => $parent ) )['term_id'];
		$tag    = wp_insert_term( 'Tagged', 'product_tag' )['term_id'];
		wp_set_object_terms( 850, $child, 'product_cat' );
		$draft = DefinitionStore::open();

		$draft->create( 'By category', $this->cable( 'by-category', array( array( 'category' => $parent ) ) ) );
		$draft->create( 'By tag', $this->cable( 'by-tag', array( array( 'tag' => $tag ) ) ) );
		$draft->create( 'Everything', $this->cable( 'everything', array( array( 'all' => true ) ), array( array( 'productId' => 300 ) ) ) );
		$draft->create(
			'One variation',
			$this->cable(
				'variation',
				array(
					array(
						'productId'   => 100,
						'variationId' => 101,
					),
				)
			)
		);
		$draft->create( 'Half', '{"id":"half","nodes":[{"id":"size","label":"Größe 100% \"x\"","children":[{"id":"deep","source":{"products":[{"productId":200}]}}]}],"targets":{"include":[{"productId":"100"}]}}' );

		// The published revision offers 300, and the draft does not any more.
		$stored   = DefinitionStore::publish(
			'cable@7',
			array(
				'id'      => 'edited',
				'targets' => self::targets( array( array( 'productId' => 850 ) ) ),
			)
		);
		$document = json_decode( $stored->draft );
		array_pop( $document->nodes );
		$document->nodes[0]->label = 'Extent';
		$draft->save_draft( 'edited', $stored->lock_version, 'Edited', (string) wp_json_encode( $document ) );

		$all = array( 'by-category', 'by-tag', 'edited', 'everything', 'variation' );

		foreach ( array(
			'product=850'                               => array( 'by-category', 'edited', 'everything' ),
			'product=300'                               => array(),
			'product=100'                               => array( 'everything', 'variation' ),
			'variation=101'                             => array( 'everything', 'variation' ),
			'variation=102'                             => array( 'everything' ),
			"category=$parent"                          => array( 'by-category' ),
			"category=$child"                           => array(),
			"tag=$tag"                                  => array( 'by-tag' ),
			'component=300'                             => $all,
			'component=202'                             => array( 'half' ),
			'component=850'                             => array(),
			'field=extent'                              => array( 'edited' ),
			'field=LENGTH'                              => $all,
			'field=' . rawurlencode( 'größe 100% "x"' ) => array( 'half' ),
			'field=100_'                                => array(),
			'field=deep'                                => array( 'half' ),
			'field=productId'                           => array(),
			'sku=nothing'                               => array(),
			'search=TION'                               => array( 'variation' ),
			'search=by-&product=850'                    => array( 'by-category' ),
			// One text has to pass all filters. Here the draft passes one and the published revision the other.
			'component=300&field=Extent'                => array(),
			'component=300&status=draft'                => array( 'by-category', 'by-tag', 'everything', 'variation' ),
		) as $query => $expected ) {
			$this->assertSame( $expected, $this->keys( "?$query" ), $query );
		}

		foreach ( array(
			850 => array( 'by-category', 'edited', 'everything' ),
			300 => $all,
			101 => array( 'everything', 'variation' ),
			201 => array( 'everything', 'half' ),
		) as $id => $expected ) {
			$sku = wc_get_product( $id )->get_sku( 'edit' );
			$this->assertNotSame( '', $sku );
			$this->assertSame( $expected, $this->keys( '?sku=' . rawurlencode( $sku ) ), "SKU of $id" );
		}
	}

	public function test_an_item_says_whom_it_reaches_and_who_changed_it(): void {
		$category = wp_insert_term( 'Leads & more', 'product_cat' )['term_id'];
		$children = array( 300, 810, 850 );

		foreach ( $children as $id ) {
			wp_set_object_terms( $id, $category, 'product_cat' );
		}

		$stored = DefinitionStore::open()->create(
			'Cable',
			$this->cable(
				'cable',
				array(
					array(
						'category'    => $category,
						'productType' => 'simple',
					),
					array(
						'productId'   => 100,
						'variationId' => 101,
					),
					array( 'productId' => 99999 ),
				),
				array(
					array( 'productId' => 300 ),
					array(
						'productId'   => 100,
						'variationId' => 102,
					),
				)
			)
		);
		$this->act_as( 'admin' );
		DefinitionStore::open()->save_draft( 'cable', $stored->lock_version, 'Cable', $stored->draft );
		DefinitionStore::open()->create( 'All', $this->cable( 'all', array( array( 'all' => true ) ) ) );
		$items = array_column( $this->rest( 'GET', self::BASE )->get_data()['items'], null, 'key' );

		$this->assertSame( array( 'manager', 'admin', 2 ), array( $items['cable']['owner']['name'], $items['cable']['lastChangeBy'], $items['cable']['exclusions'] ) );
		$this->assertSame( array( 'Category Leads & more + Simple products', wc_get_product( 101 )->get_name(), 'Missing product 99999' ), array_column( $items['cable']['targets'], 'name' ) );
		$this->assertSame( 101, $items['cable']['targets'][1]['variationId'] );

		// 850 and perhaps 810 through the category, 100 through its variation. The missing one does not count.
		$expected = count( array_filter( array( 810, 850 ), static fn( int $id ): bool => 'simple' === wc_get_product( $id )->get_type() ) ) + 1;
		$this->assertSame(
			array(
				'count' => $expected,
				'more'  => false,
			),
			$items['cable']['attachments']
		);

		$published = (int) wp_count_posts( 'product' )->publish;
		$this->assertSame(
			array(
				'count' => min( 100, $published ),
				'more'  => $published > 100,
			),
			$items['all']['attachments']
		);
	}

	public function test_a_list_is_counted_ordered_and_cut_into_pages(): void {
		foreach ( array(
			'b' => 'Ätna',
			'a' => 'Zebra',
			'c' => 'apple',
			'd' => 'Bin',
		) as $key => $title ) {
			DefinitionStore::open()->create( $title, $this->cable( $key, array() ) );
		}

		DefinitionStore::open()->trash( 'd', 1 );
		DefinitionStore::database()->run( 'UPDATE %i SET updated_at = %s WHERE definition_key = %s', Database::table( 'definitions' ), '2030-01-01 00:00:00', 'c' );

		$answer = $this->rest( 'GET', self::BASE . '?perPage=2&orderby=title' )->get_data();
		$this->assertSame( array( 3, 2, 2 ), array( $answer['total'], $answer['pages'], count( $answer['items'] ) ) );
		$this->assertSame(
			array(
				'draft'     => 3,
				'published' => 0,
				'paused'    => 0,
				'trashed'   => 1,
			),
			$answer['counts']
		);
		$this->assertSame( array( 'a' ), array_column( $this->rest( 'GET', self::BASE . '?perPage=2&orderby=title&page=2' )->get_data()['items'], 'key' ) );
		$this->assertSame( 'c', $this->rest( 'GET', self::BASE )->get_data()['items'][0]['key'] );
		$this->assertSame( array( 'd' ), $this->keys( '?status=trashed' ) );
		$counts = $this->rest( 'GET', self::BASE . '?search=bin' )->get_data()['counts'];
		$this->assertSame( array( 0, 1 ), array( $counts['draft'], $counts['trashed'] ) );
		$this->assertSame( array( 'b' ), $this->keys( '?search=' . rawurlencode( 'Ätn' ) ) );
		$this->assertSame( array(), $this->keys( '?search=' . rawurlencode( '%' ) ) );
		$this->assertSame( 400, $this->rest( 'GET', self::BASE . '?perPage=101' )->get_status() );
		$this->assertSame( 'orderby', $this->rest( 'GET', self::BASE . '?orderby=draft' )->get_data()['issues'][0]['path'] );
	}

	/**
	 * @return list<string> In alphabetical order.
	 */
	private function keys( string $query ): array {
		$keys = array_column( $this->rest( 'GET', self::BASE . $query )->get_data()['items'], 'key' );
		sort( $keys );

		return $keys;
	}

	/**
	 * @param list<array<string, mixed>> $included
	 * @param list<array<string, mixed>> $excluded
	 */
	private function cable( string $key, array $included, array $excluded = array() ): string {
		return DefinitionStore::fixture(
			'cable@7',
			array(
				'id'      => $key,
				'targets' => self::targets( $included, $excluded ),
			)
		);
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
}
