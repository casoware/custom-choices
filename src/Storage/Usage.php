<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storage;

use Casoware\CustomChoices\Clock;
use Casoware\CustomChoices\Engine\Definition;
use Casoware\CustomChoices\Engine\Definition\Target;
use WP_Query;

/**
 * Who would miss a definition: open carts and published products.
 */
final readonly class Usage {
	private const SESSIONS = 1000;

	public function __construct( private Database $database ) {}

	/**
	 * Whether a session that has not expired holds a revision of the definition.
	 *
	 * A cart is a serialized text. Every group in it names its revision set (`a@7+b@1`), so the key stands after a
	 * quote or a plus sign and before an @. A text of a shopper that looks the same only keeps the definition out
	 * of the trash. The saved cart of a customer without a session does not count: it is evaluated again when it returns.
	 *
	 * Each statement reads at most a page of sessions, so none runs long on a large store.
	 */
	public function has_open_cart( string $key ): bool {
		$table = Database::store_table( 'woocommerce_sessions' );
		$key   = $GLOBALS['wpdb']->esc_like( $key );
		$from  = 0;

		do {
			$next  = $this->database->value( 'SELECT session_id FROM %i WHERE session_id >= %d ORDER BY session_id LIMIT 1 OFFSET %d', $table, $from, self::SESSIONS );
			$found = $this->database->value(
				'SELECT session_id FROM %i WHERE session_id >= %d AND session_id < %d AND session_expiry > %d AND ( session_value LIKE %s OR session_value LIKE %s ) LIMIT 1',
				$table,
				$from,
				$next ?? PHP_INT_MAX,
				Clock::now()->getTimestamp(),
				"%\"$key@%",
				"%+$key@%"
			);

			if ( null !== $found ) {
				return true;
			}

			$from = (int) $next;
		} while ( null !== $next );

		return false;
	}

	/**
	 * A published product that the definition targets, or null. Exclusions are not subtracted, so the answer can
	 * name an excluded product, and never misses one.
	 */
	public function published_host( Definition $definition ): ?int {
		foreach ( $definition->include as $target ) {
			$host = null === $target->variation_id ? self::published_product( $target ) : self::published_variation( $target->variation_id );

			if ( null !== $host ) {
				return $host;
			}
		}

		return null;
	}

	private static function published_variation( int $variation_id ): ?int {
		$parent_id = wp_get_post_parent_id( $variation_id );

		return $parent_id > 0 && 'publish' === get_post_status( $variation_id ) && 'publish' === get_post_status( $parent_id ) ? $variation_id : null;
	}

	private static function published_product( Target $target ): ?int {
		$terms = array();

		foreach ( array(
			'product_cat'  => $target->category,
			'product_tag'  => $target->tag,
			'product_type' => $target->product_type,
		) as $taxonomy => $term ) {
			if ( null !== $term ) {
				$terms[] = array(
					'taxonomy' => $taxonomy,
					'field'    => is_int( $term ) ? 'term_id' : 'slug',
					'terms'    => $term,
				);
			}
		}

		$found = new WP_Query(
			array(
				'post_type'        => 'product',
				'post_status'      => 'publish',
				'post__in'         => null === $target->product_id ? array() : array( $target->product_id ),
				'tax_query'        => $terms, // phpcs:ignore WordPress.DB.SlowDBQuery -- One row, when a merchant deletes a definition.
				'fields'           => 'ids',
				'posts_per_page'   => 1,
				'no_found_rows'    => true,
				'suppress_filters' => true, // phpcs:ignore WordPressVIPMinimum.Performance.WPQueryParams -- A plugin that hides products from queries does not hide a host.
			)
		);

		return array() === $found->posts ? null : (int) $found->posts[0];
	}
}
