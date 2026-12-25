<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Engine;

use Casoware\CustomChoices\Engine\Catalog\Backorders;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\KitCapacity;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\Workbench;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The number of kits that a page names is the largest one that can be bought. Both ends of K05 have one stock. */
final class KitCapacityTest extends TestCase {
	/**
	 * @param array<int, StockPool> $pools  In place of those of the vector: 4 ends, 8 spare adapters, 3 kits.
	 * @param array<int, int>       $demand Of other cart rows by stock owner.
	 */
	#[DataProvider( 'stocks' )]
	public function test_the_capacity_is_what_the_evaluation_accepts( ?int $capacity, array $pools, array $demand = array() ): void {
		$vector  = Vectors::get( 'K05' );
		$catalog = Workbench::snapshot( $vector->catalog, pools: $pools, demand: $demand );
		$codes   = static fn( int $quantity ): array => Workbench::codes( Workbench::plan( 'K05', selection: '[{"op": "replace", "path": "/quantity", "value": ' . $quantity . '}]', pools: $pools, demand: $demand ) );

		$this->assertSame( $capacity, KitCapacity::of( array( $vector->definitions()['kit@2'] ), 400, $catalog ) );

		if ( 0 !== $capacity ) {
			$this->assertSame( array(), $codes( $capacity ?? 1000 ) );
		}

		if ( null !== $capacity ) {
			$this->assertNotSame( array(), $codes( $capacity + 1 ) );
		}
	}

	/**
	 * @return array<string, array{int|null, array<int, StockPool>, 2?: array<int, int>}>
	 */
	public static function stocks(): array {
		$ends = static fn( int $units, Backorders $backorders = Backorders::No ): array => array( 200 => new StockPool( 200, $units, $backorders ) );

		return array(
			'five ends are two pairs'         => array( 2, $ends( 5 ) ),
			'one end is no pair'              => array( 0, $ends( 1 ) ),
			'the cart has some'               => array( 1, $ends( 5 ), array( 200 => 2 ) ),
			'fewer kits than pairs'           => array( 3, $ends( 20 ) ),
			'parts can be ordered late'       => array( 3, $ends( 0, Backorders::Yes ) ),
			'everything can be ordered late'  => array( null, $ends( 0, Backorders::Yes ) + array( 400 => new StockPool( 400, 0, Backorders::Notify ) ) ),
			'nobody needs the spare adapters' => array( 2, array( 300 => new StockPool( 300, 0 ) ) ),
		);
	}
}
