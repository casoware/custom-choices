<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Quote\ImpactPage;
use Casoware\CustomChoices\Quote\ImpactReport;
use Casoware\CustomChoices\Quote\ImpactRow;
use Casoware\CustomChoices\Storage\Database;
use Casoware\CustomChoices\Storage\Refused;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;

/** What a merchant gets to know before a change. The catalog is the one of the vectors. */
final class ImpactReportTest extends StoreTestCase {
	public function test_a_new_definition_comes_to_its_hosts(): void {
		$page = $this->report( 'cable', self::definition( 'cable@7', array( 'targets' => self::targets( array( array( 'productId' => 100 ), array( 'productId' => 300 ), array( 'productId' => 4711 ), array( 'variationId' => 4712 ) ) ) ) ) );

		$this->assertSame( array( array( 100, 101, 'added', '', 'cable@7' ), array( 100, 102, 'added', '', 'cable@7' ), array( 300, null, 'added', '', 'cable@7' ) ), self::rows( $page ) );
		$this->assertSame(
			array(
				'length/long/length#600' => array( 'added', null, 900 ),
				'sleeve/sleeve#601'      => array( 'added', null, 300 ),
				'label/setup#602'        => array( 'added', null, 500 ),
				'offer#300'              => array( 'added', null, 1620 ),
				'offer/host#101'         => array( 'added', null, 3800 ),
			),
			self::prices( $page->rows[0] )
		);
		$this->assertSame( array( 'added', null, 4275 ), self::prices( $page->rows[1] )['offer/host#102'], 'Another variation has another price.' );
		$this->assertSame( array( array(), array(), array() ), array_column( $page->rows, 'issues' ) );
		$this->assertSame( array( 4711, 4712 ), $page->missing );
		$this->assertSame(
			array(
				'hosts'        => 3,
				'added'        => 3,
				'removed'      => 0,
				'kept'         => 0,
				'other'        => 0,
				'repriced'     => 3,
				'blocked'      => 0,
				'onHold'       => 0,
				'withoutParts' => 0,
			),
			$page->counts()
		);
		$this->assertSame( array( 'USD', 2, null ), array( $page->to_array()['currency'], $page->to_array()['decimals'], $page->next ) );
		$this->assertNull( DefinitionStore::open()->find( 'cable' ), 'A report writes nothing.' );
	}

	public function test_a_new_revision_changes_prices_and_hosts(): void {
		DefinitionStore::publish( 'mat@1', array( 'targets' => self::targets( array( array( 'productId' => 300 ), array( 'productId' => 850 ) ) ) ) );
		$stored   = DefinitionStore::open()->find( 'mat' );
		$document = json_decode( DefinitionStore::fixture( 'mat@1', array( 'targets' => self::targets( array( array( 'productId' => 400 ), array( 'productId' => 850 ) ) ) ) ) );

		$document->nodes[0]->options[0]->bindings[0]->price->amount = 450;
		$document->nodes[0]->options[]                              = json_decode( '{"id": "fitted", "label": "Fitted", "outcome": "bindings", "bindings": [{"role": "fitting", "productId": 820, "units": {"per": "host", "count": 1}, "price": {"mode": "catalog"}, "fulfillment": "virtual"}]}' );
		$stored = DefinitionStore::open()->save_draft( 'mat', $stored->lock_version, 'Mat', (string) wp_json_encode( $document ) );
		$page   = $this->report( 'mat', DefinitionStore::open()->upcoming( $stored ) );

		$this->assertSame( array( array( 300, null, 'removed', 'mat@1', '' ), array( 400, null, 'added', '', 'mat@2' ), array( 850, null, 'kept', 'mat@1', 'mat@2' ) ), self::rows( $page ) );
		$this->assertSame( array( 'mounting/loose/clip#810' => array( 'removed', 400, null ) ), self::prices( $page->rows[0] ) );
		$this->assertSame(
			array(
				'mounting/loose/clip#810'     => array( 'changed', 400, 450 ),
				'mounting/fitted/fitting#820' => array( 'added', null, 600 ),
			),
			self::prices( $page->rows[2] )
		);

		// Without it in force.
		$this->assertSame( array( array( 300, null, 'removed', 'mat@1', '' ), array( 850, null, 'removed', 'mat@1', '' ) ), self::rows( $this->report( 'mat', null ) ) );
	}

	public function test_a_target_for_a_variation_gives_a_row_of_its_own(): void {
		DefinitionStore::publish( 'lamp@1', array( 'targets' => self::targets( array( array( 'productId' => 100 ) ) ) ) );
		$page = $this->report(
			'mat',
			self::definition(
				'mat@1',
				array(
					'replaces' => 'lamp',
					'targets'  => self::targets( array( array( 'variationId' => 101 ), array( 'productId' => 850 ) ) ),
				)
			)
		);

		$this->assertSame( array( array( 100, 101, 'added', 'lamp@1', 'mat@1' ), array( 850, null, 'added', '', 'mat@1' ) ), self::rows( $page ) );
		$this->assertSame( array( 'removed', 1000, null ), self::prices( $page->rows[0] )['mounting/fitted/clip#810'] );
		$this->assertArrayNotHasKey( 'mounting/loose/clip#810', self::prices( $page->rows[0] ), 'It costs the same in both.' );
	}

