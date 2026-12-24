<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Policy;

use WP_Post;

/**
 * Keeps closed products out of what the public sees without a query: lists that WooCommerce stores with a product,
 * blocks and shortcodes that name a product, redirects and embeds.
 */
final class PublicPages {
	private const SHORTCODES = array( 'add_to_cart', 'add_to_cart_url' );

	public function register(): void {
		// Upsells, cross-sells, cart links, the catalog of shopping agents and everything else that asks a product.
		add_filter( 'woocommerce_product_is_visible', array( $this, 'is_visible' ), 10, 2 );
		add_filter( 'woocommerce_related_products', array( $this, 'visible' ) );

		// The variations that a list or a price range is made of, and the products of a group.
		add_filter( 'woocommerce_get_children', array( $this, 'visible_variations' ), 10, 3 );
		add_filter( 'woocommerce_product_get_children', array( $this, 'visible' ) );
		add_filter( 'woocommerce_get_variation_prices_hash', array( $this, 'mark_prices' ) );

		add_filter( 'pre_render_block', array( $this, 'skip_block' ), 10, 2 );
		add_filter( 'pre_do_shortcode_tag', array( $this, 'skip_shortcode' ), 10, 3 );

		add_filter( 'redirect_canonical', array( $this, 'keep_not_found' ) );
		add_filter( 'old_slug_redirect_post_id', array( $this, 'forget_old_slug' ) );
		add_filter( 'is_post_embeddable', array( $this, 'is_embeddable' ), 10, 2 );
	}

	/**
	 * It decides about lists and links. Whether the product can be bought is another question, which WooCommerce asks
	 * for every row of a loaded cart.
	 */
	public function is_visible( mixed $is_visible, mixed $id ): mixed {
		return $is_visible && ! SalesPolicy::is_hidden( (int) $id );
	}

	public function visible( mixed $ids ): mixed {
		return is_array( $ids ) ? SalesPolicy::visible( $ids ) : $ids;
	}

	/**
	 * @param mixed $is_visible_only False when WooCommerce works with all variations, such as to count their stock.
	 */
	public function visible_variations( mixed $ids, mixed $product, mixed $is_visible_only = false ): mixed { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter.FoundInExtendedClassBeforeLastUsed, Generic.CodeAnalysis.UnusedFunctionParameter.FoundBeforeLastUsed -- The order is given.
		return $is_visible_only ? $this->visible( $ids ) : $ids;
	}

	/** WooCommerce stores the price range of a product. */
	public function mark_prices( mixed $hash ): mixed {
		return is_array( $hash ) ? array(
			...$hash,
			'cwchoice_public' => SalesPolicy::is_public(),
		) : $hash;
	}

	/** A block for one product that an author chose. */
	public function skip_block( mixed $html, mixed $block ): mixed {
		$id = is_array( $block ) && str_starts_with( (string) ( $block['blockName'] ?? '' ), 'woocommerce/' ) ? (int) ( $block['attrs']['productId'] ?? 0 ) : 0;

		return null === $html && SalesPolicy::is_hidden( $id ) ? '' : $html;
	}

	/**
	 * The other shortcodes for products use a query.
	 */
	public function skip_shortcode( mixed $output, mixed $tag, mixed $attributes ): mixed {
		if ( false !== $output || ! in_array( $tag, self::SHORTCODES, true ) || ! is_array( $attributes ) ) {
			return $output;
		}

		$id = (int) ( $attributes['id'] ?? 0 );
		$id = 0 === $id && isset( $attributes['sku'] ) ? (int) wc_get_product_id_by_sku( (string) $attributes['sku'] ) : $id;

		return SalesPolicy::is_hidden( $id ) ? '' : $output;
	}

	/** WordPress helps with an address that it does not find, and would name the product in its answer. */
	public function keep_not_found( mixed $location ): mixed {
		if ( ! is_string( $location ) || ! is_404() ) {
			return $location;
		}

		wp_parse_str( (string) wp_parse_url( $location, PHP_URL_QUERY ), $query );
		$slug = is_string( $query['product'] ?? null ) ? $query['product'] : basename( (string) wp_parse_url( $location, PHP_URL_PATH ) );
		$post = '' === $slug ? null : get_page_by_path( $slug, OBJECT, 'product' );

		return $post instanceof WP_Post && str_starts_with( $location, untrailingslashit( (string) get_permalink( $post ) ) ) && SalesPolicy::is_hidden( $post->ID ) ? false : $location;
	}

	public function forget_old_slug( mixed $id ): mixed {
		return SalesPolicy::is_hidden( (int) $id ) ? 0 : $id;
	}

	public function is_embeddable( mixed $is_embeddable, mixed $post ): mixed {
		return $is_embeddable && ! ( $post instanceof WP_Post && SalesPolicy::is_hidden( $post->ID ) );
	}
}
