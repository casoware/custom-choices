<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\ProductProblem;
use Casoware\CustomChoices\Catalog\PublicationCheck;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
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

	/** What the shopper may take out of the group has to be for sale on its own. */
	public function test_an_offer_that_can_stand_alone_needs_a_product_that_does(): void {
		$this->patch_catalog( array( 300 => array( 'salesMode' => 'component_only' ) ) );

		foreach ( array(
			'linked'      => array(),
			'independent' => array( array( 'offer', 'component_only_detach', 300 ) ),
			'shopper'     => array( array( 'offer', 'component_only_detach', 300 ) ),
		) as $link => $expected ) {
			$nodes          = Vectors::copy( Vectors::read( 'definitions.json' )->definitions->{'cable@7'}->nodes );
			$nodes[3]->link = $link;

			$this->assertSame( $expected, self::problems( Definition::from_json( DefinitionStore::fixture( 'cable@7', array( 'nodes' => $nodes ) ) ) ), $link );
		}
	}

	/**
	 * @return list<array{string, string, int}>
	 */
	private static function problems( Definition $definition ): array {
		return array_map( static fn( ProductProblem $problem ): array => array( $problem->issue->path, $problem->issue->error->value, $problem->product_id ), ( new PublicationCheck( new SnapshotBuilder( DefinitionStore::database() ) ) )->check( $definition ) );
	}
}
