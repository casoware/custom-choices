<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportPlan;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\SourceGroup;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use stdClass;

/** The cases of the import, through the module that the screen uses. */
#[Group( 'Q13' )]
final class ImportVectorsTest extends StoreTestCase {
	/** Of posts, products, their metadata and definitions; the notes of the import itself do not count. */
	private const STATE = array(
		'SELECT ID, post_status, post_modified FROM %1$sposts WHERE post_type IN ("product", "product_variation") ORDER BY ID',
		'SELECT meta_id, post_id, meta_key, meta_value FROM %1$spostmeta WHERE meta_key <> "_cwchoice_import" ORDER BY meta_id',
		'SELECT object_id, term_taxonomy_id FROM %1$sterm_relationships ORDER BY object_id, term_taxonomy_id',
		'SELECT * FROM %1$scwchoice_definitions ORDER BY id',
		'SELECT * FROM %1$scwchoice_revisions ORDER BY definition_id, revision',
	);

	/** @return array<string, array{Vector}> */
	public static function vectors(): array {
		return Vectors::for_test( 'tests/integration/ImportVectorsTest.php::test_a_vector_of_the_import' );
	}

	#[DataProvider( 'vectors' )]
	public function test_a_vector_of_the_import( Vector $vector ): void {
		$this->act_as( 'manager' );
		$this->patch_catalog( array_intersect_key( $vector->catalog, array_flip( array( 800, 850 ) ) ) );
		ImportStore::put_all( $vector->legacy );
		$importer = ImportStore::review( $vector->legacy );
		$found    = array();

		foreach ( $vector->actions as $action ) {
			$before = self::state();
			$owned  = self::owned();

			try {
				$found = $this->run_action( $importer, $vector, $action ) + $found;
			} catch ( ImportRefused $refused ) {
				$found['error'] = $refused->problems[0]->error->value;
			}

			$found['writes'] = count( array_diff_assoc( self::state(), $before ) );

			foreach ( self::owned() as $name => $count ) {
				$found[ "additional$name" ] = $count - $owned[ $name ];
			}
		}

		$hosts                       = array_column( $importer->plan()->hosts, 'facts', 'id' );
		$found['visibilityChanges']  = count( array_filter( array_intersect_key( $vector->catalog, $hosts ), static fn( array $row, int $id ): bool => wc_get_product( $id )->get_catalog_visibility() !== $row['visibility'], ARRAY_FILTER_USE_BOTH ) );
		$found['publicationChanges'] = count( array_filter( array_intersect_key( $vector->catalog, $hosts ), static fn( array $row, int $id ): bool => get_post_status( $id ) !== ( $row['publication'] ?? 'publish' ), ARRAY_FILTER_USE_BOTH ) );

		$this->assertSame( $vector->expect, array_intersect_key( array_replace( $vector->expect, $found ), $vector->expect ) );
		$this->assertSame( array(), array_diff_key( $vector->expect, $found ), 'Nothing is asserted that was not measured.' );
	}

	/** S14 has its own source: one paid option for which nobody chose a product. */
	public function test_a_paid_option_without_a_product_creates_nothing(): void {
		$vector = Vectors::get( 'S14' );
		$input  = $vector->inputs[0];
		$row    = array(
			'host'      => '800',
			'fieldId'   => '90000000000000027',
			'required'  => false,
			'default'   => '',
			'options'   => array( array( $input->legacyOption, sprintf( '%d.%02d', intdiv( $input->priceMinor, 100 ), $input->priceMinor % 100 ), 1 ) ),
			'priceType' => 'quantity_based',
		);

		$this->act_as( 'manager' );
		ImportStore::put( 800, array( ImportStore::group( $row ) ) );
		$importer = ImportStore::open();
		$importer->use_store();
		$importer->declare_scope( 'confirmed_empty' );
		$before = self::state();
		$plan   = $importer->plan();

		$this->assertSame( array( $vector->expect['error'] ), array_map( static fn( Problem $problem ): string => $problem->error->value, $plan->issues() ) );

		try {
			$importer->approve( array( 800 => $plan->host( 800 )->digest ) );
			$this->fail( 'It was approved.' );
		} catch ( ImportRefused $refused ) {
			$this->assertSame( $vector->expect['error'], $refused->problems[0]->error->value );
		}

		try {
			$importer->apply( array( 800 ) );
			$this->fail( 'It was applied.' );
		} catch ( ImportRefused $refused ) {
			$this->assertSame( 'unmapped_component', $refused->problems[0]->error->value );
		}

		$this->assertSame( $before, self::state(), 'No product, no definition, nothing published.' );
	}

