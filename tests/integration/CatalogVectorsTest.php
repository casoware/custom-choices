<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Integration;

use Casoware\CustomChoices\Catalog\ProductResolver;
use Casoware\CustomChoices\Catalog\SnapshotBuilder;
use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\CatalogSnapshot;
use Casoware\CustomChoices\Engine\Evaluator;
use Casoware\CustomChoices\Engine\Plan;
use Casoware\CustomChoices\Engine\Plan\Answer;
use Casoware\CustomChoices\Engine\Plan\Line;
use Casoware\CustomChoices\Engine\Plan\StockDemand;
use Casoware\CustomChoices\Engine\Selection;
use Casoware\CustomChoices\Tests\Support\DefinitionStore;
use Casoware\CustomChoices\Tests\Support\StoreCatalog;
use Casoware\CustomChoices\Tests\Support\Vector;
use Casoware\CustomChoices\Tests\Support\Vectors;
use Casoware\CustomChoices\Tests\Unit\Support\VectorCatalog;
use PHPUnit\Framework\Attributes\DataProvider;

/** Vectors on the products of the store. Which ones is in the manifest. */
final class CatalogVectorsTest extends StoreTestCase {
	#[DataProvider( 'vectors' )]
	public function test_a_vector_with_products_of_the_store( Vector $vector ): void {
		$this->patch_catalog( $vector->catalog );
		$plan = $this->plan( $vector, $vector->selections()[0] );

		foreach ( $vector->expect as $key => $expected ) {
			$this->assertSame(
				$expected,
				match ( $key ) {
					'error'             => $plan->issues[0]->error->value,
					'path', 'attribute' => $plan->issues[0]->$key,
					'addedRows'         => count( $plan->lines ),
					'rows'              => array_map( static fn( Line $line ): array => array( $line->path, $line->product->concrete_id(), $line->units, $line->amount ), $plan->lines ),
					'lines'             => array_column( $plan->lines, 'amount', 'path' ),
					'preCouponSubtotal' => $plan->subtotal,
					'demand'            => self::demand( $plan ),
					'identity'          => self::only( $expected, array_map( static fn( Line $line ): array => self::identity( $line ), array_column( $plan->lines, null, 'path' ) ) ),
					'recordedAnswers'   => self::only( $expected, array_map( static fn( Answer $answer ): array => $answer->to_array(), array_column( $plan->answers, null, 'path' ) ) ),
					default             => $this->fail( "Nothing compares $key" ),
				},
				$key
			);
		}
	}

	/**
	 * @return array<string, array{Vector}>
	 */
	public static function vectors(): array {
		return Vectors::for_test( 'tests/integration/CatalogVectorsTest.php::test_a_vector_with_products_of_the_store' );
	}

	/** V20, its first half: one variation and one SKU, and still two different products for the shopper. */
	public function test_two_values_of_a_wildcard_are_two_identities(): void {
		$vector = Vectors::get( 'V20' );
		$plans  = array_map( fn( Selection $selection ): Plan => $this->plan( $vector, $selection ), $vector->selections() );
		$lines  = array_map( static fn( Plan $plan ): array => self::identity( $plan->lines[0] ), $plans );

		$this->assertSame( $vector->expect['attributeValues'], array_map( static fn( array $line ): string => $line['attributes']['pa_mount'], $lines ) );
		$this->assertSame( array( array( 801, 'family', 'DEMO-LAMP' ) ), array_values( array_unique( array_map( static fn( array $line ): array => array( $line['variationId'], $line['skuSource'], $line['effectiveSku'] ), $lines ), SORT_REGULAR ) ) );
		$this->assertSame( $vector->expect['linesPerGroup'], array_column( $plans[0]->lines, 'amount', 'path' ) );
		$this->assertNotSame( $plans[0]->fingerprint, $plans[1]->fingerprint );
	}

