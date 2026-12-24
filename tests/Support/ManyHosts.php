<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Tests\Support;

// phpcs:disable WordPress.DB.DirectDatabaseQuery -- WooCommerce would need minutes for so many products.

/** Many products that are alike, written as rows. The first one has the ID FIRST, and the others follow. */
final class ManyHosts {
	public const FIRST = 1000000;

	/** Slug of the category that all of them are in. */
	public const CATEGORY = 'many-hosts';

	private const BATCH = 500;

	/**
	 * Products without variations, or with some.
	 *
	 * @return list<int> The products, or the variations when there are any.
	 */
	public static function add( int $products, int $variations ): array {
		global $wpdb;

		$category = term_exists( self::CATEGORY, 'product_cat' ) ?? wp_insert_term( self::CATEGORY, 'product_cat' );
		$in_it    = (int) get_term( (int) $category['term_id'] )->term_taxonomy_id;
		$type     = (int) get_term_by( 'slug', 0 === $variations ? 'simple' : 'variable', 'product_type' )->term_taxonomy_id;
		$sizes    = array_map( static fn( int $value ): string => "v$value", range( 1, max( 1, min( 100, $variations ) ) ) );
		$colors   = array_map( static fn( int $value ): string => "c$value", range( 1, max( 1, (int) ceil( $variations / 100 ) ) ) );
		$now      = current_time( 'mysql', true );
		$rows     = array_fill_keys( array( 'posts', 'meta', 'lookup', 'terms' ), array() );
		$sold     = array();
		$id       = self::FIRST;
		$axes     = serialize( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions -- The format of WordPress.
			array_map(
				static fn( array $values ): array => array(
					'name'         => $values[0][0],
					'value'        => implode( ' | ', $values ),
					'position'     => 0,
					'is_visible'   => 1,
					'is_variation' => 1,
					'is_taxonomy'  => 0,
				),
				array(
					'v' => $sizes,
					'c' => $colors,
				)
			)
		);

		$add = static function ( int $parent, string $name, array $meta ) use ( &$rows, &$id, $now ): int {
			$rows['posts'][]  = array( $id, 0 === $parent ? 'product' : 'product_variation', $name, '', "p-$id", 'publish', $parent, $now, $now, $now, $now, str_repeat( 'A text about the product. ', 0 === $parent ? 40 : 0 ), '', '', '' );
			$rows['lookup'][] = array( $id, "HOST-$id", 12, 12, 'instock' );
			$meta            += array(
				'_sku'               => "HOST-$id",
				'_price'             => '12',
				'_regular_price'     => '12',
				'_stock_status'      => 'instock',
				'_stock'             => '7',
				'_manage_stock'      => 'yes',
				'_tax_status'        => 'taxable',
				'_tax_class'         => '',
				'_backorders'        => 'no',
				'_sold_individually' => 'no',
				'_virtual'           => 'no',
				'_downloadable'      => 'no',
				'total_sales'        => '0',
				'_weight'            => '1',
			);

			foreach ( $meta as $key => $value ) {
				$rows['meta'][] = array( $id, $key, $value );
			}

			return $id++;
		};

		for ( $number = 0; $number < $products; $number++ ) {
			$parent = $add( 0, "Host $number", 0 === $variations ? array() : array( '_product_attributes' => $axes ) );
			array_push( $rows['terms'], array( $parent, $type, 0 ), array( $parent, $in_it, 0 ) );

			for ( $variation = 0; $variation < $variations; $variation++ ) {
				$sold[] = $add(
					$parent,
					// As WooCommerce writes it. It would correct any other title, once for each variation.
					"Host $number - {$sizes[ $variation % 100 ]}, {$colors[ intdiv( $variation, 100 ) ]}",
					array(
						'attribute_v' => $sizes[ $variation % 100 ],
						'attribute_c' => $colors[ intdiv( $variation, 100 ) ],
					)
				);
			}

			if ( 0 === $variations ) {
				$sold[] = $parent;
			}
		}

		self::insert( $wpdb->posts, array( 'ID', 'post_type', 'post_title', 'post_excerpt', 'post_name', 'post_status', 'post_parent', 'post_date', 'post_date_gmt', 'post_modified', 'post_modified_gmt', 'post_content', 'to_ping', 'pinged', 'post_content_filtered' ), $rows['posts'] );
		self::insert( $wpdb->postmeta, array( 'post_id', 'meta_key', 'meta_value' ), $rows['meta'] );
		self::insert( $wpdb->wc_product_meta_lookup, array( 'product_id', 'sku', 'min_price', 'max_price', 'stock_status' ), $rows['lookup'] );
		self::insert( $wpdb->term_relationships, array( 'object_id', 'term_taxonomy_id', 'term_order' ), $rows['terms'] );
		return $sold;
	}

	/** The ID of the category. */
	public static function category(): int {
		return (int) term_exists( self::CATEGORY, 'product_cat' )['term_id'];
	}

	/** Remove all of them, and the category. */
	public static function remove(): void {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->posts WHERE ID >= %d", self::FIRST ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->postmeta WHERE post_id >= %d", self::FIRST ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->wc_product_meta_lookup WHERE product_id >= %d", self::FIRST ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM $wpdb->term_relationships WHERE object_id >= %d", self::FIRST ) );

		$category = term_exists( self::CATEGORY, 'product_cat' );

		if ( null !== $category ) {
			wp_delete_term( (int) $category['term_id'], 'product_cat' );
		}

		wp_cache_flush();
	}

	/**
	 * @param list<string>           $columns
	 * @param list<list<int|string>> $rows
	 */
	private static function insert( string $table, array $columns, array $rows ): void {
		$wpdb = $GLOBALS['wpdb'];

		foreach ( array_chunk( $rows, self::BATCH ) as $chunk ) {
			$values = implode( ', ', array_map( static fn( array $row ): string => '(' . implode( ', ', array_map( static fn( int|string $value ): string => is_int( $value ) ? (string) $value : "'" . esc_sql( $value ) . "'", $row ) ) . ')', $chunk ) );
			$wpdb->query( "INSERT INTO $table (" . implode( ', ', $columns ) . ") VALUES $values" ); // phpcs:ignore WordPress.DB.PreparedSQL -- Numbers and escaped texts of this file.
		}
	}
}
