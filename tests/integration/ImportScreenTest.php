<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Admin\ImportForm;
use Casoware\CustomChoices\Admin\ImportText;
use Casoware\CustomChoices\Engine\IssueCode;
use Casoware\CustomChoices\Import\CsvReader;
use Casoware\CustomChoices\Import\Decision;
use Casoware\CustomChoices\Import\Importer;
use Casoware\CustomChoices\Import\ImportRefused;
use Casoware\CustomChoices\Import\PlanCsv;
use Casoware\CustomChoices\Import\Problem;
use Casoware\CustomChoices\Import\Unreadable;
use Casoware\CustomChoices\Tests\Support\ImportStore;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\Group;

/** What only the import screen needs of the import. */
#[Group( 'Q13' )]
final class ImportScreenTest extends StoreTestCase {
	private const FIELD = '90000000000000027';

	private Importer $importer;

	protected function setUp(): void {
		parent::setUp();
		$this->act_as( 'manager' );
		ImportStore::put_all( Vectors::get( 'V21' )->legacy );
		$this->importer = ImportStore::open();
	}

	/** The nonce is right, so that only the capability can refuse the request. */
	public function test_the_forms_are_for_staff_only(): void {
		$this->add_editor();

		foreach ( array(
			'customer' => false,
			'editor'   => false,
			'manager'  => true,
		) as $login => $is_allowed ) {
			$this->next_request( $login );
			$_POST    = array(
				'do'       => 'none',
				'_wpnonce' => wp_create_nonce( ImportForm::nonce( 'none', 0 ) ),
			);
			$_REQUEST = $_POST; // phpcs:ignore WordPress.Security.NonceVerification -- The test is the form.
			$answer   = $this->capture( static fn() => do_action( 'admin_post_' . ImportForm::ACTION ) ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals -- As admin-post.php does.
			$this->assertSame( $is_allowed, null !== $answer['redirect'], $login );
		}
	}

	public function test_a_product_is_found_by_its_sku_or_id_and_never_guessed(): void {
		$ids = array_map( fn( string $text ): int => $this->importer->part( $text )->product->id, array( 'DEMO-CLIP', 'demo-clip', '#810', '810', '#831' ) );
		$this->assertSame( array( 810, 810, 810, 810, 831 ), $ids );

		// A number is a SKU first.
		$this->patch_catalog( array( 820 => array( 'sku' => '810' ) ) );
		$this->assertSame( array( 820, 810 ), array( $this->importer->part( '810' )->product->id, $this->importer->part( '#810' )->product->id ) );

		// Some tools give two products one SKU.
		update_post_meta( 840, '_sku', 'DEMO-CLIP' );
		$GLOBALS['wpdb']->update( $GLOBALS['wpdb']->wc_product_meta_lookup, array( 'sku' => 'DEMO-CLIP' ), array( 'product_id' => 840 ) );
		wp_trash_post( 850 );

		foreach ( array(
			'DEMO'      => 'part_missing',
			'Demo Clip' => 'part_missing',
			'#999999'   => 'part_missing',
			'#850'      => 'part_missing',
			'%'         => 'part_missing',
			'DEMO-CLIP' => 'repeated_sku',
		) as $text => $reason ) {
			try {
				$this->importer->part( $text );
				$this->fail( "$text was found." );
			} catch ( ImportRefused $refused ) {
				$this->assertSame( $reason, $refused->problems[0]->reason );
			}
		}
	}

	public function test_a_decision_for_many_products_touches_only_open_options_that_are_the_same(): void {
		$row = Vectors::get( 'V21' )->legacy['groups'][0];
		ImportStore::put( 810, array( ImportStore::group( $row ) ) );
		ImportStore::put( 820, array( ImportStore::group( array( 'options' => array( array( 'Loose', '4.50', 1 ), array( 'Loose', '4.00', 0 ) ) ) + $row ) ) );
		$this->importer->decide( 850, array( self::FIELD => array( 1 => Decision::part( 'Loose', 840, null, 'installed' ) ) ) );
		$option = $this->importer->plan( array( 800 ) )->host( 800 )->source->groups[0]->options[1];

		// 810 is the part, 820 has other amounts or a hidden option, and 850 is decided.
		$this->assertSame( array( 800 ), $this->importer->decide_alike( $option, Decision::part( 'Loose', 810, null, 'loose' ) ) );
		$mapping = $this->importer->states( array( 800, 850 ) );
		$this->assertSame( array( 1 ), array_keys( $mapping[800]->record->mapping[ self::FIELD ] ) );
		$this->assertSame( 840, $mapping[850]->record->mapping[ self::FIELD ][1]->product_id );
	}

	public function test_the_table_is_safe_in_a_spreadsheet_and_complete(): void {
		$labels = array( '=1+1', '+2', '-3', '@SUM(A1)', "\t=4", ' =5', 'Five, "six"' );
		$group  = ImportStore::group( array( 'options' => array_map( static fn( string $label ): array => array( $label, '', 1 ), $labels ) ) + Vectors::get( 'V21' )->legacy['groups'][0], array( 'name' => '=cmd' ) );
		ImportStore::put( 800, array( $group ) );
		ImportStore::put( 850, 'broken' );
		$text = PlanCsv::of( $this->importer->plan(), ImportText::problem( ... ) );
		$file = tmpfile();
		fwrite( $file, substr( $text, 3 ) );
		rewind( $file );
		$rows = array();

		while ( is_array( $row = fgetcsv( $file, null, ',', '"', '' ) ) ) { // phpcs:ignore Generic.CodeAnalysis.AssignmentInCondition
			$rows[] = $row;
		}

		$this->assertSame( array( 21 ), array_values( array_unique( array_map( count( ... ), $rows ) ) ) );
		$this->assertSame( array( "'=1+1", "'+2", "'-3", "'@SUM(A1)", "'\t=4", "' =5", 'Five, "six"' ), array_column( array_slice( $rows, 1, 7 ), 9 ) );
		$this->assertSame( "'=cmd", $rows[1][6] );
		$this->assertSame( array( 'id:' . self::FIELD, 'Say what this option is.' ), array( $rows[1][5], $rows[1][19] ) );
		$this->assertSame( array( '850', 'The stored dropdowns do not have the expected form. Save them again in the other plugin.' ), array( $rows[8][0], $rows[8][19] ) );
	}

	/** Every reason in the code has words of its own, except those about data that no plugin has written. */
	public function test_every_reason_has_words(): void {
		$code = '';

		foreach ( (array) glob( dirname( __DIR__, 2 ) . '/src/Import/*.php' ) as $file ) {
			$code .= file_get_contents( (string) $file );
		}

		preg_match_all( "/(?:because|Problem)\\([^;]*?'([a-z]+_[a-z_]+|quotes|object|encoding|gone|paused|switched|incomplete|undecided)'/", $code, $found );
		$this->assertGreaterThan( 25, count( array_unique( $found[1] ) ) );
		$unspecific = array_filter(
			array_unique( $found[1] ),
			static fn( string $reason ): bool => str_contains( ImportText::problem( new Problem( IssueCode::OwnerConflict, '', $reason ) ), 'do not have the expected form' )
		);
		sort( $unspecific );
		$this->assertSame( array( 'bad_key', 'not_a_flag', 'not_a_group', 'not_a_list', 'not_a_text', 'not_an_option', 'not_serialized', 'repeated_key', 'trailing_data' ), $unspecific );
	}

	public function test_an_error_in_a_file_names_its_place(): void {
		try {
			CsvReader::read( "ID,Meta: _product_addons\n1,a,b\n" );
			$this->fail( 'It was read.' );
		} catch ( Unreadable $error ) {
			$this->assertSame( 'A row has more cells than there are columns. (row 2)', ImportText::unreadable( $error ) );
		}
	}
}
