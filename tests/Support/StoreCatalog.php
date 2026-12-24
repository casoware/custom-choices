<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

use RuntimeException;
use WC_Product;
use WC_Product_Attribute;
use WC_Product_Simple;
use WC_Product_Variable;
use WC_Product_Variation;
use WP_Term;

/**
 * Writes the synthetic catalog of the vectors into the running store. Every product keeps the ID that
 * the vectors use.
 */
final class StoreCatalog {
	/** The rows as they are in the store now, patches included. */
	private const OPTION = 'cwchoice_test_catalog';

	private const FILES = array( 'BUILDER-CASES.json', 'CHOICE-CASES.json' );

	/** Every key of a row. "packing" describes the role of a product in a definition, not the product. */
	private const KEYS = array( 'type', 'parent', 'attributes', 'active', 'regular', 'stock', 'owner', 'grams', 'sku', 'salesMode', 'visibility', 'manageStock', 'status', 'virtual', 'packing', 'publication' );

	/**
	 * @return array<int, array<string, mixed>> Product ID => row.
	 */
	public static function fixtures(): array {
		$rows = array();

		foreach ( self::FILES as $file ) {
			$path = dirname( __DIR__ ) . "/fixtures/$file";

			if ( ! is_readable( $path ) ) {
				throw new RuntimeException( "The catalog of the test store is missing: $path" );
			}

			$rows += json_decode( (string) file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR )['catalog'];
		}

		return $rows;
	}

	/**
	 * Create the products, or put existing ones back to their row.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 */
	public static function seed( array $rows ): void {
		foreach ( $rows as $id => $row ) {
			self::write( $id, $row );
		}

		// Parents know their price range and stock only after the last variation is saved.
		foreach ( $rows as $id => $row ) {
			if ( 'variable' === ( $row['type'] ?? '' ) ) {
				WC_Product_Variable::sync( $id );
			}
		}

		update_option( self::OPTION, $rows, false );
		self::verify( $rows );
	}

	/**
	 * Change products like the `catalogPatch` and `updateCatalog` of a vector: a shallow patch per product.
	 * The whole catalog of a vector works too; only products that differ from the store are written.
	 *
	 * @param array<int, array<string, mixed>> $patches Product ID => changed keys.
	 */
	public static function patch( array $patches ): void {
		$rows = (array) get_option( self::OPTION );

		foreach ( $patches as $id => $patch ) {
			if ( ! isset( $rows[ $id ] ) ) {
				throw new RuntimeException( "Product $id is not in the catalog" );
			}

			$row = array_replace( $rows[ $id ], $patch );

			if ( $row === $rows[ $id ] ) {
				continue;
			}

			$rows[ $id ] = $row;
			self::write( $id, $row );

			$parent = $row['parent'] ?? ( 'variable' === ( $row['type'] ?? '' ) ? $id : null );

			if ( null !== $parent ) {
				WC_Product_Variable::sync( $parent );
			}
		}

		update_option( self::OPTION, $rows, false );
	}

	/**
	 * @param array<string, mixed> $row
	 */
	private static function write( int $id, array $row ): void {
		$unknown = array_diff( array_keys( $row ), self::KEYS );

		if ( array() !== $unknown ) {
			throw new RuntimeException( "Product $id has keys that the test store does not know: " . implode( ', ', $unknown ) );
		}

		$exists  = null !== get_post( $id );
		$product = match ( true ) {
			isset( $row['parent'] )                  => new WC_Product_Variation( $exists ? $id : 0 ),
			'variable' === ( $row['type'] ?? '' )    => new WC_Product_Variable( $exists ? $id : 0 ),
			default                                  => new WC_Product_Simple( $exists ? $id : 0 ),
		};

		$product->set_status( $row['publication'] ?? 'publish' );
		$product->set_sku( $row['sku'] );
		$product->set_stock_status( $row['status'] );
		$product->set_virtual( $row['virtual'] ?? false );
		$product->set_weight( (string) ( $row['grams'] ?? '' ) );

		// A variation of a parent that counts stock says "parent"; WooCommerce derives that itself.
		$product->set_manage_stock( true === $row['manageStock'] );
		$product->set_stock_quantity( true === $row['manageStock'] ? $row['stock'] : null );

		if ( isset( $row['active'] ) ) {
			$regular = $row['regular'] ?? $row['active'];
			$product->set_regular_price( self::decimal( max( $regular, $row['active'] ) ) );
			$product->set_sale_price( $row['active'] < $regular ? self::decimal( $row['active'] ) : '' );
		}

		if ( $product instanceof WC_Product_Variation ) {
			$product->set_parent_id( $row['parent'] );
			$product->set_attributes( array_map( static fn( string $value ): string => '*' === $value ? '' : $value, $row['attributes'] ) );
		} else {
			$product->set_name( ucwords( strtolower( str_replace( '-', ' ', '' === $row['sku'] ? "Product $id" : $row['sku'] ) ) ) );
			$product->set_catalog_visibility( $row['visibility'] );
			$product->set_attributes( self::attributes( $row['attributes'] ?? array() ) );
		}

		if ( 'inherit' === $row['salesMode'] ) {
			$product->delete_meta_data( '_cwchoice_sales_mode' );
		} else {
			$product->update_meta_data( '_cwchoice_sales_mode', $row['salesMode'] );
		}

		self::save( $product, $id );

		// A product that no longer counts stock can still carry an old balance, which WooCommerce never writes itself.
		if ( true !== $row['manageStock'] && isset( $row['stock'] ) ) {
			update_post_meta( $id, '_stock', $row['stock'] );
			wc_delete_product_transients( $id );
			clean_post_cache( $id );
		}
	}

