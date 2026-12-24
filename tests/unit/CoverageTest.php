<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit;

use Casoware\CustomChoices\Tests\Support\Coverage;
use Casoware\CustomChoices\Tests\Support\Vectors;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CoverageTest extends TestCase {
	private const ROOT = __DIR__ . '/../..';

	public function test_every_vector_has_a_test_or_a_milestone_that_is_not_finished(): void {
		$manifest = json_decode( (string) file_get_contents( Vectors::FOLDER . '/coverage.json' ), true, 512, JSON_THROW_ON_ERROR );

		$this->assertCount( 87, Vectors::ids() );
		$this->assertCount( 87, $manifest['vectors'] );
		$this->assertSame( array(), Coverage::problems( $manifest, Vectors::ids(), self::ROOT ) );
	}

	/**
	 * @param list<string>                                                $finished
	 * @param array<string, array{milestone: string, tests: list<string>, parts?: list<string>}> $vectors
	 */
	#[DataProvider( 'manifests' )]
	public function test_gaps_are_reported( array $finished, array $vectors, ?string $problem ): void {
		$manifest = array(
			'finished' => $finished,
			'vectors'  => $vectors,
		);

		$this->assertSame( null === $problem ? array() : array( $problem ), Coverage::problems( $manifest, isset( $vectors['V01'] ) ? array( 'V01' ) : array( 'C01' ), self::ROOT ) );
	}

	/**
	 * @return array<string, array{list<string>, array<string, array{milestone: string, tests: list<string>, parts?: list<string>}>, string|null}>
	 */
	public static function manifests(): array {
		$entry = static fn( string $milestone, string ...$tests ): array => array(
			'milestone' => $milestone,
			'tests'     => array_values( $tests ),
		);
		$self  = 'tests/unit/CoverageTest.php';
		$store = 'tests/integration/CatalogVectorsTest.php::test_a_vector_with_products_of_the_store';

		return array(
			'waiting for its milestone'     => array( array(), array( 'C01' => $entry( 'M1' ) ), null ),
			'finished with a test'          => array( array( 'M1' ), array( 'V01' => $entry( 'M1', "$self::test_gaps_are_reported", $store ) ), null ),
			'finished without a test'       => array( array( 'M1' ), array( 'C01' => $entry( 'M1' ) ), 'C01 has no test in a store although M1 is finished' ),
			'finished outside a store'      => array( array( 'M1' ), array( 'C01' => $entry( 'M1', "$self::test_gaps_are_reported" ) ), 'C01 has no test in a store although M1 is finished' ),
			'finished in part'              => array( array( 'M1' ), array( 'V01' => $entry( 'M1' ) + array( 'parts' => array( $store ) ) ), 'V01 has no test in a store although M1 is finished' ),
			'a part that does not exist'    => array( array(), array( 'C01' => $entry( 'M1' ) + array( 'parts' => array( "$self::test_a" ) ) ), "C01 is not run by $self::test_a" ),
			'missing'                       => array( array(), array(), 'C01 is missing' ),
			'unknown'                       => array(
				array(),
				array(
					'C01' => $entry( 'M1' ),
					'C99' => $entry( 'M1' ),
				),
				'C99 is not a vector',
			),
			'unknown milestone'             => array( array(), array( 'C01' => $entry( 'M9' ) ), 'C01 has no milestone' ),
			'test file does not exist'      => array( array(), array( 'C01' => $entry( 'M1', 'tests/unit/NoTest.php::test_a' ) ), 'C01 is not run by tests/unit/NoTest.php::test_a' ),
			'test method does not exist'    => array( array(), array( 'C01' => $entry( 'M1', "$self::test_a" ) ), "C01 is not run by $self::test_a" ),
			'test does not know the vector' => array( array(), array( 'C01' => $entry( 'M1', 'tests/unit/ActivationTest.php::test_only_administrators_and_shop_managers_get_the_capabilities' ) ), 'C01 is not run by tests/unit/ActivationTest.php::test_only_administrators_and_shop_managers_get_the_capabilities' ),
		);
	}
}
