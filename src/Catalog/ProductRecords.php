<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Storage\Database;
use Exception;
use WC_Product;
use WC_Product_Factory;
use WC_Product_Variable;

/**
 * Products read from the database now, in one batch.
 *
 * WooCommerce can hand out one shared object per product, which other code may have changed, and WordPress keeps
 * what it read earlier in the request. A purchase needs neither: the caches of these products are read again, and
 * the objects are new ones that nobody else holds.
 */
final readonly class ProductRecords {
	public function __construct( private Database $database ) {}

	/**
	 * @param list<int> $ids Products and variations.
	 * @return array<int, WC_Product> By ID, with the parent of every variation. A product that does not exist is
	 *                                missing, and so is a variation without its parent.
	 */
	public function load( array $ids ): array {
		$ids = $this->existing( $ids );

		if ( array() === $ids ) {
			return array();
		}

		self::refresh( $ids );
		$classes  = array_map( static fn( int $id ): string => WC_Product_Factory::get_product_classname( $id, (string) WC_Product_Factory::get_product_type( $id ) ), array_combine( $ids, $ids ) );
		$products = array();
		self::prime_transients( array_keys( array_filter( $classes, static fn( string $type ): bool => is_a( $type, WC_Product_Variable::class, true ) ) ) );

		foreach ( $classes as $id => $class ) {
			try {
				$product = new $class( $id );
			} catch ( Exception ) {
				continue; // The factory of WooCommerce gives no product in this case either.
			}

			if ( $product instanceof WC_Product ) {
				$products[ $id ] = $product;
			}
		}

		return $products;
	}

	/**
	 * Which of the products exist, and their parents. Asking first keeps WordPress from looking for every missing
	 * post with a statement of its own.
	 *
	 * @param list<int> $ids
	 * @return list<int>
	 */
	private function existing( array $ids ): array {
		$ids = array_values( array_unique( array_filter( $ids, static fn( int $id ): bool => $id > 0 ) ) );

		if ( array() === $ids ) {
			return array();
		}

		$found = array();
		$posts = Database::store_table( 'posts' );
		$rows  = $this->database->rows(
			"SELECT p.ID AS id, p.post_type AS type, parent.ID AS parent FROM %i p LEFT JOIN %i parent ON parent.ID = p.post_parent AND parent.post_type = 'product'
			WHERE p.post_type IN ('product', 'product_variation') AND p.ID IN (%d" . str_repeat( ', %d', count( $ids ) - 1 ) . ') ORDER BY p.ID',
			$posts,
			$posts,
			...$ids
		);

		foreach ( $rows as $row ) {
			if ( 'product' === $row['type'] ) {
				$found[] = (int) $row['id'];
			} elseif ( null !== $row['parent'] ) {
				array_push( $found, (int) $row['parent'], (int) $row['id'] );
			}
		}

		return array_values( array_unique( $found ) );
	}

	/**
	 * Read posts, metadata and terms again, for all products together. No hook runs, because nothing has changed.
	 *
	 * @param list<int> $ids
	 */
	private static function refresh( array $ids ): void {
		wp_cache_delete_multiple( $ids, 'posts' );
		wp_cache_delete_multiple( $ids, 'post_meta' );

		foreach ( get_object_taxonomies( array( 'product', 'product_variation' ) ) as $taxonomy ) {
			wp_cache_delete_multiple( $ids, "{$taxonomy}_relationships" );
		}

		_prime_post_caches( $ids );
	}

	/**
	 * Without a persistent object cache, WooCommerce looks for these transients once for every variable product that
	 * it reads. When they are known already, it does not ask.
	 *
	 * @param list<int> $ids Variable products.
	 */
	private static function prime_transients( array $ids ): void {
		if ( wp_using_ext_object_cache() || array() === $ids ) {
			return;
		}

		$options = array();

		foreach ( $ids as $id ) {
			foreach ( array( 'var_prices', 'product_children', 'child_has_weight', 'child_has_dimensions', 'related' ) as $name ) {
				array_push( $options, "_transient_wc_{$name}_$id", "_transient_timeout_wc_{$name}_$id" );
			}
		}

		wp_prime_option_caches( $options );
	}
}
