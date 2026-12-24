<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Import;

use Casoware\CustomChoices\Import\MetaValue;
use Casoware\CustomChoices\Import\SerializedReader;
use Casoware\CustomChoices\Import\Unreadable;
use Casoware\CustomChoices\Tests\Support\Witness;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group( 'Q13' )]
final class SerializedReaderTest extends TestCase {
	public function test_it_reads_what_php_writes(): void {
		$values = array(
			array(),
			array(
				'text'   => "quotes \"; and } and\nlines",
				'umlaut' => 'Größe ✓',
				'yes'    => true,
				'no'     => false,
				'zero'   => 0,
				'minus'  => -12,
				'large'  => 90000000000000027,
				'price'  => 4.5,
				'small'  => 0.1,
				'empty'  => '',
				'lists'  => array( array( 1, 2 ), array( 'a' => array() ) ),
				-3       => 'negative key',
			),
			'text',
			7,
			false,
		);

		foreach ( $values as $value ) {
			$this->assertSame( $value, SerializedReader::read( serialize( $value ) ) ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- The original that the reader is held against.
		}
	}

	public function test_a_number_beyond_64_bits_keeps_its_digits(): void {
		$this->assertSame( array( 'id' => '92233720368547758070' ), SerializedReader::read( 'a:1:{s:2:"id";i:92233720368547758070;}' ) );
	}

	/**
	 * @return array<string, array{string, string}>
	 */
	public static function refused(): array {
		$list   = 'a:1:{i:0;%s}';
		$nested = str_repeat( 'a:1:{i:0;', 9 ) . 'i:1;' . str_repeat( '}', 9 );

		return array(
			'an object'                     => array( Witness::text(), 'object' ),
			'an object in a list'           => array( sprintf( $list, Witness::text() ), 'object' ),
			'an object as a key'            => array( 'a:1:{' . Witness::text() . 'i:1;}', 'bad_key' ),
			'an object with own reader'     => array( 'C:3:"Foo":2:{ab}', 'object' ),
			'an enumeration'                => array( 'E:7:"Foo:Bar";', 'object' ),
			'a reference'                   => array( 'a:2:{i:0;i:1;i:1;R:2;}', 'reference' ),
			'a reference to an object'      => array( 'a:2:{i:0;i:1;i:1;r:1;}', 'reference' ),
			'null'                          => array( sprintf( $list, 'N;' ), 'not_serialized' ),
			'an encoded text'               => array( 'S:1:"\61";', 'not_serialized' ),
			'infinity'                      => array( 'd:INF;', 'not_serialized' ),
			'a number with a leading zero'  => array( 'i:07;', 'not_serialized' ),
			'a wrong length'                => array( 's:5:"four";', 'not_serialized' ),
			'a length that hides an object' => array( 'a:1:{i:0;s:3:"a";' . Witness::text() . '}', 'not_serialized' ),
			'fewer elements than announced' => array( 'a:2:{i:0;i:1;}', 'bad_key' ),
			'more elements than announced'  => array( 'a:1:{i:0;i:1;i:1;i:2;}', 'not_serialized' ),
			'a huge count'                  => array( 'a:99999999:{}', 'bad_key' ),
			'a key twice'                   => array( 'a:2:{i:0;i:1;i:0;i:2;}', 'repeated_key' ),
			'something after the value'     => array( 'a:0:{}O:1:"A":0:{}', 'trailing_data' ),
			'a cut text'                    => array( 'a:1:{i:0;s:4:"fo', 'not_serialized' ),
			'too many arrays in each other' => array( $nested, 'too_deep' ),
			'nothing'                       => array( '', 'not_serialized' ),
		);
	}

	#[DataProvider( 'refused' )]
	public function test_everything_else_is_refused( string $text, string $reason ): void {
		Witness::$calls = array();

		try {
			SerializedReader::read( $text );
			$this->fail( 'It was read.' );
		} catch ( Unreadable $error ) {
			$this->assertSame( $reason, $error->reason );
		}

		$this->assertSame( array(), Witness::$calls );
	}

	public function test_the_witness_would_speak(): void {
		Witness::$calls = array();
		unserialize( Witness::text() ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- Proves that the other tests could fail.
		$this->assertSame( array( '__wakeup', '__destruct' ), Witness::$calls );
	}

	public function test_both_formats_of_the_same_content_have_one_digest(): void {
		$serialized = MetaValue::read( 'a:1:{i:0;a:3:{s:2:"id";i:90000000000000027;s:8:"required";b:1;s:5:"price";d:4.5;}}' );
		$json       = MetaValue::read( ' [{"price":"4.5","id":"90000000000000027","required":1}]' );

		$this->assertSame( array( 'serialized', 'json' ), array( $serialized->format, $json->format ) );
		$this->assertSame( $serialized->digest(), $json->digest() );
		$this->assertNotSame( $json->digest(), MetaValue::read( '[{"price":"4.5","id":"90000000000000028","required":1}]' )->digest() );
	}

	public function test_limits_and_encodings_of_a_value(): void {
		$this->assertSame( array( 'id' => '92233720368547758070' ), MetaValue::read( '{"id":92233720368547758070}' )->value );
		$this->assertSame( array(), MetaValue::read( " \n" )->value );

		foreach ( array(
			'too_long'          => str_repeat( ' ', MetaValue::MAX_BYTES ) . '[]',
			'too_many_elements' => '[' . str_repeat( '1,', MetaValue::MAX_ELEMENTS ) . '1]',
			'too_deep'          => str_repeat( '[', 10 ) . str_repeat( ']', 10 ),
			'encoding'          => "[\"\xE4\"]",
			'not_json'          => '[1,',
			'not_a_list'        => 's:1:"a";',
		) as $reason => $text ) {
			try {
				MetaValue::read( $text );
				$this->fail( "$reason was read." );
			} catch ( Unreadable $error ) {
				$this->assertSame( $reason, $error->reason );
			}
		}

		$this->expectExceptionMessage( 'too_many_elements' );
		SerializedReader::read( 'a:20001:{' . implode( '', array_map( static fn( int $index ): string => "i:$index;i:0;", range( 0, 20000 ) ) ) . '}' );
	}
}
