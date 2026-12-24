<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Import\ActiveOwner;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\LiveCart;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** Which products keep a definition from being published. */
#[Group( 'Q05a' )]
final class PublicationCheckTest extends StoreTestCase {
	#[DataProvider( 'vectors' )]
	public function test_a_vector_is_checked_before_publication( Vector $vector ): void {
		$this->patch_catalog( $vector->catalog );
		$definition = $vector->definitions()[ $vector->inputs[0]->definitionRevision ];

		$this->assertSame( array( 'validatePublication' ), $vector->actions );
		$this->assertSame( array( array( $vector->expect['path'], $vector->expect['error'], 602 ) ), self::problems( $definition ) );
	}

	/**
	 * @return array<string, array{Vector}>
	 */
	public static function vectors(): array {
		return Vectors::for_test( 'tests/integration/PublicationCheckTest.php::test_a_vector_is_checked_before_publication' );
	}

	/** Every definition of the vectors has products that can be sold in their role. */
	public function test_the_definitions_of_the_vectors_can_be_published(): void {
		foreach ( Vectors::get( 'C01' )->definitions() as $key => $definition ) {
			$this->assertSame( array(), self::problems( $definition ), $key );
		}
	}

	/**
	 * @return array<string, array{array<int, array<string, mixed>>, list<array{string, string, int}>}>
	 */
	public static function changes(): array {
		return array(
			'part that is sold alone only'       => array( array( 601 => array( 'salesMode' => 'retail' ) ), array( array( 'sleeve', 'not_a_component', 601 ) ) ),
			'part that is not for sale'          => array( array( 601 => array( 'salesMode' => 'disabled' ) ), array( array( 'sleeve', 'not_a_component', 601 ) ) ),
			'part that is a draft'               => array( array( 601 => array( 'publication' => 'draft' ) ), array( array( 'sleeve', 'product_unavailable', 601 ) ) ),
			'offered product without a SKU'      => array( array( 300 => array( 'sku' => '' ) ), array( array( 'offer', 'missing_sku', 300 ) ) ),
			'part that is out of stock'          => array( array( 601 => array( 'stock' => 0 ) ), array() ),
			'host that is a component'           => array( array( 100 => array( 'salesMode' => 'component_only' ) ), array( array( 'host', 'component_only', 100 ) ) ),
			'host that is not for sale'          => array( array( 100 => array( 'salesMode' => 'disabled' ) ), array( array( 'host', 'not_for_sale', 100 ) ) ),
			'host that is a draft'               => array( array( 100 => array( 'publication' => 'draft' ) ), array( array( 'host', 'product_unavailable', 100 ) ) ),
			'host with one variation for builds' => array( array( 102 => array( 'salesMode' => 'component_only' ) ), array() ),
			'host without a variation to buy'    => array(
				array(
					101 => array( 'salesMode' => 'component_only' ),
					102 => array( 'publication' => 'private' ),
				),
				array( array( 'host', 'product_unavailable', 100 ) ),
			),
		);
	}

	/**
	 * @param array<int, array<string, mixed>>  $patch
	 * @param list<array{string, string, int}>  $expected
	 */
	#[DataProvider( 'changes' )]
	public function test_a_product_has_to_fit_its_place( array $patch, array $expected ): void {
		$this->patch_catalog( $patch );

		$this->assertSame( $expected, self::problems( Definition::from_json( DefinitionStore::fixture( 'cable@7' ) ) ) );
	}

	public function test_products_without_a_price_and_products_that_are_gone(): void {
		foreach ( array( 601, 102 ) as $id ) {
			update_post_meta( $id, '_price', '' );
			update_post_meta( $id, '_regular_price', '' );
		}
		wp_delete_post( 602, true );
		wp_cache_flush();

		// One variation with a price is enough; WooCommerce does not offer the other.
		$cable = Definition::from_json( DefinitionStore::fixture( 'cable@7' ) );
		$this->assertSame( array( array( 'sleeve', 'missing_price', 601 ), array( 'setup', 'product_unavailable', 602 ) ), self::problems( $cable ) );

		array_map( static fn( string $key ): bool => (bool) update_post_meta( 101, $key, '' ), array( '_price', '_regular_price', '_sale_price' ) );
		wp_cache_flush();
		$this->assertSame( array( 'host', 'missing_price', 100 ), self::problems( $cable )[0] );
	}

	/**
	 * What always leaves the group has to be for sale on its own. Where the shopper may decide, a component is sold with
	 * the host, and the form does not offer the other way.
	 */
	public function test_an_offer_that_can_stand_alone_needs_a_product_that_does(): void {
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );

