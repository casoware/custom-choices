<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Validation;

use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\InvalidInput;
use Casoware\CustomChoices\Engine\Issue;
use Casoware\CustomChoices\Engine\Validation\DefinitionReader;
use Casoware\CustomChoices\Engine\Validation\NodeKinds;
use Casoware\CustomChoices\Engine\Validation\SelectionReader;
use Casoware\CustomChoices\Tests\Support\SchemaMutations;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Closure;
use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The validators written in PHP and the schema files say the same, judged by an independent implementation of
 * JSON Schema.
 */
final class SchemaAgreementTest extends TestCase {
	private const SEED = 20261224;

	/** Taken from every example document. */
	private const PER_EXAMPLE = 60;

	private Validator $schema_validator;

	/** @var Closure(mixed): list<Issue> */
	private Closure $issues;

	private string $schema;

	/** @var array{valid: int, invalid: int} */
	private array $seen = array(
		'valid'   => 0,
		'invalid' => 0,
	);

	private function use_schema( string $name ): SchemaMutations {
		$this->schema = "https://schemas.test/$name";
		$this->issues = 'definition' === $name
			? ( new DefinitionReader( NodeKinds::built_in() ) )->schema_issues( ... )
			: ( new SelectionReader() )->schema_issues( ... );

		$this->schema_validator = new Validator();
		$this->schema_validator->resolver()->registerFile( $this->schema, dirname( __DIR__, 3 ) . "/schemas/$name.schema.json" );

		return new SchemaMutations( Vectors::read( "$name.schema.json" ) );
	}

	/**
	 * @return bool Whether both call the document valid.
	 */
	private function agree( mixed $document, string $what ): bool {
		$expected = $this->schema_validator->validate( $document, $this->schema )->isValid();
		$issues   = ( $this->issues )( $document );

		$this->assertSame( $expected, array() === $issues, $what );
		++$this->seen[ $expected ? 'valid' : 'invalid' ];

		return $expected;
	}

	#[DataProvider( 'schemas' )]
	public function test_every_keyword_of_the_schema_is_enforced( string $name ): void {
		$mutations = $this->use_schema( $name );
		$sample    = $mutations->sample();
		$enforced  = array();

		$this->assertTrue( $this->agree( $sample, 'the sample' ) );

		foreach ( $mutations->of( $sample ) as $mutation ) {
			$what = $mutation['keyword'] . ' at ' . implode( '/', $mutation['path'] ) . ': ' . substr( (string) json_encode( $mutation['value'] ), 0, 80 );

			if ( ! $this->agree( SchemaMutations::apply( $sample, $mutation ), $what ) ) {
				$enforced[ $mutation['keyword'] ] = true;
			}
		}

		$this->assertSame( array(), array_values( array_diff( $mutations->keywords(), array_keys( $enforced ) ) ), 'Keywords that no mutation violates' );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function schemas(): array {
		return array(
			'definition' => array( 'definition' ),
			'selection'  => array( 'selection' ),
		);
	}

	#[DataProvider( 'examples' )]
	public function test_mutations_of_the_examples_are_judged_alike( string $name, mixed $example ): void {
		$mutations = $this->use_schema( $name );

		$this->assertTrue( $this->agree( $example, 'the example' ) );

		foreach ( array_slice( ( new Randomizer( new Mt19937( self::SEED ) ) )->shuffleArray( $mutations->of( $example ) ), 0, self::PER_EXAMPLE ) as $mutation ) {
			$this->agree( SchemaMutations::apply( $example, $mutation ), $mutation['keyword'] . ' at ' . implode( '/', $mutation['path'] ) );
		}

		$this->assertSame( self::PER_EXAMPLE + 1, array_sum( $this->seen ) );
		$this->assertGreaterThan( 0, min( $this->seen ), 'Both verdicts occur' );
	}

	/**
	 * @return array<string, array{string, mixed}>
	 */
	public static function examples(): array {
		$examples = array();

		foreach ( get_object_vars( Vectors::read( 'definitions.json' )->definitions ) as $key => $definition ) {
			$examples[ "definition $key" ] = array( 'definition', $definition );
		}

		foreach ( array( 'C01', 'K01', 'G01', 'V16' ) as $id ) {
			$examples[ "selection $id" ] = array( 'selection', Vectors::get( $id )->inputs[0] );
		}

		return $examples;
	}

	/**
	 * JSON Schema knows no largest integer; the plugin refuses one that a browser would change. The number 1.0 is
	 * the integer 1 for both.
	 */
	public function test_numbers_at_the_edge_have_one_settled_meaning(): void {
		$this->use_schema( 'definition' );
		$text = (string) json_encode( Vectors::read( 'definitions.json' )->definitions->{'cable@7'} );
		$with = static fn( string $priority ): string => '{"priority":' . $priority . ',' . substr( $text, 1 );

		foreach ( array( '9007199254740991', '-9007199254740991', '1.0', '1e2', '-0' ) as $number ) {
			$this->assertTrue( $this->agree( json_decode( $with( $number ) ), $number ) );
		}

		foreach ( array( '9007199254740992', '-9007199254740992', '9223372036854775807', '1e20' ) as $number ) {
			$this->assertTrue( $this->schema_validator->validate( json_decode( $with( $number ) ), $this->schema )->isValid(), $number );

			try {
				Definition::from_json( $with( $number ) );
				$this->fail( "$number was accepted" );
			} catch ( InvalidInput $error ) {
				$this->assertSame( array( 'limit_exceeded', 'priority' ), array( $error->issues[0]->error->value, $error->issues[0]->path ) );
			}
		}

		$this->assertSame( Definition::from_json( $with( '100' ) )->content_hash(), Definition::from_json( $with( '1e2' ) )->content_hash() );
		$this->assertStringContainsString( '"priority":0', Definition::from_json( $with( '-0' ) )->canonical_json() );
	}
}
