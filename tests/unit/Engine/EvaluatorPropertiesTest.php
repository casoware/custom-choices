<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Engine\Validation\Publication;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\Workbench;
use PHPUnit\Framework\TestCase;
use Random\Engine\Mt19937;
use Random\Randomizer;
use stdClass;

/**
 * What holds for every plan, tried with generated selections, prices and orders of the input.
 */
final class EvaluatorPropertiesTest extends TestCase {
	private const SEED = 20261224;
	private const RUNS = 600;

	private Randomizer $random;

	protected function setUp(): void {
		$this->random = new Randomizer( new Mt19937( self::SEED ) );
	}

	public function test_properties_of_generated_plans(): void {
		$definition = Definition::from_json( Workbench::WORKSHOP );
		$seen       = array(
			'valid'    => 0,
			'invalid'  => 0,
			'uneven'   => 0,
			'hostDeal' => 0,
		);

		$this->assertSame( array(), ( new Publication() )->check( $definition ) );

		for ( $run = 0; $run < self::RUNS; $run++ ) {
			$catalog = $this->catalog();
			$input   = $this->selection();
			$plan    = Workbench::evaluate( array( $definition ), Selection::from_data( $input ), $catalog );
			$json    = $plan->canonical_json();
			$message = "Run $run: " . json_encode( $input );

			$this->assert_no_float( $plan, $message );
			$this->assertSame( $json, Workbench::evaluate( array( $definition ), Selection::from_data( $this->shuffled( $input ) ), $this->shuffled_catalog( $catalog ) )->canonical_json(), "The order of the input matters. $message" );
			$this->assertSame( $json, Workbench::evaluate( array( $definition ), Selection::from_json( $plan->selection->canonical_json() ), $catalog )->canonical_json(), "The normalized selection means something else. $message" );

			++$seen[ $plan->is_valid() ? 'valid' : 'invalid' ];

			if ( $plan->is_valid() ) {
				$this->assert_amounts( $plan, $message );
				$this->assert_packages( $plan, $catalog, $message );
				$seen['uneven']   += str_contains( (string) json_encode( $plan->trace['prices'], JSON_UNESCAPED_SLASHES ), '/' ) ? 1 : 0;
				$seen['hostDeal'] += count( $plan->adjustments );
			} else {
				$this->assertSame( array( array(), array(), array(), null, null, null ), array( $plan->lines, $plan->adjustments, $plan->packages, $plan->subtotal, $plan->fingerprint, $plan->quote_fingerprint ) );
			}
		}

		foreach ( $seen as $what => $count ) {
			$this->assertGreaterThan( 50, $count, "Too few cases are $what" );
		}
	}

	/**
	 * Lines add up to the subtotal, and what a line consists of adds up to the line.
	 */
	private function assert_amounts( Plan $plan, string $message ): void {
		$this->assertSame( $plan->subtotal, array_sum( array_column( $plan->lines, 'amount' ) ), $message );
		$this->assertSame( 'host', $plan->lines[0]->path );

		foreach ( $plan->lines as $line ) {
			$this->assertSame( $line->amount, array_sum( $line->charges ), $message );
			$this->assertGreaterThanOrEqual( 0, $line->amount, $message );
			$this->assertGreaterThan( 0, $line->units, $message );
		}

		foreach ( $plan->adjustments as $adjustment ) {
			$this->assertSame( $adjustment->amount, $plan->line( $adjustment->path )?->charges[ $adjustment->id ], $message );
		}
	}

	/**
	 * Every physical unit travels once.
	 */
	private function assert_packages( Plan $plan, CatalogSnapshot $catalog, string $message ): void {
		$physical = array_filter( $plan->lines, static fn( Line $line ): bool => 'virtual' !== $line->fulfillment?->value && ! $catalog->products[ $line->product->concrete_id() ]->virtual );
		$expected = array_column( $physical, 'units', 'path' );
		$packed   = array();

		foreach ( $plan->packages as $package ) {
			$this->assertSame( array(), array_intersect_key( $packed, $package->contents ), $message );
			$packed += $package->contents;
		}

		ksort( $expected );
		ksort( $packed );
		$this->assertSame( $expected, $packed, $message );
	}

	private function assert_no_float( mixed $value, string $message ): void {
		if ( is_float( $value ) ) {
			$this->fail( "A float in the plan. $message" );
		}

		foreach ( is_array( $value ) || ( is_object( $value ) && ! $value instanceof \UnitEnum ) ? (array) $value : array() as $item ) {
			$this->assert_no_float( $item, $message );
		}
	}

