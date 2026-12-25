<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Admin\PickListFile;
use Casoware\CustomChoices\Fulfillment\OrderSheet;
use Casoware\CustomChoices\Fulfillment\PickLine;
use Casoware\CustomChoices\Fulfillment\Unlisted;
use PHPUnit\Framework\Attributes\DataProvider;
use WC_DateTime;

/** The CSV file: what comes in comes out again, and nothing in it is a formula. */
final class PickListFileTest extends StoreTestCase {
	#[DataProvider( 'cells' )]
	public function test_a_text_never_runs( string $text, string $expected ): void {
		$rows = self::read( array( self::sheet( array( self::line( sku: $text, name: $text, details: array( $text ) ) ) ) ) );

		$this->assertCount( 2, $rows );
		$this->assertSame( array( $expected, $expected, $expected ), array_slice( $rows[1], 3, 3 ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function cells(): array {
		return array(
			'plain'                       => array( 'Cable', 'Cable' ),
			'quotes, commas, semicolons'  => array( 'Cable 3" "long", red; new', 'Cable 3" "long", red; new' ),
			'line breaks'                 => array( "one\r\ntwo", "one\r\ntwo" ),
			'a backslash before a quote'  => array( 'a\\"b', 'a\\"b' ),
			'letters of other languages'  => array( "\u{5e2f} \u{e9} \u{1f600}", "\u{5e2f} \u{e9} \u{1f600}" ),
			'signs in the middle'         => array( 'A-1 + B=2 @home', 'A-1 + B=2 @home' ),
			'digits with a zero in front' => array( '00123', '00123' ),
			'equals'                      => array( '=1+1', "'=1+1" ),
			'plus'                        => array( '+1', "'+1" ),
			'minus'                       => array( '-1', "'-1" ),
			'at'                          => array( '@SUM(A1)', "'@SUM(A1)" ),
			'tab'                         => array( "\tx", "'\tx" ),
			'carriage return'             => array( "\rx", "'\rx" ),
			'behind white space'          => array( " \u{a0}=1", "' \u{a0}=1" ),
			'behind a tab'                => array( "\t=1", "'\t'=1" ),
			'wide'                        => array( "\u{ff1d}1", "'\u{ff1d}1" ),
			'on the next line'            => array( "a\n=1", "a\n'=1" ),
			'where some split again'      => array( 'a;=1', "a;'=1" ),
			'in quotes'                   => array( '"=1', '"=1' ),
			'broken text'                 => array( "=1\xff", "'=1\u{fffd}" ),
		);
	}

	public function test_numbers_stay_numbers(): void {
		$file = implode( '', iterator_to_array( PickListFile::rows( array( self::sheet( array( self::line( units: 12 ), self::line( units: 2.5 ) ) ) ) ), false ) );

		$this->assertStringContainsString( "\r\n\"7\",\"2026-12-24\",12,\"SKU\"", $file );
		$this->assertStringContainsString( "\r\n\"7\",\"2026-12-24\",2.5,\"SKU\"", $file );
		$this->assertStringStartsWith( "\u{feff}\"Order\",\"Date\",\"Units\",", $file );
	}

	public function test_an_order_without_a_line_has_a_row_that_says_why(): void {
		$rows = self::read(
			array(
				self::sheet( array(), array( 'There is nothing to pick for this order.', '=2' ) ),
				new Unlisted( '9', 'on-hold' ),
				self::sheet( array( self::line(), self::line() ), array( 'Look here' ) ),
			)
		);

		$this->assertSame( array( '7', '2026-12-24', '0', '', '', '', '', '', '', "There is nothing to pick for this order.\n'=2", '1', '', '', '' ), $rows[1] );
		$this->assertSame( array( '9', '', '0', '', '', '', '', '', '', 'Order #9 is not on the list, because its status is "On hold". Listed are: Processing, Completed.', '', '', '', '' ), $rows[2] );
		// Whoever sorts the rows does not lose the note.
		$this->assertSame( array( 'Look here', 'Look here' ), array_column( array_slice( $rows, 3 ), 9 ) );
	}

	/**
	 * As a program that follows RFC 4180 reads it.
	 *
	 * @param list<OrderSheet|Unlisted> $sheets
	 * @return list<list<string>>
	 */
	private static function read( array $sheets ): array {
		$stream = fopen( 'php://memory', 'w+' );

		foreach ( PickListFile::rows( $sheets ) as $row ) {
			fwrite( $stream, $row );
		}

		rewind( $stream );
		$rows = array();

		while ( true ) {
			$row = fgetcsv( $stream, null, ',', '"', '' );

			if ( false === $row ) {
				return $rows;
			}

			$rows[] = $row;
		}
	}

	/**
	 * @param list<PickLine> $lines
	 * @param list<string>   $notes
	 */
	private static function sheet( array $lines, array $notes = array() ): OrderSheet {
		return new OrderSheet( '7', new WC_DateTime( '2026-12-24 12:00:00' ), 'processing', $lines, array(), $notes, 1 );
	}

	/**
	 * @param list<string> $details
	 */
	private static function line( string $sku = 'SKU', string $name = 'Name', array $details = array(), int|float $units = 1 ): PickLine {
		return new PickLine( '', '', '', '', '', null, 1, 0, $sku, $name, $details, $units, 0, false, true, '' );
	}
}