		foreach ( array(
			'linked'      => array(),
			'independent' => array( array( 'offer', 'component_only_detach', 300 ) ),
			'shopper'     => array(),
		) as $link => $expected ) {
			$nodes          = Vectors::copy( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}->nodes );
			$nodes[3]->link = $link;

			$this->assertSame( $expected, self::problems( Definition::from_json( DefinitionStore::fixture( 'cable@7', array( 'nodes' => $nodes ) ) ) ), $link );
		}
	}

	/** Everything of a kind is a host. What is not sold yet is no reason to wait, unless a target names it. */
	public function test_hosts_that_a_target_describes(): void {
		$parent = wp_insert_term( 'Parent', 'product_cat' )['term_id'];
		$child  = wp_insert_term( 'Child', 'product_cat', array( 'parent' => $parent ) )['term_id'];
		$tag    = wp_insert_term( 'Tagged', 'product_tag' )['term_id'];

		foreach ( array( 300, 601, 810, 850 ) as $id ) {
			wp_set_object_terms( $id, $child, 'product_cat' );
			wp_set_object_terms( $id, $tag, 'product_tag' );
		}

		$this->patch_catalog( array( 810 => array( 'publication' => 'draft' ) ) );
		$kinds = array( array( 'category' => $parent ), array( 'tag' => $tag ), array( 'productType' => 'simple' ), array( 'all' => true ) );

		foreach ( $kinds as $target ) {
			$this->assertSame( array(), self::problems( self::note( array( $target ) ) ) );
		}

		$this->assertSame(
			array( array( 'host', 'component_only', 601 ), array( 'host', 'product_unavailable', 999999 ), array( 'host', 'product_unavailable', 810 ) ),
			self::problems( self::note( array( array( 'category' => $parent ), array( 'productId' => 601 ), array( 'productId' => 810 ), array( 'productId' => 999999 ) ) ) )
		);

		// Another definition that applies to one of them is damaged.
		DefinitionStore::publish( 'cable@7', array( 'targets' => self::targets( array( array( 'productId' => 850 ) ) ) ) );
		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'revisions' ) . '` SET document = LEFT( document, 40 )' ); // phpcs:ignore WordPress.DB.PreparedSQL

		foreach ( $kinds as $target ) {
			$this->assertSame( array( array( 'host', 'product_unavailable', 850 ) ), self::problems( self::note( array( $target ) ) ) );
		}
	}

	/** Publishing again repairs a damaged definition, so its own damage does not stand in the way. */
	public function test_a_damaged_definition_can_be_published_again(): void {
		DefinitionStore::publish( 'cable@7' );
		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'revisions' ) . '` SET document = LEFT( document, 40 )' ); // phpcs:ignore WordPress.DB.PreparedSQL

		$this->assertSame( array(), self::problems( Definition::from_json( DefinitionStore::fixture( 'cable@7' ) ) ) );
		$this->assertSame( array( 'host' ), array_column( array_column( self::check()->hosts( array( 100 ) ), 'issue' ), 'path' ) );
	}

	/**
	 * A definition whose choices use no products.
	 *
	 * @param list<array<string, mixed>> $targets
	 */
	private static function note( array $targets ): Definition {
		$field = json_decode( '{"id":"note","kind":"field","type":"text","label":"Note"}' );

		return Definition::from_json(
			DefinitionStore::fixture(
				'cable@7',
				array(
					'id'      => 'note',
					'nodes'   => array( $field ),
					'rules'   => array(),
					'targets' => self::targets( $targets ),
				)
			)
		);
	}

	/**
	 * @param list<array<string, mixed>> $included
	 */
	private static function targets( array $included ): object {
		return (object) array(
			'include' => array_map( static fn( array $target ): object => (object) $target, $included ),
			'exclude' => array(),
		);
	}

	private static function check(): PublicationCheck {
		return new PublicationCheck( DefinitionStore::database(), new SnapshotBuilder( DefinitionStore::database() ), LiveCart::quotes(), new ActiveOwner( DefinitionStore::database() ) );
	}

	/**
	 * Of all pages. They are small, so that every test goes through several.
	 *
	 * @return list<array{string, string, int}>
	 */
	private static function problems( Definition $definition ): array {
		$found = array();
		$after = 0;

		do {
			$page  = self::check()->check( $definition, $after, 2 );
			$after = $page->next;
			array_push( $found, ...$page->problems );
		} while ( null !== $after );

		return array_map( static fn( ProductProblem $problem ): array => array( $problem->issue->path, $problem->issue->error->value, $problem->product_id ), $found );
	}
}