	public function test_hosts_that_nobody_could_buy(): void {
		$this->patch_catalog(
			array(
				300 => array( 'salesMode' => 'component_only' ),
				810 => array( 'publication' => 'draft' ),
				400 => array( 'sku' => '' ),
			)
		);
		DefinitionStore::publish(
			'mat@1',
			array(
				'id'      => 'same',
				'targets' => self::targets( array( array( 'productId' => 500 ) ) ),
			)
		);
		$document = json_decode( DefinitionStore::fixture( 'mat@1', array( 'targets' => self::targets( array( array( 'productType' => 'simple' ) ), array( array( 'productId' => 810 ) ) ) ) ) );

		$document->nodes[0]->required = true;
		$found                        = array();

		foreach ( $this->report( 'mat', Definition::from_data( $document ) )->rows as $row ) {
			$found[ $row->product_id ] = array_map( static fn( Issue $issue ): string => "{$issue->error->value} {$issue->path}", $row->issues );
		}

		$no_clip = 'no_valid_choice mounting';
		$this->assertSame( array( 'component_only host', $no_clip ), $found[300] );
		$this->assertSame( array( 'missing_sku host', $no_clip ), $found[400] );
		$this->assertSame( array( $no_clip ), $found[850] );
		$this->assertContains( 'id_collision same/nodes/0/id', $found[500] );
		$this->assertArrayNotHasKey( 810, $found );

		// Two for the same place.
		foreach ( array( 'wide' => null, 'one' => 'wide' ) as $id => $replaces ) { // phpcs:ignore WordPress.Arrays.ArrayDeclarationSpacing.AssociativeArrayFound -- Short.
			DefinitionStore::publish(
				'lamp@1',
				array(
					'id'       => $id,
					'replaces' => $replaces,
					'targets'  => self::targets( array( array( 'productId' => 850 ) ) ),
				)
			);
		}

		$page = $this->report(
			'mat',
			self::definition(
				'mat@1',
				array(
					'replaces' => 'wide',
					'targets'  => self::targets( array( array( 'productId' => 850 ) ) ),
				)
			)
		);
		$this->assertSame( array( 'ambiguous_replacement', 'ambiguous_replacement' ), array_map( static fn( Issue $issue ): string => $issue->error->value, $page->rows[0]->issues ) );
	}

	public function test_a_report_in_parts_is_the_whole_report(): void {
		$tag = wp_insert_term( 'Tagged', 'product_tag' )['term_id'];

		foreach ( array( 100, 300, 400, 500, 800, 810, 850 ) as $id ) {
			wp_set_object_terms( $id, $tag, 'product_tag' );
		}

		$definition = self::definition( 'mat@1', array( 'targets' => self::targets( array( array( 'tag' => $tag ) ), array( array( 'productId' => 400 ) ) ) ) );
		$whole      = $this->report( 'mat', $definition );
		$rows       = array();
		$cursor     = 0;
		$basis      = null;
		$sizes      = array();

		do {
			$page    = $this->report( 'mat', $definition, $cursor, 2, $basis );
			$rows    = array( ...$rows, ...$page->rows );
			$cursor  = $page->next;
			$basis   = $page->basis;
			$sizes[] = count( $page->rows );
		} while ( null !== $cursor );

		$this->assertSame( array( 100, 300, 500, 800, 810, 850 ), array_column( $rows, 'product_id' ) );
		$this->assertEquals( $whole->rows, $rows );
		$this->assertSame( array( 2, 1, 2, 1 ), $sizes );

		// Somebody publishes in between.
		DefinitionStore::publish( 'lamp@1' );

		try {
			$this->report( 'mat', $definition, 300, 2, $basis );
			$this->fail( 'Two states of the store were mixed.' );
		} catch ( Refused $refused ) {
			$this->assertSame( IssueCode::StaleRevision, $refused->error );
		}
	}

	public function test_a_damaged_definition_can_be_reported(): void {
		DefinitionStore::publish( 'mat@1' );
		$GLOBALS['wpdb']->query( 'UPDATE `' . Database::table( 'revisions' ) . '` SET document = LEFT( document, 40 )' ); // phpcs:ignore WordPress.DB.PreparedSQL

		$page = $this->report( 'mat', self::definition( 'mat@1', array( 'revision' => 2 ) ) );
		$this->assertSame( array( array( 850, null, 'kept', 'mat@1', 'mat@2' ) ), self::rows( $page ) );
		$this->assertSame( array( array() ), array_column( $page->rows, 'issues' ) );

		$other = $this->report( 'lamp', self::definition( 'lamp@1', array( 'targets' => self::targets( array( array( 'productId' => 850 ) ) ) ) ) );
		$this->assertSame( 'product_unavailable', $other->rows[0]->issues[0]->error->value );
	}

	private function report( string $id, ?Definition $after, int $cursor = 0, int $limit = ImpactReport::PAGE, ?string $basis = null ): ImpactPage {
		$database = DefinitionStore::database();

		return ( new ImpactReport( $database, new SnapshotBuilder( $database ), new Evaluator() ) )->page( $id, $after, $cursor, $limit, $basis );
	}

	/**
	 * @param array<string, mixed> $changes
	 */
	private static function definition( string $key, array $changes ): Definition {
		return Definition::from_json( DefinitionStore::fixture( $key, $changes ) );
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
	 * @return list<array{int, int|null, string, string, string}>
	 */
	private static function rows( ImpactPage $page ): array {
		return array_map( static fn( ImpactRow $row ): array => array( $row->product_id, $row->variation_id, $row->change, $row->before, $row->after ), $page->rows );
	}

	/**
	 * @return array<string, array{string, int|null, int|null}>
	 */
	private static function prices( ImpactRow $row ): array {
		$found = array();

		foreach ( $row->prices as $price ) {
			$found[ $price['path'] . '#' . ( $price['variationId'] ?? $price['productId'] ) ] = array( $price['change'], $price['before'], $price['after'] );
		}

		return $found;
	}
}
