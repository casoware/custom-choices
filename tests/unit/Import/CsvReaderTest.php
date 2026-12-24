<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Import;

use Casoware\CustomChoices\Import\CsvReader;
use Casoware\CustomChoices\Import\Unreadable;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group( 'Q13' )]
final class CsvReaderTest extends TestCase {
	public function test_the_product_file_of_woocommerce(): void {
		$text = (string) file_get_contents( Vectors::FOLDER . '/import/products.csv' );
		$this->assertStringStartsWith( "\u{FEFF}ID,", $text );
		$products = CsvReader::read( $text );

		$this->assertSame( array( array( 800, 'DEMO-LAMP', 2, false ), array( 850, 'DEMO-MAT', 4, true ) ), array_map( static fn( array $product ): array => array( $product['id'], $product['sku'], $product['row'], $product['excludes_global'] ), $products ) );
		$this->assertStringContainsString( "s:26:\"Choose, \"once\"\nand for all\";", $products[0]['text'], 'Quotes, commas and line breaks are as in the shop.' );
		$this->assertStringStartsWith( '[{"name"', $products[1]['text'] );
	}

	public function test_a_small_file(): void {
		$expected = array(
			array(
				'id'              => 7,
				'sku'             => '-A1',
				'text'            => '[]x',
				'excludes_global' => false,
				'row'             => 3,
			),
		);

		// Names in another language and order, an empty row, a protected cell, no line break at the end.
		$this->assertSame( $expected, CsvReader::read( "Name,Méta : _product_addons,id,sku\n\n\"a\nb\",\"[]x\",7,'-A1" ) );
	}

	/**
	 * @return array<string, array{string, string, int|null, string}>
	 */
	public static function malformed(): array {
		$head = "ID,SKU,Meta: _product_addons\n";

		return array(
			'nothing'                  => array( '', 'empty_file', null, '' ),
			'no ID'                    => array( "SKU,Meta: _product_addons\n", 'missing_column', 1, 'ID' ),
			'no dropdowns'             => array( "ID,SKU\n", 'missing_column', 1, 'Meta: _product_addons' ),
			'semicolons'               => array( "ID;SKU;Meta: _product_addons\n", 'missing_column', 1, 'ID' ),
			'a column twice'           => array( "ID,ID,Meta: _product_addons\n", 'repeated_column', 1, 'ID' ),
			'Latin 1'                  => array( "{$head}1,a,\xE4\n", 'encoding', null, '' ),
			'UTF-16'                   => array( "\xFF\xFEI\0D\0", 'encoding', null, '' ),
			'zero bytes'               => array( "{$head}1,a,b\0\n", 'encoding', null, '' ),
			'a quote that never ends'  => array( "{$head}1,a,\"b\n2,a,b\n", 'quotes', 2, '' ),
			'text after a quote'       => array( "{$head}1,a,\"b\"c\n", 'quotes', 2, '' ),
			'a quote inside a cell'    => array( "{$head}1,a,b\"c\"\n", 'quotes', 2, '' ),
			'too many cells'           => array( "{$head}1,a,b\n2,a,b,c\n", 'too_many_cells', 3, '' ),
			'an ID as text'            => array( "{$head}id:1,a,b\n", 'bad_product_id', 2, 'ID' ),
			'an ID from a spreadsheet' => array( "{$head}1E+05,a,b\n", 'bad_product_id', 2, 'ID' ),
			'a product twice'          => array( "{$head}1,a,b\n1,a,c\n", 'repeated_product', 3, 'ID' ),
		);
	}

	#[DataProvider( 'malformed' )]
	public function test_a_malformed_file_is_refused_with_its_place( string $text, string $reason, ?int $row, string $column ): void {
		try {
			CsvReader::read( $text );
			$this->fail( 'It was read.' );
		} catch ( Unreadable $error ) {
			$this->assertSame( array( $reason, $row, $column ), array( $error->reason, $error->row, $error->property ) );
		}
	}

	public function test_a_cell_with_many_quotes_does_not_exhaust_the_reader(): void {
		$text = str_repeat( 'a"', 200000 );
		$this->assertSame( $text, CsvReader::read( "ID,Meta: _product_addons\n1,\"" . str_replace( '"', '""', $text ) . "\"\n" )[0]['text'] );
	}
}
