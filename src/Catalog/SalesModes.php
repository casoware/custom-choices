<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Catalog;

use Casoware\CustomChoices\Engine\Catalog\SalesMode;
use Casoware\CustomChoices\Storage\Database;

/**
 * The sales policy as it is stored: one metadata value on a product or variation.
 *
 * No value on a product means that it sells as WooCommerce always sold it, and on a variation that it follows its
 * parent. A value that is not a mode closes every channel, so that a mistake never puts a component on sale.
 */
final readonly class SalesModes {
	/** Product metadata that holds a SalesMode. */
	public const META = '_cwchoice_sales_mode';

	public function __construct( private Database $database ) {}

	/** What the product or variation says itself. */
	public static function own( int $id ): ?SalesMode {
		return self::read( get_post_meta( $id, self::META, true ) );
	}

	/**
	 * Whether a stored or new value closes a product, whatever its parent says.
	 *
	 * @param mixed $value Of the metadata.
	 */
	public static function is_closing( mixed $value ): bool {
		return ! SalesMode::sells_standalone( self::read( $value ), null );
	}

	private static function read( mixed $value ): ?SalesMode {
		return '' === $value ? null : ( is_string( $value ) ? SalesMode::tryFrom( $value ) : null ) ?? SalesMode::Disabled;
	}

	/** Whether a product or variation is sold on its own. */
	public static function sells_standalone( int $id ): bool {
		return SalesMode::sells_standalone( self::own( $id ), self::of_parent( $id ) );
	}

	/** Whether a product or variation can be chosen in a configured product. */
	public static function sells_as_component( int $id ): bool {
		return SalesMode::sells_as_component( self::own( $id ), self::of_parent( $id ), self::is_variation( $id ) );
	}

	/**
	 * A subquery with the ID of everything that says itself that it is not sold on its own. It compares bytes, as
	 * PHP does.
	 */
	public static function closed_ids_sql(): string {
		return sprintf(
			"SELECT post_id FROM %s WHERE meta_key = '%s' AND CAST( meta_value AS BINARY ) NOT IN ( '', '%s' )",
			$GLOBALS['wpdb']->postmeta,
			self::META,
			implode( "', '", array_column( SalesMode::STANDALONE, 'value' ) )
		);
	}

	/**
	 * Every product and variation that is not sold on its own, variations of such a product included. Read once
	 * until any product data changes.
	 *
	 * @return list<int>
	 */
	public function closed_ids(): array {
		$key = 'closed_ids:' . wp_cache_get_last_changed( 'posts' );
		$ids = wp_cache_get( $key, 'cwchoice' );

		if ( ! is_array( $ids ) ) {
			$rows = $this->database->rows(
				'SELECT m.post_id AS id FROM %i m WHERE m.meta_key = %s AND CAST( m.meta_value AS BINARY ) NOT IN ( "", %s, %s )
				UNION SELECT v.ID FROM %i v JOIN %i m ON m.post_id = v.post_parent
				WHERE v.post_type = "product_variation" AND m.meta_key = %s AND CAST( m.meta_value AS BINARY ) NOT IN ( "", %s, %s )',
				$GLOBALS['wpdb']->postmeta,
				self::META,
				SalesMode::Retail->value,
				SalesMode::Both->value,
				$GLOBALS['wpdb']->posts,
				$GLOBALS['wpdb']->postmeta,
				self::META,
				SalesMode::Retail->value,
				SalesMode::Both->value
			);
			$ids  = array_map( intval( ... ), array_column( $rows, 'id' ) );
			wp_cache_set( $key, $ids, 'cwchoice', HOUR_IN_SECONDS );
		}

		return $ids;
	}

	private static function of_parent( int $id ): ?SalesMode {
		return self::is_variation( $id ) ? self::own( (int) wp_get_post_parent_id( $id ) ) : null;
	}

	private static function is_variation( int $id ): bool {
		return 'product_variation' === get_post_type( $id );
	}
}
