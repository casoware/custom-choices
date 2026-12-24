<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Engine\Json;
use Casoware\CustomChoices\Storefront\Fields\NumberFormat;
use Casoware\CustomChoices\Storefront\Submission;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

/** The script has the same cases in tests/js/fields.test.ts. */
final class SubmissionTest extends TestCase {
	public static function setUpBeforeClass(): void {
		require_once __DIR__ . '/Stubs/wordpress.php';
	}

	/**
	 * @param list<array{string, string}> $fields
	 */
	#[DataProvider( 'cases' )]
	public function test_the_fields_of_the_form_become_a_selection( array $fields, NumberFormat $format, stdClass $selection ): void {
		parse_str( implode( '&', array_map( static fn( array $field ): string => rawurlencode( $field[0] ) . '=' . rawurlencode( $field[1] ), $fields ) ), $request );

		$this->assertSame( Json::canonical( $selection ), Json::canonical( json_decode( Submission::from_fields( $request, $format )->json() ) ) );
	}

	/**
	 * @return iterable<string, array{list<array{string, string}>, NumberFormat, stdClass}>
	 */
	public static function cases(): iterable {
		foreach ( json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/js/form-fields.json' ), false, 512, JSON_THROW_ON_ERROR ) as $case ) {
			yield $case->title => array( $case->fields, isset( $case->format ) ? new NumberFormat( $case->format->decimal, $case->format->group ) : new NumberFormat(), $case->selection );
		}
	}

	public function test_a_submission_survives_being_stored(): void {
		$json       = '{"answers":{"length":"long"},"choices":[{"answers":{"tag":"A"},"path":"offer","productId":300}],"hostId":100,"quantity":"many"}';
		$submission = Submission::from_json( $json );

		$this->assertSame( $json, Json::canonical( json_decode( $submission->json() ) ) );
		$this->assertSame( array( 'long', 'A', null, null ), array( $submission->answer( 'length' ), $submission->answer( 'offer/tag' ), $submission->answer( 'offer/none' ), $submission->answer( 'none' ) ) );
		$this->assertSame( array( 100, 'many', array( 'offer' ) ), array( $submission->host_id(), $submission->quantity(), array_keys( $submission->choices( 'offer' ) ) ) );
	}

	/** The page with the price has the number in a field again, so it has to mean the same there. */
	public function test_a_stored_number_is_written_so_that_it_is_read_again(): void {
		foreach ( array( new NumberFormat(), new NumberFormat( ',', '.' ), new NumberFormat( ',', ' ' ), new NumberFormat( ',', '' ), new NumberFormat( ',', ',' ) ) as $format ) {
			foreach ( array( '1234567.50', '-0.125', '0', '1000', '-1000.5', '999999999999.999999' ) as $number ) {
				$this->assertSame( $number, $format->read( $format->write( $number ) ) );
			}
		}

		$this->assertSame( array( '1234,50', '5,00', '0,125' ), array_map( static fn( string $amount ): string => ( new NumberFormat( ',', '.' ) )->write( $amount, 2 ), array( '1234.5', '5', '0.125' ) ) );
		$this->assertSame( 'ten', ( new NumberFormat( ',', '.' ) )->write( 'ten' ) );
	}

	public function test_answers_go_one_by_one(): void {
		$submission = Submission::from_json( '{"answers":{"extras":["a","b"],"label":"X"},"bindingAttributes":{"a":{"pa_color":"red"},"b":{"pa_color":"blue"}},"choices":[{"answers":{"tag":"A"},"path":"offer/1","productId":300},{"path":"other","productId":301}],"hostId":100}' );

		$this->assertSame( array( 'b' ), $submission->without_answer( 'extras', 'a' )->answer( 'extras' ) );
		$this->assertNull( $submission->without_answer( 'extras', 'a' )->without_answer( 'extras', 'b' )->answer( 'extras' ) );
		$this->assertSame( array( null, array() ), array( $submission->without_answer( 'offer/1/tag' )->answer( 'offer/1/tag' ), (array) $submission->without_choices( 'offer' )->choices( 'offer' ) ) );
		$this->assertCount( 1, $submission->without_choices( 'offer' )->choices( 'other' ) );
		$this->assertSame( array( 'b' ), array_keys( $submission->with_attributes_of( array( 'b' ) )->attributes_of_answers() ) );
		$this->assertSame( array( 'a', 'b' ), $submission->answer( 'extras' ) );
	}
}