	/**
	 * @return array<string, mixed> What the vector can ask about.
	 */
	private function run_action( Importer $importer, Vector $vector, string|stdClass $action ): array {
		if ( $action instanceof stdClass ) {
			$this->assertSame( 'swap options 0 and 1 on host 800', $action->changeLegacy );
			$row            = $vector->legacy['groups'][0];
			$row['options'] = array( $row['options'][1], $row['options'][0], $row['options'][2] );
			ImportStore::put( 800, array( ImportStore::group( $row ) ) );

			return array();
		}

		if ( str_starts_with( $action, 'activate:' ) ) {
			if ( $vector->context['legacyStillCharging'] ?? false ) {
				// Another plugin still hands out the groups, wherever it has them from.
				$groups = array( ImportStore::group( $vector->legacy['groups'][0] ) );
				add_filter( 'get_post_metadata', static fn( mixed $value, int $id, string $key ): mixed => 800 === $id && ImportStore::LEGACY === $key ? array( $groups ) : $value, 10, 3 );
			}

			$importer->activate( (int) substr( $action, strlen( 'activate:' ) ) );

			return array();
		}

		$plan = $importer->plan();

		switch ( $action ) {
			case 'approveImport':
				$importer->approve( array_column( $plan->in_state( PlannedHost::MAPPED ), 'digest', 'id' ) );
				return array();
			case 'applyImport':
				$importer->apply();
				return array();
			case 'importDryRun':
				return self::describe( $plan );
			case 'importParity':
				return self::parity( $plan );
			default:
				$this->fail( "No action $action" );
		}
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function describe( ImportPlan $plan ): array {
		$groups = array_merge( ...array_map( static fn( PlannedHost $host ): array => $host->source->groups, $plan->hosts ) );
		$stock  = array();

		foreach ( $plan->hosts as $host ) {
			if ( null !== $host->facts?->pool ) {
				$stock[ (string) $host->id ] = $host->facts->pool->quantity;
			}
		}

		return array(
			'groups'          => count( $groups ),
			'keys'            => array_column( $groups, 'key' ),
			'defaultIndexes'  => array_column( $groups, 'default_index' ),
			'disabledIndexes' => array_map( static fn( SourceGroup $group ): array => $group->hidden_indexes(), $groups ),
			'globalTargets'   => count( array_filter( $plan->hosts, static fn( PlannedHost $host ): bool => array() !== $host->global_ids ) ),
			'optOuts'         => self::texts( array_filter( $plan->hosts, static fn( PlannedHost $host ): bool => $host->source->excludes_global ) ),
			'hostStock'       => $stock,
			'mappedHosts'     => self::texts( $plan->in_state( PlannedHost::MAPPED ) ),
			'blockedHosts'    => self::texts( $plan->in_state( PlannedHost::BLOCKED ) ),
			'reportOnlyHosts' => self::texts( $plan->in_state( PlannedHost::REPORT_ONLY ) ),
			'issues'          => array_map(
				static fn( Problem $problem ): array => array(
					'error' => $problem->error->value,
					'path'  => $problem->path,
				),
				$plan->issues()
			),
		);
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function parity( ImportPlan $plan ): array {
		$found = array(
			'cases'         => 0,
			'sumMinorUnits' => 0,
			'casesByHost'   => array(),
			'incomplete'    => false,
		);

		foreach ( $plan->hosts as $host ) {
			self::assertSame( array(), $host->prices->differences );
			$found['cases']                             += $host->prices->cases;
			$found['sumMinorUnits']                     += $host->prices->old_sum;
			$found['casesByHost'][ (string) $host->id ]  = $host->prices->cases;
			$found['incomplete']                         = $found['incomplete'] || $host->prices->is_incomplete();
			self::assertSame( $host->prices->old_sum, $host->prices->new_sum );
		}

		return $found;
	}

	/**
	 * @param array<PlannedHost> $hosts
	 * @return list<string>
	 */
	private static function texts( array $hosts ): array {
		return array_map( strval( ... ), array_column( $hosts, 'id' ) );
	}

	/**
	 * @return list<string>
	 */
	private static function state(): array {
		return array_map( static fn( string $sql ): string => hash( 'sha256', (string) wp_json_encode( $GLOBALS['wpdb']->get_results( sprintf( $sql, $GLOBALS['wpdb']->prefix ) ) ) ), self::STATE );
	}

	/**
	 * @return array{Definitions: int, Bindings: int, Charges: int}
	 */
	private static function owned(): array {
		$drafts = $GLOBALS['wpdb']->get_col( "SELECT draft FROM {$GLOBALS['wpdb']->prefix}cwchoice_definitions" );
		$text   = implode( '', $drafts );

		return array(
			'Definitions' => count( $drafts ),
			'Bindings'    => substr_count( $text, '"role"' ),
			'Charges'     => substr_count( $text, '"amount"' ),
		);
	}
}
