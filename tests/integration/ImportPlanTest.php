<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Import\CsvReader;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportPlan;
use Casoware\CustomChoices\Import\PlannedHost;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\Unreadable;
use Casoware\CustomChoices\Import\WorkingImport;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Support\Witness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/** The plan that a reviewer sees, and the comparison of prices in it. */
#[Group( 'Q13' )]
final class ImportPlanTest extends StoreTestCase {
	private const FIELD = '90000000000000027';

	/** @var array<string, mixed> */
	private array $legacy;

	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
		$this->legacy = Vectors::get( 'V21' )->legacy;
		ImportStore::put_all( $this->legacy );
	}

	public function test_the_same_input_gives_the_same_bytes(): void {
		$importer = ImportStore::review( $this->legacy );
		$json     = $importer->plan()->to_json();
		wp_cache_flush();

		$this->assertSame( $json, ImportStore::open()->plan()->to_json() );

		$plan = json_decode( $json, true );
		$this->assertSame( array( 'casoware-custom-choices/import-plan', ImportPlan::VERSION, 'store', 2 ), array( $plan['format'], $plan['version'], $plan['source']['format'], $plan['source']['hosts'] ) );
		$this->assertSame(
			array(
				'declared' => 'confirmed_empty',
				'groups'   => 0,
				'parity'   => true,
			),
			$plan['globalScope']
		);

		$host = $plan['hosts'][0];
		$this->assertSame( array( 'published', '5', 'casoware-custom-choices' ), array( $host['host']['visibility'], (string) $host['host']['stock'], $host['priceOwner']['after'] ) );
		$this->assertSame( array( 'n_', 'd_' ), array( substr( $host['groups'][0]['nodeId'], 0, 2 ), substr( $host['definition']['id'], 0, 2 ) ) );
		$this->assertSame( array( '0', 0, true ), array( $host['groups'][0]['rawDefault'], $host['groups'][0]['default'], $host['groups'][0]['required'] ) );

		$loose = $host['groups'][0]['options'][1];
		$this->assertSame( array( 'Loose', '4.00', 'quantity_based', array(), 'DEMO-CLIP', 3, true, false ), array( $loose['rawLabel'], $loose['price'], $loose['priceType'], $loose['candidates'], $loose['part']['sku'], $loose['part']['stock'], $loose['part']['stockIsNew'], $loose['part']['taxDiffers'] ) );
		$this->assertSame(
			array(
				'answers'     => array( 1 ),
				'attributes'  => array( 'pa_mount' => 'desk' ),
				'new'         => array( 3400, 6800 ),
				'old'         => array( 3400, 6800 ),
				'variationId' => 801,
			),
			$host['prices']['selections'][1],
			'Amounts for one unit and for two.'
		);
	}

	public function test_a_decision_is_about_a_label_and_not_about_a_place(): void {
		$importer = ImportStore::review( $this->legacy );
		$row      = $this->legacy['groups'][0];
		$options  = array( array( 'Loose', '4.00', 1 ), array( 'Base', '', 1 ), array( 'Old', '8.00', 0 ) );
		ImportStore::put( 800, array( ImportStore::group( array( 'options' => $options ) + $row ) ) );
		$host = $importer->plan( array( 800 ) )->host( 800 );

		$this->assertSame( array(), $host->mapping );
		$this->assertSame( array( array( 'paid_without_part', array( 0 ) ), array( 'undecided', array( 1 ) ) ), self::reasons( $host ) );
	}

	public function test_suggestions_are_not_decisions(): void {
		$row = array( 'options' => array( array( 'Clip', '4.00', 1 ), array( 'Free', '0', 1 ) ) ) + $this->legacy['groups'][0];
		ImportStore::put( 800, array( ImportStore::group( $row ) ) );
		$host = ImportStore::open()->plan()->host( 800 );

		$this->assertSame( PlannedHost::BLOCKED, $host->state );
		$this->assertSame( array( array( 'paid_without_part', array( 0 ) ), array( 'undecided', array( 1 ) ) ), self::reasons( $host ) );
		$this->assertSame( array( 'DEMO-CLIP' ), array_column( $host->candidates['Clip'], 'sku' ) );
		$this->assertNull( $host->to_array()['groups'][0]['options'][0]['approved'] );
		$this->assertNull( $host->document );
	}

	/**
	 * @return array<string, array{Decision|null, string}> Decision about the paid option, and reason.
	 */
	public static function unusable(): array {
		return array(
			'nothing'                    => array( null, 'paid_without_part' ),
			'only an answer'             => array( Decision::answer( 'Loose' ), 'paid_without_part' ),
			'a part of the lamp'         => array( Decision::base( 'Loose' ), 'paid_without_part' ),
			'a product that is gone'     => array( Decision::part( 'Loose', 999999, null, 'loose' ), 'part_missing' ),
			'a variation of another one' => array( Decision::part( 'Loose', 810, 831, 'loose' ), 'part_missing' ),
			'a variation as a product'   => array( Decision::part( 'Loose', 831, null, 'loose' ), 'part_missing' ),
			'a product with variations'  => array( Decision::part( 'Loose', 830, null, 'loose' ), 'part_needs_variation' ),
			'a variation of any color'   => array( Decision::part( 'Loose', 830, 831, 'loose' ), 'part_open_attributes' ),
			'the lamp itself'            => array( Decision::part( 'Loose', 800, 801, 'loose' ), 'part_is_host' ),
		);
	}

	#[DataProvider( 'unusable' )]
	public function test_a_paid_option_needs_a_product_that_can_be_sold( ?Decision $decision, string $reason ): void {
		$importer = ImportStore::review( $this->legacy );
		$importer->decide( 800, array( self::FIELD => array_filter( array( Decision::base( 'Base' ), $decision ) ) ) );
		$host = $importer->plan( array( 800 ) )->host( 800 );

		$this->assertSame( array( array( $reason, array( 1 ) ) ), self::reasons( $host ) );
		$this->assertSame( 'unmapped_component', $host->problems[0]->error->value );
	}

	public function test_a_part_that_is_not_ready_is_named_and_may_be_repaired_until_the_switch(): void {
		$this->patch_catalog(
			array(
				810 => array(
					'salesMode'   => 'retail',
					'publication' => 'draft',
				),
			)
		);
		$host = ImportStore::review( $this->legacy )->plan( array( 800 ) )->host( 800 );

		$this->assertSame( PlannedHost::MAPPED, $host->state );
		$this->assertSame( array( 'product_unavailable', 'not_a_component' ), array_map( static fn( Problem $problem ): string => $problem->error->value, $host->problems ) );
	}

	public function test_the_shop_is_described_and_never_changed(): void {
		$this->patch_catalog(
			array(
				800 => array(
					'stock'  => 0,
					'status' => 'outofstock',
				),
			)
		);
		$plan = ImportStore::review( $this->legacy )->plan();

		$this->assertSame( array( 'unavailable', 'published' ), array( $plan->host( 800 )->visibility(), $plan->host( 850 )->visibility() ) );
		$this->assertSame( PlannedHost::MAPPED, $plan->host( 800 )->state, 'A product that is sold out keeps its options.' );
		$this->assertSame( 0, $plan->host( 800 )->to_array()['host']['stock'] );
	}

	public function test_groups_for_many_products_are_counted_and_matched(): void {
		$lamps   = wp_insert_term( 'Lamps', 'product_cat' )['term_id'];
		$ceiling = wp_insert_term( 'Ceiling', 'product_cat', array( 'parent' => $lamps ) )['term_id'];
		wp_set_object_terms( 800, array( $ceiling ), 'product_cat' );
		self::global_group( array( $lamps ) );
		$this->assertSame( array(), ImportStore::review( $this->legacy )->plan()->host( 800 )->global_ids, 'A category does not stand for the ones below it.' );
		wp_set_object_terms( 800, array( $lamps, $ceiling ), 'product_cat' );
		$importer = ImportStore::review( $this->legacy );

		$plan = $importer->plan();
		$this->assertSame( 1, $plan->global_count );
		$this->assertCount( 1, $plan->host( 800 )->global_ids );
		$this->assertSame( array(), $plan->host( 850 )->global_ids );
		$this->assertSame( array( 'scope_contradicted', 'global_group' ), array_column( $plan->issues(), 'reason' ), 'Somebody said that there are none.' );
		$this->assertFalse( json_decode( $plan->to_json(), true )['globalScope']['parity'] );
		$this->assertSame( 'unclear', $plan->host( 800 )->to_array()['priceOwner']['after'] );

		update_post_meta( 800, '_product_addons_exclude_global', '1' );
		$importer->declare_scope( ImportPlan::SUPPLIED );
		$this->assertSame( array(), $importer->plan()->issues(), 'The product wants none of them.' );

		self::global_group( null );
		$this->assertCount( 1, $importer->plan()->host( 850 )->global_ids );
		$importer->declare_scope( ImportPlan::UNKNOWN );
		$this->assertContains( 'scope_unknown', array_column( $importer->plan()->issues(), 'reason' ) );
	}

	public function test_a_difference_in_price_stops_the_host(): void {
		// The shop says 9.005 for one unit and 18.01 for two; a definition rounds each unit.
		update_post_meta( 850, '_price', '9.005' );
		update_post_meta( 850, '_regular_price', '9.005' );
		$host = ImportStore::review( $this->legacy )->plan( array( 850 ) )->host( 850 );

		$this->assertSame( array( 'price_differs' ), array_column( $host->problems, 'reason' ) );
		$this->assertSame( PlannedHost::BLOCKED, $host->state );
		$this->assertSame( array( array( 901, 1801 ), array( 901, 1802 ) ), array( $host->prices->differences[0]['old'], $host->prices->differences[0]['new'] ) );
	}

	public function test_prices_that_were_not_compared_are_counted(): void {
		$row     = $this->legacy['groups'][1];
		$options = array_map( static fn( int $index ): array => array( "Size $index", '0', 1 ), range( 0, 14 ) );
		$group   = ImportStore::group( array( 'options' => $options ) + $row );
		$map     = array_map( static fn( array $option ): Decision => Decision::answer( $option[0] ), $options );
		ImportStore::put( 850, array( $group, array( 'id' => '2' ) + $group, array( 'id' => '3' ) + $group ) );
		$importer = ImportStore::review( $this->legacy );
		$importer->decide(
			850,
			array(
				self::FIELD => $map,
				'2'         => $map,
				'3'         => $map,
			)
		);
		$prices = $importer->plan( array( 850 ) )->host( 850 )->prices;

		$this->assertSame( array( 2000, 16 ** 3 * 2, true, array() ), array( $prices->cases, $prices->possible, $prices->is_incomplete(), $prices->differences ) );

		foreach ( array( 0, 1, 2 ) as $at ) {
			$this->assertCount( 16, array_unique( array_map( static fn( array $selection ): string => (string) ( $selection['answers'][ $at ] ?? 'none' ), $prices->selections ) ), 'Every answer was compared at least once.' );
		}

		$this->assertSame( array( 'incomplete' ), array_column( $importer->plan( array( 850 ) )->issues(), 'reason' ) );
	}

	/** The second opinion is worth nothing when it comes from the same code. */
	public function test_old_prices_do_not_use_the_new_calculation(): void {
		$code = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/Import/LegacyPrices.php' );

		$this->assertDoesNotMatchRegularExpression( '/^use |\\\\(?:Engine|Quote|Cart|Catalog)\b/m', $code );
	}

	public function test_a_product_file_gives_the_same_plan_as_the_store(): void {
		// The file is of the same day as the store.
		$rows = CsvReader::read( (string) file_get_contents( Vectors::FOLDER . '/import/products.csv' ) );
		ImportStore::put( 800, $rows[0]['text'] );
		ImportStore::put( 850, $rows[1]['text'], true );

		$importer = ImportStore::review( $this->legacy );
		$store    = $importer->plan();
		self::use_fixture( $importer );
		$file = $importer->plan();

		$this->assertSame( array( 'csv', 'products.csv' ), array( $file->source_format, $file->source_name ) );
		$this->assertSame( array( array( PlannedHost::MAPPED, 2 ), array( PlannedHost::MAPPED, 4 ) ), array_map( static fn( PlannedHost $host ): array => array( $host->state, $host->source->row ), $file->hosts ) );
		$this->assertEquals( array_column( $store->hosts, 'document' ), array_column( $file->hosts, 'document' ) );

		// Of another day.
		ImportStore::put( 850, array( ImportStore::group( array( 'options' => array( array( 'Base', '5.00', 1 ) ) ) + $this->legacy['groups'][1] ) ), true );
		$this->patch_catalog( array( 800 => array( 'sku' => 'DEMO-LAMP-2' ) ) );
		$this->assertSame( array( 'other_sku', 'store_differs' ), array_column( $importer->plan()->issues(), 'reason' ) );
	}

	/**
	 * @return array<string, array{string, string, int, string}> Replacement in the file, reason, row, place.
	 */
	public static function broken_files(): array {
		return array(
			'an object'            => array( 's:17:""Mounting hardware"";', 'object', 2, '_product_addons' ),
			'a truncated ID'       => array( 'i:90000000000000027', 'truncated_id', 2, '_product_addons[0].id' ),
			'cut in the last cell' => array( '""quantity_based"", ""visibility"": 1}], ""id"": 90000000000000027}]"', 'quotes', 4, '' ),
		);
	}

	#[DataProvider( 'broken_files' )]
	public function test_a_malformed_file_changes_nothing( string $replaced, string $reason, int $row, string $place ): void {
		$importer = ImportStore::open();
		$importer->use_store();
		$text = (string) file_get_contents( Vectors::FOLDER . '/import/products.csv' );
		$new  = array(
			'object'       => str_replace( '"', '""', Witness::text() ),
			'truncated_id' => 'd:9.0E+16',
			'quotes'       => '',
		)[ $reason ];
		$text = 'quotes' === $reason ? substr( $text, 0, (int) strrpos( $text, $replaced ) ) : (string) preg_replace( '/' . preg_quote( $replaced, '/' ) . '/', $new, $text, 1 );

		$before = get_option( WorkingImport::OPTION );
		$tables = self::contents();

		Witness::$calls = array();

		try {
			$importer->use_file( 'products.csv', $text );
			$this->fail( 'It was read.' );
		} catch ( Unreadable $error ) {
			$this->assertSame( array( $reason, $row, $place ), array( $error->reason, $error->row, $error->property ) );
		}

		$this->assertSame( array(), Witness::$calls );
		$this->assertSame( $before, get_option( WorkingImport::OPTION ) );
		$this->assertSame( $tables, self::contents() );
	}

	/** Planning a product creates none of the objects in its metadata. WordPress would, for whoever asks it. */
	public function test_an_object_in_the_metadata_of_the_store_is_never_created(): void {
		$text = 'a:1:{i:0;' . Witness::text() . '}';
		ImportStore::put( 850, $text );
		wp_cache_flush();
		Witness::$calls = array();

		$importer = ImportStore::review( $this->legacy );
		$host     = $importer->plan()->host( 850 );
		$importer->plan()->to_json();

		$this->assertSame( array( PlannedHost::BLOCKED, 'object' ), array( $host->state, $host->problems[0]->reason ) );
		$this->assertSame( PlannedHost::MAPPED, $importer->plan()->host( 800 )->state, 'Other hosts are not concerned.' );
		$this->assertSame( array(), Witness::$calls );
		$this->assertSame( $text, ImportStore::raw( 850, ImportStore::LEGACY ) );
	}

	public function test_labels_and_help_lose_their_markup_only_in_the_definition(): void {
		$group = ImportStore::group(
			array( 'options' => array( array( 'A &amp; <b>B</b>', '', 1 ) ) ) + $this->legacy['groups'][1],
			array(
				'name'        => 'Größe <em>of</em> it',
				'description' => '<script>alert(1)</script><p>Read "this".</p>',
				'display'     => 'images',
			)
		);
		ImportStore::put( 850, array( $group ) );
		$importer = ImportStore::review( $this->legacy );
		$importer->decide( 850, array( self::FIELD => array( Decision::answer( 'A &amp; <b>B</b>' ) ) ) );
		$host = $importer->plan( array( 850 ) )->host( 850 );
		$node = $host->document->nodes[0];

		$this->assertSame( array( 'Größe of it', 'Read "this".', 'A & B', 'radio' ), array( $node->label, $node->help, $node->options[0]->label, $node->type ) );
		$this->assertSame( 'A &amp; <b>B</b>', $host->to_array()['groups'][0]['options'][0]['rawLabel'] );
	}

	private static function use_fixture( Importer $importer ): void {
		$importer->use_file( 'products.csv', (string) file_get_contents( Vectors::FOLDER . '/import/products.csv' ) );
	}

	/**
	 * @param list<int>|null $categories Null for all products.
	 */
	private static function global_group( ?array $categories ): void {
		$GLOBALS['wpdb']->insert(
			$GLOBALS['wpdb']->posts,
			array(
				'post_type'   => 'global_product_addon',
				'post_status' => 'publish',
				'post_title'  => 'For many',
			)
		);
		$id = $GLOBALS['wpdb']->insert_id;
		update_post_meta( $id, '_all_products', null === $categories ? '1' : '0' );
		wp_set_object_terms( $id, $categories ?? array(), 'product_cat' );
	}

	/**
	 * @return list<array{string, list<int>}>
	 */
	private static function reasons( PlannedHost $host ): array {
		return array_map( static fn( Problem $problem ): array => array( $problem->reason, $problem->options ), $host->problems );
	}

	private static function contents(): string {
		$tables = array( 'posts', 'postmeta', 'options', 'cwchoice_definitions', 'cwchoice_revisions' );

		return implode( ' ', array_map( static fn( string $table ): string => hash( 'sha256', (string) wp_json_encode( $GLOBALS['wpdb']->get_results( "SELECT * FROM {$GLOBALS['wpdb']->prefix}$table" ) ) ), $tables ) );
	}
}