	private function catalog(): CatalogSnapshot {
		$products = array();

		foreach ( array( 101, 102, 201, 202, 203, 300, 601, 602, 603, 604, 605 ) as $id ) {
			$active          = $this->random->getInt( 0, 9999 );
			$products[ $id ] = array(
				'active_price'  => $active,
				'regular_price' => $active + $this->random->getInt( 0, 999 ),
			);
		}

		return Workbench::snapshot( Vectors::get( 'C01' )->catalog, array( 200 => array( 'stock' => 14 ) ), $products );
	}

	private function selection(): stdClass {
		$ends      = array( array( 200, 201, 'left' ), array( 200, 202, 'right' ), array( 203, null, null ) );
		$variation = $this->random->getInt( 0, 1 );
		$choices   = array();

		foreach ( $this->some( $ends ) as $index => $end ) {
			$choices[] = $this->choice( "ends/e$index", $end ) + $this->maybe( 'answers', (object) array( 'mark' => $this->one( array( 'A', ' B ', '' ) ) ) );
		}

		foreach ( $this->likely( 40 ) ? $this->some( array_slice( $ends, 0, 2 ) ) : array() as $index => $end ) {
			$choices[] = $this->choice( "box/b$index", $end );
		}

		if ( $this->likely( 50 ) ) {
			$choices[] = array(
				'path'      => 'adapter',
				'productId' => 300,
				'units'     => $this->one( array( 1, 1, 1, 3, 2 ) ),
			) + $this->maybe( 'independent', $this->likely( 50 ) );
		}

		$answers = $this->maybe( 'name', $this->one( array( 'Robin', "  Robin\t", '', 'a name that is too long' ) ) )
			+ $this->maybe( 'notes', $this->one( array( "one\r\ntwo", 'one' ) ) )
			+ $this->maybe( 'cuts', $this->one( array( '0', '3', '4.0', '7', '2.5' ) ) )
			+ $this->maybe( 'tip', $this->one( array( '0', '12.5', '0.99' ) ) )
			+ array( 'finish' => $this->one( array( 'plain', 'factory', 'polished', 'polished' ) ) )
			+ $this->maybe( 'extras', $this->some( array( 'engrave', 'sleeve', 'card' ) ) )
			+ $this->maybe( 'rush', $this->likely( 50 ) );

		return (object) array(
			'hostId'             => 100,
			'variationId'        => array( 101, 102 )[ $variation ],
			'attributes'         => (object) array( 'pa_finish' => array( 'black', 'blue' )[ $variation ] ),
			'quantity'           => $this->random->getInt( 1, 3 ),
			'definitionRevision' => 'workshop@4',
			'answers'            => (object) $answers,
			'choices'            => array_map( static fn( array $choice ): stdClass => (object) $choice, $choices ),
		);
	}

	/**
	 * @param array{int, int|null, string|null} $end
	 * @return array<string, mixed>
	 */
	private function choice( string $path, array $end ): array {
		return array(
			'path'      => $path,
			'productId' => $end[0],
			'units'     => $this->random->getInt( 1, 2 ),
		) + ( null === $end[1] ? array() : array( 'variationId' => $end[1] ) + $this->maybe( 'attributes', (object) array( 'pa_end' => $end[2] ) ) );
	}

	/**
	 * The same selection with every map, and every list whose order says nothing, in another order.
	 */
	private function shuffled( mixed $value ): mixed {
		if ( is_array( $value ) ) {
			return $this->random->shuffleArray( array_map( $this->shuffled( ... ), $value ) );
		}

		if ( ! $value instanceof stdClass ) {
			return $value;
		}

		$copy = new stdClass();

		foreach ( $this->random->shuffleArray( array_keys( get_object_vars( $value ) ) ) as $key ) {
			$copy->{$key} = $this->shuffled( $value->{$key} );
		}

		return $copy;
	}

	private function shuffled_catalog( CatalogSnapshot $catalog ): CatalogSnapshot {
		$products = $this->random->shuffleArray( array_values( $catalog->products ) );

		return new CatalogSnapshot( array_combine( array_map( static fn( Product $product ): int => $product->id, $products ), $products ), array_reverse( $catalog->pools, true ) );
	}

	private function likely( int $percent ): bool {
		return $this->random->getInt( 1, 100 ) <= $percent;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function maybe( string $key, mixed $value ): array {
		return $this->likely( 60 ) ? array( $key => $value ) : array();
	}

	/**
	 * @param non-empty-list<mixed> $values
	 */
	private function one( array $values ): mixed {
		return $values[ $this->random->getInt( 0, count( $values ) - 1 ) ];
	}

	/**
	 * @param list<mixed> $values
	 * @return list<mixed> In any order, sometimes none.
	 */
	private function some( array $values ): array {
		return array_slice( $this->random->shuffleArray( $values ), 0, $this->random->getInt( 0, count( $values ) ) );
	}
}