	/** The unit suite evaluates a snapshot that is made from the rows of the vectors. The store has to give the same one. */
	public function test_the_store_gives_the_snapshots_that_the_unit_suite_uses(): void {
		$compared = array();

		foreach ( Vectors::ids() as $id ) {
			$rows = Vectors::get( $id )->catalog;
			$hash = md5( (string) wp_json_encode( $rows ) );

			if ( isset( $compared[ $hash ] ) ) {
				continue;
			}

			$compared[ $hash ] = $id;
			$this->patch_catalog( $rows );

			$this->assertSame( self::comparable( VectorCatalog::snapshot( $rows ) ), self::comparable( $this->builder()->build( array_keys( $rows ) )->catalog ), $id );
			$this->patch_catalog( StoreCatalog::fixtures() );
		}

		$this->assertGreaterThan( 10, count( $compared ) );
	}

	private function builder(): SnapshotBuilder {
		return new SnapshotBuilder( DefinitionStore::database() );
	}

	private function plan( Vector $vector, Selection $selection ): Plan {
		$definitions = array( $vector->definitions()[ $selection->revisions ] );
		$view        = $this->builder()->build( ProductResolver::reachable( $definitions, $selection ) );

		return ( new Evaluator() )->evaluate( $definitions, $selection, $view->catalog, $view->prices, Clock::now() );
	}

	/**
	 * @return array<int, int>
	 */
	private static function demand( Plan $plan ): array {
		return array_map( static fn( StockDemand $demand ): int => $demand->units, array_column( $plan->demand, null, 'owner_id' ) );
	}

	/**
	 * @return array<string, mixed>
	 */
	private static function identity( Line $line ): array {
		$identity               = $line->product->to_array();
		$identity['attributes'] = (array) $identity['attributes'];

		return $identity;
	}

	/**
	 * The expected paths and keys of what there is.
	 *
	 * @param array<string, array<string, mixed>> $expected
	 * @param array<string, array<string, mixed>> $actual
	 * @return array<string, array<string, mixed>>
	 */
	private static function only( array $expected, array $actual ): array {
		return array_map( static fn( string $path ): array => array_replace( $expected[ $path ], array_intersect_key( $actual[ $path ], $expected[ $path ] ), array_diff_key( array_fill_keys( array_keys( $expected[ $path ] ), 'missing' ), $actual[ $path ] ) ), array_combine( array_keys( $expected ), array_keys( $expected ) ) );
	}

	/**
	 * The rows have no names, list the values of an axis in any order, and leave out a regular price that equals the
	 * active one, which WooCommerce stores as well. The status of a variable product that counts no stock follows its
	 * variations in WooCommerce; nobody buys such a product itself. And whatever a row says, WooCommerce calls a
	 * product with an empty balance out of stock, and one that is not published not purchasable.
	 *
	 * @return array{products: array<int, array<string, mixed>>, pools: array<int, mixed>}
	 */
	private static function comparable( CatalogSnapshot $snapshot ): array {
		$products = array_map(
			static function ( Product $product ) use ( $snapshot ): array {
				$balance                = null === $product->stock_owner_id ? 1 : $snapshot->pools[ $product->stock_owner_id ]->quantity;
				$facts                  = get_object_vars( $product );
				$facts['regular_price'] = $product->regular_price ?? $product->active_price;
				$facts['stock_status']  = $balance > 0 ? $product->stock_status : StockStatus::OutOfStock;
				$facts['purchasable']   = $product->purchasable && $product->published;
				$facts['order']         = array_keys( $product->variations );
				$facts['axes']          = array_map(
					static function ( array $values ): array {
						sort( $values );
						return $values;
					},
					$product->axes
				);
				unset( $facts['name'] );

				if ( ProductType::Variable === $product->type && null === $product->stock_owner_id ) {
					unset( $facts['stock_status'] );
				}

				return $facts;
			},
			$snapshot->products
		);
		$pools    = array_map( get_object_vars( ... ), $snapshot->pools );
		ksort( $products );
		ksort( $pools );

		return array(
			'products' => $products,
			'pools'    => $pools,
		);
	}
}
