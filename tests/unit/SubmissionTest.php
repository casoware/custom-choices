<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Engine\Json;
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
	public function test_the_fields_of_the_form_become_a_selection( array $fields, stdClass $selection ): void {
		parse_str( implode( '&', array_map( static fn( array $field ): string => rawurlencode( $field[0] ) . '=' . rawurlencode( $field[1] ), $fields ) ), $request );

		$this->assertSame( Json::canonical( $selection ), Json::canonical( json_decode( Submission::from_fields( $request )->json() ) ) );
	}

	/**
	 * @return iterable<string, array{list<array{string, string}>, stdClass}>
	 */
	public static function cases(): iterable {
		foreach ( json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/js/form-fields.json' ), false, 512, JSON_THROW_ON_ERROR ) as $case ) {
			yield $case->title => array( $case->fields, $case->selection );
		}
	}

	public function test_a_submission_survives_being_stored(): void {
		$json       = '{"answers":{"length":"long"},"choices":[{"answers":{"tag":"A"},"path":"offer","productId":300}],"hostId":100,"quantity":"many"}';
		$submission = Submission::from_json( $json );

		$this->assertSame( $json, Json::canonical( json_decode( $submission->json() ) ) );
		$this->assertSame( array( 'long', 'A', null, null ), array( $submission->answer( 'length' ), $submission->answer( 'offer/tag' ), $submission->answer( 'offer/none' ), $submission->answer( 'none' ) ) );
		$this->assertSame( array( 100, 'many', array( 'offer' ) ), array( $submission->host_id(), $submission->quantity(), array_keys( $submission->choices( 'offer' ) ) ) );
	}
}
