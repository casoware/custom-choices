<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Every vector can be loaded, and its definitions and selections can be read.
 */
final class VectorsTest extends TestCase {
	/** Cases whose input is not a selection on purpose. */
	private const OTHER_INPUT = array( 'S01', 'S12', 'S13', 'S14' );

	#[DataProvider( 'vectors' )]
	public function test_the_documents_of_a_vector_are_read( Vector $vector ): void {
		$definitions = $vector->definitions();

		foreach ( $vector->actions as $action ) {
			if ( isset( $action->publishRevision ) ) {
				$definition                        = $vector->published( $action->publishRevision );
				$definitions[ $definition->key() ] = $definition;
			}
		}

		foreach ( $definitions as $key => $definition ) {
			$this->assertSame( $key, $definition->key() );
			$this->assertSame( array(), ( new Publication() )->check( $definition ) );
			$this->assertSame( $definition->content_hash(), Definition::from_json( $definition->canonical_json() )->content_hash() );
		}

		if ( in_array( $vector->id, self::OTHER_INPUT, true ) ) {
			return;
		}

		try {
			foreach ( $vector->selections() as $selection ) {
				$this->assertSame( array(), $selection->structure_issues() );
				$this->assertSame( $selection->canonical_json(), Selection::from_json( $selection->canonical_json() )->canonical_json() );
			}
		} catch ( InvalidInput $error ) {
			$this->assertSame( $vector->expect['error'] ?? null, $error->issues[0]->error->value );
			$this->assertSame( $vector->expect['path'], $error->issues[0]->path );
		}
	}

	/**
	 * @return array<string, array{Vector}>
	 */
	public static function vectors(): array {
		return Vectors::data_sets();
	}

	public function test_patches_and_channels_are_applied(): void {
		$this->assertSame( 100, Vectors::get( 'C11' )->catalog[602]['active'] );
		$this->assertSame( 500, Vectors::get( 'C01' )->catalog[602]['active'] );
		$this->assertSame( array( 'existingDemand' => array( 100 => 8 ) ), Vectors::get( 'C07' )->context );
		$this->assertSame( 'independent', Vectors::get( 'C08' )->documents['cable@7']->nodes[3]->link );
		$this->assertSame( 'linked', Vectors::get( 'C01' )->documents['cable@7']->nodes[3]->link );
		$this->assertCount( 6, Vectors::get( 'C10' )->documents['cable@7']->nodes );
		$this->assertTrue( Vectors::get( 'V30' )->legacy['groups'][0]['excludeGlobal'] );
		$this->assertCount( 6, Vectors::data_sets( array( 'S01' ) ) );
		$this->assertArrayHasKey( 'S01 Block standalone purchase of a restricted SKU (store_api)', Vectors::data_sets( array( 'S01' ) ) );
	}

	/**
	 * The schemas ship with the plugin; the fixtures are copies of a source that some checkouts have beside them.
	 */
	public function test_copies_of_the_fixtures_are_identical(): void {
		$root = dirname( __DIR__, 2 );

		foreach ( array( 'definition.schema.json', 'selection.schema.json' ) as $file ) {
			$this->assertFileEquals( Vectors::FOLDER . "/$file", "$root/schemas/$file" );
		}

		foreach ( (array) glob( dirname( $root ) . '/notes/fixtures/*' ) as $source ) {
			$this->assertSame( hash_file( 'sha256', $source ), hash_file( 'sha256', Vectors::FOLDER . '/' . basename( $source ) ), basename( $source ) );
		}
	}
}
