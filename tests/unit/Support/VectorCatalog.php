<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Unit\Support;

use Casoware\CustomChoices\Engine\Catalog\Product;
use Casoware\CustomChoices\Engine\Catalog\ProductType;
use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Engine\Catalog\StockPool;
use Casoware\CustomChoices\Engine\Catalog\StockStatus;
use Casoware\CustomChoices\Engine\CatalogSnapshot;

/**
 * Turns the catalog rows of the vectors into a snapshot.
 */
final class VectorCatalog {
	/**
	 * @param array<int, array<string, mixed>> $rows   Product ID => row.
	 * @param array<int, int>                  $demand Of other cart rows by stock owner.
	 * @param array<int, int>                  $units  Of other cart rows by product.
	 */
	public static function snapshot( array $rows, array $demand = array(), array $units = array() ): CatalogSnapshot {
		$products = array();
		$pools    = array();

		foreach ( $rows as $id => $row ) {
			$products[ $id ] = self::product( $id, $row, $rows );

			if ( true === $row['manageStock'] ) {
				$pools[ $id ] = new StockPool( $id, $row['stock'] );
			}
		}

		return new CatalogSnapshot( $products, $pools, $demand, $units );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	public static function owner( array $row, int $id ): ?int {
		return match ( $row['manageStock'] ) {
			true     => $id,
			'parent' => $row['parent'],
			default  => null,
		};
	}

	/**
	 * @param array<string, mixed>             $row
	 * @param array<int, array<string, mixed>> $rows
	 */
	private static function product( int $id, array $row, array $rows ): Product {
		$parent     = $row['parent'] ?? null;
		$is_parent  = 'variable' === ( $row['type'] ?? '' );
		$variations = array_filter( $rows, static fn( array $other ): bool => ( $other['parent'] ?? null ) === $id );

		return new Product(
			$id,
			match ( true ) {
				null !== $parent => ProductType::Variation,
				$is_parent       => ProductType::Variable,
				default          => ProductType::Simple,
			},
			"Product $id",
			$parent,
			$row['sku'],
			in_array( $row['publication'] ?? 'publish', array( 'publish' ), true ),
			sales_mode: SalesMode::tryFrom( $row['salesMode'] ),
			active_price: $row['active'] ?? null,
			regular_price: $row['regular'] ?? null,
			on_sale: isset( $row['regular'] ) && $row['active'] < $row['regular'],
			stock_owner_id: self::owner( $row, $id ),
			stock_status: StockStatus::from( $row['status'] ),
			axes: $is_parent ? $row['attributes'] : array(),
			attributes: null === $parent ? array() : self::values( $row['attributes'] ),
			variations: array_map( static fn( array $variation ): array => self::values( $variation['attributes'] ), $variations ),
			virtual: $row['virtual'] ?? false,
			grams: $row['grams'] ?? null
		);
	}

	/**
	 * @param array<string, string> $attributes
	 * @return array<string, string|null>
	 */
	private static function values( array $attributes ): array {
		return array_map( static fn( string $value ): ?string => '*' === $value ? null : $value, $attributes );
	}
}