	private static function save( WC_Product $product, int $id ): void {
		$keep_id = static function ( array $post ) use ( $id ): array {
			$post['import_id'] = $id;
			return $post;
		};

		add_filter( 'woocommerce_new_product_data', $keep_id );
		add_filter( 'woocommerce_new_product_variation_data', $keep_id );

		try {
			$saved = $product->save();
		} finally {
			remove_filter( 'woocommerce_new_product_data', $keep_id );
			remove_filter( 'woocommerce_new_product_variation_data', $keep_id );
		}

		if ( $saved !== $id ) {
			throw new RuntimeException( "Product $id was saved with the ID $saved" );
		}
	}

	/**
	 * @param array<string, list<string>> $axes Taxonomy => term slugs in their order.
	 * @return list<WC_Product_Attribute>
	 */
	private static function attributes( array $axes ): array {
		$attributes = array();

		foreach ( $axes as $taxonomy => $slugs ) {
			$name = substr( $taxonomy, strlen( 'pa_' ) );

			if ( ! taxonomy_exists( $taxonomy ) ) {
				$created = wc_create_attribute(
					array(
						'name' => ucfirst( $name ),
						'slug' => $name,
					)
				);

				if ( is_wp_error( $created ) ) {
					throw new RuntimeException( $created->get_error_message() );
				}

				register_taxonomy( $taxonomy, array( 'product', 'product_variation' ) );
			}

			$terms = array();

			foreach ( $slugs as $slug ) {
				$term    = get_term_by( 'slug', $slug, $taxonomy );
				$terms[] = $term instanceof WP_Term ? $term->term_id : wp_insert_term( ucfirst( $slug ), $taxonomy, array( 'slug' => $slug ) )['term_id'];
			}

			$attribute = new WC_Product_Attribute();
			$attribute->set_id( wc_attribute_taxonomy_id_by_name( $taxonomy ) );
			$attribute->set_name( $taxonomy );
			$attribute->set_options( $terms );
			$attribute->set_visible( true );
			$attribute->set_variation( true );
			$attributes[] = $attribute;
		}

		return $attributes;
	}

	/**
	 * Read every product again and compare what WooCommerce derives with the row.
	 *
	 * @param array<int, array<string, mixed>> $rows
	 */
	private static function verify( array $rows ): void {
		wp_cache_flush();

		foreach ( $rows as $id => $row ) {
			$product  = wc_get_product( $id );
			$expected = array(
				'price'       => isset( $row['active'] ) ? self::decimal( $row['active'] ) : null,
				'manageStock' => $row['manageStock'],
				'owner'       => false === $row['manageStock'] ? null : ( $row['owner'] ?? $id ),
				'status'      => $row['status'],
			);
			$actual   = $product instanceof WC_Product ? array(
				'price'       => isset( $row['active'] ) ? wc_format_decimal( $product->get_price(), 2 ) : null,
				'manageStock' => $product->get_manage_stock(),
				'owner'       => $product->managing_stock() ? $product->get_stock_managed_by_id() : null,
				'status'      => $product->get_stock_status(),
			) : null;

			if ( $actual !== $expected ) {
				throw new RuntimeException( "Product $id differs from its row: " . wp_json_encode( compact( 'expected', 'actual' ) ) );
			}
		}
	}

	private static function decimal( int $minor_units ): string {
		return sprintf( '%d.%02d', intdiv( $minor_units, 100 ), $minor_units % 100 );
	}
}
