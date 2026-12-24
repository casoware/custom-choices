<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Storefront;

use WP_Post;

/**
 * The pages on which the merchant placed the form of a product, so that the cart and the product page can lead there.
 *
 * Every page keeps the products of its own content as metadata, written when the page is saved. A form in a widget or
 * in a template of the theme works, but nobody knows where it is.
 */
final class FormPlaces {
	public const META = '_cwchoice_form_of';

	public function register(): void {
		add_action( 'save_post', array( $this, 'note' ), 10, 2 );
	}

	public function note( int $post_id, WP_Post $post ): void {
		if ( 'revision' === $post->post_type ) {
			return;
		}

		$products = self::read( $post );

		if ( self::products( $post_id ) !== $products ) {
			delete_post_meta( $post_id, self::META );

			foreach ( $products as $product ) {
				add_post_meta( $post_id, self::META, $product );
			}
		}
	}

	/**
	 * The products whose form is in the content of a page.
	 *
	 * @return list<int> In ascending order.
	 */
	public static function products( int $post_id ): array {
		$products = array_map( intval( ... ), (array) get_post_meta( $post_id, self::META, false ) );
		sort( $products );

		return $products;
	}

	/** A page with the form of a product: its own, or else the oldest. Null when no page is known. */
	public static function find( int $product_id ): ?int {
		$pages = get_posts(
			array(
				'post_type'        => array_values( get_post_types( array( 'public' => true ) ) ),
				'post_status'      => 'publish',
				'meta_key'         => self::META, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key -- Has an index, and few pages have it.
				'meta_value'       => (string) $product_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				'orderby'          => 'ID',
				'order'            => 'ASC',
				'fields'           => 'ids',
				'numberposts'      => 20,
				'has_password'     => false,
				'suppress_filters' => false,
			)
		);

		return in_array( $product_id, $pages, true ) ? $product_id : $pages[0] ?? null;
	}

	/**
	 * Where the form of a product is, for a link.
	 *
	 * @param string|null $placement See QuoteService::placement().
	 */
	public static function url( int $product_id, ?string $placement ): string {
		return (string) get_permalink( 'manual' === $placement ? self::find( $product_id ) ?? $product_id : $product_id );
	}

	/**
	 * @return list<int> In ascending order.
	 */
	private static function read( WP_Post $post ): array {
		$own      = 'product' === $post->post_type ? $post->ID : 0;
		$products = array();

		if ( str_contains( $post->post_content, '<!-- wp:' . Block::NAME ) ) {
			$products = self::in_blocks( parse_blocks( $post->post_content ), $own );
		}

		if ( has_shortcode( $post->post_content, Shortcode::NAME ) ) {
			preg_match_all( '/' . get_shortcode_regex( array( Shortcode::NAME ) ) . '/', $post->post_content, $matches );

			foreach ( $matches[3] as $attributes ) {
				$attributes = (array) shortcode_parse_atts( $attributes );
				$products[] = absint( $attributes['product'] ?? $own );
			}
		}

		$products = array_values( array_unique( array_filter( $products ) ) );
		sort( $products );

		return $products;
	}

	/**
	 * @param array<mixed> $blocks As parsed.
	 * @return list<int>
	 */
	private static function in_blocks( array $blocks, int $own ): array {
		$products = array();

		foreach ( $blocks as $block ) {
			if ( Block::NAME === $block['blockName'] ) {
				$products[] = absint( $block['attrs']['productId'] ?? 0 ) ?: $own; // phpcs:ignore Universal.Operators.DisallowShortTernary.Found
			}

			array_push( $products, ...self::in_blocks( $block['innerBlocks'], $own ) );
		}

		return $products;
	}
}
